<?php
/**
 * CarrierService file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Services;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


defined( 'ABSPATH' ) || exit;

use ShipBG\WooCommerce\API\Client;
use ShipBG\WooCommerce\API\Exceptions\ApiException;

/**
 * Carrier account management service.
 *
 * Provides CRUD operations for carrier accounts via the ShipBG API.
 * Carrier credentials are stored remotely; only account UUIDs are
 * persisted locally in the `shipbg_carrier_accounts` WordPress option.
 *
 * @since 1.0.0
 */
class CarrierService {

	/**
	 * Supported carrier slugs mapped to display names.
	 *
	 * @var array<string, string>
	 */
	const CARRIERS = array(
		'econt'   => 'Econt Express',
		'speedy'  => 'Speedy',
		'boxnow'  => 'BoxNow',
		'pigeon'  => 'Pigeon',
		'sameday' => 'Sameday',
		'postone' => 'PostOne',
		'direx'   => 'Direx',
		// Coming soon — kept last so they sort to the bottom everywhere
		// (wizard + settings iterate this map's order via get_supported_carriers()).
		'bgpost'  => 'Bulgarian Posts',
		'a1post'  => 'A1 Post',
	);

	/**
	 * Carrier integrations that are visible but not yet available to merchants.
	 *
	 * @var array<string, string>
	 */
	const UNAVAILABLE_CARRIERS = array(
		'bgpost' => 'coming_soon',
		'a1post' => 'coming_soon',
	);

	/**
	 * Transient TTL (seconds) for slow-changing carrier reference reads.
	 *
	 * The order metabox renders these (manifest, accounts, defaults) on every
	 * admin pageview. Without caching, each render makes synchronous backend
	 * round-trips that block an Apache worker — and stall hard whenever the
	 * backend is busy. They change only when the merchant edits carrier
	 * settings, so a short TTL plus explicit busting on mutation is safe.
	 *
	 * @var int
	 */
	private const CACHE_TTL = 300;

	/**
	 * API client instance.
	 *
	 * @var Client
	 */
	private $client;

	/**
	 * Carrier manifest cache for the current request.
	 *
	 * @var array<string, array<string, mixed>>|null
	 */
	private $carrier_manifest = null;

	/**
	 * Constructor.
	 *
	 * @param  Client $client  API client instance.
	 */
	public function __construct( Client $client ) {
		$this->client = $client;
	}

	/**
	 * List all carrier accounts from the ShipBG API.
	 *
	 * Calls GET /carrier-accounts and returns the array of carrier accounts.
	 *
	 * @since 1.0.0
	 *
	 * @return array<int, array<string, mixed>> Array of carrier account data.
	 *
	 * @throws ApiException If the API request fails.
	 */
	public function list_accounts(): array {
		$cached = get_transient( 'shipbg_cc_accounts' );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$response = $this->client->get( '/carrier-accounts' );
		if ( ! is_array( $response ) ) {
			return array();
		}

		set_transient( 'shipbg_cc_accounts', $response, self::CACHE_TTL );

		return $response;
	}

	/**
	 * Fetch the carrier manifest from the ShipBG API, indexed by slug.
	 *
	 * Fail-closed: any failure (network error, malformed payload) returns an
	 * empty array so the UI degrades by HIDING sandbox toggles rather than
	 * showing them for carriers that may not support sandbox.
	 *
	 * @since 1.2.0
	 *
	 * @return array<string, array<string, mixed>> Map of carrier slug to manifest entry.
	 */
	public function get_carrier_manifest(): array {
		if ( null !== $this->carrier_manifest ) {
			return $this->carrier_manifest;
		}

		$cached = get_transient( 'shipbg_cc_manifest' );
		if ( is_array( $cached ) ) {
			$this->carrier_manifest = $cached;

			return $cached;
		}

		try {
			$response = $this->client->get( '/carriers' );
			$data     = $response['data'] ?? $response;
			if ( ! is_array( $data ) ) {
				$this->carrier_manifest = array();

				return $this->carrier_manifest;
			}

			$by_slug = array();
			foreach ( $data as $entry ) {
				if ( is_array( $entry ) && is_string( $entry['slug'] ?? null ) ) {
					$by_slug[ $entry['slug'] ] = $entry;
				}
			}

			set_transient( 'shipbg_cc_manifest', $by_slug, self::CACHE_TTL );
			$this->carrier_manifest = $by_slug;

			return $this->carrier_manifest;
		} catch ( ApiException $api_exception ) {
			$this->carrier_manifest = array();

			return $this->carrier_manifest;
		}
	}

