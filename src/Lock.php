<?php

namespace Conciar;

defined( 'ABSPATH' ) || exit;

/** A lock between requests: the options table refuses a second row with the same name. */
class Lock {

	public static function take( $name, $seconds ) {
		global $wpdb;
		$option = 'conciar_lock_' . $name;

		// phpcs:disable WordPress.DB
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND CAST(option_value AS UNSIGNED) < %d", $option, time() ) );

		return 1 === (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $option, time() + $seconds ) );
		// phpcs:enable
	}

	public static function release( $name ) {
		global $wpdb;
		$wpdb->delete( $wpdb->options, array( 'option_name' => 'conciar_lock_' . $name ) ); // phpcs:ignore WordPress.DB
	}
}
