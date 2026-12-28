<?php

namespace Conciar;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the tokens encrypted in the database, with a key from wp-config.php, so a copy of the
 * database alone gives nobody access to the merchant's Conciar account.
 */
class Vault {

	const OPTION = 'conciar_tokens';

	private static function key() {
		return sodium_crypto_generichash( wp_salt( 'secure_auth' ) . 'conciar', '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
	}

	public static function save( array $tokens ) {
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$box   = sodium_crypto_secretbox( wp_json_encode( $tokens ), $nonce, self::key() );
		update_option( self::OPTION, base64_encode( $nonce . $box ), false ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
	}

	/** The tokens, or null when there are none or the keys in wp-config.php were changed. */
	public static function read() {
		$raw = base64_decode( (string) get_option( self::OPTION, '' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		if ( ! $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return null;
		}

		$plain  = sodium_crypto_secretbox_open(
			substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
			substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
			self::key()
		);
		$tokens = false === $plain ? null : json_decode( $plain, true );

		return is_array( $tokens ) ? $tokens : null;
	}

	public static function clear() {
		delete_option( self::OPTION );
	}
}
