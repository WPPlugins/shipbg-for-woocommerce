<?php
/**
 * TrackingEndpoint file.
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
use ShipBG\WooCommerce\Services\AuthService;
use ShipBG\WooCommerce\Services\TrackingService;

defined( 'ABSPATH' ) || exit;

/**
 * Tracking Endpoint class
 *
 * GET /wp-json/shipbg/v1/tracking/{code}
 *
 * Retrieves tracking events from the ShipBG API.
 * Requires WooCommerce admin permissions.
 *
 * @since 1.0.0
 */
class TrackingEndpoint extends RestController {

	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected $rest_base = 'tracking';

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<code>[\w-]+)',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'check_admin_permission' ),
					'args'                => array(
						'code'    => array(
							'required'          => true,
							'type'              => 'string',
							'description'       => __( 'Tracking code.', 'shipbg-for-woocommerce' ),
							'sanitize_callback' => 'sanitize_text_field',
							'validate_callback' => function ( $value ) {
								if ( empty( trim( $value ) ) ) {
									return new \WP_Error(
										'shipbg_invalid_tracking_code',
										__( 'Tracking code cannot be empty.', 'shipbg-for-woocommerce' )
									);
								}
								return true;
							},
						),
						'refresh' => array(
							'required'          => false,
							'type'              => 'boolean',
							'default'           => false,
							'description'       => __( 'When true, live-poll the carrier before returning events.', 'shipbg-for-woocommerce' ),
							'sanitize_callback' => 'rest_sanitize_boolean',
						),
					),
				),
			)
		);
	}

	/**
	 * Handle tracking request.
	 *
	 * Retrieves tracking events for the specified tracking code.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 *
	 * @return \WP_REST_Response|\WP_Error Response object on success, WP_Error on failure.
	 */
	public function get_item( $request ) {
		// The `code` URL parameter is kept for plugin UX byte-compatibility,
		// but is now treated as the ShipBG shipment ID (the backend re-keyed
		// tracking lookups from tracking_code → shipment_id).
		$shipment_id = $this->sanitize_string( $request->get_param( 'code' ) );

		try {
			$auth  = new AuthService();
			$token = $auth->get_token();

			if ( empty( $token ) ) {
				return $this->error_response(
					'shipbg_not_connected',
					__( 'ShipBG API is not connected.', 'shipbg-for-woocommerce' ),
					503
				);
			}

			$client           = new Client( \ShipBG\WooCommerce\Core\Plugin::get_api_url(), $token );
			$tracking_service = new TrackingService( $client );

			// Two modes on one endpoint:
			// - default (page load): read already-stored events (cheap, no
			// carrier hit) so the timeline shows on first view without a click.
			// - ?refresh=1 (button): live-poll the carrier for fresh status.
			$do_refresh = (bool) $request->get_param( 'refresh' );
			$events     = $do_refresh
				? $tracking_service->refresh_events( $shipment_id )
				: $tracking_service->get_events( $shipment_id );

			$tracking = array(
				'tracking_code' => $shipment_id,
				'events'        => $events,
			);

			/**
			 * Filters the tracking response from the API.
			 *
			 * @since 1.0.0
			 *
			 * @param array            $tracking    Tracking data.
			 * @param string           $shipment_id The ShipBG shipment UUID.
			 * @param \WP_REST_Request $request     The REST request object.
			 */
			$tracking = apply_filters( 'shipbg_tracking_response', $tracking, $shipment_id, $request );

			return $this->success_response( $tracking );
		} catch ( ApiException $e ) {
			return $this->handle_api_exception( $e );
		}
	}
}
