<?php
/**
 * 店铺端：向总后台要收银台会话，并接收总后台回写的支付结果。
 *
 * 店铺这边不保存任何收单方凭据，也不直接和收单方通信。商户号、网关地址、平台公钥
 * 都只在总后台；店铺只拿到展示用的名称和最终的收银台地址。
 */
namespace VialCove\Ultipay;

defined( 'ABSPATH' ) || exit;

final class Bridge {

	private const CACHE_TTL = 60;
	/** 订单上的支付结果闸门。用 options 的唯一插入做，HPOS 和 CPT 都适用。 */
	private const CLAIM_PREFIX = '_vc_ultipay_paid_';

	public static function register_hooks(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
		// 90：上次用本通道没付成的回头客，先把本通道从列表里拿掉（见 Rescue）。必须排在同名顶替之前。
		add_filter( 'woocommerce_available_payment_gateways', array( Rescue::class, 'filter' ), 90 );
		// 100：排在各家自己往列表里加减付款方式之后。
		add_filter( 'woocommerce_available_payment_gateways', array( self::class, 'replace_same_title' ), 100 );
	}

	/**
	 * 同名顶替（总后台开关）：本通道在这家店可用时，把名称相同的原付款方式从结账页拿掉，自己排到它的位置。
	 * 本通道不可用时它不在这个列表里，这里什么都不做，原来的付款方式照常显示。
	 */
	public static function replace_same_title( $gateways ) {
		if ( ! is_array( $gateways ) || ! isset( $gateways[ Gateway::ID ] ) ) { return $gateways; }
		$own = $gateways[ Gateway::ID ];
		if ( ! $own instanceof Gateway || ! $own->replaces_same_title() ) { return $gateways; }
		$titles = array();
		foreach ( $gateways as $id => $gateway ) {
			$titles[ (string) $id ] = is_object( $gateway ) && method_exists( $gateway, 'get_title' ) ? wp_strip_all_tags( (string) $gateway->get_title() ) : '';
		}
		$out = array();
		foreach ( Replace::order( $titles, Gateway::ID ) as $id ) { $out[ $id ] = $gateways[ $id ]; }
		return $out;
	}

	/** @return array{url:string,key:string,uuid:string} */
	private static function identity(): array {
		if ( ! defined( 'PEPTIDE_HQ_URL' ) || ! is_string( PEPTIDE_HQ_URL ) || '' === trim( PEPTIDE_HQ_URL )
			|| ! class_exists( '\PeptideCore\Hq_Connector' ) ) { throw new Protocol_Error( 'hub_not_configured', 503 ); }
		$settings = \PeptideCore\Hq_Connector::settings();
		$key = $settings['key'] ?? null;
		$uuid = $settings['uuid'] ?? null;
		if ( ! is_string( $key ) || ! preg_match( '/^[a-f0-9]{64}$/D', $key )
			|| ! is_string( $uuid ) || ! preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/D', $uuid ) ) {
			throw new Protocol_Error( 'hub_store_not_registered', 503 );
		}
		return array( 'url' => Protocol::base_url( PEPTIDE_HQ_URL ), 'key' => $key, 'uuid' => $uuid );
	}

	public static function configured(): bool {
		try { self::identity(); return true; } catch ( \Throwable $error ) { return false; }
	}

	private static function policy_key( array $identity ): string {
		return 'vc_ultipay_policy_' . substr( hash( 'sha256', $identity['url'] . '|' . $identity['uuid'] ), 0, 32 );
	}

	/** 展示策略，短期缓存。里面没有任何商户参数。 */
	public static function policy(): array {
		$identity = self::identity();
		$cache = self::policy_key( $identity );
		$data = get_transient( $cache );
		if ( false === $data ) {
			$data = Protocol::request( $identity['url'], $identity['key'], $identity['uuid'], Protocol::POLICY, array(), 5 );
			$data = self::validate_policy( $data );
			set_transient( $cache, $data, self::CACHE_TTL );
			// 再留一份放得久的：短缓存过期之后，付款页还能看到最近一次取到的开关（见 cached_flag）。内容没变就不重写。
			if ( get_transient( $cache . '_seen' ) !== $data ) { set_transient( $cache . '_seen', $data, WEEK_IN_SECONDS ); }
		}
		return self::validate_policy( $data );
	}