	/**
	 * Invalidate the cached carrier reference reads.
	 *
	 * Called whenever an account is created, updated or deleted so the metabox
	 * and settings UI reflect the change on the next render instead of waiting
	 * out the TTL.
	 *
	 * @since 1.7.0
	 */
	public function flush_caches(): void {
		self::flush_reference_caches();
		$this->carrier_manifest = null;
	}

	/**
	 * Delete the cached carrier reference reads (manifest, defaults, accounts).
	 *
	 * Also called by the API client when the backend starts answering under a
	 * different API contract, since all three describe that contract.
	 *
	 * @since 1.9.3
	 */
	public static function flush_reference_caches(): void {
		delete_transient( 'shipbg_cc_accounts' );
		delete_transient( 'shipbg_cc_manifest' );
		delete_transient( 'shipbg_cc_defaults_live' );
		delete_transient( 'shipbg_cc_defaults_test' );
	}

	/**
	 * Fetch the capabilities of a carrier account.
	 *
	 * Calls the unified capabilities endpoint which returns whatever
	 * carrier-specific data is relevant for the account: Speedy contracts +
	 * services, Econt agreements, Sameday pickup points, etc. Callers should
	 * read only the fields applicable to the carrier they care about.
	 *
	 * Response shape: {carrier, contracts?, services?, agreements?, pickup_points?, ...}
	 *
	 * @since 1.7.0
	 *
	 * @param  string $account_id  Carrier account UUID.
	 * @return array<string, mixed>  Capabilities payload.
	 *
	 * @throws ApiException If the API request fails.
	 */
	public function get_capabilities( string $account_id ): array {
		$response = $this->client->get( '/carrier-accounts/' . $account_id . '/capabilities' );
		$data     = $response['data'] ?? $response;

		return is_array( $data ) ? $data : array();
	}

	/**
	 * Get Econt COD agreements (profiles) for a carrier account.
	 *
	 * Reads from the unified carrier capabilities endpoint and returns the
	 * `agreements` array containing COD collection agreement details.
	 *
	 * @since 1.0.0
	 *
	 * @param  string $account_id  Carrier account UUID.
	 * @return array<int, array<string, mixed>>  Array of agreement data.
	 *
	 * @throws ApiException If the API request fails.
	 */
	public function get_econt_agreements( string $account_id ): array {
		$capabilities = $this->get_capabilities( $account_id );
		$agreements   = $capabilities['agreements'] ?? array();

		return is_array( $agreements ) ? array_values( $agreements ) : array();
	}

	/**
	 * Delete a carrier account via the ShipBG API.
	 *
	 * Removes the account from the ShipBG API and clears the local UUID mapping.
	 *
	 * @since 1.0.0
	 *
	 * @param  string $id  Carrier account UUID.
	 * @return bool True on success.
	 *
	 * @throws ApiException If the API request fails.
	 */
	public function delete_account( string $id ): bool {
		$this->client->delete( '/carrier-accounts/' . $id );

		$this->flush_caches();

		return true;
	}

	/**
	 * Get only active carrier accounts that have credentials configured.
	 *
	 * Filters the full account list to return only accounts where
	 * is_active is true and has_credentials is true.
	 *
	 * @since 1.0.0
	 *
	 * @return array<int, array<string, mixed>> Array of active carrier accounts with credentials.
	 *
	 * @throws ApiException If the API request fails.
	 */
	public function get_active_carriers(): array {
		$accounts = $this->list_accounts();

		return array_values(
			array_filter(
				$accounts,
				static function ( array $account ): bool {
					$carrier = isset( $account['carrier'] ) ? (string) $account['carrier'] : '';

					return ! self::is_carrier_unavailable( $carrier ) && ! empty( $account['is_active'] ) && ! empty( $account['has_credentials'] );
				}
			)
		);
	}

