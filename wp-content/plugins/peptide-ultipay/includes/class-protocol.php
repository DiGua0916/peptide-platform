<?php
/**
 * 店铺 ↔ 总后台的私有通道。
 *
 * 和 panapay 的通道是两套独立的东西：签名串前缀不同（`vc-ultipay-v1`）、REST 命名空间
 * 不同、重放窗口各自记账。即使共用 peptide-core 的那把连接密钥，一套协议的签名也不能
 * 在另一套上通过——前缀做了域分离。
 *
 * 密钥来自 peptide-core 的总后台连接身份（店铺端 \PeptideCore\Hq_Connector，总后台端
 * \PeptideHq\Sites::key()），不是收单方的任何凭据，也不进浏览器。
 */
namespace VialCove\Ultipay;

defined( 'ABSPATH' ) || exit;

final class Protocol {
	/**
	 * REST 命名空间必须以 `peptide-` 开头。
	 *
	 * 2026-11-29 踩过：原来叫 vc-ultipay/v1，结果回写店铺一直 store_unavailable。
	 * 店铺那边 wp-regional-layout-optimizer 的边缘路由有一份 REST 白名单
	 * （`#^/(?:pc-panapay|stealth-capi|peptide-[a-z0-9_-]+|peptide/v1/hq)(?:/|$)#i`），
	 * 名单外的 REST 一律 404 空响应（防公开接口泄漏，连 wp/v2 都挡）。vc-ultipay 不在
	 * 名单里，请求根本到不了 WordPress。改成 peptide-ultipay 就被 `peptide-*` 覆盖，
	 * 六个店一起生效，不用去动边缘路由或任何合规组件的名单。
	 *
	 * 改这里会同时改掉总后台的回调地址，收单方后台里那条必须跟着更新。
	 */
	public const NS     = 'peptide-ultipay/v1';
	public const CREATE = '/' . self::NS . '/hub/session';
	public const STATUS = '/' . self::NS . '/hub/session/status';
	public const POLICY = '/' . self::NS . '/hub/policy';
	public const EVENT  = '/' . self::NS . '/store/event';

	private const PREFIX = "vc-ultipay-v1\n";
	private const SKEW   = 300;
	private const MAX    = 131072;

	/** 回写店铺时用的派生密钥：和连接密钥本身做域分离，连接密钥不直接当签名密钥用。 */
	public static function event_key( string $key ): string {
		return hash_hmac( 'sha256', 'vc-ultipay-event-v1', $key );
	}

	public static function json( array $data ): string {
		$json = wp_json_encode( (object) $data );
		if ( ! is_string( $json ) || strlen( $json ) > self::MAX ) { throw new Protocol_Error( 'invalid_message', 413 ); }
		return $json;
	}

	public static function signature( string $key, string $method, string $route, int $time, string $nonce, string $body ): string {
		return hash_hmac( 'sha256', self::PREFIX . strtoupper( $method ) . "\n" . $route . "\n" . $time . "\n" . $nonce . "\n" . hash( 'sha256', $body ), $key );
	}

	private static function response_signature( string $key, string $nonce, array $data ): string {
		return hash_hmac( 'sha256', self::PREFIX . "RESPONSE\n" . $nonce . "\n" . hash( 'sha256', self::json( $data ) ), $key );
	}