	/**
	 * 展示策略里的一个开关，只读本机缓存，绝不为它去请求总后台。给付款页用。
	 *
	 * 付款页是顾客掏钱的地方，不能因为总后台慢或者连不上而变慢，所以这里宁可看一份稍旧的：
	 * 先看 60 秒的短缓存，没有就看最近一次取到的那份（结账页每次取策略都会刷新它）。
	 * 两份都没有、或者读的时候出任何问题，一律当成关。
	 */
	public static function cached_flag( string $name ): bool {
		try {
			$cache = self::policy_key( self::identity() );
			$data = get_transient( $cache );
			if ( false === $data ) { $data = get_transient( $cache . '_seen' ); }
			if ( false === $data ) { return false; }
			return true === ( self::validate_policy( $data )[ $name ] ?? false );
		} catch ( \Throwable $error ) { return false; }
	}

	private static function validate_policy( $data ): array {
		if ( ! is_array( $data ) || 1 !== ( $data['version'] ?? null )
			|| ! is_bool( $data['enabled'] ?? null ) || ! is_bool( $data['test_mode'] ?? null )
			|| ! is_string( $data['title'] ?? null ) || '' === trim( $data['title'] ) || mb_strlen( $data['title'] ) > 120
			|| ! is_string( $data['description'] ?? null ) || mb_strlen( $data['description'] ) > 1000 ) {
			throw new Protocol_Error( 'hub_policy_invalid', 503 );
		}
		// embed、replace、fallback、wallet 是后加的字段：总后台还没发新版时它们不在报文里，一律当成关掉。
		return array( 'version' => 1, 'enabled' => $data['enabled'], 'title' => $data['title'], 'description' => $data['description'],
			'test_mode' => $data['test_mode'], 'embed' => true === ( $data['embed'] ?? null ), 'replace' => true === ( $data['replace'] ?? null ),
			'fallback' => true === ( $data['fallback'] ?? null ), 'wallet' => true === ( $data['wallet'] ?? null ) );
	}

	/**
	 * 为这个订单取一个收银台地址。
	 * 同一个订单每次结账算一次尝试，支付引用是「订单号-第几次」；总后台按它防重。
	 *
	 * @return array{state:string,url?:string}
	 */
	public static function start( \WC_Order $order ): array {
		$identity = self::identity();
		$attempt = (int) $order->get_meta( '_vc_ultipay_attempt' );
		$attempt = $attempt > 0 ? $attempt : 0;
		$open = (string) $order->get_meta( '_vc_ultipay_reference' );
		$url = (string) $order->get_meta( '_vc_ultipay_checkout' );
		// 已经有一条没走完的会话就接着用，不要再去建一次。
		if ( '' !== $open && '' !== $url && ! $order->is_paid() ) {
			$session = self::session_for( $identity, $open );
			if ( 'created' === $session['state'] && isset( $session['url'] ) ) { return $session; }
		}
		$attempt = min( 99, $attempt + 1 );
		$reference = $order->get_id() . '-' . $attempt;
		$payload = array(
			'order_id'  => $reference,
			'currency'  => (string) $order->get_currency(),
			'amount'    => (string) $order->get_total(),
			'email'     => (string) $order->get_billing_email(),
			'firstname' => (string) $order->get_billing_first_name(),
			'lastname'  => (string) $order->get_billing_last_name(),
			'address_1' => (string) $order->get_billing_address_1(),
			'address_2' => (string) $order->get_billing_address_2(),
			'postcode'  => (string) $order->get_billing_postcode(),
			'city'      => (string) $order->get_billing_city(),
			'state'     => (string) $order->get_billing_state(),
			'country'   => (string) $order->get_billing_country(),
		);
		$order->update_meta_data( '_vc_ultipay_attempt', (string) $attempt );
		$order->update_meta_data( '_vc_ultipay_reference', $reference );
		$order->update_meta_data( '_vc_ultipay_checkout', '' );
		$order->save();
		try {
			$session = Protocol::request( $identity['url'], $identity['key'], $identity['uuid'], Protocol::CREATE, $payload, 45 );
		} catch ( \Throwable $error ) {
			// 传输层出错时不能当失败：总后台那边可能已经建好了请款。
			return array( 'state' => 'unknown' );
		}
		return self::remember( $order, self::validate_session( $session ) );
	}

	private static function session_for( array $identity, string $reference ): array {
		try { return self::validate_session( Protocol::request( $identity['url'], $identity['key'], $identity['uuid'], Protocol::STATUS, array( 'reference' => $reference ), 10 ) ); }
		catch ( \Throwable $error ) { return array( 'state' => 'unknown' ); }
	}

