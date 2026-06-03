<?php
/**
 * CancelEndpoint file.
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
use ShipBG\WooCommerce\Admin\SenderSettings;
use ShipBG\WooCommerce\Core\Plugin;
use ShipBG\WooCommerce\Services\AuthService;
use ShipBG\WooCommerce\Services\ShipmentService;

/**
 * Cancels a shipment via the ShipBG API.
 */
class CancelEndpoint extends RestController {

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
			'/' . $this->rest_base . '/(?P<id>[\w-]+)/cancel',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'cancel_shipment' ),
					'permission_callback' => array( $this, 'check_admin_permission' ),
					'args'                => array(
						'id'       => array(
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'order_id' => array(
							'required'          => false,
							'type'              => 'integer',
							'sanitize_callback' => 'absint',
						),
						'reason'   => array(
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
	 * Handle shipment cancellation request.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 * @throws ApiException Re-thrown when the carrier rejects the cancellation for a reason other than already cancelled.
	 */
	public function cancel_shipment( $request ) {
		$shipment_id = $this->sanitize_string( $request->get_param( 'id' ) );
		$params      = array( 'shipment_id' => $shipment_id );

		$reason = $request->get_param( 'reason' );
		if ( ! empty( $reason ) ) {
			$params['reason'] = sanitize_textarea_field( $reason );
		}

		try {
			do_action( 'shipbg_before_cancel_shipment', $shipment_id, $params );

			$auth  = new AuthService();
			$token = $auth->get_token();

			if ( empty( $token ) ) {
				return $this->error_response( 'shipbg_not_connected', __( 'ShipBG API is not connected.', 'shipbg-for-woocommerce' ), 503 );
			}

			$client          = new Client( Plugin::get_api_url(), $token );
			$sender_settings = new SenderSettings();
			$shipment_svc    = new ShipmentService( $client, $sender_settings );

			try {
				$result = $shipment_svc->cancel( $shipment_id );
			} catch ( ApiException $exception ) {
				if ( false !== strpos( strtolower( $exception->getMessage() ), 'cannot be cancelled' ) ) {
					$result = array( 'already_cancelled' => true );
				} else {
					throw $exception;
				}
			}

			do_action( 'shipbg_after_cancel_shipment', $shipment_id, $result );

			$order_id = $request->get_param( 'order_id' );
			if ( $order_id ) {
				$order = wc_get_order( (int) $order_id );
				if ( $order && method_exists( $order, 'delete_meta_data' ) ) {
					// Cancelling the shipment must return the order to its
					// pre-shipment state: drop every meta key written by the
					// shipment-creation lifecycle so a fresh shipment can be
					// created cleanly. Customer-checkout meta (pickup_point_id,
					// carrier_account_id, etc.) stays — those reflect the
					// customer's selection, not the cancelled shipment.
					foreach ( array(
						'_shipbg_shipment_id',
						'_shipbg_tracking_code',
						'_shipbg_carrier_shipment_id',
						'_shipbg_label_url',
						'_shipbg_status',
						'_shipbg_rate_amount',
						'_shipbg_rate_currency',
						'_shipbg_tracking_events',
						'_shipbg_tracking_status',
						'_shipbg_rate_snapshot',
						'_shipbg_metabox_settings',
					) as $key ) {
						$order->delete_meta_data( $key );
					}
					$order->save();
				}
			}
			return $this->success_response( array( 'message' => __( 'Shipment cancelled successfully.', 'shipbg-for-woocommerce' ) ) );
		} catch ( ApiException $exception ) {
			return $this->handle_api_exception( $exception );
		}
	}
}
