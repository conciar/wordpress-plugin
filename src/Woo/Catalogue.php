<?php

namespace Conciar\Woo;

use Conciar\Account;
use Conciar\Api;
use Conciar\Lock;
use Conciar\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Products, in the direction the merchant chose: from Conciar to WooCommerce, or from WooCommerce to
 * Conciar. Items are matched once, by SKU, and linked with Conciar's id from then on.
 */
class Catalogue {

	const PRODUCT = '_conciar_id';
	const VARIANT = '_conciar_variant_id';
	const HASH    = '_conciar_hash';
	const SEEN    = '_conciar_run';
	const DRAFTED = '_conciar_drafted';

	const PULL = 'conciar_pull_products';
	const PUSH = 'conciar_push_products';
	const ONE  = 'conciar_push_product';
	const GONE = 'conciar_push_gone';
	const RUN  = 'conciar_catalogue_run';

	public static function init() {
		add_action( self::PULL, array( self::class, 'pull' ), 10, 2 );
		add_action( self::PUSH, array( self::class, 'push' ), 10, 2 );
		add_action( self::ONE, array( self::class, 'push_one' ) );
		add_action( self::GONE, array( self::class, 'push_gone' ) );
		add_action( 'conciar_hourly_products', array( self::class, 'start' ) );
		add_filter( 'woocommerce_duplicate_product_exclude_meta', array( self::class, 'not_in_copies' ) );

		if ( ! Plugin::setting( 'owner' ) ) {
			return;
		}
		add_action(
			'action_scheduler_init',
			static function () {
				if ( ! as_has_scheduled_action( 'conciar_hourly_products', array(), 'conciar' ) ) {
					as_schedule_recurring_action( time() + HOUR_IN_SECONDS, HOUR_IN_SECONDS, 'conciar_hourly_products', array(), 'conciar', true );
				}
			}
		);
		if ( 'woocommerce' === Plugin::setting( 'owner' ) ) {
			foreach ( array( 'woocommerce_new_product', 'woocommerce_update_product', 'woocommerce_new_product_variation', 'woocommerce_update_product_variation', 'wp_trash_post', 'untrashed_post' ) as $hook ) {
				add_action( $hook, array( self::class, 'changed' ) );
			}
			add_action( 'before_delete_post', array( self::class, 'deleted' ) );
		}
	}

	public static function not_in_copies( $keys ) {
		return array_merge( (array) $keys, array( self::PRODUCT, self::VARIANT, self::HASH, self::SEEN, self::DRAFTED ) );
	}

	/** Conciar's ids for a linked product or variation, as the API takes them; null when not linked. */
	public static function conciar_ids( $product ) {
		if ( ! $product instanceof \WC_Product ) {
			return null;
		}
		if ( $product->is_type( 'variation' ) ) {
			$variant = (int) $product->get_meta( self::VARIANT );
			$parent  = (int) get_post_meta( $product->get_parent_id(), self::PRODUCT, true );
			return $variant && $parent ? array( 'conciar_id' => $parent, 'conciar_variant_id' => $variant ) : null;
		}
		$id = (int) $product->get_meta( self::PRODUCT );

		return $id ? array( 'conciar_id' => $id ) : null;
	}

	/** The product (type "product") or variation ("variant") linked to a Conciar id. */
	public static function find( $type, $conciar_id ) {
		$ids = get_posts(
			array(
				'post_type'      => 'variant' === $type ? 'product_variation' : 'product',
				'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future' ),
				'fields'         => 'ids',
				'posts_per_page' => 1,
				'meta_key'       => 'variant' === $type ? self::VARIANT : self::PRODUCT, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'     => (string) $conciar_id, // phpcs:ignore WordPress.DB.SlowDBQuery
				'orderby'        => 'ID',
				'order'          => 'ASC',
			)
		);

		$product = $ids ? wc_get_product( $ids[0] ) : null;

