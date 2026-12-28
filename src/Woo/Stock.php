<?php

namespace Conciar\Woo;

use Conciar\Account;
use Conciar\Api;
use Conciar\Lock;
use Conciar\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Stock. Conciar counts, for the till and the shop together. Here it is set to what Conciar has
 * available, minus what orders took that Conciar hasn't heard of yet.
 */
class Stock {

	const PULL = 'conciar_pull_stock';

	/** True while this plugin itself changes a product. */
	public static $ours = false;

	/** True in a request that places an order: then the stock is always asked for. */
	private static $ordering = false;

	public static function init() {
		add_action( self::PULL, array( self::class, 'pull' ) );
		add_action( 'woocommerce_before_product_object_save', array( self::class, 'noticed' ) );
		add_action( 'woocommerce_before_product_variation_object_save', array( self::class, 'noticed' ) );
		add_action( 'woocommerce_check_cart_items', array( self::class, 'refresh_cart' ), 0 );
		add_action( 'woocommerce_before_checkout_process', array( self::class, 'ordering' ) );
		// The block checkout checks its items before that hook, so there it happens as the cart loads.
		add_filter( 'rest_request_before_callbacks', array( self::class, 'block_checkout' ), 10, 3 );

		if ( Plugin::setting( 'owner' ) ) {
			add_action(
				'action_scheduler_init',
				static function () {
					if ( ! as_has_scheduled_action( self::PULL, array(), 'conciar' ) ) {
						as_schedule_recurring_action( time() + 60, 300, self::PULL, array(), 'conciar', true );
					}
				}
			);
		}
	}

	/** Reads what changed since the last time. */
	public static function pull() {
		// First what Conciar doesn't know yet; without it, its numbers would undo what happened here.
		if ( ! Plugin::setting( 'owner' ) || ! Outbox::flush() ) {
			return;
		}

		$cursor = (string) get_option( 'conciar_stock_cursor', '' );
		for ( $page = 0; $page < 50; $page++ ) {
			$held   = Orders::held();
			$result = Api::get( 'stock', array_filter( array( 'after' => $cursor, 'limit' => 200 ) ) );
			if ( is_wp_error( $result ) ) {
				return;
			}
			self::apply( $result['stock'], $held );
			$cursor = $result['next'];
			update_option( 'conciar_stock_cursor', $cursor, false );
			if ( ! $result['more'] ) {
				return;
			}
		}
	}

	/**
	 * @param array $rows        Conciar's {type, id, available}.
	 * @param array $held_before Orders::held() from before the rows were read.
	 */
	public static function apply( array $rows, array $held_before ) {
		$held = Orders::held();
		foreach ( $rows as $row ) {
			if ( null === $row['available'] ) {
				continue; // Conciar doesn't count this item.
			}
			$product = Catalogue::find( $row['type'], $row['id'] );
			if ( $product && ! $product->is_type( 'variable' ) ) {
				$id = $product->get_id();
				// An order placed or sent in between can be in either count: the lower stock is the safe one.
				self::set( $product, (int) $row['available'] - max( $held[ $id ] ?? 0, $held_before[ $id ] ?? 0 ) + Outbox::pending_delta( $id ) );
			}
		}
	}

	public static function set( \WC_Product $product, $quantity ) {
		$quantity   = max( 0, (int) $quantity );
		self::$ours = true;
		try {
			if ( true !== $product->get_manage_stock() ) {
				$product->set_manage_stock( true );
				$product->set_stock_quantity( $quantity );
				$product->save();
			} elseif ( (int) $product->get_stock_quantity() !== $quantity ) {
				wc_update_product_stock( $product, $quantity, 'set' );
			}
		} finally {
			self::$ours = false;
		}
	}

	/**
	 * Before a product is saved: someone changed its stock in the admin, with an import or through the
	 * REST API. Orders don't come this way; WooCommerce writes their stock directly. Stock shared by
	 * all variations is left out: Conciar counts per variation.
	 */
	public static function noticed( $product ) {
		$changes = $product->get_changes();
		if ( self::$ours || ! $product->get_id() || $product->is_type( 'variable' ) || ! array_key_exists( 'stock_quantity', $changes ) || null === $changes['stock_quantity'] || ! Catalogue::conciar_ids( $product ) ) {
			return;
		}

		$new   = (int) $changes['stock_quantity'];
		$delta = $new - (int) $product->get_data()['stock_quantity'];
		if ( $delta ) {
			Outbox::stock( $product->get_id(), $delta, $new );
		}
	}

	public static function ordering() {
		self::$ordering = true;
	}

	public static function block_checkout( $response, $handler, $request ) {
		if ( 'POST' === $request->get_method() && preg_match( '#^/wc/store(/v\d+)?/checkout#', $request->get_route() ) ) {
			self::ordering();
			if ( did_action( 'woocommerce_cart_loaded_from_session' ) ) {
				self::refresh_cart();
			} else {
				add_action( 'woocommerce_cart_loaded_from_session', array( self::class, 'refresh_cart' ), 99, 0 );
			}
		}

		return $response;
	}

	/**
	 * In the cart and at checkout, ask for the stock of these items now: something may have been sold
	 * at the till a moment ago. Short timeout, and without an answer the shop just carries on.
	 */
	public static function refresh_cart() {
		if ( ! WC()->cart || ! Plugin::setting( 'owner' ) ) {
			return;
		}

		$items = array();
		foreach ( WC()->cart->get_cart() as $line ) {
			$ids = $line['data'] instanceof \WC_Product ? Catalogue::conciar_ids( $line['data'] ) : null;
			if ( $ids ) {
				$items[] = isset( $ids['conciar_variant_id'] ) ? 'variant:' . $ids['conciar_variant_id'] : 'product:' . $ids['conciar_id'];
			}
		}
		$items = array_slice( array_unique( $items ), 0, 200 );
		$key   = 'conciar_cart_' . md5( implode( ',', $items ) );
		if ( ! $items || ( get_transient( $key ) && ! self::$ordering ) ) {
			return;
		}
		set_transient( $key, 1, 20 );
		self::$ordering = false; // Once per request is enough.

		$held   = Orders::held();
		$result = Api::get( 'stock', array( 'items' => $items ), 3 );
		if ( is_wp_error( $result ) ) {
			return;
		}
		self::apply( $result['stock'], $held );

		// The cart holds its own copies of the products, and WooCommerce checks those.
		foreach ( WC()->cart->get_cart() as $line ) {
			$fresh = $line['data'] instanceof \WC_Product ? wc_get_product( $line['data']->get_id() ) : null;
			if ( $fresh && $fresh->managing_stock() ) {
				$line['data']->set_object_read( false );
				$line['data']->set_manage_stock( $fresh->get_manage_stock() );
				$line['data']->set_stock_quantity( $fresh->get_stock_quantity() );
				$line['data']->set_stock_status( $fresh->get_stock_status() );
				$line['data']->set_object_read( true );
			}
		}
	}
}
