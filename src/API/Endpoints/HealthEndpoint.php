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
 * Can also test connectivity to a specific API URL without authentication.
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
					'args'                => array(
						'api_url' => array(
							'required'          => false,
							'type'              => 'string',
							'description'       => __( 'API URL to test connectivity.', 'shipbg-for-woocommerce' ),
							'sanitize_callback' => 'esc_url_raw',
						),
					),
				),
			)
		);
	}

	/**
	 * Handle health check request.
	 *
	 * Returns plugin version, WooCommerce version, and API connection status.
	 * If api_url is provided, tests connectivity to that URL without authentication.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 *
	 * @return \WP_REST_Response Response object.
	 */
	public function get_items( $request ) {
		$test_url = $request->get_param( 'api_url' );

		// If api_url provided, test connectivity to that specific URL.
		if ( ! empty( $test_url ) ) {
			return $this->test_api_connectivity( $test_url );
		}

		// Default: return general health info.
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

	/**
	 * Test connectivity to a specific API URL.
	 *
	 * Makes a GET request to the API health endpoint to verify reachability.
	 *
	 * @param string $api_url The API URL to test.
	 * @return \WP_REST_Response
	 */
	private function test_api_connectivity( string $api_url ): \WP_REST_Response {
		$url = rtrim( $api_url, '/' ) . '/health';

		$response = wp_remote_get(
			$url,
			array(
				'timeout' => 10,
				'headers' => array(
					'Accept' => 'application/json',
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $this->success_response(
				array(
					'reachable' => false,
					'message'   => $response->get_error_message(),
				)
			);
		}

		$status_code = wp_remote_retrieve_response_code( $response );
		$body        = wp_remote_retrieve_body( $response );

		// Any 2xx response means the API is reachable and healthy.
		$reachable = $status_code >= 200 && $status_code < 400;

		if ( ! $reachable ) {
			return $this->success_response(
				array(
					'reachable' => false,
					'message'   => sprintf(
						/* translators: %d: HTTP status code */
						__( 'Server returned HTTP %d', 'shipbg-for-woocommerce' ),
						$status_code
					),
				)
			);
		}

		// Try to parse JSON to verify it's a valid API response.
		$json   = json_decode( $body, true );
		$is_api = null !== $json || json_last_error() === JSON_ERROR_NONE;

		return $this->success_response(
			array(
				'reachable' => true,
				'is_api'    => $is_api,
				'status'    => $status_code,
				'message'   => __( 'API is reachable and healthy.', 'shipbg-for-woocommerce' ),
			)
		);
	}
}
