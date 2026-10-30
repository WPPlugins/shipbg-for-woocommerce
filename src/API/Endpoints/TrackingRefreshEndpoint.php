<?php
/**
 * TrackingRefreshEndpoint file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\API\Endpoints;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use ShipBG\WooCommerce\API\RestController;
use ShipBG\WooCommerce\API\Client;
use ShipBG\WooCommerce\API\Exceptions\ApiException;
use ShipBG\WooCommerce\Frontend\TrackingDisplay;
use ShipBG\WooCommerce\Services\AuthService;
use ShipBG\WooCommerce\Services\TrackingService;

/**
 * REST endpoint for refreshing order tracking information on demand.
 *
 * @since 1.0.0
 */
class TrackingRefreshEndpoint extends RestController {

	/**
	 * REST base path for this endpoint.
	 *
	 * @var string
	 */
	protected $rest_base = 'tracking/refresh';

	/**
	 * Register the REST routes exposed by this endpoint.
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
					'callback'            => array( $this, 'refresh_tracking' ),
					'permission_callback' => array( $this, 'check_public_permission' ),
					'args'                => array(
						'order_id'  => array(
							'required'          => true,
							'type'              => 'integer',
							'sanitize_callback' => 'absint',
						),
						'order_key' => array(
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
			)
		);
	}

	/**
	 * Refresh tracking information for a given order.
	 *
	 * @param \WP_REST_Request $request Incoming REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function refresh_tracking( $request ) {
		$order_id  = $request->get_param( 'order_id' );
		$order_key = $request->get_param( 'order_key' );

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return $this->error_response(
				'shipbg_order_not_found',
				__( 'Order not found.', 'shipbg-for-woocommerce' ),
				404
			);
		}

		if ( ! current_user_can( 'view_order', $order_id ) ) {
			if ( ! $order_key || $order->get_order_key() !== $order_key ) {
				return $this->error_response(
					'shipbg_permission_denied',
					__( 'Permission denied.', 'shipbg-for-woocommerce' ),
					403
				);
			}
		}

		$shipment_id = $order->get_meta( '_shipbg_shipment_id' );
		if ( ! $shipment_id ) {
			return $this->error_response(
				'shipbg_no_tracking_code',
				__( 'No tracking code found.', 'shipbg-for-woocommerce' ),
				404
			);
		}

		try {
			$auth    = new AuthService();
			$token   = $auth->get_token();
			$client  = new Client( \ShipBG\WooCommerce\Core\Plugin::get_api_url(), $token );
			$service = new TrackingService( $client );

			// Persist the projection alongside rendering, so the admin order
			// list reflects the refreshed status even on stores where webhook
			// delivery is not configured (local or HTTP-only site URLs).
			$service->project_latest_from_events( $order, $service->get_events( $shipment_id ), 'refresh' );

			$display = new TrackingDisplay( $service );
			ob_start();
			$display->render_tracking_timeline( $order );
			$html = ob_get_clean();

			return $this->success_response( array( 'html' => $html ) );
		} catch ( ApiException $e ) {
			return $this->problem_response( $e );
		} catch ( \Exception $e ) {
			return $this->error_response(
				'shipbg_tracking_error',
				$e->getMessage(),
				500
			);
		}
	}
}
