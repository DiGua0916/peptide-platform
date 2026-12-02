<?php
/**
 * 店铺收件箱（2026-12-02，所有者要求“做一个后台收件箱”）。
 *
 * 顾客发到 orders@店铺域名 的信（包括直接回复订单邮件）怎么进来：
 *   顾客 → Cloudflare Email Routing（店铺域名的 MX）→ 一个小 Worker（代码由“收件设置”页生成）
 *   → 先照常转发到店主的邮箱（可选，例如 Gmail），再把整封原始邮件签名后 POST 到
 *   本店 /wp-json/peptide/v1/inbox/receive → 解析后存进 {prefix}pc_mail_inbox。
 *
 * - 签名：HMAC-SHA256( 密钥, 时间戳 + "\n" + 正文的 sha256 十六进制 )，头 X-PC-Inbox-Time / X-PC-Inbox-Sign；
 *   时间差超过 10 分钟、签名不对、没配密钥一律 403，不解析。
 * - 同一封信（Message-ID 相同，没有就用正文哈希）只存一次，Worker 重试不会出现两条。
 * - 按主题里的订单号和发件邮箱自动关联订单、顾客。附件只记名字和大小，不保存内容。
 * - 只保存解析后的文字，原始邮件不落盘；记录保留 365 天。
 *
 * @package PeptideCore
 */

namespace PeptideCore;

defined( 'ABSPATH' ) || exit;

final class Mail_Inbox {

