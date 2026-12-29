<?php

namespace Conciar\Woo;

defined( 'ABSPATH' ) || exit;

/** "Pay online" at the checkout: the customer pays on Conciar's payment page (see Payments). */
class Gateway extends \WC_Payment_Gateway {

	public function __construct() {
		$this->id                 = Payments::GATEWAY;
		$this->method_title       = 'Conciar';
		$this->method_description = __( 'Customers pay with iDEAL, card or another method, at your own Mollie or Buckaroo account. You choose the methods in my.conciar.com under Settings, Payments.', 'conciar' );
		$this->has_fields         = false;
		$this->supports           = array( 'products', 'refunds' );

		$this->init_form_fields();
		$this->init_settings();
		$this->title       = $this->get_option( 'title' );
		$this->description = $this->get_option( 'description' );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
	}

	public function init_form_fields() {
		$this->form_fields = array(
			'enabled'     => array(
				'title'   => __( 'On or off', 'conciar' ),
				'type'    => 'checkbox',
				'label'   => __( 'Let customers pay through Conciar', 'conciar' ),
				'default' => 'no',
			),
			'title'       => array(
				'title'       => __( 'Name', 'conciar' ),
				'type'        => 'text',
				'description' => __( 'What customers see at the checkout.', 'conciar' ),
				'default'     => __( 'Pay online', 'conciar' ),
				'desc_tip'    => true,
			),
			'description' => array(
				'title'       => __( 'Explanation', 'conciar' ),
				'type'        => 'textarea',
				'description' => __( 'What customers see under the name when they choose it.', 'conciar' ),
				'default'     => __( 'You choose how to pay on the next page.', 'conciar' ),
				'desc_tip'    => true,
			),
		);
	}

	public function admin_options() {
		if ( ! Payments::available() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( self::obstacle() ) . '</p></div>';
		}
		parent::admin_options();
	}

	/** Why customers don't see it. */
	public static function obstacle() {
		return __( 'Customers do not see this yet. Set up Mollie or Buckaroo in my.conciar.com under Settings, Payments, and switch on a payment method there. Then choose "Check for changes" on the Conciar page here.', 'conciar' );
	}

	public function is_available() {
		return Payments::available() && parent::is_available();
	}

	public function process_payment( $order_id ) {
		$order   = wc_get_order( $order_id );
		$payment = Payments::start( $order );

		if ( is_array( $payment ) && 'paid' === $payment['state'] ) {
			// Paid before, for instance in another tab.
			Payments::settle( $order_id, $payment );
			return array(
				'result'   => 'success',
				'redirect' => $this->get_return_url( $order ),
			);
		}
		if ( is_wp_error( $payment ) || empty( $payment['payment_url'] ) ) {
			\Conciar\Plugin::log( "Payment of order $order_id not started: " . ( is_wp_error( $payment ) ? $payment->get_error_message() : 'no address' ), 'error' );
			throw new \Exception( esc_html__( 'The payment could not be started. Try again in a moment or choose another way to pay.', 'conciar' ) );
		}

		return array(
			'result'   => 'success',
			'redirect' => $payment['payment_url'],
		);
	}

	public function can_refund_order( $order ) {
		return $order && $order->get_meta( Payments::SETTLED ) && parent::can_refund_order( $order );
	}

	public function process_refund( $order_id, $amount = null, $reason = '' ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || (float) $amount <= 0 ) {
			return new \WP_Error( 'conciar', __( 'Fill in the amount to refund.', 'conciar' ) );
		}

		return Payments::refund( $order, $amount, $reason );
	}
}
