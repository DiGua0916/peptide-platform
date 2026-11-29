<?php
/**
 * 总后台端：建单、收回调、把结果回写给店铺。
 *
 * 店铺永远拿不到商户号、网关地址和平台公钥；店铺只会收到「展示策略」和最终的
 * 收银台地址。收单方的回调只打到总后台，不打店铺——店铺前台在 CDN 后面，域名还会换。
 */
namespace VialCove\Ultipay;

defined( 'ABSPATH' ) || exit;

final class Hub {

	public const CRON = 'vc_ultipay_relay';
	private static array $auth = array();

	public static function register_hooks(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
		add_filter( 'rest_pre_serve_request', array( self::class, 'serve_notification' ), 10, 4 );
		add_filter( 'cron_schedules', static function ( $schedules ) {
			$schedules['vc_ultipay_minute'] = array( 'interval' => 60, 'display' => 'Ultipay result delivery' );
			return $schedules;
		} );
		add_action( self::CRON, array( self::class, 'relay_pending' ) );
		add_action( 'admin_init', static function () {
			if ( current_user_can( 'manage_options' ) && ! Hub_Store::installed() ) { Hub_Store::install(); }
		} );
		if ( Hub_Store::installed() && ! wp_next_scheduled( self::CRON ) ) { wp_schedule_event( time() + 60, 'vc_ultipay_minute', self::CRON ); }
	}

	public static function routes(): void {
		foreach ( array( '/hub/policy' => 'policy', '/hub/session' => 'create', '/hub/session/status' => 'status' ) as $route => $method ) {
			register_rest_route( Protocol::NS, $route, array(
				'methods' => 'POST', 'permission_callback' => array( self::class, 'permission' ), 'callback' => array( self::class, $method ),
			) );
		}
		register_rest_route( Protocol::NS, Notify::ROUTE, array(
			'methods' => 'POST', 'permission_callback' => '__return_true', 'callback' => array( Notify::class, 'handle' ),
		) );
	}

	public static function permission( \WP_REST_Request $request ) {
		try {
			if ( ! Hub_Store::installed() ) { throw new Protocol_Error( 'payment_center_unavailable', 503 ); }
			$uuid = (string) $request->get_header( 'x_vc_ultipay_store' );
			if ( ! preg_match( '/^[a-zA-Z0-9_-]{16,64}$/D', $uuid ) ) { throw new Protocol_Error( 'store_not_authorized', 401 ); }
			$matches = array_filter( \PeptideHq\Sites::all(), static fn( $site ) => $site['uuid'] === $uuid );
			if ( 1 !== count( $matches ) ) { throw new Protocol_Error( 'store_not_authorized', 401 ); }
			$site = reset( $matches );
			$key = \PeptideHq\Sites::key( (int) $site['id'] );
			$verified = Protocol::verify_request( $request, $key, $uuid );
			self::$auth[ spl_object_id( $request ) ] = array( 'site' => $site, 'key' => $key, 'nonce' => $verified['nonce'] );
			return true;
		} catch ( \Throwable $error ) { return self::error( $error ); }
	}

	private static function auth( \WP_REST_Request $request ): array {
		$auth = self::$auth[ spl_object_id( $request ) ] ?? null;
		if ( ! is_array( $auth ) ) { throw new Protocol_Error( 'store_not_authorized', 401 ); }
		return $auth;
	}

	private static function error( \Throwable $error ): \WP_Error {
		$status = $error instanceof Protocol_Error ? (int) $error->getCode() : 503;
		if ( ! in_array( $status, array( 400, 401, 403, 404, 409, 413, 503 ), true ) ) { $status = 503; }
		return new \WP_Error( 'vc_ultipay_unavailable', 'Payment request could not be accepted. Please contact the store before paying again.', array( 'status' => $status ) );
	}

	public static function policy( \WP_REST_Request $request ) {
		try {
			$auth = self::auth( $request );
			return Protocol::response( Settings::policy( (int) $auth['site']['id'] ), $auth['nonce'], $auth['key'] );
		} catch ( \Throwable $error ) { return self::error( $error ); }
	}

