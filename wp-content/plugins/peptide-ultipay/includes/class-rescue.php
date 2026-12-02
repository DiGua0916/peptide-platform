<?php
/**
 * 回头客走原来的付款方式（店主 2026-12-02）。
 *
 * 这条通道顶替了店里原来的 Credit card 之后，店主要一道保险：某位顾客用这条通道没付成，
 * 他再回来的时候，结账页要给他店里原来的付款方式——而且只给他，不是给所有人。
 *
 * 做法：对「这位顾客上一次用过这条通道、而且没在这条通道上付成」的请求，把本通道从结账页的列表里拿掉。
 * 本通道不在列表里，同名顶替就不发生，店里原来那一项自然显示出来（名称、位置都和以前一样）。
 *
 * 怎么认「同一位顾客」，命中一个就算：
 *   order   同一张订单：他回到这张订单的付款页重新付。
 *   browser 同一个浏览器：发起付款时种下的 cookie（带签名，记的是那张订单号，别人伪造不了）。
 *   account 同一个账号：登录顾客最近一张发起过本通道的订单。
 *   email   同一个邮箱：结账页上填的账单邮箱最近一张发起过本通道的订单。
 * 「没付成」= 那张订单不是在这条通道上付掉的（没付、取消、失败，或者后来换别的方式付的）。
 * 浏览器 / 账号 / 邮箱三种认法各找到一张订单时，以最新的那张为准：他后来在这条通道上付成了，就恢复正常。
 * 只看最近 DAYS 天。
 *
 * 判定是纯函数（decide / pack / unpack），单测在 tests/rescue-pure.php；下面其余的方法只是把
 * WordPress 里的事实取出来交给它。
 */
namespace VialCove\Ultipay;

defined( 'ABSPATH' ) || exit;

final class Rescue {

	public const COOKIE = 'vcu_r';
	public const DAYS = 30;
	private const NOTED = '_vc_ultipay_rescue_noted';

	/** 一次请求里结账页的列表会被算很多遍，查订单只查一遍。 */
	private static ?array $memo = null;

	// ---------------------------------------------------------------- 纯函数

	/** cookie 的值：订单号.时间.签名。 */
	public static function pack( int $order_id, int $time, string $secret ): string {
		return $order_id . '.' . $time . '.' . substr( hash_hmac( 'sha256', $order_id . '|' . $time, $secret ), 0, 32 );
	}

	/** @return int 订单号；格式不对、签名不对、时间在未来或已过期，一律 0。 */
	public static function unpack( string $value, int $now, string $secret, int $max_age ): int {
		if ( ! preg_match( '/\A([1-9][0-9]{0,11})\.([1-9][0-9]{9})\.([a-f0-9]{32})\z/D', $value, $m ) ) { return 0; }
		$id = (int) $m[1];
		$time = (int) $m[2];
		if ( $time > $now + 300 || $now - $time > $max_age ) { return 0; }
		return hash_equals( substr( hash_hmac( 'sha256', $id . '|' . $time, $secret ), 0, 32 ), $m[3] ) ? $id : 0;
	}

	/**
	 * @param array<string,mixed> $found 每种认法找到的那张订单（没找到就没有这个键或是 null）。
	 *        每张订单：id、attempted（发起过本通道）、paid_here（在本通道上付成了）、fresh（在 DAYS 天内）。
	 * @return string 命中的认法：order / browser / account / email；不该换回原来的付款方式返回 ''。
	 */
	public static function decide( array $found ): string {
		// 回到同一张订单重新付：就看这一张。
		$order = $found['order'] ?? null;
		if ( is_array( $order ) && ! empty( $order['attempted'] ) && empty( $order['paid_here'] ) ) { return 'order'; }
		// 其余三种认法：以最新的那张订单为准（订单号越大越新）。
		$best = null;
		$how = '';
		foreach ( array( 'browser', 'account', 'email' ) as $key ) {
			$o = $found[ $key ] ?? null;
			if ( ! is_array( $o ) || empty( $o['attempted'] ) || empty( $o['fresh'] ) ) { continue; }
			if ( null === $best || (int) ( $o['id'] ?? 0 ) > (int) ( $best['id'] ?? 0 ) ) { $best = $o; $how = $key; }
		}
		return null !== $best && empty( $best['paid_here'] ) ? $how : '';
	}

	// ---------------------------------------------------------------- 店铺里的事实

	private static function secret(): string { return wp_salt( 'auth' ) . '|vc-ultipay-rescue'; }

	/** 顾客发起了一次本通道的付款：在他的浏览器里记下这张订单。种不上也不影响付款。 */
	public static function remember( \WC_Order $order ): void {
		if ( headers_sent() || $order->get_id() < 1 ) { return; }
		$value = self::pack( $order->get_id(), time(), self::secret() );
		setcookie( self::COOKIE, $value, array(
			'expires' => time() + self::DAYS * DAY_IN_SECONDS, 'path' => '/', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax',
		) );
		$_COOKIE[ self::COOKIE ] = $value;
	}

	/** @return array{id:int,attempted:bool,paid_here:bool,fresh:bool} */
	public static function facts( \WC_Order $order ): array {
		$created = $order->get_date_created();
		return array(
			'id'        => $order->get_id(),
			'attempted' => (int) $order->get_meta( '_vc_ultipay_attempt' ) > 0,
			'paid_here' => $order->is_paid() && Gateway::ID === $order->get_payment_method(),
			'fresh'     => null !== $created && ( time() - $created->getTimestamp() ) <= self::DAYS * DAY_IN_SECONDS,
		);
	}

