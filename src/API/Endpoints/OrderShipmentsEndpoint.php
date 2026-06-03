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

		register_rest_route(
			$this->namespace,
			'/shipments/(?P<shipment_id>[\w-]+)/cancel',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'cancel_shipment' ),
					'permission_callback' => array( $this, 'check_admin_permission' ),
					'args'                => array(
						'shipment_id' => array(
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => array( $this, 'sanitize_string' ),
						),
						'order_id'    => array(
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
	 * @return \WP_REST_Response
	 */
	public function recalculate_shipping( \WP_REST_Request $request ) {
		$order_id  = $request->get_param( 'order_id' );
		$form_data = $request->get_param( 'form_data' ) ? $request->get_param( 'form_data' ) : array();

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
	 * @return \WP_REST_Response
	 */
	public function create_shipment( \WP_REST_Request $request ) {
		$order_id  = $request->get_param( 'order_id' );
		$form_data = $request->get_param( 'form_data' ) ? $request->get_param( 'form_data' ) : array();

		$result = $this->order_shipment_service->create_shipment( $order_id, $form_data );

		return new \WP_REST_Response( $result, $result['success'] ? 200 : 400 );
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
