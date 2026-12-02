<?php
/**
 * 同名顶替的排序规则，只对合成数据。
 * Run: php replace-pure.php
 * 不加载 WordPress、不碰数据库、不发 HTTP。
 */
namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	use VialCove\Ultipay\Replace;
	require dirname( __DIR__ ) . '/includes/class-replace.php';

	$checks = 0;
	function check( string $name, bool $condition ): void {
		++$GLOBALS['checks'];
		if ( ! $condition ) { throw new \RuntimeException( 'Failed: ' . $name ); }
	}
	$own = 'vc_ultipay';

	// ---- 李军店的真实情况：原来是 Credit card、WALLET，本通道注册在最后 ----
	check( '顶上同名的那一项，排在它原来的位置', array( $own, 'pp_wallet' ) === Replace::order( array( 'pp_card' => 'Credit card', 'pp_wallet' => 'WALLET', $own => 'Credit card' ), $own ) );
	check( '同名的在中间也一样', array( 'a', $own, 'c' ) === Replace::order( array( 'a' => 'Bank', 'pp_card' => 'Credit card', 'c' => 'WALLET', $own => 'Credit card' ), $own ) );
	check( '本通道本来就排在前面，留在前面', array( $own, 'pp_wallet' ) === Replace::order( array( $own => 'Credit card', 'pp_card' => 'Credit card', 'pp_wallet' => 'WALLET' ), $own ) );
	check( '多个同名的全部拿掉，只留本通道', array( $own, 'w' ) === Replace::order( array( 'x' => 'Credit card', 'w' => 'WALLET', 'y' => 'credit card', $own => 'Credit card' ), $own ) );

	// ---- 名称比较 ----
	check( '不分大小写', array( $own ) === Replace::order( array( 'pp_card' => 'CREDIT CARD', $own => 'Credit card' ), $own ) );
	check( '首尾和中间多余的空白不算', array( $own ) === Replace::order( array( 'pp_card' => "  Credit   card\t", $own => 'Credit card' ), $own ) );
	check( '名称不同就不动（主站原来的 GoodCard）', array( 'pp_card', 'pp_wallet', $own ) === Replace::order( array( 'pp_card' => 'Credit card', 'pp_wallet' => 'WALLET', $own => 'GoodCard' ), $own ) );
	check( '只是包含不算同名', array( 'pp_card', $own ) === Replace::order( array( 'pp_card' => 'Credit card (Visa)', $own => 'Credit card' ), $own ) );
	check( '测试商户的名称带后缀，不顶替', array( 'pp_card', $own ) === Replace::order( array( 'pp_card' => 'Credit card', $own => 'Credit card （测试）' ), $own ) );

	// ---- 本通道不在列表里 = 这家店现在不可用：什么都不动，原来的照常显示 ----
	check( '本通道不可用时原样返回', array( 'pp_card', 'pp_wallet' ) === Replace::order( array( 'pp_card' => 'Credit card', 'pp_wallet' => 'WALLET' ), $own ) );
	check( '空列表', array() === Replace::order( array(), $own ) );
	check( '本通道名称为空时不动', array( 'pp_card', $own ) === Replace::order( array( 'pp_card' => '', $own => '' ), $own ) );
	check( '只有本通道', array( $own ) === Replace::order( array( $own => 'Credit card' ), $own ) );

	// ---- 其它付款方式的相对顺序不变 ----
	check( '其它项顺序不变', array( 'a', $own, 'b', 'c' ) === Replace::order( array( 'a' => 'A', 'pp_card' => 'Credit card', 'b' => 'B', $own => 'Credit card', 'c' => 'C' ), $own ) );

	echo 'replace-pure: ' . $checks . " 项通过\n";
}
