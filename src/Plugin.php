<?php

namespace Conciar;

defined( 'ABSPATH' ) || exit;

/** Starts the parts that this site and its Conciar packages need. */
class Plugin {

	public static function init() {
		Account::init();
		Booking::init();

		if ( is_admin() ) {
			Admin::init();
		}

		if ( class_exists( 'WooCommerce' ) && Account::connected() ) {
			if ( Account::feature( 'orders' ) ) {
				Woo\Outbox::install();
				Woo\Orders::init();
				Woo\Payments::init();
			}
			if ( Account::feature( 'catalogue' ) ) {
				Woo\Stock::init();
				Woo\Catalogue::init();
			}
		}
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( Account::CRON );
		self::unschedule();
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), 'conciar-payments' );
		}
	}

	/** Stops the WooCommerce background work. */
	public static function unschedule() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), 'conciar' );
		}
	}

	/** Settings the merchant makes on the Conciar page. */
	public static function setting( $key ) {
		$settings = wp_parse_args(
			get_option( 'conciar_settings', array() ),
			array(
				'owner'  => '',    // Who owns the products: '' (not chosen), 'conciar' or 'woocommerce'.
				'orders' => 'yes',
			)
		);

		return $settings[ $key ] ?? null;
	}

	public static function log( $message, $level = 'warning' ) {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->log( $level, $message, array( 'source' => 'conciar' ) );
		} elseif ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
			error_log( 'Conciar: ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		}
	}
}
