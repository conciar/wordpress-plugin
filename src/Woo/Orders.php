<?php

namespace Conciar\Woo;

use Conciar\Api;
use Conciar\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Paid orders to Conciar. The whole order is sent each time it changes, so a missed or repeated
 * message does no harm.
 */
class Orders {

	/** Hash of what Conciar has of this order; filled = Conciar knows it. */
	const SENT = '_conciar_sent';

	public static function init() {
		add_action( Outbox::FLUSH, array( Outbox::class, 'flush' ) );
		add_action( 'conciar_every_ten_minutes', array( Outbox::class, 'flush' ) );
		add_action(
			'action_scheduler_init',
			static function () {
				if ( ! as_has_scheduled_action( 'conciar_every_ten_minutes', array(), 'conciar' ) ) {
					as_schedule_recurring_action( time() + 600, 600, 'conciar_every_ten_minutes', array(), 'conciar', true );
				}
			}
		);

		foreach ( array( 'woocommerce_reduce_order_stock', 'woocommerce_restore_order_stock' ) as $hook ) {
			add_action( $hook, static fn ( $order ) => self::changed( $order ) );
		}
		add_action( 'woocommerce_order_status_changed', static fn ( $id ) => self::changed( $id ) );
		add_action( 'woocommerce_order_refunded', static fn ( $id ) => self::changed( $id ) );
		add_action( 'woocommerce_refund_deleted', static fn ( $refund, $id ) => self::changed( $id ), 10, 2 );
		add_action( 'woocommerce_saved_order_items', static fn ( $id ) => self::changed( $id ) );
	}

	public static function changed( $order ) {
		$order = $order instanceof \WC_Order ? $order : wc_get_order( $order );
		if ( $order instanceof \WC_Order && ( self::should_send( $order ) || self::holds_stock( $order ) ) ) {
			Outbox::order( $order->get_id() );
		}
	}

	private static function enabled() {
		return 'no' !== Plugin::setting( 'orders' );
	}

	/** Paid since the site was connected, or already known to Conciar. */
	public static function should_send( \WC_Order $order ) {
		if ( ! self::enabled() ) {
			return false;
		}
		if ( $order->get_meta( self::SENT ) ) {
			return true;
		}
		$paid = $order->get_date_paid() ?? $order->get_date_created();

		return $order->has_status( wc_get_is_paid_statuses() ) && $paid && $paid->getTimestamp() >= (int) get_option( 'conciar_connected_at' );
	}

	/** Whether it lowered stock here that Conciar's count doesn't know about. */
	public static function holds_stock( \WC_Order $order ) {
		return ! $order->get_meta( self::SENT )
			&& $order->get_data_store()->get_stock_reduced( $order->get_id() )
			&& ( self::should_send( $order ) || ! $order->has_status( wc_get_is_paid_statuses() ) );
	}

	/** Units per product id that orders took from stock here and Conciar doesn't have yet. */
	public static function held() {
		$held = array();
		foreach ( Outbox::order_ids() as $id ) {
			$order = wc_get_order( $id );
			if ( ! $order instanceof \WC_Order || ! self::holds_stock( $order ) ) {
				continue;
			}
			foreach ( $order->get_items() as $item ) {
				$product = $item->get_product();
				$taken   = (int) $item->get_meta( '_reduced_stock' );
				if ( $product && $taken ) {
					$key          = $product->get_stock_managed_by_id();
					$held[ $key ] = ( $held[ $key ] ?? 0 ) + $taken;
				}
			}
		}

		return $held;
	}

	/**
	 * On connecting: unpaid orders that already lowered stock, and orders paid while the site was
	 * disconnected.
	 */
	public static function adopt_open_orders() {
		$since  = (int) get_option( 'conciar_connected_at' );
		$orders = array_merge(
			wc_get_orders( array( 'status' => array( 'on-hold', 'pending' ), 'limit' => 1000, 'type' => 'shop_order' ) ),
			wc_get_orders( array( 'date_paid' => '>=' . $since, 'limit' => 1000, 'type' => 'shop_order' ) )
		);
		foreach ( $orders as $order ) {
			if ( ! $order->get_meta( self::SENT ) ) {
				self::changed( $order );
			}
		}
	}

