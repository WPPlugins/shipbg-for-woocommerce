<?php
/**
 * ConnectStateStore file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.8.2
 */

namespace ShipBG\WooCommerce\Services;

use ShipBG\WooCommerce\Core\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Persists short-lived, one-time Connect callback state.
 *
 * Each record is a transient that expires with the state itself, so an
 * abandoned Connect popup leaves nothing behind once its five minutes pass.
 *
 * @since 1.8.2
 */
class ConnectStateStore {

	/**
	 * State lifetime in seconds.
	 *
	 * @var int
	 */
	public const TTL = 300;

	/**
	 * Transient name prefix.
	 *
	 * @var string
	 */
	public const TRANSIENT_PREFIX = 'shipbg_connect_state_';

	/**
	 * Option name prefix of the plain options that held state up to 1.9.2.
	 *
	 * @var string
	 */
	public const LEGACY_OPTION_PREFIX = 'shipbg_connect_state_';

	/**
	 * Create a state record for the user starting Connect.
	 *
	 * The redirect URI is kept exactly as sent to the authorize page: the token
	 * exchange must repeat it byte for byte, and rebuilding it later can differ
	 * (language plugins rewrite home_url() per request, e.g. `/bg/wp-json/`).
	 *
	 * @param int    $user_id      User ID that initiated Connect.
	 * @param string $redirect_uri Redirect URI sent to the authorize page.
	 * @return string|false State token, or false when it could not be persisted.
	 */
	public function create( int $user_id, string $redirect_uri ) {
		if ( $user_id <= 0 || '' === $redirect_uri ) {
			return false;
		}

		try {
			$state = bin2hex( random_bytes( 32 ) );
		} catch ( \Throwable $exception ) {
			Logger::error( 'Unable to generate a Connect state token.' );

			return false;
		}

		$record = array(
			'user_id'      => $user_id,
			'redirect_uri' => $redirect_uri,
			'expires_at'   => time() + self::TTL,
		);

		$this->prune_stale();

		$transient = $this->transient_name( $state );

		if ( ! set_transient( $transient, $record, self::TTL ) ) {
			Logger::error( 'Unable to persist Connect state.' );

			return false;
		}

		if ( get_transient( $transient ) !== $record ) {
			delete_transient( $transient );
			Logger::error( 'Connect state was not readable after it was persisted.' );

			return false;
		}

		return $state;
	}

	/**
	 * Consume a valid state record before exchanging its authorization code.
	 *
	 * @param string $state State token from the callback.
	 * @return array{user_id: int, redirect_uri: string}|false Initiating user ID and the authorized
	 *                                                       redirect URI, or false when state is invalid or expired.
	 */
	public function consume( string $state ) {
		if ( ! $this->is_valid_state( $state ) ) {
			return false;
		}

		$transient = $this->transient_name( $state );
		$record    = get_transient( $transient );

		if ( ! is_array( $record ) || ! $this->is_valid_record( $record ) ) {
			if ( false !== $record ) {
				delete_transient( $transient );
			}

			return false;
		}

		// Only the request that actually removes the record may use it, so a
		// replayed callback racing the first one is rejected.
		if ( ! delete_transient( $transient ) ) {
			return false;
		}

		return array(
			'user_id'      => (int) $record['user_id'],
			'redirect_uri' => $record['redirect_uri'],
		);
	}

	/**
	 * Build the transient name without retaining the bearer token in the database.
	 *
	 * @param string $state State token.
	 * @return string
	 */
	private function transient_name( string $state ): string {
		return self::TRANSIENT_PREFIX . hash( 'sha256', $state );
	}

	/**
	 * Validate the expected random token format.
	 *
	 * @param string $state State token.
	 * @return bool
	 */
	private function is_valid_state( string $state ): bool {
		return 1 === preg_match( '/\\A[a-f0-9]{64}\\z/', $state );
	}

	/**
	 * Validate a persisted state record.
	 *
	 * @param array<mixed> $record State record.
	 * @return bool
	 */
	private function is_valid_record( array $record ): bool {
		$user_id    = isset( $record['user_id'] ) ? (int) $record['user_id'] : 0;
		$expires_at = isset( $record['expires_at'] ) ? (int) $record['expires_at'] : 0;

		// A record without the redirect URI (written by an older plugin version) cannot finish the exchange.
		return $user_id > 0
			&& $expires_at > time()
			&& isset( $record['redirect_uri'] )
			&& is_string( $record['redirect_uri'] )
			&& '' !== $record['redirect_uri'];
	}

	/**
	 * Remove leftovers when a new Connect flow starts: every pre-transient state
	 * option, and state transients past their timeout that WordPress has not
	 * garbage-collected yet (with an object cache they expire on their own).
	 *
	 * @return void
	 */
	private function prune_stale(): void {
		/**
		 * WordPress database handle.
		 *
		 * @var \wpdb|null $wpdb
		 */
		global $wpdb;

		if ( ! is_object( $wpdb ) ) {
			return;
		}

		$legacy_options = $wpdb->get_col(
			$wpdb->prepare(
				// @phpstan-ignore-next-line argument.type (wpdb table names are runtime-configured by the WordPress database prefix).
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
				$wpdb->esc_like( self::LEGACY_OPTION_PREFIX ) . '%'
			)
		);

		foreach ( (array) $legacy_options as $option_name ) {
			if ( is_string( $option_name ) ) {
				delete_option( $option_name );
			}
		}

		$timeout_prefix   = '_transient_timeout_';
		$expired_timeouts = $wpdb->get_col(
			$wpdb->prepare(
				// @phpstan-ignore-next-line argument.type (wpdb table names are runtime-configured by the WordPress database prefix).
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value < %d",
				$wpdb->esc_like( $timeout_prefix . self::TRANSIENT_PREFIX ) . '%',
				time()
			)
		);

		foreach ( (array) $expired_timeouts as $timeout_name ) {
			if ( is_string( $timeout_name ) ) {
				delete_transient( substr( $timeout_name, strlen( $timeout_prefix ) ) );
			}
		}
	}
}
