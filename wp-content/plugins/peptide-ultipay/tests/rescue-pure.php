<?php
/**
 * 「回头客走原来的付款方式」的判定和 cookie 签名，只对合成数据。
 * Run: php rescue-pure.php
 * 不加载 WordPress、不碰数据库、不发 HTTP。
 */
namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	use VialCove\Ultipay\Rescue;
	require dirname( __DIR__ ) . '/includes/class-rescue.php';

	$checks = 0;
	function check( string $name, bool $condition ): void {
		++$GLOBALS['checks'];
		if ( ! $condition ) { throw new \RuntimeException( 'Failed: ' . $name ); }
	}
	$o = static fn( int $id, bool $paid_here, bool $attempted = true, bool $fresh = true ) => array( 'id' => $id, 'attempted' => $attempted, 'paid_here' => $paid_here, 'fresh' => $fresh );

	// ---- 新顾客 ----
	check( '什么都没认出来 = 新顾客，照常走本通道', '' === Rescue::decide( array() ) );
	check( '找到的订单没发起过本通道，不算', '' === Rescue::decide( array( 'browser' => $o( 10, false, false ) ) ) );

	// ---- 上次没付成：换回原来的 ----
	check( '同一个浏览器，上次没付成', 'browser' === Rescue::decide( array( 'browser' => $o( 10, false ) ) ) );
	check( '同一个邮箱，上次没付成', 'email' === Rescue::decide( array( 'email' => $o( 10, false ) ) ) );
	check( '同一个账号，上次没付成', 'account' === Rescue::decide( array( 'account' => $o( 10, false ) ) ) );
	check( '回到同一张订单重新付', 'order' === Rescue::decide( array( 'order' => $o( 10, false ) ) ) );
	check( '同一张订单优先于别的认法', 'order' === Rescue::decide( array( 'order' => $o( 10, false ), 'browser' => $o( 12, true ) ) ) );

	// ---- 上次付成了：照常走本通道 ----
	check( '同一个浏览器，上次在本通道付成了', '' === Rescue::decide( array( 'browser' => $o( 10, true ) ) ) );
	check( '同一个邮箱，上次在本通道付成了', '' === Rescue::decide( array( 'email' => $o( 10, true ) ) ) );

	// ---- 几种认法找到不同的订单：以最新的那张为准 ----
	check( '旧的没付成、新的付成了 → 照常', '' === Rescue::decide( array( 'browser' => $o( 10, false ), 'email' => $o( 20, true ) ) ) );
	check( '旧的付成了、新的没付成 → 换回原来的', 'email' === Rescue::decide( array( 'browser' => $o( 10, true ), 'email' => $o( 20, false ) ) ) );
	check( '同一张订单被两种认法找到，报靠前的那种', 'browser' === Rescue::decide( array( 'browser' => $o( 10, false ), 'email' => $o( 10, false ) ) ) );

	// ---- 时间窗 ----
	check( '超过时间窗的不算', '' === Rescue::decide( array( 'browser' => $o( 10, false, true, false ) ) ) );
	check( '超过时间窗的旧单不影响新单的结论', 'email' === Rescue::decide( array( 'browser' => $o( 30, true, true, false ), 'email' => $o( 20, false ) ) ) );
	check( '同一张订单重新付不看时间窗', 'order' === Rescue::decide( array( 'order' => $o( 10, false, true, false ) ) ) );
	check( '订单已经在本通道付了，回到它的付款页不算', '' === Rescue::decide( array( 'order' => $o( 10, true ) ) ) );

	// ---- cookie：订单号.时间.签名 ----
	$secret = 'unit-test-secret';
	$now = 1796200000;
	$value = Rescue::pack( 12017, $now, $secret );
	check( '格式是 订单号.时间.32位签名', 1 === preg_match( '/\A12017\.1796200000\.[a-f0-9]{32}\z/', $value ) );
	check( '自己签的能解出订单号', 12017 === Rescue::unpack( $value, $now + 60, $secret, 30 * 86400 ) );
	check( '改了订单号就不认', 0 === Rescue::unpack( str_replace( '12017.', '12018.', $value ), $now + 60, $secret, 30 * 86400 ) );
	check( '改了时间就不认', 0 === Rescue::unpack( str_replace( '.1796200000.', '.1796200001.', $value ), $now + 60, $secret, 30 * 86400 ) );
	check( '改了签名就不认', 0 === Rescue::unpack( substr( $value, 0, -1 ) . ( 'a' === substr( $value, -1 ) ? 'b' : 'a' ), $now + 60, $secret, 30 * 86400 ) );
	check( '别的店的密钥签的不认', 0 === Rescue::unpack( Rescue::pack( 12017, $now, 'another-store' ), $now + 60, $secret, 30 * 86400 ) );
	check( '过期不认', 0 === Rescue::unpack( $value, $now + 31 * 86400, $secret, 30 * 86400 ) );
	check( '刚好在期限内还认', 12017 === Rescue::unpack( $value, $now + 30 * 86400, $secret, 30 * 86400 ) );
	check( '时间在未来的不认', 0 === Rescue::unpack( Rescue::pack( 12017, $now + 3600, $secret ), $now, $secret, 30 * 86400 ) );
	foreach ( array( '', '12017', '12017.1796200000', '0.1796200000.' . str_repeat( 'a', 32 ), '12017.1796200000.' . str_repeat( 'g', 32 ), "12017.1796200000." . str_repeat( 'a', 32 ) . "\n", '-1.1796200000.' . str_repeat( 'a', 32 ), '12017.17962.' . str_repeat( 'a', 32 ) ) as $bad ) {
		check( '格式不对的不认：' . wp_basename_safe( $bad ), 0 === Rescue::unpack( $bad, $now, $secret, 30 * 86400 ) );
	}

	echo 'rescue-pure: ' . $checks . " 项通过\n";
}
namespace {
	function wp_basename_safe( string $s ): string { return substr( preg_replace( '/[^\x20-\x7e]/', '?', $s ), 0, 24 ); }
}
