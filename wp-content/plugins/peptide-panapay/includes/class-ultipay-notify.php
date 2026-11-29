<?php
/**
 * Ultipay 支付回调接收（2026-11-29 接入）。
 *
 * 和原协议的 /hub/notify 完全分开：报文、签名、事件名都不一样，混在一个入口里只会互相削弱。
 *
 * 两层来源校验，缺一不可：
 *   1. 地址里带每个付款方式独有的 token——收单方后台里填的就是这条带 token 的地址。
 *      还没开验签的阶段，这是唯一能挡住伪造 SUCCESS 的东西。
 *   2. 开了验签之后，再用「这次付款冻结下来的平台公钥」验 Ed25519。账户后来换了公钥，
 *      在途付款照旧用它自己那一把（和原协议冻结密钥的做法一致）。
 *
 * 按文档来的几条：
 * - 只有 charge.buyer.succeeded 会推动订单。payout.ready 是资金就绪，只记录，不再记一次收款。
 * - 退款和部分退款只记录并开提醒，不自动改订单：回调里没有「本次退款金额」，
 *   只按「订单号＋状态」去重会漏掉后续退款，必须人工对明细。
 * - 金额币种以我们自己订单冻结的为准；回调带了就比对，不一致就拒收并开提醒。
 * - 先落库再返 2xx（回调超时约 10 秒），回写店铺由原来的 outbox 和定时任务做。
 */
namespace VialCove\Panapay;

defined( 'ABSPATH' ) || exit;

final class Ultipay_Notify {

	public const ROUTE = '/hub/ultipay-notify';

	/** 文档第 8 节：event → status。只有第一个推动订单。 */
	private const EVENTS = array(
		'charge.buyer.succeeded'          => 'SUCCESS',
		'payout.ready'                    => 'SUCCESS',
		'charge.buyer.refunded'           => 'REFUNDED',
		'charge.buyer.partially-refunded' => 'PARTIALLY_REFUNDED',
	);

	public static function url( string $token ): string {
		return add_query_arg( array( 'rest_route' => '/' . Hub_Protocol::NS . self::ROUTE, 't' => $token ), home_url( '/' ) );
	}

