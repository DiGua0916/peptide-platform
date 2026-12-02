<?php
/**
 * 2026-12-02：结账页地址栏是付款链接（?pc_cart=…）。顾客去付款通道再按浏览器“返回”或刷新，
 * 会重新打开这个链接；以前每次都清空购物车和已填的邮箱地址。现在购物车和链接一样就不重置。
 *
 * 覆盖 Cart_Links::parse_items / same_cart（纯函数）：
 *   1. 解析 ID x 数量，没写数量算 1，同一个 ID 写两次加起来，写错的跳过；
 *   2. 一样的购物车（顺序不同也算）→ 一样；数量不同、多一件、少一件、空链接 → 不一样。
 *
 * 不需要 WordPress。运行：php cart-links-return-pure.php
 */
define( 'ABSPATH', __DIR__ . '/' );
require dirname( __DIR__ ) . '/includes/class-cart-links.php';

use PeptideCore\Cart_Links;

$checks = 0;
function check( string $label, bool $ok ): void {
	global $checks;
	if ( ! $ok ) {
		fwrite( STDERR, "FAIL: $label\n" );
		exit( 1 );
	}
	++$checks;
}

check( 'parse qty', array( 11917 => 2 ) === Cart_Links::parse_items( '11917x2' ) );
check( 'parse default qty 1', array( 5 => 1, 7 => 3 ) === Cart_Links::parse_items( '5,7x3' ) );
check( 'parse same id summed', array( 5 => 3 ) === Cart_Links::parse_items( '5x1,5x2' ) );
check( 'parse skips junk', array( 9 => 1 ) === Cart_Links::parse_items( 'abc,9,x2,' ) );
check( 'parse empty', array() === Cart_Links::parse_items( '' ) );

check( 'same cart', Cart_Links::same_cart( array( 11917 => 2 ), array( 11917 => 2 ) ) );
check( 'same cart any order', Cart_Links::same_cart( array( 1 => 1, 2 => 3 ), array( 2 => 3, 1 => 1 ) ) );
check( 'qty differs', ! Cart_Links::same_cart( array( 11917 => 2 ), array( 11917 => 1 ) ) );
check( 'cart has extra item', ! Cart_Links::same_cart( array( 1 => 1 ), array( 1 => 1, 2 => 1 ) ) );
check( 'cart missing item', ! Cart_Links::same_cart( array( 1 => 1, 2 => 1 ), array( 1 => 1 ) ) );
check( 'empty link never matches', ! Cart_Links::same_cart( array(), array() ) );
check( 'empty cart', ! Cart_Links::same_cart( array( 1 => 1 ), array() ) );

echo "cart-links-return-pure: {$checks} checks passed\n";
