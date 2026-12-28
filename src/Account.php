<?php

namespace Conciar;

defined( 'ABSPATH' ) || exit;

/**
 * The connection to the merchant's Conciar account. The merchant signs in on Conciar's own page
 * (OAuth 2, authorization code with PKCE); this site never sees their password.
 */
class Account {

	const OPTION = 'conciar_account';
	const CRON   = 'conciar_daily';

	public static function init() {
		add_action( 'admin_post_conciar_connect', array( self::class, 'connect' ) );
		add_action( 'admin_post_conciar_callback', array( self::class, 'callback' ) );
		add_action( 'admin_post_conciar_disconnect', array( self::class, 'disconnect' ) );
		add_action( self::CRON, array( self::class, 'daily' ) );
	}

	public static function connected() {
		return (bool) get_option( self::OPTION );
	}

	/** What Conciar said about the account: organization, packages, features, lead forms, channels. */
	public static function get( $key = null ) {
		$account = get_option( self::OPTION, array() );

		return null === $key ? $account : ( $account[ $key ] ?? null );
	}

	public static function has_package( $package ) {
		return in_array( $package, (array) self::get( 'packages' ), true );
	}

	public static function feature( $feature ) {
		return ! empty( self::get( 'features' )[ $feature ] );
	}

	/** Reads the account again: a merchant may have changed packages or added a form. */
	public static function refresh() {
		$account = Api::get( 'connection' );
		if ( ! is_wp_error( $account ) ) {
			update_option( self::OPTION, $account );
		}

		return $account;
	}

	public static function daily() {
		if ( self::connected() ) {
			Api::keep_alive();
			self::refresh();
		}
	}

	// ---------------------------------------------------------------- signing in

	private static function redirect_uri() {
		return admin_url( 'admin-post.php?action=conciar_callback' );
	}

	private static function guard( $nonce = null ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'conciar' ), 403 );
		}
		if ( $nonce ) {
			check_admin_referer( $nonce );
		}
	}

	public static function connect() {
		self::guard( 'conciar_connect' );

		$site = Api::request(
			'POST',
			'/wordpress/v1/register',
			array(
				'site_url'     => site_url(),
				'redirect_uri' => self::redirect_uri(),
			)
		);
		if ( is_wp_error( $site ) ) {
			Admin::back( $site->get_error_message() );
		}

		$verifier = self::random();
		$state    = self::random();
		set_transient(
			'conciar_oauth_' . get_current_user_id(),
			array(
				'state'     => $state,
				'verifier'  => $verifier,
				'client_id' => $site['client_id'],
			),
			30 * MINUTE_IN_SECONDS
		);

		$query = array(
			'client_id'             => $site['client_id'],
			'redirect_uri'          => self::redirect_uri(),
			'response_type'         => 'code',
			'scope'                 => 'wordpress',
			'state'                 => $state,
			'code_challenge'        => self::base64url( hash( 'sha256', $verifier, true ) ),
			'code_challenge_method' => 'S256',
			'prompt'                => 'consent',
		);

		// To Conciar's sign-in page, on purpose another site.
		wp_redirect( untrailingslashit( CONCIAR_API_URL ) . '/oauth/authorize?' . http_build_query( $query ) ); // phpcs:ignore WordPress.Security.SafeRedirect
		exit;
	}

	/** Conciar sends the merchant back here. `state` takes the place of a nonce. */
	public static function callback() {
		self::guard();

		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$key   = 'conciar_oauth_' . get_current_user_id();
		$login = get_transient( $key );
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		$code  = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		// phpcs:enable

		if ( ! is_array( $login ) || '' === $state || ! hash_equals( $login['state'], $state ) ) {
			Admin::back( __( 'Your sign-in took too long or was started somewhere else. Try again.', 'conciar' ) );
		}
		delete_transient( $key );

		if ( '' === $code ) {
			Admin::back( __( 'You did not connect Conciar. Nothing was changed.', 'conciar' ) );
		}

		$answer = Api::request(
			'POST',
			'/oauth/token',
			array(
				'grant_type'    => 'authorization_code',
				'client_id'     => $login['client_id'],
				'redirect_uri'  => self::redirect_uri(),
				'code_verifier' => $login['verifier'],
				'code'          => $code,
			)
		);
		if ( is_wp_error( $answer ) || empty( $answer['access_token'] ) || empty( $answer['refresh_token'] ) ) {
			Admin::back( is_wp_error( $answer ) ? $answer->get_error_message() : __( 'Conciar could not finish the sign-in. Try again.', 'conciar' ) );
		}

		$before = self::get( 'organization' )['guid'] ?? get_option( 'conciar_last_guid' );
		Api::store( $answer, $login['client_id'] );
		$account = self::refresh();
		if ( is_wp_error( $account ) ) {
			Admin::back( $account->get_error_message() );
		}

		$guid = $account['organization']['guid'];
		if ( $before && $before !== $guid ) {
			// Another business: what was linked belongs to the previous one.
			Woo\Catalogue::forget();
			delete_option( 'conciar_settings' );
			delete_option( 'conciar_connected_at' );
		}
		update_option( 'conciar_last_guid', $guid, false );
		add_option( 'conciar_connected_at', time(), '', false );
		delete_option( 'conciar_stock_cursor' );
		delete_option( Api::PROBLEM );

		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON );
		}
		if ( class_exists( 'WooCommerce' ) && ! empty( $account['features']['orders'] ) ) {
			Woo\Outbox::install();
			Woo\Orders::adopt_open_orders();
		}

		Admin::back( __( 'Connected to Conciar.', 'conciar' ), 'success' );
	}

	public static function disconnect() {
		self::guard( 'conciar_disconnect' );

		$result = Api::delete( 'connection' );
		self::forget();

		if ( is_wp_error( $result ) && 401 !== Api::status( $result ) && 403 !== Api::status( $result ) ) {
			Admin::back( __( 'Disconnected here, but Conciar could not be reached. Also remove this site in my.conciar.com under Settings → Security → Logged-in devices.', 'conciar' ) );
		}
		Admin::back( __( 'Disconnected from Conciar.', 'conciar' ), 'success' );
	}

	/**
	 * Ends the connection on this side. Product links and the moment of the first connection stay:
	 * orders paid while disconnected lowered the shop's stock, so connecting again sends them.
	 */
	private static function forget() {
		Vault::clear();
		delete_option( self::OPTION );
		delete_option( Api::PROBLEM );
		delete_option( 'conciar_stock_cursor' );
		wp_clear_scheduled_hook( self::CRON );
		Plugin::unschedule();
	}

	private static function random() {
		return self::base64url( random_bytes( 48 ) );
	}

	private static function base64url( $bytes ) {
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
	}
}
