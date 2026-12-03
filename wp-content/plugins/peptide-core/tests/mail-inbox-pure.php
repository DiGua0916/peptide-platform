<?php
/**
 * 2026-12-02：店铺收件箱。覆盖：
 *   1. Mime_Parser：纯文本、Gmail 那种 multipart/alternative（quoted-printable）、base64、GBK、
 *      编码过的主题和发件人名、嵌套 multipart + 附件（只记名字和大小）、RFC 2231 中文附件名、没有头的烂信；
 *   2. strip_quote：去掉 “On … wrote:” 以下和 > 开头的引用；
 *   3. Mail_Inbox::verify：签名对 / 错 / 过期 / 没密钥 / 正文被改；
 *   4. Mail_Inbox::order_numbers：#12345、Order 12345、订单 12345，电话号码不算；
 *   5. Worker 代码：带上地址、密钥、转发邮箱，签名算法和 PHP 端一致（用同样的串）。
 *
 * 不需要 WordPress。运行：php mail-inbox-pure.php
 */
define( 'ABSPATH', __DIR__ . '/' );
function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
require dirname( __DIR__ ) . '/includes/class-mime-parser.php';
require dirname( __DIR__ ) . '/includes/class-mail-inbox.php';

use PeptideCore\Mime_Parser;
use PeptideCore\Mail_Inbox;

$checks = 0;
function check( string $label, bool $ok ): void {
	global $checks;
	if ( ! $ok ) {
		fwrite( STDERR, "FAIL: $label\n" );
		exit( 1 );
	}
	++$checks;
}

// 1a. 纯文本
$m = Mime_Parser::parse( "From: Jane Doe <Jane@Example.com>\r\nTo: orders@sarnovea.com\r\nSubject: Where is my order #12045?\r\nDate: Wed, 02 Dec 2026 15:00:00 +0000\r\nMessage-ID: <abc123@mail.example.com>\r\n\r\nHi,\r\nI paid yesterday.\r\n" );
check( 'plain from', 'jane@example.com' === $m['from_email'] && 'Jane Doe' === $m['from_name'] );
check( 'plain to', 'orders@sarnovea.com' === $m['to'] );
check( 'plain subject', 'Where is my order #12045?' === $m['subject'] );
check( 'plain date', 1796223600 === $m['date'] );
check( 'plain message id', 'abc123@mail.example.com' === $m['message_id'] );
check( 'plain text', "Hi,\nI paid yesterday." === $m['text'] && '' === $m['html'] );
check( 'reply_to empty', '' === $m['reply_to'] );

// 1b. Gmail 回信：multipart/alternative，quoted-printable，带引用
$gmail = "From: \"=?UTF-8?B?5byg5LiJ?=\" <zhang@gmail.com>\nReply-To: zhang.backup@gmail.com\nSubject: =?UTF-8?Q?Re:_Your_order_=E2=9C=93?=\nIn-Reply-To: <out-1@sarnovea.com>\nMIME-Version: 1.0\nContent-Type: multipart/alternative; boundary=\"000000000000abc\"\n\n--000000000000abc\nContent-Type: text/plain; charset=\"UTF-8\"\nContent-Transfer-Encoding: quoted-printable\n\nThanks, when will it ship? Caf=C3=A9 =\nlong line\n\nOn Tue, Dec 1, 2026 at 9:00 AM Sarnovea <orders@sarnovea.com> wrote:\n> Your order is confirmed.\n> Thanks\n\n--000000000000abc\nContent-Type: text/html; charset=\"UTF-8\"\nContent-Transfer-Encoding: quoted-printable\n\n<div dir=3D\"ltr\">Thanks, when will it ship?</div>\n\n--000000000000abc--\n";
$m = Mime_Parser::parse( $gmail );
check( 'encoded from name', '张三' === $m['from_name'] && 'zhang@gmail.com' === $m['from_email'] );
check( 'reply-to', 'zhang.backup@gmail.com' === $m['reply_to'] );
check( 'Q subject', 'Re: Your order ✓' === $m['subject'] );
check( 'in-reply-to', 'out-1@sarnovea.com' === $m['in_reply_to'] );
check( 'qp text decoded, soft break joined', str_contains( $m['text'], 'Café long line' ) );
check( 'html part kept', '<div dir="ltr">Thanks, when will it ship?</div>' === $m['html'] );
check( 'no stray CR', ! str_contains( $m['text'], "\r" ) );
check( 'strip quote', 'Thanks, when will it ship? Café long line' === Mime_Parser::strip_quote( $m['text'] ) );