	/** 店铺送来的订单资料。手机号不要——Ultipay 的请款里没有这个字段。 */
	private static function payload( array $input ): array {
		$allowed = array( 'order_id', 'currency', 'amount', 'email', 'firstname', 'lastname', 'address_1', 'address_2', 'postcode', 'city', 'state', 'country' );
		$out = array();
		foreach ( $allowed as $key ) {
			$value = $input[ $key ] ?? null;
			if ( ! is_string( $value ) || strlen( $value ) > 1024 || preg_match( '/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $value ) ) { throw new Protocol_Error( 'invalid_order', 400 ); }
			$out[ $key ] = $value;
		}
		if ( ! preg_match( '/^[A-Z]{3}$/D', $out['currency'] ) || ! preg_match( '/^[0-9]{1,14}(?:\.[0-9]{1,8})?$/D', $out['amount'] ) || (float) $out['amount'] <= 0
			|| ! is_email( $out['email'] ) || ! preg_match( '/^[A-Z]{2}$/D', $out['country'] ) ) { throw new Protocol_Error( 'invalid_order', 400 ); }
		foreach ( array( 'firstname', 'lastname', 'address_1', 'city' ) as $key ) {
			if ( '' === trim( $out[ $key ] ) ) { throw new Protocol_Error( 'invalid_order', 400 ); }
		}
		self::parse_reference( $out['order_id'] );
		return $out;
	}

	/** 店铺的支付引用：`<订单号>-<第几次>`，订单号就是 WooCommerce 的订单 id。 */
	public static function parse_reference( string $reference ): array {
		if ( ! preg_match( '/\A([1-9][0-9]{0,11})-([1-9][0-9]{0,2})\z/D', $reference, $match ) ) { throw new Protocol_Error( 'invalid_order', 400 ); }
		return array( 'order_id' => (int) $match[1], 'attempt' => (int) $match[2] );
	}

	public static function create( \WP_REST_Request $request ) {
		try {
			$auth = self::auth( $request );
			$site = $auth['site'];
			$input = $request->get_json_params();
			if ( ! is_array( $input ) ) { throw new Protocol_Error( 'invalid_order', 400 ); }
			$config = Settings::load();
			if ( ! Settings::authorized( (int) $site['id'] ) ) { throw new Protocol_Error( 'store_payment_disabled', 403 ); }
			Settings::validate_enabled( $config );
			if ( ( $config['test_mode'] && 'production' === wp_get_environment_type() )
				|| ( ! $config['test_mode'] && 'https' !== wp_parse_url( home_url( '/' ), PHP_URL_SCHEME ) ) ) { throw new Protocol_Error( 'environment_not_ready', 503 ); }

			$payload = self::payload( $input );
			$reference = $payload['order_id'];
			$parsed = self::parse_reference( $reference );
			// 已经确认收款的订单，永远不能再拿到一个新的收银台会话。
			if ( Hub_Store::has_success( (int) $site['id'], (string) $site['uuid'], $parsed['order_id'] ) ) { throw new Protocol_Error( 'order_already_confirmed', 409 ); }

			$ref = self::new_ref( (int) $site['id'], $parsed['order_id'], $parsed['attempt'] );
			$record = array(
				'ref' => $ref, 'site_id' => (int) $site['id'], 'site_uuid' => (string) $site['uuid'], 'order_id' => $parsed['order_id'],
				'local_reference' => $reference, 'request_hash' => hash( 'sha256', Protocol::json( $payload ) ),
				'state' => 'creating', 'owner_token' => bin2hex( random_bytes( 16 ) ),
				'amount' => $payload['amount'], 'currency' => $payload['currency'],
				// 这次付款冻结下来的商户参数和验签公钥：配置之后再改，不影响在途付款。
				'merchant_id' => $config['merchant_id'], 'gateway' => $config['gateway'],
				'platform_key' => $config['platform_key'], 'payment_hosts' => Protocol::json( array( 'hosts' => $config['payment_hosts'] ) ),
				'checkout_url' => '', 'provider_order' => '', 'test_mode' => $config['test_mode'] ? 1 : 0, 'note' => '',
				'created_at' => time(), 'updated_at' => time(),
			);
			$reserved = Hub_Store::reserve( $record );
			if ( $reserved['winner'] ) {
				$payload['order_id'] = $ref;
				$payload['customer_id'] = Client::customer_id( (string) $site['uuid'], $payload['email'] );
				$response = Client::create( $payload, $config );
				$response['note'] = self::note( $response );
				Hub_Store::finish_create( $record, $response );
				Hub_Store::log( $ref, 'create', (string) $response['note'], Client::$last );
			}
			return Protocol::response( self::session( Hub_Store::find( (int) $site['id'], $reference ) ), $auth['nonce'], $auth['key'] );
		} catch ( \Throwable $error ) { return self::error( $error ); }
	}

	private static function note( array $response ): string {
		$state = $response['state'] ?? '';
		if ( 'created' === $state ) { return '已建请款'; }
		$last = Client::$last;
		$reason = '';
		foreach ( array( 'detail', 'message', '连接错误', '本地策略', '补登记', 'HTTP 状态' ) as $key ) {
			if ( isset( $last[ $key ] ) && '' !== (string) $last[ $key ] ) { $reason = $key . '：' . (string) $last[ $key ]; break; }
		}
		return substr( ( 'failed' === $state ? '创建失败' : '创建结果待核对' ) . ( '' !== $reason ? '（' . $reason . '）' : '' ), 0, 255 );
	}

	public static function status( \WP_REST_Request $request ) {
		try {
			$auth = self::auth( $request );
			$input = $request->get_json_params();
			$reference = is_array( $input ) ? ( $input['reference'] ?? null ) : null;
			if ( ! is_string( $reference ) || strlen( $reference ) > 96 ) { throw new Protocol_Error( 'invalid_reference', 400 ); }
			$row = Hub_Store::find( (int) $auth['site']['id'], $reference );
			if ( ! $row || ! hash_equals( (string) $row['site_uuid'], (string) $auth['site']['uuid'] ) ) { throw new Protocol_Error( 'payment_not_found', 404 ); }
			return Protocol::response( self::session( $row ), $auth['nonce'], $auth['key'] );
		} catch ( \Throwable $error ) { return self::error( $error ); }
	}

	/** 回给店铺的会话。只有域名核对通过的收银台地址才下发。 */
	private static function session( ?array $row ): array {
		if ( ! $row ) { throw new Protocol_Error( 'payment_not_found', 404 ); }
		if ( Hub_Store::has_success( (int) $row['site_id'], (string) $row['site_uuid'], (int) $row['order_id'] ) ) { return array( 'state' => 'unknown' ); }
		$result = array( 'state' => (string) $row['state'] );
		if ( 'created' !== $row['state'] ) { return $result; }
		$hosts = json_decode( (string) $row['payment_hosts'], true, 8 );
		$hosts = is_array( $hosts ) && is_array( $hosts['hosts'] ?? null ) ? $hosts['hosts'] : array();
		$trust = array( 'gateway' => (string) $row['gateway'], 'payment_hosts' => $hosts );
		if ( ( $row['test_mode'] && 'production' === wp_get_environment_type() ) || ! Settings::payment_url( (string) $row['checkout_url'], $trust ) ) {
			self::host_alert( $row, (string) $row['checkout_url'], $trust );
			return array( 'state' => 'unknown' );
		}
		$result['url'] = (string) $row['checkout_url'];
		$result['ref'] = (string) $row['ref'];
		return $result;
	}

	/**
	 * 收单方把付款页放到了名单外的域名上：开一条写明怎么处理的提醒。
	 * 同一个域名只开一条，加进名单后新订单自动恢复。
	 */
	private static function host_alert( array $row, string $url, array $trust ): void {
		try {
			$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
			if ( '' === $host || ! preg_match( '/\A[a-z0-9.-]{1,253}\z/', $host ) ) { return; }
			$trusted = array_map( 'strtolower', (array) $trust['payment_hosts'] );
			$gateway = strtolower( (string) wp_parse_url( (string) $trust['gateway'], PHP_URL_HOST ) );
			if ( in_array( $host, $trusted, true ) || $host === $gateway ) { return; }
			if ( ! class_exists( '\PeptideHq\Alerts' ) ) { return; }
			\PeptideHq\Alerts::raise( 0, 'payment', 'ultipay-host:' . $host, sprintf(
				'收单方把 Ultipay 的付款页放到了 %1$s，这个域名不在「可信收银台域名」里，顾客会看到支付会话未确认。处理：总后台 → Ultipay 收款 → 可信收银台域名，加上 %1$s，之后的订单自动恢复。付款 %2$s 需要人工核对。',
				$host, (string) $row['ref']
			) );
		} catch ( \Throwable $ignored ) { /* 提醒失败不能影响收款。 */ }
	}

	/** 发给收单方的商户订单号：`u-<店铺>-<订单>-<第几次>`，同商户内唯一。 */
	private static function new_ref( int $site_id, int $order_id, int $attempt ): string {
		return 'u-' . $site_id . '-' . $order_id . '-' . $attempt;
	}

	public static function notify_url(): string {
		$config = Settings::load();
		return '' !== $config['notify_token'] ? Notify::url( $config['notify_token'] ) : '';
	}

	/** 回调入口要回纯文本，不要 REST 的 JSON 包装。 */
	public static function serve_notification( $served, $result, $request, $server ) {
		if ( '/' . Protocol::NS . Notify::ROUTE !== $request->get_route() ) { return $served; }
		if ( ! headers_sent() ) {
			header( 'Content-Type: text/plain; charset=UTF-8' );
			header( 'Cache-Control: no-store, private' );
			header( 'X-Robots-Tag: noindex, nofollow' );
		}
		$data = $result->get_data();
		echo is_string( $data ) ? $data : 'notification_not_accepted';
		return true;
	}

	/** 把已保存的结果回写给店铺。只投递已经存下来的事件，不会重新创建支付。 */
	public static function relay_pending( int $limit = 10 ): int {
		$count = 0;
		foreach ( Hub_Store::pending( $limit ) as $candidate ) {
			$event = Hub_Store::claim_delivery( (string) $candidate['event_id'] );
			if ( ! $event ) { continue; }
			++$count;
			try {
				$row = Hub_Store::get( (string) $event['ref'] );
				$site = $row ? \PeptideHq\Sites::get( (int) $row['site_id'] ) : null;
				if ( ! $row || ! $site || ! hash_equals( (string) $row['site_uuid'], (string) $site['uuid'] ) ) {
					Hub_Store::delivery_result( (string) $event['event_id'], 'review', 'review', 'store_identity_changed' );
					continue;
				}
				if ( class_exists( '\PeptideHq\Site_Lifecycle' ) && ! \PeptideHq\Site_Lifecycle::active( (int) $site['id'] ) ) {
					// 保留账目，不回写给已下线或已被复用的主机。
					Hub_Store::delivery_result( (string) $event['event_id'], 'pending', '', 'store_retained' );
					continue;
				}
				$key = \PeptideHq\Sites::key( (int) $site['id'] );
				$data = array(
					'event_id' => (string) $event['event_id'],
					'reference' => (string) $row['local_reference'],
					'status' => (string) $event['status'],
					'checkout_id' => (string) $event['checkout_id'],
					'amount' => (string) $row['amount'],
					'currency' => (string) $row['currency'],
				);
				$data['sign'] = hash_hmac( 'sha256', Protocol::json( $data ), Protocol::event_key( $key ) );
				$result = Protocol::request( Protocol::base_url( \PeptideHq\Site_Urls::management( $site ) ), $key, (string) $site['uuid'], Protocol::EVENT, $data, 15 );
				if ( true !== ( $result['accepted'] ?? null ) || ! in_array( $result['disposition'] ?? '', array( 'paid', 'review' ), true ) ) { throw new \RuntimeException( 'store_not_confirmed' ); }
				Hub_Store::delivery_result( (string) $event['event_id'], 'delivered', (string) $result['disposition'] );
				Hub_Store::log( (string) $row['ref'], 'relay', '店铺已回写：' . (string) $result['disposition'] );
			} catch ( \Throwable $error ) {
				Hub_Store::delivery_result( (string) $event['event_id'], 'pending', '', 'store_unavailable' );
			}
		}
		Protocol::purge_nonces();
		return $count;
	}
}
