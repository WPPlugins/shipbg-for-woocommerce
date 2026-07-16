<?php
/**
 * ConnectStartEndpoint file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\API\Endpoints;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


use ShipBG\WooCommerce\API\RestController;
use ShipBG\WooCommerce\Services\ConnectStateStore;

defined( 'ABSPATH' ) || exit;

/**
 * Connect Start Endpoint class
 *
 * POST /wp-json/shipbg/v1/connect/start
 *
 * Generates a CSRF state token, stores it durably for five minutes,
 * and returns the full authorize URL for the plugin to open as a popup.
 *
 * @since 1.1.0
 */
class ConnectStartEndpoint extends RestController {

	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected $rest_base = 'connect/start';

	/**
	 * Register routes.
	 */
	public function register_routes(): void {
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
	 * Handle the connect/start request.
	 *
	 * Generates a cryptographically random state token, stores it in a
	 * non-autoloaded option, and returns the authorize URL for the frontend to open.
	 *
	 * @param  \WP_REST_Request $request  Full details about the request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_item( $request ) {
		$backend_url = $this->get_backend_url();

		if ( empty( $backend_url ) ) {
			return $this->error_response(
				'shipbg_no_backend_url',
				__( 'ShipBG API URL is not configured.', 'shipbg-for-woocommerce' ),
				400
			);
		}

		// Store the initiating user ID in a durable, non-autoloaded option. The OAuth callback
		// is a top-level GET navigation back from the backend and cannot carry
		// a WP REST nonce, so cookie-based auth in `rest_cookie_check_errors`
		// would strip the user. Binding the capability to this unguessable
		// state token (already CSRF-validated) lets the callback authenticate
		// as the same user who started the flow.
		$state_store = new ConnectStateStore();
		$state       = $state_store->create( get_current_user_id() );

		if ( false === $state ) {
			return $this->error_response(
				'shipbg_connect_state_storage_failed',
				__( 'Unable to prepare a secure connection. Please contact ShipBG support.', 'shipbg-for-woocommerce' ),
				500
			);
		}

		// Build the callback URL (the WP REST endpoint that receives code + state).
		$redirect_uri = rest_url( $this->namespace . '/connect/callback' );

		// Build the authorize URL.
		$authorize_url = add_query_arg(
			array(
				'redirect_uri' => $redirect_uri,
				'state'        => $state,
				'site_url'     => home_url(),
			),
			rtrim( $backend_url, '/' ) . '/connect/authorize'
		);

		return $this->success_response(
			array(
				'authorize_url' => $authorize_url,
				'state'         => $state,
			)
		);
	}

	/**
	 * Get the configured backend (ShipBG API) base URL, stripping /api/v1 suffix.
	 *
	 * The stored option is the full API URL (e.g. https://shipbg.com/api/v1).
	 * The connect authorize route lives at the root (https://shipbg.com/connect/authorize),
	 * so we strip the /api/v1 path.
	 *
	 * @return string Backend base URL.
	 */
	private function get_backend_url(): string {
		$api_url = (string) \ShipBG\WooCommerce\Core\Plugin::get_api_url();

		if ( empty( $api_url ) ) {
			return '';
		}

		// Strip trailing /api/v1 (or /api/v1/) to get the root URL.
		$url = rtrim( $api_url, '/' );
		$url = preg_replace( '#/api/v\d+$#', '', $url );

		return (string) $url;
	}
}
