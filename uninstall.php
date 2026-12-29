<?php
/**
 * Removes what the plugin stored. Pages, products and orders stay.
 *
 * @package Conciar
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

foreach ( array( 'conciar_tokens', 'conciar_account', 'conciar_settings', 'conciar_connected_at', 'conciar_problem', 'conciar_db', 'conciar_stock_cursor', 'conciar_catalogue_run', 'conciar_lock_token', 'conciar_lock_outbox', 'conciar_lock_push', 'conciar_last_guid', 'woocommerce_conciar_settings' ) as $conciar_option ) {
	delete_option( $conciar_option );
}

// phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'conciar_outbox' ) );