	public static function handle( \WP_REST_Request $request ): \WP_REST_Response {
		try {
			$body = (string) $request->get_body();
			if ( strlen( $body ) > 65536 ) { throw new Protocol_Error( 'invalid_notification', 413 ); }
			$account = self::account( $request );
			$envelope = self::envelope( $body );
			$fields = self::fields( $envelope['data'] );
			$row = Hub_Store::get( $fields['reference'] );
			if ( ! $row ) { throw new Protocol_Error( 'invalid_notification', 404 ); }
			$frozen = self::frozen( $row );
			if ( 'ultipay' !== $frozen['protocol'] ) { throw new Protocol_Error( 'invalid_notification', 400 ); }
			if ( $row['test_mode'] && 'production' === wp_get_environment_type() ) { throw new Protocol_Error( 'invalid_notification', 400 ); }

			// 这次付款冻结的平台公钥。有就必须验过，没有就只能是还没开验签的那一批。
			$key = Ultipay_Signature::public_key( Crypto::decrypt( $row['secret_box'], 'hub-provider' ) );
			if ( '' !== $key ) {
				if ( null === $envelope['raw'] || '' === $envelope['sign'] ) {
					Hub_Details::record( (string) $row['ref'], 'notify', '回调缺少签名', array( 'event' => $fields['event'] ) );
					throw new Protocol_Error( 'invalid_notification', 400 );
				}
				if ( ! Ultipay_Signature::verify( $envelope['raw'], Ultipay_Signature::signature( $envelope['sign'] ), $key ) ) {
					Hub_Details::record( (string) $row['ref'], 'notify', '回调验签失败', array( 'event' => $fields['event'] ) );
					self::alert( 'verify:' . $row['ref'], sprintf( '付款 %1$s 的回调验签没通过，已拒收并保留记录。处理：核对总后台里保存的平台公钥和收单方门户里的是否一致；不要为了收单把验签关掉。', (string) $row['ref'] ) );
					throw new Protocol_Error( 'invalid_notification', 400 );
				}
			} elseif ( self::requires_signature( $account ) ) {
				// 账户已经要求验签，但这笔付款创建时还没有公钥：只能是上线切换前的在途单。
				Hub_Details::record( (string) $row['ref'], 'notify', '在途付款按未验签接收', array( 'event' => $fields['event'] ) );
			}

			// 商户对不上（比如换了商户号），不收。
			if ( '' !== $fields['merchant'] && '' !== $frozen['mchid'] && ! hash_equals( $frozen['mchid'], $fields['merchant'] ) ) {
				Hub_Details::record( (string) $row['ref'], 'notify', '回调商户号对不上', array( 'merchant_id' => $fields['merchant'] ) );
				throw new Protocol_Error( 'invalid_notification', 400 );
			}
			// 回调带了金额币种就比对；以订单冻结的为准，不一致坚决不收。
			if ( ! self::amount_matches( $row, $fields ) ) {
				Hub_Details::record( (string) $row['ref'], 'notify', '回调金额与订单不一致', array( 'amount' => $fields['amount'], 'currency' => $fields['currency'], 'order_amount' => (string) $row['amount'], 'order_currency' => (string) $row['currency'] ) );
				self::alert( 'amount:' . $row['ref'], sprintf( '付款 %1$s 的回调金额（%2$s %3$s）和订单金额（%4$s %5$s）不一致，已拒收。处理：按 Checkout ID 到收单方门户核对这一笔，不要手工改订单状态。', (string) $row['ref'], $fields['currency'], $fields['amount'], (string) $row['currency'], (string) $row['amount'] ) );
				throw new Protocol_Error( 'invalid_notification', 400 );
			}

			Hub_Details::record( (string) $row['ref'], 'notify', $fields['event'], self::detail( $fields ) );

			if ( 'charge.buyer.succeeded' === $fields['event'] ) {
				if ( '' === $fields['transaction'] ) { throw new Protocol_Error( 'invalid_notification', 400 ); }
				Hub_Store::receive( $row, 'SUCCEEDED', $fields['transaction'] );
				return self::ok();
			}
			if ( 'payout.ready' === $fields['event'] ) {
				// 资金就绪：只是阶段变化，不是第二笔收款。
				return self::ok();
			}
			// 退款、部分退款：留证据 + 开提醒，等人工按明细处理。
			self::alert( 'refund:' . $row['ref'], sprintf( '付款 %1$s 收到%2$s通知（Checkout ID %3$s）。回调不带本次退款金额，请到收单方门户按 Checkout ID 核对退款明细和累计金额，再决定店铺订单怎么处理。', (string) $row['ref'], 'REFUNDED' === self::EVENTS[ $fields['event'] ] ? '全额退款' : '部分退款', '' !== $fields['transaction'] ? $fields['transaction'] : '（未提供）' ) );
			return self::ok();
		} catch ( \Throwable $error ) {
			$status = $error instanceof Protocol_Error ? (int) $error->getCode() : 503;
			if ( ! in_array( $status, array( 400, 401, 403, 404, 409, 413, 503 ), true ) ) { $status = 503; }
			return new \WP_REST_Response( 'notification_not_accepted', $status );
		}
	}

	private static function ok(): \WP_REST_Response {
		return new \WP_REST_Response( 'ok', 200 );
	}

	/** 地址里的 token 必须精确命中一个在用的 Ultipay 付款方式。 */
	private static function account( \WP_REST_Request $request ): array {
		$token = $request->get_param( 't' );
		if ( ! is_string( $token ) || 1 !== preg_match( '/\A[a-f0-9]{32}\z/D', $token ) ) { throw new Protocol_Error( 'invalid_notification', 401 ); }
		$found = null;
		foreach ( Hub_Accounts::all() as $row ) {
			if ( 'ultipay' !== ( $row['protocol'] ?? '' ) ) { continue; }
			$candidate = (string) ( $row['notify_token'] ?? '' );
			if ( 32 !== strlen( $candidate ) ) { continue; }
			if ( hash_equals( $candidate, $token ) ) { $found = $row; }
		}
		if ( null === $found ) { throw new Protocol_Error( 'invalid_notification', 401 ); }
		return $found;
	}

	private static function requires_signature( array $account ): bool {
		return '' !== Ultipay_Signature::public_key( (string) ( $account['platform_key'] ?? '' ) );
	}

