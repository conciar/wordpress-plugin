<?php

namespace Conciar;

defined( 'ABSPATH' ) || exit;

/** Calls to Conciar's wordpress/v1 API. Every call gives the decoded answer or a WP_Error with data.status. */
class Api {

	const PROBLEM = 'conciar_problem';

	public static function get( $path, array $query = array(), $timeout = 20 ) {
		return self::call( 'GET', $query ? $path . '?' . http_build_query( $query ) : $path, null, $timeout );
	}

	public static function post( $path, array $body, $timeout = 30 ) {
		return self::call( 'POST', $path, $body, $timeout );
	}

	public static function delete( $path ) {
		return self::call( 'DELETE', $path, null, 15 );
	}

	private static function call( $method, $path, $body, $timeout ) {
		$token = self::token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$result = self::request( $method, '/wordpress/v1/' . $path, $body, $timeout, $token );

		// Another request may have renewed the token in between: read it again, once.
		if ( 401 === self::status( $result ) ) {
			$fresh = self::token( $token );
			if ( is_wp_error( $fresh ) ) {
				return $fresh;
			}
			$result = self::request( $method, '/wordpress/v1/' . $path, $body, $timeout, $fresh );
		}

		$status = self::status( $result );
		if ( 401 === $status || ( 403 === $status && 'not_connected' === $result->get_error_code() ) ) {
			self::problem( 'reconnect' );
		} elseif ( 402 === $status ) {
			self::problem( 'subscription' );
		} elseif ( ! is_wp_error( $result ) && get_option( self::PROBLEM ) ) {
			delete_option( self::PROBLEM );
		}

		return $result;
	}

	/**
	 * Any request to Conciar.
	 *
	 * @return array|\WP_Error
	 */
	public static function request( $method, $path, $body = null, $timeout = 20, $token = null ) {
		$headers = array( 'Accept' => 'application/json' );
		if ( $token ) {
			$headers['Authorization'] = 'Bearer ' . $token;
		}
		if ( null !== $body ) {
			$headers['Content-Type'] = 'application/json';
		}

		$response = wp_remote_request(
			untrailingslashit( CONCIAR_API_URL ) . $path,
			array(
				'method'      => $method,
				'timeout'     => $timeout,
				'redirection' => 0,
				'headers'     => $headers,
				'body'        => null === $body ? null : wp_json_encode( $body ),
				'user-agent'  => 'ConciarWordPress/' . CONCIAR_VERSION,
			)
		);

		if ( is_wp_error( $response ) ) {
			return new \WP_Error( 'unreachable', __( 'Conciar could not be reached. Try again in a moment.', 'conciar' ), array( 'status' => 0, 'detail' => $response->get_error_message() ) );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$data   = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $status < 200 || $status >= 300 || ! is_array( $data ) ) {
			return new \WP_Error(
				is_array( $data ) ? (string) ( $data['code'] ?? $data['error'] ?? 'http_' . $status ) : 'http_' . $status,
				is_array( $data ) && ! empty( $data['message'] ) ? (string) $data['message'] : __( 'Conciar could not handle this request. Try again in a moment.', 'conciar' ),
				array( 'status' => $status >= 200 && $status < 300 ? 502 : $status )
			);
		}

		return $data;
	}

	/** The HTTP status of a failed call, 0 when Conciar wasn't reached, null when it went well. */
	public static function status( $result ) {
		return is_wp_error( $result ) ? (int) ( $result->get_error_data()['status'] ?? 0 ) : null;
	}

	/** Whether sending the same thing again can't help. */
	public static function refused( $result ) {
		return in_array( self::status( $result ), array( 400, 404, 413, 422 ), true );
	}

	/**
	 * A token that is valid now. A refresh token works once, so only one request may use it: the
	 * others wait for its result.
	 *
	 * @param string|null $rejected A token Conciar just refused.
	 * @return string|\WP_Error
	 */
	private static function token( $rejected = null ) {
		for ( $try = 0; $try < 20; $try++ ) {
			wp_cache_delete( Vault::OPTION, 'options' );
			$tokens = Vault::read();
			if ( ! $tokens ) {
				self::problem( 'reconnect' );
				return new \WP_Error( 'not_connected', __( 'This site is not connected to Conciar.', 'conciar' ), array( 'status' => 401 ) );
			}

			$usable = $tokens['access'] !== $rejected && $tokens['expires'] > time() + 60;
			if ( $usable ) {
				return $tokens['access'];
			}

			if ( Lock::take( 'token', 45 ) ) {
				try {
					return self::refresh( $tokens );
				} finally {
					Lock::release( 'token' );
				}
			}
			usleep( 500000 );
		}

		return new \WP_Error( 'busy', __( 'Conciar could not be reached. Try again in a moment.', 'conciar' ), array( 'status' => 0 ) );
	}

	private static function refresh( array $tokens ) {
		// Someone may have finished renewing just before this request got the lock.
		wp_cache_delete( Vault::OPTION, 'options' );
		$now = Vault::read();
		if ( $now && $now['access'] !== $tokens['access'] ) {
			return $now['access'];
		}

		$result = self::request(
			'POST',
			'/oauth/token',
			array(
				'grant_type'    => 'refresh_token',
				'client_id'     => $tokens['client_id'],
				'refresh_token' => $tokens['refresh'],
			)
		);
		if ( is_wp_error( $result ) ) {
			if ( in_array( self::status( $result ), array( 400, 401 ), true ) ) {
				self::problem( 'reconnect' );
				return new \WP_Error( 'not_connected', __( 'The connection to Conciar has ended. Connect again.', 'conciar' ), array( 'status' => 401 ) );
			}
			return $result;
		}

		return self::store( $result, $tokens['client_id'] );
	}

	/** Keeps the answer of oauth/token and gives its access token. */
	public static function store( array $answer, $client_id ) {
		Vault::save(
			array(
				'client_id' => $client_id,
				'access'    => $answer['access_token'],
				'refresh'   => $answer['refresh_token'],
				'expires'   => time() + (int) $answer['expires_in'],
			)
		);

		return $answer['access_token'];
	}

	/** Renews long before the refresh token ends (30 days), so a quiet site stays connected. */
	public static function keep_alive() {
		$tokens = Vault::read();
		if ( $tokens && $tokens['expires'] < time() + 7 * DAY_IN_SECONDS && Lock::take( 'token', 45 ) ) {
			try {
				self::refresh( $tokens );
			} finally {
				Lock::release( 'token' );
			}
		}
	}

	private static function problem( $what ) {
		if ( get_option( self::PROBLEM ) !== $what ) {
			update_option( self::PROBLEM, $what );
		}
	}
}