	public const DB_OPTION     = 'peptide_core_mail_inbox_db';
	public const DB_VERSION    = '1';
	public const SECRET_OPTION = 'pc_inbox_secret';
	public const FORWARD_OPTION = 'pc_inbox_forward';
	public const LAST_OPTION   = 'pc_inbox_last';
	public const ROUTE         = '/inbox/receive';
	public const MAX_BYTES     = 10485760; // Cloudflare Email Routing 单封上限 25 MB；超过 10 MB 的多半是大附件，正文照样能取到前面的部分。
	public const KEEP_DAYS     = 365;
	public const STATUSES      = array( 'unread', 'read', 'replied', 'archived' );

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'pc_mail_inbox';
	}

	public static function register_hooks(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$t = self::table();
		dbDelta(
			"CREATE TABLE {$t} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  msg_hash char(40) NOT NULL,
  message_id varchar(255) NOT NULL DEFAULT '',
  in_reply_to varchar(255) NOT NULL DEFAULT '',
  from_email varchar(255) NOT NULL DEFAULT '',
  from_name varchar(255) NOT NULL DEFAULT '',
  reply_to varchar(255) NOT NULL DEFAULT '',
  to_email varchar(255) NOT NULL DEFAULT '',
  subject varchar(255) NOT NULL DEFAULT '',
  body_text longtext NULL,
  body_html longtext NULL,
  attachments text NULL,
  size int(10) unsigned NOT NULL DEFAULT 0,
  order_id bigint(20) unsigned NOT NULL DEFAULT 0,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  status varchar(16) NOT NULL DEFAULT 'unread',
  received_ms bigint(20) unsigned NOT NULL,
  replied_ms bigint(20) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  UNIQUE KEY msg_hash (msg_hash),
  KEY status_time (status,received_ms),
  KEY received (received_ms),
  KEY from_email (from_email(64)),
  KEY order_id (order_id)
) {$wpdb->get_charset_collate()};"
		);
		update_option( self::DB_OPTION, self::DB_VERSION, false );
	}

	public static function installed(): bool {
		return self::DB_VERSION === get_option( self::DB_OPTION );
	}

	public static function ready(): bool {
		if ( self::installed() ) {
			return true;
		}
		try {
			self::install();
		} catch ( \Throwable $e ) {
			return false;
		}
		return self::installed();
	}

	// ---------- 密钥和签名 ----------

	public static function secret(): string {
		$s = (string) get_option( self::SECRET_OPTION, '' );
		return 64 === strlen( $s ) && ctype_xdigit( $s ) ? $s : '';
	}

	/** 生成新密钥（旧的立刻作废，Worker 要换成新代码）。 */
	public static function rotate_secret(): string {
		$s = bin2hex( random_bytes( 32 ) );
		update_option( self::SECRET_OPTION, $s, false );
		return $s;
	}

	public static function sign( string $secret, int $time, string $body ): string {
		return hash_hmac( 'sha256', $time . "\n" . hash( 'sha256', $body ), $secret );
	}

	/** 纯函数：签名和时间都对才算数。 */
	public static function verify( string $secret, string $time, string $sign, string $body, int $now ): bool {
		if ( '' === $secret || ! ctype_digit( $time ) || 64 !== strlen( $sign ) ) {
			return false;
		}
		if ( abs( $now - (int) $time ) > 600 ) {
			return false;
		}
		return hash_equals( self::sign( $secret, (int) $time, $body ), strtolower( $sign ) );
	}

	// ---------- 接收 ----------

	public static function routes(): void {
		register_rest_route(
			'peptide/v1',
			self::ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'receive' ),
				'permission_callback' => '__return_true', // 靠签名验证，不靠登录。
			)
		);
	}

	public static function receive( \WP_REST_Request $request ) {
		$body = (string) $request->get_body();
		if ( ! self::verify( self::secret(), (string) $request->get_header( 'x_pc_inbox_time' ), (string) $request->get_header( 'x_pc_inbox_sign' ), $body, time() ) ) {
			return new \WP_Error( 'pc_inbox_sign', 'Forbidden.', array( 'status' => 403 ) );
		}
		if ( '' === $body ) {
			return new \WP_Error( 'pc_inbox_empty', 'Empty message.', array( 'status' => 400 ) );
		}
		if ( ! self::ready() ) {
			return new \WP_Error( 'pc_inbox_db', 'Inbox storage unavailable.', array( 'status' => 503 ) );
		}
		$size = strlen( $body );
		if ( $size > self::MAX_BYTES ) {
			$body = substr( $body, 0, self::MAX_BYTES );
		}
		$envelope = array(
			'from' => strtolower( sanitize_email( (string) $request->get_header( 'x_pc_inbox_from' ) ) ),
			'to'   => strtolower( sanitize_email( (string) $request->get_header( 'x_pc_inbox_to' ) ) ),
		);
		$parsed = Mime_Parser::parse( $body );
		// 店里自己发给 orders@ 的通知（新订单、取消、失败）也会经过这里：只转发，不进收件箱。
		if ( self::is_own( $parsed['from_email'], (string) get_option( 'woocommerce_email_from_address', '' ) ) ) {
			return rest_ensure_response( array( 'ok' => true, 'skipped' => 'own' ) );
		}
		$id = self::store( $parsed, $envelope, $size );
		update_option( self::LAST_OPTION, array( 'at' => time(), 'id' => $id ), false );
		return rest_ensure_response( array( 'ok' => true, 'id' => $id ) );
	}

	/** 纯函数：发件人就是本店自己的发信地址。 */
	public static function is_own( string $from, string $own ): bool {
		$from = strtolower( trim( $from ) );
		$own  = strtolower( trim( $own ) );
		return '' !== $from && '' !== $own && $from === $own;
	}

	/** 存一封（已解析）。同一封信第二次进来返回已有的编号。 */
	public static function store( array $m, array $envelope = array(), int $size = 0 ): int {
		global $wpdb;
		$t     = self::table();
		$from  = '' !== $m['from_email'] && is_email( $m['from_email'] ) ? $m['from_email'] : (string) ( $envelope['from'] ?? '' );
		$hash  = sha1( '' !== $m['message_id'] ? 'mid:' . strtolower( $m['message_id'] ) : 'raw:' . $from . "\n" . $m['subject'] . "\n" . $m['date'] . "\n" . md5( $m['text'] . $m['html'] ) );
		$found = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t} WHERE msg_hash=%s", $hash ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $found ) {
			return $found;
		}
		$reply = '' !== $m['reply_to'] && is_email( $m['reply_to'] ) ? $m['reply_to'] : $from;
		[ $order_id, $user_id ] = self::match( $m['subject'], $from, $reply );
		$html = '' !== $m['html'] ? wp_kses_post( $m['html'] ) : '';
		$wpdb->insert(
			$t,
			array(
				'msg_hash'    => $hash,
				'message_id'  => mb_substr( $m['message_id'], 0, 255 ),
				'in_reply_to' => mb_substr( $m['in_reply_to'], 0, 255 ),
				'from_email'  => mb_substr( $from, 0, 255 ),
				'from_name'   => mb_substr( $m['from_name'], 0, 255 ),
				'reply_to'    => mb_substr( $reply, 0, 255 ),
				'to_email'    => mb_substr( '' !== $m['to'] ? $m['to'] : (string) ( $envelope['to'] ?? '' ), 0, 255 ),
				'subject'     => mb_substr( '' !== $m['subject'] ? $m['subject'] : '(no subject)', 0, 255 ),
				'body_text'   => mb_substr( $m['text'], 0, 200000 ),
				'body_html'   => mb_substr( $html, 0, 400000 ),
				'attachments' => (string) wp_json_encode( array_slice( $m['attachments'], 0, 30 ) ),
				'size'        => $size,
				'order_id'    => $order_id,
				'user_id'     => $user_id,
				'status'      => 'unread',
				'received_ms' => (int) round( microtime( true ) * 1000 ),
			)
		);
		$id = (int) $wpdb->insert_id;
		if ( ! $id ) {
			// 两个请求同时进来，唯一键挡住了后一个。
			$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t} WHERE msg_hash=%s", $hash ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		if ( 1 === wp_rand( 1, 50 ) ) {
			self::prune();
		}
		return $id;
	}

	/** 主题里能认出的订单号（#12345、Order 12345、订单 12345）。纯函数。 */
	public static function order_numbers( string $subject ): array {
		$out = array();
		if ( preg_match_all( '/(?:#|\border\s*(?:no\.?|number|#)?\s*[:：]?\s*#?|订单\s*(?:号)?\s*[:：]?\s*#?)(\d{3,9})\b/iu', $subject, $m ) ) {
			foreach ( $m[1] as $n ) {
				$out[] = (int) $n;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/** @return array{0:int,1:int} 订单编号、顾客账号编号（认不出是 0）。 */
	private static function match( string $subject, string $from, string $reply ): array {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return array( 0, 0 );
		}
		$emails = array_values( array_unique( array_filter( array( strtolower( $from ), strtolower( $reply ) ) ) ) );
		$user   = 0;
		foreach ( $emails as $e ) {
			$u = get_user_by( 'email', $e );
			if ( $u ) {
				$user = (int) $u->ID;
				break;
			}
		}
		// 1. 主题里的订单号，且订单的账单邮箱就是发件人（防止别人报一个号码就关联到别人的订单）。
		foreach ( self::order_numbers( $subject ) as $n ) {
			$o = wc_get_order( $n );
			if ( $o instanceof \WC_Order && in_array( strtolower( (string) $o->get_billing_email() ), $emails, true ) ) {
				return array( $o->get_id(), $user ?: (int) $o->get_customer_id() );
			}
		}
		// 2. 这个邮箱最近的一张订单。
		foreach ( $emails as $e ) {
			$ids = wc_get_orders( array( 'billing_email' => $e, 'limit' => 1, 'orderby' => 'date', 'order' => 'DESC', 'return' => 'ids', 'type' => 'shop_order' ) );
			if ( $ids ) {
				$o = wc_get_order( (int) $ids[0] );
				return array( (int) $ids[0], $user ?: ( $o instanceof \WC_Order ? (int) $o->get_customer_id() : 0 ) );
			}
		}
		return array( 0, $user );
	}

	public static function prune(): void {
		global $wpdb;
		$t = self::table();
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE received_ms < %d LIMIT 500", ( time() - self::KEEP_DAYS * DAY_IN_SECONDS ) * 1000 ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	// ---------- 后台读写 ----------

	public static function unread(): int {
		global $wpdb;
		if ( ! self::installed() ) {
			return 0;
		}
		$t = self::table();
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t} WHERE status='unread'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/** @return array{items:array<int,array>,total:int} */
	public static function query( array $f, int $page = 1, int $per = 40 ): array {
		global $wpdb;
		if ( ! self::installed() ) {
			return array( 'items' => array(), 'total' => 0 );
		}
		$t     = self::table();
		$where = array( '1=1' );
		$args  = array();
		$view  = (string) ( $f['view'] ?? '' );
		if ( 'archived' === $view ) {
			$where[] = "status='archived'";
		} elseif ( in_array( $view, array( 'unread', 'replied' ), true ) ) {
			$where[] = 'status=%s';
			$args[]  = $view;
		} else {
			$where[] = "status<>'archived'";
		}
		if ( '' !== (string) ( $f['q'] ?? '' ) ) {
			$like    = '%' . $wpdb->esc_like( (string) $f['q'] ) . '%';
			$where[] = '(from_email LIKE %s OR from_name LIKE %s OR subject LIKE %s)';
			array_push( $args, $like, $like, $like );
		}
		if ( ! empty( $f['order_id'] ) ) {
			$where[] = 'order_id=%d';
			$args[]  = (int) $f['order_id'];
		}
		$sql_where = implode( ' AND ', $where );
		$count_sql = "SELECT COUNT(*) FROM {$t} WHERE {$sql_where}";
		$list_sql  = "SELECT id,from_email,from_name,subject,LEFT(body_text,600) AS preview,order_id,status,received_ms,attachments FROM {$t} WHERE {$sql_where} ORDER BY received_ms DESC LIMIT %d OFFSET %d";
		$total = (int) ( $args ? $wpdb->get_var( $wpdb->prepare( $count_sql, $args ) ) : $wpdb->get_var( $count_sql ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$items = $wpdb->get_results( $wpdb->prepare( $list_sql, array_merge( $args, array( $per, ( $page - 1 ) * $per ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return array( 'items' => is_array( $items ) ? $items : array(), 'total' => $total );
	}

	public static function get( int $id ): ?array {
		global $wpdb;
		if ( ! self::installed() ) {
			return null;
		}
		$t   = self::table();
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id=%d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return is_array( $row ) ? $row : null;
	}

	public static function set_status( int $id, string $status ): void {
		global $wpdb;
		if ( ! in_array( $status, self::STATUSES, true ) ) {
			return;
		}
		$data = array( 'status' => $status );
		if ( 'replied' === $status ) {
			$data['replied_ms'] = (int) round( microtime( true ) * 1000 );
		}
		$wpdb->update( self::table(), $data, array( 'id' => $id ) );
	}

	/** 同一个邮箱的其它来信（时间线用）。 */
	public static function from_same( string $email, int $except, int $limit = 10 ): array {
		global $wpdb;
		$t    = self::table();
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id,subject,LEFT(body_text,300) AS preview,status,received_ms FROM {$t} WHERE from_email=%s AND id<>%d ORDER BY received_ms DESC LIMIT %d", $email, $except, $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return is_array( $rows ) ? $rows : array();
	}

	// ---------- Worker 代码 ----------

	public static function endpoint(): string {
		return rest_url( 'peptide/v1' . self::ROUTE );
	}

	/** 收件设置页给出的 Cloudflare Email Worker 代码（密钥写在里面，只给店铺管理员看）。纯函数。 */
	public static function worker_script( string $endpoint, string $secret, string $forward ): string {
		$cfg = wp_json_encode( array( 'endpoint' => $endpoint, 'secret' => $secret, 'forward' => $forward ), JSON_UNESCAPED_SLASHES );
		return <<<JS
// VialCove 店铺收件箱：Cloudflare Email Worker（由店铺后台“邮件 → 收件箱 → 收件设置”生成）。
// 做两件事：1) 照常转发到店主邮箱（forward 为空就不转）；2) 把整封信签名后送进店铺后台的收件箱。
const CFG = {$cfg};

async function hex(buf) {
  return [...new Uint8Array(buf)].map(b => b.toString(16).padStart(2, '0')).join('');
}

async function sign(body, time) {
  const digest = await hex(await crypto.subtle.digest('SHA-256', body));
  const key = await crypto.subtle.importKey('raw', new TextEncoder().encode(CFG.secret), { name: 'HMAC', hash: 'SHA-256' }, false, ['sign']);
  return hex(await crypto.subtle.sign('HMAC', key, new TextEncoder().encode(time + '\\n' + digest)));
}

export default {
  async email(message, env, ctx) {
    const raw = await new Response(message.raw).arrayBuffer();
    if (CFG.forward) {
      try { await message.forward(CFG.forward); } catch (e) { console.log('forward failed', String(e)); }
    }
    for (let attempt = 0; attempt < 3; attempt++) {
      const time = String(Math.floor(Date.now() / 1000));
      try {
        const res = await fetch(CFG.endpoint, {
          method: 'POST',
          headers: {
            'Content-Type': 'message/rfc822',
            'X-PC-Inbox-Time': time,
            'X-PC-Inbox-Sign': await sign(raw, time),
            'X-PC-Inbox-From': message.from,
            'X-PC-Inbox-To': message.to,
          },
          body: raw,
        });
        if (res.ok) return;
        console.log('inbox HTTP', res.status);
        if (res.status === 403 || res.status === 400) return;
      } catch (e) {
        console.log('inbox error', String(e));
      }
      await new Promise(r => setTimeout(r, 1500 * (attempt + 1)));
    }
  },
};
JS;
	}
}
