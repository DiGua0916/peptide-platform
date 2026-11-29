<?php
/** The HQ owns provider credentials, session creation and durable result delivery. */
namespace VialCove\Panapay;
defined( 'ABSPATH' ) || exit;

final class Hub {
	public const CRON = 'pc_panapay_hub_relay';
	private static array $auth = array();
	public static function register_hooks(): void {
		Payment_Return_View::register_hooks();
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
		add_filter( 'rest_pre_serve_request', array( self::class, 'serve_notification' ), 10, 4 );
		add_filter( 'cron_schedules', static function ( $s ) { $s['pc_pay_minute'] = array( 'interval' => 60, 'display' => 'Payment result delivery' ); return $s; } );
		add_action( self::CRON, array( self::class, 'retry_pending' ) );
		add_action( 'admin_init', static function () {
			if ( current_user_can( 'manage_options' ) && ! Hub_Store::installed() ) { Hub_Store::install(); }
		} );
		if ( Hub_Store::installed() && ! wp_next_scheduled( self::CRON ) ) { wp_schedule_event( time() + 60, 'pc_pay_minute', self::CRON ); }
	}
	public static function routes(): void {
		foreach ( array( '/hub/config' => 'configuration', '/hub/methods' => 'methods', '/hub/session' => 'create', '/hub/session/status' => 'status' ) as $route => $method ) {
			register_rest_route( Hub_Protocol::NS, $route, array( 'methods' => 'POST', 'permission_callback' => array( self::class, 'permission' ), 'callback' => array( self::class, $method ) ) );
		}
		register_rest_route( Hub_Protocol::NS, '/hub/notify', array( 'methods' => 'POST', 'permission_callback' => '__return_true', 'callback' => array( self::class, 'notify' ) ) );
		// Ultipay 的回调报文、签名和事件名都和原协议不同，单独一个入口，互不影响。
		register_rest_route( Hub_Protocol::NS, Ultipay_Notify::ROUTE, array( 'methods' => 'POST', 'permission_callback' => '__return_true', 'callback' => array( Ultipay_Notify::class, 'handle' ) ) );
		register_rest_route( Hub_Protocol::NS, '/hub/return', array( 'methods' => 'GET', 'permission_callback' => '__return_true', 'callback' => array( self::class, 'returned' ) ) );
	}
	public static function permission( \WP_REST_Request $request ) {
		try {
			if ( ! Hub_Store::installed() ) { throw new Protocol_Error( 'payment_center_unavailable', 503 ); }
			$uuid = (string) $request->get_header( 'x_pc_pay_store' );
			if ( ! preg_match( '/^[a-zA-Z0-9_-]{16,64}$/D', $uuid ) ) { throw new Protocol_Error( 'store_not_authorized', 401 ); }
			$matches = array_filter( \PeptideHq\Sites::all(), static fn( $s ) => $s['uuid'] === $uuid );
			if ( count( $matches ) !== 1 ) { throw new Protocol_Error( 'store_not_authorized', 401 ); }
			$site = reset( $matches ); $key = \PeptideHq\Sites::key( $site['id'] );
			$verified = Hub_Protocol::verify_request( $request, $key, $uuid );
			self::$auth[ spl_object_id( $request ) ] = array( 'site' => $site, 'key' => $key, 'nonce' => $verified['nonce'] );
			return true;
		} catch ( \Throwable $e ) { return self::error( $e ); }
	}
	private static function auth( \WP_REST_Request $request ): array {
		$a = self::$auth[ spl_object_id( $request ) ] ?? null;
		if ( ! is_array( $a ) ) { throw new Protocol_Error( 'store_not_authorized', 401 ); }
		return $a;
	}
	private static function error( \Throwable $e ): \WP_Error {
		$status = $e instanceof Protocol_Error ? $e->getCode() : 503;
		if ( ! in_array( $status, array( 400, 401, 403, 404, 409, 413, 503 ), true ) ) { $status = 503; }
		return new \WP_Error( 'payment_center_unavailable', 'Payment request could not be accepted. Please contact the store before paying again.', array( 'status' => $status ) );
	}
	public static function configuration( \WP_REST_Request $request ) {
		try { $a = self::auth( $request ); return Hub_Protocol::response( Hub_Accounts::legacy_policy( $a['site']['id'] ), $a['nonce'], $a['key'] ); }
		catch ( \Throwable $e ) { return self::error( $e ); }
	}
	public static function methods( \WP_REST_Request $request ) {
		try { $a = self::auth( $request ); return Hub_Protocol::response( Hub_Accounts::policy( $a['site']['id'] ), $a['nonce'], $a['key'] ); }
		catch ( \Throwable $e ) { return self::error( $e ); }
	}
	private static function account_id( $value ): string {
		if ( ! is_string( $value ) || ! preg_match( '/^(?:default|[a-f0-9]{32})$/D', $value ) ) { throw new Protocol_Error( 'invalid_payment_account', 400 ); }
		return $value;
	}
	/** Explicit provider identifiers are scoped to one account and registered store identity. */
	private static function provider_site( array $site, string $account ): string {
		$public_url = Hub_Urls::public_url( $site );
		$settings = get_option( 'pc_panapay_provider_site_bindings', null );
		if ( null === $settings ) { return $public_url; }
		if ( ! is_array( $settings ) || count( $settings ) !== 2 || array_diff( array_keys( $settings ), array( 'version', 'bindings' ) )
			|| 1 !== ( $settings['version'] ?? null ) || ! is_array( $settings['bindings'] ?? null ) ) { throw new Protocol_Error( 'provider_site_invalid', 503 ); }
		$key = $account . ':' . ( $site['uuid'] ?? '' );
		if ( ! array_key_exists( $key, $settings['bindings'] ) ) { return $public_url; }
		$binding = $settings['bindings'][ $key ];
		$public_host = wp_parse_url( $public_url, PHP_URL_HOST );
		$bare_domain = '/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?\z/';
		// 结构坏了（字段缺失、site_id 对不上别家）——这是真出事了，永远不自动修。
		if ( ! is_array( $binding ) || count( $binding ) !== 3 || array_diff( array_keys( $binding ), array( 'site_id', 'public_host', 'provider_site' ) )
			|| ! is_int( $binding['site_id'] ?? null ) || $binding['site_id'] < 1 || $binding['site_id'] !== ( $site['id'] ?? null )
			|| ! is_string( $public_host ) || ! is_string( $binding['public_host'] ?? null )
			|| ! is_string( $binding['provider_site'] ?? null ) || strlen( $binding['provider_site'] ) > 253 || ! preg_match( $bare_domain, $binding['provider_site'] ) ) {
			Provider_Bindings::stuck( $site, $account, is_string( $public_host ) ? $public_host : '', 'structure' );
			throw new Protocol_Error( 'provider_site_invalid', 503 );
		}
		if ( $public_host === $binding['public_host']
			&& ( $public_host === $binding['provider_site'] || str_ends_with( $public_host, '.' . $binding['provider_site'] ) ) ) {
			Provider_Bindings::clear( (int) $site['id'], $account );
			return $binding['provider_site'];
		}
		// 域名变了。只有总后台自己认过这个新域名才自动跟上（见 Provider_Bindings）。
		$healed = Provider_Bindings::heal( $site, $account, $binding, $public_host );
		if ( null !== $healed ) {
			Provider_Bindings::clear( (int) $site['id'], $account );
			return $healed['provider_site'];
		}
		Provider_Bindings::stuck( $site, $account, $public_host, 'unauthorized' );
		throw new Protocol_Error( 'provider_site_invalid', 503 );
	}
	private static function payload( array $p, array $site ): array {
		$allowed = array( 'order_id', 'currency', 'amount', 'email', 'phone', 'ip', 'accept_language', 'user_agent', 'return_url', 'products' );
		foreach ( array( 'billing', 'shipping' ) as $type ) {
			foreach ( array( 'firstname', 'lastname', 'company', 'address_1', 'address_2', 'postcode', 'city', 'state', 'country' ) as $field ) { $allowed[] = $type . '_' . $field; }
		}
		$p = array_intersect_key( $p, array_flip( $allowed ) );
		foreach ( $allowed as $key ) {
			if ( 'products' === $key ) { continue; }
			if ( ! is_string( $p[ $key ] ?? null ) || strlen( $p[ $key ] ) > ( 'return_url' === $key ? 4096 : 1024 ) || preg_match( '/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $p[ $key ] ) ) { throw new Protocol_Error( 'invalid_order', 400 ); }
		}
		Session_Service::parse_reference( $p['order_id'] );
		if ( ! preg_match( '/^[A-Z]{3}$/D', $p['currency'] ) || ! preg_match( '/^[0-9]{1,14}(?:\.[0-9]{1,8})?$/D', $p['amount'] )
			|| (float) $p['amount'] <= 0 || ! is_email( $p['email'] ) || '' === trim( $p['phone'] ) ) { throw new Protocol_Error( 'invalid_order', 400 ); }
		foreach ( array( 'billing', 'shipping' ) as $type ) {
			foreach ( array( 'firstname', 'lastname', 'address_1', 'city', 'country' ) as $field ) {
				if ( '' === trim( $p[ $type . '_' . $field ] ) ) { throw new Protocol_Error( 'invalid_order', 400 ); }
			}
			if ( ! preg_match( '/^[A-Z]{2}$/D', $p[ $type . '_country' ] ) ) { throw new Protocol_Error( 'invalid_order', 400 ); }
		}
		$p['return_url'] = Hub_Urls::return_url( $p['return_url'], $site, $p['order_id'] );
		if ( ! is_array( $p['products'] ?? null ) || ! $p['products'] || count( $p['products'] ) > 100 ) { throw new Protocol_Error( 'invalid_order', 400 ); }
		foreach ( $p['products'] as &$item ) {
			if ( ! is_array( $item ) ) { throw new Protocol_Error( 'invalid_order', 400 ); }
			$item = array_intersect_key( $item, array_flip( array( 'name', 'quantity', 'price', 'total', 'image', 'url' ) ) );
			foreach ( array( 'name', 'price', 'total', 'image', 'url' ) as $key ) {
				if ( ! is_string( $item[ $key ] ?? null ) || strlen( $item[ $key ] ) > 2048 ) { throw new Protocol_Error( 'invalid_order', 400 ); }
			}
			foreach ( array( 'price', 'total' ) as $key ) { if ( ! preg_match( '/^[0-9]{1,14}(?:\.[0-9]{1,8})?$/D', $item[ $key ] ) ) { throw new Protocol_Error( 'invalid_order', 400 ); } }
			if ( ! is_numeric( $item['quantity'] ?? null ) || ! is_finite( (float) $item['quantity'] ) || $item['quantity'] <= 0 || $item['quantity'] > 100000 ) { throw new Protocol_Error( 'invalid_order', 400 ); }
		} unset( $item );
		return $p;
	}
	public static function create( \WP_REST_Request $request ) {
		try {
			$a = self::auth( $request ); $site = $a['site']; $input = $request->get_json_params();
			if ( ! is_array( $input ) ) { throw new Protocol_Error( 'invalid_order', 400 ); }
			$account = self::account_id( array_key_exists( 'account_id', $input ) ? $input['account_id'] : 'default' );
			try { $config = Hub_Accounts::load( $account ); }
			catch ( \InvalidArgumentException $error ) { throw new Protocol_Error( 'store_payment_disabled', 403 ); }
			$allowed = $config['all_sites'] || in_array( $site['id'], $config['sites'], true );
			$protocol = 'ultipay' === ( $config['protocol'] ?? '' ) ? 'ultipay' : 'panapay';
			// Ultipay 建单不验签，没有签名密钥；它必须有的是回调入口 token。
			$credential = 'ultipay' === $protocol ? (string) ( $config['notify_token'] ?? '' ) : (string) $config['secret'];
			if ( ! $allowed || ! $config['enabled'] || $config['archived'] || '' === $config['gateway'] || '' === $config['mchid'] || '' === $credential ) { throw new Protocol_Error( 'store_payment_disabled', 403 ); }
			if ( ( $config['test_mode'] && 'production' === wp_get_environment_type() ) || ( ! $config['test_mode'] && ( 'https' !== wp_parse_url( home_url(), PHP_URL_SCHEME ) || 'https' !== wp_parse_url( Hub_Urls::management( $site ), PHP_URL_SCHEME ) || 'https' !== wp_parse_url( Hub_Urls::public_url( $site ), PHP_URL_SCHEME ) ) ) ) { throw new Protocol_Error( 'environment_not_ready', 503 ); }
			$p = self::payload( $input, $site );
			// 商户站点绑定只对原协议有意义：那个协议要把店铺域名作为商户站点发给收单方。
			// Ultipay 的请款里没有这个字段，商户身份完全由总后台保存的商户号决定，所以不套这道检查。
			$provider_site = 'ultipay' === $protocol ? '' : self::provider_site( $site, $account );
			$reference = $p['order_id']; $parsed = Session_Service::parse_reference( $reference );
			$legacy_hash = hash( 'sha256', Hub_Protocol::json( $p ) );
			$hash = hash( 'sha256', Hub_Protocol::json( array( 'account_id' => $account, 'payload' => $p ) ) );
			// A completed central order can never acquire a new provider session.
			$summary = self::has_success( $site['id'], $site['uuid'], $parsed['order_id'] );
			if ( $summary ) { throw new Protocol_Error( 'order_already_confirmed', 409 ); }
			$ref = self::new_ref( (int) $site['id'], (int) $parsed['order_id'] ); $token = bin2hex( random_bytes( 24 ) );
			$record = array( 'ref' => $ref, 'site_id' => $site['id'], 'site_uuid' => $site['uuid'], 'order_id' => $parsed['order_id'], 'local_reference' => $reference, 'account_id' => $account,
				'request_hash' => $hash, 'state' => 'creating', 'owner_token' => bin2hex( random_bytes( 16 ) ), 'amount' => $p['amount'], 'currency' => $p['currency'],
				// 这次付款用来核验收单方通知的凭据：原协议是 HMAC 签名密钥，Ultipay 是平台公钥。
				// 两种都冻结在这笔付款上，账户之后改了也不影响在途付款。
				'secret_box' => Crypto::encrypt( 'ultipay' === $protocol ? (string) ( $config['platform_key'] ?? '' ) : $config['secret'], 'hub-provider' ), 'link_key_box' => Crypto::encrypt( Hub_Protocol::event_key( $a['key'] ), 'hub-link' ),
				'scope_hash' => hash( 'sha256', $config['gateway'] . '|' . $config['mchid'] ), 'checkout_box' => '',
				'hosts_box' => Crypto::encrypt( Hub_Protocol::json( array( 'gateway' => $config['gateway'], 'payment_hosts' => $config['payment_hosts'], 'protocol' => $protocol, 'mchid' => $config['mchid'] ) ), 'hub-hosts' ),
				'return_box' => Crypto::encrypt( $p['return_url'], 'hub-return' ),
				'return_token_hash' => hash( 'sha256', $token ), 'type' => '', 'test_mode' => $config['test_mode'] ? 1 : 0, 'created_at' => time(), 'updated_at' => time() );
			$reserved = Hub_Store::reserve( $record, $legacy_hash );
			if ( $reserved['winner'] && 'ultipay' === $protocol ) {
				// Ultipay：JSON 建单，不签名、不传通知地址（回调地址在收单方后台配），也没有返回地址参数。
				// 顾客付完留在收单方页面，订单只认回调——这是协议本身的限制，不要在这里造参数。
				$p['order_id'] = $ref;
				$p['customer_id'] = Ultipay_Client::customer_id( (string) $site['uuid'], (string) $p['email'] );
				$response = Ultipay_Client::create( $p, $config );
				if ( 'created' === ( $response['state'] ?? '' ) ) { $response['type'] = 'redirect'; }
				Hub_Details::record( $ref, 'create', 'created' === ( $response['state'] ?? '' )
					? ( ! empty( $response['need_registration'] ) ? '已建请款（需补登记）' : '已建请款' )
					: ( 'failed' === ( $response['state'] ?? '' ) ? '创建失败' : '创建结果待核对' ), Ultipay_Client::$last );
				Hub_Store::finish_create( $record, $response );
			} elseif ( $reserved['winner'] ) {
				$p['site'] = $provider_site; $p['order_id'] = $ref;
				$p['notify_url'] = add_query_arg( 'rest_route', '/' . Hub_Protocol::NS . '/hub/notify', home_url( '/' ) );
				$p['return_url'] = add_query_arg( array( 'rest_route' => '/' . Hub_Protocol::NS . '/hub/return', 'reference' => $ref, 'token' => $token ), home_url( '/' ) );
				$p['mchid'] = $config['mchid']; $p['tag'] = $config['tag']; $p['mode'] = $config['mode']; $p['platform_id'] = 6;
				$p['sign'] = Signature::generate( array_intersect_key( $p, array_flip( array( 'mchid', 'currency', 'amount', 'site', 'order_id' ) ) ), $config['secret'] );
				$response = Provider_Client::create( $p, $config );
				// 付款方式可指定收银台打开方式；结果随这次付款保存，之后改设置不影响它。
				$display = Hub_Accounts::display( $config['display'] ?? 'auto' );
				if ( 'created' === ( $response['state'] ?? '' ) && 'auto' !== $display ) { $response['type'] = $display; }
				if ( 'created' !== ( $response['state'] ?? '' ) ) { Hub_Details::record( $ref, 'create', 'failed' === ( $response['state'] ?? '' ) ? '创建失败' : '创建结果待核对', Provider_Client::$last ); }
				Hub_Store::finish_create( $record, $response );
			}
			$row = Hub_Store::find( $site['id'], $reference );
			return Hub_Protocol::response( self::session( $row ), $a['nonce'], $a['key'] );
		} catch ( \Throwable $e ) { return self::error( $e ); }
	}
	private static function has_success( int $site, string $uuid, int $order ): bool {
		$db = Database::open(); $a = Hub_Store::table( 'attempts' ); $e = Hub_Store::table( 'events' );
		try {
			$v = $db->get_var( $db->prepare( "SELECT e.event_id FROM {$e} e INNER JOIN {$a} a ON a.ref=e.ref WHERE a.site_id=%d AND a.site_uuid=%s AND a.order_id=%d AND e.status='SUCCEEDED' LIMIT 1", $site, $uuid, $order ) );
			if ( '' !== (string) $db->last_error ) { throw new \RuntimeException( 'hub_storage_unavailable' ); }
			return $v !== null;
		} finally { $db->close(); }
	}
	private static function session( ?array $row ): array {
		if ( ! $row ) { throw new Protocol_Error( 'payment_not_found', 404 ); }
		$account = self::account_id( $row['account_id'] ?? 'default' );
		if ( self::has_success( (int) $row['site_id'], $row['site_uuid'], (int) $row['order_id'] ) ) { return array( 'state' => 'unknown', 'account_id' => $account ); }
		$result = array( 'state' => $row['state'], 'account_id' => $account );
		// 店主 2026-11-11：店铺订单号显示成 pp 的订单 id（hang-…），随回复带给店铺。
		if ( is_string( $row['ref'] ?? null ) && preg_match( '/\A(?:PH[a-f0-9]{32}|hang-[0-9]{1,13})\z/D', $row['ref'] ) ) { $result['pp_ref'] = $row['ref']; }
		if ( 'created' === $row['state'] ) {
			$url = Crypto::decrypt( $row['checkout_box'], 'hub-checkout' );
			$trust = self::checkout_trust( $row );
			if ( Configuration::payment_url( $url, $trust ) && ! ( $row['test_mode'] && 'production' === wp_get_environment_type() ) ) {
				$result['type'] = $row['type']; $result['url'] = $url;
				// Publish the same immutable policy that authorized this session, never
				// today's account settings or a host inferred from the returned URL.
				if ( is_string( $row['hosts_box'] ?? null ) && '' !== $row['hosts_box'] ) {
					$result['checkout_policy'] = self::session_policy( $row, $trust );
				}
				self::host_alert_clear( $url );
			} else { $result['state'] = 'unknown'; self::host_alert( $row, $url, $trust ); }
		}
		return $result;
	}
	/**
	 * 收单方把付款页放到了名单外的域名（2026-11-09 主店事故）：记进中枢明细，并在总后台开一条「支付通道提醒」，
	 * 写明是哪个账户、哪个域名、怎么处理。同一域名只开一条，加进名单后自动恢复。
	 */
	private static function host_alert( array $row, string $url, array $trust ): void {
		try {
			$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
			if ( '' === $host || ! preg_match( '/\A[a-z0-9.-]{1,253}\z/', $host ) ) { return; }
			$trusted = array_map( 'strtolower', (array) ( $trust['payment_hosts'] ?? array() ) );
			$gateway = strtolower( (string) wp_parse_url( (string) ( $trust['gateway'] ?? '' ), PHP_URL_HOST ) );
			if ( in_array( $host, $trusted, true ) || $host === $gateway ) { return; } // 不是域名问题（比如 http、带端口），不在这里提醒。
			$account = Hub_Accounts::load( self::account_id( $row['account_id'] ?? 'default' ) );
			$name    = (string) ( $account['account_name'] ?: $account['title'] ?: '支付账户' );
			Hub_Details::record( (string) $row['ref'], 'create', '收银台域名不在名单', array( 'host' => $host, 'account' => $name, 'order_id' => $row['order_id'] ?? '' ) );
			if ( class_exists( '\PeptideHq\Alerts' ) ) {
				\PeptideHq\Alerts::raise( 0, 'payment', 'host:' . $host, sprintf( '收单方把「%1$s」的付款页放到了 %2$s，这个域名不在收银台域名名单里，顾客付款会提示“支付会话未确认”。处理：总后台 → 支付账户 → %1$s → 收银台域名，加上 %2$s 即可，之后的订单自动恢复。', $name, $host ) );
			}
		} catch ( \Throwable $ignored ) { /* 提醒失败不能影响支付流程。 */ }
	}
	/** 这个域名的付款页已被放行：把它的「支付通道提醒」标记为已恢复。 */
	private static function host_alert_clear( string $url ): void {
		try {
			if ( ! class_exists( '\PeptideHq\Alerts' ) || ! class_exists( '\PeptideHq\Db' ) ) { return; }
			$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
			if ( '' === $host ) { return; }
			global $wpdb;
			$t    = \PeptideHq\Db::table( 'alerts' );
			$open = (array) $wpdb->get_col( "SELECT ref FROM {$t} WHERE site_id = 0 AND type = 'payment' AND resolved = 0" ); // phpcs:ignore
			if ( ! in_array( 'host:' . $host, $open, true ) ) { return; }
			\PeptideHq\Alerts::resolve( 0, 'payment', array_values( array_diff( $open, array( 'host:' . $host ) ) ) );
		} catch ( \Throwable $ignored ) { /* 同上。 */ }
	}
	private static function session_policy( array $row, array $trust ): array {
		$reference = $row['local_reference'] ?? null;
		if ( ! is_string( $reference ) ) { throw new \RuntimeException( 'hub_checkout_trust_unavailable' ); }
		Session_Service::parse_reference( $reference );
		$hosts = $trust['payment_hosts'];
		if ( ! array_is_list( $hosts ) || count( $hosts ) !== count( array_unique( $hosts, SORT_REGULAR ) ) ) {
			throw new \RuntimeException( 'hub_checkout_trust_unavailable' );
		}
		$gateway_host = wp_parse_url( $trust['gateway'], PHP_URL_HOST );
		if ( ! is_string( $gateway_host ) || '' === $gateway_host ) { throw new \RuntimeException( 'hub_checkout_trust_unavailable' ); }
		if ( ! in_array( $gateway_host, $hosts, true ) ) { $hosts[] = $gateway_host; }
		if ( ! $hosts || count( $hosts ) > 32 ) { throw new \RuntimeException( 'hub_checkout_trust_unavailable' ); }
		foreach ( $hosts as $host ) {
			if ( ! is_string( $host ) || strlen( $host ) > 253 || false !== filter_var( $host, FILTER_VALIDATE_IP )
				|| 1 !== preg_match( '/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?\z/', $host ) ) {
				throw new \RuntimeException( 'hub_checkout_trust_unavailable' );
			}
		}
		return array( 'version' => 1, 'reference' => $reference, 'payment_hosts' => $hosts );
	}
	private static function checkout_trust( array $row ): array {
		if ( is_string( $row['hosts_box'] ?? null ) && '' !== $row['hosts_box'] ) {
			$trust = json_decode( Crypto::decrypt( $row['hosts_box'], 'hub-hosts' ), true, 8, JSON_THROW_ON_ERROR );
			if ( ! is_array( $trust ) || array_diff( array_keys( $trust ), array( 'gateway', 'payment_hosts', 'protocol', 'mchid' ) )
				|| ! is_string( $trust['gateway'] ?? null ) || ! is_array( $trust['payment_hosts'] ?? null ) ) { throw new \RuntimeException( 'hub_checkout_trust_unavailable' ); }
			return $trust;
		}
		if ( 'default' !== self::account_id( $row['account_id'] ?? 'default' ) ) { throw new \RuntimeException( 'hub_checkout_trust_unavailable' ); }
		// Only singleton attempts created before schema 3 may lack a host snapshot.
		return Hub_Accounts::load( 'default' );
	}
	/**
	 * 发给支付方的订单号（店主 2026-11-11）：hang-数字，总长不超过 18 位。
	 * 数字 = 店铺编号（两位）+ 店铺订单号 + 第几次发起付款（两位），如阳 #11892 第一次 → hang-131189201。
	 * 以前的 PH… 订单号保持不变。
	 */
	private static function new_ref( int $site_id, int $order_id ): string {
		global $wpdb;
		$t     = Hub_Store::table( 'attempts' );
		$tries = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE site_id=%d AND order_id=%d", $site_id, $order_id ) );
		for ( $n = $tries + 1; $n < $tries + 50; $n++ ) {
			$ref = 'hang-' . str_pad( (string) $site_id, 2, '0', STR_PAD_LEFT ) . $order_id . str_pad( (string) $n, 2, '0', STR_PAD_LEFT );
			if ( strlen( $ref ) <= 18 && ! Hub_Store::get( $ref ) ) {
				return $ref;
			}
		}
		do {
			$ref = 'hang-' . random_int( 1, 9 ) . str_pad( (string) random_int( 0, 999999999999 ), 12, '0', STR_PAD_LEFT );
		} while ( Hub_Store::get( $ref ) );
		return $ref;
	}
	public static function status( \WP_REST_Request $request ) {
		try {
			$a = self::auth( $request ); $p = $request->get_json_params(); $ref = $p['reference'] ?? null;
			if ( ! is_string( $ref ) ) { throw new Protocol_Error( 'invalid_reference', 400 ); }
			$row = Hub_Store::find( $a['site']['id'], $ref );
			if ( ! $row || ! hash_equals( $row['site_uuid'], $a['site']['uuid'] ) ) { throw new Protocol_Error( 'payment_not_found', 404 ); }
			return Hub_Protocol::response( self::session( $row ), $a['nonce'], $a['key'] );
		} catch ( \Throwable $e ) { return self::error( $e ); }
	}
	public static function notify( \WP_REST_Request $request ): \WP_REST_Response {
		try {
			if ( strlen( $request->get_body() ) > 8192 ) { throw new Protocol_Error( 'invalid_notification', 413 ); }
			// The live provider sends JSON notifications; keep legacy form callbacks too.
			// Select one declared body format, never merge query/form/JSON parameters.
			$p = $request->is_json_content_type() ? $request->get_json_params() : $request->get_body_params();
			if ( ! is_array( $p ) ) { throw new Protocol_Error( 'invalid_notification', 400 ); }
			foreach ( array( 'order_number', 'status', 'transaction_id', 'sign' ) as $key ) { if ( ! is_string( $p[ $key ] ?? null ) || strlen( $p[ $key ] ) > 512 ) { throw new Protocol_Error( 'invalid_notification', 400 ); } }
			if ( ! in_array( $p['status'], array( 'SUCCEEDED', 'FAILED' ), true ) || ! preg_match( '/^[\x21-\x7e]{0,512}$/D', $p['transaction_id'] ) || ( 'SUCCEEDED' === $p['status'] && '' === $p['transaction_id'] ) ) { throw new Protocol_Error( 'invalid_notification', 400 ); }
			$row = Hub_Store::get( $p['order_number'] );
			if ( ! $row || ( $row['test_mode'] && 'production' === wp_get_environment_type() ) || ! Signature::verify( array_intersect_key( $p, array_flip( array( 'order_number', 'status', 'transaction_id' ) ) ), $p['sign'], Crypto::decrypt( $row['secret_box'], 'hub-provider' ) ) ) { throw new Protocol_Error( 'invalid_notification', 400 ); }
			Hub_Details::record( (string) $row['ref'], 'notify', $p['status'], $p );
			Hub_Store::receive( $row, $p['status'], $p['transaction_id'] );
			// Cron/system scheduler reads the durable outbox; no outbound call while returning vendor ACK.
			return new \WP_REST_Response( 'ok', 200 );
		} catch ( \Throwable $e ) { return new \WP_REST_Response( 'notification_not_accepted', $e instanceof Protocol_Error ? $e->getCode() : 503 ); }
	}
	public static function serve_notification( $served, $result, $request, $server ) {
		if ( ! in_array( $request->get_route(), array( '/' . Hub_Protocol::NS . '/hub/notify', '/' . Hub_Protocol::NS . Ultipay_Notify::ROUTE ), true ) ) { return $served; }
		if ( ! headers_sent() ) { header( 'Content-Type: text/plain; charset=UTF-8' ); header( 'Cache-Control: no-store, private' ); header( 'X-Robots-Tag: noindex, nofollow' ); }
		$data = $result->get_data(); echo is_string( $data ) ? $data : 'notification_not_accepted';
		return true;
	}
	public static function retry_pending( int $limit = 10 ): int {
		$count = 0;
		foreach ( Hub_Store::pending( $limit ) as $candidate ) {
			$event = Hub_Store::claim_delivery( $candidate['event_id'] ); if ( ! $event ) { continue; } ++$count;
			try {
				$row = Hub_Store::get( $event['ref'] ); $site = $row ? \PeptideHq\Sites::get( (int) $row['site_id'] ) : null;
				if ( ! $row || ! $site || ! hash_equals( $row['site_uuid'], $site['uuid'] ) ) { Hub_Store::delivery_result( $event['event_id'], 'review', 'review', 'store_identity_changed' ); continue; }
				if ( class_exists( '\PeptideHq\Site_Lifecycle' ) && ! \PeptideHq\Site_Lifecycle::active( (int) $site['id'] ) ) {
					// Keep the frozen accounting record; never relay it to an offline or reused host.
					$lifecycle = \PeptideHq\Site_Lifecycle::record( (int) $site['id'] );
					$purged = 'purged' === ( $lifecycle['state'] ?? '' );
					Hub_Store::delivery_result( $event['event_id'], $purged ? 'review' : 'pending', $purged ? 'review' : '', $purged ? 'store_purged' : 'store_retained' ); continue;
				}
				$transaction = Crypto::decrypt( $event['transaction_box'], 'hub-transaction' );
				$data = array( 'order_number' => $row['local_reference'], 'status' => $event['status'], 'transaction_id' => $transaction );
				$data['sign'] = Signature::generate( $data, Crypto::decrypt( $row['link_key_box'], 'hub-link' ) ); $data['event_id'] = $event['event_id'];
				$data['account_id'] = self::account_id( $row['account_id'] ?? 'default' );
				$result = Hub_Protocol::request( Hub_Urls::management( $site ), \PeptideHq\Sites::key( $site['id'] ), $site['uuid'], Hub_Protocol::EVENT, $data, 15 );
				if ( true !== ( $result['accepted'] ?? null ) || ! in_array( $result['disposition'] ?? '', array( 'paid', 'failed', 'review' ), true ) ) { throw new \RuntimeException( 'store_not_confirmed' ); }
				Hub_Store::delivery_result( $event['event_id'], 'delivered', $result['disposition'] );
			} catch ( \Throwable $e ) { Hub_Store::delivery_result( $event['event_id'], 'pending', '', 'store_unavailable' ); }
		}
		return $count;
	}
	public static function returned( \WP_REST_Request $request ) {
		$validated_store_home = null;
		$row = null; $site = null;
		try {
			$p = $request->get_query_params();
			foreach ( array( 'reference', 'token' ) as $key ) { if ( ! is_string( $p[ $key ] ?? null ) || strlen( $p[ $key ] ) > 512 ) { throw new Protocol_Error( 'invalid_return', 400 ); } }
			$row = Hub_Store::get( $p['reference'] );
			if ( ! $row || time() - (int) $row['created_at'] > 7 * DAY_IN_SECONDS || ! hash_equals( $row['return_token_hash'], hash( 'sha256', $p['token'] ) )
				) { throw new Protocol_Error( 'invalid_return', 400 ); }
			Hub_Details::record( (string) $row['ref'], 'return', is_string( $p['status'] ?? null ) ? $p['status'] : '', array_diff_key( $p, array( 'token' => true, 'reference' => true, 'rest_route' => true ) ) );
			$site = \PeptideHq\Sites::get( (int) $row['site_id'] );
			if ( ! $site || ! hash_equals( $row['site_uuid'], $site['uuid'] ) ) { throw new Protocol_Error( 'store_not_found', 400 ); }
			if ( class_exists( '\PeptideHq\Site_Lifecycle' ) && ! \PeptideHq\Site_Lifecycle::active( (int) $site['id'] ) ) { throw new Protocol_Error( 'store_retained', 409 ); }
			// The browser binding may offer the registered home; it never authenticates payment.
			$validated_store_home = Hub_Urls::public_url( $site );
			foreach ( array( 'status', 'transaction_id', 'sign' ) as $key ) { if ( ! is_string( $p[ $key ] ?? null ) || strlen( $p[ $key ] ) > 512 ) { throw new Protocol_Error( 'invalid_return', 400 ); } }
			if ( ! in_array( $p['status'], array( 'SUCCEEDED', 'FAILED' ), true ) || ! preg_match( '/^[\x21-\x7e]{0,512}$/D', $p['transaction_id'] ) || ( $p['status'] === 'SUCCEEDED' && '' === $p['transaction_id'] )
				|| ! Signature::verify( array( 'transaction_id' => $p['transaction_id'], 'status' => $p['status'] ), $p['sign'], Crypto::decrypt( $row['secret_box'], 'hub-provider' ) ) ) { throw new Protocol_Error( 'invalid_return', 400 ); }
			$fields = array( 'status' => $p['status'], 'transaction_id' => $p['transaction_id'] );
			$fields['sign'] = Signature::generate( $fields, Crypto::decrypt( $row['link_key_box'], 'hub-link' ) );
			$url = Hub_Urls::attempt_return_url( $row, $site );
			// Retain the exact original store return binding; never accept a browser-supplied target.
			nocache_headers(); header( 'Referrer-Policy: no-referrer' ); header( 'X-Robots-Tag: noindex, nofollow' );
			wp_redirect( add_query_arg( $fields, $url ), 302, 'VialCove payment center' ); exit;
		} catch ( \Throwable $e ) {
			// A provider result is not the authority for reading this order's status.
			// Only the already authenticated browser binding may reach this fallback.
			// Its separate, order-bound proof never claims a payment result.
			if ( null !== $validated_store_home && is_array( $row ) && is_array( $site ) ) {
				try {
					$url = Hub_Urls::attempt_return_url( $row, $site );
					$url = Return_Context::check_url( $url, Crypto::decrypt( $row['link_key_box'], 'hub-link' ) );
					nocache_headers(); header( 'Referrer-Policy: no-referrer' ); header( 'X-Robots-Tag: noindex, nofollow' );
					wp_redirect( $url, 302, 'VialCove payment status' ); exit;
				} catch ( \Throwable $ignored ) { /* No unvalidated target or weakened provider signature. */ }
			}
			return Payment_Return_View::failure( $validated_store_home );
		}
	}
}
