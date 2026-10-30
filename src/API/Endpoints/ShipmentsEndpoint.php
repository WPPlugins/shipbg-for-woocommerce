<?php
/**
 * ShipmentsEndpoint file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\API\Endpoints;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


use ShipBG\WooCommerce\API\Exceptions\ApiException;
use ShipBG\WooCommerce\API\RestController;
use ShipBG\WooCommerce\API\Client;
use ShipBG\WooCommerce\Admin\SenderSettings;
use ShipBG\WooCommerce\Services\AuthService;
use ShipBG\WooCommerce\Services\Money;
use ShipBG\WooCommerce\Services\OrderShipmentHooks;
use ShipBG\WooCommerce\Services\IntegrationFeatures;
use ShipBG\WooCommerce\Services\ShipmentService;

defined( 'ABSPATH' ) || exit;

/**
 * Shipments Endpoint class
 *
 * POST /wp-json/shipbg/v1/shipments — Create a new shipment.
 *
 * Requires WooCommerce admin permissions.
 * Used by the order meta box to create shipments.
 *
 * @since 1.0.0
 */
class ShipmentsEndpoint extends RestController {

	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected $rest_base = 'shipments';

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
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => $this->operation_permission( 'create_shipment' ),
					'args'                => $this->get_endpoint_args(),
				),
			)
		);
	}

	/**
	 * Get endpoint arguments.
	 *
	 * @return array<string, array<string, mixed>> Endpoint arguments.
	 */
	private function get_endpoint_args() {
		return array(
			'order_id'                   => array(
				'required'          => true,
				'type'              => 'integer',
				'description'       => __( 'WooCommerce order ID.', 'shipbg-for-woocommerce' ),
				'sanitize_callback' => 'absint',
				'validate_callback' => function ( $value ) {
					if ( absint( $value ) <= 0 ) {
						return new \WP_Error(
							'shipbg_invalid_order_id',
							__( 'Order ID must be a positive integer.', 'shipbg-for-woocommerce' )
						);
					}
					return true;
				},
			),
			'courier'                    => array(
				'required'          => true,
				'type'              => 'string',
				'description'       => __( 'Courier identifier.', 'shipbg-for-woocommerce' ),
				'sanitize_callback' => 'sanitize_text_field',
			),
			'service_type'               => array(
				'required'          => true,
				'type'              => 'string',
				'description'       => __( 'Service type (e.g., door-to-door, door-to-office).', 'shipbg-for-woocommerce' ),
				'sanitize_callback' => 'sanitize_text_field',
			),
			'weight'                     => array(
				'required'          => true,
				'type'              => 'number',
				'description'       => __( 'Package weight in kg.', 'shipbg-for-woocommerce' ),
				'sanitize_callback' => function ( $value ) {
					return floatval( $value );
				},
				'validate_callback' => function ( $value ) {
					if ( ! is_numeric( $value ) || floatval( $value ) <= 0 ) {
						return new \WP_Error(
							'shipbg_invalid_weight',
							__( 'Weight must be a positive number.', 'shipbg-for-woocommerce' )
						);
					}
					return true;
				},
			),
			'cod_amount'                 => array(
				'required'          => false,
				'type'              => 'string',
				'description'       => __( 'Cash on delivery amount in store currency.', 'shipbg-for-woocommerce' ),
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => function ( $value ) {
					if ( '' === $value || ( is_string( $value ) && null !== Money::try_parse_positive_decimal( $value ) ) ) {
						return true;
					}

					return new \WP_Error(
						'shipbg_invalid_cod_amount',
						__( 'Cash on delivery amount must be a positive number with no more than two decimal places.', 'shipbg-for-woocommerce' ),
						array( 'status' => 422 )
					);
				},
			),
			'description'                => array(
				'required'          => false,
				'type'              => 'string',
				'description'       => __( 'Package description.', 'shipbg-for-woocommerce' ),
				'sanitize_callback' => 'sanitize_textarea_field',
			),
			'note'                       => array(
				'required'          => false,
				'type'              => 'string',
				'description'       => __( 'Shipment note for the courier.', 'shipbg-for-woocommerce' ),
				'sanitize_callback' => 'sanitize_textarea_field',
			),
			'length'                     => array(
				'required'          => false,
				'type'              => 'number',
				'description'       => __( 'Package length in cm.', 'shipbg-for-woocommerce' ),
				'sanitize_callback' => function ( $value ) {
					return floatval( $value );
				},
			),
			'width'                      => array(
				'required'          => false,
				'type'              => 'number',
				'description'       => __( 'Package width in cm.', 'shipbg-for-woocommerce' ),
				'sanitize_callback' => function ( $value ) {
					return floatval( $value );
				},
			),
			'height'                     => array(
				'required'          => false,
				'type'              => 'number',
				'description'       => __( 'Package height in cm.', 'shipbg-for-woocommerce' ),
				'sanitize_callback' => function ( $value ) {
					return floatval( $value );
				},
			),
			'count'                      => array(
				'required'          => false,
				'type'              => 'integer',
				'description'       => __( 'Number of parcels.', 'shipbg-for-woocommerce' ),
				'sanitize_callback' => 'absint',
			),
			'speedy_payer'               => array(
				'required'          => false,
				'type'              => 'string',
				'description'       => __( 'Speedy payer override (SENDER or RECIPIENT).', 'shipbg-for-woocommerce' ),
				'sanitize_callback' => 'sanitize_text_field',
			),
			'speedy_sender_office_id'    => array(
				'required'          => false,
				'type'              => 'string',
				'description'       => __( 'Speedy sender office ID override.', 'shipbg-for-woocommerce' ),
				'sanitize_callback' => 'sanitize_text_field',
			),
			'speedy_send_from'           => array(
				'required'          => false,
				'type'              => 'string',
				'description'       => __( 'Speedy send from override (address or office).', 'shipbg-for-woocommerce' ),
				'sanitize_callback' => 'sanitize_text_field',
			),
			'speedy_cod_processing_type' => array(
				'required'          => false,
				'type'              => 'string',
				'description'       => __( 'Speedy COD processing type (CASH or POSTAL_MONEY_TRANSFER).', 'shipbg-for-woocommerce' ),
				'sanitize_callback' => 'sanitize_text_field',
			),
			'speedy_saturday_delivery'   => array(
				'required'    => false,
				'type'        => 'boolean',
				'description' => __( 'Enable Speedy Saturday delivery.', 'shipbg-for-woocommerce' ),
			),
			'speedy_obp_option'          => array(
				'required'          => false,
				'type'              => 'string',
				'description'       => __( 'Speedy Open Before Pay option (OPEN or TEST).', 'shipbg-for-woocommerce' ),
				'sanitize_callback' => 'sanitize_text_field',
			),
			'speedy_package_type'        => array(
				'required'          => false,
				'type'              => 'string',
				'description'       => __( 'Speedy package type override (e.g. BOX).', 'shipbg-for-woocommerce' ),
				'sanitize_callback' => 'sanitize_text_field',
			),
			'econt_send_from'            => array(
				'required'          => false,
				'type'              => 'string',
				'description'       => __( 'Econt send from override (address or office).', 'shipbg-for-woocommerce' ),
				'sanitize_callback' => 'sanitize_text_field',
			),
			'econt_payment_side'         => array(
				'required'          => false,
				'type'              => 'string',
				'description'       => __( 'Econt payment side override (SENDER or RECEIVER).', 'shipbg-for-woocommerce' ),
				'sanitize_callback' => 'sanitize_text_field',
			),
			'econt_payment_method'       => array(
				'required'          => false,
				'type'              => 'string',
				'description'       => __( 'Econt payment method override (cash, credit, voucher).', 'shipbg-for-woocommerce' ),
				'sanitize_callback' => 'sanitize_text_field',
			),
			'econt_pay_after'            => array(
				'required'          => false,
				'type'              => 'string',
				'description'       => __( 'Econt pay after option (accept or test).', 'shipbg-for-woocommerce' ),
				'sanitize_callback' => 'sanitize_text_field',
			),
			'econt_sender_office_code'   => array(
				'required'          => false,
				'type'              => 'string',
				'description'       => __( 'Econt sender office code override.', 'shipbg-for-woocommerce' ),
				'sanitize_callback' => 'sanitize_text_field',
			),
			'econt_cod_agreement_num'    => array(
				'required'          => false,
				'type'              => 'string',
				'description'       => __( 'Econt COD agreement number.', 'shipbg-for-woocommerce' ),
				'sanitize_callback' => 'sanitize_text_field',
			),
			'econt_sms_notification'     => array(
				'required'    => false,
				'type'        => 'boolean',
				'description' => __( 'Econt SMS notification to receiver.', 'shipbg-for-woocommerce' ),
			),
			'fragile'                    => array(
				'required'    => false,
				'type'        => 'boolean',
				'description' => __( 'Mark package as fragile.', 'shipbg-for-woocommerce' ),
			),
			'declared_value'             => array(
				'required'          => false,
				'description'       => __( 'Declared value as a major-unit decimal of the store currency, written with a dot and at most two decimals (e.g. 99.50). 0 means no declared value; omit the field to use the order subtotal. Values with a comma, more than two decimals or a negative sign are rejected with 400.', 'shipbg-for-woocommerce' ),
				'validate_callback' => function ( $value ) {
					if ( null === $value || '' === $value || null !== Money::try_parse_decimal( $value ) ) {
						return true;
					}

					return new \WP_Error(
						'shipbg_invalid_declared_value',
						__( 'Declared value must be a non-negative number with no more than two decimal places.', 'shipbg-for-woocommerce' ),
						array( 'status' => 400 )
					);
				},
			),
			'service_code'               => array(
				'required'          => false,
				'type'              => 'string',
				'description'       => __( 'Carrier-specific service code.', 'shipbg-for-woocommerce' ),
				'sanitize_callback' => 'sanitize_text_field',
			),
			'carrier_options'            => array(
				'required'    => false,
				'type'        => 'object',
				'description' => __( 'Carrier-specific options keyed by carrier slug.', 'shipbg-for-woocommerce' ),
			),
		);
	}

	/**
	 * Handle shipment creation request.
	 *
	 * Creates a shipment via the ShipBG API for a WooCommerce order.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 *
	 * @return \WP_REST_Response|\WP_Error Response object on success, WP_Error on failure.
	 */
	public function create_item( $request ) {
		$order_id = $this->sanitize_integer( $request->get_param( 'order_id' ) );

		$cod_amount       = $request->get_param( 'cod_amount' );
		$cod_amount       = '' === $cod_amount ? null : $cod_amount;
		$cod_amount_cents = null === $cod_amount ? null : Money::try_parse_positive_decimal( $cod_amount );
		if ( null !== $cod_amount && null === $cod_amount_cents ) {
			return $this->error_response(
				'shipbg_invalid_cod_amount',
				__( 'Cash on delivery amount must be a positive number with no more than two decimal places.', 'shipbg-for-woocommerce' ),
				422
			);
		}

		// Validate order exists.
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return $this->error_response(
				'shipbg_order_not_found',
				/* translators: %d: Order ID */
				sprintf( __( 'Order #%d not found.', 'shipbg-for-woocommerce' ), $order_id ),
				404
			);
		}

		if ( null !== $cod_amount_cents ) {
			$is_cod_order = \ShipBG\WooCommerce\Shipping\CODHandler::is_cod_order( $order );
			if ( ! $is_cod_order ) {
				return $this->error_response(
					'shipbg_cod_amount_requires_cod_order',
					__( 'A manual cash on delivery amount can only be used for a cash on delivery order.', 'shipbg-for-woocommerce' ),
					422
				);
			}

			$feature_status = IntegrationFeatures::resolve( IntegrationFeatures::EDITABLE_COD_AMOUNT );
			if ( is_wp_error( $feature_status ) ) {
				return $feature_status;
			}

			if ( ! $feature_status ) {
				return $this->error_response(
					'shipbg_feature_disabled',
					__( 'Editable cash on delivery amounts are not enabled for this integration.', 'shipbg-for-woocommerce' ),
					403
				);
			}
		}

		$params = array(
			'order_id'     => $order_id,
			'courier'      => $this->sanitize_string( $request->get_param( 'courier' ) ),
			'service_type' => $this->sanitize_string( $request->get_param( 'service_type' ) ),
			'weight'       => floatval( $request->get_param( 'weight' ) ),
		);

		if ( null !== $cod_amount_cents ) {
			$params['cod_amount_cents'] = $cod_amount_cents;
		}

		$description = $request->get_param( 'description' );
		if ( ! empty( $description ) ) {
			$params['description'] = sanitize_textarea_field( $description );
		}

		$note = $request->get_param( 'note' );
		if ( ! empty( $note ) ) {
			$params['note'] = sanitize_textarea_field( $note );
		}

		if ( $request->get_param( 'fragile' ) ) {
			$params['fragile'] = true;
		}

		// Major-unit decimal in, integer minor units out, converted once here.
		// An explicit 0 is kept; an invalid value is an error, never dropped.
		$declared_value = $request->get_param( 'declared_value' );
		if ( null !== $declared_value && '' !== $declared_value ) {
			$declared_value_cents = Money::try_parse_decimal( $declared_value );
			if ( null === $declared_value_cents ) {
				return $this->error_response(
					'shipbg_invalid_declared_value',
					__( 'Declared value must be a non-negative number with no more than two decimal places.', 'shipbg-for-woocommerce' ),
					400
				);
			}
			$params['declared_value'] = $declared_value_cents;
		}

		$service_code = $request->get_param( 'service_code' );
		if ( ! empty( $service_code ) ) {
			$params['service_code'] = sanitize_text_field( $service_code );
		}

		$carrier_options = $request->get_param( 'carrier_options' );
		if ( is_array( $carrier_options ) && ! empty( $carrier_options ) ) {
			$params['carrier_options'] = $carrier_options;
		}

		$length = $request->get_param( 'length' );
		if ( null !== $length && floatval( $length ) > 0 ) {
			$params['length'] = floatval( $length );
		}

		$width = $request->get_param( 'width' );
		if ( null !== $width && floatval( $width ) > 0 ) {
			$params['width'] = floatval( $width );
		}

		$height = $request->get_param( 'height' );
		if ( null !== $height && floatval( $height ) > 0 ) {
			$params['height'] = floatval( $height );
		}

		$count = $request->get_param( 'count' );
		if ( null !== $count && absint( $count ) > 1 ) {
			$params['count'] = absint( $count );
		}

		// Speedy-specific overrides from metabox.
		$speedy_payer = $this->sanitize_string( $request->get_param( 'speedy_payer' ) );
		if ( ! empty( $speedy_payer ) ) {
			$params['speedy_payer'] = $speedy_payer;
		}
		$speedy_sender_office = $this->sanitize_string( $request->get_param( 'speedy_sender_office_id' ) );
		if ( ! empty( $speedy_sender_office ) ) {
			$params['speedy_sender_office_id'] = $speedy_sender_office;
		}
		$speedy_send_from = $this->sanitize_string( $request->get_param( 'speedy_send_from' ) );
		if ( ! empty( $speedy_send_from ) ) {
			$params['speedy_send_from'] = $speedy_send_from;
		}
		$speedy_cod_type = $this->sanitize_string( $request->get_param( 'speedy_cod_processing_type' ) );
		if ( ! empty( $speedy_cod_type ) ) {
			$params['speedy_cod_processing_type'] = $speedy_cod_type;
		}
		if ( null !== $request->get_param( 'speedy_saturday_delivery' ) ) {
			$params['speedy_saturday_delivery'] = (bool) $request->get_param( 'speedy_saturday_delivery' );
		}
		$speedy_obp = $this->sanitize_string( $request->get_param( 'speedy_obp_option' ) );
		if ( ! empty( $speedy_obp ) ) {
			$params['speedy_obp_option'] = $speedy_obp;
		}
		$speedy_package = $this->sanitize_string( $request->get_param( 'speedy_package_type' ) );
		if ( ! empty( $speedy_package ) ) {
			$params['speedy_package_type'] = $speedy_package;
		}

		$econt_send_from = $this->sanitize_string( $request->get_param( 'econt_send_from' ) );
		if ( ! empty( $econt_send_from ) ) {
			$params['econt_send_from'] = $econt_send_from;
		}
		$econt_payment_side = $this->sanitize_string( $request->get_param( 'econt_payment_side' ) );
		if ( ! empty( $econt_payment_side ) ) {
			$params['econt_payment_side'] = $econt_payment_side;
		}
		$econt_payment_method = $this->sanitize_string( $request->get_param( 'econt_payment_method' ) );
		if ( ! empty( $econt_payment_method ) ) {
			$params['econt_payment_method'] = $econt_payment_method;
		}
		$econt_pay_after = $this->sanitize_string( $request->get_param( 'econt_pay_after' ) );
		if ( ! empty( $econt_pay_after ) ) {
			$params['econt_pay_after'] = $econt_pay_after;
		}
		$econt_sender_office_code = $this->sanitize_string( $request->get_param( 'econt_sender_office_code' ) );
		if ( ! empty( $econt_sender_office_code ) ) {
			$params['econt_sender_office_code'] = $econt_sender_office_code;
		}
		$econt_cod_agreement_num = $this->sanitize_string( $request->get_param( 'econt_cod_agreement_num' ) );
		if ( ! empty( $econt_cod_agreement_num ) ) {
			$params['econt_cod_agreement_num'] = $econt_cod_agreement_num;
		}
		if ( null !== $request->get_param( 'econt_sms_notification' ) ) {
			$params['econt_sms_notification'] = (bool) $request->get_param( 'econt_sms_notification' );
		}
		$veto = OrderShipmentHooks::preflight( $order, array( 'source' => 'legacy_rest' ) );
		if ( null !== $veto ) {
			return $this->error_response( 'shipbg_shipment_vetoed', $veto->get_error_message(), 422 );
		}

		try {
			/**
			 * Filters shipment parameters before API call.
			 *
			 * @since 1.0.0
			 *
			 * @param array            $params  Shipment parameters.
			 * @param \WC_Order        $order   The WooCommerce order.
			 * @param \WP_REST_Request $request The REST request object.
			 */
			$params = apply_filters( 'shipbg_create_shipment_params', $params, $order, $request );

			$auth  = new AuthService();
			$token = $auth->get_token();

			if ( empty( $token ) ) {
				return $this->error_response(
					'shipbg_not_connected',
					__( 'ShipBG API is not connected.', 'shipbg-for-woocommerce' ),
					503
				);
			}

			$client          = new Client( \ShipBG\WooCommerce\Core\Plugin::get_api_url(), $token );
			$sender_settings = new SenderSettings();
			$shipment_svc    = new ShipmentService( $client, $sender_settings );
			$shipment        = $shipment_svc->create_from_order( $order, $params, array( 'creation_source' => 'legacy_rest' ) );

			// shipbg_shipment_created ($shipment, $data, $order) is fired inside
			// ShipmentService::create_from_order(). Do not fire it again here.

			return $this->success_response( $shipment, 201 );
		} catch ( ApiException $e ) {
			OrderShipmentHooks::announce_failed( $order->get_id(), $e, array( 'source' => 'legacy_rest' ) );
			return $this->problem_response( $e );
		} catch ( \InvalidArgumentException $e ) {
			OrderShipmentHooks::announce_failed( $order->get_id(), $e, array( 'source' => 'legacy_rest' ) );
			return $this->error_response(
				'shipbg_invalid_shipment_data',
				$e->getMessage(),
				400
			);
		} catch ( \Throwable $e ) {
			OrderShipmentHooks::announce_failed( $order->get_id(), $e, array( 'source' => 'legacy_rest' ) );
			return $this->error_response(
				'shipbg_shipment_creation_failed',
				__( 'Shipment creation failed due to an unexpected error.', 'shipbg-for-woocommerce' ),
				500
			);
		}
	}
}