	/**
	 * Get all supported carrier definitions.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, string> Map of carrier slug to carrier display name.
	 */
	public static function get_supported_carriers(): array {
		return self::CARRIERS;
	}

	/**
	 * Check whether a carrier is visible but temporarily unavailable.
	 *
	 * @param string $carrier Carrier slug.
	 * @return bool True when the carrier should render as coming soon.
	 */
	public static function is_carrier_unavailable( string $carrier ): bool {
		return isset( self::UNAVAILABLE_CARRIERS[ strtolower( $carrier ) ] );
	}

	/**
	 * Get the unavailable carrier slugs.
	 *
	 * @return array<int, string>
	 */
	public static function get_unavailable_carriers(): array {
		return array_keys( self::UNAVAILABLE_CARRIERS );
	}

	/**
	 * The carrier's display name, e.g. "BoxNow" for "boxnow".
	 *
	 * A slug this plugin version does not know is shown as it is: it is the
	 * carrier's real identifier, not an invented name.
	 *
	 * @param string $carrier Carrier slug.
	 * @return string
	 */
	public static function display_name( string $carrier ): string {
		return self::CARRIERS[ strtolower( $carrier ) ] ?? $carrier;
	}

	/**
	 * Remove temporarily unavailable carrier slugs from an input list.
	 *
	 * @param array<int, string> $carriers Carrier slugs.
	 * @return array<int, string>
	 */
	public static function filter_available_carriers( array $carriers ): array {
		return array_values(
			array_filter(
				$carriers,
				static fn( $carrier ): bool => ! self::is_carrier_unavailable( (string) $carrier )
			)
		);
	}

	/**
	 * Normalize arbitrary carrier input into supported, available slugs.
	 *
	 * @param array<int, mixed> $carriers Raw carrier slugs.
	 * @return array<int, string>
	 */
	public static function normalize_carrier_slugs( array $carriers ): array {
		$supported  = array_keys( self::CARRIERS );
		$normalized = array();

		foreach ( $carriers as $carrier ) {
			if ( ! is_scalar( $carrier ) ) {
				continue;
			}

			$slug = strtolower( trim( (string) $carrier ) );
			if ( function_exists( 'sanitize_title' ) ) {
				$slug = sanitize_title( $slug );
			} else {
				$slug = (string) preg_replace( '/[^a-z0-9_-]+/', '-', $slug );
				$slug = trim( $slug, '-' );
			}

			if ( in_array( $slug, $supported, true ) && ! self::is_carrier_unavailable( $slug ) ) {
				$normalized[] = $slug;
			}
		}

		return array_values( array_unique( $normalized ) );
	}

	/**
	 * Get supported delivery methods for a carrier.
	 *
	 * Returns which delivery method toggles apply to each carrier:
	 * - address: door-to-door home delivery
	 * - office: staffed pickup offices
	 * - locker: automated parcel lockers / APMs
	 *
	 * @since 1.2.0
	 *
	 * @param  string $carrier Carrier slug.
	 * @return array<string, string> Map of method key to display label.
	 */
	public static function get_carrier_delivery_methods( string $carrier ): array {
		$all_methods = array(
			'address' => __( 'Deliver to address (door-to-door)', 'shipbg-for-woocommerce' ),
			'office'  => __( 'Deliver to office', 'shipbg-for-woocommerce' ),
			'locker'  => __( 'Deliver to locker/APM', 'shipbg-for-woocommerce' ),
		);

		// Map carriers to their supported delivery methods based on capabilities.
		$carrier_methods = array(
			'econt'   => array( 'address', 'office', 'locker' ),
			'speedy'  => array( 'address', 'office', 'locker' ),
			'boxnow'  => array( 'locker' ),
			'sameday' => array( 'address', 'locker' ),
			'bgpost'  => array( 'address', 'office' ),
			'a1post'  => array(),
			'postone' => array( 'address' ),
			'direx'   => array( 'address' ),
			'pigeon'  => array( 'address', 'office' ),
		);

		$supported = $carrier_methods[ $carrier ] ?? array();

		return array_intersect_key( $all_methods, array_flip( $supported ) );
	}
}
