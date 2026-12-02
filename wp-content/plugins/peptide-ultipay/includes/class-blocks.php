<?php
/**
 * Checkout Blocks 里的展示。结账和支付处理仍然由 WooCommerce 和 Gateway 负责。
 */
namespace VialCove\Ultipay;

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

final class Blocks extends AbstractPaymentMethodType {

	protected $name = Gateway::ID;

	private ?Gateway $gateway = null;

	public function initialize() {
		if ( ! function_exists( 'WC' ) || ! WC() ) { return; }
		$gateways = WC()->payment_gateways()->payment_gateways();
		$gateway = $gateways[ Gateway::ID ] ?? null;
		$this->gateway = $gateway instanceof Gateway ? $gateway : null;
	}

	public function is_active() {
		return $this->gateway instanceof Gateway && 'yes' === $this->gateway->enabled && $this->gateway->is_available();
	}

	public function get_payment_method_script_handles() {
		if ( ! $this->is_active() ) { return array(); }
		wp_register_script(
			'vc-ultipay-checkout',
			plugins_url( 'assets/checkout.js', VC_ULTIPAY_FILE ),
			array( 'wc-blocks-registry', 'wc-settings', 'wp-element' ),
			VC_ULTIPAY_VERSION,
			true
		);
		return array( 'vc-ultipay-checkout' );
	}

	/** 退款等收单方能力不在这套接口的契约里。 */
	public function get_supported_features() { return array( 'products' ); }

	public function get_payment_method_data() {
		if ( ! $this->is_active() ) { return array(); }
		// 这里只给展示用的字段，永远不含商户配置或订单资料。
		return array(
			'title'       => $this->text( $this->gateway->get_title() ),
			'description' => $this->text( $this->gateway->get_description() ),
			'test_mode'   => $this->gateway->is_test_mode(),
			'supports'    => $this->get_supported_features(),
			'payment_icons' => self::icons(),
		);
	}

	/**
	 * 名称后面的卡组织图标。固定这四个（收单方收银台都支持），和店铺原来的 Credit card 一样的排法；
	 * 图标文件是本插件自己带的一份，不引用别的插件的文件。
	 */
	private static function icons(): array {
		$out = array();
		foreach ( array( 'american_express' => 'American Express', 'mastercard' => 'Mastercard', 'visa' => 'Visa', 'discover' => 'Discover' ) as $id => $label ) {
			$out[] = array( 'id' => $id, 'label' => $label, 'url' => plugins_url( 'assets/payment-icons/' . $id . '.svg', VC_ULTIPAY_FILE ) );
		}
		return $out;
	}

	private function text( $value ): string {
		return html_entity_decode( wp_strip_all_tags( (string) $value, true ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}
}
