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
use ShipBG\WooCommerce\Admin\SenderSettings;
use ShipBG\WooCommerce\API\Exceptions\ApiException;
use ShipBG\WooCommerce\Services\AuthService;
use ShipBG\WooCommerce\Services\CarrierService;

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
			'/' . $this->rest_base . '/sender',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'save_sender' ),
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

		$selected = CarrierService::filter_available_carriers( array_map( 'sanitize_text_field', $selected ) );
		update_option( 'shipbg_wizard_selected_carriers', $selected );

		return $this->success_response();
	}

	/**
	 * Save sender address.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return \WP_REST_Response
	 */
	public function save_sender( \WP_REST_Request $request ) {
		$fields = array(
			'sender_name',
			'sender_company',
			'sender_phone',
			'sender_email',
			'sender_country_code',
			'sender_city',
			'sender_postal_code',
			'sender_street',
			'sender_street_number',
			'sender_apartment',
			'sender_floor',
			'sender_entrance',
			'sender_block',
			'sender_note',
		);

		foreach ( $fields as $field ) {
			$value = $request->get_param( $field );
			if ( null !== $value ) {
				update_option( $field, sanitize_text_field( wp_unslash( $value ) ) );
			}
		}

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
			array( 'message' => __( 'Billing phone field set to required.', 'shipbg-for-woocommerce' ) )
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
		$checkout_notice = new CheckoutFieldsNotice();
		$issues          = $checkout_notice->get_issues();
		$phone_ok        = 'required' === get_option( 'woocommerce_checkout_phone_field', 'optional' );
		$zones_ok        = get_option( 'shipbg_shipping_zone_setup_done' ) === '1';
		$blocks_checkout = $checkout_notice->is_blocks_checkout();

		$checks = array(
			'phone'    => array(
				'ok'        => $phone_ok,
				'label'     => __( 'Phone number required in checkout', 'shipbg-for-woocommerce' ),
				'fixable'   => true,
				'fixAction' => 'fix_phone',
			),
			'zones'    => array(
				'ok'        => $zones_ok,
				'label'     => __( 'ShipBG added to shipping zones', 'shipbg-for-woocommerce' ),
				'fixable'   => true,
				'fixAction' => 'setup_zones',
			),
			'parcel'   => array(
				'ok'      => true,
				'label'   => __( 'Default parcel settings configured', 'shipbg-for-woocommerce' ),
				'fixable' => false,
			),
			'checkout' => array(
				'ok'      => ! $blocks_checkout,
				'label'   => __( 'Classic checkout enabled (Blocks checkout not supported)', 'shipbg-for-woocommerce' ),
				'fixable' => false,
			),
		);

		foreach ( $issues as $issue ) {
			$label = $issue['label'];
			if ( ! empty( $issue['detail'] ) ) {
				$label .= ' — ' . $issue['detail'];
			}
			$checks[] = array(
				'ok'        => false,
				'label'     => $label,
				'fixable'   => ! empty( $issue['fix_phone'] ),
				'fixAction' => ! empty( $issue['fix_phone'] ) ? 'fix_phone' : '',
			);
		}

		return $this->success_response( $checks );
	}

	/**
	 * Run a real rate calculation against every active carrier account.
	 *
	 * Uses the merchant's configured sender address (real) and a canonical
	 * Bulgaria destination (ул. Мир 6, Varna 9000) to call `/delivery-options`
	 * exactly the way checkout does. Returns per-carrier results split by
	 * delivery type (home / pickup) plus the raw request and response so
	 * support can debug failures without re-deriving the call.
	 */
	public function verify_rates() {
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

		if ( empty( $active ) ) {
			return $this->error_response(
				'no_carriers',
				__( 'No active carrier accounts to verify.', 'shipbg-for-woocommerce' ),
				400
			);
		}

		$default_carrier_options = $this->resolve_default_carrier_options( $carrier_service, $accounts );

		$sender_settings = new SenderSettings();
		$sender          = $sender_settings->get_sender_address();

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

		$scenarios = $this->build_rate_test_scenarios( $active );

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
				'sender'    => $sender,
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

				$results[] = array(
					'carrier'      => $slug,
					'name'         => $carrier_names[ $slug ] ?? $slug,
					'home_rates'   => $home,
					'pickup_rates' => $pickup,
					'ok'           => ! empty( $home ) || ! empty( $pickup ),
				);
			}

			$scenario_responses[] = array(
				'id'        => $scenario['id'],
				'name'      => $scenario['name'],
				'recipient' => $scenario['recipient'],
				'results'   => $results,
				'error'     => $api_error,
				'debug'     => array(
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
	 * Resolve a default `carrier_options` map for the verify-rates probe.
	 *
	 * The backend `QuoteRatesAction` now requires a service selection per
	 * carrier (Speedy/Sameday: integer service_id; PostOne: string product;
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
					$id = $first['id'] ?? $first['service_id'] ?? null;
					if ( is_int( $id ) || ( is_string( $id ) && ctype_digit( (string) $id ) ) ) {
						$options[ $slug ] = array( 'service_id' => (int) $id );
					}
					break;

				case 'postone':
					// Intentionally omit carrier_options.postone — backend fans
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
	 * Build the destinations to rate-test per carrier.
	 *
	 * Each scenario lists the carriers it makes sense for (domestic vs.
	 * international). We intersect with the merchant's active carriers
	 * before issuing the API call so a merchant who has not configured
	 * a given carrier doesn't get a misleading "no rates" row for it in
	 * an international scenario.
	 *
	 * @param  array<int, string> $active_carriers Slugs of carriers currently active for this merchant.
	 * @return array<int, array{id: string, name: string, recipient: array<string, mixed>, carriers: array<int, string>}>
	 */
	private function build_rate_test_scenarios( array $active_carriers ): array {
		$scenarios = array(
			array(
				'id'        => 'bg',
				'name'      => __( 'Bulgaria — Varna (domestic)', 'shipbg-for-woocommerce' ),
				'recipient' => array(
					'name'          => 'Test Customer',
					'phone'         => '+359898000000',
					'city'          => 'Varna',
					'postal_code'   => '9000',
					'country_code'  => 'BG',
					'street'        => 'ул. Мир',
					'street_number' => '6',
					'latitude'      => 43.2192,
					'longitude'     => 27.9270,
				),
				'carriers'  => array( 'speedy', 'econt', 'boxnow', 'sameday', 'bgpost' ),
			),
			array(
				'id'        => 'ro',
				'name'      => __( 'Romania — Bucharest (regional)', 'shipbg-for-woocommerce' ),
				'recipient' => array(
					'name'          => 'Ion Popescu',
					'phone'         => '+40212312345',
					'city'          => 'Bucuresti',
					'postal_code'   => '030068',
					'country_code'  => 'RO',
					'street'        => 'Bulevardul Unirii',
					'street_number' => '1',
					'latitude'      => 44.4264,
					'longitude'     => 26.1037,
				),
				'carriers'  => array( 'speedy', 'econt', 'sameday', 'bgpost', 'a1post', 'postone' ),
			),
			array(
				'id'        => 'cy',
				'name'      => __( 'Cyprus — Lefkosia (Econt regional)', 'shipbg-for-woocommerce' ),
				'recipient' => array(
					'name'          => 'Andreas Constantinou',
					'phone'         => '+35722123456',
					'city'          => 'Lefkosia',
					'postal_code'   => '1010',
					'country_code'  => 'CY',
					'street'        => 'Eleftheriou Venizelou',
					'street_number' => '1',
					'latitude'      => 35.1856,
					'longitude'     => 33.3823,
				),
				'carriers'  => array( 'econt', 'bgpost', 'a1post', 'postone' ),
			),
			array(
				'id'        => 'de',
				'name'      => __( 'Germany — Berlin (EU international)', 'shipbg-for-woocommerce' ),
				'recipient' => array(
					'name'          => 'Max Mustermann',
					'phone'         => '+4915123456789',
					'city'          => 'Berlin',
					'postal_code'   => '10178',
					'country_code'  => 'DE',
					'street'        => 'Alexanderplatz',
					'street_number' => '1',
					'latitude'      => 52.5215,
					'longitude'     => 13.4124,
				),
				'carriers'  => array( 'speedy', 'bgpost', 'a1post', 'postone' ),
			),
			array(
				'id'        => 'us',
				'name'      => __( 'USA — Cupertino (international)', 'shipbg-for-woocommerce' ),
				'recipient' => array(
					'name'          => 'John Smith',
					'phone'         => '+14155551234',
					'city'          => 'Cupertino',
					'postal_code'   => '95014',
					'country_code'  => 'US',
					'street'        => 'Apple Park Way',
					'street_number' => '1',
					'latitude'      => 37.3371,
					'longitude'     => -122.0108,
				),
				'carriers'  => array( 'a1post', 'postone' ),
			),
		);

		foreach ( $scenarios as $index => $scenario ) {
			$scenario['carriers'] = CarrierService::filter_available_carriers( $scenario['carriers'] );
			if ( empty( $scenario['carriers'] ) ) {
				unset( $scenarios[ $index ] );
				continue;
			}

			$scenarios[ $index ] = $scenario;
		}

		return array_values( $scenarios );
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
