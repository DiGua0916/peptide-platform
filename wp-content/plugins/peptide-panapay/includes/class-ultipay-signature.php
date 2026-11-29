<?php
/**
 * Ed25519 公钥验签（Ultipay 回调用）。
 *
 * 只验签，不加密、不签名、不持有私钥。公钥由管理员从收单方已登录的门户里取出来，
 * 保存在总后台的付款方式里；回调自己带来的任何公钥都不信。
 *
 * 为什么要从原始报文里取 data 的字节，而不是把解出来的数组重新编码一遍：
 * 签名是对收单方发出去的那串字节做的。我们重新编码会改键序、空格和转义，
 * 验签必然失败——文档也明确说「紧凑 JSON 不等于自行按键排序」。所以这里
 * 用一个最小的 JSON 扫描器，把 data 这个成员的原始子串原样切出来验。
 */
namespace VialCove\Panapay;

defined( 'ABSPATH' ) || exit;

final class Ultipay_Signature {

	/** 32 字节原始公钥；取不出来就返回空串（不抛，调用方按「没配公钥」处理）。 */
	public static function public_key( string $text ): string {
		$text = trim( $text );
		if ( '' === $text || strlen( $text ) > 4096 ) { return ''; }
		if ( str_contains( $text, 'BEGIN PUBLIC KEY' ) ) { return self::from_pem( $text ); }
		return self::from_openssh( $text );
	}