	/** 这位顾客最近一张发起过本通道的订单。 */
	private static function latest( array $who ): ?\WC_Order {
		$orders = wc_get_orders( array_merge( array(
			'type'         => 'shop_order',
			'limit'        => 1,
			// 按订单号取最新的：订单号只增不减；按创建时间排的话，同一秒里的两张单谁在前不确定。
			'orderby'      => 'ID',
			'order'        => 'DESC',
			'status'       => array_merge( array_keys( wc_get_order_statuses() ), array( 'wc-checkout-draft' ) ),
			'date_created' => '>' . ( time() - self::DAYS * DAY_IN_SECONDS ),
			'meta_query'   => array( array( 'key' => '_vc_ultipay_attempt', 'compare' => 'EXISTS' ) ),
		), $who ) );
		return is_array( $orders ) && isset( $orders[0] ) && $orders[0] instanceof \WC_Order ? $orders[0] : null;
	}

	/** @return array{how:string,order:?\WC_Order} */
	private static function resolve(): array {
		if ( null !== self::$memo ) { return self::$memo; }
		$found = array();
		$orders = array();
		try {
			// 同一张订单：订单付款页，而且地址里的密钥对得上。
			if ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-pay' ) ) {
				global $wp;
				$id = isset( $wp->query_vars['order-pay'] ) ? absint( $wp->query_vars['order-pay'] ) : 0;
				$key = isset( $_GET['key'] ) && is_string( $_GET['key'] ) ? wc_clean( wp_unslash( $_GET['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$order = $id > 0 ? wc_get_order( $id ) : null;
				if ( $order instanceof \WC_Order && '' !== $key && hash_equals( (string) $order->get_order_key(), (string) $key ) ) { $orders['order'] = $order; }
			}
			// 同一个浏览器。
			$cookie = isset( $_COOKIE[ self::COOKIE ] ) && is_string( $_COOKIE[ self::COOKIE ] ) ? $_COOKIE[ self::COOKIE ] : '';
			$id = '' !== $cookie ? self::unpack( $cookie, time(), self::secret(), self::DAYS * DAY_IN_SECONDS ) : 0;
			if ( $id > 0 ) {
				$order = wc_get_order( $id );
				if ( $order instanceof \WC_Order ) { $orders['browser'] = $order; }
			}
			// 同一个账号。
			$user = get_current_user_id();
			if ( $user > 0 ) {
				$order = self::latest( array( 'customer_id' => $user ) );
				if ( $order ) { $orders['account'] = $order; }
			}
			// 同一个邮箱（结账页上填的账单邮箱，随顾客输入更新到会话里）。
			$email = function_exists( 'WC' ) && WC()->customer ? strtolower( trim( (string) WC()->customer->get_billing_email() ) ) : '';
			if ( '' !== $email && is_email( $email ) ) {
				$order = self::latest( array( 'billing_email' => $email ) );
				if ( $order ) { $orders['email'] = $order; }
			}
			foreach ( $orders as $how => $order ) { $found[ $how ] = self::facts( $order ); }
		} catch ( \Throwable $error ) {
			// 认不出来就当成新顾客，照常走本通道；不能因为这道保险把结账页弄坏。
			$found = array();
			$orders = array();
		}
		$how = self::decide( $found );
		self::$memo = array( 'how' => $how, 'order' => '' !== $how ? ( $orders[ $how ] ?? null ) : null );
		return self::$memo;
	}

	/** 这次请求认出来的依据（order / browser / account / email），没认出来是 ''。 */
	public static function reason(): string { return self::resolve()['how']; }

	/** 测试用：清掉本次请求里记下的结论。 */
	public static function forget(): void { self::$memo = null; }

	/**
	 * 结账页的付款方式列表：这位顾客上次用本通道没付成，就把本通道拿掉，让店里原来的付款方式显示出来。
	 * 排在「同名顶替」之前（优先级 90 < 100）。别的付款方式一个都没有时不拿，免得顾客没法付款。
	 */
	public static function filter( $gateways ) {
		if ( ! is_array( $gateways ) || ! isset( $gateways[ Gateway::ID ] ) || count( $gateways ) < 2 ) { return $gateways; }
		$own = $gateways[ Gateway::ID ];
		if ( ! $own instanceof Gateway || ! $own->falls_back() ) { return $gateways; }
		$found = self::resolve();
		if ( '' === $found['how'] ) { return $gateways; }
		self::note( $found['how'], $found['order'] );
		unset( $gateways[ Gateway::ID ] );
		return $gateways;
	}

	/** 在那张没付成的订单上留一条备注（只留一次），店主能看到这道保险起了作用、是凭什么认出来的。 */
	private static function note( string $how, ?\WC_Order $order ): void {
		if ( ! $order instanceof \WC_Order || '' !== (string) $order->get_meta( self::NOTED ) ) { return; }
		$labels = array( 'order' => '回到这张订单重新付款', 'browser' => '同一个浏览器', 'account' => '同一个账号', 'email' => '同一个账单邮箱' );
		try {
			$order->update_meta_data( self::NOTED, $how . '|' . time() );
			$order->add_order_note( sprintf( 'Ultipay：这位顾客上次用这条通道没付成，现在又回来结账（认出来的依据：%s）。结账页已经给他换回店里原来的付款方式。', $labels[ $how ] ?? $how ) );
			$order->save();
		} catch ( \Throwable $error ) { /* 备注留不上不影响结账 */ }
	}
}
