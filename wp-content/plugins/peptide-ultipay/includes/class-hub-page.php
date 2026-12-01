<?php
/**
 * 总后台 → Ultipay 收款。只有管理员能看。
 * 商户配置、授权店铺、回调地址、以及每笔付款和收单方的往来记录都在这一页。
 */
namespace VialCove\Ultipay;

defined( 'ABSPATH' ) || exit;

final class Hub_Page {

	public const SLUG = 'vc-ultipay';
	private const CAP = 'manage_options';

	public static function register_hooks(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ), 21 );
		add_action( 'admin_post_vc_ultipay_save', array( self::class, 'save' ) );
		add_action( 'admin_post_vc_ultipay_retry', array( self::class, 'retry' ) );
	}

	public static function menu(): void {
		add_submenu_page( 'pchq', 'Ultipay 收款', 'Ultipay 收款', self::CAP, self::SLUG, array( self::class, 'render' ) );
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
		if ( is_array( $notice ) && is_string( $notice['message'] ?? null ) ) {
			echo '<div class="notice notice-' . ( 'success' === ( $notice['type'] ?? '' ) ? 'success' : 'error' ) . '"><p>' . esc_html( $notice['message'] ) . '</p></div>';
		}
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
		$detail = isset( $_GET['ref'] ) && is_string( $_GET['ref'] ) ? sanitize_text_field( wp_unslash( $_GET['ref'] ) ) : '';
		?>
		<div class="wrap">
			<h1>Ultipay 收款</h1>
			<p class="description">和另一套支付（Panapay）完全分开：自己的配置、自己的记录、自己的回调入口。商户参数只保存在总后台，店铺拿不到。</p>
			<?php if ( $error ) : ?><p role="alert"><strong>读不出已保存的配置。</strong>请先检查服务器，不要重复填写。</p><?php endif; ?>
			<?php if ( ! Hub_Store::installed() ) : ?><p role="alert"><strong>数据表还没建好。</strong>刷新一次这个页面；如果仍然这样，请检查数据库权限。</p><?php endif; ?>

			<h2>商户配置</h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="vc_ultipay_save">
				<input type="hidden" name="revision" value="<?php echo esc_attr( (string) (int) $raw['revision'] ); ?>">
				<?php wp_nonce_field( 'vc_ultipay_save' ); ?>
				<table class="form-table" role="presentation">
					<tr><th scope="row"><label for="vcu-title">买家看到的付款名称</label></th>
						<td><input id="vcu-title" name="title" type="text" class="regular-text" maxlength="120" value="<?php echo esc_attr( (string) $raw['title'] ); ?>"></td></tr>
					<tr><th scope="row"><label for="vcu-description">付款说明</label></th>
						<td><textarea id="vcu-description" name="description" rows="2" class="large-text" maxlength="1000"><?php echo esc_textarea( (string) $raw['description'] ); ?></textarea></td></tr>
					<tr><th scope="row"><label for="vcu-gateway">网关地址</label></th>
						<td><input id="vcu-gateway" name="gateway" type="text" class="regular-text" maxlength="255" placeholder="https://api-ckt.ultipay365.com" value="<?php echo esc_attr( (string) $raw['gateway'] ); ?>">
						<p class="description"><strong>接口地址，不是门户地址。</strong>门户是 ckt.ultipay365.com，接口在 api-ckt.ultipay365.com。这个域名还要加进总后台 wp-config 的 WP_ACCESSIBLE_HOSTS，否则请求发不出去。</p></td></tr>
					<tr><th scope="row"><label for="vcu-merchant">商户号</label></th>
						<td><input id="vcu-merchant" name="merchant_id" type="text" class="regular-text" maxlength="128" placeholder="MCH-…" value="<?php echo esc_attr( (string) $raw['merchant_id'] ); ?>"></td></tr>
					<tr><th scope="row"><label for="vcu-hosts">可信收银台域名</label></th>
						<td><textarea id="vcu-hosts" name="payment_hosts" rows="3" class="large-text" maxlength="8192"><?php echo esc_textarea( $hosts ); ?></textarea>
						<p class="description">每行一个精确域名，不支持通配符；网关域名自动纳入。实测收银台在 <code>link.reevol.com</code>，这一条必须加上，否则建单成功但付款会话会被判为未确认。</p></td></tr>
					<tr><th scope="row"><label for="vcu-key">平台公钥（验回调签名）</label></th>
						<td><textarea id="vcu-key" name="platform_key" rows="2" class="large-text" maxlength="4096" placeholder="ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAA…"><?php echo esc_textarea( (string) $raw['platform_key'] ); ?></textarea>
						<p class="description">从收单方门户「我的商户 → Ed25519 签名」复制单行 ssh-ed25519，或粘贴 PEM。这是公钥，不是密钥。<strong>留空表示回调按明文 JSON 接收。</strong>只有在收单方那边已经保存了商户公钥、回调确实变成 {data, sign} 之后再填这里——顺序反了会收不到回调。</td></tr>
					<tr><th scope="row">支付回调地址</th>
						<td><?php if ( '' !== $notify ) : ?>
							<input type="text" class="large-text code" readonly onclick="this.select()" value="<?php echo esc_attr( $notify ); ?>">
							<p class="description">把这整条地址（含 <code>t=</code> 参数）填进收单方后台的「支付回调」。地址里的 token 是来源凭证，不要外发、不要去掉参数。</p>
							<label><input type="checkbox" name="notify_token_reset" value="yes"> 重新生成 token（旧地址立即失效，必须同步更新收单方后台）</label>
						<?php else : ?><p class="description">保存后自动生成。</p><?php endif; ?></td></tr>
					<tr><th scope="row">收款</th>
						<td><label><input type="checkbox" name="enabled" value="yes" <?php checked( Settings::flag( $raw['enabled'] ) ); ?>> 开启 Ultipay 收款</label>
							<p class="description">新建时默认关闭。核对参数、选好店铺、关掉「测试商户」之后再开。</p>
							<label><input type="checkbox" name="test_mode" value="yes" <?php checked( Settings::flag( $raw['test_mode'] ) ); ?>> 测试商户</label>
							<p class="description">只在使用收单方提供的测试商户时勾选。这个开关不会切换收单方环境、也不会模拟付款；正式环境不能开着它收款。</p>
							<label><input type="checkbox" name="embed" value="yes" <?php checked( Settings::flag( $raw['embed'] ) ); ?>> 收银台嵌在本站付款页里（不跳站）</label>
							<p class="description">开着：顾客留在本店域名的付款页上，收银台在页面里的框内；付款成功后本站自动跳到收款成功页，并且订单上会记一条「顾客已经打开收银台」。<strong>关掉：</strong>退回原来的直接跳到收单方页面。改完 60 秒内生效，不用发版。</p></td></tr>
					<tr><th scope="row">授权店铺</th>
						<td><label><input type="checkbox" name="all_sites" value="yes" <?php checked( Settings::flag( $raw['all_sites'] ) ); ?>> 全部已接入店铺</label>
							<p class="description">只在主站跑的时候，<strong>不要</strong>勾这个，下面单独选。</p>
							<?php foreach ( $sites as $site ) : ?>
								<label style="display:block"><input type="checkbox" name="sites[]" value="<?php echo esc_attr( (string) $site['id'] ); ?>" <?php checked( in_array( (int) $site['id'], $authorized, true ) ); ?>>
								<?php echo esc_html( ( '' !== (string) $site['name'] ? $site['name'] : '店铺 #' . $site['id'] ) . ' — ' . \PeptideHq\Site_Urls::public_url( $site ) ); ?></label>
							<?php endforeach; ?>
							<?php if ( ! $sites ) : ?><p class="description">暂无已接入店铺。</p><?php endif; ?></td></tr>
				</table>
				<?php submit_button( '保存配置' ); ?>
			</form>

			<h2>交易记录</h2>
			<p class="description">收单方确认和店铺回写分别记录。回写失败会保留记录重试，不会重新扣款。金额按创建付款时的订单金额，实际结算以收单方账单为准。
				已确认
				<?php if ( ! $summary['currencies'] ) : ?><strong>暂无</strong><?php endif; ?>
				<?php foreach ( $summary['currencies'] as $row ) : ?>
					<strong><?php echo esc_html( (string) $row['currency'] . ' ' . (string) $row['amount'] ); ?></strong>（<?php echo esc_html( (string) (int) $row['count'] ); ?> 笔）
				<?php endforeach; ?>
				· 待回写 <strong><?php echo esc_html( (string) $summary['pending'] ); ?></strong>
				· 需核对 <strong><?php echo esc_html( (string) $summary['review'] ); ?></strong>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-bottom:12px">
				<input type="hidden" name="action" value="vc_ultipay_retry"><?php wp_nonce_field( 'vc_ultipay_retry' ); ?>
				<button type="submit" class="button">重试待回写结果</button>
			</form>
			<table class="widefat striped">
				<thead><tr><th>店铺 / 订单</th><th>商户订单号</th><th>金额</th><th>建单</th><th>收单方结果</th><th>店铺回写</th><th>时间（UTC）</th><th></th></tr></thead>
				<tbody>
				<?php if ( ! $ledger ) : ?><tr><td colspan="8">还没有付款记录。配置好并授权店铺后，新的付款会出现在这里。</td></tr><?php endif; ?>
				<?php foreach ( $ledger as $row ) : ?>
					<tr>
						<td>#<?php echo esc_html( (string) (int) $row['site_id'] . ' / ' . (int) $row['order_id'] ); ?></td>
						<td><code><?php echo esc_html( (string) $row['ref'] ); ?></code></td>
						<td><?php echo esc_html( (string) $row['currency'] . ' ' . (string) $row['amount'] ); ?></td>
						<td><?php echo esc_html( self::states()[ (string) $row['state'] ] ?? (string) $row['state'] ); ?>
							<?php if ( '' !== (string) $row['note'] ) : ?><br><span class="description"><?php echo esc_html( (string) $row['note'] ); ?></span><?php endif; ?></td>
						<td><?php echo esc_html( '' !== (string) $row['event_status'] ? (string) $row['event_status'] : '—' ); ?></td>
						<td><?php echo esc_html( self::dispositions()[ (string) $row['disposition'] ] ?? ( '' !== (string) $row['delivery_state'] ? (string) $row['delivery_state'] : '—' ) ); ?></td>
						<td><?php echo esc_html( gmdate( 'm-d H:i', (int) $row['updated_at'] ) ); ?></td>
						<td><a href="<?php echo esc_url( self::url( array( 'ref' => (string) $row['ref'] ) ) ); ?>">往来记录</a></td>
					</tr>
					<?php if ( $detail === (string) $row['ref'] ) : ?>
						<tr><td colspan="8">
							<?php $logs = Hub_Store::logs( $detail ); ?>
							<?php if ( ! $logs ) : ?><p>这笔付款还没有往来记录。</p><?php endif; ?>
							<?php foreach ( $logs as $log ) : ?>
								<p style="margin:2px 0"><code><?php echo esc_html( gmdate( 'm-d H:i:s', (int) $log['created_at'] ) ); ?></code>
								<strong><?php echo esc_html( (string) $log['kind'] ); ?></strong>
								<?php echo esc_html( (string) $log['result'] ); ?>
								<span class="description"><?php echo esc_html( (string) $log['body'] ); ?></span></p>
							<?php endforeach; ?>
						</td></tr>
					<?php endif; ?>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	private static function states(): array {
		return array( 'creating' => '正在创建', 'created' => '已生成收银台', 'unknown' => '创建结果待核对', 'failed' => '创建失败' );
	}

	private static function dispositions(): array {
		return array( 'paid' => '已标记已付款', 'review' => '需人工核对', '' => '—' );
	}
}
