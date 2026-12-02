<?php
/**
 * 店铺后台 → 邮件 → 收件箱（2026-12-02）。
 *
 * - 列表：顾客发来的信，未读 / 全部 / 已回复 / 已归档，按发件人或主题搜索；认出的订单直接带链接。
 * - 查看：正文（默认只显示新写的部分，引用的旧信可以展开）、附件名、这位顾客之前的来信和我们发给他的信。
 * - 回复：在页面上直接写，走店铺原来的发信（发件人 orders@店铺域名），发出去的信进发件箱，这封标成“已回复”。
 * - 收件设置（只有管理员）：转发邮箱、密钥、给 Cloudflare 用的 Worker 代码和步骤。
 *
 * @package PeptideCore
 */

namespace PeptideCore\Admin;

use PeptideCore\Mail_Inbox;
use PeptideCore\Mail_Outbox;
use PeptideCore\Mime_Parser;

defined( 'ABSPATH' ) || exit;

final class Inbox_Page {

	public const SLUG      = 'pc-mail-inbox';
	public const CAP       = 'manage_woocommerce';
	public const ADMIN_CAP = 'manage_options';

	public static function register_hooks(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ), 10 );
		add_action( 'admin_post_pc_inbox_reply', array( self::class, 'reply' ) );
		add_action( 'admin_post_pc_inbox_status', array( self::class, 'status' ) );
		add_action( 'admin_post_pc_inbox_settings', array( self::class, 'settings' ) );
	}

	public static function menu(): void {
		$n     = Mail_Inbox::unread();
		$label = '收件箱' . ( $n ? ' <span class="awaiting-mod count-' . $n . '"><span class="pending-count">' . $n . '</span></span>' : '' );
		add_submenu_page( Mail_Page::SLUG, '收件箱', $label, self::CAP, self::SLUG, array( self::class, 'render' ), 0 );
	}

	public static function url( array $args = array() ): string {
		return add_query_arg( $args, admin_url( 'admin.php?page=' . self::SLUG ) );
	}

	private static function guard( string $nonce, string $cap = self::CAP ): void {
		if ( ! current_user_can( $cap ) ) {
			wp_die( '你没有这个权限。', '无权访问', array( 'response' => 403 ) );
		}
		check_admin_referer( $nonce );
	}

	// ---------- 动作 ----------

	public static function reply(): void {
		$id = absint( $_POST['id'] ?? 0 );
		self::guard( 'pc_inbox_reply_' . $id );
		$row = Mail_Inbox::get( $id );
		if ( ! $row ) {
			Mail_Page::flash( 'error', '这封信不存在了。' );
			wp_safe_redirect( self::url() );
			exit;
		}
		$to      = sanitize_email( (string) wp_unslash( $_POST['to'] ?? '' ) );
		$subject = (string) wp_unslash( $_POST['subject'] ?? '' );
		$body    = (string) wp_unslash( $_POST['body'] ?? '' );
		$text    = trim( wp_strip_all_tags( $body ) );
		$html    = wpautop( esc_html( $text ) );
		if ( ! empty( $_POST['quote'] ) ) {
			$orig  = Mime_Parser::strip_quote( (string) $row['body_text'] );
			$when  = wp_date( 'M j, Y \a\t g:i A', (int) floor( (int) $row['received_ms'] / 1000 ) );
			$who   = '' !== $row['from_name'] ? $row['from_name'] . ' <' . $row['from_email'] . '>' : $row['from_email'];
			if ( '' !== $orig ) {
				$html .= '<p style="color:#777;margin-top:24px">On ' . esc_html( $when ) . ', ' . esc_html( $who ) . ' wrote:</p><blockquote style="margin:0;padding-left:12px;border-left:3px solid #ddd;color:#555">' . wpautop( esc_html( mb_substr( $orig, 0, 4000 ) ) ) . '</blockquote>';
			}
		}
		$headers = array();
		if ( '' !== (string) $row['message_id'] ) {
			$mid       = '<' . str_replace( array( '<', '>', "\r", "\n" ), '', (string) $row['message_id'] ) . '>';
			$headers[] = 'In-Reply-To: ' . $mid;
			$headers[] = 'References: ' . $mid;
		}
		$res = '' === $text ? new \WP_Error( 'pc_inbox_empty', '回复内容是空的。' ) : Mail_Outbox::send_manual( array( $to ), $subject, $html, (int) $row['order_id'], $headers );
		if ( is_wp_error( $res ) ) {
			set_transient( 'pc_inbox_draft_' . get_current_user_id(), array( 'id' => $id, 'body' => $body, 'subject' => $subject ), 600 );
			Mail_Page::flash( 'error', $res->get_error_message() );
		} else {
			Mail_Inbox::set_status( $id, 'replied' );
			Mail_Page::flash( 'success', '已回复 ' . $to . '。发出去的信在“发件箱”里能看到。' );
		}
		wp_safe_redirect( self::url( array( 'id' => $id ) ) );
		exit;
	}

	public static function status(): void {
		$id = absint( $_POST['id'] ?? 0 );
		self::guard( 'pc_inbox_status_' . $id );
		$to = sanitize_key( (string) ( $_POST['to'] ?? '' ) );
		Mail_Inbox::set_status( $id, $to );
		$labels = array( 'unread' => '已标成未读。', 'read' => '已移回收件箱。', 'archived' => '已归档。' );
		Mail_Page::flash( 'success', $labels[ $to ] ?? '已更新。' );
		wp_safe_redirect( 'archived' === $to || 'unread' === $to ? self::url() : self::url( array( 'id' => $id ) ) );
		exit;
	}

	public static function settings(): void {
		self::guard( 'pc_inbox_settings', self::ADMIN_CAP );
		$do = sanitize_key( (string) ( $_POST['do'] ?? 'save' ) );
		if ( 'rotate' === $do ) {
			Mail_Inbox::rotate_secret();
			Mail_Page::flash( 'success', '已生成新密钥。请把下面新的 Worker 代码重新贴到 Cloudflare，旧代码送来的信会被拒收。' );
		} else {
			$fw = sanitize_email( (string) wp_unslash( $_POST['forward'] ?? '' ) );
			update_option( Mail_Inbox::FORWARD_OPTION, is_email( $fw ) ? strtolower( $fw ) : '', false );
			if ( '' === Mail_Inbox::secret() ) {
				Mail_Inbox::rotate_secret();
			}
			Mail_Page::flash( 'success', '已保存。转发邮箱改了的话，要把下面的 Worker 代码重新贴到 Cloudflare 才生效。' );
		}
		wp_safe_redirect( self::url( array( 'tab' => 'settings' ) ) );
		exit;
	}

	// ---------- 页面 ----------

	public static function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		Mail_Inbox::ready();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$id  = absint( $_GET['id'] ?? 0 );
		$tab = sanitize_key( (string) ( $_GET['tab'] ?? '' ) );
		// phpcs:enable
		Mail_Page::head( 'inbox' );
		if ( 'settings' === $tab && current_user_can( self::ADMIN_CAP ) ) {
			self::render_settings();
		} elseif ( $id ) {
			self::render_message( $id );
		} else {
			self::render_list();
		}
		echo '</div>';
	}

	private static function render_list(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$f = array(
			'view'     => sanitize_key( (string) ( $_GET['view'] ?? '' ) ),
			'q'        => sanitize_text_field( (string) wp_unslash( $_GET['q'] ?? '' ) ),
			'order_id' => absint( $_GET['order_id'] ?? 0 ),
		);
		$page = max( 1, absint( $_GET['paged'] ?? 1 ) );
		// phpcs:enable
		$per = 40;
		$res = Mail_Inbox::query( $f, $page, $per );

		$views = array( '' => '收件箱', 'unread' => '未读', 'replied' => '已回复', 'archived' => '已归档' );
		echo '<div class="pc-inbox__bar"><ul class="subsubsub">';
		$i = 0;
		foreach ( $views as $k => $label ) {
			echo ( $i++ ? ' | ' : '' ) . '<li><a href="' . esc_url( self::url( array_filter( array( 'view' => $k ) ) ) ) . '"' . ( $k === $f['view'] ? ' class="current"' : '' ) . '>' . esc_html( $label ) . ( 'unread' === $k ? ' <span class="count">(' . (int) Mail_Inbox::unread() . ')</span>' : '' ) . '</a></li>';
		}
		echo '</ul>';
		echo '<form method="get" class="pc-mail__filters"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '">' . ( '' !== $f['view'] ? '<input type="hidden" name="view" value="' . esc_attr( $f['view'] ) . '">' : '' ) . '<input type="search" name="q" value="' . esc_attr( $f['q'] ) . '" placeholder="发件人或主题"> <button class="button">搜索</button>';
		if ( $f['q'] || $f['order_id'] ) {
			echo ' <a class="button-link" href="' . esc_url( self::url( array_filter( array( 'view' => $f['view'] ) ) ) ) . '">清除</a>';
		}
		if ( current_user_can( self::ADMIN_CAP ) ) {
			echo ' <a class="button" href="' . esc_url( self::url( array( 'tab' => 'settings' ) ) ) . '">收件设置</a>';
		}
		echo '</form></div>';

		if ( '' === Mail_Inbox::secret() && current_user_can( self::ADMIN_CAP ) ) {
			echo '<div class="notice notice-warning inline"><p>收件箱还没接上：顾客发到 orders@ 的信还不会出现在这里。到 <a href="' . esc_url( self::url( array( 'tab' => 'settings' ) ) ) . '">收件设置</a> 按步骤接一次就好。</p></div>';
		}

		echo '<table class="widefat pc-mail__table pc-inbox__table"><thead><tr><th class="pc-inbox__from">发件人</th><th>主题</th><th>订单</th><th class="pc-inbox__time">收到</th></tr></thead><tbody>';
		if ( ! $res['items'] ) {
			echo '<tr><td colspan="4" class="pc-mail__empty">' . ( 'archived' === $f['view'] ? '没有归档的信。' : '还没有来信。顾客发到 orders@ 店铺域名的信、回复订单邮件的信，都会出现在这里。' ) . '</td></tr>';
		}
		foreach ( $res['items'] as $r ) {
			$unread  = 'unread' === $r['status'];
			$preview = mb_substr( trim( (string) preg_replace( '/\s+/u', ' ', Mime_Parser::strip_quote( (string) $r['preview'] ) ) ), 0, 110 );
			$att     = json_decode( (string) $r['attachments'], true );
			$link    = self::url( array( 'id' => (int) $r['id'] ) );
			$name    = '' !== $r['from_name'] ? $r['from_name'] : $r['from_email'];
			$badge   = 'replied' === $r['status'] ? ' <span class="pc-mail__badge is-ok">已回复</span>' : '';
			$order   = (int) $r['order_id'] ? '<a href="' . esc_url( admin_url( 'admin.php?page=wc-orders&action=edit&id=' . (int) $r['order_id'] ) ) . '">#' . (int) $r['order_id'] . '</a>' : '<span class="pc-inbox__muted">—</span>';
			echo '<tr class="' . ( $unread ? 'is-unread' : '' ) . '"><td class="pc-inbox__from"><a href="' . esc_url( $link ) . '"><strong>' . esc_html( $name ) . '</strong></a>' . ( '' !== $r['from_name'] ? '<small>' . esc_html( $r['from_email'] ) . '</small>' : '' ) . '</td>';
			echo '<td><a class="pc-inbox__subject" href="' . esc_url( $link ) . '">' . esc_html( $r['subject'] ) . '</a>' . $badge . ( is_array( $att ) && $att ? ' <span class="dashicons dashicons-paperclip" title="有附件"></span>' : '' ) . '<small class="pc-inbox__preview">' . esc_html( $preview ) . '</small></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<td>' . $order . '</td><td class="pc-inbox__time">' . esc_html( self::when( (int) $r['received_ms'] ) ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo '</tbody></table>';
		$pages = (int) ceil( $res['total'] / $per );
		if ( $pages > 1 ) {
			echo '<div class="pc-mail__pager">';
			for ( $p = 1; $p <= $pages; $p++ ) {
				echo $p === $page ? '<span class="is-current">' . $p . '</span>' : '<a href="' . esc_url( self::url( array_filter( array_merge( $f, array( 'paged' => $p ) ) ) ) ) . '">' . $p . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
			echo '</div>';
		}
		echo '<p class="pc-mail__note">共 ' . (int) $res['total'] . ' 封。来信保留 365 天；附件只记名字，内容不保存（设置了转发邮箱的话，那边有完整的原件）。</p>';
	}

	private static function render_message( int $id ): void {
		$row = Mail_Inbox::get( $id );
		if ( ! $row ) {
			echo '<p>这封信不存在了。 <a href="' . esc_url( self::url() ) . '">回收件箱</a></p>';
			return;
		}
		if ( 'unread' === $row['status'] ) {
			Mail_Inbox::set_status( $id, 'read' );
		}
		$draft = get_transient( 'pc_inbox_draft_' . get_current_user_id() );
		if ( is_array( $draft ) && (int) ( $draft['id'] ?? 0 ) === $id ) {
			delete_transient( 'pc_inbox_draft_' . get_current_user_id() );
		} else {
			$draft = array();
		}
		$order   = (int) $row['order_id'] && function_exists( 'wc_get_order' ) ? wc_get_order( (int) $row['order_id'] ) : null;
		$to      = '' !== $row['reply_to'] ? $row['reply_to'] : $row['from_email'];
		$subject = (string) ( $draft['subject'] ?? ( preg_match( '/^\s*re\s*:/i', $row['subject'] ) ? $row['subject'] : 'Re: ' . $row['subject'] ) );
		$text    = (string) $row['body_text'];
		$fresh   = Mime_Parser::strip_quote( $text );

		echo '<p><a href="' . esc_url( self::url() ) . '">← 回收件箱</a></p>';
		echo '<div class="pc-inbox__layout"><article class="pc-inbox__msg">';
		echo '<header><h2>' . esc_html( $row['subject'] ) . '</h2><div class="pc-inbox__meta"><strong>' . esc_html( '' !== $row['from_name'] ? $row['from_name'] : $row['from_email'] ) . '</strong> &lt;' . esc_html( $row['from_email'] ) . '&gt;' . ( $row['reply_to'] !== $row['from_email'] && '' !== $row['reply_to'] ? ' · 回复到 ' . esc_html( $row['reply_to'] ) : '' ) . '<br>发到 ' . esc_html( $row['to_email'] ) . ' · ' . esc_html( wp_date( 'Y-m-d H:i', (int) floor( (int) $row['received_ms'] / 1000 ) ) ) . '</div></header>';

		if ( '' !== trim( $text ) ) {
			echo '<div class="pc-inbox__body">' . wpautop( esc_html( '' !== $fresh ? $fresh : $text ) ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			if ( '' !== $fresh && $fresh !== trim( $text ) ) {
				echo '<details class="pc-inbox__quoted"><summary>显示引用的原文</summary><div>' . wpautop( esc_html( $text ) ) . '</div></details>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
		} elseif ( '' !== (string) $row['body_html'] ) {
			// 只有 HTML 的信：放进不能跑脚本、不能读本页的框里。
			echo '<iframe class="pc-inbox__html" sandbox="" referrerpolicy="no-referrer" title="邮件正文" srcdoc="' . esc_attr( '<base target="_blank"><style>body{font:14px/1.5 -apple-system,Segoe UI,sans-serif;color:#1d2327;margin:12px}img{max-width:100%}</style>' . $row['body_html'] ) . '"></iframe>';
		} else {
			echo '<p class="pc-inbox__muted">这封信没有正文。</p>';
		}
		$att = json_decode( (string) $row['attachments'], true );
		if ( is_array( $att ) && $att ) {
			echo '<div class="pc-inbox__att"><strong>附件（只记了名字，内容没保存）：</strong><ul>';
			foreach ( $att as $a ) {
				echo '<li><span class="dashicons dashicons-paperclip"></span> ' . esc_html( (string) ( $a['name'] ?? 'attachment' ) ) . ' <small>' . esc_html( size_format( (int) ( $a['size'] ?? 0 ) ) ) . '</small></li>';
			}
			echo '</ul>';
			$fw = (string) get_option( Mail_Inbox::FORWARD_OPTION, '' );
			echo '' !== $fw ? '<p class="pc-inbox__muted">完整原件（含附件）已转发到 ' . esc_html( $fw ) . '。</p>' : '';
			echo '</div>';
		}

		// 回复
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="pc-inbox__reply">';
		wp_nonce_field( 'pc_inbox_reply_' . $id );
		echo '<input type="hidden" name="action" value="pc_inbox_reply"><input type="hidden" name="id" value="' . (int) $id . '">';
		echo '<h3>回复</h3>';
		echo '<label class="pc-mail__field"><span>收件人</span><input type="email" name="to" value="' . esc_attr( $to ) . '" required></label>';
		echo '<label class="pc-mail__field"><span>主题</span><input type="text" name="subject" value="' . esc_attr( $subject ) . '" required></label>';
		echo '<label class="pc-mail__field"><span>内容</span><textarea name="body" rows="8" required placeholder="Hi ' . esc_attr( '' !== $row['from_name'] ? strtok( $row['from_name'], ' ' ) : 'there' ) . ',">' . esc_textarea( (string) ( $draft['body'] ?? '' ) ) . '</textarea></label>';
		echo '<label class="pc-inbox__check"><input type="checkbox" name="quote" value="1" checked> 在下面附上顾客原来那封信</label>';
		echo '<p class="pc-mail__submit"><button type="submit" class="button button-primary">发送回复</button> <span class="pc-inbox__muted">发件人：' . esc_html( Mail_Outbox::brand() . ' <orders@' . preg_replace( '/^www\./', '', (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) ) . '>' ) . '</span></p>';
		echo '</form>';

		echo '<div class="pc-inbox__actions">';
		foreach ( array( 'unread' => '标成未读', 'archived' => '归档' ) as $k => $label ) {
			if ( $k === $row['status'] ) {
				continue;
			}
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'pc_inbox_status_' . $id );
			echo '<input type="hidden" name="action" value="pc_inbox_status"><input type="hidden" name="id" value="' . (int) $id . '"><input type="hidden" name="to" value="' . esc_attr( $k ) . '"><button class="button">' . esc_html( $label ) . '</button></form>';
		}
		if ( 'archived' === $row['status'] ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'pc_inbox_status_' . $id );
			echo '<input type="hidden" name="action" value="pc_inbox_status"><input type="hidden" name="id" value="' . (int) $id . '"><input type="hidden" name="to" value="read"><button class="button">移回收件箱</button></form>';
		}
		echo '</div></article>';

		// 右侧：订单、来往记录
		echo '<aside class="pc-inbox__side">';
		if ( $order instanceof \WC_Order ) {
			echo '<section><h3>订单</h3><p><a href="' . esc_url( admin_url( 'admin.php?page=wc-orders&action=edit&id=' . $order->get_id() ) ) . '"><strong>#' . esc_html( $order->get_order_number() ) . '</strong></a> · ' . esc_html( wc_get_order_status_name( $order->get_status() ) ) . '<br>' . wp_kses_post( $order->get_formatted_order_total() ) . ' · ' . esc_html( $order->get_date_created() ? wp_date( 'Y-m-d', $order->get_date_created()->getTimestamp() ) : '' ) . '<br>' . esc_html( trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ) ) . '</p><p class="pc-inbox__muted">按发件邮箱' . ( Mail_Inbox::order_numbers( $row['subject'] ) ? '和主题里的订单号' : '' ) . '自动认出的。</p></section>';
		} else {
			echo '<section><h3>订单</h3><p class="pc-inbox__muted">这个邮箱在本店没有订单。</p></section>';
		}
		$items = array();
		foreach ( Mail_Inbox::from_same( (string) $row['from_email'], $id, 10 ) as $o ) {
			$items[] = array( (int) floor( (int) $o['received_ms'] / 1000 ), 'in', $o['subject'], self::url( array( 'id' => (int) $o['id'] ) ) );
		}
		$out = Mail_Outbox::query( array( 'q' => (string) $row['from_email'] ), 1, 10 );
		foreach ( $out['items'] as $o ) {
			if ( strtolower( (string) $o['recipient'] ) !== strtolower( (string) $row['from_email'] ) && strtolower( (string) $o['recipient'] ) !== strtolower( $to ) ) {
				continue;
			}
			$items[] = array( (int) floor( (int) $o['created_ms'] / 1000 ), 'out', $o['subject'], Mail_Page::url( array( 'q' => $o['recipient'] ) ) );
		}
		usort( $items, static fn( $a, $b ) => $b[0] <=> $a[0] );
		echo '<section><h3>和这位顾客的来往</h3>';
		if ( ! $items ) {
			echo '<p class="pc-inbox__muted">只有这一封。</p>';
		} else {
			echo '<ul class="pc-inbox__timeline">';
			foreach ( array_slice( $items, 0, 12 ) as [ $ts, $dir, $subj, $href ] ) {
				echo '<li class="is-' . esc_attr( $dir ) . '"><span>' . ( 'in' === $dir ? '收' : '发' ) . '</span><a href="' . esc_url( $href ) . '">' . esc_html( $subj ) . '</a><small>' . esc_html( wp_date( 'm-d H:i', $ts ) ) . '</small></li>';
			}
			echo '</ul>';
		}
		echo '</section></aside></div>';
	}

	private static function render_settings(): void {
		$secret  = Mail_Inbox::secret();
		$forward = (string) get_option( Mail_Inbox::FORWARD_OPTION, '' );
		$last    = get_option( Mail_Inbox::LAST_OPTION, array() );
		$host    = preg_replace( '/^www\./', '', (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
		echo '<p><a href="' . esc_url( self::url() ) . '">← 回收件箱</a></p>';
		echo '<div class="pc-inbox__settings"><h2>收件设置</h2>';
		echo '<p>顾客发到 <code>orders@' . esc_html( $host ) . '</code> 的信由 Cloudflare 收下，交给一个小程序（Worker），它先照常转发到你的邮箱，再把信送进这个收件箱。下面三步做一次就行。</p>';
		echo '<p><strong>现在的状态：</strong>' . ( '' === $secret ? '还没生成密钥。' : ( is_array( $last ) && ! empty( $last['at'] ) ? '已接上，最近一封在 ' . esc_html( wp_date( 'Y-m-d H:i', (int) $last['at'] ) ) . ' 收到。' : '密钥已生成，还没收到过信。' ) ) . '</p>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="pc-inbox__form">';
		wp_nonce_field( 'pc_inbox_settings' );
		echo '<input type="hidden" name="action" value="pc_inbox_settings">';
		echo '<h3>第 1 步：转发邮箱（可选）</h3>';
		echo '<label class="pc-mail__field"><span>同时转发一份到</span><input type="email" name="forward" value="' . esc_attr( $forward ) . '" placeholder="例如 yourname@gmail.com，不转就留空"><small>这个邮箱要先在 Cloudflare「电子邮件路由 → 目标地址」里加过并验证。附件只在这边有原件。</small></label>';
		echo '<p><button class="button button-primary" name="do" value="save">' . ( '' === $secret ? '保存并生成密钥' : '保存' ) . '</button>';
		if ( '' !== $secret ) {
			echo ' <button class="button" name="do" value="rotate" onclick="return confirm(\'换新密钥后，Cloudflare 里的旧代码就送不进来了，要重新贴一次。确定？\')">换一个新密钥</button>';
		}
		echo '</p></form>';

		if ( '' === $secret ) {
			echo '</div>';
			return;
		}
		echo '<h3>第 2 步：在 Cloudflare 建 Worker</h3><ol><li>Cloudflare → 计算 → Workers 和 Pages → 创建 → 从 Hello World 开始，名字可以叫 <code>' . esc_html( 'inbox-' . str_replace( '.', '-', $host ) ) . '</code>，部署。</li><li>点「编辑代码」，把里面的代码全部换成下面这段，再点「部署」。</li></ol>';
		echo '<textarea class="pc-inbox__code" rows="14" readonly onclick="this.select()">' . esc_textarea( Mail_Inbox::worker_script( Mail_Inbox::endpoint(), $secret, $forward ) ) . '</textarea>';
		echo '<p class="pc-inbox__muted">代码里带着这家店的收件密钥，只贴到 Cloudflare，不要发给别人。</p>';
		echo '<h3>第 3 步：让 orders@ 交给这个 Worker</h3><ol><li>Cloudflare → ' . esc_html( $host ) . ' → 电子邮件 → 电子邮件路由 → 路由规则。</li><li>编辑 <code>orders@' . esc_html( $host ) . '</code> 那一条：操作改成「发送到 Worker」，选刚才的 Worker，保存。</li><li>用自己的邮箱给 <code>orders@' . esc_html( $host ) . '</code> 发一封，几秒后这里的收件箱就能看到；转发邮箱那边也会收到一份。</li></ol>';
		echo '</div>';
	}

	private static function when( int $ms ): string {
		$ts = (int) floor( $ms / 1000 );
		return wp_date( 'Y-m-d' ) === wp_date( 'Y-m-d', $ts ) ? wp_date( 'H:i', $ts ) : wp_date( 'm-d H:i', $ts );
	}
}