	/**
	 * 报文可能是原始 JSON，也可能是 {data, sign}。
	 * 是 {data, sign} 时，raw 是 data 成员的**原始字节**（验签只能用它）。
	 *
	 * @return array{data:array,raw:?string,sign:string}
	 */
	private static function envelope( string $body ): array {
		$parsed = json_decode( $body, true, 32 );
		if ( ! is_array( $parsed ) || array_is_list( $parsed ) ) { throw new Protocol_Error( 'invalid_notification', 400 ); }
		$wrapped = array_key_exists( 'data', $parsed ) && array_key_exists( 'sign', $parsed ) && count( $parsed ) <= 3;
		if ( ! $wrapped ) { return array( 'data' => $parsed, 'raw' => null, 'sign' => '' ); }
		if ( ! is_array( $parsed['data'] ) || array_is_list( $parsed['data'] ) || ! is_string( $parsed['sign'] ) ) { throw new Protocol_Error( 'invalid_notification', 400 ); }
		$raw = Ultipay_Signature::raw_member( $body, 'data' );
		if ( null === $raw || '' === $raw ) { throw new Protocol_Error( 'invalid_notification', 400 ); }
		return array( 'data' => $parsed['data'], 'raw' => $raw, 'sign' => $parsed['sign'] );
	}

	/**
	 * @return array{event:string,reference:string,merchant:string,transaction:string,provider_order:string,amount:string,currency:string,event_id:string}
	 */
	private static function fields( array $data ): array {
		$event = $data['event'] ?? null;
		if ( ! is_string( $event ) || ! isset( self::EVENTS[ $event ] ) ) { throw new Protocol_Error( 'invalid_notification', 400 ); }
		$status = $data['status'] ?? null;
		if ( ! is_string( $status ) || self::EVENTS[ $event ] !== $status ) { throw new Protocol_Error( 'invalid_notification', 400 ); }
		$reference = self::text( $data, 'merchant_order_id', 96 );
		if ( '' === $reference ) { throw new Protocol_Error( 'invalid_notification', 400 ); }
		$transaction = self::text( $data, 'reevol_checkout_id', 512 );
		if ( '' === $transaction ) { $transaction = self::text( $data, 'checkout_id', 512 ); }
		$provider_order = self::text( $data, 'order_id', 64 );
		if ( '' === $transaction ) { $transaction = $provider_order; }
		if ( '' !== $transaction && ! preg_match( '/\A[\x21-\x7e]{1,512}\z/D', $transaction ) ) { throw new Protocol_Error( 'invalid_notification', 400 ); }
		return array(
			'event'          => $event,
			'reference'      => $reference,
			'merchant'       => self::text( $data, 'merchant_id', 128 ),
			'transaction'    => $transaction,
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

	/** 这次付款创建时冻结下来的协议和商户号。 */
	private static function frozen( array $row ): array {
		$out = array( 'protocol' => 'panapay', 'mchid' => '' );
		$box = $row['hosts_box'] ?? '';
		if ( ! is_string( $box ) || '' === $box ) { return $out; }
		$trust = json_decode( Crypto::decrypt( $box, 'hub-hosts' ), true, 8 );
		if ( ! is_array( $trust ) ) { return $out; }
		if ( isset( $trust['protocol'] ) && is_string( $trust['protocol'] ) ) { $out['protocol'] = $trust['protocol']; }
		if ( isset( $trust['mchid'] ) && is_string( $trust['mchid'] ) ) { $out['mchid'] = $trust['mchid']; }
		return $out;
	}

	private static function detail( array $fields ): array {
		return array(
			'event'      => $fields['event'],
			'status'     => self::EVENTS[ $fields['event'] ],
			'checkout'   => $fields['transaction'],
			'order_id'   => $fields['provider_order'],
			'event_id'   => $fields['event_id'],
			'amount'     => $fields['amount'],
			'currency'   => $fields['currency'],
		);
	}

	private static function alert( string $ref, string $message ): void {
		if ( ! class_exists( '\PeptideHq\Alerts' ) ) { return; }
		try { \PeptideHq\Alerts::raise( 0, 'payment', 'ultipay-' . $ref, $message ); }
		catch ( \Throwable $ignored ) { /* 提醒失败不能影响收款。 */ }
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
}
