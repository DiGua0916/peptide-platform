<?php
/**
 * 同名顶替（店主 2026-12-02）。
 *
 * 店主不要在结账页多出一个新的付款方式，而是让这个通道直接顶上原来那个同名的（比如 Credit card）：
 * 顾客看到的还是原来那一项，只是换成走这个通道。
 *
 * 这里只有纯函数，钩子在 Bridge 里。只认「顾客看到的名称」，不认是哪一套支付——所以和别的支付插件
 * 之间没有任何调用关系，对方的配置一个字都不用改；本通道在这家店不可用时（没授权、总后台取不到策略）
 * 它根本不在结账页的列表里，这段逻辑不会执行，原来的付款方式照常显示。
 */
namespace VialCove\Ultipay;

defined( 'ABSPATH' ) || exit;

final class Replace {

	/** 比较用的名称：去首尾空白、连续空白当一个、不分大小写。 */
	public static function key( string $title ): string {
		return strtolower( trim( (string) preg_replace( '/\s+/u', ' ', $title ) ) );
	}

	/**
	 * @param array<string,string> $titles 付款方式编号 => 顾客看到的名称，按结账页现在的顺序。
	 * @param string               $own    本通道的编号。
	 * @return string[] 处理后的编号顺序：和本通道同名的其它付款方式拿掉，本通道排到「它们和自己」里最靠前的那个位置。
	 *                  没有同名的，就原样返回。
	 */
	public static function order( array $titles, string $own ): array {
		$ids = array_map( 'strval', array_keys( $titles ) );
		if ( ! isset( $titles[ $own ] ) ) { return $ids; }
		$key = self::key( (string) $titles[ $own ] );
		if ( '' === $key ) { return $ids; }
		$out = array();
		$placed = false;
		$hit = false;
		foreach ( $titles as $id => $title ) {
			$id = (string) $id;
			$same = $id !== $own && self::key( (string) $title ) === $key;
			if ( $same ) { $hit = true; }
			if ( $id === $own || $same ) {
				if ( ! $placed ) { $out[] = $own; $placed = true; }
				continue;
			}
			$out[] = $id;
		}
		return $hit ? $out : $ids;
	}
}
