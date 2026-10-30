<?php
/**
 * DisconnectEndpoint file.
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
use ShipBG\WooCommerce\Services\IntegrationFeatures;

defined( 'ABSPATH' ) || exit;

/**
 * Disconnect Endpoint class
 *
 * POST /wp-json/shipbg/v1/disconnect
 *
 * Revokes the current API token and clears all stored credentials.
 * Requires WooCommerce admin permissions.
 *
 * @since 1.0.0
 */
class DisconnectEndpoint extends RestController {

	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected $rest_base = 'disconnect';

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
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => array( $this, 'check_admin_permission' ),
				),
			)
		);
	}

	/**
	 * Handle disconnect request.
	 *
	 * Revokes the API token and clears all stored credentials.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 *
	 * @return \WP_REST_Response Response object.
	 */
	public function create_item( $request ) {
		/**
		 * Fires before ShipBG API disconnection.
		 *
		 * @since 1.0.0
		 */
		do_action( 'shipbg_before_disconnect' );

		$auth = new AuthService();
		$auth->disconnect();

		// Also clear legacy API key and webhook secret.
		delete_option( 'shipbg_api_key' );
		delete_option( 'shipbg_webhook_secret' );
		delete_transient( 'shipbg_api_health' );
		delete_transient( 'shipbg_feature_' . IntegrationFeatures::ORDER_BATCHES );

		/**
		 * Fires after ShipBG API disconnection.
		 *
		 * @since 1.0.0
		 */
		do_action( 'shipbg_after_disconnect' );

		return $this->success_response(
			array(
				'message' => __( 'Successfully disconnected from ShipBG.', 'shipbg-for-woocommerce' ),
			)
		);
	}
}