	private static function validate_session( $data ): array {
		if ( ! is_array( $data ) || ! in_array( $data['state'] ?? null, array( 'creating', 'created', 'unknown', 'failed' ), true ) ) {
			throw new Protocol_Error( 'hub_session_invalid', 503 );
		}
		if ( 'created' !== $data['state'] ) { return array( 'state' => 'failed' === $data['state'] ? 'failed' : 'unknown' ); }
		$url = $data['url'] ?? null;
		if ( ! is_string( $url ) || '' === $url || strlen( $url ) > 8192 || preg_match( '/[\x00-\x20\x7f\\\\]/', $url )
			|| 'https' !== wp_parse_url( $url, PHP_URL_SCHEME ) ) { throw new Protocol_Error( 'hub_session_invalid', 503 ); }
		$out = array( 'state' => 'created', 'url' => $url );
		if ( is_string( $data['ref'] ?? null ) && preg_match( '/\A[A-Za-z0-9-]{1,32}\z/D', $data['ref'] ) ) { $out['ref'] = $data['ref']; }
		return $out;
	}

	private static function remember( \WC_Order $order, array $session ): array {
		if ( 'created' === $session['state'] ) {
			$order->update_meta_data( '_vc_ultipay_checkout', $session['url'] );
			if ( isset( $session['ref'] ) ) { $order->update_meta_data( '_vc_ultipay_provider_ref', $session['ref'] ); }
			$order->save();
		}
		return $session;
	}

	public static function routes(): void {
		register_rest_route( Protocol::NS, '/store/event', array(
			'methods' => 'POST', 'permission_callback' => '__return_true', 'callback' => array( self::class, 'receive' ),
		) );
	}

	/** 总后台回写支付结果。只有这里能把订单标成已付款。 */
	public static function receive( \WP_REST_Request $request ) {
		try {
			$identity = self::identity();
			$auth = Protocol::verify_request( $request, $identity['key'], $identity['uuid'] );
			$data = $request->get_json_params();
			if ( ! is_array( $data ) ) { throw new Protocol_Error( 'event_invalid', 400 ); }
			$fields = array();
			foreach ( array( 'event_id', 'reference', 'status', 'checkout_id', 'amount', 'currency' ) as $key ) {
				if ( ! is_string( $data[ $key ] ?? null ) || strlen( $data[ $key ] ) > 128 ) { throw new Protocol_Error( 'event_invalid', 400 ); }
				$fields[ $key ] = $data[ $key ];
			}
			$sign = $data['sign'] ?? null;
			if ( ! is_string( $sign ) || ! hash_equals( hash_hmac( 'sha256', Protocol::json( $fields ), Protocol::event_key( $identity['key'] ) ), $sign ) ) {
				throw new Protocol_Error( 'event_invalid', 400 );
			}
			if ( ! preg_match( '/^[a-f0-9]{64}$/D', $fields['event_id'] ) || 'SUCCEEDED' !== $fields['status'] ) { throw new Protocol_Error( 'event_invalid', 400 ); }
			$disposition = self::apply( $fields );
			return Protocol::response( array( 'accepted' => true, 'disposition' => $disposition ), $auth['nonce'], $identity['key'] );
		} catch ( \Throwable $error ) {
			$status = $error instanceof Protocol_Error ? (int) $error->getCode() : 503;
			return new \WP_Error( 'vc_ultipay_event_rejected', 'Payment event was not accepted.', array(
				'status' => in_array( $status, array( 400, 401, 403, 409, 413, 503 ), true ) ? $status : 503,
			) );
		}
	}