	/** @return array|\WP_Error|null Null when Conciar already has it like this. */
	public static function send( \WC_Order $order ) {
		$data = self::describe( $order );
		if ( ! $data['lines'] ) {
			return null;
		}
		$hash = md5( wp_json_encode( $data ) );
		$sent = $order->get_meta( self::SENT );
		if ( $sent === $hash ) {
			return null;
		}

		$result = Api::post( 'orders', $data );
		if ( is_wp_error( $result ) ) {
			if ( Api::refused( $result ) ) {
				/* translators: %s: reason */
				$order->add_order_note( sprintf( __( 'Conciar did not accept this order: %s', 'conciar' ), $result->get_error_message() ) );
				Plugin::log( "Order {$order->get_id()} refused: " . $result->get_error_message(), 'error' );
			}
			return $result;
		}

		$order->update_meta_data( self::SENT, $hash );
		$order->save_meta_data();
		if ( ! $sent ) {
			/* translators: %s: order reference in Conciar */
			$order->add_order_note( sprintf( __( 'Recorded in Conciar as %s.', 'conciar' ), $result['reference'] ) );
		}

		return $result;
	}

	/** The order as Conciar's API takes it. Amounts are after discounts and include VAT. */
	private static function describe( \WC_Order $order ) {
		$state = array(
			'completed' => 'completed',
			'cancelled' => 'cancelled',
			'failed'    => 'cancelled',
			'refunded'  => 'refunded',
		)[ $order->get_status() ] ?? 'paid';
		$ended = in_array( $state, array( 'cancelled', 'refunded' ), true );
		$lines = array();
		$sum   = 0;

		foreach ( $order->get_items( array( 'line_item', 'shipping', 'fee' ) ) as $item ) {
			$kind = array( 'line_item' => 'product', 'shipping' => 'shipping', 'fee' => 'fee' )[ $item->get_type() ];
			$tax  = round( (float) $item->get_total_tax(), 2 );
			$line = array(
				'external_id' => $item->get_id(),
				'kind'        => $kind,
				'name'        => wp_strip_all_tags( $item->get_name() ) ?: '-', // phpcs:ignore Universal.Operators.DisallowShortTernary
				'qty'         => max( 1, (int) round( (float) $item->get_quantity() ) ),
				'total'       => round( (float) $item->get_total() + (float) $item->get_total_tax(), 2 ),
				'tax'         => $tax,
			);

			if ( 'product' === $kind ) {
				$product              = $item->get_product();
				$line['sku']          = $product ? $product->get_sku() : null;
				$line['refunded_qty'] = min( $line['qty'], (int) abs( $order->get_qty_refunded_for_item( $item->get_id() ) ) );
				$line['stock_taken']  = max( 0, (int) $item->get_meta( '_reduced_stock' ) );
				if ( $product && ! $product->managing_stock() && ! $ended ) {
					// Not counted here, but maybe in Conciar.
					$line['stock_taken'] = $line['qty'] - $line['refunded_qty'];
				}
				$line += Catalogue::conciar_ids( $product ) ?? array();
			}

			$sum    += $line['total'];
			$lines[] = $line;
		}

		// Rounding per line can leave the sum a few cents off what was paid; the largest line takes it.
		$off = round( (float) $order->get_total() - $sum, 2 );
		if ( $lines && $off && abs( $off ) <= 0.05 ) {
			$totals                                = array_column( $lines, 'total' );
			$lines[ array_search( max( $totals ), $totals, true ) ]['total'] += $off;
		}

		return array(
			'external_id'   => $order->get_id(),
			'number'        => (string) $order->get_order_number(),
			'currency'      => $order->get_currency(),
			'state'         => $state,
			'customer_name' => trim( $order->get_formatted_billing_full_name() ) ?: null, // phpcs:ignore Universal.Operators.DisallowShortTernary
			'customer_note' => $order->get_customer_note() ? mb_substr( $order->get_customer_note(), 0, 2000 ) : null,
			'lines'         => $lines,
		);
	}
}
