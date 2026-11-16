<?php
/**
 * HealthEndpoint file.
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

defined( 'ABSPATH' ) || exit;

/**
 * Health Endpoint class
 *
 * GET /wp-json/shipbg/v1/health
 *
 * Returns plugin version, API connection status, and WooCommerce info.
 * Requires WooCommerce admin permissions.
 *
 * @since 1.0.0
 */
class HealthEndpoint extends RestController {

	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected $rest_base = 'health';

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
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => $this->operation_permission( 'manage_settings' ),
				),
			)
		);
	}

	/**
	 * Handle health check request.
	 *
	 * Returns plugin version, WooCommerce version, and API connection status.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 *
	 * @return \WP_REST_Response Response object.
	 */
	public function get_items( $request ) {
		$auth_service = new AuthService();
		$is_connected = $auth_service->is_connected();

		$health_data = array(
			'plugin_version'      => defined( 'SHIPBG_VERSION' ) ? SHIPBG_VERSION : 'unknown',
			'woocommerce_active'  => class_exists( 'WooCommerce' ),
			'woocommerce_version' => defined( 'WC_VERSION' ) ? WC_VERSION : 'unknown',
			'api_connected'       => $is_connected,
			'php_version'         => PHP_VERSION,
			'wordpress_version'   => get_bloginfo( 'version' ),
		);

		/**
		 * Filters the health check response data.
		 *
		 * @since 1.0.0
		 *
		 * @param array $health_data Health check data.
		 */
		$health_data = apply_filters( 'shipbg_health_data', $health_data );

		return $this->success_response( $health_data );
	}
}
