<?php
/**
 * 收件箱用的邮件解析（2026-12-02）：把一封原始邮件（RFC 822 / MIME）拆成发件人、主题、正文。
 *
 * - 只取收件箱要显示的东西：From / Reply-To / To / Subject / Date / Message-ID / In-Reply-To / References，
 *   纯文本正文、HTML 正文，和附件的名字、类型、大小（附件内容不保存）。
 * - 支持 multipart（嵌套）、base64、quoted-printable、各种字符集（转成 UTF-8）、=?UTF-8?B?…?= 这类编码过的头。
 * - 纯函数，不依赖 WordPress，也不需要 mailparse 扩展（服务器上没有）。
 *
 * @package PeptideCore
 */

namespace PeptideCore;

defined( 'ABSPATH' ) || exit;

final class Mime_Parser {

	/** 最多拆几层 / 几个部分，防止恶意邮件把解析拖死。 */
	private const MAX_DEPTH = 6;
	private const MAX_PARTS = 60;

	/**
	 * @return array{from_email:string,from_name:string,reply_to:string,to:string,subject:string,date:int,message_id:string,in_reply_to:string,references:string,text:string,html:string,attachments:array<int,array{name:string,type:string,size:int}>}
	 */
	public static function parse( string $raw ): array {
		$raw = str_replace( array( "\r\n", "\r" ), "\n", $raw );
		[ $head, $body ] = self::split( $raw );
		$h = self::headers( $head );
		$out = array(
			'from_email'  => '',
			'from_name'   => '',
			'reply_to'    => '',
			'to'          => '',
			'subject'     => self::decode_header( $h['subject'] ?? '' ),
			'date'        => 0,
			'message_id'  => self::angle( $h['message-id'] ?? '' ),
			'in_reply_to' => self::angle( $h['in-reply-to'] ?? '' ),
			'references'  => trim( (string) preg_replace( '/\s+/', ' ', $h['references'] ?? '' ) ),
			'text'        => '',
			'html'        => '',
			'attachments' => array(),
		);
		[ $out['from_name'], $out['from_email'] ] = self::address( self::decode_header( $h['from'] ?? '' ) );
		$out['reply_to'] = self::address( self::decode_header( $h['reply-to'] ?? '' ) )[1];
		$out['to']       = self::address( self::decode_header( $h['to'] ?? '' ) )[1];
		$ts = isset( $h['date'] ) ? strtotime( $h['date'] ) : false;
		$out['date'] = false === $ts ? 0 : (int) $ts;
		$count = 0;
		self::walk( $h, $body, $out, 0, $count );
		$out['text'] = trim( $out['text'] );
		$out['html'] = trim( $out['html'] );
		return $out;
	}

	/** 头和正文之间是第一行空行。 */
	private static function split( string $raw ): array {
		$pos = strpos( $raw, "\n\n" );
		if ( false === $pos ) {
			return array( $raw, '' );
		}
		return array( substr( $raw, 0, $pos ), substr( $raw, $pos + 2 ) );
	}

	/** @return array<string,string> 小写的头名 → 值（续行合并；同名的取第一个）。 */
	public static function headers( string $head ): array {
		$head = (string) preg_replace( "/\n[ \t]+/", ' ', $head );
		$out  = array();
		foreach ( explode( "\n", $head ) as $line ) {
			$i = strpos( $line, ':' );
			if ( false === $i || 0 === $i ) {
				continue;
			}
			$k = strtolower( trim( substr( $line, 0, $i ) ) );
			if ( ! isset( $out[ $k ] ) ) {
				$out[ $k ] = trim( substr( $line, $i + 1 ) );
			}
		}
		return $out;
	}

