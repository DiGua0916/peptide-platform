<?php
/**
 * 本站域名下的付款页：把收单方的收银台嵌进我们自己的页面。
 *
 * 为什么要有这一页（2026-12-01 实测后加的）：
 *
 * 1. 顾客不跳站。收银台在 link.reevol.com / app.reevol.com 上，两个都没有
 *    X-Frame-Options，也没有 CSP frame-ancestors，实测可以被我们的页面 iframe 进去，
 *    访客流程、付款人表单、底层 Stripe 卡表单（再嵌一层）全部正常。
 * 2. 知道顾客是不是真的去付款了。iframe 的 load 事件就是「他确实打开了收银台」，
 *    页面会回报一次，订单上留备注。从来没回报过 = 他点完下单就关了页面。
 * 3. 付完能回来。这套协议**没有 return_url**，顾客付完留在收单方页面上。这一页自己
 *    轮询自己的订单状态，一变已付款就跳本站的 order-received 页，Purchase 像素和
 *    CAPI 照常跑。不需要收单方提供任何返回地址。
 *
 * 不变的：钱和订单状态仍然只认总后台回写的服务器回调。这一页上的任何前端信号
 * （iframe 加载了、轮询看到了）都只用来改页面，绝不用来标已付款。轮询读的也只是
 * 订单当前状态，不是收单方的说法。
 *
 * 整页由总后台的 `embed` 开关控制：关掉就退回原来的直接跳转，60 秒内生效，不用发版。
 *
 * 钱包入口（0.2.7，2026-12-02）：内嵌有一个代价——框里不出现 Apple Pay / Google Pay。
 * 收单方的卡表单是 Stripe 的，Stripe 在页面被嵌进别的网站时，按**最外层网站**的域名
 * 核对钱包资格（商户标识是 merchant.<最外层域名>.<账户>.stripe，建会话时还会上报
 * top_level_referrer_host）。我们店的域名没有登记在收单方的 Stripe 账户里，所以钱包被隐藏；
 * 整页打开收单方页面就没有这个问题。所以这一页在有钱包的设备上多给一个入口：新标签页
 * 整页打开同一条收银台地址。这一页留着继续轮询，顾客付完回到这个标签页就去收款成功页。
 * 由总后台的 `wallet` 开关控制。
 *
 * 版面（0.2.7，2026-12-02 店主的 iPhone 录屏之后改的）：整页不再滚动，收银台的框固定在屏幕上，
 * 顶着上面的店名条和三步提示占满剩下的地方，顾客只在框里滚。原来页面和框各滚各的，出过三件事：
 * 1. 在最上面再往下拉，Safari 的「下拉刷新」把整页重载，顾客在框里填过的访客信息、卡表单全没了。
 *    现在页面本身滚不动，再加 overscroll-behavior:none 关掉下拉刷新（iOS 16 起、安卓 Chrome 都认）。
 * 2. 点进框里的输入框，iOS 自动把整页放大（他们的输入框字号小于 16px），而且不缩回去，右边一截被切掉。
 *    现在对 iOS 在 viewport 上加 maximum-scale=1：只挡这种自动放大，顾客自己双指放大不受影响。
 * 3. 框有 1300 多像素高，收单方页面里按「框的正中间」摆的东西（比如 3DS 验证弹层）会落在屏幕外面。
 *    现在框就是屏幕那么大，和直接打开他们的页面是同一种几何，他们怎么摆都在眼前。
 * 以前放在页面底部的那段说明（付款由支付方处理、付款遇到问题怎么办）收进了店名条右边的「Trouble paying?」。
 */
namespace VialCove\Ultipay;

defined( 'ABSPATH' ) || exit;

final class Pay {

	/** 付款页地址上的查询参数。 */
	public const QUERY = 'vc-ultipay-pay';

	/** 轮询和回报用的两条公开路由。它们只认订单号 + 订单密钥，不认登录态。 */
	public const STATE  = '/store/pay-state';
	public const OPENED = '/store/pay-opened';