		return $product ? $product : null;
	}

	/** Unlinks everything, for when the site is connected to another business. */
	public static function forget() {
		foreach ( array( self::PRODUCT, self::VARIANT, self::HASH, self::SEEN, self::DRAFTED ) as $key ) {
			delete_post_meta_by_key( $key );
		}
		Outbox::clear();
	}

	/** Why products can't be exchanged, or null. */
	public static function obstacle() {
		$currency = Account::get( 'organization' )['currency'] ?? '';
		if ( $currency && $currency !== get_woocommerce_currency() ) {
			/* translators: 1: currency of the shop, 2: currency in Conciar */
			return sprintf( __( 'Your shop sells in %1$s and Conciar in %2$s. Products are only kept in sync when both use the same currency.', 'conciar' ), get_woocommerce_currency(), $currency );
		}

		return null;
	}

	/** Goes over all products in the background, in the chosen direction. */
	public static function start() {
		$owner = Plugin::setting( 'owner' );
		if ( ! $owner || self::obstacle() ) {
			return;
		}
		as_unschedule_all_actions( self::PULL, null, 'conciar' );
		as_unschedule_all_actions( self::PUSH, null, 'conciar' );

		$run = array( 'id' => wp_generate_password( 8, false ), 'started' => time(), 'finished' => 0, 'products' => 0 );
		update_option( self::RUN, $run, false );
		as_enqueue_async_action( 'conciar' === $owner ? self::PULL : self::PUSH, array( 0, $run['id'] ), 'conciar' );
	}

	/** Counts a page of a run. False when a newer run took over. */
	private static function progress( $run_id, $count, $finished ) {
		$run = get_option( self::RUN );
		if ( ! is_array( $run ) || $run['id'] !== $run_id ) {
			return false;
		}
		$run['products'] += $count;
		$run['finished']  = $finished ? time() : 0;
		update_option( self::RUN, $run, false );

		return true;
	}

	// ---------------------------------------------------------------- Conciar → WooCommerce

	public static function pull( $after, $run_id ) {
		if ( 'conciar' !== Plugin::setting( 'owner' ) || ! Outbox::flush() ) {
			return; // The hourly run tries again.
		}
		$held = Orders::held();
		$page = Api::get( 'products', array( 'after' => $after, 'limit' => 20 ), 40 );
		if ( is_wp_error( $page ) ) {
			return;
		}

		foreach ( $page['products'] as $data ) {
			Stock::$ours = true;
			try {
				self::write( $data, $run_id, $held );
			} catch ( \Exception $e ) {
				Plugin::log( "Product {$data['id']} ({$data['name']}) not saved: " . $e->getMessage(), 'error' );
			} finally {
				Stock::$ours = false;
			}
		}

		if ( ! self::progress( $run_id, count( $page['products'] ), ! $page['next'] ) ) {
			return;
		}
		if ( $page['next'] ) {
			as_enqueue_async_action( self::PULL, array( $page['next'], $run_id ), 'conciar' );
		} else {
			self::draft_missing( $run_id );
		}
	}

	/** Creates or updates one product. */
	private static function write( array $data, $run_id, array $held ) {
		$product  = self::find( 'product', $data['id'] );
		$variable = (bool) $data['variants'];
		if ( ! $product && $data['sku'] ) {
			$match   = wc_get_product( wc_get_product_id_by_sku( $data['sku'] ) );
			$product = $match && $match->is_type( array( 'simple', 'variable' ) ) && ! $match->get_meta( self::PRODUCT ) ? $match : null;
		}

		$new = ! $product;
		if ( ! $product ) {
			$product = $variable ? new \WC_Product_Variable() : new \WC_Product_Simple();
		} elseif ( $product->is_type( 'variable' ) !== $variable ) {
			$product = $variable ? new \WC_Product_Variable( $product->get_id() ) : new \WC_Product_Simple( $product->get_id() );
		}

		$known = $data;
		unset( $known['available'] );
		foreach ( $known['variants'] as &$variant ) {
			unset( $variant['available'] );
		}
		unset( $variant );
		$hash      = md5( wp_json_encode( $known ) . wc_bool_to_string( wc_prices_include_tax() ) . CONCIAR_VERSION );
		$unchanged = ! $new && $product->get_meta( self::HASH ) === $hash;

		if ( ! $unchanged ) {
			$product->set_name( $data['name'] );
			if ( $data['description'] ) {
				$product->set_description( wp_kses_post( $data['description'] ) );
			}
			self::set_sku( $product, $data['sku'] );
			if ( $data['weight_grams'] ) {
				$product->set_weight( wc_get_weight( $data['weight_grams'], get_option( 'woocommerce_weight_unit' ), 'g' ) );
			}
			if ( $data['categories'] ) {
				$product->set_category_ids( array_unique( array_merge( $product->get_category_ids(), self::category_ids( $data['categories'] ) ) ) );
			}
			if ( $data['digital'] ) {
				$product->set_virtual( true );
			}
			if ( $variable ) {
				$product->set_attributes( self::attributes( $data['variants'] ) );
				$product->set_manage_stock( false );
			} else {
				self::set_price( $product, $data );
				self::set_availability( $product, $data );
			}
			// Published when new, or when this plugin had made it a draft; never when the merchant did.
			if ( $new || $product->get_meta( self::DRAFTED ) ) {
				$product->set_status( 'publish' );
				$product->delete_meta_data( self::DRAFTED );
			}
			$product->update_meta_data( self::PRODUCT, $data['id'] );
			$product->update_meta_data( self::HASH, $hash );
			$product->save();

			if ( $data['image'] && ! $product->get_image_id() ) {
				self::set_image( $product, $data['image'] );
			}
		}
		update_post_meta( $product->get_id(), self::SEEN, $run_id );

		if ( $variable ) {
			self::write_variations( $product, $data['variants'], $unchanged );
		}
		self::write_stock( 'product', $data, $held );
		foreach ( $data['variants'] as $variant ) {
			self::write_stock( 'variant', $variant, $held );
		}
	}

	private static function write_stock( $type, array $data, array $held ) {
		if ( null !== $data['available'] && empty( $data['variants'] ) ) {
			Stock::apply( array( array( 'type' => $type, 'id' => $data['id'], 'available' => $data['out_of_stock'] ? 0 : $data['available'] ) ), $held );
			Stock::$ours = true; // Stock::apply switched it off; the rest of this page is still ours.
		}
	}

	private static function write_variations( \WC_Product $product, array $variants, $unchanged ) {
		if ( $unchanged ) {
			return;
		}
		$keep = array();
		foreach ( $variants as $data ) {
			$variation = self::find( 'variant', $data['id'] );
			if ( ! $variation && $data['sku'] ) {
				$match     = wc_get_product( wc_get_product_id_by_sku( $data['sku'] ) );
				$variation = $match && $match->is_type( 'variation' ) && $match->get_parent_id() === $product->get_id() ? $match : null;
			}
			$variation = $variation ? $variation : new \WC_Product_Variation();
			$variation->set_parent_id( $product->get_id() );
			$attributes = array();
			foreach ( $data['options'] as $option ) {
				$attributes[ sanitize_title( $option['name'] ) ] = $option['value'];
			}
			$variation->set_attributes( $attributes );
			$variation->set_status( 'publish' );
			self::set_sku( $variation, $data['sku'] );
			self::set_price( $variation, $data );
			self::set_availability( $variation, $data );
			$variation->update_meta_data( self::VARIANT, $data['id'] );
			$keep[] = $variation->save();
		}

		foreach ( array_diff( $product->get_children(), $keep ) as $id ) {
			$gone = wc_get_product( $id );
			if ( $gone && 'private' !== $gone->get_status() ) {
				$gone->set_status( 'private' ); // How WooCommerce switches a variation off.
				$gone->save();
			}
		}
		\WC_Product_Variable::sync( $product->get_id() );
	}

	private static function set_sku( \WC_Product $product, $sku ) {
		if ( ! $sku || $product->get_sku() === $sku ) {
			return;
		}
		try {
			$product->set_sku( $sku );
		} catch ( \WC_Data_Exception $e ) {
			Plugin::log( "SKU {$sku} is already used by another product." );
		}
	}

	/** Conciar's prices include VAT; the shop's may not. */
	private static function set_price( \WC_Product $product, array $data ) {
		if ( null === $data['price'] || $data['currency'] !== get_woocommerce_currency() ) {
			return;
		}
		$price = (float) $data['price'];
		if ( wc_tax_enabled() && ! wc_prices_include_tax() && $product->is_taxable() ) {
			$rates  = \WC_Tax::get_base_tax_rates( $product->get_tax_class( 'unfiltered' ) );
			$price -= array_sum( \WC_Tax::calc_inclusive_tax( $price, $rates ) );
		}
		$product->set_regular_price( wc_format_decimal( $price, wc_get_rounding_precision(), true ) );
	}

	/** For items Conciar doesn't count: only its "sold out" switch. */
	private static function set_availability( \WC_Product $product, array $data ) {
		if ( null === $data['available'] ) {
			$product->set_manage_stock( false );
			$product->set_stock_status( $data['out_of_stock'] ? 'outofstock' : 'instock' );
		}
	}

	private static function attributes( array $variants ) {
		$values = array();
		foreach ( $variants as $variant ) {
			foreach ( $variant['options'] as $option ) {
				$values[ $option['name'] ][] = $option['value'];
			}
		}

		$attributes = array();
		foreach ( $values as $name => $options ) {
			$attribute = new \WC_Product_Attribute();
			$attribute->set_name( $name );
			$attribute->set_options( array_values( array_unique( $options ) ) );
			$attribute->set_visible( true );
			$attribute->set_variation( true );
			$attribute->set_position( count( $attributes ) );
			$attributes[ sanitize_title( $name ) ] = $attribute;
		}

		return $attributes;
	}

	private static function category_ids( array $names ) {
		$ids = array();
		foreach ( $names as $name ) {
			$term = term_exists( $name, 'product_cat' );
			$term = $term ? $term : wp_insert_term( $name, 'product_cat' );
			if ( ! is_wp_error( $term ) ) {
				$ids[] = (int) $term['term_id'];
			}
		}

		return $ids;
	}

	private static function set_image( \WC_Product $product, $url ) {
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$image = media_sideload_image( $url, $product->get_id(), $product->get_name(), 'id' );
		if ( is_wp_error( $image ) ) {
			Plugin::log( "Image of product {$product->get_id()} not copied: " . $image->get_error_message() );
			return;
		}
		$product->set_image_id( $image );
		$product->save();
	}

	/** After a whole run: linked products Conciar no longer sells become drafts. */
	private static function draft_missing( $run_id ) {
		$gone = get_posts(
			array(
				'post_type'      => 'product',
				'post_status'    => 'publish',
				'fields'         => 'ids',
				'posts_per_page' => -1,
				// phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_query'     => array(
					array( 'key' => self::PRODUCT, 'compare' => 'EXISTS' ),
					array( 'key' => self::SEEN, 'value' => $run_id, 'compare' => '!=' ),
				),
			)
		);
		foreach ( $gone as $id ) {
			$product = wc_get_product( $id );
			$product->set_status( 'draft' );
			$product->update_meta_data( self::DRAFTED, 1 );
			$product->delete_meta_data( self::HASH );
			$product->save();
		}
	}

	// ---------------------------------------------------------------- WooCommerce → Conciar

	/** A product or variation was saved, trashed or restored. */
	public static function changed( $id ) {
		if ( Stock::$ours ) {
			return;
		}
		$type = get_post_type( $id );
		if ( 'product_variation' === $type ) {
			$id = wp_get_post_parent_id( $id );
		} elseif ( 'product' !== $type ) {
			return;
		}
		$args = array( (int) $id );
		if ( $id && ! as_has_scheduled_action( self::ONE, $args, 'conciar' ) ) {
			as_schedule_single_action( time() + 10, self::ONE, $args, 'conciar' );
		}
	}

	/** Right before something is deleted for good: a product can't be read any more later. */
	public static function deleted( $id ) {
		if ( 'product_variation' === get_post_type( $id ) ) {
			self::changed( $id );
		} elseif ( 'product' === get_post_type( $id ) && get_post_meta( $id, self::PRODUCT, true ) ) {
			$product = array(
				'external_id' => (int) $id,
				'conciar_id'  => (int) get_post_meta( $id, self::PRODUCT, true ),
				'name'        => mb_substr( wp_strip_all_tags( get_the_title( $id ) ), 0, 255 ),
				'active'      => false,
			);
			as_schedule_single_action( time() + 10, self::GONE, array( $product ), 'conciar' );
		}
	}

	public static function push_gone( $product ) {
		$result = Api::post( 'products', array( 'products' => array( $product ) ) );
		if ( is_wp_error( $result ) && ! Api::refused( $result ) ) {
			as_schedule_single_action( time() + 600, self::GONE, array( $product ), 'conciar' );
		}
	}

	public static function push_one( $id ) {
		if ( 'woocommerce' === Plugin::setting( 'owner' ) && ! self::obstacle() && ! self::send( array( $id ) ) ) {
			as_schedule_single_action( time() + 600, self::ONE, array( $id ), 'conciar' );
		}
	}

	public static function push( $after, $run_id ) {
		global $wpdb;
		if ( 'woocommerce' !== Plugin::setting( 'owner' ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'product' AND post_status = 'publish' AND ID > %d ORDER BY ID LIMIT 20", $after ) );
		if ( $ids && ! self::send( $ids ) ) {
			return; // Conciar can't be reached; the hourly run starts over and skips what is done.
		}
		if ( self::progress( $run_id, count( $ids ), count( $ids ) < 20 ) && 20 === count( $ids ) ) {
			as_enqueue_async_action( self::PUSH, array( (int) end( $ids ), $run_id ), 'conciar' );
		}
	}

	/** @return bool False when it should be tried again later. */
	private static function send( array $ids ) {
		// Two at once could both count the same open orders into a first stock count.
		if ( ! Lock::take( 'push', 120 ) ) {
			return false;
		}
		try {
			$held     = Orders::held();
			$products = array();
			$hashes   = array();
			foreach ( $ids as $id ) {
				$product = wc_get_product( $id );
				$data    = $product ? self::describe( $product, $held ) : null;
				if ( ! $data ) {
					continue;
				}
				$hash = md5( wp_json_encode( $data ) );
				if ( get_post_meta( $id, self::HASH, true ) !== $hash ) {
					$products[]    = $data;
					$hashes[ $id ] = true;
				}
			}
			if ( ! $products ) {
				return true;
			}

			$result = Api::post( 'products', array( 'products' => $products ), 60 );
			if ( is_wp_error( $result ) && Api::refused( $result ) && count( $products ) > 1 ) {
				// One product is not acceptable; the others shouldn't suffer.
				$result = array( 'products' => array() );
				foreach ( $products as $data ) {
					$one = Api::post( 'products', array( 'products' => array( $data ) ), 60 );
					if ( ! is_wp_error( $one ) ) {
						$result['products'][] = $one['products'][0];
					} elseif ( Api::refused( $one ) ) {
						Plugin::log( "Product {$data['external_id']} refused: " . $one->get_error_message(), 'error' );
					} else {
						return false;
					}
				}
			}
			if ( is_wp_error( $result ) ) {
				Plugin::log( 'Products not sent: ' . $result->get_error_message(), 'error' );
				return Api::refused( $result );
			}

			foreach ( $result['products'] as $saved ) {
				if ( ! $saved['conciar_id'] ) {
					continue;
				}
				update_post_meta( $saved['external_id'], self::PRODUCT, $saved['conciar_id'] );
				foreach ( $saved['variants'] as $variant ) {
					update_post_meta( $variant['external_id'], self::VARIANT, $variant['conciar_id'] );
				}
				// Hashed again now that it is linked: the first count is no longer part of it.
				clean_post_cache( $saved['external_id'] );
				$product = wc_get_product( $saved['external_id'] );
				$data    = $product ? self::describe( $product, $held ) : null;
				if ( $data ) {
					update_post_meta( $saved['external_id'], self::HASH, md5( wp_json_encode( $data ) ) );
				}
			}

			return true;
		} finally {
			Lock::release( 'push' );
		}
	}

	/** A product as Conciar's API takes it, or null for kinds Conciar has no match for (grouped, external …). */
	private static function describe( \WC_Product $product, array $held ) {
		if ( ! $product->is_type( array( 'simple', 'variable' ) ) || '' === $product->get_name() || 'auto-draft' === $product->get_status() ) {
			return null;
		}

		$linked     = (int) $product->get_meta( self::PRODUCT );
		$categories = get_the_terms( $product->get_id(), 'product_cat' );
		$data       = array(
			'external_id' => $product->get_id(),
			'conciar_id'  => $linked ? $linked : null,
			'sku'         => $product->get_sku() ? $product->get_sku() : null,
			'barcode'     => $product->get_global_unique_id() ? $product->get_global_unique_id() : null,
			'name'        => mb_substr( wp_strip_all_tags( $product->get_name() ), 0, 255 ),
			'description' => mb_substr( trim( wp_strip_all_tags( $product->get_description() ? $product->get_description() : $product->get_short_description() ) ), 0, 20000 ),
			'active'      => 'publish' === $product->get_status(),
			'categories'  => is_array( $categories ) ? array_values( wp_list_pluck( array_filter( $categories, static fn ( $t ) => (int) get_option( 'default_product_cat' ) !== $t->term_id ), 'name' ) ) : array(),
			'price'       => $product->is_type( 'variable' ) ? null : self::price( $product ),
		);
		if ( ! $linked && ! $product->is_type( 'variable' ) ) {
			$data['stock'] = self::count( $product, $held );
		}

		if ( $product->is_type( 'variable' ) ) {
			$data['variants'] = array();
			foreach ( $product->get_children() as $id ) {
				$variation = wc_get_product( $id );
				if ( ! $variation ) {
					continue;
				}
				$variant = (int) $variation->get_meta( self::VARIANT );
				$one     = array(
					'external_id' => $id,
					'conciar_id'  => $variant ? $variant : null,
					// WooCommerce gives a variation without a SKU its parent's.
					'sku'         => $variation->get_sku( 'edit' ) ? $variation->get_sku( 'edit' ) : null,
					'price'       => self::price( $variation ),
					'active'      => 'publish' === $variation->get_status(),
					'options'     => self::options( $variation ),
				);
				if ( ! $variant ) {
					$one['stock'] = self::count( $variation, $held );
				}
				$data['variants'][] = $one;
			}
			if ( ! $data['variants'] ) {
				if ( ! $linked ) {
					return null; // Nothing to sell yet.
				}
				$data['active'] = false; // Its last variation was removed.
				unset( $data['variants'] );
			}
		}

		return $data;
	}

	/** What a customer in the shop's own country pays now, VAT included. */
	private static function price( \WC_Product $product ) {
		$price = $product->get_price( 'edit' );
		if ( '' === $price || null === $price ) {
			return null;
		}
		$price = (float) $price;
		if ( wc_tax_enabled() && ! wc_prices_include_tax() && $product->is_taxable() ) {
			$price += array_sum( \WC_Tax::calc_exclusive_tax( $price, \WC_Tax::get_base_tax_rates( $product->get_tax_class( 'unfiltered' ) ) ) );
		}

		return round( $price, 2 );
	}

	/** The first count for Conciar: with what open orders took, because those orders still follow. */
	private static function count( \WC_Product $product, array $held ) {
		return true === $product->get_manage_stock() ? (int) $product->get_stock_quantity() + ( $held[ $product->get_id() ] ?? 0 ) : null;
	}

	private static function options( \WC_Product $variation ) {
		$options = array();
		foreach ( $variation->get_attributes() as $name => $value ) {
			if ( '' === $value ) {
				continue; // "Any".
			}
			$term      = taxonomy_exists( $name ) ? get_term_by( 'slug', $value, $name ) : null;
			$options[] = array(
				'name'  => wc_attribute_label( $name, wc_get_product( $variation->get_parent_id() ) ),
				'value' => $term ? $term->name : $value,
			);
		}

		return $options;
	}
}
