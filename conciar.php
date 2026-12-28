<?php
/**
 * Plugin Name:       Conciar
 * Plugin URI:        https://docs.conciar.com/en/manage/wordpress
 * Description:       Connect your website to Conciar: booking pages for hotels, studios and restaurants, lead forms for professionals, and products, stock and orders for WooCommerce shops.
 * Version:           1.0.0
 * Requires at least: 6.4
 * Requires PHP:      8.0
 * Author:            Conciar
 * Author URI:        https://conciar.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       conciar
 * WC requires at least: 8.2
 *
 * @package Conciar
 */

defined( 'ABSPATH' ) || exit;

define( 'CONCIAR_VERSION', '1.0.0' );
define( 'CONCIAR_FILE', __FILE__ );

// For development, set these in wp-config.php.
defined( 'CONCIAR_API_URL' ) || define( 'CONCIAR_API_URL', 'https://api.conciar.com' );
defined( 'CONCIAR_WIDGET_URL' ) || define( 'CONCIAR_WIDGET_URL', 'https://widget.conciar.com/conciar-widget.iife.js' );

spl_autoload_register(
	static function ( $class ) {
		if ( 0 === strpos( $class, 'Conciar\\' ) ) {
			$file = __DIR__ . '/src/' . str_replace( '\\', '/', substr( $class, 8 ) ) . '.php';
			if ( is_file( $file ) ) {
				require $file;
			}
		}
	}
);

// WooCommerce's order tables and block checkout both work with this plugin.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

register_deactivation_hook( __FILE__, array( \Conciar\Plugin::class, 'deactivate' ) );
add_action( 'plugins_loaded', array( \Conciar\Plugin::class, 'init' ) );
