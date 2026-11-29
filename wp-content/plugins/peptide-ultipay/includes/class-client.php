<?php
/**
 * Ultipay 收银台建单（2026-11-29 接入）。
 *
 * 协议和原来的网关协议完全不是一回事，所以单独一个客户端，不去改原协议的任何一行：
 *   POST {gateway}/api/public/checkouts   application/json   不验签
 *   → {order_id, status:"AWAITING_PAYMENT", need_registration, redirect_url, message}
 *
 * **接口主机不是门户主机。** 说明书 V2.0 里的 cURL 示例写的是门户地址 ckt.ultipay365.com，
 * 那个地址上 POST 一律 405（nginx 把它当静态站点）。2026-11-29 实测确认真实接口在
 * api-ckt.ultipay365.com，所以网关地址要填 https://api-ckt.ultipay365.com。
 * 返回的收银台地址又在第三个主机上（实测 link.reevol.com），必须加进「可信收银台域名」。
 *
 * 几条按实测和文档来的硬规矩：
 * - 建单接口不验签，但也**不带 return_url**：协议里没有这个字段。顾客付完留在收单方页面，
 *   订单只能靠回调确认。不要为此自己造一个参数塞进去。
 * - status 只有 AWAITING_PAYMENT 算「会话已建立」。SUCCESS 之类一律当 unknown：
 *   建单返回永远不是收款依据。
 * - 只有 422（入参校验，FastAPI 的 detail 列表）才算 failed。400 不算：实测「重复订单：
 *   该商户订单号已存在」就是 400，那种情况请款其实已经存在，当成失败会放掉订单占用、
 *   让店铺再生成一条链接。超时、5xx、解析不出来同理，一律 unknown。
 * - need_registration=true 而又没给 redirect_url 时返回 unknown 并记明细：补登记页在门户
 *   主机上，不在接口主机上，不能在这里凭空拼一个地址出来。
 */
namespace VialCove\Ultipay;

defined( 'ABSPATH' ) || exit;

final class Client {

	/** 最近一次建单的原始返回，只给总后台「支付中心」看失败原因用，不参与判断。 */
	public static array $last = array();

	public static function create( array $payload, array $config ): array {
		self::$last = array();
		$origin = Settings::origin( (string) ( $config['gateway'] ?? '' ) );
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
		// 只有入参校验失败才敢判定「没建单」：422 带 detail 列表。
		// 400 包括「重复订单：该商户订单号已存在」，那种情况请款是存在的，必须 unknown。
		if ( 422 === $status && is_array( $data['detail'] ?? null ) && ! array_key_exists( 'order_id', $data ) && ! array_key_exists( 'redirect_url', $data ) ) { return array( 'state' => 'failed' ); }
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
		// 需要补登记但没给地址：补登记页在门户主机上，不在接口主机上，不凭空拼。
		if ( $registration ) { self::$last['补登记'] = '收单方要求补登记但没有返回地址'; }
		return array( 'state' => 'unknown' );
	}

	/** 按文档字段拼请求体；缺必填项就不发（返回 null）。 */
	private static function body( array $p, array $config ): ?array {
		// 键名就是 Settings::load() 给的那一套。2026-11-29 踩过两次同一类错：
		// 从另一套协议移植过来的代码还读着它的键（mchid / billing_*），而本插件给的是
		// merchant_id 和不带前缀的地址字段，于是必填项永远是空。
		$merchant = (string) ( $config['merchant_id'] ?? '' );
		$reference = (string) ( $p['order_id'] ?? '' );
		$customer = (string) ( $p['customer_id'] ?? '' );
		// 字段名就是 Hub::payload() 产出的那一套（不带 billing_ 前缀）。
		// 2026-11-29 踩过：从另一套协议移植过来时还读着 billing_*，结果 country 永远是空，
		// 每一笔都在发请求之前就返回 failed。缺字段一律记进诊断，不要再出现空诊断。
		$name = trim( (string) ( $p['firstname'] ?? '' ) . ' ' . (string) ( $p['lastname'] ?? '' ) );
		$body = array(
			'merchant_id'       => $merchant,
			'merchant_order_id' => $reference,
			'customer_id'       => $customer,
			'amount'            => (string) ( $p['amount'] ?? '' ),
			'currency'          => (string) ( $p['currency'] ?? '' ),
			'legal_name'        => self::cut( $name, 190 ),
			'email'             => (string) ( $p['email'] ?? '' ),
			'address_line1'     => self::cut( (string) ( $p['address_1'] ?? '' ), 190 ),
			'city'              => self::cut( (string) ( $p['city'] ?? '' ), 120 ),
			'state'             => self::cut( (string) ( $p['state'] ?? '' ), 120 ),
			'country'           => (string) ( $p['country'] ?? '' ),
			'zip_code'          => self::cut( (string) ( $p['postcode'] ?? '' ), 32 ),
		);
		$missing = array();
		foreach ( array( 'merchant_id', 'merchant_order_id', 'customer_id', 'amount', 'currency', 'legal_name', 'email', 'country' ) as $key ) {
			if ( '' === $body[ $key ] ) { $missing[] = $key; }
		}
		if ( $missing ) {
			self::$last['缺字段'] = implode( '、', $missing );
			return null;
		}
		$line2 = self::cut( (string) ( $p['address_2'] ?? '' ), 190 );
		if ( '' !== $line2 ) { $body['address_line2'] = $line2; }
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
		foreach ( array( 'order_id', 'status', 'need_registration', 'message', 'detail' ) as $key ) {
			if ( ! array_key_exists( $key, $data ) ) { continue; }
			$value = $data[ $key ];
			$out[ $key ] = is_scalar( $value ) || null === $value
				? substr( (string) ( is_bool( $value ) ? var_export( $value, true ) : $value ), 0, 200 )
				: substr( (string) wp_json_encode( $value ), 0, 500 );
		}
		if ( array_key_exists( 'redirect_url', $data ) ) {
			$host = is_string( $data['redirect_url'] ) ? wp_parse_url( $data['redirect_url'], PHP_URL_HOST ) : null;
			$out['redirect_url'] = is_string( $host ) && '' !== $host ? '（' . strtolower( $host ) . '）' : '（无效）';
		}
		return $out;
	}
}