	/** ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAI… （允许后面带注释） */
	private static function from_openssh( string $text ): string {
		$parts = preg_split( '/\s+/', $text, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $parts ) || count( $parts ) < 2 || 'ssh-ed25519' !== $parts[0] ) { return ''; }
		$blob = base64_decode( $parts[1], true );
		if ( ! is_string( $blob ) ) { return ''; }
		// SSH 线格式：uint32 长度 + "ssh-ed25519"，再 uint32 长度 + 32 字节公钥。
		$type = self::ssh_string( $blob, 0 );
		if ( null === $type || 'ssh-ed25519' !== $type[0] ) { return ''; }
		$key = self::ssh_string( $blob, $type[1] );
		if ( null === $key || 32 !== strlen( $key[0] ) || $key[1] !== strlen( $blob ) ) { return ''; }
		return $key[0];
	}

	/** @return array{0:string,1:int}|null 取出一个 SSH string 和它结束后的位置 */
	private static function ssh_string( string $blob, int $at ): ?array {
		if ( $at < 0 || $at + 4 > strlen( $blob ) ) { return null; }
		$length = unpack( 'N', substr( $blob, $at, 4 ) );
		if ( ! is_array( $length ) || ! isset( $length[1] ) ) { return null; }
		$length = (int) $length[1];
		if ( $length < 0 || $length > 1024 || $at + 4 + $length > strlen( $blob ) ) { return null; }
		return array( substr( $blob, $at + 4, $length ), $at + 4 + $length );
	}

	/** PEM（SubjectPublicKeyInfo）：固定 12 字节前缀 + 32 字节公钥。 */
	private static function from_pem( string $text ): string {
		if ( ! preg_match( '/-----BEGIN PUBLIC KEY-----(.+?)-----END PUBLIC KEY-----/s', $text, $match ) ) { return ''; }
		$der = base64_decode( preg_replace( '/\s+/', '', $match[1] ) ?? '', true );
		if ( ! is_string( $der ) || 44 !== strlen( $der ) ) { return ''; }
		if ( "\x30\x2a\x30\x05\x06\x03\x2b\x65\x70\x03\x21\x00" !== substr( $der, 0, 12 ) ) { return ''; }
		return substr( $der, 12 );
	}

	/** 签名可能是 base64、base64url 或十六进制；都要求解出来正好 64 字节。 */
	public static function signature( string $text ): string {
		$text = trim( $text );
		if ( '' === $text || strlen( $text ) > 512 ) { return ''; }
		if ( 128 === strlen( $text ) && preg_match( '/\A[0-9a-fA-F]{128}\z/', $text ) ) {
			$raw = hex2bin( strtolower( $text ) );
			return is_string( $raw ) ? $raw : '';
		}
		foreach ( array( $text, strtr( $text, '-_', '+/' ) ) as $candidate ) {
			$padded = $candidate . str_repeat( '=', ( 4 - strlen( $candidate ) % 4 ) % 4 );
			$raw = base64_decode( $padded, true );
			if ( is_string( $raw ) && 64 === strlen( $raw ) ) { return $raw; }
		}
		return '';
	}

	public static function verify( string $message, string $signature, string $public_key ): bool {
		if ( 32 !== strlen( $public_key ) || 64 !== strlen( $signature ) || '' === $message ) { return false; }
		if ( ! function_exists( 'sodium_crypto_sign_verify_detached' ) ) { return false; }
		try { return sodium_crypto_sign_verify_detached( $signature, $message, $public_key ); }
		catch ( \Throwable $ignored ) { return false; }
	}

	/**
	 * 把顶层某个成员的原始 JSON 子串切出来（不解码、不重新编码）。
	 * 只认对象的顶层成员；格式不对就返回 null，由调用方拒收。
	 */
	public static function raw_member( string $json, string $key ): ?string {
		$length = strlen( $json );
		$at = self::skip_space( $json, 0 );
		if ( $at >= $length || '{' !== $json[ $at ] ) { return null; }
		$at = self::skip_space( $json, $at + 1 );
		if ( $at < $length && '}' === $json[ $at ] ) { return null; }
		while ( $at < $length ) {
			if ( '"' !== $json[ $at ] ) { return null; }
			$name = self::scan_string( $json, $at );
			if ( null === $name ) { return null; }
			$at = self::skip_space( $json, $name[1] );
			if ( $at >= $length || ':' !== $json[ $at ] ) { return null; }
			$start = self::skip_space( $json, $at + 1 );
			$end = self::scan_value( $json, $start );
			if ( null === $end ) { return null; }
			if ( $name[0] === $key ) { return substr( $json, $start, $end - $start ); }
			$at = self::skip_space( $json, $end );
			if ( $at >= $length ) { return null; }
			if ( '}' === $json[ $at ] ) { return null; }
			if ( ',' !== $json[ $at ] ) { return null; }
			$at = self::skip_space( $json, $at + 1 );
		}
		return null;
	}

	private static function skip_space( string $json, int $at ): int {
		$length = strlen( $json );
		while ( $at < $length && ( " " === $json[ $at ] || "\t" === $json[ $at ] || "\n" === $json[ $at ] || "\r" === $json[ $at ] ) ) { ++$at; }
		return $at;
	}

	/** @return array{0:string,1:int}|null 字符串的字面内容（只做基本转义）和结束后的位置 */
	private static function scan_string( string $json, int $at ): ?array {
		$length = strlen( $json );
		if ( $at >= $length || '"' !== $json[ $at ] ) { return null; }
		$out = '';
		for ( $i = $at + 1; $i < $length; $i++ ) {
			$char = $json[ $i ];
			if ( '\\' === $char ) {
				if ( $i + 1 >= $length ) { return null; }
				$next = $json[ $i + 1 ];
				$map = array( '"' => '"', '\\' => '\\', '/' => '/', 'b' => "\x08", 'f' => "\x0c", 'n' => "\n", 'r' => "\r", 't' => "\t" );
				if ( isset( $map[ $next ] ) ) { $out .= $map[ $next ]; $i++; continue; }
				if ( 'u' === $next ) {
					if ( $i + 5 >= $length || ! preg_match( '/\A[0-9a-fA-F]{4}\z/', substr( $json, $i + 2, 4 ) ) ) { return null; }
					$out .= '?'; $i += 5; continue;   // 键名不会用到转义字符，占位即可
				}
				return null;
			}
			if ( '"' === $char ) { return array( $out, $i + 1 ); }
			$out .= $char;
		}
		return null;
	}

	/** 返回这个值结束后的位置。 */
	private static function scan_value( string $json, int $at ): ?int {
		$length = strlen( $json );
		if ( $at >= $length ) { return null; }
		$char = $json[ $at ];
		if ( '"' === $char ) { $string = self::scan_string( $json, $at ); return null === $string ? null : $string[1]; }
		if ( '{' === $char || '[' === $char ) {
			$close = '{' === $char ? '}' : ']';
			$depth = 0;
			for ( $i = $at; $i < $length; $i++ ) {
				$current = $json[ $i ];
				if ( '"' === $current ) {
					$string = self::scan_string( $json, $i );
					if ( null === $string ) { return null; }
					$i = $string[1] - 1;
					continue;
				}
				if ( '{' === $current || '[' === $current ) { ++$depth; continue; }
				if ( '}' === $current || ']' === $current ) {
					--$depth;
					if ( 0 === $depth ) { return $close === $current ? $i + 1 : null; }
					if ( $depth < 0 ) { return null; }
				}
			}
			return null;
		}
		if ( preg_match( '/\A(?:true|false|null|-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?)/', substr( $json, $at, 32 ), $match ) ) {
			return $at + strlen( $match[0] );
		}
		return null;
	}
}
