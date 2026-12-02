<?php
/**
 * Plugin Name: VialCove — Ultipay Payments
 * Description: Ultipay hosted checkout. Merchant configuration and the provider callback live only at HQ; stores keep their own WooCommerce orders.
 * Version: 0.2.3
 * Requires at least: 6.7
 * Requires PHP: 8.1
 * Text Domain: peptide-ultipay
 *
 * 和 peptide-panapay 完全分开：自己的命名空间、自己的选项、自己的数据表、自己的 REST
 * 命名空间、自己的后台页面、自己的 WooCommerce 付款方式。两个插件之间不互相调用，
 * 也不共用任何常量或选项；唯一的共同依赖是 peptide-core 的总后台连接身份
 * （\PeptideCore\Hq_Connector）和总后台的店铺名单（\PeptideHq\Sites），这两个本来就是
 * 平台级设施，不属于任何一套支付协议。总后台那一页的样式也只借总后台自己的页面组件（hq-plugins.css）。
 */
namespace VialCove\Ultipay;

defined( 'ABSPATH' ) || exit;

define( 'VC_ULTIPAY_FILE', __FILE__ );
define( 'VC_ULTIPAY_DIR', __DIR__ );
define( 'VC_ULTIPAY_VERSION', '0.2.3' );

spl_autoload_register( static function ( $class ) {
	$prefix = __NAMESPACE__ . '\\';
	if ( ! str_starts_with( $class, $prefix ) ) { return; }
	$name = substr( $class, strlen( $prefix ) );
	if ( ! preg_match( '/^[A-Z][A-Za-z_]+$/D', $name ) ) { return; }
	$file = __DIR__ . '/includes/class-' . str_replace( '_', '-', strtolower( $name ) ) . '.php';
	if ( is_file( $file ) ) { require_once $file; }
} );

/** 总后台和店铺跑的是同一份代码，按环境分叉：总后台有 peptide-hq，店铺有 WooCommerce。 */
function is_hq(): bool {
	return defined( 'PEPTIDE_HQ_FILE' ) && class_exists( '\PeptideHq\Sites' );
}

register_activation_hook( __FILE__, static function () {
	if ( is_hq() ) { Hub_Store::install(); return; }
	if ( ! class_exists( '\WC_Payment_Gateway' ) ) {
		throw new \RuntimeException( 'Activate Peptide HQ or WooCommerce before the Ultipay connector.' );
	}
} );
register_deactivation_hook( __FILE__, static function () { wp_clear_scheduled_hook( Hub::CRON ); } );

add_action( 'before_woocommerce_init', static function () {
	if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
	}
} );

add_action( 'plugins_loaded', static function () {
	if ( is_hq() ) {
		Hub::register_hooks();
		Hub_Page::register_hooks();
		return;
	}
	if ( ! class_exists( '\WC_Payment_Gateway' ) ) { return; }
	Bridge::register_hooks();
	Pay::register_hooks();
	add_filter( 'woocommerce_payment_gateways', static function ( $gateways ) {
		$gateways[] = new Gateway();
		return $gateways;
	} );
	add_action( 'woocommerce_blocks_payment_method_type_registration', static function ( $registry ) {
		if ( class_exists( '\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' )
			&& ! $registry->is_registered( Gateway::ID ) ) {
			$registry->register( new Blocks() );
		}
	} );
	add_action( 'woocommerce_admin_order_data_after_order_details', array( Bridge::class, 'order_details' ) );
}, 20 );
