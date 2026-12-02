<?php
/**
 * 本站付款页的准入判定，只对合成数据。
 * Run: php pay-guard-pure.php
 * 不加载 WordPress、不碰数据库、不发 HTTP。
 */
namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	function wp_parse_url( string $url, int $component = -1 ) { return parse_url( $url, $component ); }
}
namespace {
	use VialCove\Ultipay\Pay;
	require dirname( __DIR__ ) . '/includes/class-pay.php';

	$checks = 0;
	function check( string $name, bool $condition ): void {
		++$GLOBALS['checks'];
		if ( ! $condition ) { throw new \RuntimeException( 'Failed: ' . $name ); }
	}

	$ok = array(
		'exists' => true, 'ours' => true, 'key' => 'wc_order_AbCdEf123456',
		'paid' => false, 'needs_payment' => true,
		'checkout' => 'https://link.reevol.com/reevol/meiji/731521',
	);
	$key = 'wc_order_AbCdEf123456';

	// ---- 正常 ----
	check( '参数齐全就渲染', 'render' === Pay::decide( $ok, $key )['action'] );

	// ---- 订单密钥 ----
	check( '密钥不对就拒', 'deny' === Pay::decide( $ok, 'wc_order_AbCdEf123457' )['action'] );
	check( '空密钥就拒', 'deny' === Pay::decide( $ok, '' )['action'] );
	check( '前缀相同但被截断也拒', 'deny' === Pay::decide( $ok, 'wc_order_AbCdEf12345' )['action'] );
	check( '密钥后面多东西也拒', 'deny' === Pay::decide( $ok, $key . 'x' )['action'] );

	// ---- 订单归属 ----
	check( '订单不存在就拒', 'deny' === Pay::decide( array_merge( $ok, array( 'exists' => false ) ), $key )['action'] );
	check( '不是本通道的订单就拒', 'deny' === Pay::decide( array_merge( $ok, array( 'ours' => false ) ), $key )['action'] );
	check( '订单不存在时密钥对也没用', 'deny' === Pay::decide( array( 'exists' => false, 'ours' => true, 'key' => $key, 'paid' => false, 'needs_payment' => true, 'checkout' => $ok['checkout'] ), $key )['action'] );

	// ---- 已付款 / 不能再付 ----
	check( '已付款去收款成功页', 'received' === Pay::decide( array_merge( $ok, array( 'paid' => true ) ), $key )['action'] );
	check( '已付款优先于缺会话', 'received' === Pay::decide( array_merge( $ok, array( 'paid' => true, 'checkout' => '' ) ), $key )['action'] );
	check( '已取消/不需付款去收款成功页', 'received' === Pay::decide( array_merge( $ok, array( 'needs_payment' => false ) ), $key )['action'] );

	// ---- 没有可用的收银台地址 ----
	check( '没有收银台地址就回订单页', 'retry' === Pay::decide( array_merge( $ok, array( 'checkout' => '' ) ), $key )['action'] );
	check( 'http 地址不收', 'retry' === Pay::decide( array_merge( $ok, array( 'checkout' => 'http://link.reevol.com/x' ) ), $key )['action'] );
	check( 'javascript: 不收', 'retry' === Pay::decide( array_merge( $ok, array( 'checkout' => 'javascript:alert(1)' ) ), $key )['action'] );
	check( 'data: 不收', 'retry' === Pay::decide( array_merge( $ok, array( 'checkout' => 'data:text/html,<b>x' ) ), $key )['action'] );

	// ---- 地址本身（防止拼进 src 属性时越界）----
	check( '正常 https 可用', Pay::usable_checkout( 'https://link.reevol.com/reevol/meiji/731521' ) );
	check( '带查询串可用', Pay::usable_checkout( 'https://app.reevol.com/v1/checkout-v3?t=ch_abc.def.ghi' ) );
	check( '双引号不可用', ! Pay::usable_checkout( 'https://a.invalid/"onload=x' ) );
	check( '单引号不可用', ! Pay::usable_checkout( "https://a.invalid/'x" ) );
	check( '尖括号不可用', ! Pay::usable_checkout( 'https://a.invalid/<script>' ) );
	check( '反斜杠不可用', ! Pay::usable_checkout( 'https://a.invalid\\@evil.invalid' ) );
	check( '空格不可用', ! Pay::usable_checkout( 'https://a.invalid/ x' ) );
	check( '换行不可用', ! Pay::usable_checkout( "https://a.invalid/x\nLocation: y" ) );
	check( 'NUL 不可用', ! Pay::usable_checkout( "https://a.invalid/x\0y" ) );
	check( '空串不可用', ! Pay::usable_checkout( '' ) );
	check( '超长不可用', ! Pay::usable_checkout( 'https://a.invalid/' . str_repeat( 'x', 9000 ) ) );

	// ---- 钱包入口回报里的 via（只认两个固定值，别的都当成普通的「打开了收银台」）----
	check( 'apple 认', 'apple' === Pay::wallet_kind( 'apple' ) );
	check( 'google 认', 'google' === Pay::wallet_kind( 'google' ) );
	check( '空串不认', '' === Pay::wallet_kind( '' ) );
	check( '大小写不放宽', '' === Pay::wallet_kind( 'Apple' ) );
	check( '别的钱包名不认', '' === Pay::wallet_kind( 'paypal' ) );
	check( '带换行不认', '' === Pay::wallet_kind( "apple\n" ) );
	check( '带空格不认', '' === Pay::wallet_kind( ' google' ) );
	check( '数字不认', '' === Pay::wallet_kind( '1' ) );

	echo 'pay-guard-pure: ' . $checks . " 项通过\n";
}
