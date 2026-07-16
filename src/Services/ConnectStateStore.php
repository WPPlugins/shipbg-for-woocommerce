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
	 * Private option name prefix.
	 *
	 * @var string
	 */
	public const OPTION_PREFIX = 'shipbg_connect_state_';

	/**
	 * Create a state record for the user starting Connect.
	 *
	 * @param int $user_id User ID that initiated Connect.
	 * @return string|false State token, or false when it could not be persisted.
	 */
	public function create( int $user_id ) {
		if ( $user_id <= 0 ) {
			return false;
		}

		try {
			$state = bin2hex( random_bytes( 32 ) );
		} catch ( \Throwable $exception ) {
			Logger::error( 'Unable to generate a Connect state token.' );

			return false;
		}

		$record = array(
			'user_id'    => $user_id,
			'expires_at' => time() + self::TTL,
		);

		if ( ! add_option( $this->option_name( $state ), $record, '', false ) ) {
			Logger::error( 'Unable to persist Connect state.' );

			return false;
		}

		$stored_record = get_option( $this->option_name( $state ), false );

		if ( $record !== $stored_record ) {
			delete_option( $this->option_name( $state ) );
			Logger::error( 'Connect state was not readable after it was persisted.' );

			return false;
		}

		$this->prune_expired();

		return $state;
	}

	/**
	 * Consume a valid state record before exchanging its authorization code.
	 *
	 * @param string $state State token from the callback.
	 * @return int|false Initiating user ID, or false when state is invalid or expired.
	 */
	public function consume( string $state ) {
		if ( ! $this->is_valid_state( $state ) ) {
			return false;
		}

		$option_name = $this->option_name( $state );
		$record      = get_option( $option_name, false );

		if ( ! is_array( $record ) || ! $this->is_valid_record( $record ) ) {
			if ( false !== $record ) {
				delete_option( $option_name );
			}

			return false;
		}

		if ( ! delete_option( $option_name ) ) {
			return false;
		}

		return (int) $record['user_id'];
	}

	/**
	 * Build the option name without retaining the bearer token in the database.
	 *
	 * @param string $state State token.
	 * @return string
	 */
	private function option_name( string $state ): string {
		return self::OPTION_PREFIX . hash( 'sha256', $state );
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

		return $user_id > 0 && $expires_at > time();
	}

	/**
	 * Remove expired state records when a new Connect flow starts.
	 *
	 * @return void
	 */
	private function prune_expired(): void {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return;
		}

		$like         = $wpdb->esc_like( self::OPTION_PREFIX ) . '%';
		$option_names = $wpdb->get_col(
			$wpdb->prepare(
				// @phpstan-ignore-next-line argument.type (wpdb table names are runtime-configured by the WordPress database prefix).
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
				$like
			)
		);

		foreach ( $option_names as $option_name ) {
			if ( ! is_string( $option_name ) ) {
				continue;
			}

			$record = get_option( $option_name, false );

			if ( is_array( $record ) && ! $this->is_valid_record( $record ) ) {
				delete_option( $option_name );
			}
		}
	}
}