// 1c. base64 + GBK
$gbk  = function_exists( 'mb_convert_encoding' ) ? mb_convert_encoding( '你好，我的订单还没到', 'GB18030', 'UTF-8' ) : '';
$m = Mime_Parser::parse( "From: a@b.co\nSubject: =?GBK?B?" . base64_encode( mb_convert_encoding( '订单问题', 'GB18030', 'UTF-8' ) ) . "?=\nContent-Type: text/plain; charset=GBK\nContent-Transfer-Encoding: base64\n\n" . chunk_split( base64_encode( $gbk ), 20, "\n" ) );
check( 'gbk subject', '订单问题' === $m['subject'] );
check( 'gbk base64 body', '你好，我的订单还没到' === $m['text'] );

// 1d. 嵌套 multipart/mixed + 附件
$mixed = "From: Bob <bob@x.io>\nSubject: Photo of package\nContent-Type: multipart/mixed; boundary=\"OUT\"\n\npreamble\n--OUT\nContent-Type: multipart/alternative; boundary=\"IN\"\n\n--IN\nContent-Type: text/plain\n\nSee attached.\n--IN\nContent-Type: text/html\n\n<p>See attached.</p>\n--IN--\n--OUT\nContent-Type: image/jpeg; name=\"box.jpg\"\nContent-Disposition: attachment; filename=\"box.jpg\"\nContent-Transfer-Encoding: base64\n\n" . base64_encode( str_repeat( 'x', 300 ) ) . "\n--OUT\nContent-Type: application/pdf\nContent-Disposition: attachment; filename*=UTF-8''%E5%8F%91%E7%A5%A8.pdf\n\n%PDF\n--OUT--\n";
$m = Mime_Parser::parse( $mixed );
check( 'nested text', 'See attached.' === $m['text'] && '<p>See attached.</p>' === $m['html'] );
check( 'attachment count', 2 === count( $m['attachments'] ) );
check( 'attachment name/size', 'box.jpg' === $m['attachments'][0]['name'] && 300 === $m['attachments'][0]['size'] && 'image/jpeg' === $m['attachments'][0]['type'] );
check( 'rfc2231 name', '发票.pdf' === $m['attachments'][1]['name'] );

// 1e. 烂信
$m = Mime_Parser::parse( 'just some bytes' );
check( 'garbage no crash', '' === $m['from_email'] && is_array( $m['attachments'] ) );
$m = Mime_Parser::parse( "From: x@y.z\nContent-Type: multipart/mixed\n\nno boundary" );
check( 'multipart without boundary', '' === $m['text'] );
$deep = "From: d@e.f\nContent-Type: multipart/mixed; boundary=\"b0\"\n\n";
for ( $i = 0; $i < 20; $i++ ) { $deep .= "--b$i\nContent-Type: multipart/mixed; boundary=\"b" . ( $i + 1 ) . "\"\n\n"; }
$m = Mime_Parser::parse( $deep );
check( 'deep nesting bounded', is_array( $m ) );

// 2. strip_quote 中文客户端
check( 'strip chinese quote', '收到了' === Mime_Parser::strip_quote( "收到了\n\n在 2026年12月1日 周二 09:00，Sarnovea 写道：\n> 已发货" ) );
check( 'first line never cut', 'From: me' === Mime_Parser::strip_quote( 'From: me' ) );

