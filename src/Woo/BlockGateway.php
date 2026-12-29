<?php

namespace Conciar\Woo;

defined( 'ABSPATH' ) || exit;

/** The same payment option in the block checkout. */
final class BlockGateway extends \Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType {

	/** @var string */
	protected $name = Payments::GATEWAY;

	public function initialize() {
		$this->settings = get_option( 'woocommerce_conciar_settings', array() );
	}

	private function gateway() {
		return WC()->payment_gateways()->payment_gateways()[ Payments::GATEWAY ] ?? null;
	}

	public function is_active() {
		$gateway = $this->gateway();

		return $gateway && $gateway->is_available();
	}

	public function get_payment_method_script_handles() {
		wp_register_script( 'conciar-payment', plugins_url( 'assets/payment.js', CONCIAR_FILE ), array( 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities' ), CONCIAR_VERSION, true );

		return array( 'conciar-payment' );
	}

	public function get_payment_method_data() {
		$gateway = $this->gateway();

		return array(
			'title'       => $gateway ? $gateway->get_title() : '',
			'description' => $gateway ? $gateway->get_description() : '',
			'supports'    => array( 'products' ),
		);
	}
}
