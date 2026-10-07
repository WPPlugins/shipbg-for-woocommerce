<?php
/**
 * OrderShipmentsEndpoint file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\API\Endpoints;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use ShipBG\WooCommerce\API\RestController;
use ShipBG\WooCommerce\Services\AuthService;
use ShipBG\WooCommerce\Services\Money;
use ShipBG\WooCommerce\Services\IntegrationFeatures;
use ShipBG\WooCommerce\Services\OrderShipmentService;
use ShipBG\WooCommerce\Services\PickupPointService;
use ShipBG\WooCommerce\API\Client;

/**
 * Order Shipments Endpoint class
 *
 * Handles order shipment operations.
 *
 * @since 1.0.0
 */
class OrderShipmentsEndpoint extends RestController {

	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected $rest_base = 'orders';

	/**
	 * Order shipment service instance.
	 *
	 * @var OrderShipmentService
	 */
	private $order_shipment_service;

	/**
	 * Constructor.
	 *
	 * @param OrderShipmentService $order_shipment_service Order shipment service instance.
	 */
	public function __construct( OrderShipmentService $order_shipment_service ) {
		$this->order_shipment_service = $order_shipment_service;
	}

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<order_id>\d+)/shipment-context',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_shipment_context' ),
					'permission_callback' => array( $this, 'check_admin_permission' ),
					'args'                => array(
						'order_id' => array(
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
			'/' . $this->rest_base . '/(?P<order_id>\d+)/shipment',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_carrier_adjustment' ),
					'permission_callback' => array( $this, 'check_admin_permission' ),
					'args'                => array(
						'order_id' => array(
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
			'/' . $this->rest_base . '/(?P<order_id>\d+)/shipments/recalculate',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'recalculate_shipping' ),
					'permission_callback' => array( $this, 'check_admin_permission' ),
					'args'                => array(
						'order_id'  => array(
							'required'          => true,
							'type'              => 'integer',
							'sanitize_callback' => array( $this, 'sanitize_integer' ),
						),
						'form_data' => array(
							'required' => false,
							'type'     => 'object',
							'default'  => array(),
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<order_id>\d+)/shipments/apply-rate',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'apply_recalculated_rate' ),
					'permission_callback' => array( $this, 'check_admin_permission' ),
					'args'                => array(
						'order_id'         => array(
							'required'          => true,
							'type'              => 'integer',
							'sanitize_callback' => array( $this, 'sanitize_integer' ),
						),
						'financial_action' => array(
							'required'          => false,
							'type'              => 'string',
							'default'           => 'update_total',
							'sanitize_callback' => array( $this, 'sanitize_string' ),
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<order_id>\d+)/shipments',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_shipment' ),
					'permission_callback' => array( $this, 'check_admin_permission' ),
					'args'                => array(
						'order_id'  => array(
							'required'          => true,
							'type'              => 'integer',
							'sanitize_callback' => array( $this, 'sanitize_integer' ),
						),
						'form_data' => array(
							'required' => false,
							'type'     => 'object',
							'default'  => array(),
						),
					),
				),
			)
		);

		// Order-scoped and shipment-id-free on purpose: the shipment to cancel
		// is whichever one the order currently points at, so a client can never
		// cancel one shipment while clearing another order's lifecycle meta.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<order_id>\d+)/shipments/cancel',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'cancel_shipment' ),
					'permission_callback' => array( $this, 'check_admin_permission' ),
					'args'                => array(
						'order_id' => array(
							'required'          => true,
							'type'              => 'integer',
							'sanitize_callback' => array( $this, 'sanitize_integer' ),
						),
					),
				),
			)
		);
	}

	/**
	 * Get the carrier adjustment block of the order's shipment.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_carrier_adjustment( \WP_REST_Request $request ) {
		try {
			$block = $this->order_shipment_service->get_carrier_adjustment( (int) $request->get_param( 'order_id' ) );
		} catch ( \Throwable $e ) {
			return $this->error_response( 'shipbg_carrier_adjustment_unavailable', $e->getMessage(), 502 );
		}

		return new \WP_REST_Response( array( 'carrier_adjustment' => $block ), 200 );
	}

	/**
	 * Get shipment context for an order.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_shipment_context( \WP_REST_Request $request ) {
		$order_id = $request->get_param( 'order_id' );
		$data     = $this->order_shipment_service->get_order_sync_data( $order_id );

		if ( null === $data ) {
			return $this->error_response( 'order_not_found', __( 'Order not found.', 'shipbg-for-woocommerce' ), 404 );
		}

		return $this->success_response( $data );
	}

	/**
	 * Recalculate shipping for an order.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function recalculate_shipping( \WP_REST_Request $request ) {
		$order_id  = $request->get_param( 'order_id' );
		$form_data = $request->get_param( 'form_data' ) ? $request->get_param( 'form_data' ) : array();

		$order = wc_get_order( $order_id );
		if ( $order ) {
			$form_data = \ShipBG\WooCommerce\Services\CarrierOptionDefaults::restore_form_data( $order, $form_data );
		}
		$cod_error = $this->get_manual_cod_amount_error( $form_data, $order );
		if ( null !== $cod_error ) {
			return $cod_error;
		}

		$result = $this->order_shipment_service->recalculate_shipping( $order_id, $form_data );

		return new \WP_REST_Response( $result, $result['success'] ? 200 : 400 );
	}

	/**
	 * Apply a recalculated shipping rate.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return \WP_REST_Response
	 */
	public function apply_recalculated_rate( \WP_REST_Request $request ) {
		$order_id         = $request->get_param( 'order_id' );
		$financial_action = $request->get_param( 'financial_action' );

		$result = $this->order_shipment_service->apply_recalculated_rate( $order_id, $financial_action );

		return new \WP_REST_Response( $result, $result['success'] ? 200 : 400 );
	}

	/**
	 * Create a shipment for an order.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_shipment( \WP_REST_Request $request ) {
		$order_id  = $request->get_param( 'order_id' );
		$form_data = $request->get_param( 'form_data' ) ? $request->get_param( 'form_data' ) : array();

		$order = wc_get_order( $order_id );
		if ( $order ) {
			$form_data = \ShipBG\WooCommerce\Services\CarrierOptionDefaults::restore_form_data( $order, $form_data );
		}
		$cod_error = $this->get_manual_cod_amount_error( $form_data, $order );
		if ( null !== $cod_error ) {
			return $cod_error;
		}

		if ( $order ) {
			$service_type = (string) $order->get_meta( '_shipbg_service_type', true );
			$is_fallback  = 'yes' === (string) $order->get_meta( '_shipbg_pickup_fallback', true );

			// Effective office id = the one the merchant just picked in this
			// submission (form_data.root.pickup_point_id), falling back to what's
			// already saved on the order. Reading the form first means a freshly
			// picked office resolves the order WITHOUT needing a separate save —
			// the service persists it to meta right after this guard.
			$form_office_id = '';
			if ( is_array( $form_data ) && isset( $form_data['root'] ) && is_array( $form_data['root'] ) && isset( $form_data['root']['pickup_point_id'] ) ) {
				$form_office_id = trim( (string) $form_data['root']['pickup_point_id'] );
			}
			$effective_office_id = '' !== $form_office_id ? $form_office_id : trim( (string) $order->get_meta( '_shipbg_pickup_point_id', true ) );

			if ( 'door_to_office' === $service_type && $is_fallback && '' === $effective_office_id ) {
				return $this->error_response(
					'shipbg_office_unresolved',
					__( 'This order has an unresolved fallback pickup office. Select a real carrier office on the order before creating the shipment.', 'shipbg-for-woocommerce' ),
					422
				);
			}
		}

		// The orders-list row has no metabox form behind it; recording every
		// call as 'metabox' stopped being true once the row could create.
		$source = 'order_list' === $request->get_param( 'source' ) ? 'order_list' : 'metabox';

		$result = $this->order_shipment_service->create_shipment( $order_id, $form_data, $source );

		return new \WP_REST_Response( $result, $result['success'] ? 200 : 400 );
	}

	/**
	 * Validate an optional client-supplied COD amount.
	 *
	 * @param array<string, mixed> $form_data Metabox form data.
	 * @param \WC_Order|false      $order     WooCommerce order, when found.
	 * @return \WP_Error|null
	 */
	private function get_manual_cod_amount_error( array $form_data, $order ): ?\WP_Error {
		$options = $form_data['options'] ?? null;
		if ( ! is_array( $options ) || ! array_key_exists( 'cod_amount', $options ) ) {
			return null;
		}

		$cod_amount = $options['cod_amount'];
		if ( '' === $cod_amount || null === $cod_amount ) {
			return null;
		}

		if ( null === Money::try_parse_positive_decimal( $cod_amount ) ) {
			return $this->error_response(
				'shipbg_invalid_cod_amount',
				__( 'Cash on delivery amount must be a positive number with no more than two decimal places.', 'shipbg-for-woocommerce' ),
				422
			);
		}

		if ( ! $order || ! apply_filters( 'shipbg_is_cod_order', 'cod' === $order->get_payment_method(), $order ) ) {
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

		return $feature_status ? null : $this->error_response(
			'shipbg_feature_disabled',
			__( 'Editable cash on delivery amounts are not enabled for this integration.', 'shipbg-for-woocommerce' ),
			403
		);
	}

	/**
	 * Cancel a shipment.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return \WP_REST_Response
	 */
	public function cancel_shipment( \WP_REST_Request $request ) {
		$order_id = $request->get_param( 'order_id' );

		$result = $this->order_shipment_service->cancel_shipment( $order_id );

		return new \WP_REST_Response( $result, $result['success'] ? 200 : 400 );
	}
}
