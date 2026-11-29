<?php
/**
 * 收单方的支付回调入口（总后台）。
 *
 * 两层来源校验，缺一不可：
 *  1. 地址里的 token——收单方后台里填的就是这条带 token 的地址。还没开验签的阶段，
 *     这是唯一能挡住伪造 SUCCESS 的东西。
 *  2. 开了验签之后，再用「这次付款冻结下来的平台公钥」验 Ed25519。配置后来换了公钥，
 *     在途付款照旧用它自己那一把。
 *
 * 按文档和实测来的几条：
 *  - 只有 charge.buyer.succeeded 推动订单。payout.ready 是资金就绪，只记录，不再记一次收款。
 *  - 退款和部分退款只记录并开提醒，不自动改订单：回调里没有「本次退款金额」，
 *    只按「订单号＋状态」去重会漏掉后续退款，必须人工对明细。
 *  - 金额币种以我们自己订单冻结的为准；回调带了就比对，不一致就拒收并开提醒。
 *  - 先落库再返 2xx（回调超时约 10 秒），回写店铺由 outbox 和定时任务做。
 *  - 验签失败一律拒收，不降级成不验签。
 */
namespace VialCove\Ultipay;

defined( 'ABSPATH' ) || exit;

final class Notify {

	public const ROUTE = '/hub/notify';

	/** 文档第 8 节：event → status。只有第一个推动订单。 */
	private const EVENTS = array(
		'charge.buyer.succeeded'          => 'SUCCESS',
		'payout.ready'                    => 'SUCCESS',
		'charge.buyer.refunded'           => 'REFUNDED',
		'charge.buyer.partially-refunded' => 'PARTIALLY_REFUNDED',
	);

	public static function url( string $token ): string {
		return add_query_arg( array( 'rest_route' => '/' . Protocol::NS . self::ROUTE, 't' => $token ), home_url( '/' ) );
	}

