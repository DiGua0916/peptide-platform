<?php
/** Management-only payment configuration and tenant-bound accounting view. */
namespace VialCove\Panapay;

defined( 'ABSPATH' ) || exit;

final class Hub_Page {

	public const SLUG = 'pchq-payments';
	private const CAP = 'manage_options';

	public static function register_hooks(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ), 20 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
		add_action( 'admin_post_pc_panapay_hub_save', array( self::class, 'save' ) );
		add_action( 'admin_post_pc_panapay_hub_account_action', array( self::class, 'account_action' ) );
		add_action( 'admin_post_pc_panapay_hub_retry', array( self::class, 'retry' ) );
	}

	public static function menu(): void {
		add_submenu_page( 'pchq', '支付中心', '支付中心', self::CAP, self::SLUG, array( self::class, 'render' ) );
	}

	public static function assets( string $hook ): void {
		if ( ! str_contains( $hook, self::SLUG ) ) { return; }
		$file = PEPTIDE_PANAPAY_DIR . '/assets/hub.css';
		wp_enqueue_style( 'pc-panapay-hub', plugins_url( 'assets/hub.css', PEPTIDE_PANAPAY_FILE ), array(), PEPTIDE_PANAPAY_VERSION . '.' . (int) filemtime( $file ) );
		$script = PEPTIDE_PANAPAY_DIR . '/assets/hub.js';
		wp_enqueue_script( 'pc-panapay-hub', plugins_url( 'assets/hub.js', PEPTIDE_PANAPAY_FILE ), array(), PEPTIDE_PANAPAY_VERSION . '.' . (int) filemtime( $script ), true );
	}

	public static function save(): void {
		self::authorize( 'pc_panapay_hub_save' );
		$failed = false;
		$id = isset( $_POST['account_id'] ) && is_string( $_POST['account_id'] ) ? wp_unslash( $_POST['account_id'] ) : '';
		try {
			$input = wp_unslash( $_POST );
			$input['sites'] = $input['sites'] ?? array();
			$id = Hub_Accounts::save( $input );
			self::flash( 'success', '付款方式已保存。授权店铺会自动获取最新配置，商户资料仅保存在总后台。' );
		} catch ( \InvalidArgumentException $error ) {
			$failed = true;
			self::flash( 'error', self::validation_message( $error->getMessage() ) );
		} catch ( \RuntimeException $error ) {
			$failed = true;
			self::flash( 'error', self::validation_message( $error->getMessage() ) );
		} catch ( \Throwable $error ) {
			$failed = true;
			self::flash( 'error', '支付设置未保存。请核对网关地址、收银台域名和服务器配置后重试。' );
		}
		wp_safe_redirect( self::url( $failed ? array( 'edit_account' => $id, 'account_error' => '1' ) : array() ) );
		exit;
	}

	public static function account_action(): void {
		self::authorize( 'pc_panapay_hub_account_action' );
		try {
			$id = isset( $_POST['account_id'] ) && is_string( $_POST['account_id'] ) ? wp_unslash( $_POST['account_id'] ) : '';
			$revision = $_POST['revision'] ?? null;
			if ( ! is_string( $revision ) || ! preg_match( '/\A(?:0|[1-9][0-9]{0,14})\z/', $revision ) ) { throw new \InvalidArgumentException( 'Payment settings changed. Reload before saving again.' ); }
			$operation = $_POST['operation'] ?? '';
			if ( 'archive' === $operation ) { Hub_Accounts::archive( $id, (int) $revision ); }
			elseif ( 'restore' === $operation ) { Hub_Accounts::restore( $id, (int) $revision ); }
			elseif ( 'delete' === $operation ) { Hub_Accounts::delete_archived( $id, (int) $revision ); }
			elseif ( 'restore_deleted' === $operation ) { Hub_Accounts::restore_deleted( $id, (int) $revision ); }
			elseif ( 'purge' === $operation ) { Hub_Accounts::purge_deleted( $id, (int) $revision ); }
			elseif ( 'enable' === $operation || 'disable' === $operation ) { Hub_Accounts::toggle( $id, 'enable' === $operation, (int) $revision ); }
			else { throw new \InvalidArgumentException( 'Payment settings are invalid.' ); }
			$messages = array( 'archive' => '付款方式已归档并停止新支付。在途记录和结果回写继续保留。', 'restore' => '付款方式已恢复，原参数已保留，目前保持关闭。核对后可单独开启。', 'delete' => '付款方式已删除，可在“已删除”列表恢复。历史订单和在途付款记录已保留。', 'restore_deleted' => '付款方式已恢复到归档列表，目前保持关闭。', 'purge' => '付款方式已彻底删除，参数和密钥已清除，不能再恢复。交易记录里仍显示它的名称，在途付款的结果照常处理。' );
			self::flash( 'success', $messages[ $operation ] ?? '收款状态已更新，授权店铺会自动获取。' );
		} catch ( \Throwable $error ) {
			self::flash( 'error', self::validation_message( $error->getMessage() ) );
		}
		wp_safe_redirect( self::url() );
		exit;
	}

	public static function retry(): void {
		self::authorize( 'pc_panapay_hub_retry' );
		try {
			$count = Hub::retry_pending( 10 );
			self::flash( 'success', sprintf( '已尝试回写 %d 条待处理结果，请查看下方店铺回写状态。', max( 0, (int) $count ) ) );
		} catch ( \Throwable $error ) {
			self::flash( 'error', '本次回写未完成。原付款记录仍保留，可稍后重试。' );
		}
		wp_safe_redirect( self::url() );
		exit;
	}

	private static function authorize( string $action ): void {
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! current_user_can( self::CAP ) ) {
			wp_die( '你没有操作支付中心的权限。', 403 );
		}
		check_admin_referer( $action );
	}

	private static function validation_message( string $message ): string {
		$messages = array(
			'Enter the payment method name.' => '请填写买家看到的付款方式名称。',
			'Payment account is not archived.' => '这个付款方式未归档，请刷新列表后重试。',
			'Only archived payment accounts can be deleted.' => '请先归档这个付款方式，再删除。',
			'Payment account is deleted.' => '这个付款方式已删除，请先在“已删除”列表恢复。',
			'Payment account is not deleted.' => '这个付款方式不在已删除列表，请刷新后重试。',
			'The original payment account cannot be removed.' => '最早的这个付款方式是系统默认通道，不能彻底删除，可以保留在已删除列表。',
			'Complete the gateway, merchant and signing settings before enabling payment.' => '开启收款前，请补齐网关地址、商户号和签名密钥。',
			'Select at least one store before enabling payment.' => '开启收款前，请至少授权一个店铺。',
			'Test payments cannot be enabled in production.' => '正式环境不能启用测试收款，请核对支付方账户和测试模式。',
			'Use HTTPS on the management site before enabling live payment.' => '开启正式收款前，请为管理后台配置 HTTPS。',
			'Store authorization changed. Reload and select the stores again.' => '店铺列表已变化，请重新选择并保存。',
			'Payment display text is invalid.' => '账号名称、付款名称或说明过长，请缩短后重新保存。',
			'Payment icons are invalid.' => '支付图标无效，请从页面提供的六种图标中选择。',
			'Payment display mode is invalid.' => '请重新选择收银台打开方式。',
			'Payment iframe height is invalid.' => '请填写 320 至 1600 之间的整数作为支付窗口高度。',
			'Payment display icons are invalid.' => '支付图标无效，请从页面提供的六种图标中选择。',
			'Payment frame height must be an integer from 320 to 1600.' => '请填写 320 至 1600 之间的整数作为支付窗口高度。',
			'Payment settings changed. Reload before saving again.' => '其他窗口已更新付款方式。本次没有覆盖修改，请刷新后重新编辑。',
			'Payment account was not found.' => '找不到这个付款方式，请刷新列表后重新选择。',
			'Archived payment accounts cannot be edited.' => '这个付款方式已归档，请添加新的付款方式。',
			'The payment account limit has been reached.' => '最多保留 20 个付款方式，包括归档及已删除记录。可恢复已有方式，或联系管理员处理容量。',
			'Payment protocol is invalid.' => '只支持已提供文档的接入协议，请重新选择。',
			'Payment protocol cannot be changed.' => '已有付款方式不能改接入协议。请新增一个付款方式，核对无误后再把旧的归档。',
			'Complete the gateway, merchant and callback settings before enabling payment.' => '开启收款前，请补齐网关地址和商户号；回调地址的 token 会在保存时自动生成。',
			'Payment platform public key is invalid.' => '平台公钥读不出来。请从收单方门户复制单行 ssh-ed25519，或粘贴完整 PEM；这里填公钥，不要填密钥。',
			'Panapay gateway must be a public HTTPS origin.' => '网关须填写可公开访问的 HTTPS 地址，不包含路径或查询参数。',
			'Payment host trust must contain no more than 32 unique hosts including the gateway.' => '可信收银台域名与网关域名合计最多 32 个，请减少额外域名后重试。',
			'Payment settings were not saved.' => '付款方式未保存，请稍后重试。',
			'payment_database_unavailable' => '支付配置数据库暂时不可用，请稍后重试。',
		);
		return $messages[ $message ] ?? '设置内容有误，未保存。请核对字段长度、店铺选择和支付方配置。';
	}

	private static function flash( string $type, string $message ): void {
		set_transient( 'pc_panapay_hub_notice_' . get_current_user_id(), array( 'type' => $type, 'message' => $message ), 120 );
	}

	private static function notices(): ?array {
		$key = 'pc_panapay_hub_notice_' . get_current_user_id();
		$value = get_transient( $key );
		delete_transient( $key );
		if ( ! is_array( $value ) || ! is_string( $value['message'] ?? null ) ) { return null; }
		$type = 'success' === ( $value['type'] ?? '' ) ? 'success' : 'error';
		echo '<div class="notice notice-' . esc_attr( $type ) . '"><p>' . esc_html( $value['message'] ) . '</p></div>';
		return array( 'type' => $type, 'message' => $value['message'] );
	}

	public static function render(): void {
		if ( ! current_user_can( self::CAP ) ) { return; }
		$sites = \PeptideHq\Sites::all();
		$site_id = isset( $_GET['site_id'] ) && is_scalar( $_GET['site_id'] ) ? absint( $_GET['site_id'] ) : 0;
		$state = isset( $_GET['state'] ) && is_string( $_GET['state'] ) ? sanitize_key( wp_unslash( $_GET['state'] ) ) : '';
		if ( ! isset( self::states()[ $state ] ) ) { $state = ''; }
		$page = isset( $_GET['paged'] ) && is_scalar( $_GET['paged'] ) ? max( 1, min( 100000, absint( $_GET['paged'] ) ) ) : 1;
		$accounts = array(); $settings_error = false; $ledger = null; $summary = null;
		try { $accounts = Hub_Accounts::all(); } catch ( \Throwable $error ) { $settings_error = true; }
		try {
			if ( is_callable( array( Hub_Store::class, 'attempts' ) ) && Hub_Store::installed() ) {
				$ledger = self::grouped( Hub_Store::attempts( self::filters( $site_id, $state ), 0 ), $page );
				$summary = Hub_Store::summary( $site_id );
			}
		} catch ( \Throwable $error ) { $ledger = null; $summary = null; }
		$active_count = count( array_filter( $accounts, static function ( array $row ): bool { return self::is_on( $row['enabled'] ?? 'no' ) && ! self::is_on( $row['archived'] ?? 'no' ) && ! self::is_on( $row['deleted'] ?? 'no' ); } ) );
		?>
		<div class="wrap pchq pc-pay-hub">
			<div class="pc-pay-heading"><div><h1>支付中心</h1><p class="pc-pay-muted">统一收款，按店铺记录订单和金额。</p></div><span class="pc-pay-state"><?php echo esc_html( '已开启 ' . $active_count . ' 个付款方式' ); ?></span></div>
			<?php $notice = self::notices(); ?>
			<nav class="pc-pay-jump" aria-label="支付中心分区"><a href="#pc-pay-settings">付款方式</a><a href="#pc-pay-ledger">交易记录</a></nav>
			<section id="pc-pay-settings" class="pc-pay-section pc-pay-onboarding" aria-labelledby="pc-pay-settings-title">
				<h2 id="pc-pay-settings-title">付款方式</h2>
				<?php if ( $settings_error ) : ?><p role="alert">无法读取已保存的支付设置。请检查服务器配置，不要重复填写密钥。</p><?php else : ?><?php self::render_settings( $accounts, $sites, $notice ); ?><?php endif; ?>
			</section>
			<section id="pc-pay-ledger" class="pc-pay-section" aria-labelledby="pc-pay-ledger-title">
				<div class="pc-pay-section-head"><h2 id="pc-pay-ledger-title">交易记录</h2><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="pc_panapay_hub_retry"><?php wp_nonce_field( 'pc_panapay_hub_retry' ); ?><button type="submit" class="button" <?php disabled( null === $ledger ); ?>>重试待回写结果</button></form></div>
				<p class="pc-pay-muted">支付方确认与店铺订单更新分别记录。回写失败会保留记录重试，不会重新扣款。</p>
				<?php if ( is_array( $summary ) ) { self::render_summary( $summary ); } ?>
				<form method="get" class="pc-pay-filters"><input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>"><label>店铺<select name="site_id"><option value="0">全部店铺</option><?php foreach ( $sites as $site ) : ?><option value="<?php echo esc_attr( (string) $site['id'] ); ?>" <?php selected( $site_id, $site['id'] ); ?>><?php echo esc_html( $site['name'] ); ?></option><?php endforeach; ?><?php if ( $site_id && ! isset( $sites[ $site_id ] ) ) : ?><option value="<?php echo esc_attr( (string) $site_id ); ?>" selected>已移除店铺 #<?php echo esc_html( (string) $site_id ); ?></option><?php endif; ?></select></label><label>支付状态<select name="state"><option value="">全部状态</option><?php foreach ( self::states() as $key => $label ) : ?><option value="<?php echo esc_attr( $key ); ?>" <?php selected( $state, $key ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?></select></label><button type="submit" class="button">筛选</button></form>
				<?php if ( null === $ledger ) : ?><div class="pc-pay-empty" role="status"><h3>暂时无法读取交易记录</h3><p>请刷新页面；若仍不可用，请检查支付插件是否已完成数据库升级。</p><a class="button" href="<?php echo esc_url( self::url() ); ?>">刷新记录</a></div><?php elseif ( empty( $ledger['groups'] ) ) : ?><div class="pc-pay-empty"><h3><?php echo esc_html( $site_id || $state ? '没有符合条件的交易' : '还没有付款记录' ); ?></h3><p><?php echo esc_html( $site_id || $state ? '调整店铺或支付状态后重新筛选。' : '在支付设置中配置收款并授权店铺后，新支付会记录在这里。' ); ?></p></div><?php else : ?>
					<div class="pc-pay-table-scroll" role="region" aria-label="按店铺划分的支付记录" tabindex="0"><table class="widefat pc-pay-table"><thead><tr><th scope="col">店铺 / 订单</th><th scope="col">付款方式</th><th scope="col">支付引用</th><th scope="col" class="pc-pay-number">金额</th><th scope="col">支付方确认</th><th scope="col">店铺回写</th><th scope="col">更新时间（北京）</th></tr></thead><tbody><?php self::$with_details = Hub_Details::refs_with_details( array_column( array_merge( ...array_column( $ledger['groups'], 'rows' ) ), 'ref' ) ); foreach ( $ledger['groups'] as $group ) { self::render_group( $group, $sites, $accounts ); } ?></tbody></table></div>
					<?php self::pagination( $ledger, $page, $site_id, $state ); ?>
				<?php endif; ?>
			</section>
		</div>
		<?php
	}

	private static function render_summary( array $summary ): void {
		$currencies = is_array( $summary['currencies'] ?? null ) ? $summary['currencies'] : array();
		echo '<div class="pc-pay-summary"><div><strong>支付方已确认</strong>';
		if ( ! $currencies ) { echo '<span class="pc-pay-muted">暂无已确认金额</span>'; }
		foreach ( $currencies as $currency ) {
			if ( ! is_array( $currency ) ) { continue; }
			echo '<span class="pc-pay-amount">' . esc_html( (string) ( $currency['currency'] ?? '' ) ) . ' ' . esc_html( (string) ( $currency['confirmed_amount'] ?? '0' ) ) . '<small>' . esc_html( (string) (int) ( $currency['confirmed_count'] ?? 0 ) ) . ' 笔</small></span>';
		}
		echo '</div><p>待回写 <strong>' . esc_html( (string) (int) ( $summary['pending_count'] ?? 0 ) ) . '</strong><span>需核对 <strong>' . esc_html( (string) (int) ( $summary['review_count'] ?? 0 ) ) . '</strong></span></p></div><p class="pc-pay-muted">金额按创建支付时的订单汇总，实际结算以支付方账单为准。</p>';
	}

	/** @var array<string,bool> 有支付方返回记录的付款 */
	private static array $with_details = array();

	/**
	 * 店主 2026-11-12：同一个客户（按客户编号，见 \PeptideHq\Customers）的多次付款合并成一行，点开看每一次。
	 * 没有客户编号的记录各自一行。分页按合并后的行数。
	 */
	private static function grouped( array $ledger, int $page ): array {
		$rows   = is_array( $ledger['rows'] ?? null ) ? $ledger['rows'] : array();
		$links  = class_exists( '\PeptideHq\Customers' ) ? \PeptideHq\Customers::for_orders( array_map( static fn( array $r ): array => array( (int) $r['site_id'], (int) $r['order_id'] ), $rows ) ) : array();
		$groups = array();
		foreach ( $rows as $row ) {
			$link = $links[ (int) $row['site_id'] . ':' . (int) $row['order_id'] ] ?? null;
			$key  = $link ? 'c:' . $link['customer_id'] : 'r:' . $row['ref'];
			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = array( 'key' => substr( md5( $key ), 0, 12 ), 'link' => $link, 'rows' => array(), 'ok' => 0, 'fail' => 0 );
			}
			$groups[ $key ]['rows'][] = $row;
			if ( 'SUCCEEDED' === ( $row['event_status'] ?? '' ) ) { ++$groups[ $key ]['ok']; }
			elseif ( 'FAILED' === ( $row['event_status'] ?? '' ) || in_array( $row['state'] ?? '', array( 'failed', 'unknown' ), true ) ) { ++$groups[ $key ]['fail']; }
			if ( $link && '' === $groups[ $key ]['link']['email_mask'] && '' !== $link['email_mask'] ) { $groups[ $key ]['link']['email_mask'] = $link['email_mask']; }
		}
		$groups = array_values( $groups );
		return array( 'groups' => array_slice( $groups, ( max( 1, $page ) - 1 ) * 20, 20 ), 'total' => count( $groups ), 'per_page' => 20 );
	}

	private static function render_group( array $group, array $sites, array $accounts ): void {
		$rows  = $group['rows'];
		$count = count( $rows );
		$head  = array_shift( $rows );
		self::render_row( $head, $sites, $accounts, $group, $count );
		foreach ( $rows as $row ) {
			self::render_row( $row, $sites, $accounts, $group, 0 );
		}
	}

	private static function customer_cell( array $group, int $count ): string {
		$link = $group['link'] ?? null;
		if ( ! $link ) { return ''; }
		$html = '<span class="pc-pay-cust"><b>' . esc_html( $link['customer_id'] ) . '</b>' . ( '' !== $link['email_mask'] ? ' · ' . esc_html( $link['email_mask'] ) : '' ) . '</span>';
		if ( $count > 1 ) {
			$sum   = '共 ' . $count . ' 次付款';
			$parts = array();
			if ( $group['ok'] ) { $parts[] = '成功 ' . $group['ok']; }
			if ( $group['fail'] ) { $parts[] = '失败 ' . $group['fail']; }
			if ( $parts ) { $sum .= ' · ' . implode( ' · ', $parts ); }
			$html .= '<button type="button" class="pc-pay-group-toggle" aria-expanded="false" data-pc-pay-group="' . esc_attr( $group['key'] ) . '">' . esc_html( $sum ) . '<i aria-hidden="true"></i></button>';
		}
		return $html;
	}

	private static function render_row( array $row, array $sites, array $accounts, array $group = array(), int $count = 1 ): void {
		$id = (int) ( $row['site_id'] ?? 0 );
		$name = isset( $sites[ $id ] ) ? $sites[ $id ]['name'] : '已移除店铺 #' . $id;
		$account_id = (string) ( $row['account_id'] ?? 'default' );
		if ( isset( $accounts[ $account_id ] ) && self::is_on( $accounts[ $account_id ]['purged'] ?? 'no' ) ) { unset( $accounts[ $account_id ] ); }
		$account_label = (string) ( $accounts[ $account_id ]['account_name'] ?? '' );
		if ( '' === $account_label ) { $account_label = (string) ( $accounts[ $account_id ]['title'] ?? '' ); }
		if ( '' === $account_label && ! isset( $accounts[ $account_id ] ) ) { $gone = Hub_Accounts::purged_label( $account_id ); $account_label = '' !== $gone ? $gone . '（已彻底删除）' : ''; }
		if ( '' === $account_label ) { $account_label = 'default' === $account_id ? '原收款账号' : $account_id; }
		$provider = self::states()[ $row['state'] ?? '' ] ?? '状态待核对';
		if ( 'SUCCEEDED' === ( $row['event_status'] ?? '' ) ) { $provider = '已确认付款'; }
		if ( 'FAILED' === ( $row['event_status'] ?? '' ) ) { $provider = '已确认失败'; }
		$delivery = array( 'pending' => '等待回写', 'delivered' => '已回写', 'review' => '需要核对', 'blocked' => '连接待核对', '' => '尚无付款结果' )[ $row['delivery_state'] ?? '' ] ?? '状态待核对';
		$disposition = array( 'paid' => '订单已付款', 'failed' => '订单未付款', 'review' => '订单需核对' )[ $row['disposition'] ?? '' ] ?? '';
		$sub = $group && 0 === $count;
		echo '<tr' . ( $sub ? ' class="pc-pay-sub" data-pc-pay-member="' . esc_attr( $group['key'] ) . '" hidden' : '' ) . '><td data-label="店铺 / 订单"><strong>' . esc_html( $name ) . '</strong><span>订单 #' . esc_html( (string) (int) ( $row['order_id'] ?? 0 ) ) . '</span>' . ( $sub ? '' : self::customer_cell( $group, $count ) ) . '</td><td data-label="付款方式">' . esc_html( $account_label ) . '</td><td data-label="支付引用" class="pc-pay-reference">' . esc_html( (string) ( $row['ref'] ?? '' ) ) . '</td><td data-label="金额" class="pc-pay-number">' . esc_html( (string) ( $row['currency'] ?? '' ) ) . ' ' . esc_html( (string) ( $row['amount'] ?? '' ) ) . '</td><td data-label="支付方确认">' . self::provider_cell( $row, $provider ) . '</td><td data-label="店铺回写">' . esc_html( $delivery );
		if ( '' !== $disposition ) { echo '<span>' . esc_html( $disposition ) . '</span>'; }
		echo '</td><td data-label="更新时间">' . esc_html( ! empty( $row['updated_at'] ) ? wp_date( 'Y-m-d H:i', (int) $row['updated_at'], new \DateTimeZone( 'Asia/Shanghai' ) ) : '—' ) . '</td></tr>';
		self::render_details( (string) ( $row['ref'] ?? '' ) );
	}

	/** 有支付方返回记录时，状态可点开查看返回参数；失败的标红。 */
	private static function provider_cell( array $row, string $provider ): string {
		$ref = (string) ( $row['ref'] ?? '' );
		$failed = 'FAILED' === ( $row['event_status'] ?? '' ) || in_array( $row['state'] ?? '', array( 'failed', 'unknown' ), true );
		if ( empty( self::$with_details[ $ref ] ) ) { return '<span class="' . ( $failed ? 'pc-pay-status-failed' : '' ) . '">' . esc_html( $provider ) . '</span>'; }
		return '<button type="button" class="pc-pay-detail-toggle' . ( $failed ? ' is-failed' : '' ) . '" aria-expanded="false" aria-controls="pc-pay-detail-' . esc_attr( $ref ) . '" data-pc-pay-detail>' . esc_html( $provider ) . '<span aria-hidden="true">查看返回</span></button>';
	}

	private static function render_details( string $ref ): void {
		if ( empty( self::$with_details[ $ref ] ) ) { return; }
		$kinds = array( 'create' => '创建付款时支付方的返回', 'notify' => '支付方发来的付款结果通知', 'return' => '顾客跳回时带的参数' );
		echo '<tr class="pc-pay-detail-row" id="pc-pay-detail-' . esc_attr( $ref ) . '" hidden><td colspan="7"><div class="pc-pay-detail">';
		foreach ( Hub_Details::for_ref( $ref ) as $item ) {
			echo '<section><header><strong>' . esc_html( $kinds[ $item['kind'] ] ?? $item['kind'] ) . '</strong>';
			if ( '' !== $item['status'] ) { echo '<span class="pc-pay-state">' . esc_html( $item['status'] ) . '</span>'; }
			echo '<time>' . esc_html( wp_date( 'Y-m-d H:i:s', $item['at'], new \DateTimeZone( 'Asia/Shanghai' ) ) ) . '</time></header>';
			if ( ! $item['params'] ) { echo '<p class="pc-pay-muted">没有返回内容。</p></section>'; continue; }
			echo '<dl>';
			foreach ( $item['params'] as $key => $value ) { echo '<dt>' . esc_html( (string) $key ) . '</dt><dd>' . esc_html( is_scalar( $value ) ? (string) $value : (string) wp_json_encode( $value ) ) . '</dd>'; }
			echo '</dl></section>';
		}
		echo '<p class="pc-pay-muted">签名、密钥、口令等字段已打码。以上为支付方原样返回的内容，最多保留最近 20 条。</p></div></td></tr>';
	}

	private static function pagination( array $ledger, int $page, int $site_id, string $state ): void {
		$total = max( 0, (int) ( $ledger['total'] ?? 0 ) ); $size = max( 1, (int) ( $ledger['per_page'] ?? 20 ) ); $last = max( 1, (int) ceil( $total / $size ) );
		echo '<nav class="pc-pay-pagination" aria-label="交易记录分页"><span>共 ' . esc_html( (string) $total ) . ' 条 · 第 ' . esc_html( (string) $page ) . ' / ' . esc_html( (string) $last ) . ' 页</span><div>';
		foreach ( array( -1 => '上一页', 1 => '下一页' ) as $step => $label ) {
			$next = $page + $step;
			if ( $next < 1 || $next > $last ) { echo '<span class="button disabled" aria-disabled="true">' . esc_html( $label ) . '</span>'; }
			else { echo '<a class="button" href="' . esc_url( self::url( array( 'site_id' => $site_id, 'state' => $state, 'paged' => $next ) ) ) . '">' . esc_html( $label ) . '</a>'; }
		}
		echo '</div></nav>';
	}

	private static function render_settings( array $accounts, array $sites, ?array $notice = null ): void {
		$revision = $accounts ? (int) reset( $accounts )['revision'] : 0;
		$accounts = array_filter( $accounts, static fn( array $account ): bool => ! self::is_on( $account['purged'] ?? 'no' ) );
		$show_deleted = isset( $_GET['deleted'] ) && '1' === $_GET['deleted'];
		$deleted_count = count( array_filter( $accounts, static fn( array $account ): bool => self::is_on( $account['deleted'] ?? 'no' ) ) );
		$visible_accounts = array_filter( $accounts, static fn( array $account ): bool => self::is_on( $account['deleted'] ?? 'no' ) === $show_deleted );
		$editing = isset( $_GET['edit_account'] ) && is_string( $_GET['edit_account'] ) ? wp_unslash( $_GET['edit_account'] ) : '';
		$edit_valid = '' !== $editing && isset( $accounts[ $editing ] ) && ! self::is_on( $accounts[ $editing ]['archived'] ?? 'no' ) && ! self::is_on( $accounts[ $editing ]['deleted'] ?? 'no' );
		$raw = $edit_valid ? $accounts[ $editing ] : Hub_Accounts::new_account_defaults();
		$id = $edit_valid ? $editing : '';
		$auto_open = isset( $_GET['new_account'] ) || isset( $_GET['edit_account'] );
		$account_error = isset( $_GET['account_error'] ) && '1' === $_GET['account_error'] && is_array( $notice ) && 'error' === $notice['type'];
		$authorized = is_array( $raw['sites'] ?? null ) ? array_map( 'intval', $raw['sites'] ) : array();
		$hosts = is_array( $raw['payment_hosts'] ) ? implode( "\n", $raw['payment_hosts'] ) : (string) $raw['payment_hosts'];
		$catalog = self::icon_catalog();
		$selected_icons = $raw['payment_icons'];
		$has_secret = ( 'default' === $id && Hub_Settings::server_override( 'PC_PANAPAY_SECRET' ) ) || '' !== $raw['secret'];
		$protocol = Hub_Accounts::protocol( $raw['protocol'] ?? 'panapay' );
		// 协议只在新增时能选：已有付款方式的在途付款和历史记录都按原协议解读。
		$protocol_locked = '' !== $id;
		$protocol_names = array( 'panapay' => '网关协议（createPayment）', 'ultipay' => 'Ultipay 收银台（/api/public/checkouts）' );
		$notify_url = 'ultipay' === $protocol && '' !== (string) ( $raw['notify_token'] ?? '' ) ? Ultipay_Notify::url( (string) $raw['notify_token'] ) : '';
		// 编辑已有付款方式时只渲染它自己协议的字段；新增时两套都渲染，由 hub.js 按选择切换
		// （没有 JavaScript 时两套都提交也不会出错：不属于该协议的字段在保存时会被忽略或清空）。
		$show_panapay = ! $protocol_locked || 'panapay' === $protocol;
		$show_ultipay = ! $protocol_locked || 'ultipay' === $protocol;
		?>
		<div class="pc-pay-method-heading"><p class="pc-pay-muted">添加支付方提供的收款参数，保存后自动同步至授权店铺。每种付款方式单独记录。</p>
			<div class="pc-pay-method-actions"><a class="button" href="<?php echo esc_url( self::url() ); ?>"<?php echo ! $show_deleted ? ' aria-current="page"' : ''; ?>>付款方式（<?php echo (int) ( count( $accounts ) - $deleted_count ); ?>）</a><a class="button" href="<?php echo esc_url( self::url( array( 'deleted' => '1' ) ) ); ?>"<?php echo $show_deleted ? ' aria-current="page"' : ''; ?>>已删除（<?php echo (int) $deleted_count; ?>）</a>
			<?php if ( count( $accounts ) < 20 ) : ?><a class="button button-primary" href="<?php echo esc_url( self::url( array( 'new_account' => '1' ) ) ); ?>" <?php echo '' === $id ? 'data-pc-pay-open' : ''; ?>>添加付款方式</a><?php else : ?><span class="pc-pay-muted">已达 20 个付款方式上限（含归档及已删除）</span><?php endif; ?></div>
		</div>
		<?php if ( $show_deleted ) : ?><p class="pc-pay-muted">已删除的付款方式不会用于新收款。恢复后仍保持归档和关闭；彻底删除会清除参数和密钥、不能恢复，交易记录仍保留名称。历史订单与在途记录都不受影响。</p><?php endif; ?>
		<div class="pc-pay-accounts" aria-label="已添加的付款方式">
		<?php foreach ( $visible_accounts as $account_id => $account ) :
			$deleted = self::is_on( $account['deleted'] ?? 'no' );
			$archived = self::is_on( $account['archived'] );
			$enabled = self::is_on( $account['enabled'] ) && ! $archived && ! $deleted;
			$label = '' !== $account['account_name'] ? $account['account_name'] : $account['title'];
			?>
			<div class="pc-pay-method-row<?php echo $archived ? ' is-archived' : ''; ?>">
				<div class="pc-pay-account-copy"><div class="pc-pay-account-title"><h3><?php echo esc_html( $label ); ?></h3><span class="pc-pay-state"><?php echo esc_html( $deleted ? '已删除' : ( $archived ? '已归档' : ( $enabled ? '已开启' : '已关闭' ) ) ); ?></span><?php if ( self::is_on( $account['test_mode'] ) ) : ?><span class="pc-pay-state">测试模式</span><?php endif; ?></div>
					<p class="pc-pay-muted"><?php echo esc_html( $account['title'] ); ?> · <?php echo esc_html( self::is_on( $account['all_sites'] ) ? '全部已接入店铺' : '指定 ' . count( $account['sites'] ) . ' 个店铺' ); ?></p>
				</div>
				<?php if ( $deleted ) : ?><div class="pc-pay-method-actions"><span class="pc-pay-muted">恢复后仍为已归档</span><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><?php self::action_fields( $account_id, $revision ); ?><button class="button" type="submit" name="operation" value="restore_deleted">恢复到归档</button></form><details class="pc-pay-purge"><summary class="button button-link-delete">彻底删除</summary><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><?php self::action_fields( $account_id, $revision ); ?><span class="pc-pay-muted">参数和密钥会被清除，不能恢复；交易记录保留名称。</span><button class="button button-primary" type="submit" name="operation" value="purge" aria-label="<?php echo esc_attr( '确认彻底删除付款方式 ' . $label ); ?>">确认彻底删除</button></form></details></div>
				<?php elseif ( ! $archived ) : ?><div class="pc-pay-method-actions"><a class="button" href="<?php echo esc_url( self::url( array( 'edit_account' => $account_id ) ) ); ?>" <?php echo $id === $account_id ? 'data-pc-pay-open' : ''; ?>>编辑</a>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><?php self::action_fields( $account_id, $revision ); ?><button class="button" type="submit" name="operation" value="<?php echo $enabled ? 'disable' : 'enable'; ?>"><?php echo $enabled ? '关闭' : '开启'; ?></button></form>
					<details class="pc-pay-archive"><summary>更多</summary><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><?php self::action_fields( $account_id, $revision ); ?><p>归档后停止新支付，保留历史记录与在途结果。</p><button class="button" type="submit" name="operation" value="archive">归档付款方式</button></form></details>
				</div><?php else : ?><div class="pc-pay-method-actions"><span class="pc-pay-muted">恢复后保持关闭</span><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><?php self::action_fields( $account_id, $revision ); ?><button class="button" type="submit" name="operation" value="restore">恢复</button></form><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><?php self::action_fields( $account_id, $revision ); ?><button class="button" type="submit" name="operation" value="delete" aria-label="<?php echo esc_attr( '删除已归档付款方式 ' . $label ); ?>">删除</button></form></div><?php endif; ?>
			</div>
		<?php endforeach; ?>
		<?php if ( ! $visible_accounts ) : ?><p class="pc-pay-muted"><?php echo $show_deleted ? '暂无已删除的付款方式。' : '暂无付款方式。'; ?></p><?php endif; ?>
		</div>
		<?php if ( '' !== $editing && ! $edit_valid ) : ?><p role="alert">这个付款方式不存在或已归档，请从列表重新选择。</p><?php endif; ?>
		<dialog id="pc-pay-account-dialog" class="pc-pay-account-dialog" <?php echo $auto_open && ( '' === $editing || $edit_valid ) ? 'open' : ''; ?> aria-labelledby="pc-pay-account-title" aria-describedby="pc-pay-account-help" data-pc-pay-account-dialog data-auto-open="<?php echo $auto_open && ( '' === $editing || $edit_valid ) ? '1' : '0'; ?>">
		<form id="pc-pay-config" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="pc-pay-config">
			<input type="hidden" name="action" value="pc_panapay_hub_save"><input type="hidden" name="account_id" value="<?php echo esc_attr( $id ); ?>"><input type="hidden" name="revision" value="<?php echo esc_attr( (string) $revision ); ?>"><?php if ( $protocol_locked ) : ?><input type="hidden" name="protocol" value="<?php echo esc_attr( $protocol ); ?>"><?php endif; ?><?php wp_nonce_field( 'pc_panapay_hub_save' ); ?>
			<header class="pc-pay-dialog-header"><div><h2 id="pc-pay-account-title"><?php echo '' === $id ? '添加付款方式' : '编辑付款方式'; ?></h2><p id="pc-pay-account-help">接入协议：<?php echo esc_html( $protocol_names[ $protocol ] ?? $protocol ); ?><?php echo $protocol_locked ? '（已有付款方式不能改协议）' : ''; ?></p></div><a href="<?php echo esc_url( self::url() ); ?>" class="pc-pay-dialog-close" aria-label="取消编辑并关闭" data-pc-pay-cancel><svg width="20" height="20" viewBox="0 0 20 20" fill="none" aria-hidden="true"><path d="m5 5 10 10M15 5 5 15" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg></a></header>
			<div class="pc-pay-dialog-scroll">
				<?php if ( $account_error ) : ?><p role="alert" class="pc-pay-dialog-error"><?php echo esc_html( $notice['message'] ); ?> 输入没有保存，请核对后重新填写。</p><?php endif; ?>
				<fieldset class="pc-pay-account-fields"><legend>付款资料</legend><div class="pc-pay-fields">
					<?php if ( ! $protocol_locked ) : ?>
					<div class="pc-pay-field"><label for="pc-pay-protocol">接入协议</label><select id="pc-pay-protocol" name="protocol" data-pc-pay-protocol><?php foreach ( $protocol_names as $pc_proto => $pc_name ) : ?><option value="<?php echo esc_attr( $pc_proto ); ?>" <?php selected( $protocol, $pc_proto ); ?>><?php echo esc_html( $pc_name ); ?></option><?php endforeach; ?></select><p class="pc-pay-muted">保存后不能再改。网关协议需要签名密钥；Ultipay 建单不验签，只需要商户号、平台公钥和回调地址。</p></div>
					<?php endif; ?>
					<?php self::field( 'account_name', '内部名称', $raw, '例如：主收款账号', '仅总后台可见，用于区分不同账号。', 120 ); ?>
					<?php self::field( 'title', '买家看到的付款名称', $raw, '例如：Credit card', '', 120 ); ?>
					<?php self::field( 'gateway', '网关地址', $raw, 'https://gateway.example.com', '填写支付方提供的 HTTPS 地址。', 2048 ); ?>
					<?php self::field( 'mchid', '商户号', $raw, '', '', 128 ); ?>
					<?php if ( $show_panapay ) : ?>
					<div class="pc-pay-field" data-pc-pay-when="panapay"><label for="pc-pay-secret">签名密钥</label><input type="password" id="pc-pay-secret" name="secret" value="" autocomplete="new-password" maxlength="1024" <?php disabled( 'default' === $id && Hub_Settings::server_override( 'PC_PANAPAY_SECRET' ) ); ?>><p class="pc-pay-muted"><?php echo $has_secret ? '已有密钥，留空保留。密钥不会回显。' : '由支付方提供，仅加密保存在总后台。'; ?></p></div>
					<?php endif; ?>
					<?php if ( $show_panapay ) : ?>
					<?php self::field( 'tag', '渠道标识（tag）', $raw, '', '支付方要求时填写。', 255, 'panapay' ); ?>
					<?php endif; ?>
					<?php if ( $show_panapay ) : ?>
					<div class="pc-pay-field" data-pc-pay-when="panapay"><label for="pc-pay-mode">请求模式</label><select id="pc-pay-mode" name="mode"><option value="2" <?php selected( $raw['mode'], '2' ); ?>>异步（2）</option><option value="1" <?php selected( $raw['mode'], '1' ); ?>>同步（1）</option></select><p class="pc-pay-muted">按支付方要求选择；浏览器跳转不会标记订单已付款。</p></div>
					<?php endif; ?>
					<?php if ( $show_panapay ) : ?>
					<div class="pc-pay-field" data-pc-pay-when="panapay"><label for="pc-pay-display">收银台打开方式</label><select id="pc-pay-display" name="display"><?php $pc_display = Hub_Accounts::display( $raw['display'] ?? 'auto' ); foreach ( array( 'auto' => '按支付方返回（推荐）', 'iframe' => '嵌入结账页', 'redirect' => '跳转到收银台' ) as $pc_value => $pc_label ) : ?><option value="<?php echo esc_attr( $pc_value ); ?>" <?php selected( $pc_display, $pc_value ); ?>><?php echo esc_html( $pc_label ); ?></option><?php endforeach; ?></select><p class="pc-pay-muted">嵌入：顾客留在店铺页面付款，部分收银台、银行验证或钱包可能打不开，启用前请先用手机测试。钱包类建议选跳转。</p></div>
					<?php endif; ?>
					<?php if ( $show_panapay ) : ?>
					<div class="pc-pay-field" data-pc-pay-when="panapay"><label for="pc-pay-height">嵌入收银台高度</label><div class="pc-pay-number-unit"><input id="pc-pay-height" type="number" name="iframe_height" min="320" max="1600" step="1" required value="<?php echo esc_attr( (string) $raw['iframe_height'] ); ?>"><span>px</span></div><p class="pc-pay-muted">以嵌入方式打开收银台时生效，默认 530。</p></div>
					<?php endif; ?>
					<?php if ( $show_ultipay ) : ?>
					<div class="pc-pay-field pc-pay-field-wide" data-pc-pay-when="ultipay"><label for="pc-pay-platform-key">平台公钥（验回调签名）</label><textarea id="pc-pay-platform-key" name="platform_key" rows="2" maxlength="4096" placeholder="ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAA…"><?php echo esc_textarea( (string) ( $raw['platform_key'] ?? '' ) ); ?></textarea><p class="pc-pay-muted">从收单方门户「我的商户 → Ed25519 签名」里复制单行 ssh-ed25519，或粘贴 PEM。这是公钥，不是密钥；留空表示回调按原始 JSON 接收（不验签）。只有在收单方那边保存了商户公钥、回调已变成 {data, sign} 之后再填这里。</p></div>
					<?php endif; ?>
					<?php if ( $show_ultipay ) : ?>
					<div class="pc-pay-field pc-pay-field-wide" data-pc-pay-when="ultipay"><label for="pc-pay-notify-url">支付回调地址（填到收单方后台）</label><input type="text" id="pc-pay-notify-url" value="<?php echo esc_attr( '' !== $notify_url ? $notify_url : '保存后生成' ); ?>" readonly onclick="this.select()"><p class="pc-pay-muted">保存后把这整条地址（含 t= 参数）填进收单方后台的「支付回调」。地址里的 token 是这条付款方式独有的来源凭证，不要外发、不要去掉参数。<?php if ( '' !== $notify_url ) : ?><label class="pc-pay-inline-check"><input type="checkbox" name="notify_token_reset" value="1">重新生成 token（旧地址立即失效，需同步更新收单方后台）</label><?php endif; ?></p></div>
					<?php endif; ?>
					<div class="pc-pay-field pc-pay-field-wide"><label for="pc-pay-description">付款说明</label><textarea id="pc-pay-description" name="description" maxlength="1000" rows="2"><?php echo esc_textarea( $raw['description'] ); ?></textarea></div>
				</div></fieldset>
				<fieldset class="pc-pay-account-fields pc-pay-switches"><legend>收款与店铺</legend>
					<input type="hidden" name="enabled" value="no"><label><input type="checkbox" name="enabled" value="yes" <?php checked( self::is_on( $raw['enabled'] ) ); ?>>启用此付款方式</label><p class="pc-pay-muted">新增时默认关闭、使用测试账号且不下发任何店铺；核对参数、选择店铺并关闭“支付方测试账号”后再开启正式收款。开启后支持多位客户同时付款；关闭时已发起的付款仍会更新结果。</p>
					<input type="hidden" name="all_sites" value="no"><label><input type="checkbox" name="all_sites" value="yes" data-pc-pay-all-sites <?php checked( self::is_on( $raw['all_sites'] ) ); ?>>同步到全部已接入店铺</label><p class="pc-pay-muted">包括后续接入的店铺；各店只能取得付款展示配置。</p>
					<details class="pc-pay-site-picker" <?php echo self::is_on( $raw['all_sites'] ) ? '' : 'open'; ?>><summary>指定店铺（未选择全部时生效）</summary><div class="pc-pay-store-options"><?php foreach ( $sites as $site ) : ?><label class="pc-pay-store-option"><input type="checkbox" name="sites[]" value="<?php echo esc_attr( (string) $site['id'] ); ?>" <?php checked( in_array( (int) $site['id'], $authorized, true ) ); ?>><span><strong><?php echo esc_html( $site['name'] ); ?></strong><small><?php echo esc_html( \PeptideHq\Site_Urls::public_url( $site ) ); ?></small></span></label><?php endforeach; ?><?php if ( ! $sites ) : ?><p class="pc-pay-muted">暂无已接入店铺。</p><?php endif; ?></div></details>
				</fieldset>
				<details class="pc-pay-advanced"><summary>更多展示与连接设置</summary><div class="pc-pay-fields">
					<div class="pc-pay-field pc-pay-field-wide"><input type="hidden" name="test_mode" value="no"><label class="pc-pay-inline-check"><input type="checkbox" name="test_mode" value="yes" <?php checked( self::is_on( $raw['test_mode'] ) ); ?>>支付方测试账号</label><p class="pc-pay-muted">正式收款保持关闭；仅使用支付方提供的测试账号时勾选。此开关不会切换网关环境或模拟付款。</p></div>
					<div class="pc-pay-field pc-pay-field-wide"><label for="pc-pay-hosts">可信收银台域名</label><textarea id="pc-pay-hosts" name="payment_hosts" rows="3" maxlength="8192"><?php echo esc_textarea( $hosts ); ?></textarea><p class="pc-pay-muted">每行一个已确认的精确域名；网关域名自动纳入。</p></div>
					<fieldset class="pc-pay-field pc-pay-field-wide pc-pay-icon-field"><legend>结账展示图标（可选）</legend><input type="hidden" name="payment_icons_present" value="1"><div class="pc-pay-icon-options"><?php foreach ( $catalog as $icon_id => $label ) : ?><label class="pc-pay-icon-option"><input type="checkbox" name="payment_icons[]" value="<?php echo esc_attr( $icon_id ); ?>" <?php checked( in_array( $icon_id, $selected_icons, true ) ); ?>><?php $url = self::icon_url( $icon_id ); if ( '' !== $url ) : ?><img src="<?php echo esc_url( $url ); ?>" alt="" width="54" height="32"><?php endif; ?><span><?php echo esc_html( $label ); ?></span></label><?php endforeach; ?></div><p class="pc-pay-muted">仅为图标，实际可用渠道由支付方账号决定。</p></fieldset>
				</div></details>
			</div>
			<footer class="pc-pay-dialog-footer"><p>保存后自动同步至授权店铺。</p><div><a class="button" href="<?php echo esc_url( self::url() ); ?>" data-pc-pay-cancel>取消</a><button class="button button-primary" type="submit">保存付款方式</button></div></footer>
		</form></dialog>
		<?php
	}

	private static function action_fields( string $id, int $revision ): void {
		echo '<input type="hidden" name="action" value="pc_panapay_hub_account_action"><input type="hidden" name="account_id" value="' . esc_attr( $id ) . '"><input type="hidden" name="revision" value="' . esc_attr( (string) $revision ) . '">';
		wp_nonce_field( 'pc_panapay_hub_account_action' );
	}

	private static function icon_catalog(): array {
		$allowed = array( 'american_express' => 'American Express', 'mastercard' => 'Mastercard', 'visa' => 'Visa', 'discover' => 'Discover', 'apple_pay' => 'Apple Pay', 'paypal' => 'PayPal', 'amazon_pay' => 'Amazon Pay', 'klarna' => 'Klarna', 'cashapp' => 'Cash App' );
		if ( ! class_exists( Payment_Icons::class ) ) { return $allowed; }
		$catalog = Payment_Icons::catalog();
		foreach ( $allowed as $id => $label ) { if ( isset( $catalog[ $id ] ) && is_string( $catalog[ $id ] ) ) { $allowed[ $id ] = $catalog[ $id ]; } }
		return $allowed;
	}

	private static function icon_url( string $id ): string {
		return class_exists( Payment_Icons::class ) ? Payment_Icons::url( $id ) : '';
	}

	private static function render_icon_strip( array $selected, array $catalog ): void {
		if ( ! $selected ) { echo '<span class="pc-pay-muted">未选择结账展示图标</span>'; return; }
		echo '<ul class="pc-pay-methods" aria-label="已选择的结账展示图标">';
		foreach ( $selected as $id ) {
			if ( ! isset( $catalog[ $id ] ) ) { continue; }
			$url = self::icon_url( $id );
			echo '<li>' . ( '' !== $url ? '<img src="' . esc_url( $url ) . '" width="54" height="32" alt="' . esc_attr( $catalog[ $id ] ) . '">' : esc_html( $catalog[ $id ] ) ) . '</li>';
		}
		echo '</ul>';
	}

	private static function is_on( $value ): bool { return in_array( $value, array( 'yes', true, '1', 1 ), true ); }

	private static function field( string $name, string $label, array $raw, string $placeholder = '', string $help = '', int $maxlength = 255, string $only = '' ): void {
		$server = in_array( $name, array( 'gateway', 'mchid' ), true ) && 'default' === ( $raw['id'] ?? '' ) && Hub_Settings::server_override( 'PC_PANAPAY_' . strtoupper( $name ) );
		echo '<div class="pc-pay-field"' . ( '' !== $only ? ' data-pc-pay-when="' . esc_attr( $only ) . '"' : '' ) . '><label for="pc-pay-' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label><input type="text" id="pc-pay-' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) ( $raw[ $name ] ?? '' ) ) . '" maxlength="' . esc_attr( (string) $maxlength ) . '" placeholder="' . esc_attr( $placeholder ) . '"' . disabled( $server, true, false ) . '>';
		if ( $server || '' !== $help ) { echo '<p class="pc-pay-muted">' . esc_html( $server ? '由服务器配置提供。' : $help ) . '</p>'; }
		echo '</div>';
	}

	private static function states(): array {
		return array( 'creating' => '正在创建', 'created' => '支付会话已创建', 'unknown' => '创建结果待核对', 'failed' => '创建失败',
			'succeeded' => '支付方确认付款', 'confirmed_failed' => '支付方确认失败', 'pending' => '等待回写', 'delivered' => '已回写', 'review' => '需要核对' );
	}

	private static function filters( int $site_id, string $state ): array {
		$filters = array( 'site_id' => $site_id );
		if ( in_array( $state, array( 'creating', 'created', 'unknown', 'failed' ), true ) ) { $filters['state'] = $state; }
		$status = array( 'succeeded' => 'SUCCEEDED', 'confirmed_failed' => 'FAILED', 'pending' => 'pending', 'delivered' => 'delivered', 'review' => 'review' )[ $state ] ?? '';
		if ( '' !== $status ) { $filters['status'] = $status; }
		return $filters;
	}

	private static function url( array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'admin.php' ) );
	}
}