	/** 顾客最多在这一页上待多久（秒）。超过就不再轮询，让他自己点重试。 */
	private const WINDOW = 2400;

	public static function register_hooks(): void {
		add_action( 'template_redirect', array( self::class, 'maybe_render' ), 5 );
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	/** 这个订单的本站付款页地址。 */
	public static function url( \WC_Order $order ): string {
		return add_query_arg(
			array( self::QUERY => (string) $order->get_id(), 'key' => $order->get_order_key() ),
			home_url( '/' )
		);
	}

	/**
	 * 纯判定：给定订单事实和来访密钥，决定这一页怎么走。
	 * 不碰 WordPress，好单测。
	 *
	 * @param array{exists:bool,ours:bool,key:string,paid:bool,needs_payment:bool,checkout:string} $facts
	 * @return array{action:string,reason:string}
	 */
	public static function decide( array $facts, string $key ): array {
		if ( empty( $facts['exists'] ) || empty( $facts['ours'] ) ) { return array( 'action' => 'deny', 'reason' => 'not_found' ); }
		if ( '' === $key || ! hash_equals( (string) $facts['key'], $key ) ) { return array( 'action' => 'deny', 'reason' => 'bad_key' ); }
		if ( ! empty( $facts['paid'] ) ) { return array( 'action' => 'received', 'reason' => 'paid' ); }
		if ( empty( $facts['needs_payment'] ) ) { return array( 'action' => 'received', 'reason' => 'not_payable' ); }
		if ( ! self::usable_checkout( (string) $facts['checkout'] ) ) { return array( 'action' => 'retry', 'reason' => 'no_session' ); }
		return array( 'action' => 'render', 'reason' => 'ok' );
	}

	/** 收银台地址必须是我们自己存下来的那条 https 地址，不接受任何别处来的输入。 */
	public static function usable_checkout( string $url ): bool {
		return '' !== $url && strlen( $url ) <= 8192
			&& ! preg_match( '/[\x00-\x20\x7f"\'<>\\\\]/', $url )
			&& 'https' === wp_parse_url( $url, PHP_URL_SCHEME );
	}

	/**
	 * 钱包入口回报里的 `via`：只认这两个值，别的一律当成普通的「打开了收银台」。
	 * 纯函数，好单测。
	 */
	public static function wallet_kind( string $via ): string {
		return in_array( $via, array( 'apple', 'google' ), true ) ? $via : '';
	}

	/** 前台请求进来时的分叉。不是我们的地址就什么都不做。 */
	public static function maybe_render(): void {
		$id = isset( $_GET[ self::QUERY ] ) ? absint( wp_unslash( $_GET[ self::QUERY ] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $id < 1 ) { return; }
		$key = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$order = wc_get_order( $id );
		$facts = self::facts( $order );
		$decision = self::decide( $facts, $key );
		nocache_headers();
		if ( 'deny' === $decision['action'] || ! $order instanceof \WC_Order ) {
			wp_safe_redirect( wc_get_cart_url(), 302 );
			exit;
		}
		if ( 'received' === $decision['action'] ) { wp_safe_redirect( $order->get_checkout_order_received_url(), 302 ); exit; }
		if ( 'retry' === $decision['action'] ) { wp_safe_redirect( $order->get_checkout_payment_url(), 302 ); exit; }
		self::render( $order, (string) $facts['checkout'] );
		exit;
	}

	/** @param mixed $order */
	private static function facts( $order ): array {
		if ( ! $order instanceof \WC_Order ) {
			return array( 'exists' => false, 'ours' => false, 'key' => '', 'paid' => false, 'needs_payment' => false, 'checkout' => '' );
		}
		return array(
			'exists'        => true,
			'ours'          => Gateway::ID === $order->get_payment_method(),
			'key'           => (string) $order->get_order_key(),
			'paid'          => (bool) $order->is_paid(),
			'needs_payment' => (bool) $order->needs_payment(),
			'checkout'      => (string) $order->get_meta( '_vc_ultipay_checkout' ),
		);
	}

	/** 顾客看到的那一页。不走主题模板：这一页只有一件事要做。 */
	private static function render( \WC_Order $order, string $checkout ): void {
		$state_url = add_query_arg(
			array( 'rest_route' => '/' . Protocol::NS . self::STATE, 'order' => (string) $order->get_id(), 'key' => $order->get_order_key() ),
			home_url( '/' )
		);
		$opened_url = add_query_arg(
			array( 'rest_route' => '/' . Protocol::NS . self::OPENED, 'order' => (string) $order->get_id(), 'key' => $order->get_order_key() ),
			home_url( '/' )
		);
		$shop = get_bloginfo( 'name' );
		$total = wp_strip_all_tags( wc_price( $order->get_total(), array( 'currency' => $order->get_currency() ) ) );
		$back = $order->get_checkout_payment_url();
		$help = wc_get_page_permalink( 'shop' );
		// 只读本机缓存里的开关，不为这一页去请求总后台（见 Bridge::cached_flag）。
		$wallet = Bridge::cached_flag( 'wallet' );
		$config = wp_json_encode( array(
			'state'   => $state_url,
			'opened'  => $opened_url,
			'window'  => self::WINDOW,
			'order'   => $order->get_id(),
		) );
		// 这一页按订单出内容，还要种一个 cookie，任何缓存都不能存它。
		nocache_headers();
		Rescue::remember( $order );
		status_header( 200 );
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'X-Robots-Tag: noindex, nofollow', true );
		?><!doctype html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>">
<meta id="vcviewport" name="viewport" content="width=device-width, initial-scale=1, interactive-widget=resizes-content">
<script>
// iPhone 上点进输入框时，框里的字小于 16px 浏览器就会自动把整页放大，而且不会自己缩回去，右边一截被切掉。
// maximum-scale=1 只管这种自动放大，顾客自己双指放大照样可以。只给 iOS 加：安卓没有这个毛病，加了反而会禁掉手动缩放。
(function(){var u=navigator.userAgent||'';if(/iP(hone|od|ad)/.test(u)||(/Macintosh/.test(u)&&navigator.maxTouchPoints>1)){var m=document.getElementById('vcviewport');if(m){m.setAttribute('content',m.getAttribute('content')+', maximum-scale=1');}}})();
</script>
<meta name="robots" content="noindex,nofollow">
<title><?php echo esc_html( sprintf( 'Pay for order #%s', $order->get_order_number() ) ); ?></title>
<style>
:root{--ink:#16202c;--muted:#5b6b7e;--line:#e3e8ee;--bg:#f5f7fa;--accent:#1f3864}
*{box-sizing:border-box}
[hidden]{display:none!important}
/* 整页不滚动：收银台的框固定在屏幕上、顶着上面这两条占满剩下的地方，顾客只在框里滚。
   以前是页面和框各滚各的，在最上面再往下拉就触发浏览器的「下拉刷新」，整页重载，填过的东西全没了（店主 2026-12-02 的录屏）。
   overscroll-behavior:none 就是关掉这个下拉刷新（iOS 16 起、安卓 Chrome 都认）。 */
html,body{margin:0;padding:0;height:100%;overflow:hidden;overscroll-behavior:none;background:var(--bg);color:var(--ink);font:16px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;-webkit-text-size-adjust:100%}
.app{position:fixed;top:0;right:0;bottom:0;left:0;display:flex;flex-direction:column}
.bar{flex:none;position:relative;z-index:3;background:#fff;border-bottom:1px solid var(--line);padding:9px 14px 8px}
.bar-main,.bar-sub{display:flex;align-items:center;justify-content:space-between;gap:12px}
.brand{min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-weight:700;letter-spacing:.2px}
.lock{flex:none;color:var(--muted);font-size:12.5px;white-space:nowrap}
.bar-sub{margin-top:1px;color:var(--muted);font-size:12.5px;line-height:1.4}
.where{min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.amt{font-weight:700;color:var(--ink)}
.help{flex:none}
.help summary{list-style:none;cursor:pointer;color:var(--accent);text-decoration:underline;white-space:nowrap}
.help summary::-webkit-details-marker{display:none}
.help-panel{position:absolute;top:100%;right:8px;left:8px;z-index:4;max-width:420px;margin:6px 0 0 auto;padding:12px 14px;background:#fff;border:1px solid var(--line);border-radius:12px;box-shadow:0 10px 30px rgba(22,32,44,.18);color:var(--ink);font-size:13.5px;line-height:1.55}
.help-panel p{margin:0 0 8px}
.help-panel p:last-child{margin:0;color:var(--muted)}
.help-panel a{color:var(--accent)}
.guide{flex:none;display:flex;align-items:center;gap:10px;padding:7px 10px 7px 14px;background:#eef2f8;border-bottom:1px solid var(--line)}
.steps{flex:1 1 auto;min-width:0;list-style:none;margin:0;padding:0;display:flex;flex-wrap:wrap;gap:3px 12px;font-size:12.5px;line-height:1.35}
.steps li{display:flex;align-items:flex-start;gap:5px;margin:0}
.steps i{flex:none;width:17px;height:17px;border-radius:50%;background:var(--accent);color:#fff;font-style:normal;font-size:11px;font-weight:700;line-height:17px;text-align:center}
.wbtn{flex:none;display:inline-flex;align-items:center;justify-content:center;min-height:36px;padding:0 13px;border-radius:9px;background:#000;color:#fff;font-size:13.5px;font-weight:600;text-decoration:none;white-space:nowrap;-webkit-tap-highlight-color:transparent}
.wbtn:active{opacity:.85}
.state{flex:none;display:none;position:relative;padding:9px 44px 9px 14px;border-bottom:1px solid var(--line);font-size:13.5px;line-height:1.45}
.state .x{position:absolute;top:3px;right:4px;width:36px;height:36px;border:0;background:none;color:inherit;font-size:22px;line-height:1;cursor:pointer}
.state.show{display:block}
.state.ok{background:#e7f6ec;color:#15603a}
.state.warn{background:#fdf3e2;color:#7a5311}
.state.info{background:#e8eef8;color:#1f3864}
.frame{flex:1 1 auto;min-height:0;position:relative;background:#fff}
.frame iframe{position:absolute;top:0;left:0;display:block;width:100%;height:100%;border:0;background:#fff}
.loading{position:absolute;top:0;right:0;bottom:0;left:0;z-index:1;display:flex;flex-direction:column;align-items:center;gap:8px;padding:56px 20px 0;background:#fff;text-align:center;transition:opacity .35s ease,visibility 0s linear .35s}
.loading.hide{opacity:0;visibility:hidden;pointer-events:none}
.loading strong{font-size:16px}
.loading small{color:var(--muted);font-size:13px;max-width:34ch}
.spin{width:38px;height:38px;margin-bottom:6px;border-radius:50%;border:3px solid var(--line);border-top-color:var(--accent);animation:vcspin .9s linear infinite}
@keyframes vcspin{to{transform:rotate(360deg)}}
@media (prefers-reduced-motion:reduce){.spin{animation-duration:2.4s}.loading{transition:none}}
@media (max-width:600px){.wide{display:none}}
</style>
</head>
<body>
<div class="app">
	<header class="bar">
		<div class="bar-main">
			<span class="brand"><?php echo esc_html( $shop ); ?></span>
			<span class="lock">&#128274; Secure payment</span>
		</div>
		<div class="bar-sub">
			<span class="where">Order #<?php echo esc_html( $order->get_order_number() ); ?> &middot; <span class="amt"><?php echo esc_html( $total ); ?></span><span class="wide"> &middot; You are still on <?php echo esc_html( wp_parse_url( home_url( '/' ), PHP_URL_HOST ) ); ?></span></span>
			<?php // 以前放在页面最底下的那段话。页面不再往下滚了，收进这个小面板里。 ?>
			<details class="help" id="vchelp">
				<summary>Trouble paying?</summary>
				<div class="help-panel">
					<p><a href="<?php echo esc_url( $back ); ?>">Go back to your order</a> and try again, or <a href="<?php echo esc_url( $help ); ?>">return to the store</a>.</p>
					<p>Your order is saved — you can come back to this page from the email we sent you.</p>
					<p>Payment is handled by our payment provider in the box below. Your card details never reach this site.</p>
				</div>
			</details>
		</div>
	</header>
	<div class="guide">
		<?php // 收单方的收银台要顾客先选「访客」并填姓名邮箱，付款方式才解锁；这一步在框里面，我们去不掉，只能在框外面说清楚怎么走。 ?>
		<ol class="steps" aria-label="How to pay">
			<li><i>1</i><span>Scroll down to <strong>continue as a guest</strong></span></li>
			<li><i>2</i><span><strong>Name and email</strong></span></li>
			<li><i>3</i><span><strong>Credit or Debit Card</strong></span></li>
		</ol>
		<?php if ( $wallet ) : ?>
		<?php // 钱包入口。先藏着：页面脚本确认这台设备有钱包接口（Apple Pay 或安卓上的 Google Pay）才露出来，免得答应了给不了。地址和框里那条是同一条。 ?>
		<span id="vcwallet" hidden><a id="vcwallet-go" class="wbtn" href="<?php echo esc_url( $checkout ); ?>" target="_blank" rel="noopener" referrerpolicy="origin"><span id="vcwallet-label">Apple Pay / Google Pay</span></a></span>
		<?php endif; ?>
	</div>
	<div id="state" class="state" role="status" aria-live="polite"></div>
	<div class="frame">
		<?php // 收单方的收银台第一次打开要下两兆多的脚本（他们自己说的：付过一次浏览器才有缓存），这段时间框里是空白，所以盖一层「加载中」。 ?>
		<div id="vcload" class="loading" role="status" aria-live="polite">
			<span class="spin" aria-hidden="true"></span>
			<strong>Loading the secure payment form&hellip;</strong>
			<small id="vcload-hint">This can take a few seconds the first time.</small>
		</div>
		<iframe id="vcpay" src="<?php echo esc_url( $checkout ); ?>" title="Secure payment form" allow="payment *" referrerpolicy="origin" loading="eager"></iframe>
	</div>
</div>
<script id="vcpay-config" type="application/json"><?php echo $config; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_json_encode 输出，内容是本站自己生成的地址 ?></script>
<script>
(function(){
	'use strict';
	var cfg;
	try { cfg = JSON.parse(document.getElementById('vcpay-config').textContent); } catch (e) { return; }
	var box = document.getElementById('state');
	var frame = document.getElementById('vcpay');
	var started = Date.now();
	var reported = false;
	var done = false;     // 已付款，或订单已经不能再付：之后什么都不用查了
	var expired = false;  // 这一页开得太久：不再定时查，但顾客回到这一页时还会查一次
	var timer = null;

	// closable：这条提示占着框上面的地方，顾客看完可以自己关掉（只用于「付款页已在新标签页打开」那一条）。
	function say(text, kind, closable) {
		box.textContent = text;
		box.className = 'state show ' + (kind || 'warn');
		if (closable) {
			var x = document.createElement('button');
			x.type = 'button';
			x.className = 'x';
			x.setAttribute('aria-label', 'Dismiss');
			x.textContent = '×';
			x.addEventListener('click', function () { box.className = 'state'; });
			box.appendChild(x);
		}
	}

	// 「加载中」那一层：收银台的页面加载完，再给它一点时间取订单数据，然后收起。
	// 我们看不到框里面（别人的域名），所以再加两道保险：12 秒还没好就改口说「还在加载」，30 秒无论如何收起，不能把收银台一直盖着。
	var loader = document.getElementById('vcload');
	var loaderHint = document.getElementById('vcload-hint');
	var slowTimer = setTimeout(function () { if (loaderHint) { loaderHint.textContent = 'Still loading \u2014 please keep this page open.'; } }, 12000);
	var capTimer = setTimeout(hideLoader, 30000);
	function hideLoader() {
		clearTimeout(slowTimer); clearTimeout(capTimer);
		if (loader) { loader.className = 'loading hide'; loader.setAttribute('aria-hidden', 'true'); }
	}
	frame.addEventListener('load', function () { setTimeout(hideLoader, 1200); });

	// 顾客确实打开了收银台。只报一次，报不成也不影响付款。
	frame.addEventListener('load', function () {
		if (reported) { return; }
		reported = true;
		try { fetch(cfg.opened, { method: 'POST', keepalive: true, credentials: 'omit' }); } catch (e) {}
	});

	// 查的只是我们自己的订单状态。前端永远不决定收没收到钱。
	function check() {
		return fetch(cfg.state, { credentials: 'omit', cache: 'no-store' })
			.then(function (r) { return r.ok ? r.json() : null; })
			.then(function (d) {
				if (!d || done) { return; }
				if (d.paid && d.redirect) {
					done = true;
					say('Payment received. Taking you to your receipt…', 'ok');
					window.location.replace(d.redirect);
					return;
				}
				if (d.closed) {
					done = true;
					say('This order is no longer open for payment. Please start a new order.', 'warn');
				}
			})
			.catch(function () {});
	}
	function schedule(ms) {
		clearTimeout(timer);
		if (!done && !expired) { timer = setTimeout(poll, ms); }
	}
	function poll() {
		if (done || expired) { return; }
		var age = (Date.now() - started) / 1000;
		if (age > cfg.window) {
			expired = true;
			say('This payment page has been open for a while. If you have already paid, your order will update on its own — you can close this page.', 'warn');
			return;
		}
		check().then(function () { schedule(age < 180 ? 4000 : 9000); });
	}
	schedule(4000);

	// 顾客从别的标签页回到这一页（比如刚在整页打开的收单方页面上付完）：马上查一次，不等下一轮。
	// 手机浏览器会把后台标签页的定时器停掉，不这样做他回来要干等。
	function onReturn() {
		if (done) { return; }
		if (expired) { check(); } else { schedule(0); }
	}
	document.addEventListener('visibilitychange', function () { if (!document.hidden) { onReturn(); } });
	window.addEventListener('pageshow', function (e) { if (e.persisted) { onReturn(); } });

	// 「Trouble paying?」的小面板盖在框的最上面一截。顾客点进框里时窗口会失去焦点，顺手把它收起来。
	var helpBox = document.getElementById('vchelp');
	if (helpBox) { window.addEventListener('blur', function () { helpBox.open = false; }); }

	// 钱包入口。收单方的收银台嵌在别的网站里时不出现 Apple Pay / Google Pay，整页打开才有。
	// 只在这台设备确实有钱包接口时才露出来；判断不出来就不显示，顾客照常在下面刷卡。
	var wallet = document.getElementById('vcwallet');
	var walletGo = document.getElementById('vcwallet-go');
	if (wallet && walletGo) {
		var kind = '';
		try { if (window.ApplePaySession && window.ApplePaySession.canMakePayments()) { kind = 'apple'; } } catch (e) {}
		if (!kind && window.PaymentRequest && /Android/i.test(navigator.userAgent || '')) { kind = 'google'; }
		if (kind) {
			var walletName = kind === 'apple' ? 'Apple Pay' : 'Google Pay';
			var label = document.getElementById('vcwallet-label');
			if (label) { label.textContent = walletName + ' ↗'; }
			walletGo.setAttribute('aria-label', 'Pay with ' + walletName + ' (opens in a new tab)');
			wallet.hidden = false;
			// 不拦这次点击：链接自己在新标签页打开。这里只回报一次「他点了钱包入口」，并告诉他到了那边怎么走、付完回到这一页。
			walletGo.addEventListener('click', function () {
				try { fetch(cfg.opened + '&via=' + kind, { method: 'POST', keepalive: true, credentials: 'omit' }); } catch (e) {}
				say('Opened in a new tab. Same three steps there — ' + walletName + ' is under Credit or Debit Card if it is set up on this device. After you pay, come back to this tab for your receipt.', 'info', true);
			});
		}
	}
})();
</script>
</body>
</html>
		<?php
	}

	public static function routes(): void {
		register_rest_route( Protocol::NS, self::STATE, array(
			'methods' => 'GET', 'permission_callback' => '__return_true', 'callback' => array( self::class, 'state' ),
		) );
		register_rest_route( Protocol::NS, self::OPENED, array(
			'methods' => 'POST', 'permission_callback' => '__return_true', 'callback' => array( self::class, 'opened' ),
		) );
	}

	/** @param mixed $request */
	private static function order_from( $request ) {
		$id = absint( $request->get_param( 'order' ) );
		$key = (string) $request->get_param( 'key' );
		if ( $id < 1 || '' === $key ) { return null; }
		$order = wc_get_order( $id );
		if ( ! $order instanceof \WC_Order || Gateway::ID !== $order->get_payment_method() ) { return null; }
		if ( ! hash_equals( (string) $order->get_order_key(), $key ) ) { return null; }
		return $order;
	}

	/** 订单当前状态。只回「付了没有」「还能不能付」，不回任何收单方的东西。 */
	public static function state( \WP_REST_Request $request ) {
		$order = self::order_from( $request );
		if ( ! $order ) { return new \WP_Error( 'vc_ultipay_not_found', 'Order not found.', array( 'status' => 404 ) ); }
		$paid = (bool) $order->is_paid();
		$response = new \WP_REST_Response( array(
			'paid'     => $paid,
			'closed'   => ! $paid && ! $order->needs_payment(),
			'redirect' => $paid ? $order->get_checkout_order_received_url() : null,
		), 200 );
		$response->header( 'Cache-Control', 'no-store, max-age=0' );
		return $response;
	}

	/**
	 * 顾客的浏览器确实把收银台加载出来了。
	 *
	 * 这条只改订单备注和一个计数，不改状态、不改金额。第一次留备注，之后只累加，
	 * 免得刷新几次就把订单备注刷满。
	 *
	 * 带 `via=apple` / `via=google` 时是另一件事：顾客点了付款页上的钱包入口。
	 * 走同一条路由（不新开路由，边缘白名单和缓存规则都不用动），单独记数、单独留备注。
	 */
	public static function opened( \WP_REST_Request $request ) {
		$order = self::order_from( $request );
		if ( ! $order ) { return new \WP_Error( 'vc_ultipay_not_found', 'Order not found.', array( 'status' => 404 ) ); }
		$via = $request->get_param( 'via' );
		$wallet = is_string( $via ) ? self::wallet_kind( $via ) : '';
		if ( '' !== $wallet ) {
			// 顾客点了钱包入口。和「打开了收银台」分开记：这一条说明他是奔着钱包去的，
			// 收单方页面是整页打开的，不在本站的框里。同样只留第一次的备注，之后只累加。
			$count = (int) $order->get_meta( '_vc_ultipay_wallet' );
			if ( $count < 1 ) {
				$order->add_order_note( sprintf( 'Ultipay：顾客点了付款页上的 %s 入口（收单方页面在新标签页整页打开，钱包只在那里出现）。', 'apple' === $wallet ? 'Apple Pay' : 'Google Pay' ) );
			}
			$order->update_meta_data( '_vc_ultipay_wallet', (string) min( 999, $count + 1 ) );
			$order->save();
			$response = new \WP_REST_Response( array( 'ok' => true ), 200 );
			$response->header( 'Cache-Control', 'no-store, max-age=0' );
			return $response;
		}
		$count = (int) $order->get_meta( '_vc_ultipay_opened' );
		if ( $count < 1 ) {
			$order->add_order_note( 'Ultipay：顾客已经打开收银台（本站内嵌页加载成功）。' );
			$order->update_meta_data( '_vc_ultipay_opened_at', (string) time() );
		}
		$order->update_meta_data( '_vc_ultipay_opened', (string) min( 999, $count + 1 ) );
		$order->save();
		$response = new \WP_REST_Response( array( 'ok' => true ), 200 );
		$response->header( 'Cache-Control', 'no-store, max-age=0' );
		return $response;
	}
}