	/** Content-Type 这类头：值 + 参数（boundary、charset、name）。 */
	public static function params( string $value ): array {
		$parts = self::split_params( $value );
		$main  = strtolower( trim( (string) array_shift( $parts ) ) );
		$p     = array();
		$ext   = array();
		foreach ( $parts as $part ) {
			$i = strpos( $part, '=' );
			if ( false === $i ) {
				continue;
			}
			$k = strtolower( trim( substr( $part, 0, $i ) ) );
			$v = trim( substr( $part, $i + 1 ) );
			if ( strlen( $v ) >= 2 && '"' === $v[0] && '"' === substr( $v, -1 ) ) {
				$v = stripcslashes( substr( $v, 1, -1 ) );
			}
			// RFC 2231：filename*=UTF-8''%E4%B8%AD.pdf，或拆成 filename*0*= / filename*1*=。
			if ( preg_match( '/^([a-z0-9-]+)\*(\d+)?(\*)?$/', $k, $m ) ) {
				$ext[ $m[1] ][ (int) ( $m[2] ?? 0 ) ] = array( $v, ! empty( $m[3] ) || '' === ( $m[2] ?? '' ) );
				continue;
			}
			$p[ $k ] = $v;
		}
		foreach ( $ext as $k => $chunks ) {
			ksort( $chunks );
			$joined  = '';
			$charset = 'UTF-8';
			$first   = true;
			foreach ( $chunks as [ $v, $encoded ] ) {
				if ( $encoded && $first && preg_match( "/^([^']*)'[^']*'(.*)$/s", $v, $m ) ) {
					$charset = '' !== $m[1] ? $m[1] : 'UTF-8';
					$v       = $m[2];
				}
				$joined .= $encoded ? rawurldecode( $v ) : $v;
				$first   = false;
			}
			$p[ $k ] = self::to_utf8( $joined, $charset );
		}
		return array( $main, $p );
	}

	/** 按分号拆，引号里的分号不算。 */
	private static function split_params( string $value ): array {
		$out = array();
		$buf = '';
		$q   = false;
		$len = strlen( $value );
		for ( $i = 0; $i < $len; $i++ ) {
			$c = $value[ $i ];
			if ( '"' === $c && ( 0 === $i || '\\' !== $value[ $i - 1 ] ) ) {
				$q = ! $q;
			}
			if ( ';' === $c && ! $q ) {
				$out[] = $buf;
				$buf   = '';
				continue;
			}
			$buf .= $c;
		}
		$out[] = $buf;
		return $out;
	}

	private static function walk( array $h, string $body, array &$out, int $depth, int &$count ): void {
		if ( ++$count > self::MAX_PARTS ) {
			return;
		}
		[ $type, $p ] = self::params( $h['content-type'] ?? 'text/plain' );
		if ( '' === $type ) {
			$type = 'text/plain';
		}
		if ( str_starts_with( $type, 'multipart/' ) ) {
			$boundary = (string) ( $p['boundary'] ?? '' );
			if ( '' === $boundary || $depth >= self::MAX_DEPTH ) {
				return;
			}
			foreach ( self::parts( $body, $boundary ) as $part ) {
				[ $ph, $pb ] = self::split( $part );
				self::walk( self::headers( $ph ), $pb, $out, $depth + 1, $count );
			}
			return;
		}
		if ( 'message/rfc822' === $type && $depth < self::MAX_DEPTH ) {
			// 转发进来的整封信：只当附件记一下名字。
			$out['attachments'][] = array( 'name' => 'forwarded.eml', 'type' => $type, 'size' => strlen( $body ) );
			return;
		}
		[ $disp, $dp ] = self::params( $h['content-disposition'] ?? '' );
		$name = (string) ( $dp['filename'] ?? $p['name'] ?? '' );
		$data = self::decode_body( $body, strtolower( trim( $h['content-transfer-encoding'] ?? '' ) ) );
		$is_attachment = 'attachment' === $disp || ( '' !== $name && ! in_array( $type, array( 'text/plain', 'text/html' ), true ) );
		if ( ! $is_attachment && ( 'text/plain' === $type || 'text/html' === $type ) ) {
			$text = self::to_utf8( $data, (string) ( $p['charset'] ?? 'UTF-8' ) );
			$key  = 'text/html' === $type ? 'html' : 'text';
			// multipart/alternative 里同一种只取第一个；multipart/mixed 里多段文字接起来。
			$out[ $key ] .= ( '' === $out[ $key ] ? '' : "\n\n" ) . $text;
			return;
		}
		if ( '' === $name ) {
			$name = 'attachment';
		}
		$out['attachments'][] = array( 'name' => self::decode_header( $name ), 'type' => $type, 'size' => strlen( $data ) );
	}

	/** @return string[] multipart 里每一段（含它自己的头）。 */
	private static function parts( string $body, string $boundary ): array {
		$delim = '--' . $boundary;
		$out   = array();
		$segs  = explode( "\n" . $delim, "\n" . $body );
		array_shift( $segs ); // 第一个分隔线之前的说明文字
		foreach ( $segs as $seg ) {
			if ( str_starts_with( $seg, '--' ) ) {
				break; // 结束分隔线
			}
			$nl = strpos( $seg, "\n" );
			$out[] = false === $nl ? '' : substr( $seg, $nl + 1 );
		}
		return $out;
	}