	/**
	 * 订单闸门。
	 *
	 * 用 options 表的一次唯一插入抢这个订单的收款权：赢的那次才 payment_complete，
	 * 同一个事件再来就直接回 paid（投递重试是正常的），换一个事件来抢同一个订单就
	 * 记为需核对并在订单上留备注，绝不重复记账。HPOS 和 CPT 两种订单存储都适用。
	 */
	private static function apply( array $fields ): string {
		global $wpdb;
		if ( ! preg_match( '/\A([1-9][0-9]{0,11})-([1-9][0-9]{0,2})\z/D', $fields['reference'], $match ) ) { throw new Protocol_Error( 'event_invalid', 400 ); }
		$order = wc_get_order( (int) $match[1] );
		if ( ! $order instanceof \WC_Order ) { throw new Protocol_Error( 'order_not_found', 409 ); }
		if ( Gateway::ID !== $order->get_payment_method() ) { throw new Protocol_Error( 'order_not_ours', 409 ); }
		if ( (string) $order->get_meta( '_vc_ultipay_reference' ) !== $fields['reference'] ) {
			// 顾客又发起了一次结账：那条旧引用不再是当前尝试。保留证据，交人工。
			$order->add_order_note( sprintf( 'Ultipay：收到支付引用 %s 的成功结果，但订单当前的支付引用已经不是它，需要人工核对。', $fields['reference'] ) );
			return 'review';
		}
		if ( ! self::amount_matches( $order, $fields ) ) {
			$order->add_order_note( sprintf( 'Ultipay：回写金额 %1$s %2$s 和订单金额 %3$s %4$s 不一致，没有标记已付款，需要人工核对。', $fields['currency'], $fields['amount'], $order->get_currency(), $order->get_total() ) );
			return 'review';
		}
		$claim = self::CLAIM_PREFIX . hash( 'sha256', (string) $order->get_id() . '|' . $order->get_order_key() );
		$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name,option_value,autoload) VALUES (%s,%s,'no')", $claim, $fields['event_id'] ) );
		if ( false === $inserted || '' !== (string) $wpdb->last_error ) { throw new Protocol_Error( 'order_claim_unavailable', 503 ); }
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		if ( 1 !== $inserted ) {
			$owner = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", $claim ) );
			if ( hash_equals( $owner, $fields['event_id'] ) ) { return 'paid'; }   // 同一事件重投，幂等
			$order->add_order_note( sprintf( 'Ultipay：这个订单已经由另一条支付结果（%s）确认过，本次 %s 没有重复记账，需要人工核对。', substr( $owner, 0, 12 ), substr( $fields['event_id'], 0, 12 ) ) );
			return 'review';
		}
		$order->update_meta_data( '_vc_ultipay_checkout_id', substr( $fields['checkout_id'], 0, 128 ) );
		$order->save();
		// WooCommerce 自己负责状态流转、减库存和确认邮件。
		$order->payment_complete( $fields['checkout_id'] );
		return 'paid';
	}

	private static function amount_matches( \WC_Order $order, array $fields ): bool {
		if ( 0 !== strcasecmp( $fields['currency'], (string) $order->get_currency() ) ) { return false; }
		return 0 === bccomp_strings( $fields['amount'], (string) $order->get_total() );
	}

	/** 后台订单页上显示这笔 Ultipay 付款的引用，方便去收单方门户对。 */
	public static function order_details( $order ): void {
		if ( ! $order instanceof \WC_Order || Gateway::ID !== $order->get_payment_method() ) { return; }
		$reference = (string) $order->get_meta( '_vc_ultipay_reference' );
		$provider = (string) $order->get_meta( '_vc_ultipay_provider_ref' );
		$checkout = (string) $order->get_meta( '_vc_ultipay_checkout_id' );
		if ( '' === $reference && '' === $provider && '' === $checkout ) { return; }
		echo '<p class="form-field form-field-wide"><strong>Ultipay</strong><br>';
		if ( '' !== $provider ) { echo '商户订单号：' . esc_html( $provider ) . '<br>'; }
		if ( '' !== $checkout ) { echo 'Checkout ID：' . esc_html( $checkout ) . '<br>'; }
		if ( '' !== $reference ) { echo '支付引用：' . esc_html( $reference ); }
		echo '</p>';
	}
}

/** 金额只按十进制字符串比，不进浮点。 */
function bccomp_strings( string $left, string $right ): int {
	$normalize = static function ( string $value ): array {
		$parts = explode( '.', ltrim( trim( $value ), '+' ), 2 );
		$whole = ltrim( $parts[0], '0' );
		return array( '' === $whole ? '0' : $whole, rtrim( $parts[1] ?? '', '0' ) );
	};
	$a = $normalize( $left );
	$b = $normalize( $right );
	if ( strlen( $a[0] ) !== strlen( $b[0] ) ) { return strlen( $a[0] ) < strlen( $b[0] ) ? -1 : 1; }
	if ( $a[0] !== $b[0] ) { return $a[0] < $b[0] ? -1 : 1; }
	$length = max( strlen( $a[1] ), strlen( $b[1] ) );
	$fa = str_pad( $a[1], $length, '0' );
	$fb = str_pad( $b[1], $length, '0' );
	return $fa === $fb ? 0 : ( $fa < $fb ? -1 : 1 );
}
