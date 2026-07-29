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
	 * Option name for the carrier slugs allowed to appear in checkout.
	 *
	 * Empty/missing means legacy behavior: all active carrier accounts may quote.
	 *
	 * @var string
	 */
	public const OPTION_CHECKOUT_CARRIERS = 'shipbg_checkout_enabled_carriers';

	/**
	 * Option name for storing carrier account UUID mappings.
	 *
	 * Maps carrier slug to ShipBG account UUID.
	 * Example: ['econt' => 'uuid-here', 'speedy' => 'uuid-here']
	 *
	 * @var string
	 */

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
	 * Get all active carrier account defaults from the ShipBG API.
	 *
	 * Calls GET /carrier-accounts/defaults and returns a map of carrier slug
	 * to default settings. This replaces per-carrier defaults fetching.
	 *
	 * @since 1.7.0
	 *
	 * @param string $environment Environment filter: 'live' or 'test'.
	 * @return array<string, array<string, mixed>> Map of carrier slug to defaults.
	 *
	 * @throws ApiException If the API request fails.
	 */
	public function get_defaults( string $environment = 'live' ): array {
		$cache_key = 'shipbg_cc_defaults_' . $environment;
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$response = $this->client->get( '/carrier-accounts/defaults', array( 'environment' => $environment ) );
		$data     = $response['data'] ?? $response;
		if ( ! is_array( $data ) ) {
			return array();
		}

		set_transient( $cache_key, $data, self::CACHE_TTL );

		return $data;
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
	 * Check whether a carrier supports sandbox/test-mode accounts.
	 *
	 * Fail-closed: when the manifest is unavailable or the carrier slug is
	 * missing, this returns false so the UI hides sandbox affordances rather
	 * than offering an option that the backend would then reject with 422.
	 *
	 * @since 1.2.0
	 *
	 * @param string $slug Carrier slug (case-insensitive).
	 */
	public function carrier_supports_sandbox( string $slug ): bool {
		if ( self::is_carrier_unavailable( $slug ) ) {
			return false;
		}

		$manifest = $this->get_carrier_manifest();
		$entry    = $manifest[ strtolower( $slug ) ] ?? null;

		if ( ! is_array( $entry ) ) {
			return false;
		}

		return true === ( $entry['supports_sandbox'] ?? false );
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
		delete_transient( 'shipbg_cc_accounts' );
		delete_transient( 'shipbg_cc_manifest' );
		delete_transient( 'shipbg_cc_defaults_live' );
		delete_transient( 'shipbg_cc_defaults_test' );
		$this->carrier_manifest = null;
	}

	/**
	 * Create a carrier account via the ShipBG API.
	 *
	 * Sends carrier credentials to the ShipBG API for secure storage.
	 * On success, stores the returned account UUID locally in WordPress options.
	 *
	 * @since 1.0.0
	 *
	 * @param  string                $carrier  Carrier slug (e.g. 'econt', 'speedy').
	 * @param  string                $name  Human-readable label for the account.
	 * @param  array<string, string> $credentials  Carrier-specific credentials.
	 * @param  bool                  $is_test  Whether this is a sandbox/test account.
	 * @param  array<string, mixed>  $settings Account settings.
	 * @return array<string, mixed> Created carrier account data.
	 *
	 * @throws \InvalidArgumentException If the carrier slug is not supported.
	 */
	public function create_account( string $carrier, string $name, array $credentials, bool $is_test = false, array $settings = array() ): array {
		if ( ! isset( self::CARRIERS[ $carrier ] ) ) {
			throw new \InvalidArgumentException(
				sprintf(
					/* translators: %s: carrier slug */
					esc_html__( 'Unsupported carrier: %s', 'shipbg-for-woocommerce' ),
					esc_html( $carrier )
				)
			);
		}

		if ( self::is_carrier_unavailable( $carrier ) ) {
			throw new \InvalidArgumentException(
				sprintf(
					/* translators: %s: carrier name */
					esc_html__( '%s is coming soon and cannot be configured yet.', 'shipbg-for-woocommerce' ),
					esc_html( self::CARRIERS[ $carrier ] )
				)
			);
		}

		$response = $this->client->post(
			'/carrier-accounts',
			array(
				'carrier'     => $carrier,
				'name'        => $name,
				'credentials' => $credentials,
				'settings'    => $settings,
				'is_test'     => $is_test,
				'is_active'   => true,
			)
		);

		$account = $response['data'] ?? $response;

		/**
		 * Fires after a carrier account is created.
		 *
		 * @since 1.0.0
		 *
		 * @param  array<string, mixed>  $account  The created carrier account data.
		 * @param  string  $carrier  The carrier slug.
		 * @param  bool  $is_test  Whether this is a test/sandbox account.
		 */
		$this->flush_caches();

		do_action( 'shipbg_carrier_account_created', $account, $carrier, $is_test );

		return $account;
	}

	/**
	 * Update a carrier account via the ShipBG API.
	 *
	 * @since 1.0.0
	 *
	 * @param  string               $id  Carrier account UUID.
	 * @param  array<string, mixed> $data  Fields to update (credentials, is_active, etc.).
	 * @return array<string, mixed> Updated carrier account data.
	 *
	 * @throws ApiException If the API request fails.
	 */
	public function update_account( string $id, array $data ): array {
		$response = $this->client->patch( '/carrier-accounts/' . $id, $data );
		$account  = $response['data'] ?? $response;

		/**
		 * Fires after a carrier account is updated.
		 *
		 * @since 1.0.0
		 *
		 * @param  array<string, mixed>  $account  The updated carrier account data.
		 * @param  string  $id  The carrier account UUID.
		 * @param  array<string, mixed>  $data  The data that was sent for update.
		 */
		$this->flush_caches();

		do_action( 'shipbg_carrier_account_updated', $account, $id, $data );

		return $account;
	}

	/**
	 * Test carrier credentials via the ShipBG API without persisting anything.
	 *
	 * Calls the unified test endpoint which validates credentials against the
	 * carrier API but does not create or modify any stored account.
	 *
	 * @since 1.0.0
	 *
	 * @param  string                $carrier  Carrier slug (e.g. 'econt', 'speedy').
	 * @param  array<string, string> $credentials  Carrier-specific credentials.
	 * @param  bool                  $is_test  Whether to use sandbox/test mode.
	 *
	 * @throws ApiException If credentials are invalid or the request fails.
	 */
	public function test_credentials( string $carrier, array $credentials, bool $is_test = false ): void {
		$this->client->post(
			'/carrier-accounts/test',
			array(
				'carrier'     => $carrier,
				'credentials' => $credentials,
				'is_test'     => $is_test,
			)
		);
	}

	/**
	 * Test connection for an existing carrier account using stored credentials.
	 *
	 * Calls the unified test endpoint passing only the carrier account UUID;
	 * the backend looks up stored credentials and tests them.
	 *
	 * @since 1.0.0
	 *
	 * @param  string $account_id  Carrier account UUID.
	 *
	 * @throws ApiException If the connection test fails.
	 */
	public function test_existing_account( string $account_id ): void {
		$this->client->post(
			'/carrier-accounts/test',
			array( 'carrier_account_id' => $account_id )
		);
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
	 * Fetch the list of Speedy contracts for the given carrier account.
	 *
	 * @since 1.0.0
	 *
	 * @param  string $account_id  Carrier account UUID.
	 * @return array<int, array<string, mixed>> Array of contract data from Speedy API.
	 *
	 * @throws ApiException If the API request fails.
	 */
	public function get_speedy_contracts( string $account_id ): array {
		$capabilities = $this->get_capabilities( $account_id );
		$contracts    = $capabilities['contracts'] ?? array();

		return is_array( $contracts ) ? array_values( $contracts ) : array();
	}

	/**
	 * Get all globally available Speedy services via the ShipBG API.
	 *
	 * Reads from the unified carrier capabilities endpoint and returns a flat
	 * list of service descriptors. No route/address is required.
	 *
	 * @since 1.0.0
	 *
	 * @param  string $account_id  Carrier account UUID.
	 * @return array<int, array{service_id: int, name: string, name_en: string|null}> List of services.
	 *
	 * @throws ApiException If the API request fails.
	 */
	public function get_speedy_all_services( string $account_id ): array {
		$capabilities = $this->get_capabilities( $account_id );
		$services     = $capabilities['services'] ?? array();
		$services     = is_array( $services ) ? $services : array();
		$services     = array_filter(
			$services,
			static fn( $service ): bool => is_array( $service )
				&& is_int( $service['id'] ?? null )
				&& is_string( $service['name'] ?? null )
		);

		return array_values(
			array_map(
				static function ( array $s ): array {
					return array(
						'service_id' => $s['id'],
						'name'       => $s['name'],
						'name_en'    => is_string( $s['nameEn'] ?? null ) ? $s['nameEn'] : null,
					);
				},
				$services
			)
		);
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
	 * Get the active account for a specific carrier.
	 *
	 * Looks up the locally stored account UUID for the given carrier slug,
	 * then verifies it exists in the API account list.
	 *
	 * @since 1.0.0
	 *
	 * @param  string $carrier_slug  Carrier slug (e.g. 'econt').
	 * @return array<string, mixed>|null Carrier account data, or null if not found/configured.
	 */
	public function get_carrier_account_for( string $carrier_slug ): ?array {
		$all_accounts = $this->list_accounts();

		foreach ( $all_accounts as $account ) {
			if ( isset( $account['carrier'] ) && $account['carrier'] === $carrier_slug ) {
				return $account;
			}
		}

		return null;
	}

	/**
	 * Get the credential fields definition for a specific carrier.
	 *
	 * Returns the field configuration needed to render credential input forms.
	 * Developers can modify fields via the 'shipbg_carrier_credential_fields' filter.
	 *
	 * @since 1.0.0
	 *
	 * @param  string $carrier  Carrier slug.
	 * @return array<string, array<string, string>> Credential field definitions.
	 */
	public function get_credential_fields( string $carrier ): array {
		$fields         = $this->get_default_credential_fields();
		$carrier_fields = $fields[ $carrier ] ?? array();

		/**
		 * Filters the credential fields for a specific carrier.
		 *
		 * Allows developers to add or modify credential fields
		 * required for a carrier account configuration.
		 *
		 * @since 1.0.0
		 *
		 * @param  array<string, array<string, string>>  $carrier_fields  Field definitions for the carrier.
		 * @param  string  $carrier  The carrier slug.
		 */
		return apply_filters( 'shipbg_carrier_credential_fields', $carrier_fields, $carrier );
	}

	/**
	 * Get the credential field keys that participate in carrier authentication.
	 *
	 * Fields whose `type` is `text` or `password` are treated as credentials
	 * (e.g. username, password, client_id, contract_id, webhook_secret).
	 * Fields whose `type` is `number` or `multicheck` (e.g. delivery_price,
	 * enabled_products) are configuration, not authentication, and so do not
	 * trigger re-validation when updated alone.
	 *
	 * @since 1.0.0
	 *
	 * @param  string $carrier  Carrier slug.
	 * @return array<int, string>
	 */
	public function get_auth_field_keys( string $carrier ): array {
		$fields = $this->get_credential_fields( $carrier );
		$keys   = array();

		foreach ( $fields as $key => $field ) {
			$type = $field['type'] ?? '';
			if ( 'text' === $type || 'password' === $type ) {
				$keys[] = $key;
			}
		}

		return $keys;
	}

	/**
	 * Get locally stored carrier account UUID mappings.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, string> Map of carrier slug to account UUID.
	 */
	/**
	 * Legacy accessor for stored carrier account mappings.
	 *
	 * @deprecated Use list_accounts() or get_carrier_account_for() instead.
	 *
	 * @return array<string, string>
	 */
	public function get_stored_accounts(): array {
		$accounts = $this->list_accounts();
		$map      = array();

		foreach ( $accounts as $account ) {
			if ( isset( $account['carrier'], $account['id'] ) ) {
				$map[ $account['carrier'] ] = $account['id'];
			}
		}

		return $map;
	}

	/**
	 * Get default credential field definitions for all carriers.
	 *
	 * Each carrier has specific credential requirements as documented
	 * in the ShipBG Integration Guide Section 17.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, array<string, array<string, mixed>>> Credential fields per carrier.
	 */
	private function get_default_credential_fields(): array {
		return array(
			'econt'   => array(
				'username' => array(
					'label'  => __( 'Username', 'shipbg-for-woocommerce' ),
					'type'   => 'text',
					'secret' => false,
				),
				'password' => array(
					'label' => __( 'Password', 'shipbg-for-woocommerce' ),
					'type'  => 'password',
				),
			),
			'speedy'  => array(
				'userName'       => array(
					'label'  => __( 'Username', 'shipbg-for-woocommerce' ),
					'type'   => 'text',
					'secret' => false,
				),
				'password'       => array(
					'label' => __( 'Password', 'shipbg-for-woocommerce' ),
					'type'  => 'password',
				),
				'sender_account' => array(
					'label'          => __( 'Sender Contract', 'shipbg-for-woocommerce' ),
					'type'           => 'select',
					'secret'         => false,
					'dynamic_source' => 'contracts',
					'options'        => array(
						'private_person' => __( 'Send as private person', 'shipbg-for-woocommerce' ),
					),
					'description'    => __( 'Choose the Speedy contract you send with, or send as a private person.', 'shipbg-for-woocommerce' ),
					'settings_field' => true,
				),
			),
			'boxnow'  => array(
				'client_id'               => array(
					'label'  => __( 'Client ID', 'shipbg-for-woocommerce' ),
					'type'   => 'text',
					'secret' => false,
				),
				'client_secret'           => array(
					'label' => __( 'Client Secret', 'shipbg-for-woocommerce' ),
					'type'  => 'password',
				),
				'partner_id'              => array(
					'label'  => __( 'Partner ID', 'shipbg-for-woocommerce' ),
					'type'   => 'text',
					'secret' => false,
				),
				'warehouse_id'            => array(
					'label'  => __( 'Warehouse ID', 'shipbg-for-woocommerce' ),
					'type'   => 'text',
					'secret' => false,
				),
				'webhook_secret'          => array(
					'label' => __( 'Webhook Secret', 'shipbg-for-woocommerce' ),
					'type'  => 'password',
				),
				'delivery_price'          => array(
					'label'       => __( 'Checkout delivery price', 'shipbg-for-woocommerce' ),
					'type'        => 'number',
					'secret'      => false,
					'description' => __( 'Price charged to the customer for BoxNow delivery at checkout.', 'shipbg-for-woocommerce' ),
				),
				'delivery_price_currency' => array(
					'label'       => __( 'Checkout delivery price currency', 'shipbg-for-woocommerce' ),
					'type'        => 'select',
					'secret'      => false,
					'description' => __( 'Currency for the BoxNow checkout delivery price.', 'shipbg-for-woocommerce' ),
					'options'     => array(
						'EUR' => 'EUR',
						'BGN' => 'BGN',
					),
					'default'     => 'EUR',
				),
			),
			'sameday' => array(
				'username'        => array(
					'label'  => __( 'Username', 'shipbg-for-woocommerce' ),
					'type'   => 'text',
					'secret' => false,
				),
				'password'        => array(
					'label' => __( 'Password', 'shipbg-for-woocommerce' ),
					'type'  => 'password',
				),
				'pickup_point_id' => array(
					'label'          => __( 'Sender Warehouse', 'shipbg-for-woocommerce' ),
					'type'           => 'select',
					'secret'         => false,
					'dynamic_source' => 'pickup_points',
					'settings_field' => true,
					'description'    => __( 'The Sameday warehouse you send parcels from.', 'shipbg-for-woocommerce' ),
				),
			),
			'bgpost'  => array(
				'contract_id'     => array(
					'label'  => __( 'Contract ID', 'shipbg-for-woocommerce' ),
					'type'   => 'text',
					'secret' => false,
				),
				'portal_username' => array(
					'label'  => __( 'Portal Username', 'shipbg-for-woocommerce' ),
					'type'   => 'text',
					'secret' => false,
				),
				'portal_password' => array(
					'label' => __( 'Portal Password', 'shipbg-for-woocommerce' ),
					'type'  => 'password',
				),
			),
			'a1post'  => array(
				'username'       => array(
					'label'  => __( 'Username', 'shipbg-for-woocommerce' ),
					'type'   => 'text',
					'secret' => false,
				),
				'password'       => array(
					'label' => __( 'Password', 'shipbg-for-woocommerce' ),
					'type'  => 'password',
				),
				'delivery_price' => array(
					'label'       => __( 'Checkout delivery price (EUR)', 'shipbg-for-woocommerce' ),
					'type'        => 'number',
					'secret'      => false,
					'description' => __( 'Price charged to the customer for A1 Post delivery at checkout.', 'shipbg-for-woocommerce' ),
				),
			),
			'postone' => array(
				'client_id'        => array(
					'label'  => __( 'Client ID', 'shipbg-for-woocommerce' ),
					'type'   => 'text',
					'secret' => false,
				),
				'client_secret'    => array(
					'label' => __( 'Client Secret', 'shipbg-for-woocommerce' ),
					'type'  => 'password',
				),
				'sender_id'        => array(
					'label'          => __( 'Sender Profile', 'shipbg-for-woocommerce' ),
					'type'           => 'select',
					'secret'         => false,
					'dynamic_source' => 'senders',
					'description'    => __( 'The PostOne sender profile you use to send parcels.', 'shipbg-for-woocommerce' ),
				),
				'enabled_products' => array(
					'label'   => __( 'PostOne Services', 'shipbg-for-woocommerce' ),
					'type'    => 'multicheck',
					'wizard'  => false,
					'options' => array(
						'TRC' => __( 'TRC - ONE TRACK', 'shipbg-for-woocommerce' ),
						'BSC' => __( 'BSC - ONE BASIC', 'shipbg-for-woocommerce' ),
						'PRM' => __( 'PRM - ONE PREMIUM', 'shipbg-for-woocommerce' ),
						'EXP' => __( 'EXP - ONE EXPRESS', 'shipbg-for-woocommerce' ),
						'RTN' => __( 'RTN - ONE RETURN', 'shipbg-for-woocommerce' ),
						'LTR' => __( 'LTR - ONE LETTER', 'shipbg-for-woocommerce' ),
						'PAC' => __( 'PAC - ONE PACK', 'shipbg-for-woocommerce' ),
						'SLC' => __( 'SLC - ONE SELECT', 'shipbg-for-woocommerce' ),
					),
					'default' => array( 'TRC', 'BSC', 'PRM', 'EXP', 'RTN', 'LTR', 'PAC', 'SLC' ),
				),
			),
			'direx'   => array(
				'client_id'        => array(
					'label'  => __( 'Client ID', 'shipbg-for-woocommerce' ),
					'type'   => 'text',
					'secret' => false,
				),
				'client_secret'    => array(
					'label' => __( 'Client Secret', 'shipbg-for-woocommerce' ),
					'type'  => 'password',
				),
				'sender_id'        => array(
					'label'       => __( 'Sender Profile', 'shipbg-for-woocommerce' ),
					'type'        => 'text',
					'secret'      => false,
					'description' => __( 'The Direx sender profile ID you use to send parcels.', 'shipbg-for-woocommerce' ),
				),
				'enabled_products' => array(
					'label'   => __( 'Direx Services', 'shipbg-for-woocommerce' ),
					'type'    => 'multicheck',
					'wizard'  => false,
					'options' => array(
						'TRC' => __( 'TRC - Tracked', 'shipbg-for-woocommerce' ),
						'BSC' => __( 'BSC - Basic', 'shipbg-for-woocommerce' ),
						'PRM' => __( 'PRM - Premium', 'shipbg-for-woocommerce' ),
						'EXP' => __( 'EXP - Express', 'shipbg-for-woocommerce' ),
						'RTN' => __( 'RTN - Return', 'shipbg-for-woocommerce' ),
						'LTR' => __( 'LTR - Letter', 'shipbg-for-woocommerce' ),
						'PAC' => __( 'PAC - Pack', 'shipbg-for-woocommerce' ),
						'SGN' => __( 'SGN - Signature', 'shipbg-for-woocommerce' ),
						'DPT' => __( 'DPT - Depot', 'shipbg-for-woocommerce' ),
						'DXU' => __( 'DXU - Direx EU', 'shipbg-for-woocommerce' ),
						'DEU' => __( 'DEU - Direx Europe', 'shipbg-for-woocommerce' ),
						'XPR' => __( 'XPR - Express', 'shipbg-for-woocommerce' ),
						'PR2' => __( 'PR2 - Premium 2', 'shipbg-for-woocommerce' ),
						'PR3' => __( 'PR3 - Premium 3', 'shipbg-for-woocommerce' ),
						'ADR' => __( 'ADR - Address', 'shipbg-for-woocommerce' ),
						'LOC' => __( 'LOC - Local', 'shipbg-for-woocommerce' ),
						'LOK' => __( 'LOK - Locker', 'shipbg-for-woocommerce' ),
					),
					'default' => array( 'TRC', 'BSC', 'PRM', 'EXP', 'RTN', 'LTR', 'PAC', 'SGN', 'DPT', 'DXU', 'DEU', 'XPR', 'PR2', 'PR3', 'ADR', 'LOC', 'LOK' ),
				),
			),
			'pigeon'  => array(
				'api_key'          => array(
					'label'  => __( 'API Key', 'shipbg-for-woocommerce' ),
					'type'   => 'text',
					'secret' => false,
				),
				'api_secret'       => array(
					'label' => __( 'API Secret', 'shipbg-for-woocommerce' ),
					'type'  => 'password',
				),
				'pickup_type'      => array(
					'label'               => __( 'Send From', 'shipbg-for-woocommerce' ),
					'type'                => 'select',
					'secret'              => false,
					'wizard'              => false,
					'ui_hidden'           => true,
					'sender_config_field' => true,
					'options'             => array(
						'office' => __( 'Office (drop-off)', 'shipbg-for-woocommerce' ),
					),
					'default'             => 'office',
					'description'         => __( 'Where Pigeon collects the parcel. Use Office (drop-off) when you drop parcels at a Pigeon office.', 'shipbg-for-woocommerce' ),
					'wizard_stage'        => 'sender',
				),
				'pickup_office_id' => array(
					'label'               => __( 'Sender Office', 'shipbg-for-woocommerce' ),
					'type'                => 'select',
					'secret'              => false,
					'sender_config_field' => true,
					'dynamic_source'      => 'pickup_points',
					'dynamic_empty_label' => __( '— Select sender office —', 'shipbg-for-woocommerce' ),
					'description'         => __( 'The Pigeon office you drop parcels at.', 'shipbg-for-woocommerce' ),
				),
			),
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
	 * Get the merchant-facing unavailable label.
	 *
	 * @param string $carrier Carrier slug.
	 * @return string Coming-soon label or an empty string.
	 */
	public static function get_unavailable_label( string $carrier ): string {
		if ( ! self::is_carrier_unavailable( $carrier ) ) {
			return '';
		}

		return __( 'Coming soon', 'shipbg-for-woocommerce' );
	}

	/**
	 * Get the unavailable carrier error message.
	 *
	 * @param string $carrier Carrier slug.
	 * @return string Merchant-facing message.
	 */
	public static function get_unavailable_message( string $carrier ): string {
		$name = self::CARRIERS[ strtolower( $carrier ) ] ?? $carrier;

		return sprintf(
			/* translators: %s: carrier name */
			__( '%s is coming soon and cannot be configured yet.', 'shipbg-for-woocommerce' ),
			$name
		);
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
	 * Read the checkout carrier allow-list.
	 *
	 * @return array<int, string>
	 */
	public static function get_checkout_enabled_carriers(): array {
		$stored = get_option( self::OPTION_CHECKOUT_CARRIERS, array() );

		return is_array( $stored ) ? self::normalize_carrier_slugs( $stored ) : array();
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