	public static function decode_body( string $body, string $encoding ): string {
		if ( 'base64' === $encoding ) {
			$d = base64_decode( (string) preg_replace( '/[^A-Za-z0-9+\/=]/', '', $body ), false );
			return false === $d ? '' : $d;
		}
		if ( 'quoted-printable' === $encoding ) {
			// PHP 的解码认 "=\n" 软换行；结果里的 CR 统一去掉。
			return str_replace( "\r\n", "\n", quoted_printable_decode( $body ) );
		}
		return $body;
	}

	public static function to_utf8( string $s, string $charset ): string {
		$charset = strtoupper( trim( $charset, " \t\"'" ) );
		if ( '' === $charset || 'US-ASCII' === $charset || 'ASCII' === $charset ) {
			$charset = 'UTF-8';
		}
		if ( 'UTF-8' === $charset || 'UTF8' === $charset ) {
			return self::clean_utf8( $s );
		}
		$aliases = array( 'GB2312' => 'GB18030', 'GBK' => 'GB18030', 'KS_C_5601-1987' => 'CP949', 'WINDOWS-1252' => 'CP1252' );
		$from    = $aliases[ $charset ] ?? $charset;
		$conv    = function_exists( 'mb_convert_encoding' ) && in_array( $from, array_map( 'strtoupper', mb_list_encodings() ), true )
			? @mb_convert_encoding( $s, 'UTF-8', $from ) // phpcs:ignore WordPress.PHP.NoSilencedErrors
			: ( function_exists( 'iconv' ) ? @iconv( $from, 'UTF-8//IGNORE', $s ) : false ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		return self::clean_utf8( false === $conv ? $s : (string) $conv );
	}

	private static function clean_utf8( string $s ): string {
		if ( function_exists( 'mb_check_encoding' ) && ! mb_check_encoding( $s, 'UTF-8' ) ) {
			$s = (string) mb_convert_encoding( $s, 'UTF-8', 'UTF-8' );
		}
		return str_replace( "\0", '', $s );
	}

	/** =?charset?B|Q?…?= 解码（相邻的编码段之间的空白去掉）。 */
	public static function decode_header( string $value ): string {
		$value = (string) preg_replace( '/(\?=)\s+(=\?)/', '$1$2', $value );
		$out   = preg_replace_callback(
			'/=\?([^?]+)\?([BbQq])\?([^?]*)\?=/',
			static function ( array $m ): string {
				$charset = (string) preg_replace( '/\*.*$/', '', $m[1] );
				$data    = 'B' === strtoupper( $m[2] )
					? (string) base64_decode( $m[3] )
					: quoted_printable_decode( str_replace( '_', ' ', $m[3] ) );
				return self::to_utf8( $data, $charset );
			},
			$value
		);
		return trim( self::clean_utf8( (string) $out ) );
	}

	/** "Name" <a@b.c> → [Name, a@b.c]（只取第一个地址）。 */
	public static function address( string $value ): array {
		$value = trim( $value );
		if ( preg_match( '/^(.*?)<([^>]+)>/', $value, $m ) ) {
			return array( trim( $m[1], " \t\"'" ), strtolower( trim( $m[2] ) ) );
		}
		$first = trim( (string) strtok( $value, ',' ) );
		return array( '', strtolower( $first ) );
	}

	private static function angle( string $v ): string {
		$v = trim( $v );
		if ( preg_match( '/<([^>]+)>/', $v, $m ) ) {
			return $m[1];
		}
		return $v;
	}

	/** 回信正文里去掉引用的旧信（“On … wrote:” 以下、> 开头的行），列表里只显示新写的。 */
	public static function strip_quote( string $text ): string {
		$lines = explode( "\n", str_replace( "\r", '', $text ) );
		$keep  = array();
		foreach ( $lines as $i => $line ) {
			$t = trim( $line );
			if ( preg_match( '/^(On\s.+wrote:|在.+写道[:：]|-{2,}\s*Original Message\s*-{2,}|_{5,}|From:\s.+)$/iu', $t ) && $i > 0 ) {
				break;
			}
			if ( str_starts_with( $t, '>' ) ) {
				continue;
			}
			$keep[] = $line;
		}
		return trim( implode( "\n", $keep ) );
	}
}
