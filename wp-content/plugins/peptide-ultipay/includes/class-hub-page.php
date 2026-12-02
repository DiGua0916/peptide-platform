<?php
/**
 * 总后台 → Ultipay 收款。只有管理员能看。
 * 商户配置、授权店铺、回调地址、以及每笔付款和收单方的往来记录都在这一页。
 * 页面骨架用总后台自己的组件（hq-plugins.css 里的 pcp-*），和总后台其它页面长得一样。
 */
namespace VialCove\Ultipay;

defined( 'ABSPATH' ) || exit;

final class Hub_Page {

	public const SLUG = 'vc-ultipay';
	private const CAP = 'manage_options';

	public static function register_hooks(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ), 21 );
		// 1001：排在总后台自己注册样式（1000）之后，和总后台其它页面的做法一样。
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ), 1001 );
		add_action( 'admin_post_vc_ultipay_save', array( self::class, 'save' ) );
		add_action( 'admin_post_vc_ultipay_retry', array( self::class, 'retry' ) );
	}

	public static function menu(): void {
		add_submenu_page( 'pchq', 'Ultipay 收款', 'Ultipay 收款', self::CAP, self::SLUG, array( self::class, 'render' ) );
	}

	/**
	 * 这一页的骨架用总后台自己的页面组件（卡片、状态点、表格，在 hq-plugins.css 里），所以长得和
	 * 「邮件中心」这些页面一样；本插件只补一小份这一页特有的样式。
	 */
	public static function assets(): void {
		$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( self::SLUG !== $page ) { return; }
		$deps = array();
		if ( defined( 'PEPTIDE_HQ_FILE' ) && defined( 'PEPTIDE_HQ_DIR' ) && defined( 'PEPTIDE_HQ_VERSION' ) ) {
			$base = wp_style_is( 'peptide-hq-workspace', 'registered' ) ? array( 'peptide-hq-workspace' ) : array();
			foreach ( array( 'peptide-hq-admin' => 'hq-admin.css', 'pchq-plugins' => 'hq-plugins.css' ) as $handle => $name ) {
				$file = PEPTIDE_HQ_DIR . '/assets/' . $name;
				if ( ! is_file( $file ) ) { continue; }
				wp_enqueue_style( $handle, plugins_url( 'assets/' . $name, PEPTIDE_HQ_FILE ), 'pchq-plugins' === $handle ? $base : array(), PEPTIDE_HQ_VERSION . '.' . (int) filemtime( $file ) );
				$deps[] = $handle;
			}
		}
		$file = VC_ULTIPAY_DIR . '/assets/hub.css';
		wp_enqueue_style( 'vc-ultipay-hub', plugins_url( 'assets/hub.css', VC_ULTIPAY_FILE ), $deps, VC_ULTIPAY_VERSION . '.' . ( is_file( $file ) ? (int) filemtime( $file ) : 0 ) );
	}

	private static function url( array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'admin.php' ) );
	}

	private static function authorize( string $action ): void {
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! current_user_can( self::CAP ) ) { wp_die( '你没有操作 Ultipay 收款的权限。', 403 ); }
		check_admin_referer( $action );
	}

	private static function flash( string $type, string $message ): void {
		set_transient( 'vc_ultipay_notice_' . get_current_user_id(), array( 'type' => $type, 'message' => $message ), 120 );
	}

	public static function save(): void {
		self::authorize( 'vc_ultipay_save' );
		try {
			$input = wp_unslash( $_POST );
			$input['sites'] = $input['sites'] ?? array();
			Settings::save( $input );
			self::flash( 'success', '已保存。授权店铺会在一分钟内取到最新配置；商户参数只保存在总后台。' );
		} catch ( \Throwable $error ) {
			self::flash( 'error', self::message( $error->getMessage() ) );
		}
		wp_safe_redirect( self::url() );
		exit;
	}

	public static function retry(): void {
		self::authorize( 'vc_ultipay_retry' );
		try {
			$count = Hub::relay_pending( 10 );
			self::flash( 'success', sprintf( '已尝试回写 %d 条待处理结果。', max( 0, (int) $count ) ) );
		} catch ( \Throwable $error ) {
			self::flash( 'error', '本次回写没有完成。原付款记录仍然保留，可以稍后重试。' );
		}
		wp_safe_redirect( self::url() );
		exit;
	}

	private static function message( string $message ): string {
		$map = array(
			'Enter the payment method name.' => '请填写买家看到的付款方式名称。',
			'Complete the gateway, merchant and callback settings before enabling payment.' => '开启收款前，请补齐网关地址和商户号；回调地址的 token 会在保存时自动生成。',
			'Select at least one store before enabling payment.' => '开启收款前，请至少授权一个店铺。',
			'Test payments cannot be enabled in production.' => '正式环境不能开着「测试商户」收款。',
			'Use HTTPS on the management site before enabling live payment.' => '开启正式收款前，请先给总后台配置 HTTPS。',
			'Store authorization changed. Reload and select the stores again.' => '店铺名单变了，请刷新页面重新选择。',
			'Store authorization is invalid.' => '店铺选择无效，请刷新页面重试。',
			'Ultipay gateway must be a public HTTPS origin.' => '网关地址要填可公开访问的 HTTPS 地址，不带路径和查询串。接口地址是 https://api-ckt.ultipay365.com，不是门户地址。',
			'Ultipay merchant configuration is invalid.' => '商户号格式不对，只能是字母、数字、下划线和短横线。',
			'Payment platform public key is invalid.' => '平台公钥读不出来。请从收单方门户复制单行 ssh-ed25519，或粘贴完整 PEM；这里填公钥，不要填密钥。',
			'Payment hosts are invalid.' => '可信收银台域名无效：每行一个精确域名，不支持通配符。',
			'Payment display text is invalid.' => '名称或说明太长，请缩短后重新保存。',
			'Payment host trust must contain no more than 32 unique hosts including the gateway.' => '可信收银台域名加上网关域名最多 32 个。',
			'Ultipay settings changed. Reload before saving again.' => '其他窗口已经改过这份配置。本次没有覆盖，请刷新后重新编辑。',
			'Ultipay settings were not saved.' => '配置没有保存，请稍后重试。',
			'Ultipay settings cannot be read.' => '读不出已保存的配置，请检查服务器后再试，不要重复填写。',
		);
		return $map[ $message ] ?? '内容有误，没有保存。请核对字段长度、店铺选择和商户配置。';
	}

	public static function render(): void {
		if ( ! current_user_can( self::CAP ) ) { return; }
		$key = 'vc_ultipay_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		delete_transient( $key );
		$error = false;
		try { $raw = Settings::raw(); } catch ( \Throwable $e ) { $raw = Settings::defaults(); $raw['revision'] = 0; $error = true; }
		$sites = \PeptideHq\Sites::all();
		$authorized = array_map( 'intval', is_array( $raw['sites'] ) ? $raw['sites'] : array() );
		$hosts = is_array( $raw['payment_hosts'] ) ? implode( "\n", $raw['payment_hosts'] ) : (string) $raw['payment_hosts'];
		$notify = '' !== (string) $raw['notify_token'] ? Notify::url( (string) $raw['notify_token'] ) : '';
		$ledger = array();
		$summary = array( 'currencies' => array(), 'pending' => 0, 'review' => 0 );
		try {
			if ( Hub_Store::installed() ) { $ledger = Hub_Store::ledger( 0, 50 ); $summary = Hub_Store::summary(); }
		} catch ( \Throwable $e ) { $ledger = array(); }
		$detail = isset( $_GET['ref'] ) && is_string( $_GET['ref'] ) ? sanitize_text_field( wp_unslash( $_GET['ref'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		$names = array();
		foreach ( $sites as $site ) { $names[ (int) $site['id'] ] = '' !== (string) $site['name'] ? (string) $site['name'] : '店铺 #' . (int) $site['id']; }
		$enabled = Settings::flag( $raw['enabled'] );
		$testing = Settings::flag( $raw['test_mode'] );
		$all = Settings::flag( $raw['all_sites'] );
		$chosen = $all ? count( $names ) : count( array_intersect( $authorized, array_keys( $names ) ) );
		if ( ! $enabled ) { $status = self::pill( '', '已关闭' ); }
		elseif ( $testing ) { $status = self::pill( 'is-wait', '测试商户' ); }
		else { $status = self::pill( 'is-ok', '收款中 · ' . $chosen . ' 家店' ); }
		?>
		<div class="wrap pchq pcp vcu">
			<header class="pcp-head">
				<div><h1>Ultipay 收款</h1>
					<p>顾客在收单方的收银台刷卡；订单有没有付款，只认收单方发回总后台的回调。商户参数只保存在这里，店铺拿不到。</p></div>
				<dl class="pcp-stats">
					<?php if ( ! $summary['currencies'] ) : ?><div><dt>已确认</dt><dd>0</dd></div><?php endif; ?>
					<?php foreach ( $summary['currencies'] as $row ) : ?>
						<div><dt>已确认 · <?php echo esc_html( (string) (int) $row['count'] ); ?> 笔</dt><dd><?php echo esc_html( self::money( (string) $row['currency'], (string) $row['amount'] ) ); ?></dd></div>
					<?php endforeach; ?>
					<div><dt>待回写</dt><dd><?php echo esc_html( (string) (int) $summary['pending'] ); ?></dd></div>
					<div><dt>需核对</dt><dd><?php echo esc_html( (string) (int) $summary['review'] ); ?></dd></div>
				</dl>
			</header>

			<?php if ( is_array( $notice ) && is_string( $notice['message'] ?? null ) ) : ?>
				<div class="pcp-flash <?php echo 'success' === ( $notice['type'] ?? '' ) ? 'is-ok' : 'is-bad'; ?>" role="status"><?php echo esc_html( $notice['message'] ); ?></div>
			<?php endif; ?>
			<?php if ( $error ) : ?><div class="pcp-flash is-bad" role="alert">读不出已保存的配置。请先检查服务器，不要重复填写。</div><?php endif; ?>
			<?php if ( ! Hub_Store::installed() ) : ?><div class="pcp-flash is-bad" role="alert">数据表还没建好。刷新一次这个页面；还是这样的话，请检查数据库权限。</div><?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="vcu-form">
				<input type="hidden" name="action" value="vc_ultipay_save">
				<input type="hidden" name="revision" value="<?php echo esc_attr( (string) (int) $raw['revision'] ); ?>">
				<?php wp_nonce_field( 'vc_ultipay_save' ); ?>

				<section class="pcp-card">
					<div class="pcp-card__head"><h2>收款</h2><?php echo $status; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pill() 已转义 ?></div>
					<div class="vcu-opts">
						<div class="vcu-opt"><label class="pcp-check"><input type="checkbox" name="enabled" value="yes" <?php checked( $enabled ); ?>> 开启收款</label>
							<p class="pcp-hint">关着的时候，授权店铺的结账页不显示这个付款方式。</p></div>
						<div class="vcu-opt"><label class="pcp-check"><input type="checkbox" name="embed" value="yes" <?php checked( Settings::flag( $raw['embed'] ) ); ?>> 收银台嵌在本站付款页里</label>
							<p class="pcp-hint">顾客留在店铺域名上付款，付完自动回到收款成功页，订单上会记一条「顾客已经打开收银台」。取消勾选，就是下单后直接跳到收单方页面。保存后 1 分钟内生效。</p></div>
						<div class="vcu-opt"><label class="pcp-check"><input type="checkbox" name="wallet" value="yes" <?php checked( Settings::flag( $raw['wallet'] ) ); ?>> 付款页上给 Apple Pay / Google Pay 一个入口</label>
							<p class="pcp-hint">收银台嵌在本站时，里面不会出现 Apple Pay / Google Pay，整页打开收单方页面才有。勾上后，本站付款页在有钱包的手机或电脑上多一个按钮，点了在新标签页整页打开收单方页面；刷卡的顾客照旧在本站付。顾客点过这个按钮，订单上会记一条备注。只在上面「嵌在本站付款页里」开着时有用。保存后几分钟内生效。</p></div>
						<div class="vcu-opt"><label class="pcp-check"><input type="checkbox" name="test_mode" value="yes" <?php checked( $testing ); ?>> 测试商户</label>
							<p class="pcp-hint">只在使用收单方给的测试商户时勾选。它不会模拟付款；正式环境勾着它收不了款。</p></div>
					</div>
				</section>

				<section class="pcp-card">
					<div class="pcp-card__head"><h2>结账页上显示的</h2></div>
					<div class="vcu-grid">
						<label class="pcp-field"><span>付款方式名称</span>
							<input name="title" type="text" maxlength="120" value="<?php echo esc_attr( (string) $raw['title'] ); ?>"></label>
						<label class="pcp-field is-wide"><span>付款说明</span>
							<textarea name="description" rows="2" maxlength="1000"><?php echo esc_textarea( (string) $raw['description'] ); ?></textarea></label>
					</div>
					<div class="vcu-opt vcu-opt--after"><label class="pcp-check"><input type="checkbox" name="replace" value="yes" <?php checked( Settings::flag( $raw['replace'] ) ); ?>> 顶替同名的付款方式（不在结账页多出一项）</label>
						<p class="pcp-hint">勾上后：授权店铺里名称和上面<strong>完全相同</strong>的原付款方式不再显示，这个通道排在它原来的位置。比如名称填 Credit card，顾客看到的还是原来那一项 Credit card，只是换成走这个通道。这个通道在某家店不可用时，那家店原来的付款方式自动显示回来。</p></div>
					<div class="vcu-opt vcu-opt--after"><label class="pcp-check"><input type="checkbox" name="fallback" value="yes" <?php checked( Settings::flag( $raw['fallback'] ) ); ?>> 上次没付成的顾客，再来时给他店里原来的付款方式</label>
						<p class="pcp-hint">只对那一位顾客生效，别的顾客照常走这个通道。认同一位顾客的依据：回到同一张订单重新付款、同一个浏览器、同一个登录账号、同一个账单邮箱；条件是他最近 30 天里用这个通道发起过付款、但没在这个通道上付成。认出来时会在那张没付成的订单上留一条备注。他之后在这个通道上付成了，就恢复正常。</p></div>
				</section>

				<section class="pcp-card">
					<div class="pcp-card__head"><h2>授权店铺</h2><span class="pcp-hint"><?php echo esc_html( $all ? '全部 ' . count( $names ) . ' 家' : '已选 ' . $chosen . ' / ' . count( $names ) . ' 家' ); ?></span></div>
					<div class="vcu-opt"><label class="pcp-check"><input type="checkbox" name="all_sites" value="yes" <?php checked( $all ); ?>> 全部已接入店铺</label>
						<p class="pcp-hint">只在个别店铺跑的时候不要勾这个，在下面单独选。</p></div>
					<?php if ( $sites ) : ?>
						<ul class="vcu-sites">
						<?php foreach ( $sites as $site ) : ?>
							<li><label><input type="checkbox" name="sites[]" value="<?php echo esc_attr( (string) (int) $site['id'] ); ?>" <?php checked( in_array( (int) $site['id'], $authorized, true ) ); ?>>
								<span><strong><?php echo esc_html( $names[ (int) $site['id'] ] ); ?></strong><small><?php echo esc_html( (string) preg_replace( '#^https?://#', '', \PeptideHq\Site_Urls::public_url( $site ) ) ); ?></small></span></label></li>
						<?php endforeach; ?>
						</ul>
					<?php else : ?><p class="pcp-hint">暂无已接入店铺。</p><?php endif; ?>
				</section>

				<section class="pcp-card">
					<div class="pcp-card__head"><h2>商户参数</h2><span class="pcp-hint">只保存在总后台</span></div>
					<div class="vcu-grid">
						<label class="pcp-field"><span>网关地址</span>
							<input name="gateway" type="text" maxlength="255" placeholder="https://api-ckt.ultipay365.com" spellcheck="false" value="<?php echo esc_attr( (string) $raw['gateway'] ); ?>">
							<small class="pcp-hint">填接口地址（api-ckt.ultipay365.com），不是门户地址。这个域名还要在总后台 wp-config 的 WP_ACCESSIBLE_HOSTS 里。</small></label>
						<label class="pcp-field"><span>商户号</span>
							<input name="merchant_id" type="text" maxlength="128" placeholder="MCH-…" spellcheck="false" value="<?php echo esc_attr( (string) $raw['merchant_id'] ); ?>"></label>
						<label class="pcp-field is-wide"><span>可信收银台域名</span>
							<textarea name="payment_hosts" rows="3" maxlength="8192" spellcheck="false"><?php echo esc_textarea( $hosts ); ?></textarea>
							<small class="pcp-hint">每行一个域名，不支持通配符；网关域名自动算在内。收银台实际在 <code>link.reevol.com</code>，这一条必须有，否则建单成功也会被判成「未确认」。</small></label>
						<label class="pcp-field is-wide"><span>平台公钥（验回调签名）</span>
							<textarea name="platform_key" rows="2" maxlength="4096" placeholder="ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAA…" spellcheck="false"><?php echo esc_textarea( (string) $raw['platform_key'] ); ?></textarea>
							<small class="pcp-hint">从收单方门户「我的商户 → Ed25519 签名」复制，是公钥不是密钥。留空 = 回调按明文接收。要等收单方那边先保存了商户公钥、回调变成 {data, sign} 之后再填；顺序反了会收不到回调。</small></label>
						<div class="pcp-field is-wide"><span>支付回调地址</span>
							<?php if ( '' !== $notify ) : ?>
								<div class="vcu-copy"><input type="text" readonly value="<?php echo esc_attr( $notify ); ?>" aria-label="支付回调地址"><button type="button" class="button pcp-btn-quiet" data-vcu-copy>复制</button></div>
								<small class="pcp-hint">整条填进收单方后台的「支付回调」。地址里的 token 是凭证，不要外发、不要去掉参数。</small>
								<label class="pcp-check"><input type="checkbox" name="notify_token_reset" value="yes"> 重新生成（旧地址立即失效，要同步改收单方后台）</label>
							<?php else : ?><small class="pcp-hint">保存后自动生成。</small><?php endif; ?></div>
					</div>
				</section>

				<p class="vcu-save"><button type="submit" class="button button-primary">保存</button><span class="pcp-hint">授权店铺会在 1 分钟内取到新配置。</span></p>
			</form>

			<div class="vcu-ledger-head">
				<h2 class="pcp-section">交易记录 <span><?php echo esc_html( (string) count( $ledger ) ); ?></span></h2>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="pcp-inline">
					<input type="hidden" name="action" value="vc_ultipay_retry"><?php wp_nonce_field( 'vc_ultipay_retry' ); ?>
					<button type="submit" class="button pcp-btn-quiet">重试待回写</button>
				</form>
			</div>
			<?php if ( ! $ledger ) : ?>
				<section class="pcp-card pcp-empty"><strong>还没有付款记录</strong><p>授权店铺有顾客用这个方式下单后，会出现在这里。</p></section>
			<?php else : ?>
				<section class="pcp-card pcp-access"><div class="pcp-scroll"><table class="pcp-matrix vcu-ledger">
					<thead><tr><th scope="col">店铺 / 订单</th><th scope="col">金额</th><th scope="col">收银台</th><th scope="col">收单方</th><th scope="col">店铺订单</th><th scope="col">更新时间</th><th scope="col"><span class="screen-reader-text">往来记录</span></th></tr></thead>
					<tbody>
					<?php foreach ( $ledger as $row ) : ?>
						<?php $open = $detail === (string) $row['ref']; ?>
						<tr<?php echo $open ? ' class="is-open"' : ''; ?>>
							<td><strong><?php echo esc_html( $names[ (int) $row['site_id'] ] ?? '店铺 #' . (int) $row['site_id'] ); ?></strong>
								<small>订单 <?php echo esc_html( (string) (int) $row['order_id'] ); ?> · <?php echo esc_html( (string) $row['ref'] ); ?></small></td>
							<td class="num"><?php echo esc_html( self::money( (string) $row['currency'], (string) $row['amount'] ) ); ?></td>
							<td><?php echo self::created_pill( (string) $row['state'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
								<?php $reason = self::reason( (string) $row['state'], (string) $row['note'] ); ?>
								<?php if ( '' !== $reason ) : ?><small><?php echo esc_html( $reason ); ?></small><?php endif; ?></td>
							<td><?php echo self::event_pill( (string) $row['event_status'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></td>
							<td><?php echo self::delivery_pill( (string) $row['disposition'], (string) $row['delivery_state'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></td>
							<td class="num"><?php echo esc_html( wp_date( 'm-d H:i', (int) $row['updated_at'] ) ); ?></td>
							<td><a class="pcp-link" href="<?php echo esc_url( $open ? self::url() : self::url( array( 'ref' => (string) $row['ref'] ) ) ); ?>"><?php echo $open ? '收起' : '往来记录'; ?></a></td>
						</tr>
						<?php if ( $open ) : ?>
							<tr class="vcu-detail"><td colspan="7">
								<?php $logs = Hub_Store::logs( $detail ); ?>
								<?php if ( ! $logs ) : ?><p class="pcp-hint">这笔付款还没有往来记录。</p><?php else : ?>
									<ul class="vcu-logs">
									<?php foreach ( $logs as $log ) : ?>
										<li><time><?php echo esc_html( wp_date( 'm-d H:i:s', (int) $log['created_at'] ) ); ?></time>
											<strong><?php echo esc_html( (string) $log['kind'] ); ?></strong>
											<span><?php echo esc_html( (string) $log['result'] ); ?></span>
											<?php if ( '' !== (string) $log['body'] ) : ?><small><?php echo esc_html( (string) $log['body'] ); ?></small><?php endif; ?></li>
									<?php endforeach; ?>
									</ul>
								<?php endif; ?>
							</td></tr>
						<?php endif; ?>
					<?php endforeach; ?>
					</tbody>
				</table></div></section>
				<p class="pcp-hint">金额是建单时的订单金额，实际结算以收单方账单为准。回写失败会保留记录重试，不会重复扣款。</p>
			<?php endif; ?>
		</div>
		<script>
		document.addEventListener( 'click', function ( event ) {
			var button = event.target.closest ? event.target.closest( '[data-vcu-copy]' ) : null;
			if ( ! button ) { return; }
			var input = button.parentNode.querySelector( 'input' );
			input.select();
			var done = navigator.clipboard && navigator.clipboard.writeText ? navigator.clipboard.writeText( input.value ) : null;
			if ( done && done.catch ) { done.catch( function () { document.execCommand( 'copy' ); } ); } else { document.execCommand( 'copy' ); }
			button.textContent = '已复制';
			setTimeout( function () { button.textContent = '复制'; }, 1500 );
		} );
		</script>
		<?php
	}

	/** 状态点 + 文字。两个参数都由本类给出固定值，文字仍然转义。 */
	private static function pill( string $tone, string $text ): string {
		$tone = in_array( $tone, array( 'is-ok', 'is-wait', 'is-bad' ), true ) ? ' ' . $tone : '';
		return '<span class="pcp-state' . $tone . '"><i></i>' . esc_html( $text ) . '</span>';
	}

	private static function money( string $currency, string $amount ): string {
		$value = is_numeric( $amount ) ? number_format( (float) $amount, 2, '.', ',' ) : $amount;
		return 'USD' === $currency ? '$' . $value : trim( $currency . ' ' . $value );
	}

	private static function created_pill( string $state ): string {
		$tones = array( 'creating' => 'is-wait', 'created' => '', 'unknown' => 'is-wait', 'failed' => 'is-bad' );
		return self::pill( $tones[ $state ] ?? '', self::states()[ $state ] ?? $state );
	}

	/**
	 * 建单备注里的原因。备注存的是「创建失败（422）」这种整句，状态点已经把前半句说了，
	 * 这里只留括号里的原因，免得一格里同一句话出现两遍。
	 */
	private static function reason( string $state, string $note ): string {
		$label = self::states()[ $state ] ?? '';
		if ( '' !== $label && str_starts_with( $note, $label ) ) {
			$note = (string) preg_replace( '/^（(.*)）$/u', '$1', trim( substr( $note, strlen( $label ) ) ) );
		}
		return trim( $note );
	}

	/** 收单方发回来的结果。还没有回调 = 顾客还没付（或者直接关了页面）。 */
	private static function event_pill( string $status ): string {
		$map = array(
			'SUCCEEDED'          => array( 'is-ok', '已付款' ),
			'REFUNDED'           => array( 'is-bad', '已退款' ),
			'PARTIALLY_REFUNDED' => array( 'is-wait', '部分退款' ),
		);
		if ( '' === $status ) { return self::pill( '', '还没付' ); }
		return isset( $map[ $status ] ) ? self::pill( $map[ $status ][0], $map[ $status ][1] ) : self::pill( '', $status );
	}

	/** 总后台有没有把结果写回店铺的订单。 */
	private static function delivery_pill( string $disposition, string $delivery ): string {
		if ( 'paid' === $disposition ) { return self::pill( 'is-ok', '已标记已付款' ); }
		if ( 'review' === $disposition || 'review' === $delivery ) { return self::pill( 'is-bad', '需人工核对' ); }
		if ( 'pending' === $delivery ) { return self::pill( 'is-wait', '待回写' ); }
		if ( 'delivered' === $delivery ) { return self::pill( '', '已送达' ); }
		return '<span class="pcp-hint">—</span>';
	}

	private static function states(): array {
		return array( 'creating' => '正在创建', 'created' => '已生成收银台', 'unknown' => '创建结果待核对', 'failed' => '创建失败' );
	}
}
