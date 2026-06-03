<?php
/**
 * ShippingZoneEndpoint file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\API\Endpoints;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use ShipBG\WooCommerce\API\RestController;
use ShipBG\WooCommerce\Admin\ShippingZoneSetup;

/**
 * REST endpoint for one-click ShipBG shipping zone setup and prompt dismissal.
 *
 * @since 1.0.0
 */
class ShippingZoneEndpoint extends RestController {

	/**
	 * REST base path for this endpoint.
	 *
	 * @var string
	 */
	protected $rest_base = 'shipping-zone';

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
					'callback'            => array( $this, 'setup_zone' ),
					'permission_callback' => array( $this, 'check_admin_permission' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/dismiss',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'dismiss' ),
					'permission_callback' => array( $this, 'check_admin_permission' ),
				),
			)
		);
	}

	/**
	 * Create or extend the default WooCommerce shipping zone with ShipBG methods.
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
	 * Dismiss the shipping zone setup prompt.
	 *
	 * @return \WP_REST_Response
	 */
	public function dismiss() {
		delete_option( ShippingZoneSetup::OPTION_SHOW_PROMPT );
		update_option( ShippingZoneSetup::OPTION_SETUP_DONE, 'yes' );

		return $this->success_response(
			array( 'message' => __( 'Dismissed.', 'shipbg-for-woocommerce' ) )
		);
	}
}