	public static function handle( \WP_REST_Request $request ): \WP_REST_Response {
		$ref = '';
		try {
			$body = (string) $request->get_body();
			if ( strlen( $body ) > 65536 ) { throw new Protocol_Error( 'invalid_notification', 413 ); }
			$config = self::authenticate( $request );
			$envelope = self::envelope( $body );
			$fields = self::fields( $envelope['data'] );
			$row = Hub_Store::get( $fields['reference'] );
			if ( ! $row ) { throw new Protocol_Error( 'invalid_notification', 404 ); }
			$ref = (string) $row['ref'];
			if ( $row['test_mode'] && 'production' === wp_get_environment_type() ) { throw new Protocol_Error( 'invalid_notification', 400 ); }

			// 这次付款冻结的平台公钥。有就必须验过；没有只能是开验签之前创建的那一批。
			$key = Signature::public_key( (string) $row['platform_key'] );
			if ( '' !== $key ) {
				if ( null === $envelope['raw'] || '' === $envelope['sign'] ) {
					Hub_Store::log( $ref, 'notify', '回调缺少签名', $fields );
					throw new Protocol_Error( 'invalid_notification', 400 );
				}
				if ( ! Signature::verify( $envelope['raw'], Signature::signature( $envelope['sign'] ), $key ) ) {
					Hub_Store::log( $ref, 'notify', '回调验签失败', $fields );
					self::alert( 'verify:' . $ref, sprintf( '付款 %1$s 的 Ultipay 回调验签没通过，已拒收并保留记录。处理：核对总后台里保存的平台公钥和收单方门户里的是否一致；不要为了收单把验签关掉。', $ref ) );
					throw new Protocol_Error( 'invalid_notification', 400 );
				}
			} elseif ( '' !== Signature::public_key( (string) $config['platform_key'] ) ) {
				// 配置已经要求验签，但这笔付款创建时还没有公钥：上线切换前的在途单。
				Hub_Store::log( $ref, 'notify', '在途付款按未验签接收', $fields );
			}

			if ( '' !== $fields['merchant'] && '' !== (string) $row['merchant_id'] && ! hash_equals( (string) $row['merchant_id'], $fields['merchant'] ) ) {
				Hub_Store::log( $ref, 'notify', '回调商户号对不上', $fields );
				throw new Protocol_Error( 'invalid_notification', 400 );
			}
			if ( ! self::amount_matches( $row, $fields ) ) {
				Hub_Store::log( $ref, 'notify', '回调金额与订单不一致', $fields );
				self::alert( 'amount:' . $ref, sprintf( '付款 %1$s 的 Ultipay 回调金额（%2$s %3$s）和订单金额（%4$s %5$s）不一致，已拒收。处理：按 Checkout ID 到收单方门户核对这一笔，不要手工改订单状态。', $ref, $fields['currency'], $fields['amount'], (string) $row['currency'], (string) $row['amount'] ) );
				throw new Protocol_Error( 'invalid_notification', 400 );
			}

			Hub_Store::log( $ref, 'notify', $fields['event'], $fields );

			if ( 'charge.buyer.succeeded' === $fields['event'] ) {
				if ( '' === $fields['checkout_id'] ) { throw new Protocol_Error( 'invalid_notification', 400 ); }
				$event = Hub_Store::receive( $row, 'SUCCEEDED', $fields['checkout_id'] );
				if ( 'review' === ( $event['delivery_state'] ?? '' ) ) {
					self::alert( 'conflict:' . $ref, sprintf( '付款 %1$s 的成功通知和已有记录冲突（同一订单已经有一条成功，或这个 Checkout ID 已经记过），已保留证据但没有再给店铺回写一次收款。需要人工核对。', $ref ) );
				}
				return self::ok();
			}
			if ( 'payout.ready' === $fields['event'] ) { return self::ok(); }

			// 退款、部分退款：留证据 + 开提醒，等人工按明细处理。
			Hub_Store::receive( $row, self::EVENTS[ $fields['event'] ], $fields['checkout_id'] );
			self::alert( 'refund:' . $ref, sprintf(
				'付款 %1$s 收到%2$s通知（Checkout ID %3$s）。回调不带本次退款金额，请到收单方门户按 Checkout ID 核对退款明细和累计金额，再决定店铺订单怎么处理。',
				$ref, 'REFUNDED' === self::EVENTS[ $fields['event'] ] ? '全额退款' : '部分退款',
				'' !== $fields['checkout_id'] ? $fields['checkout_id'] : '（未提供）'
			) );
			return self::ok();
		} catch ( \Throwable $error ) {
			$status = $error instanceof Protocol_Error ? (int) $error->getCode() : 503;
			if ( ! in_array( $status, array( 400, 401, 403, 404, 409, 413, 503 ), true ) ) { $status = 503; }
			return new \WP_REST_Response( 'notification_not_accepted', $status );
		}
	}

	private static function ok(): \WP_REST_Response { return new \WP_REST_Response( 'ok', 200 ); }

	/** 地址里的 token 必须精确命中当前配置。 */
	private static function authenticate( \WP_REST_Request $request ): array {
		$token = $request->get_param( 't' );
		if ( ! is_string( $token ) || 1 !== preg_match( '/\A[a-f0-9]{32}\z/D', $token ) ) { throw new Protocol_Error( 'invalid_notification', 401 ); }
		$config = Settings::load();
		if ( 32 !== strlen( (string) $config['notify_token'] ) || ! hash_equals( (string) $config['notify_token'], $token ) ) { throw new Protocol_Error( 'invalid_notification', 401 ); }
		return $config;
	}

	/**
	 * 报文可能是原始 JSON，也可能是 {data, sign}。
	 * 是 {data, sign} 时，raw 是 data 成员的**原始字节**——验签只能用它，
	 * 把解出来的数组重新编码会改掉键序、空格和转义，一定验不过。
	 *
	 * @return array{data:array,raw:?string,sign:string}
	 */
	private static function envelope( string $body ): array {
		$parsed = json_decode( $body, true, 32 );
		if ( ! is_array( $parsed ) || array_is_list( $parsed ) ) { throw new Protocol_Error( 'invalid_notification', 400 ); }
		$wrapped = array_key_exists( 'data', $parsed ) && array_key_exists( 'sign', $parsed ) && count( $parsed ) <= 3;
		if ( ! $wrapped ) { return array( 'data' => $parsed, 'raw' => null, 'sign' => '' ); }
		if ( ! is_array( $parsed['data'] ) || array_is_list( $parsed['data'] ) || ! is_string( $parsed['sign'] ) ) { throw new Protocol_Error( 'invalid_notification', 400 ); }
		$raw = Signature::raw_member( $body, 'data' );
		if ( null === $raw || '' === $raw ) { throw new Protocol_Error( 'invalid_notification', 400 ); }
		return array( 'data' => $parsed['data'], 'raw' => $raw, 'sign' => $parsed['sign'] );
	}

