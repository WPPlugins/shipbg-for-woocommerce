<?php
/**
 * ConciergeOffer file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.7.0
 */

declare(strict_types=1);

namespace ShipBG\WooCommerce\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use ShipBG\WooCommerce\API\Client;
use ShipBG\WooCommerce\API\Exceptions\ApiException;
use ShipBG\WooCommerce\Core\Plugin;
use ShipBG\WooCommerce\Services\AuthService;
use ShipBG\WooCommerce\Services\CarrierService;

/**
 * Shared admin concierge onboarding offer.
 */
class ConciergeOffer {

	/**
	 * Stable identifier for the persistent-dismiss mechanism.
	 *
	 * @var string
	 */
	const NOTICE_ID = 'concierge_offer';

	/**
	 * Render counter used to avoid duplicate modal IDs when the wizard renders
	 * the same offer in multiple steps.
	 *
	 * @var int
	 */
	private static $render_count = 0;

	/**
	 * Render the shared concierge offer.
	 *
	 * @param string $source Surface source: wizard or settings.
	 */
	public static function render( string $source ): void {
		$state = self::state( $source );

		if ( ! $state['should_render'] ) {
			return;
		}

		++self::$render_count;
		$state['modal_id'] = 'shipbg-concierge-modal-' . self::$render_count;

		$plugin_dir = defined( 'SHIPBG_PLUGIN_DIR' ) ? SHIPBG_PLUGIN_DIR : dirname( __DIR__, 2 ) . '/';
		require $plugin_dir . 'templates/admin/partials/concierge-offer.php';
	}

	/**
	 * Build the offer state used by the partial.
	 *
	 * @param string $source Surface source.
	 * @return array<string, mixed>
	 */
	private static function state( string $source ): array {
		$auth         = new AuthService();
		$is_connected = $auth->is_connected();
		$client       = self::api_client( $auth );
		$status       = self::status( $client );
		$pending      = true === ( $status['pending'] ?? false );
		$incomplete   = self::onboarding_incomplete( $is_connected, $client );
		$dismissed    = DismissibleNotices::is_dismissed( self::NOTICE_ID );

		return array(
			'should_render'     => ! $pending && $incomplete && ! $dismissed,
			'pending'           => $pending,
			'status'            => is_string( $status['status'] ?? null ) ? $status['status'] : null,
			'source'            => 'settings' === $source ? 'settings' : 'wizard',
			'notice_id'         => self::NOTICE_ID,
			'notice_signature'  => '',
			'can_submit'        => $is_connected && $client instanceof Client,
			'is_connected'      => $is_connected,
			'selected_carriers' => self::selected_carriers(),
			'prefill_email'     => self::prefill_email(),
			'prefill_phone'     => self::prefill_phone(),
		);
	}

	/**
	 * Get a real admin/user email for prefilling the request form.
	 */
	private static function prefill_email(): string {
		$user = function_exists( 'wp_get_current_user' ) ? wp_get_current_user() : null;
		if ( $user instanceof \WP_User && is_email( $user->user_email ) ) {
			return $user->user_email;
		}

		$email = get_option( 'admin_email', '' );

		return is_string( $email ) && is_email( $email ) ? $email : '';
	}

	/**
	 * Get a real WooCommerce/WordPress user phone for prefilling the request form.
	 */
	private static function prefill_phone(): string {
		$user = function_exists( 'wp_get_current_user' ) ? wp_get_current_user() : null;
		if ( ! $user instanceof \WP_User || 0 === (int) $user->ID ) {
			return '';
		}

		$phone = get_user_meta( (int) $user->ID, 'billing_phone', true );

		return is_string( $phone ) ? $phone : '';
	}

	/**
	 * Check whether onboarding is incomplete.
	 *
	 * @param bool        $is_connected Whether the API token exists.
	 * @param Client|null $client       API client when connected.
	 */
	private static function onboarding_incomplete( bool $is_connected, ?Client $client ): bool {
		if ( ! $is_connected ) {
			return true;
		}

		if ( 'yes' !== get_option( SetupWizard::OPTION_COMPLETED ) ) {
			return true;
		}

		return 0 === self::verified_carrier_count( $client );
	}

	/**
	 * Count carrier accounts that already have credentials.
	 *
	 * @param Client|null $client API client.
	 */
	private static function verified_carrier_count( ?Client $client ): int {
		if ( ! $client instanceof Client ) {
			return 0;
		}

		try {
			$accounts = ( new CarrierService( $client ) )->list_accounts();
		} catch ( ApiException $exception ) {
			return 0;
		}

		$count = 0;
		foreach ( $accounts as $account ) {
			if ( is_array( $account ) && ! empty( $account['has_credentials'] ) ) {
				++$count;
			}
		}

		return $count;
	}

	/**
	 * Read the concierge status from the backend.
	 *
	 * @param Client|null $client API client.
	 * @return array<string, mixed>
	 */
	private static function status( ?Client $client ): array {
		if ( ! $client instanceof Client ) {
			return array();
		}

		try {
			$response = $client->get( '/onboarding/concierge' );
		} catch ( ApiException $exception ) {
			return array();
		}

		return is_array( $response ) ? $response : array();
	}

	/**
	 * Create the current API client if a token exists.
	 *
	 * @param AuthService $auth Auth service.
	 */
	private static function api_client( AuthService $auth ): ?Client {
		$token = $auth->get_token();

		if ( empty( $token ) ) {
			return null;
		}

		return new Client( (string) Plugin::get_api_url(), $token );
	}

	/**
	 * Get selected wizard carrier slugs.
	 *
	 * @return array<int, string>
	 */
	private static function selected_carriers(): array {
		$selected = get_option( SetupWizard::OPTION_SELECTED_CARRIERS, array() );

		if ( ! is_array( $selected ) ) {
			return array();
		}

		return CarrierService::filter_available_carriers( array_map( array( self::class, 'sanitize_slug' ), $selected ) );
	}

	/**
	 * Normalize a carrier slug without depending on WordPress globals.
	 *
	 * @param mixed $value Raw value.
	 */
	private static function sanitize_slug( $value ): string {
		$slug = preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) );

		return null === $slug ? '' : $slug;
	}
}
