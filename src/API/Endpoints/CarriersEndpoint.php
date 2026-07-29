<?php
/**
 * CarriersEndpoint file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\API\Endpoints;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use ShipBG\WooCommerce\API\Client;
use ShipBG\WooCommerce\API\Exceptions\ApiException;
use ShipBG\WooCommerce\API\RestController;
use ShipBG\WooCommerce\Admin\CountryOptions;
use ShipBG\WooCommerce\Services\AuthService;
use ShipBG\WooCommerce\Services\CarrierService;
use ShipBG\WooCommerce\Services\CarrierSetupRequirements;

/**
 * Carriers Endpoint class
 *
 * Handles carrier account CRUD and lookup operations.
 *
 * @since 1.0.0
 */
class CarriersEndpoint extends RestController {

	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected $rest_base = 'carriers';

	/**
	 * Carrier service instance.
	 *
	 * @var CarrierService
	 */
	private $carrier_service;

	/**
	 * Constructor.
	 *
	 * @param CarrierService $carrier_service Carrier service instance.
	 */
	public function __construct( CarrierService $carrier_service ) {
		$this->carrier_service = $carrier_service;
	}

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'save_carrier' ),
					'permission_callback' => array( $this, 'check_admin_permission' ),
					'args'                => array(
						'carrier'          => array(
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => array( $this, 'sanitize_string' ),
						),
						'credentials'      => array(
							'required' => false,
							'type'     => 'object',
						),
						'is_test'          => array(
							'required'          => false,
							'type'              => 'boolean',
							'default'           => false,
							'sanitize_callback' => array( $this, 'sanitize_boolean' ),
						),
						'account_id'       => array(
							'required'          => false,
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => array( $this, 'sanitize_string' ),
						),
						'carrier_settings' => array(
							'required' => false,
							'type'     => 'object',
							'default'  => array(),
						),
						'verify'           => array(
							'required'          => false,
							'type'              => 'boolean',
							'default'           => false,
							'sanitize_callback' => array( $this, 'sanitize_boolean' ),
						),
						'wizard_stage'     => array(
							'required'          => false,
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => array( $this, 'sanitize_string' ),
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/test',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'test_carrier' ),
					'permission_callback' => array( $this, 'check_admin_permission' ),
					'args'                => array(
						'carrier'     => array(
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => array( $this, 'sanitize_string' ),
						),
						'credentials' => array(
							'required' => false,
							'type'     => 'object',
							'default'  => array(),
						),
						'is_test'     => array(
							'required'          => false,
							'type'              => 'boolean',
							'default'           => false,
							'sanitize_callback' => array( $this, 'sanitize_boolean' ),
						),
						'account_id'  => array(
							'required'          => false,
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => array( $this, 'sanitize_string' ),
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\w-]+)',
			array(
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_carrier' ),
					'permission_callback' => array( $this, 'check_admin_permission' ),
					'args'                => array(
						'id' => array(
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => array( $this, 'sanitize_string' ),
						),
					),
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_carrier' ),
					'permission_callback' => array( $this, 'check_admin_permission' ),
					'args'                => array(
						'id'        => array(
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => array( $this, 'sanitize_string' ),
						),
						'is_active' => array(
							'required'          => false,
							'type'              => 'boolean',
							'sanitize_callback' => array( $this, 'sanitize_boolean' ),
						),
						'carrier'   => array(
							'required'          => false,
							'type'              => 'string',
							'sanitize_callback' => array( $this, 'sanitize_string' ),
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/lookup/hs-codes',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_hs_codes' ),
					'permission_callback' => array( $this, 'check_admin_permission' ),
					'args'                => array(
						'query'        => array(
							'required'          => false,
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => array( $this, 'sanitize_string' ),
						),
						'limit'        => array(
							'required'          => false,
							'type'              => 'integer',
							'default'           => 20,
							'sanitize_callback' => array( $this, 'sanitize_integer' ),
						),
						'jurisdiction' => array(
							'required'          => false,
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => array( $this, 'sanitize_string' ),
						),
						'source'       => array(
							'required'          => false,
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => array( $this, 'sanitize_string' ),
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/lookup/speedy-contracts',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_speedy_contracts' ),
					'permission_callback' => array( $this, 'check_admin_permission' ),
					'args'                => array(
						'account_id' => array(
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => array( $this, 'sanitize_string' ),
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/lookup/speedy-services',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_speedy_services' ),
					'permission_callback' => array( $this, 'check_admin_permission' ),
					'args'                => array(
						'account_id' => array(
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => array( $this, 'sanitize_string' ),
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/lookup/econt-agreements',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_econt_agreements' ),
					'permission_callback' => array( $this, 'check_admin_permission' ),
					'args'                => array(
						'account_id' => array(
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => array( $this, 'sanitize_string' ),
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<account_id>[a-zA-Z0-9-]+)/discovery',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_discovery' ),
					'permission_callback' => array( $this, 'check_admin_permission' ),
					'args'                => array(
						'account_id' => array(
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => array( $this, 'sanitize_string' ),
						),
					),
				),
			)
		);
	}

	/**
	 * Pass-through to the backend GET /api/v1/carrier-accounts/{id}/discovery
	 * endpoint. Returns whatever live data the merchant's carrier exposes
	 * (for example products, senders, insurances). Plugin UIs use this to
	 * populate dropdowns instead of asking the merchant to hand-type IDs.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_discovery( \WP_REST_Request $request ) {
		$account_id = $request->get_param( 'account_id' );
		$auth       = new AuthService();
		$token      = $auth->get_token();

		if ( empty( $token ) ) {
			return new \WP_Error(
				'shipbg_not_connected',
				__( 'ShipBG is not connected. Configure the API token first.', 'shipbg-for-woocommerce' ),
				array( 'status' => 400 )
			);
		}

		try {
			$client   = new Client( \ShipBG\WooCommerce\Core\Plugin::get_api_url(), $token );
			$response = $client->get( '/carrier-accounts/' . rawurlencode( $account_id ) . '/discovery' );
		} catch ( ApiException $e ) {
			return new \WP_Error(
				'shipbg_discovery_failed',
				$e->getMessage(),
				array( 'status' => $e->getCode() > 0 ? $e->getCode() : 502 )
			);
		}

		return rest_ensure_response( $response );
	}

	/**
	 * Sanitize a boolean parameter.
	 *
	 * @param mixed $value Value to sanitize.
	 * @return bool
	 */
	public function sanitize_boolean( $value ): bool {
		return filter_var( $value, FILTER_VALIDATE_BOOLEAN );
	}

	/**
	 * Save or update a carrier account.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return \WP_REST_Response|\WP_Error
	 * @throws ApiException Re-thrown when updating an account fails with a non-404 status.
	 */
	public function save_carrier( \WP_REST_Request $request ) {
		$carrier                     = $request->get_param( 'carrier' );
		$credentials                 = $request->get_param( 'credentials' ) ? $request->get_param( 'credentials' ) : array();
		$is_test                     = $request->get_param( 'is_test' );
		$account_id                  = $request->get_param( 'account_id' );
		$carrier_settings            = $request->get_param( 'carrier_settings' ) ? $request->get_param( 'carrier_settings' ) : array();
		$verify                      = (bool) $request->get_param( 'verify' );
		$wizard_stage                = $this->sanitize_wizard_stage( (string) $request->get_param( 'wizard_stage' ) );
		$product_selection_submitted = array_key_exists( 'enabled_products', $credentials );
		$submitted_products          = $product_selection_submitted ? $credentials['enabled_products'] : null;

		if (
			$product_selection_submitted
			&& ! empty( $account_id )
			&& in_array( (string) $carrier, array( 'postone', 'direx' ), true )
			&& ( ( is_string( $submitted_products ) && '' === trim( $submitted_products ) ) || ( is_array( $submitted_products ) && empty( $submitted_products ) ) )
		) {
			return $this->error_response(
				'missing_enabled_products',
				__( 'Select at least one carrier service offered by your contract.', 'shipbg-for-woocommerce' ),
				400
			);
		}

		// Drop empty/null credential values so a blank password input (e.g. the
		// "leave blank to keep current" hint during partial updates) never overwrites
		// a stored credential. For new accounts this surfaces missing required
		// fields as a clean validation error from the carrier credential DTO
		// instead of silently storing nulls.
		$credentials = array_filter(
			$credentials,
			static fn( $value ): bool => null !== $value && '' !== $value
		);

		// enabled_products is a list<string> in the backend Credentials DTO for
		// carriers that expose product toggles. The settings page encodes it as a comma-separated hidden input so
		// the existing collectCredentials JS picks it up; convert it back to an
		// array here, mirroring how this endpoint already splits
		// allowed_delivery_methods and excluded_countries below.
		if ( isset( $credentials['enabled_products'] ) && is_string( $credentials['enabled_products'] ) ) {
			$credentials['enabled_products'] = array_values(
				array_filter(
					array_map( 'trim', explode( ',', $credentials['enabled_products'] ) ),
					static fn( $value ): bool => '' !== $value
				)
			);
		}

		if ( isset( $credentials['enabled_products'] ) && is_array( $credentials['enabled_products'] ) ) {
			$credentials['enabled_products'] = array_values(
				array_unique(
					array_filter(
						array_map(
							static fn( $value ): string => strtoupper( trim( (string) $value ) ),
							$credentials['enabled_products']
						),
						static fn( $value ): bool => '' !== $value
					)
				)
			);
		}

		if ( empty( $carrier ) ) {
			return $this->error_response( 'missing_carrier', __( 'Carrier is required.', 'shipbg-for-woocommerce' ), 400 );
		}

		if ( CarrierService::is_carrier_unavailable( (string) $carrier ) ) {
			return $this->error_response( 'carrier_unavailable', CarrierService::get_unavailable_message( (string) $carrier ), 400 );
		}

		if ( 'pigeon' === (string) $carrier ) {
			foreach ( array( 'pickup_type', 'pickup_office_id' ) as $sender_field ) {
				if ( array_key_exists( $sender_field, $credentials ) ) {
					$carrier_settings[ $sender_field ] = $credentials[ $sender_field ];
					unset( $credentials[ $sender_field ] );
				}
			}
		}

		$country_validation_error = $this->validate_and_normalise_origin_country( (string) $carrier, $carrier_settings );
		if ( $country_validation_error instanceof \WP_Error ) {
			return $country_validation_error;
		}

		if ( empty( $account_id ) && empty( $credentials ) ) {
			return $this->error_response( 'missing_credentials', __( 'Credentials are required.', 'shipbg-for-woocommerce' ), 400 );
		}

		$auth_field_keys = $this->carrier_service->get_auth_field_keys( $carrier );
		$has_new_auth    = ! empty(
			array_filter(
				$credentials,
				static function ( $value, string $key ) use ( $auth_field_keys ): bool {
					return in_array( $key, $auth_field_keys, true ) && '' !== (string) $value;
				},
				ARRAY_FILTER_USE_BOTH
			)
		);

		// Pre-test only for new accounts. On update the backend UpdateCarrierAccountAction
		// runs the verifier against merged stored+partial credentials, so a plugin-side
		// pre-test with partial creds would falsely reject as "field is required".
		if ( $has_new_auth && empty( $account_id ) ) {
			try {
				$this->carrier_service->test_credentials( $carrier, $credentials, $is_test );
			} catch ( \ShipBG\WooCommerce\API\Exceptions\ValidationException $e ) {
				return $this->handle_api_exception( $e );
			} catch ( ApiException $e ) {
				return $this->error_response(
					'credential_validation_failed',
					sprintf(
					/* translators: %s: error message */
						__( 'Credential validation failed: %s', 'shipbg-for-woocommerce' ),
						$e->getMessage()
					),
					400
				);
			} catch ( \Throwable $e ) {
				return $this->error_response( 'validation_error', $e->getMessage(), 400 );
			}
		}

		$settings_payload = $this->normalise_carrier_settings( (string) $carrier, $carrier_settings );
		$missing_sender   = in_array( $wizard_stage, array( 'auth', 'settings' ), true ) ? array() : $this->missing_sender_fields( (string) $carrier, $settings_payload, $credentials );
		if ( ! empty( $missing_sender ) ) {
			return $this->error_response(
				'missing_sender',
				sprintf(
					/* translators: %s: comma-separated sender fields. */
					__( 'Sender details are required for this carrier: %s', 'shipbg-for-woocommerce' ),
					implode( ', ', $missing_sender )
				),
				400,
				array( 'missing_fields' => $missing_sender )
			);
		}

		try {
			$account = null;
			$updated = false;

			if ( ! empty( $account_id ) ) {
				$update_data = array( 'is_test' => $is_test );
				// $verify forces an empty credentials array through to the backend update,
				// which triggers $verifier->execute() against the merged stored credentials
				// (Re-test flow with no field changes).
				if ( ! empty( $credentials ) || $verify ) {
					$update_data['credentials'] = $credentials;
				}
				if ( ! empty( $settings_payload ) ) {
					$update_data['settings'] = $settings_payload;
				}

				try {
					$account = $this->carrier_service->update_account( $account_id, $update_data );
					$updated = true;
				} catch ( ApiException $e ) {
					if ( 404 === $e->getCode() ) {
						$account_id = '';
					} else {
						throw $e;
					}
				}
			}

			if ( ! $updated ) {
				$carriers = CarrierService::get_supported_carriers();
				$name     = $carriers[ $carrier ] ?? $carrier;

				$account = $this->carrier_service->create_account(
					$carrier,
					$name,
					$credentials,
					$is_test,
					$settings_payload
				);
			}

				return $this->success_response(
					array(
						'message'    => $updated
							? __( 'Carrier account updated successfully.', 'shipbg-for-woocommerce' )
							: __( 'Carrier account created successfully.', 'shipbg-for-woocommerce' ),
						'account_id' => $account['id'] ?? $account_id,
					)
				);
		} catch ( ApiException $e ) {
			return $this->handle_api_exception( $e );
		} catch ( \InvalidArgumentException $e ) {
			return $this->error_response( 'invalid_argument', $e->getMessage(), 400 );
		}
	}

	/**
	 * Sanitize the optional setup-wizard save stage.
	 *
	 * @param string $value Raw stage value.
	 * @return string
	 */
	private function sanitize_wizard_stage( string $value ): string {
		$value = strtolower( trim( $value ) );

		return in_array( $value, array( 'auth', 'sender', 'settings' ), true ) ? $value : '';
	}

	/**
	 * Normalize flat plugin form settings into backend courier_accounts.settings.
	 *
	 * @param string               $carrier Carrier slug.
	 * @param array<string, mixed> $carrier_settings Raw form settings.
	 * @return array<string, mixed>
	 */
	private function normalise_carrier_settings( string $carrier, array $carrier_settings ): array {
		$settings_payload = array();

		if ( isset( $carrier_settings['sender'] ) && is_array( $carrier_settings['sender'] ) ) {
			$settings_payload['sender'] = array_filter(
				$carrier_settings['sender'],
				static fn( $value ): bool => null !== $value && '' !== $value
			);
			unset( $carrier_settings['sender'] );
		}

		if ( isset( $carrier_settings['allowed_delivery_methods'] ) ) {
			$raw_methods                                  = $carrier_settings['allowed_delivery_methods'];
			$settings_payload['allowed_delivery_methods'] = '' !== $raw_methods
				? array_filter( explode( ',', $raw_methods ) )
				: array();
			unset( $carrier_settings['allowed_delivery_methods'] );
		}

		if ( isset( $carrier_settings['excluded_countries'] ) ) {
			$settings_payload['excluded_countries'] = self::normalise_country_code_list( $carrier_settings['excluded_countries'] );
			unset( $carrier_settings['excluded_countries'] );
		}

		if ( 'speedy' === $carrier && array_key_exists( 'sender_account', $carrier_settings ) ) {
			$raw_sender = (string) $carrier_settings['sender_account'];
			if ( 'private_person' === $raw_sender ) {
				$settings_payload['sender_config'] = array(
					'sender_type' => 'private_person',
					'client_id'   => null,
				);
			} elseif ( '' !== $raw_sender ) {
				$settings_payload['sender_config'] = array(
					'sender_type' => 'company',
					'client_id'   => (int) $raw_sender,
				);
			}
			unset( $carrier_settings['sender_account'] );
		}

		if ( 'sameday' === $carrier && array_key_exists( 'pickup_point_id', $carrier_settings ) ) {
			$raw_pickup                                = trim( (string) $carrier_settings['pickup_point_id'] );
			$existing_sender_config                    = isset( $settings_payload['sender_config'] ) && is_array( $settings_payload['sender_config'] )
				? $settings_payload['sender_config']
				: array();
			$existing_sender_config['pickup_point_id'] = '' === $raw_pickup ? null : $raw_pickup;
			$settings_payload['sender_config']         = $existing_sender_config;
			unset( $carrier_settings['pickup_point_id'] );
		}

		if ( 'pigeon' === $carrier && ( array_key_exists( 'pickup_type', $carrier_settings ) || array_key_exists( 'pickup_office_id', $carrier_settings ) ) ) {
			$existing_sender_config = isset( $settings_payload['sender_config'] ) && is_array( $settings_payload['sender_config'] )
				? $settings_payload['sender_config']
				: array();

			if ( array_key_exists( 'pickup_type', $carrier_settings ) ) {
				$raw_pickup_type = trim( (string) $carrier_settings['pickup_type'] );
				if ( '' !== $raw_pickup_type ) {
					$existing_sender_config['pickup_type'] = $raw_pickup_type;
				}
				unset( $carrier_settings['pickup_type'] );
			}

			if ( array_key_exists( 'pickup_office_id', $carrier_settings ) ) {
				$raw_pickup_office = trim( (string) $carrier_settings['pickup_office_id'] );
				if ( '' !== $raw_pickup_office ) {
					$existing_sender_config['pickup_office_id'] = $raw_pickup_office;
					if ( empty( $existing_sender_config['pickup_type'] ) ) {
						$existing_sender_config['pickup_type'] = 'office';
					}
				}
				unset( $carrier_settings['pickup_office_id'] );
			}

			$settings_payload['sender_config'] = $existing_sender_config;
		}

		if ( ! empty( $carrier_settings ) ) {
			$settings_key                      = $carrier . '_defaults';
			$settings_payload[ $settings_key ] = $carrier_settings;
		}

		return $settings_payload;
	}

	/**
	 * Validate the Direx/PostOne country of origin against WooCommerce countries.
	 *
	 * @param string               $carrier          Carrier slug.
	 * @param array<string, mixed> $carrier_settings Submitted carrier settings.
	 * @return \WP_Error|null
	 */
	private function validate_and_normalise_origin_country( string $carrier, array &$carrier_settings ): ?\WP_Error {
		if (
			! in_array( $carrier, array( 'postone', 'direx' ), true )
			|| ! array_key_exists( 'country_origin', $carrier_settings )
		) {
			return null;
		}

		if ( ! is_string( $carrier_settings['country_origin'] ) ) {
			return $this->error_response(
				'invalid_country_origin',
				__( 'Select a valid country of origin.', 'shipbg-for-woocommerce' ),
				400
			);
		}

		$raw_country = trim( $carrier_settings['country_origin'] );
		if ( '' === $raw_country ) {
			$carrier_settings['country_origin'] = '';

			return null;
		}

		if ( empty( CountryOptions::all() ) ) {
			return $this->error_response(
				'country_options_unavailable',
				__( 'Country list unavailable. Reload the page and try again.', 'shipbg-for-woocommerce' ),
				503
			);
		}

		$country = CountryOptions::normalize( $raw_country );
		if ( '' === $country ) {
			return $this->error_response(
				'invalid_country_origin',
				__( 'Select a valid country of origin.', 'shipbg-for-woocommerce' ),
				400
			);
		}

		$carrier_settings['country_origin'] = $country;

		return null;
	}

	/**
	 * Normalize a country-code list coming from either legacy comma text input
	 * or the multi-select country field.
	 *
	 * @param mixed $value Raw country-code list.
	 * @return list<string>
	 */
	private static function normalise_country_code_list( $value ): array {
		$values = is_array( $value ) ? $value : explode( ',', (string) $value );
		$codes  = array();

		foreach ( $values as $country_code ) {
			if ( ! is_scalar( $country_code ) ) {
				continue;
			}

			$code = strtoupper( trim( (string) $country_code ) );
			if ( '' !== $code ) {
				$codes[] = $code;
			}
		}

		return array_values( array_unique( $codes ) );
	}

	/**
	 * Return required sender fields that are missing from the account settings.
	 *
	 * @param string               $carrier Carrier slug.
	 * @param array<string, mixed> $settings Account settings payload.
	 * @param array<string, mixed> $credentials Credential payload.
	 * @return list<string>
	 */
	private function missing_sender_fields( string $carrier, array $settings, array $credentials = array() ): array {
		$sender = isset( $settings['sender'] ) && is_array( $settings['sender'] )
			? $settings['sender']
			: array();

		$missing       = array();
		$sender_config = isset( $settings['sender_config'] ) && is_array( $settings['sender_config'] )
			? $settings['sender_config']
			: array();

		foreach ( CarrierSetupRequirements::required_sender_fields( $carrier, $sender_config, $credentials ) as $field ) {
			if ( empty( $sender[ $field ] ) ) {
				$missing[] = $field;
			}
		}

		foreach ( CarrierSetupRequirements::required_identity_fields( $carrier, $sender_config, $credentials ) as $field ) {
			if ( 'sender_account' === $field ) {
				if ( empty( $sender_config['sender_type'] ) ) {
					$missing[] = $field;
				}
				continue;
			}
			if ( 'pickup_point_id' === $field ) {
				if ( empty( $sender_config['pickup_point_id'] ) ) {
					$missing[] = $field;
				}
				continue;
			}
			if ( 'pickup_office_id' === $field ) {
				if ( empty( $sender_config['pickup_office_id'] ) && empty( $credentials['pickup_office_id'] ) ) {
					$missing[] = $field;
				}
				continue;
			}
			if ( empty( $credentials[ $field ] ) ) {
				$missing[] = $field;
			}
		}

		return $missing;
	}

	/**
	 * Test carrier connection.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function test_carrier( \WP_REST_Request $request ) {
		$carrier     = $request->get_param( 'carrier' );
		$credentials = $request->get_param( 'credentials' ) ? $request->get_param( 'credentials' ) : array();
		$is_test     = $request->get_param( 'is_test' );
		$account_id  = $request->get_param( 'account_id' );

		if ( empty( $carrier ) ) {
			return $this->error_response( 'missing_carrier', __( 'Carrier is required.', 'shipbg-for-woocommerce' ), 400 );
		}

		if ( CarrierService::is_carrier_unavailable( (string) $carrier ) ) {
			return $this->error_response( 'carrier_unavailable', CarrierService::get_unavailable_message( (string) $carrier ), 400 );
		}

		if ( isset( $credentials['enabled_products'] ) && is_string( $credentials['enabled_products'] ) ) {
			$credentials['enabled_products'] = array_values(
				array_filter(
					array_map( 'trim', explode( ',', $credentials['enabled_products'] ) ),
					static fn( $value ): bool => '' !== $value
				)
			);
		}

		$auth_field_keys = $this->carrier_service->get_auth_field_keys( $carrier );
		$has_new_auth    = ! empty(
			array_filter(
				$credentials,
				static function ( string $key ) use ( $auth_field_keys ): bool {
					return in_array( $key, $auth_field_keys, true );
				},
				ARRAY_FILTER_USE_KEY
			)
		);

		try {
			if ( ! $has_new_auth && ! empty( $account_id ) ) {
				$this->carrier_service->test_existing_account( $account_id );
			} elseif ( $has_new_auth ) {
				$this->carrier_service->test_credentials( $carrier, $credentials, $is_test );
			} else {
				return $this->error_response(
					'no_credentials',
					__( 'No credentials provided and no existing account to test.', 'shipbg-for-woocommerce' ),
					400
				);
			}

			return $this->success_response(
				array( 'message' => __( 'Connection successful! Credentials are valid.', 'shipbg-for-woocommerce' ) )
			);
		} catch ( ApiException $e ) {
			return $this->handle_api_exception( $e );
		} catch ( \InvalidArgumentException $e ) {
			return $this->error_response( 'invalid_argument', $e->getMessage(), 400 );
		}
	}

	/**
	 * Delete a carrier account.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_carrier( \WP_REST_Request $request ) {
		$account_id = $request->get_param( 'id' );

		if ( empty( $account_id ) ) {
			return $this->error_response( 'missing_account_id', __( 'Account ID is required.', 'shipbg-for-woocommerce' ), 400 );
		}

		try {
			$this->carrier_service->delete_account( $account_id );

			return $this->success_response(
				array( 'message' => __( 'Carrier disconnected successfully.', 'shipbg-for-woocommerce' ) )
			);
		} catch ( ApiException $e ) {
			return $this->handle_api_exception( $e );
		}
	}

	/**
	 * Update a carrier account (toggle active status).
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_carrier( \WP_REST_Request $request ) {
		$account_id = $request->get_param( 'id' );
		$is_active  = $request->get_param( 'is_active' );
		$carrier    = $request->get_param( 'carrier' );

		if ( empty( $account_id ) ) {
			return $this->error_response( 'missing_account_id', __( 'Account ID is required.', 'shipbg-for-woocommerce' ), 400 );
		}

		if ( ! empty( $carrier ) && CarrierService::is_carrier_unavailable( (string) $carrier ) ) {
			return $this->error_response( 'carrier_unavailable', CarrierService::get_unavailable_message( (string) $carrier ), 400 );
		}

		try {
			$this->carrier_service->update_account(
				$account_id,
				array( 'is_active' => $is_active )
			);

			if ( $is_active && ! empty( $carrier ) ) {
				$all_accounts = $this->carrier_service->list_accounts();
				foreach ( $all_accounts as $other ) {
					if (
						( $other['carrier'] ?? '' ) === $carrier
						&& ( $other['id'] ?? '' ) !== $account_id
						&& ! empty( $other['is_active'] )
					) {
						$this->carrier_service->update_account(
							$other['id'],
							array( 'is_active' => false )
						);
					}
				}
			}

			return $this->success_response(
				array( 'message' => __( 'Carrier status updated.', 'shipbg-for-woocommerce' ) )
			);
		} catch ( ApiException $e ) {
			return $this->handle_api_exception( $e );
		}
	}

	/**
	 * Get HS codes.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_hs_codes( \WP_REST_Request $request ) {
		$query        = $request->get_param( 'query' );
		$limit        = $request->get_param( 'limit' );
		$jurisdiction = strtoupper( trim( (string) $request->get_param( 'jurisdiction' ) ) );
		$source       = trim( (string) $request->get_param( 'source' ) );

		$auth  = new AuthService();
		$token = $auth->get_token();

		if ( empty( $token ) ) {
			return $this->error_response( 'not_connected', __( 'Not connected to ShipBG.', 'shipbg-for-woocommerce' ), 403 );
		}

		$api_url = rtrim( (string) \ShipBG\WooCommerce\Core\Plugin::get_api_url(), '/' );

		if ( empty( $api_url ) ) {
			return $this->error_response( 'missing_api_url', __( 'ShipBG API URL not configured.', 'shipbg-for-woocommerce' ), 403 );
		}

		try {
			$client    = new Client( $api_url, $token );
			$api_query = array(
				'q'         => $query,
				'limit'     => min( (int) $limit, 20 ),
				'leaf_only' => true,
			);
			if ( '' !== $jurisdiction ) {
				$api_query['jurisdiction'] = $jurisdiction;
			}
			if ( '' !== $source ) {
				$api_query['source'] = $source;
			}

			$response = $client->get( '/hs-codes', $api_query );

			$results = array();
			if ( is_array( $response ) ) {
				foreach ( $response as $item ) {
					if ( isset( $item['hscode'], $item['description'] ) ) {
						$item_source       = isset( $item['source'] ) ? (string) $item['source'] : '';
						$item_jurisdiction = isset( $item['jurisdiction'] ) ? (string) $item['jurisdiction'] : '';
						$item_version      = isset( $item['hts_version'] ) ? (string) $item['hts_version'] : '';
						$catalog_label     = self::hs_catalog_label( $item_source, $item_jurisdiction, $item_version );
						$results[]         = array(
							'id'           => $item['hscode'],
							'text'         => '[' . $catalog_label . '] ' . $item['hscode'] . ' — ' . $item['description'],
							'source'       => $item_source,
							'jurisdiction' => $item_jurisdiction,
							'version'      => $item_version,
						);
					}
				}
			}

			return $this->success_response( array( 'results' => $results ) );
		} catch ( ApiException $e ) {
			return $this->handle_api_exception( $e );
		}
	}

	/**
	 * Build an explicit source label for an HS catalog result.
	 *
	 * @param string $source       Catalog source identifier.
	 * @param string $jurisdiction Catalog jurisdiction.
	 * @param string $version      Catalog version.
	 *
	 * @return string
	 */
	private static function hs_catalog_label( string $source, string $jurisdiction, string $version ): string {
		$known_labels = array(
			'eu_cn_taric' => 'EU CN/TARIC',
			'usitc_hts'   => 'US HTS',
		);
		$label        = $known_labels[ $source ] ?? trim( strtoupper( $jurisdiction . ' ' . str_replace( '_', ' ', $source ) ) );

		return trim( $label . ' ' . $version );
	}

	/**
	 * Get Speedy contracts.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_speedy_contracts( \WP_REST_Request $request ) {
		$account_id = $request->get_param( 'account_id' );

		if ( empty( $account_id ) ) {
			return $this->error_response( 'missing_account_id', __( 'Account ID is required.', 'shipbg-for-woocommerce' ), 400 );
		}

		try {
			$contracts = $this->carrier_service->get_speedy_contracts( $account_id );
			return $this->success_response( array( 'contracts' => $contracts ) );
		} catch ( ApiException $e ) {
			return $this->handle_api_exception( $e );
		}
	}

	/**
	 * Get Speedy services.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_speedy_services( \WP_REST_Request $request ) {
		$account_id = $request->get_param( 'account_id' );

		if ( empty( $account_id ) ) {
			return $this->error_response( 'missing_account_id', __( 'Account ID is required.', 'shipbg-for-woocommerce' ), 400 );
		}

		try {
			$services = $this->carrier_service->get_speedy_all_services( $account_id );
			return $this->success_response( array( 'services' => $services ) );
		} catch ( ApiException $e ) {
			return $this->handle_api_exception( $e );
		}
	}

	/**
	 * Get Econt agreements.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_econt_agreements( \WP_REST_Request $request ) {
		$account_id = $request->get_param( 'account_id' );

		if ( empty( $account_id ) ) {
			return $this->error_response( 'missing_account_id', __( 'Account ID is required.', 'shipbg-for-woocommerce' ), 400 );
		}

		try {
			$agreements = $this->carrier_service->get_econt_agreements( $account_id );
			return $this->success_response( array( 'agreements' => $agreements ) );
		} catch ( ApiException $e ) {
			return $this->handle_api_exception( $e );
		}
	}
}
