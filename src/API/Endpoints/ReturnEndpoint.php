<?php
/**
 * ReturnEndpoint file.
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
use ShipBG\WooCommerce\Core\Plugin;
use ShipBG\WooCommerce\Services\AuthService;
use ShipBG\WooCommerce\Services\ReturnService;
use ShipBG\WooCommerce\Services\ShipmentService;

/**
 * Creates a return shipment for an existing ShipBG shipment.
 */
class ReturnEndpoint extends RestController {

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
			'/' . $this->rest_base . '/(?P<id>[\w-]+)/return',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_return' ),
					'permission_callback' => $this->operation_permission( 'create_return' ),
					'args'                => array(
						'id'     => array(
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'reason' => array(
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_textarea_field',
						),
						'notes'  => array(
							'required'          => false,
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_textarea_field',
						),
					),
				),
			)
		);
	}

	/**
	 * Handle return creation request.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_return( $request ) {
		$shipment_id = $this->sanitize_string( $request->get_param( 'id' ) );
		$reason      = (string) $request->get_param( 'reason' );
		$notes       = (string) $request->get_param( 'notes' );

		if ( '' === trim( $reason ) ) {
			return $this->error_response( 'shipbg_missing_reason', __( 'Return reason is required.', 'shipbg-for-woocommerce' ), 400 );
		}

		$auth  = new AuthService();
		$token = $auth->get_token();

		if ( empty( $token ) ) {
			return $this->error_response( 'shipbg_not_connected', __( 'ShipBG API is not connected.', 'shipbg-for-woocommerce' ), 503 );
		}

		try {
			$client         = new Client( Plugin::get_api_url(), $token );
			$return_service = new ReturnService( $client );

			$order = $this->find_order_by_shipment_id( $shipment_id );

			if ( $order instanceof \WC_Order ) {
				$return_data = $return_service->create_return_from_order( $order, $reason, $notes );
			} else {
				$return_data = $return_service->create_return( $shipment_id, $reason, $notes );
			}

			return $this->success_response( $return_data );
		} catch ( ApiException $exception ) {
			return $this->problem_response( $exception );
		} catch ( \InvalidArgumentException $exception ) {
			return $this->error_response( 'shipbg_invalid_argument', $exception->getMessage(), 400 );
		}
	}

	/**
	 * Locate the WC order that owns the given ShipBG shipment UUID.
	 *
	 * @param string $shipment_id ShipBG shipment UUID.
	 * @return \WC_Order|null
	 */
	private function find_order_by_shipment_id( string $shipment_id ) {
		$orders = wc_get_orders(
			array(
				'limit'      => 1,
				'meta_key'   => ShipmentService::META_SHIPMENT_ID,
				'meta_value' => $shipment_id,
				'return'     => 'objects',
			)
		);

		if ( empty( $orders ) ) {
			return null;
		}

		$order = reset( $orders );

		return $order instanceof \WC_Order ? $order : null;
	}
}
