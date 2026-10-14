<?php
/**
 * WizardEndpoint file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\API\Endpoints;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use ShipBG\WooCommerce\API\Client;
use ShipBG\WooCommerce\API\RestController;
use ShipBG\WooCommerce\Admin\CheckoutFieldsNotice;
use ShipBG\WooCommerce\Admin\ShippingZoneSetup;
use ShipBG\WooCommerce\Core\Plugin;
use ShipBG\WooCommerce\API\Exceptions\ApiException;
use ShipBG\WooCommerce\Services\AuthService;
use ShipBG\WooCommerce\Services\CarrierService;
use ShipBG\WooCommerce\Services\DefaultCustomerLocation;
use ShipBG\WooCommerce\Services\RecipientAddressMapper;

/**
 * Wizard Endpoint class
 *
 * Handles setup wizard operations.
 *
 * @since 1.0.0
 */
class WizardEndpoint extends RestController {

	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected $rest_base = 'wizard';

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/step',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'save_step' ),
					'permission_callback' => array( $this, 'check_admin_permission' ),
					'args'                => array(
						'step' => array(
							'required'          => true,
							'type'              => 'integer',
							'sanitize_callback' => array( $this, 'sanitize_integer' ),
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/carriers',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'save_carriers' ),
					'permission_callback' => array( $this, 'check_admin_permission' ),
					'args'                => array(
						'carriers' => array(
							'required' => false,
							'type'     => 'array',
							'default'  => array(),
						),
					),
				),
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'check_carriers' ),
					'permission_callback' => array( $this, 'check_admin_permission' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/zone',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'setup_zone' ),
					'permission_callback' => array( $this, 'check_admin_permission' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/fix-phone',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'fix_phone' ),
					'permission_callback' => array( $this, 'check_admin_permission' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/default-location',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'set_default_location' ),
					'permission_callback' => array( $this, 'check_admin_permission' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/finish',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'finish' ),
					'permission_callback' => array( $this, 'check_admin_permission' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/connection',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'check_connection' ),
					'permission_callback' => array( $this, 'check_admin_permission' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/verify-rates',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'verify_rates' ),
					'permission_callback' => array( $this, 'check_admin_permission' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/preflight',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'check_preflight' ),
					'permission_callback' => array( $this, 'check_admin_permission' ),
				),
			)
		);
	}

	/**
	 * Save current wizard step.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return \WP_REST_Response
	 */
	public function save_step( \WP_REST_Request $request ) {
		$step = $request->get_param( 'step' );
		update_option( 'shipbg_wizard_step', max( 1, min( 6, $step ) ) );

		return $this->success_response();
	}

	/**
	 * Save selected carriers for the wizard.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return \WP_REST_Response
	 */
	public function save_carriers( \WP_REST_Request $request ) {
		$selected = $request->get_param( 'carriers' );
		if ( ! is_array( $selected ) ) {
			$selected = array();
		}

		$selected = CarrierService::normalize_carrier_slugs( array_map( 'sanitize_text_field', $selected ) );
		update_option( 'shipbg_wizard_selected_carriers', $selected );

		return $this->success_response();
	}

	/**
	 * Setup shipping zone.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function setup_zone() {
		$result = ShippingZoneSetup::setup_zone();

		if ( is_wp_error( $result ) ) {
			return $this->error_response(
				$result->get_error_code(),
				$result->get_error_message(),
				400
			);
		}

		return $this->success_response( $result );
	}

	/**
	 * Fix checkout phone field.
	 *
	 * @return \WP_REST_Response
	 */
	public function fix_phone() {
		update_option( 'woocommerce_checkout_phone_field', 'required' );
		( new CheckoutFieldsNotice() )->clear_cache();

		return $this->success_response(
			array(
				'message'        => __( 'Billing phone field set to required.', 'shipbg-for-woocommerce' ),
				'phone_required' => 'required' === get_option( 'woocommerce_checkout_phone_field', 'required' ),
			)
		);
	}

	/**
	 * Set WooCommerce default customer location to the store base address.
	 *
	 * @return \WP_REST_Response
	 */
	public function set_default_location() {
		DefaultCustomerLocation::use_shop_base_address();

		return $this->success_response(
			array(
				'message'                     => __( 'Default customer location set to shop base address.', 'shipbg-for-woocommerce' ),
				'default_location_configured' => DefaultCustomerLocation::is_configured(),
			)
		);
	}

	/**
	 * Finish wizard.
	 *
	 * @return \WP_REST_Response
	 */
	public function finish() {
		update_option( 'shipbg_setup_wizard_completed', 'yes' );
		delete_option( 'shipbg_wizard_selected_carriers' );

		return $this->success_response(
			array(
				'redirect' => \admin_url( 'admin.php?page=wc-settings&tab=shipbg' ),
			)
		);
	}

	/**
	 * Check connection status.
	 *
	 * @return \WP_REST_Response
	 */
	public function check_connection() {
		$auth = new AuthService();
		return $this->success_response( array( 'connected' => $auth->is_connected() ) );
	}

	/**
	 * Check if any production carriers are configured.
	 *
	 * @return \WP_REST_Response
	 */
	public function check_carriers() {
		$has_any = $this->has_configured_carriers();
		return $this->success_response( array( 'hasCarriers' => $has_any ) );
	}

	/**
	 * Run preflight checks.
	 *
	 * @return \WP_REST_Response
	 */
	public function check_preflight() {
		$token           = ( new AuthService() )->get_token();
		$carrier_service = empty( $token ) ? null : new CarrierService( new Client( Plugin::get_api_url(), $token ) );
		$checks          = ( new CheckoutFieldsNotice( $carrier_service ) )->get_preflight_checks();

		return $this->success_response( $checks );
	}

	/**
	 * Run a real rate calculation against every active carrier account.
	 *
	 * Uses the merchant's configured sender address and editable destination
	 * scenarios to call `/checkout/options` the way checkout does. Returns
	 * per-carrier results grouped by delivery method plus the raw request and
	 * response so support can debug failures without re-deriving the call.
	 *
	 * @param \WP_REST_Request|null $request REST request with optional scenario overrides.
	 * @return \WP_REST_Response
	 */
	public function verify_rates( ?\WP_REST_Request $request = null ) {
		$auth  = new AuthService();
		$token = $auth->get_token();

		if ( empty( $token ) ) {
			return $this->error_response( 'not_connected', __( 'Not connected to ShipBG.', 'shipbg-for-woocommerce' ), 401 );
		}

		try {
			$api_url = Plugin::get_api_url();
		} catch ( \RuntimeException $e ) {
			return $this->error_response( 'no_api_url', $e->getMessage(), 400 );
		}

		$client          = new Client( $api_url, $token );
		$carrier_service = new CarrierService( $client );

		try {
			$accounts = $carrier_service->list_accounts();
		} catch ( \Throwable $e ) {
			return $this->error_response( 'carriers_unavailable', $e->getMessage(), 502 );
		}

		$active = array();
		foreach ( $accounts as $account ) {
			if ( ! empty( $account['has_credentials'] ) && ! empty( $account['is_active'] ) && ! empty( $account['carrier'] ) ) {
				$active[] = (string) $account['carrier'];
			}
		}
		$active = CarrierService::filter_available_carriers( array_values( array_unique( $active ) ) );
		$active = $this->filter_active_carriers_for_wizard_selection( $active );

		if ( empty( $active ) ) {
			return $this->error_response(
				'no_carriers',
				__( 'No active carrier accounts to verify.', 'shipbg-for-woocommerce' ),
				400
			);
		}

		$default_carrier_options = $this->resolve_default_carrier_options( $carrier_service, $accounts );

		$display_currency = strtoupper( (string) get_option( 'woocommerce_currency', '' ) );
		if ( '' === $display_currency ) {
			return $this->error_response(
				'no_store_currency',
				__( 'WooCommerce store currency is not configured.', 'shipbg-for-woocommerce' ),
				400
			);
		}

		$parcel = array(
			'weight' => 1.0,
			'length' => 20,
			'width'  => 20,
			'height' => 10,
		);

		$scenarios = $this->build_rate_test_scenarios( $client, $active );
		$scenarios = $this->merge_rate_test_scenario_overrides(
			$scenarios,
			null !== $request ? $request->get_param( 'scenarios' ) : null
		);
		$scenarios = $this->filter_rate_test_scenarios(
			$scenarios,
			null !== $request ? $request->get_param( 'scenario_ids' ) : null
		);

		if ( empty( $scenarios ) ) {
			return $this->error_response(
				'no_scenarios',
				__( 'No applicable destinations for the configured carriers.', 'shipbg-for-woocommerce' ),
				400
			);
		}

		$carrier_names      = CarrierService::get_supported_carriers();
		$scenario_responses = array();

		foreach ( $scenarios as $scenario ) {
			$scenario_carriers = array_values( array_intersect( $active, $scenario['carriers'] ) );
			if ( empty( $scenario_carriers ) ) {
				continue;
			}

			$payload = array(
				'sender'    => $this->empty_sender_payload(),
				'recipient' => $scenario['recipient'],
				'parcel'    => $parcel,
				'carriers'  => $scenario_carriers,
				'currency'  => $display_currency,
			);

			if ( isset( $scenario['recipient']['latitude'] ) && is_numeric( $scenario['recipient']['latitude'] ) ) {
				$payload['recipient_latitude'] = (float) $scenario['recipient']['latitude'];
			}
			if ( isset( $scenario['recipient']['longitude'] ) && is_numeric( $scenario['recipient']['longitude'] ) ) {
				$payload['recipient_longitude'] = (float) $scenario['recipient']['longitude'];
			}

			$scenario_options = array_intersect_key(
				$default_carrier_options,
				array_flip( $scenario_carriers )
			);
			if ( ! empty( $scenario_options ) ) {
				$payload['carrier_options'] = $scenario_options;
			}

			$response  = null;
			$api_error = null;

			try {
				$response = $client->post( '/checkout/options', $payload );
				if ( isset( $response['data'] ) && is_array( $response['data'] ) ) {
					$response = $response['data'];
				}
			} catch ( ApiException $e ) {
				$api_error = $e->getMessage();
			} catch ( \Throwable $e ) {
				$api_error = $e->getMessage();
			}

			$home_options   = is_array( $response['home_options'] ?? null ) ? $response['home_options'] : array();
			$pickup_options = is_array( $response['pickup_options'] ?? null ) ? $response['pickup_options'] : array();

			$results = array();
			foreach ( $scenario_carriers as $slug ) {
				$home   = array_values( array_filter( $home_options, static fn( $opt ): bool => ( $opt['carrier'] ?? null ) === $slug ) );
				$pickup = array_values( array_filter( $pickup_options, static fn( $opt ): bool => ( $opt['carrier'] ?? null ) === $slug ) );
				$groups = $this->group_rate_options_by_delivery_method( $home, $pickup );
				$groups = $this->filter_rate_groups_by_delivery_types(
					$groups,
					$scenario['delivery_types_by_carrier'][ $slug ] ?? array()
				);

				$results[] = array(
					'carrier'         => $slug,
					'name'            => $carrier_names[ $slug ] ?? $slug,
					'home_rates'      => $home,
					'pickup_rates'    => $pickup,
					'delivery_groups' => $groups,
					'ok'              => $this->rate_groups_have_options( $groups ),
				);
			}

			$scenario_responses[] = array(
				'id'                => $scenario['id'],
				'name'              => $scenario['name'],
				'recipient'         => $scenario['recipient'],
				'default_recipient' => $scenario['default_recipient'] ?? $scenario['recipient'],
				'results'           => $results,
				'error'             => $api_error,
				'debug'             => array(
					'request'  => $payload,
					'response' => $response,
					'error'    => $api_error,
				),
			);
		}

		return $this->success_response(
			array(
				'scenarios' => $scenario_responses,
			)
		);
	}

	/**
	 * Read the current wizard carrier selection.
	 *
	 * @return array<int, string>
	 */
	private function get_wizard_selected_carriers(): array {
		$selected = get_option( 'shipbg_wizard_selected_carriers', array() );

		return is_array( $selected ) ? CarrierService::normalize_carrier_slugs( $selected ) : array();
	}

	/**
	 * Keep wizard probes scoped to the carriers selected in the wizard.
	 *
	 * @param array<int, string> $active_carriers Active carrier slugs.
	 * @return array<int, string>
	 */
	private function filter_active_carriers_for_wizard_selection( array $active_carriers ): array {
		$selected = $this->get_wizard_selected_carriers();
		if ( empty( $selected ) ) {
			return $active_carriers;
		}

		return array_values( array_intersect( $active_carriers, $selected ) );
	}

	/**
	 * Return an empty sender object for checkout verification requests.
	 *
	 * Backend checkout validation expects `sender` to be an object-shaped
	 * AddressData payload. Carrier-account sender settings replace it before
	 * carrier quoting, but sending an empty PHP array JSON-encodes as `[]` and
	 * fails DTO validation before that replacement can happen.
	 *
	 * @return \stdClass
	 */
	private function empty_sender_payload(): \stdClass {
		return new \stdClass();
	}

	/**
	 * Resolve a default `carrier_options` map for the verify-rates probe.
	 *
	 * The backend `QuoteRatesAction` now requires a service selection per
	 * carrier (Speedy/Sameday: integer service_id; product-based carriers: string product;
	 * BgPost: string service_code). Without it the rate request is rejected
	 * with `carrier_rejected` before ever reaching the carrier API.
	 *
	 * We resolve a sensible default by reading the merchant's own carrier
	 * account capabilities (`/carrier-accounts/{id}/capabilities`) and
	 * picking the first service the carrier advertises. Carriers whose
	 * capabilities endpoint does not yet expose a services list (Sameday,
	 * BgPost) are simply omitted — they will still fail with the same
	 * `carrier_rejected` error, surfacing the gap to the merchant rather
	 * than masking it with a hard-coded default.
	 *
	 * @param  CarrierService                   $carrier_service Backend-aware service.
	 * @param  array<int, array<string, mixed>> $accounts        Output of `list_accounts()`.
	 * @return array<string, array<string, mixed>>
	 */
	private function resolve_default_carrier_options( CarrierService $carrier_service, array $accounts ): array {
		$by_carrier = array();
		foreach ( $accounts as $account ) {
			if ( empty( $account['has_credentials'] ) || empty( $account['is_active'] ) || empty( $account['carrier'] ) ) {
				continue;
			}
			$slug             = (string) $account['carrier'];
			$existing_is_test = isset( $by_carrier[ $slug ] ) ? ! empty( $by_carrier[ $slug ]['is_test'] ) : true;
			$new_is_test      = ! empty( $account['is_test'] );

			// Prefer the production account; fall back to sandbox if that's all there is.
			if ( ! isset( $by_carrier[ $slug ] ) || ( $existing_is_test && ! $new_is_test ) ) {
				$by_carrier[ $slug ] = $account;
			}
		}

		$options = array();
		foreach ( $by_carrier as $slug => $account ) {
			if ( CarrierService::is_carrier_unavailable( (string) $slug ) ) {
				continue;
			}

			$account_id = isset( $account['id'] ) && is_string( $account['id'] ) ? $account['id'] : '';
			if ( '' === $account_id ) {
				continue;
			}

			try {
				$caps = $carrier_service->get_capabilities( $account_id );
			} catch ( \Throwable $e ) {
				continue;
			}

			$services = isset( $caps['services'] ) && is_array( $caps['services'] ) ? $caps['services'] : array();
			$first    = $services[0] ?? null;
			if ( ! is_array( $first ) ) {
				continue;
			}

			switch ( $slug ) {
				case 'speedy':
					// Backend resolves the route-valid service ID via
					// /services/destination/. Forcing a single ID here breaks
					// international scenarios where 505 is not valid.
					break;

				case 'sameday':
					// Sameday service IDs are route-sensitive. Let the backend
					// pick domestic/cross-border and home/locker services.
					break;

				case 'postone':
					// Intentionally omit carrier_options.postone — backend fans
					// out across the account's enabled products when no `product`
					// is given.
					break;

				case 'direx':
					// Intentionally omit carrier_options.direx — backend fans
					// out across the account's enabled products when no `product`
					// is given.
					break;

				case 'bgpost':
					$code = $first['code'] ?? $first['service_code'] ?? null;
					if ( is_string( $code ) && '' !== $code ) {
						$options[ $slug ] = array( 'service_code' => $code );
					}
					break;
			}
		}

		return $options;
	}

	/**
	 * Build rate-test scenarios from backend-derived carrier destinations.
	 *
	 * @param  Client            $client Backend API client.
	 * @param  array<int,string> $active_carriers Active carrier slugs.
	 * @return array<int, array{id: string, name: string, recipient: array<string, mixed>, carriers: array<int, string>, delivery_types_by_carrier: array<string, array<int, string>>}>
	 */
	private function build_rate_test_scenarios( Client $client, array $active_carriers ): array {
		$response = $client->get(
			'/carriers/verification-destinations',
			array( 'carriers' => array_values( $active_carriers ) )
		);

		if ( ! is_array( $response ) ) {
			return array();
		}

		$scenarios = array();
		foreach ( $response as $scenario ) {
			if ( ! is_array( $scenario ) ) {
				continue;
			}

			$id        = $this->sanitize_rate_test_scenario_id( $scenario['id'] ?? '' );
			$recipient = is_array( $scenario['recipient'] ?? null ) ? $scenario['recipient'] : array();
			$carriers  = isset( $scenario['carriers'] ) && is_array( $scenario['carriers'] ) ? $scenario['carriers'] : array();
			if ( '' === $id || empty( $recipient ) || empty( $carriers ) ) {
				continue;
			}

			$clean_carriers = array();
			foreach ( $carriers as $carrier ) {
				if ( is_string( $carrier ) && in_array( $carrier, $active_carriers, true ) ) {
					$clean_carriers[] = $carrier;
				}
			}

			$scenario_carriers = CarrierService::filter_available_carriers( array_values( array_unique( $clean_carriers ) ) );
			if ( empty( $scenario_carriers ) ) {
				continue;
			}

			$delivery_types_by_carrier = array();
			$raw_delivery_types        = is_array( $scenario['delivery_types_by_carrier'] ?? null )
				? $scenario['delivery_types_by_carrier']
				: array();
			foreach ( $scenario_carriers as $carrier ) {
				$delivery_types_by_carrier[ $carrier ] = $this->sanitize_delivery_types(
					is_array( $raw_delivery_types[ $carrier ] ?? null ) ? $raw_delivery_types[ $carrier ] : array()
				);
			}

			$scenarios[] = array(
				'id'                        => $id,
				'name'                      => (string) ( $scenario['name'] ?? $id ),
				'recipient'                 => $recipient,
				'carriers'                  => $scenario_carriers,
				'delivery_types_by_carrier' => $delivery_types_by_carrier,
			);
		}

		return $scenarios;
	}

	/**
	 * Merge editable recipient fields from the setup wizard into known scenarios.
	 *
	 * @param  array<int, array<string,mixed>> $scenarios Default scenarios.
	 * @param  mixed                           $overrides Posted scenario overrides.
	 * @return array<int, array<string,mixed>>
	 */
	private function merge_rate_test_scenario_overrides( array $scenarios, $overrides ): array {
		foreach ( $scenarios as $index => $scenario ) {
			$scenarios[ $index ]['default_recipient'] = $scenario['recipient'];
		}

		if ( ! is_array( $overrides ) ) {
			return $scenarios;
		}

		$by_id = array();
		foreach ( $overrides as $override ) {
			if ( ! is_array( $override ) ) {
				continue;
			}

			$id = $this->sanitize_rate_test_scenario_id( $override['id'] ?? '' );
			if ( '' === $id ) {
				continue;
			}

			$recipient = isset( $override['recipient'] ) && is_array( $override['recipient'] )
				? $override['recipient']
				: $override;

			$by_id[ $id ] = $this->sanitize_rate_test_recipient_override( $recipient );
		}

		foreach ( $scenarios as $index => $scenario ) {
			$id = isset( $scenario['id'] ) ? (string) $scenario['id'] : '';
			if ( '' === $id || ! isset( $by_id[ $id ] ) ) {
				continue;
			}

			$recipient = array_merge( $scenario['recipient'], $by_id[ $id ] );

			if ( ! array_key_exists( 'latitude', $by_id[ $id ] ) ) {
				unset( $recipient['latitude'] );
			}
			if ( ! array_key_exists( 'longitude', $by_id[ $id ] ) ) {
				unset( $recipient['longitude'] );
			}

			$scenarios[ $index ]['recipient'] = $recipient;
		}

		return $scenarios;
	}

	/**
	 * Keep only requested rate-test scenarios.
	 *
	 * @param  array<int, array<string,mixed>> $scenarios Default scenarios.
	 * @param  mixed                           $scenario_ids Posted scenario IDs.
	 * @return array<int, array<string,mixed>>
	 */
	private function filter_rate_test_scenarios( array $scenarios, $scenario_ids ): array {
		if ( ! is_array( $scenario_ids ) || empty( $scenario_ids ) ) {
			return $scenarios;
		}

		$allowed = array();
		foreach ( $scenario_ids as $scenario_id ) {
			$id = $this->sanitize_rate_test_scenario_id( $scenario_id );
			if ( '' !== $id ) {
				$allowed[ $id ] = true;
			}
		}

		if ( empty( $allowed ) ) {
			return $scenarios;
		}

		return array_values(
			array_filter(
				$scenarios,
				static fn( array $scenario ): bool => isset( $allowed[ (string) ( $scenario['id'] ?? '' ) ] )
			)
		);
	}

	/**
	 * Sanitize editable recipient fields used for live rate verification.
	 *
	 * @param  array<string,mixed> $recipient Raw recipient override.
	 * @return array<string,mixed>
	 */
	private function sanitize_rate_test_recipient_override( array $recipient ): array {
		$fields = array(
			'name',
			'phone',
			'city',
			'postcode',
			'postal_code',
			'country',
			'country_code',
			'address_1',
			'address_2',
			'street',
			'street_number',
			'address_line',
			'state',
			'region',
		);

		$clean = array();
		foreach ( $fields as $field ) {
			if ( ! array_key_exists( $field, $recipient ) ) {
				continue;
			}

			$value = sanitize_text_field( wp_unslash( (string) $recipient[ $field ] ) );
			if ( 'country_code' === $field ) {
				$value = strtoupper( substr( $value, 0, 2 ) );
			}

			$clean[ $field ] = $value;
		}

		$clean = RecipientAddressMapper::to_shipbg_recipient( $clean, false );

		foreach ( array( 'latitude', 'longitude' ) as $field ) {
			if ( isset( $recipient[ $field ] ) && is_numeric( $recipient[ $field ] ) ) {
				$clean[ $field ] = (float) $recipient[ $field ];
			}
		}

		return $clean;
	}

	/**
	 * Sanitize a scenario ID without relying on WordPress' sanitize_key in tests.
	 *
	 * @param  mixed $scenario_id Raw scenario ID.
	 * @return string
	 */
	private function sanitize_rate_test_scenario_id( $scenario_id ): string {
		return strtolower( preg_replace( '/[^a-zA-Z0-9_-]/', '', (string) $scenario_id ) ?? '' );
	}

	/**
	 * Sanitize backend-declared delivery type groups.
	 *
	 * @param  array<int, mixed> $delivery_types Raw delivery type groups.
	 * @return array<int, string>
	 */
	private function sanitize_delivery_types( array $delivery_types ): array {
		$clean = array();
		foreach ( $delivery_types as $delivery_type ) {
			if ( ! is_string( $delivery_type ) ) {
				continue;
			}

			$normalized = strtolower( trim( $delivery_type ) );
			if ( in_array( $normalized, array( 'home', 'pickup' ), true ) ) {
				$clean[] = $normalized;
			}
		}

		return array_values( array_unique( $clean ) );
	}

	/**
	 * Group returned options by the checkout delivery method they represent.
	 *
	 * @param  array<int, array<string,mixed>> $home_options Home delivery options.
	 * @param  array<int, array<string,mixed>> $pickup_options Pickup point options.
	 * @return array<string, array<int, array<string,mixed>>>
	 */
	private function group_rate_options_by_delivery_method( array $home_options, array $pickup_options ): array {
		$groups = array(
			'address' => array(),
			'office'  => array(),
			'locker'  => array(),
			'postbox' => array(),
			'pickup'  => array(),
		);

		foreach ( $home_options as $option ) {
			if ( ! is_array( $option ) ) {
				continue;
			}
			$groups[ $this->rate_delivery_group( $option, 'address' ) ][] = $option;
		}

		foreach ( $pickup_options as $option ) {
			if ( ! is_array( $option ) ) {
				continue;
			}
			$groups[ $this->rate_delivery_group( $option, 'pickup' ) ][] = $option;
		}

		return array_filter(
			$groups,
			static fn( array $options ): bool => ! empty( $options )
		);
	}

	/**
	 * Whether any normalized delivery group contains rates.
	 *
	 * @param  array<string, array<int, array<string,mixed>>> $groups Delivery groups.
	 * @return bool
	 */
	private function rate_groups_have_options( array $groups ): bool {
		foreach ( $groups as $options ) {
			if ( ! empty( $options ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Keep only rate groups relevant to backend-declared verification delivery types.
	 *
	 * @param  array<string, array<int, array<string,mixed>>> $groups Delivery groups.
	 * @param  array<int, string>                             $delivery_types Backend delivery groups: home/pickup.
	 * @return array<string, array<int, array<string,mixed>>>
	 */
	private function filter_rate_groups_by_delivery_types( array $groups, array $delivery_types ): array {
		if ( empty( $delivery_types ) ) {
			return $groups;
		}

		$allowed = array();
		if ( in_array( 'home', $delivery_types, true ) ) {
			$allowed['address'] = true;
		}
		if ( in_array( 'pickup', $delivery_types, true ) ) {
			$allowed['office']  = true;
			$allowed['locker']  = true;
			$allowed['postbox'] = true;
			$allowed['pickup']  = true;
		}

		return array_intersect_key( $groups, $allowed );
	}

	/**
	 * Read the backend-normalized delivery group for wizard display.
	 *
	 * @param  array<string,mixed> $option Option returned by checkout/options.
	 * @param  string              $fallback Group to use when delivery_group is absent.
	 * @return string
	 */
	private function rate_delivery_group( array $option, string $fallback ): string {
		$group = is_string( $option['delivery_group'] ?? null )
			? strtolower( (string) $option['delivery_group'] )
			: '';

		return in_array( $group, array( 'address', 'office', 'locker', 'postbox', 'pickup' ), true )
			? $group
			: $fallback;
	}

	/**
	 * Check whether at least one production carrier account is configured.
	 *
	 * @return bool
	 */
	private function has_configured_carriers(): bool {
		$auth  = new AuthService();
		$token = $auth->get_token();

		if ( empty( $token ) ) {
			return false;
		}

		try {
			$api_url  = Plugin::get_api_url();
			$client   = new Client( $api_url, $token );
			$service  = new CarrierService( $client );
			$accounts = $service->list_accounts();

			foreach ( $accounts as $account ) {
				if ( ! empty( $account['has_credentials'] ) && empty( $account['is_test'] ) ) {
					return true;
				}
			}
		} catch ( \Exception $e ) {
			return false;
		}

		return false;
	}
}
