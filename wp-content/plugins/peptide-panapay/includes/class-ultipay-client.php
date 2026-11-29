<?php
/**
 * Ultipay 收银台建单（2026-11-29 接入）。
 *
 * 协议和原来的网关协议完全不是一回事，所以单独一个客户端，不去改原协议的任何一行：
 *   POST {gateway}/api/public/checkouts   application/json   不验签
 *   → {order_id, status:"AWAITING_PAYMENT", need_registration, redirect_url}
 *
 * 几条按文档来的硬规矩：
 * - 建单接口不验签，但也**不带 return_url**：文档里没有这个字段。顾客付完留在收单方页面，
 *   订单只能靠回调确认。不要为此自己造一个参数塞进去。
 * - status 只有 AWAITING_PAYMENT 算「会话已建立」。SUCCESS 之类一律当 unknown：
 *   建单返回永远不是收款依据。
 * - need_registration=true 时要把顾客引到补登记页；收单方给了 redirect_url 就用它，
 *   没给才按文档拼 /public/register-customer?order_id=。
 * - 超时、5xx、解析不出来都返回 unknown：请款可能已经建好了，不能当失败放掉订单占用。
 */
namespace VialCove\Panapay;

defined( 'ABSPATH' ) || exit;

final class Ultipay_Client {

	/** 最近一次建单的原始返回，只给总后台「支付中心」看失败原因用，不参与判断。 */
	public static array $last = array();