	public static function base_url( string $url ): string {
		$url = trim( $url );
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || ! in_array( $parts['scheme'] ?? '', array( 'http', 'https' ), true ) || empty( $parts['host'] )
			|| isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) ) {
			throw new Protocol_Error( 'hub_not_configured', 503 );
		}
		return rtrim( $url, '/' ) . '/';
	}

	/** 服务端对服务端的请求。返回解出来的响应数据。 */
	public static function request( string $base, string $key, string $uuid, string $route, array $data, int $timeout = 15 ): array {
		$body = self::json( $data );
		$time = time();
		$nonce = bin2hex( random_bytes( 16 ) );
		$url = add_query_arg( 'rest_route', $route, $base );
		$response = wp_remote_post( $url, array(
			'timeout' => max( 5, min( 60, $timeout ) ), 'redirection' => 0, 'sslverify' => true,
			'reject_unsafe_urls' => true, 'limit_response_size' => self::MAX,
			'headers' => array(
				'Content-Type' => 'application/json',
				'X-VC-Ultipay-Store' => $uuid,
				'X-VC-Ultipay-Time' => (string) $time,
				'X-VC-Ultipay-Nonce' => $nonce,
				'X-VC-Ultipay-Sign' => self::signature( $key, 'POST', $route, $time, $nonce, $body ),
			),
			'body' => $body,
		) );
		if ( is_wp_error( $response ) ) { throw new Protocol_Error( 'hub_unreachable', 503 ); }
		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) ) { throw new Protocol_Error( 'hub_rejected', 503 ); }
		$raw = wp_remote_retrieve_body( $response );
		if ( ! is_string( $raw ) || strlen( $raw ) > self::MAX ) { throw new Protocol_Error( 'hub_rejected', 503 ); }
		$parsed = json_decode( $raw, true, 16 );
		if ( ! is_array( $parsed ) || ! is_string( $parsed['sign'] ?? null ) || ! is_array( $parsed['data'] ?? null ) ) { throw new Protocol_Error( 'hub_rejected', 503 ); }
		// 响应签名绑定本次请求的 nonce：旧响应不能重放到新请求上。
		if ( ! hash_equals( self::response_signature( $key, $nonce, $parsed['data'] ), $parsed['sign'] ) ) { throw new Protocol_Error( 'hub_rejected', 503 ); }
		return $parsed['data'];
	}

	public static function response( array $data, string $nonce, string $key ): \WP_REST_Response {
		return new \WP_REST_Response( array( 'data' => $data, 'sign' => self::response_signature( $key, $nonce, $data ) ), 200 );
	}

	/**
	 * 校验进来的请求：store 头、时间窗、nonce 格式、签名，最后用一次已提交的唯一插入
	 * 做防重放（和调用方的事务、对象缓存都无关）。
	 *
	 * @return array{nonce:string}
	 */
	public static function verify_request( \WP_REST_Request $request, string $key, string $uuid ): array {
		$time  = (string) $request->get_header( 'x_vc_ultipay_time' );
		$nonce = (string) $request->get_header( 'x_vc_ultipay_nonce' );
		$sign  = (string) $request->get_header( 'x_vc_ultipay_sign' );
		$body  = (string) $request->get_body();
		$query = $request->get_query_params();
		unset( $query['rest_route'] );
		if ( 64 !== strlen( $key ) || '' === $uuid || ! hash_equals( $uuid, (string) $request->get_header( 'x_vc_ultipay_store' ) )
			|| ! preg_match( '/^[0-9]{10}$/D', $time ) || abs( time() - (int) $time ) > self::SKEW
			|| ! preg_match( '/^[a-f0-9]{32}$/D', $nonce ) || ! preg_match( '/^[a-f0-9]{64}$/D', $sign )
			|| strlen( $body ) > self::MAX || $query || 'POST' !== $request->get_method()
			|| ! hash_equals( self::signature( $key, $request->get_method(), $request->get_route(), (int) $time, $nonce, $body ), $sign ) ) {
			throw new Protocol_Error( 'not_authorized', 401 );
		}
		global $wpdb;
		$name = '_vc_ultipay_nonce_' . hash( 'sha256', $uuid . '|' . $key . '|' . $nonce );
		$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name,option_value,autoload) VALUES (%s,%s,'no')", $name, (string) ( time() + 600 ) ) );
		if ( 1 !== $inserted ) { throw new Protocol_Error( 'not_authorized', 401 ); }
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		return array( 'nonce' => $nonce );
	}

	/** 过期的防重放记录由定时任务清掉，不让 options 表无限长。 */
	public static function purge_nonces(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) < %d LIMIT 500", $wpdb->esc_like( '_vc_ultipay_nonce_' ) . '%', time() ) );
	}
}
