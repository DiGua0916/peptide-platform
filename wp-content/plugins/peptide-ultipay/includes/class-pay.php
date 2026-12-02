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
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title><?php echo esc_html( sprintf( 'Pay for order #%s', $order->get_order_number() ) ); ?></title>
<style>
:root{--ink:#16202c;--muted:#5b6b7e;--line:#e3e8ee;--bg:#f5f7fa;--accent:#1f3864}
*{box-sizing:border-box}
html,body{margin:0;padding:0;background:var(--bg);color:var(--ink);font:16px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;-webkit-text-size-adjust:100%}
.wrap{max-width:860px;margin:0 auto;padding:0 0 32px}
.bar{background:#fff;border-bottom:1px solid var(--line);padding:14px 16px;display:flex;align-items:center;justify-content:space-between;gap:12px}
.brand{font-weight:700;letter-spacing:.2px}
.lock{color:var(--muted);font-size:13px;white-space:nowrap}
.head{padding:16px 16px 10px}
.head h1{margin:0 0 4px;font-size:19px;line-height:1.3}
.head p{margin:0;color:var(--muted);font-size:14px}
.amt{font-weight:700}
.steps{list-style:none;margin:0 16px 12px;padding:12px 14px;background:#fff;border:1px solid var(--line);border-radius:12px;display:flex;flex-direction:column;gap:8px;font-size:14px;line-height:1.4}
.steps li{display:flex;align-items:flex-start;gap:10px;margin:0}
.steps i{flex:none;width:22px;height:22px;border-radius:50%;background:var(--accent);color:#fff;font-style:normal;font-size:12px;font-weight:700;line-height:22px;text-align:center}
.steps small{display:block;color:var(--muted);font-size:13px}
.steps .narrow{display:none}
.frame{position:relative;background:#fff;border:1px solid var(--line);border-radius:12px;overflow:hidden;margin:0 16px}
.loading{position:absolute;inset:0;z-index:1;display:flex;flex-direction:column;align-items:center;gap:8px;padding:72px 20px 0;background:#fff;text-align:center;transition:opacity .35s ease,visibility 0s linear .35s}
.loading.hide{opacity:0;visibility:hidden;pointer-events:none}
.loading strong{font-size:16px}
.loading small{color:var(--muted);font-size:13px;max-width:34ch}
.spin{width:38px;height:38px;margin-bottom:6px;border-radius:50%;border:3px solid var(--line);border-top-color:var(--accent);animation:vcspin .9s linear infinite}
@keyframes vcspin{to{transform:rotate(360deg)}}
@media (prefers-reduced-motion:reduce){.spin{animation-duration:2.4s}.loading{transition:none}}
iframe{display:block;width:100%;height:1180px;border:0;background:#fff}
.note{margin:14px 16px 0;color:var(--muted);font-size:13px;line-height:1.6}
.note a{color:var(--accent)}
.state{margin:14px 16px 0;padding:12px 14px;border-radius:10px;font-size:14px;display:none}
.state.show{display:block}
.state.ok{background:#e7f6ec;color:#15603a}
.state.warn{background:#fdf3e2;color:#7a5311}
.state.info{background:#e8eef8;color:#1f3864}
[hidden]{display:none!important}
.wallet{margin:0 16px 10px;padding:14px;background:#fff;border:1px solid var(--line);border-radius:12px}
.wbtn{display:flex;align-items:center;justify-content:center;min-height:50px;padding:0 16px;border-radius:10px;background:#000;color:#fff;font-size:17px;font-weight:600;text-decoration:none;-webkit-tap-highlight-color:transparent}
.wbtn:active{opacity:.85}
.wallet small{display:block;margin-top:10px;color:var(--muted);font-size:13px;line-height:1.5}
.or{display:flex;align-items:center;gap:12px;margin:0 16px 10px;color:var(--muted);font-size:13px}
.or:before,.or:after{content:"";flex:1;height:1px;background:var(--line)}
.sr{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0)}
@media (min-width:700px){.steps{flex-direction:row;gap:20px}.steps li{flex:1}}
@media (max-width:800px){.steps .narrow{display:inline}}
@media (max-width:600px){iframe{height:1320px}.head h1{font-size:17px}}
</style>
</head>
<body>
<div class="bar">
	<span class="brand"><?php echo esc_html( $shop ); ?></span>
	<span class="lock">&#128274; Secure payment</span>
</div>
<div class="wrap">
	<div class="head">
		<h1>Complete your payment</h1>
		<p>Order #<?php echo esc_html( $order->get_order_number() ); ?> &middot; <span class="amt"><?php echo esc_html( $total ); ?></span> &middot; You are still on <?php echo esc_html( wp_parse_url( home_url( '/' ), PHP_URL_HOST ) ); ?></p>
	</div>
	<?php if ( $wallet ) : ?>
	<?php // 钱包入口。先藏着：页面脚本确认这台设备有钱包接口（Apple Pay 或安卓上的 Google Pay）才露出来，免得答应了给不了。地址和框里那条是同一条。 ?>
	<div id="vcwallet" hidden>
		<div class="wallet">
			<a id="vcwallet-go" class="wbtn" href="<?php echo esc_url( $checkout ); ?>" target="_blank" rel="noopener" referrerpolicy="origin"><span id="vcwallet-label">Pay with Apple Pay or Google Pay</span></a>
			<small>Opens the payment page in a new tab. There, tap <strong>continue as a guest</strong>, enter your name and email, then choose <strong>Credit or Debit Card</strong> &mdash; <span data-wallet-name>your wallet</span> shows there if it is set up on this device.</small>
		</div>
		<p class="or"><span>or pay by card below</span></p>
	</div>
	<?php endif; ?>
	<?php // 收单方的收银台要顾客先选「访客」并填姓名邮箱，付款方式才解锁；这一步在框里面，我们去不掉，只能在框外面说清楚怎么走。 ?>
	<ol class="steps" aria-label="How to pay">
		<li><i>1</i><span>In the secure box below, tap <strong>continue as a guest</strong><small>No account or sign-in needed.<span class="narrow"> It is just below the order summary — scroll down inside the box.</span></small></span></li>
		<li><i>2</i><span>Enter your <strong>name and email</strong></span></li>
		<li><i>3</i><span>Choose <strong>Credit or Debit Card</strong> and pay</span></li>
	</ol>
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
	<p class="note">
		Payment is handled by our payment provider inside the box above. Your card details never reach this site.<br>
		Trouble paying? <a href="<?php echo esc_url( $back ); ?>">Go back to your order</a> and try again, or <a href="<?php echo esc_url( $help ); ?>">return to the store</a>. Your order is saved — you can come back to this page from the email we sent you.
	</p>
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

	function say(text, kind) {
		box.textContent = text;
		box.className = 'state show ' + (kind || 'warn');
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
			if (label) { label.textContent = 'Pay with ' + walletName; }
			var spots = wallet.querySelectorAll('[data-wallet-name]');
			for (var i = 0; i < spots.length; i++) { spots[i].textContent = walletName; }
			wallet.hidden = false;
			// 不拦这次点击：链接自己在新标签页打开。这里只回报一次「他点了钱包入口」，并告诉他付完回到这一页。
			walletGo.addEventListener('click', function () {
				try { fetch(cfg.opened + '&via=' + kind, { method: 'POST', keepalive: true, credentials: 'omit' }); } catch (e) {}
				say('The payment page opened in a new tab. After you pay there, come back to this tab — your receipt will be waiting here.', 'info');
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