	public static function create( array $payload, array $config ): array {
		self::$last = array();
		$origin = Configuration::origin( (string) ( $config['gateway'] ?? '' ) );
		if ( '' === $origin ) { return array( 'state' => 'failed' ); }
		$endpoint = $origin . '/api/public/checkouts';
		// 本地策略先于传输，所以这时候收单方那边一定还没有会话。
		if ( _wp_http_get_object()->block_request( $endpoint ) ) {
			self::$last = array( '本地策略' => '已阻止该地址' );
			return array( 'state' => 'failed' );
		}
		$body = self::body( $payload, $config );
		if ( null === $body ) { return array( 'state' => 'failed' ); }
		$response = wp_safe_remote_post( $endpoint, array(
			'timeout' => 30, 'redirection' => 0, 'sslverify' => true, 'reject_unsafe_urls' => true,
			'limit_response_size' => 65536,
			'headers' => array( 'Content-Type' => 'application/json', 'Accept' => 'application/json' ),
			'body' => wp_json_encode( $body ),
		) );
		if ( is_wp_error( $response ) ) {
			self::$last = array( '连接错误' => substr( $response->get_error_message(), 0, 500 ) );
			return array( 'state' => 'unknown' );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$raw = wp_remote_retrieve_body( $response );
		self::$last = array( 'HTTP 状态' => (string) $status );
		$data = is_string( $raw ) && strlen( $raw ) <= 65536 ? json_decode( $raw, true, 16 ) : null;
		if ( is_array( $data ) ) { self::$last = array_merge( self::$last, self::shown( $data ) ); }
		elseif ( is_string( $raw ) ) { self::$last['返回内容'] = substr( $raw, 0, 2000 ); }

		if ( ! is_array( $data ) ) { return array( 'state' => 'unknown' ); }
		// 明确的入参错误：收单方没有建单，可以放掉这次占用让店铺重新发起。
		// 409（订单号重复）不算，那种情况请款很可能已经存在。
		$created_fields = array_key_exists( 'order_id', $data ) || array_key_exists( 'redirect_url', $data );
		if ( in_array( $status, array( 400, 401, 403, 404, 422 ), true ) && ! $created_fields ) { return array( 'state' => 'failed' ); }
		if ( 200 !== $status && 201 !== $status ) { return array( 'state' => 'unknown' ); }

		$order_id = $data['order_id'] ?? null;
		if ( ! is_int( $order_id ) && ( ! is_string( $order_id ) || ! preg_match( '/\A[A-Za-z0-9_-]{1,64}\z/', $order_id ) ) ) { return array( 'state' => 'unknown' ); }
		if ( 'AWAITING_PAYMENT' !== ( $data['status'] ?? null ) ) { return array( 'state' => 'unknown' ); }
		$registration = $data['need_registration'] ?? false;
		if ( ! is_bool( $registration ) ) { return array( 'state' => 'unknown' ); }

		$url = $data['redirect_url'] ?? null;
		if ( is_string( $url ) && '' !== $url && strlen( $url ) <= 8192 && ! preg_match( '/[\x00-\x20\x7f\\\\]/', $url ) ) {
			return array( 'state' => 'created', 'type' => 'redirect', 'url' => $url, 'provider_order_id' => (string) $order_id, 'need_registration' => $registration );
		}
		if ( $registration ) {
			// 文档给的补登记入口。只拼在已核对过的网关域名上，不接受返回里的任意地址。
			$url = $origin . '/public/register-customer?order_id=' . rawurlencode( (string) $order_id );
			return array( 'state' => 'created', 'type' => 'redirect', 'url' => $url, 'provider_order_id' => (string) $order_id, 'need_registration' => true );
		}
		return array( 'state' => 'unknown' );
	}

	/** 按文档字段拼请求体；缺必填项就不发（返回 null）。 */
	private static function body( array $p, array $config ): ?array {
		$merchant = (string) ( $config['mchid'] ?? '' );
		$reference = (string) ( $p['order_id'] ?? '' );
		$customer = (string) ( $p['customer_id'] ?? '' );
		if ( '' === $merchant || '' === $reference || '' === $customer ) { return null; }
		$name = trim( (string) ( $p['billing_firstname'] ?? '' ) . ' ' . (string) ( $p['billing_lastname'] ?? '' ) );
		if ( '' === $name || '' === (string) ( $p['email'] ?? '' ) ) { return null; }
		$body = array(
			'merchant_id'       => $merchant,
			'merchant_order_id' => $reference,
			'customer_id'       => $customer,
			'amount'            => (string) ( $p['amount'] ?? '' ),
			'currency'          => (string) ( $p['currency'] ?? '' ),
			'legal_name'        => self::cut( $name, 190 ),
			'email'             => (string) $p['email'],
			'address_line1'     => self::cut( (string) ( $p['billing_address_1'] ?? '' ), 190 ),
			'city'              => self::cut( (string) ( $p['billing_city'] ?? '' ), 120 ),
			'state'             => self::cut( (string) ( $p['billing_state'] ?? '' ), 120 ),
			'country'           => (string) ( $p['billing_country'] ?? '' ),
			'zip_code'          => self::cut( (string) ( $p['billing_postcode'] ?? '' ), 32 ),
		);
		$line2 = self::cut( (string) ( $p['billing_address_2'] ?? '' ), 190 );
		if ( '' !== $line2 ) { $body['address_line2'] = $line2; }
		foreach ( array( 'amount', 'currency', 'country' ) as $key ) {
			if ( '' === $body[ $key ] ) { return null; }
		}
		return $body;
	}

	/**
	 * 同一个买家在同一家店用同一个编号，不同买家不同编号（文档：同名不代表同一人）。
	 * 用店铺身份做键的 HMAC，不把邮箱本身发成编号。
	 */
	public static function customer_id( string $site_uuid, string $email ): string {
		$email = strtolower( trim( $email ) );
		if ( '' === $site_uuid || '' === $email ) { return ''; }
		return 'VC-' . substr( hash_hmac( 'sha256', 'ultipay-customer-v1|' . $email, $site_uuid ), 0, 24 );
	}

	private static function cut( string $value, int $limit ): string {
		$value = trim( $value );
		return mb_strlen( $value ) > $limit ? mb_substr( $value, 0, $limit ) : $value;
	}

	/** 诊断里只留固定几个字段，不回显收银台地址的路径和查询串。 */
	private static function shown( array $data ): array {
		$out = array();
		foreach ( array( 'order_id', 'status', 'need_registration', 'message' ) as $key ) {
			if ( ! array_key_exists( $key, $data ) ) { continue; }
			$value = $data[ $key ];
			$out[ $key ] = is_scalar( $value ) || null === $value ? substr( (string) ( is_bool( $value ) ? var_export( $value, true ) : $value ), 0, 200 ) : '（结构）';
		}
		if ( array_key_exists( 'redirect_url', $data ) ) {
			$host = is_string( $data['redirect_url'] ) ? wp_parse_url( $data['redirect_url'], PHP_URL_HOST ) : null;
			$out['redirect_url'] = is_string( $host ) && '' !== $host ? '（' . strtolower( $host ) . '）' : '（无效）';
		}
		return $out;
	}
}
