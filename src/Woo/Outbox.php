<?php

namespace Conciar\Woo;

use Conciar\Account;
use Conciar\Api;
use Conciar\Lock;
use Conciar\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * What Conciar still has to hear: orders that changed and stock someone corrected here. A row stays
 * until Conciar has it, so nothing is lost while Conciar can't be reached, and Stock can tell which
 * sales its count doesn't include yet.
 */
class Outbox {

	const FLUSH = 'conciar_flush';

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'conciar_outbox';
	}

	public static function install() {
		if ( '1' === get_option( 'conciar_db' ) ) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta(
			'CREATE TABLE ' . self::table() . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			kind varchar(10) NOT NULL,
			object_id bigint(20) unsigned NOT NULL,
			delta int(11) NOT NULL DEFAULT 0,
			quantity int(11) NULL,
			uuid char(36) NOT NULL,
			PRIMARY KEY  (id),
			KEY object (kind, object_id)
			) {$wpdb->get_charset_collate()};"
		);
		update_option( 'conciar_db', '1' );
	}

	// Our own table, read right before it is used: no cache.
	// phpcs:disable WordPress.DB.DirectDatabaseQuery

	/** An order changed. Every change gets its own row, so one made while sending isn't lost. */
	public static function order( $order_id ) {
		self::add( 'order', $order_id );
	}

	/** Someone changed a product's stock by hand. */
	public static function stock( $product_id, $delta, $quantity ) {
		self::add( 'stock', $product_id, $delta, $quantity );
	}

	private static function add( $kind, $object_id, $delta = 0, $quantity = null ) {
		global $wpdb;
		$wpdb->insert(
			self::table(),
			array(
				'kind'      => $kind,
				'object_id' => $object_id,
				'delta'     => $delta,
				'quantity'  => $quantity,
				'uuid'      => wp_generate_uuid4(),
			)
		);
		if ( ! as_has_scheduled_action( self::FLUSH, array(), 'conciar' ) ) {
			// A moment later: WooCommerce often changes an order several times in one request.
			as_schedule_single_action( time() + 5, self::FLUSH, array(), 'conciar' );
		}
	}

	public static function order_ids() {
		global $wpdb;
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT object_id FROM %i WHERE kind = 'order'", self::table() ) ) );
	}

	/** Corrections of one product that Conciar doesn't have yet. */
	public static function pending_delta( $product_id ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT SUM(delta) FROM %i WHERE kind = 'stock' AND object_id = %d", self::table(), $product_id ) );
	}

	public static function forget_order( $order_id ) {
		global $wpdb;
		$wpdb->delete( self::table(), array( 'kind' => 'order', 'object_id' => $order_id ) );
	}

	public static function clear() {
		global $wpdb;
		if ( '1' === get_option( 'conciar_db' ) ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', self::table() ) );
		}
	}

	private static function done( array $ids ) {
		global $wpdb;
		foreach ( $ids as $id ) {
			$wpdb->delete( self::table(), array( 'id' => $id ), array( '%d' ) );
		}
	}

	/**
	 * Sends everything that can be sent.
	 *
	 * @return bool False when Conciar couldn't be reached or refused the connection.
	 */
	public static function flush() {
		if ( ! Account::connected() || ! Lock::take( 'outbox', 300 ) ) {
			return false;
		}
		try {
			return self::send_stock() && self::send_orders();
		} finally {
			Lock::release( 'outbox' );
		}
	}

	private static function send_stock() {
		global $wpdb;
		$ok = true;
		while ( $ok ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE kind = 'stock' ORDER BY id LIMIT 100", self::table() ) );
			if ( ! $rows ) {
				break;
			}

			$adjustments = array();
			foreach ( $rows as $row ) {
				$ids = Catalogue::conciar_ids( wc_get_product( $row->object_id ) );
				if ( $ids && Account::feature( 'catalogue' ) ) {
					$adjustments[] = $ids + array(
						'key'      => $row->uuid,
						'delta'    => (int) $row->delta,
						'quantity' => null === $row->quantity ? null : (int) $row->quantity,
					);
				}
			}

			$result = $adjustments ? Api::post( 'stock', array( 'adjustments' => $adjustments ) ) : array();
			if ( is_wp_error( $result ) && ! Api::refused( $result ) ) {
				$ok = false;
				break;
			}
			if ( is_wp_error( $result ) ) {
				Plugin::log( 'Stock correction refused: ' . $result->get_error_message(), 'error' );
			}
			self::done( wp_list_pluck( $rows, 'id' ) );
		}

		return $ok;
	}

	private static function send_orders() {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, object_id FROM %i WHERE kind = 'order' ORDER BY id LIMIT 1000", self::table() ) );
		$by   = array();
		foreach ( $rows as $row ) {
			$by[ $row->object_id ][] = $row->id;
		}

		foreach ( $by as $order_id => $ids ) {
			$order = wc_get_order( $order_id );
			if ( ! $order instanceof \WC_Order ) {
				self::done( $ids );
				continue;
			}
			if ( ! Orders::should_send( $order ) ) {
				// Not paid yet: the row stays while the order holds stock.
				if ( ! Orders::holds_stock( $order ) ) {
					self::done( $ids );
				}
				continue;
			}

			$result = Orders::send( $order );
			if ( is_wp_error( $result ) && ! Api::refused( $result ) ) {
				return false;
			}
			self::done( $ids );
		}

		return true;
	}
	// phpcs:enable
}
