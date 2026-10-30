<?php
/**
 * OrderAddressEndpoint file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

declare(strict_types=1);

namespace ShipBG\WooCommerce\API\Endpoints;

defined( 'ABSPATH' ) || exit;

use ShipBG\WooCommerce\API\Client;
use ShipBG\WooCommerce\API\Exceptions\ApiException;
use ShipBG\WooCommerce\API\RestController;
use ShipBG\WooCommerce\Services\AuthService;
use ShipBG\WooCommerce\Services\OrderAddressService;

/**
 * Order Address Endpoint class.
 *
 * Provides REST routes under shipbg/v1:
 *   PUT  orders/{order_id}/address              — write corrected address back to
 *                                                 the native WC order via
 *                                                 OrderAddressService.
 *   POST orders/{order_id}/validate-address     — proxy address validation to the
 *                                                 ShipBG backend carrier endpoint
 *                                                 and return the inner preview
 *                                                 object to the browser.
 *   GET  orders/{order_id}/econt-nomenclature   — proxy Econt nomenclature search
 *                                                 (cities / streets / quarters) to
 *                                                 the ShipBG backend and return the
 *                                                 items list to the browser.
 *
 * @since 1.0.0
 */
final class OrderAddressEndpoint extends RestController {

	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected $rest_base = 'orders';

	/**
	 * Order address service instance.
	 *
	 * @var OrderAddressService
	 */
	private OrderAddressService $address_service;

	/**
	 * Constructor.
	 *
	 * @param OrderAddressService $address_service Address service instance.
	 */
	public function __construct( OrderAddressService $address_service ) {
		$this->address_service = $address_service;
	}

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<order_id>\d+)/validate-address',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'validate_address' ),
					'permission_callback' => $this->operation_permission( 'create_shipment' ),
					'args'                => array(
						'order_id'  => array(
							'required'          => true,
							'type'              => 'integer',
							'sanitize_callback' => array( $this, 'sanitize_integer' ),
						),
						'address_1' => array(
							'required'          => false,
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => array( $this, 'sanitize_string' ),
						),
						'address_2' => array(
							'required'          => false,
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => array( $this, 'sanitize_string' ),
						),
						'city'      => array(
							'required'          => false,
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => array( $this, 'sanitize_string' ),
						),
						'postcode'  => array(
							'required'          => false,
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => array( $this, 'sanitize_string' ),
						),
						'country'   => array(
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
			'/' . $this->rest_base . '/(?P<order_id>\d+)/address',
			array(
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_address' ),
					'permission_callback' => $this->operation_permission( 'create_shipment' ),
					'args'                => array(
						'order_id'  => array(
							'required'          => true,
							'type'              => 'integer',
							'sanitize_callback' => array( $this, 'sanitize_integer' ),
						),
						'address_1' => array(
							'required'          => false,
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => array( $this, 'sanitize_string' ),
						),
						'address_2' => array(
							'required'          => false,
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => array( $this, 'sanitize_string' ),
						),
						'city'      => array(
							'required'          => false,
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => array( $this, 'sanitize_string' ),
						),
						'postcode'  => array(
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
			'/' . $this->rest_base . '/(?P<order_id>\d+)/econt-nomenclature',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'list_econt_nomenclature' ),
					'permission_callback' => $this->operation_permission( 'create_shipment' ),
				),
			)
		);
	}

	/**
	 * Validate an address against the Econt carrier backend.
	 *
	 * Translates the modal field names (address_1 / address_2) to the backend
	 * wire names (address_line1 / address_line2) and proxies the call to
	 * POST /api/v1/carriers/econt/address:validate.
	 *
	 * Client::post() already unwraps the outer {"data":{...}} envelope via
	 * parse_success_response(), so the result received here is the inner
	 * {status, parsed, message} object that the JS modal expects.
	 *
	 * The success return intentionally uses a flat WP_REST_Response (not
	 * success_response()) so that the metabox JS can read res.status and
	 * res.parsed directly without an extra envelope level.
	 *
	 * @param  \WP_REST_Request $request Full details about the request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function validate_address( \WP_REST_Request $request ) {
		$auth  = new AuthService();
		$token = $auth->get_token();

		if ( '' === $token ) {
			return $this->error_response(
				'shipbg_not_connected',
				__( 'ShipBG is not connected. Please connect your account first.', 'shipbg-for-woocommerce' ),
				503
			);
		}

		$client = new Client( \ShipBG\WooCommerce\Core\Plugin::get_api_url(), $token );

		$payload = array(
			'address_line1' => (string) $request->get_param( 'address_1' ),
			'address_line2' => (string) $request->get_param( 'address_2' ),
			'city'          => (string) $request->get_param( 'city' ),
			'postcode'      => (string) $request->get_param( 'postcode' ),
			'country'       => (string) $request->get_param( 'country' ),
		);

		try {
			// Client::post() unwraps the {"data":{...}} envelope; $preview is the
			// inner {status, parsed, message} object.
			$preview = $client->post( 'carriers/econt/address:validate', $payload );

			return new \WP_REST_Response( $preview, 200 );
		} catch ( ApiException $e ) {
			return $this->problem_response( $e );
		}
	}

	/**
	 * Update the native WooCommerce order delivery address.
	 *
	 * Delegates to OrderAddressService::write_delivery_address() which targets
	 * whichever address source (shipping or billing) is currently in use.
	 *
	 * @param  \WP_REST_Request $request Full details about the request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_address( \WP_REST_Request $request ) {
		$order = wc_get_order( (int) $request->get_param( 'order_id' ) );

		if ( ! $order ) {
			return $this->error_response(
				'shipbg_order_not_found',
				__( 'Order not found.', 'shipbg-for-woocommerce' ),
				404
			);
		}

		$this->address_service->write_delivery_address(
			$order,
			array(
				'address_1' => (string) $request->get_param( 'address_1' ),
				'address_2' => (string) $request->get_param( 'address_2' ),
				'city'      => (string) $request->get_param( 'city' ),
				'postcode'  => (string) $request->get_param( 'postcode' ),
			)
		);

		return $this->success_response();
	}

	/**
	 * Proxy Econt nomenclature search to the ShipBG backend.
	 *
	 * Forwards the type / city_id / q query parameters to the backend
	 * GET /api/v1/carriers/econt/nomenclature endpoint and returns the
	 * unwrapped items list to the browser.
	 *
	 * Client::get() already unwraps the outer {"data":{...}} envelope via
	 * parse_success_response(), so the result received here is the inner
	 * {items:[...]} object.
	 *
	 * @param  \WP_REST_Request $request Full details about the request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function list_econt_nomenclature( \WP_REST_Request $request ) {
		$client = new Client( \ShipBG\WooCommerce\Core\Plugin::get_api_url(), ( new AuthService() )->get_token() );

		$params  = array(
			'type' => sanitize_text_field( (string) $request->get_param( 'type' ) ),
			'q'    => sanitize_text_field( (string) $request->get_param( 'q' ) ),
		);
		$city_id = $request->get_param( 'city_id' );
		if ( null !== $city_id && '' !== $city_id ) {
			$params['city_id'] = absint( $city_id );
		}

		try {
			$result = $client->get( 'carriers/econt/nomenclature', $params );
		} catch ( ApiException $e ) {
			return $this->problem_response( $e );
		}

		$items = ( is_array( $result ) && isset( $result['items'] ) && is_array( $result['items'] ) ) ? $result['items'] : array();

		return $this->success_response( array( 'items' => $items ) );
	}
}
