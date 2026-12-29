<?php

namespace Conciar\Woo;

use Conciar\Account;
use Conciar\Api;
use Conciar\Lock;

defined( 'ABSPATH' ) || exit;

/**
 * Orders paid on Conciar's payment page, at the merchant's own Mollie or Buckaroo account. Whether
 * an order is paid is only ever asked at Conciar: when the customer comes back, when Conciar says
 * there is news, and a few times in between in case neither happens.
 */
class Payments {

	const GATEWAY  = 'conciar';
	const ID       = '_conciar_payment';
	const REFUNDED = '_conciar_refunded';
	const SETTLED  = '_conciar_payment_settled';
	const CHECK    = 'conciar_check_payment';

	/** Not the group of the syncing: that is emptied when the settings change. */
	const GROUP = 'conciar-payments';

	/** Minutes until the next look at a payment the customer started. */
	const LOOKS = array( 2, 10, 30, 120, 720, 1440 );

	public static function init() {
		add_filter( 'woocommerce_payment_gateways', static fn ( $gateways ) => array_merge( $gateways, array( Gateway::class ) ) );
		add_action(
			'woocommerce_blocks_payment_method_type_registration',
			static fn ( $registry ) => $registry->register( new BlockGateway() )
		);
		add_action( 'woocommerce_api_conciar_payment', array( self::class, 'told' ) );
		add_action( 'template_redirect', array( self::class, 'returned' ), 5 );
		add_action( self::CHECK, array( self::class, 'check' ), 10, 2 );
	}

	/** Whether customers can pay with it now. */
	public static function available() {
		return Account::feature( 'payments' ) && ! get_option( Api::PROBLEM );
	}

	/**
	 * Starts the payment of an order, or gives the one it has.
	 *
	 * @return array|\WP_Error Conciar's description of the payment.
	 */
	public static function start( \WC_Order $order ) {
		$payment = Api::post( 'payments', self::describe( $order ) );
		if ( is_wp_error( $payment ) ) {
			return $payment;
		}

		if ( $order->get_meta( self::ID ) !== $payment['id'] ) {
			$order->update_meta_data( self::ID, $payment['id'] );
			$order->save_meta_data();
		}
		self::look_again( $order->get_id(), 0 );

		return $payment;
	}

	/**
	 * Asks Conciar how the payment stands and makes the order follow.
	 *
	 * @return array|\WP_Error|null Null when this order has no payment at Conciar.
	 */
	public static function sync( $order_id ) {
		$order = wc_get_order( $order_id );
		$id    = $order instanceof \WC_Order ? $order->get_meta( self::ID ) : '';
		if ( ! $id ) {
			return null;
		}

		$payment = Api::get( 'payments/' . $id );
		if ( ! is_wp_error( $payment ) && 'paid' === $payment['state'] ) {
			self::settle( $order_id, $payment );
		}

		return $payment;
	}

	/** Conciar has the money: once per payment, however many requests hear it at the same time. */
	public static function settle( $order_id, array $payment ) {
		if ( ! Lock::take( 'payment_' . $order_id, 60 ) ) {
			return;
		}
		try {
			clean_post_cache( $order_id );
			wp_cache_delete( $order_id, 'orders' );
			$order = wc_get_order( $order_id );
			if ( ! $order || $order->get_meta( self::ID ) !== $payment['id'] || $payment['order_key'] !== $order->get_order_key() || $order->get_meta( self::SETTLED ) === $payment['id'] ) {
				return;
			}
			$order->update_meta_data( self::SETTLED, $payment['id'] ); // Saved together with what follows from it.

			$amount = wp_strip_all_tags( wc_price( $payment['amount'], array( 'currency' => $payment['currency'] ) ) );
			$amount = html_entity_decode( $amount, ENT_QUOTES, 'UTF-8' );

			if ( $order->get_date_paid() || self::GATEWAY !== $order->get_payment_method() ) {
				/* translators: %s: amount */
				$order->add_order_note( sprintf( __( 'The customer also paid %s through Conciar, after choosing another way to pay. Check whether this order was paid twice.', 'conciar' ), $amount ) );
				$order->save_meta_data();
				return;
			}
			if ( $payment['currency'] !== $order->get_currency() || abs( $payment['amount'] - (float) $order->get_total() ) >= 0.01 ) {
				$order->set_transaction_id( $payment['reference'] );
				/* translators: %s: amount */
				$order->update_status( 'on-hold', sprintf( __( 'Paid %s through Conciar, but that is not the total of this order.', 'conciar' ), $amount ) );
				return;
			}

			/* translators: 1: amount, 2: payment method, such as iDEAL */
			$order->add_order_note( sprintf( __( 'Paid %1$s through Conciar with %2$s.', 'conciar' ), $amount, $payment['method'] ) );
			$order->payment_complete( $payment['reference'] );
			$order->save_meta_data();
		} finally {
			Lock::release( 'payment_' . $order_id );
		}
	}

	/**
	 * Gives money back at the provider.
	 *
	 * @return true|\WP_Error
	 */
	public static function refund( \WC_Order $order, $amount, $reason ) {
		$id = $order->get_meta( self::ID );
		if ( ! $id ) {
			return new \WP_Error( 'conciar', __( 'This order was not paid through Conciar.', 'conciar' ) );
		}

		// A total, so that trying again after a lost answer doesn't pay twice.
		$total   = round( (float) $order->get_meta( self::REFUNDED ) + (float) $amount, 2 );
		$payment = Api::post( 'payments/' . $id . '/refund', array( 'total' => $total, 'reason' => $reason ? mb_substr( $reason, 0, 500 ) : null ) );
		if ( is_wp_error( $payment ) ) {
			return $payment;
		}

		$order->update_meta_data( self::REFUNDED, $total );
		$order->save_meta_data();
		/* translators: %s: amount */
		$order->add_order_note( sprintf( __( 'Refunded %s through Conciar.', 'conciar' ), html_entity_decode( wp_strip_all_tags( wc_price( $amount, array( 'currency' => $order->get_currency() ) ) ), ENT_QUOTES, 'UTF-8' ) ) );

		return true;
	}