	/**
	 * @return array{event:string,reference:string,merchant:string,checkout_id:string,provider_order:string,amount:string,currency:string,event_id:string}
	 */
	private static function fields( array $data ): array {
		$event = $data['event'] ?? null;
		if ( ! is_string( $event ) || ! isset( self::EVENTS[ $event ] ) ) { throw new Protocol_Error( 'invalid_notification', 400 ); }
		$status = $data['status'] ?? null;
		if ( ! is_string( $status ) || self::EVENTS[ $event ] !== $status ) { throw new Protocol_Error( 'invalid_notification', 400 ); }
		$reference = self::text( $data, 'merchant_order_id', 32 );
		if ( '' === $reference ) { throw new Protocol_Error( 'invalid_notification', 400 ); }
		$checkout = self::text( $data, 'reevol_checkout_id', 128 );
		if ( '' === $checkout ) { $checkout = self::text( $data, 'checkout_id', 128 ); }
		$provider_order = self::text( $data, 'order_id', 64 );
		if ( '' === $checkout ) { $checkout = $provider_order; }
		if ( '' !== $checkout && ! preg_match( '/\A[\x21-\x7e]{1,128}\z/D', $checkout ) ) { throw new Protocol_Error( 'invalid_notification', 400 ); }
		return array(
			'event'          => $event,
			'reference'      => $reference,
			'merchant'       => self::text( $data, 'merchant_id', 128 ),
			'checkout_id'    => $checkout,
			'provider_order' => $provider_order,
			'amount'         => self::text( $data, 'amount', 40 ),
			'currency'       => strtoupper( self::text( $data, 'currency', 8 ) ),
			'event_id'       => self::text( $data, 'event_id', 128 ),
		);
	}

	private static function text( array $data, string $key, int $limit ): string {
		$value = $data[ $key ] ?? null;
		if ( is_int( $value ) ) { $value = (string) $value; }
		if ( ! is_string( $value ) ) { return ''; }
		$value = trim( $value );
		if ( strlen( $value ) > $limit || preg_match( '/[\x00-\x1f\x7f]/', $value ) ) { throw new Protocol_Error( 'invalid_notification', 400 ); }
		return $value;
	}

	/** 回调没给金额就不比（文档没保证一定带）；给了就必须和订单对得上。 */
	private static function amount_matches( array $row, array $fields ): bool {
		if ( '' !== $fields['currency'] && 0 !== strcasecmp( $fields['currency'], (string) $row['currency'] ) ) { return false; }
		if ( '' === $fields['amount'] ) { return true; }
		if ( ! preg_match( '/\A[0-9]{1,14}(?:\.[0-9]{1,8})?\z/D', $fields['amount'] ) ) { return false; }
		return self::same_amount( $fields['amount'], (string) $row['amount'] );
	}

	/** 金额比较只按十进制字符串比，不进浮点。 */
	private static function same_amount( string $left, string $right ): bool {
		$normalize = static function ( string $value ): array {
			$parts = explode( '.', ltrim( trim( $value ), '+' ), 2 );
			$whole = ltrim( $parts[0], '0' );
			return array( '' === $whole ? '0' : $whole, rtrim( $parts[1] ?? '', '0' ) );
		};
		$a = $normalize( $left );
		$b = $normalize( $right );
		if ( $a[0] !== $b[0] ) { return false; }
		$length = max( strlen( $a[1] ), strlen( $b[1] ) );
		return str_pad( $a[1], $length, '0' ) === str_pad( $b[1], $length, '0' );
	}

	private static function alert( string $ref, string $message ): void {
		if ( ! class_exists( '\PeptideHq\Alerts' ) ) { return; }
		try { \PeptideHq\Alerts::raise( 0, 'payment', 'ultipay-' . $ref, $message ); }
		catch ( \Throwable $ignored ) { /* 提醒失败不能影响收款。 */ }
	}
}
