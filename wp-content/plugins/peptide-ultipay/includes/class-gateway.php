<?php
/**
 * 店铺结账页上的 Ultipay 付款方式。
 *
 * 店铺后台只能看，不能改：名称、说明、开关都由总后台下发。卡号在收单方的收银台输入，
 * 本站不提供收卡表单。浏览器跳回本站不代表付款成功——订单只认总后台回写的结果。
 */
namespace VialCove\Ultipay;

defined( 'ABSPATH' ) || exit;

final class Gateway extends \WC_Payment_Gateway {

	public const ID = 'vc_ultipay';

	private ?array $policy = null;

	public function __construct() {
		$this->id = self::ID;
		$this->has_fields = false;
		$this->supports = array( 'products' );
		$this->method_title = 'Ultipay';
		$this->method_description = '由总后台统一管理的 Ultipay 收银台。顾客在收单方页面完成付款，订单以服务器回调为准。';
		$this->form_fields = array();
		$this->init_settings();
		$this->enabled = 'no';
		$this->title = 'Credit card';
		$this->description = 'Continue to the secure payment page to pay for your order.';
		try {
			$policy = Bridge::policy();
			$this->policy = $policy;
			$this->enabled = $policy['enabled'] ? 'yes' : 'no';
			$this->title = $policy['title'];
			$this->description = $policy['description'];
		} catch ( \Throwable $error ) { /* 取不到总后台策略时保持关闭，不回退成本地配置。 */ }
		if ( $this->is_test_mode() ) {
			$this->title .= ' （测试）';
			$this->description .= ' Test payments only.';
		}
	}

	public function is_test_mode(): bool { return $this->policy['test_mode'] ?? true; }

	/** 开着就把顾客留在本站的付款页（收银台嵌在里面）；关掉就是原来的直接跳转。 */
	public function is_embedded(): bool { return true === ( $this->policy['embed'] ?? false ); }

	/** 开着就顶替这家店里同名的原付款方式（见 Replace）。 */
	public function replaces_same_title(): bool { return true === ( $this->policy['replace'] ?? false ); }

	/** 开着：上次用本通道没付成的顾客再来时，给他店里原来的付款方式（见 Rescue）。 */
	public function falls_back(): bool { return true === ( $this->policy['fallback'] ?? false ); }

	public function admin_options() {
		echo '<h2>Ultipay</h2><p>'
			. esc_html( '这个付款方式由总后台统一管理。商户配置、收款开关、授权店铺和交易记录都在总后台的「Ultipay 收款」页面。' )
			. '</p><p>' . esc_html( 'yes' === $this->enabled
				? '当前站点已获总后台授权使用 Ultipay。'
				: '当前站点尚未获得授权，或暂时取不到总后台的配置。' ) . '</p>';
	}

	/** 店铺人员不能写商户配置。 */
	public function process_admin_options() { return false; }

	public function is_available() {
		if ( ! parent::is_available() ) { return false; }
		if ( ! Bridge::configured() ) { return false; }
		if ( 'yes' !== $this->enabled ) { return false; }
		if ( $this->is_test_mode() && 'production' === wp_get_environment_type() ) { return false; }
		if ( ! $this->is_test_mode() && 'https' !== wp_parse_url( home_url( '/' ), PHP_URL_SCHEME ) ) { return false; }
		return true;
	}

	public function process_payment( $order_id ) {
		try {
			$order = wc_get_order( $order_id );
			if ( ! $order instanceof \WC_Order || self::ID !== $order->get_payment_method() ) { return $this->failure(); }
			if ( $order->is_paid() ) { return array( 'result' => 'success', 'redirect' => $this->get_return_url( $order ) ); }
			// 先在顾客的浏览器里记下「这张订单用本通道发起过付款」：这一步之后不管建单成功还是失败，
			// 他没付成再回来，都能认出是同一位顾客（见 Rescue）。
			Rescue::remember( $order );
			$session = Bridge::start( $order );
			if ( 'created' !== $session['state'] || ! isset( $session['url'] ) ) {
				// unknown：请款可能已经建好了，所以不提示顾客重试下单，让他们联系店铺。
				$message = 'unknown' === $session['state']
					? '支付会话还没有确认。请不要重复下单，稍后在订单页面继续付款，或联系店铺核对。'
					: '现在无法开始付款。请稍后再试，或联系店铺。';
				wc_add_notice( $message, 'error' );
				return array( 'result' => 'failure' );
			}
			$order->add_order_note( 'Ultipay：已生成收银台链接，等待顾客付款。' );
			// 内嵌模式下顾客去的是本站的付款页，收银台在那一页的 iframe 里；
			// 地址本身已经存进订单 meta，付款页只认 meta，不认地址栏传进来的任何东西。
			return array( 'result' => 'success', 'redirect' => $this->is_embedded() ? Pay::url( $order ) : $session['url'] );
		} catch ( \Throwable $error ) {
			wc_add_notice( '现在无法开始付款。请稍后再试，或联系店铺。', 'error' );
			return array( 'result' => 'failure' );
		}
	}

	private function failure(): array {
		wc_add_notice( '这个付款方式当前不可用。', 'error' );
		return array( 'result' => 'failure' );
	}
}