// 3. 签名
$secret = str_repeat( 'ab', 32 );
$body   = "From: a@b.c\n\nhello";
$now    = 1796223600;
$sig    = Mail_Inbox::sign( $secret, $now, $body );
check( 'verify ok', Mail_Inbox::verify( $secret, (string) $now, $sig, $body, $now + 30 ) );
check( 'verify uppercase sig ok', Mail_Inbox::verify( $secret, (string) $now, strtoupper( $sig ), $body, $now ) );
check( 'verify wrong body', ! Mail_Inbox::verify( $secret, (string) $now, $sig, $body . 'x', $now ) );
check( 'verify wrong secret', ! Mail_Inbox::verify( str_repeat( 'cd', 32 ), (string) $now, $sig, $body, $now ) );
check( 'verify expired', ! Mail_Inbox::verify( $secret, (string) $now, $sig, $body, $now + 601 ) );
check( 'verify future', ! Mail_Inbox::verify( $secret, (string) $now, $sig, $body, $now - 601 ) );
check( 'verify no secret', ! Mail_Inbox::verify( '', (string) $now, $sig, $body, $now ) );
check( 'verify bad time', ! Mail_Inbox::verify( $secret, 'abc', $sig, $body, $now ) );
check( 'sign formula', hash_hmac( 'sha256', $now . "\n" . hash( 'sha256', $body ), $secret ) === $sig );

// 4. 订单号
check( 'order #', array( 12045 ) === Mail_Inbox::order_numbers( 'Where is my order #12045?' ) );
check( 'order word', array( 11892 ) === Mail_Inbox::order_numbers( 'Re: Order 11892 shipped' ) );
check( 'order number word', array( 11892 ) === Mail_Inbox::order_numbers( 'Order number: 11892' ) );
check( 'chinese order', array( 12001 ) === Mail_Inbox::order_numbers( '订单 12001 什么时候发货' ) );
check( 'phone not order', array() === Mail_Inbox::order_numbers( 'call me 5551234567' ) );
check( 'no subject', array() === Mail_Inbox::order_numbers( '' ) );

// 4b. 店里自己的通知不进收件箱
check( 'own address skipped', Mail_Inbox::is_own( 'Orders@Sarnovea.com', 'orders@sarnovea.com' ) );
check( 'customer not own', ! Mail_Inbox::is_own( 'jane@example.com', 'orders@sarnovea.com' ) );
check( 'empty own never matches', ! Mail_Inbox::is_own( '', '' ) );

// 5. Worker 代码
$js = Mail_Inbox::worker_script( 'https://www.sarnovea.com/wp-json/peptide/v1/inbox/receive', $secret, 'owner@gmail.com' );
check( 'worker has endpoint', str_contains( $js, '"endpoint":"https://www.sarnovea.com/wp-json/peptide/v1/inbox/receive"' ) );
check( 'worker has secret', str_contains( $js, '"secret":"' . $secret . '"' ) );
check( 'worker has forward', str_contains( $js, '"forward":"owner@gmail.com"' ) );
check( 'worker signs time + newline + body digest', str_contains( $js, "time + '\\n' + digest" ) );
check( 'worker export email handler', str_contains( $js, 'async email(message, env, ctx)' ) );
check( 'worker stops on 403', str_contains( $js, 'res.status === 403' ) );
// 5b. 送信地址不走 /wp-json/（区域路由插件会把它回 404）
check( 'ajax endpoint', 'https://www.sarnovea.com/wp-admin/admin-ajax.php?action=pc_inbox_receive' === Mail_Inbox::ajax_endpoint( 'https://www.sarnovea.com' ) );
check( 'ajax endpoint trailing slash', 'https://www.sarnovea.com/wp-admin/admin-ajax.php?action=pc_inbox_receive' === Mail_Inbox::ajax_endpoint( 'https://www.sarnovea.com/' ) );
check( 'ajax endpoint avoids wp-json', ! str_contains( Mail_Inbox::ajax_endpoint( 'https://x' ), 'wp-json' ) );
$js2 = Mail_Inbox::worker_script( 'https://x/y', $secret, '' );
check( 'worker empty forward', str_contains( $js2, '"forward":""' ) );

echo "mail-inbox-pure: {$checks} checks passed\n";