	// ---------------------------------------------------------------- hearing about it

	/** Conciar calls: there is news about an order. What the news is, is asked at Conciar. */
	public static function told() {
		// phpcs:disable WordPress.Security.NonceVerification -- the order's own key shows who may ask.
		$order = wc_get_order( isset( $_GET['order'] ) ? absint( $_GET['order'] ) : 0 );
		$key   = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
		// phpcs:enable
		if ( ! $order instanceof \WC_Order || ! $order->key_is_valid( $key ) ) {
			wp_die( 'Unknown order', '', array( 'response' => 404 ) );
		}

		$result = self::sync( $order->get_id() );
		if ( is_wp_error( $result ) && ! Api::refused( $result ) ) {
			wp_die( 'Try again', '', array( 'response' => 503 ) ); // Conciar calls again.
		}
		wp_die( 'OK', '', array( 'response' => 200 ) );
	}

	/** The customer comes back from the payment page, to "order received". */
	public static function returned() {
		if ( ! is_order_received_page() ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$key   = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
		$order = wc_get_order( absint( get_query_var( 'order-received' ) ) );
		if ( ! $order instanceof \WC_Order || ! $order->key_is_valid( $key ) || self::GATEWAY !== $order->get_payment_method() || $order->get_date_paid() ) {
			return;
		}

		$payment = self::sync( $order->get_id() );
		if ( ! is_array( $payment ) || 'paid' === $payment['state'] ) {
			return;
		}
		if ( $payment['pending'] ) {
			add_filter( 'woocommerce_thankyou_order_received_text', static fn () => esc_html__( 'Your order is in. Your bank has not confirmed the payment yet. You get an email as soon as it does.', 'conciar' ) );
			return;
		}

		if ( ! $order->needs_payment() ) {
			return; // Cancelled in the meantime, or waiting for the merchant.
		}
		wc_add_notice( __( 'Your order is not paid yet. You can try again here.', 'conciar' ), 'notice' );
		wp_safe_redirect( $order->get_checkout_payment_url() );
		exit;
	}

	/** In case the customer never came back and Conciar's message didn't arrive. */
	public static function check( $order_id, $look ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || $order->get_date_paid() ) {
			return;
		}
		$payment = self::sync( $order_id );
		if ( is_wp_error( $payment ) ? ! Api::refused( $payment ) : ( $payment && 'open' === $payment['state'] ) ) {
			self::look_again( $order_id, $look + 1 );
		}
	}

	private static function look_again( $order_id, $look ) {
		$args = array( $order_id, $look );
		// Not the "unique" of Action Scheduler: older versions leave out the order when they compare.
		if ( isset( self::LOOKS[ $look ] ) && ! as_has_scheduled_action( self::CHECK, $args, self::GROUP ) ) {
			as_schedule_single_action( time() + self::LOOKS[ $look ] * MINUTE_IN_SECONDS, self::CHECK, $args, self::GROUP );
		}
	}

	// ---------------------------------------------------------------- the order for the payment page

	private static function describe( \WC_Order $order ) {
		$rates = array();
		foreach ( $order->get_taxes() as $tax ) {
			$rates[ $tax->get_rate_id() ] = array(
				'name' => $tax->get_label() ?: 'VAT', // phpcs:ignore Universal.Operators.DisallowShortTernary
				'rate' => (float) $tax->get_rate_percent(),
			);
		}

		$lines = array();
		foreach ( $order->get_items( array( 'line_item', 'shipping', 'fee' ) ) as $item ) {
			$taxes = array();
			foreach ( $item->get_taxes()['total'] ?? array() as $rate => $amount ) {
				if ( isset( $rates[ $rate ] ) && (float) $amount ) {
					$taxes[] = $rates[ $rate ] + array( 'amount' => round( (float) $amount, 2 ) );
				}
			}
			$total = round( (float) $item->get_total() + (float) $item->get_total_tax(), 2 );
			if ( $total || 'line_item' === $item->get_type() ) {
				$lines[] = array(
					'name'  => wp_strip_all_tags( $item->get_name() ) ?: '-', // phpcs:ignore Universal.Operators.DisallowShortTernary
					'qty'   => max( 1, (int) round( (float) $item->get_quantity() ) ),
					'total' => $total,
					'taxes' => $taxes,
				);
			}
		}

		return array(
			'external_id'   => $order->get_id(),
			'order_key'     => $order->get_order_key(),
			'number'        => (string) $order->get_order_number(),
			'currency'      => $order->get_currency(),
			'amount'        => round( (float) $order->get_total(), 2 ),
			'customer_name' => trim( $order->get_formatted_billing_full_name() ) ?: null, // phpcs:ignore Universal.Operators.DisallowShortTernary
			'locale'        => str_replace( '_', '-', substr( determine_locale(), 0, 5 ) ),
			'return_url'    => $order->get_checkout_order_received_url(),
			'notify_url'    => add_query_arg(
				array(
					'order' => $order->get_id(),
					'key'   => $order->get_order_key(),
				),
				WC()->api_request_url( 'conciar_payment' )
			),
			'lines'         => $lines,
		);
	}
}
