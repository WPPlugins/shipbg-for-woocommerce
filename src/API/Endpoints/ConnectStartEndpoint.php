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
	 * five-minute transient, and returns the authorize URL for the frontend to open.
	 *
	 * @param  \WP_REST_Request $request  Full details about the request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_item( $request ) {
		$connect_url = $this->get_connect_url();

		if ( '' === $connect_url ) {
			return $this->error_response(
				'shipbg_no_backend_url',
				__( 'ShipBG API URL is not configured.', 'shipbg-for-woocommerce' ),
				400
			);
		}

		// Build the callback URL (the WP REST endpoint that receives code + state).
		// It is stored with the state: the callback must send this exact string back.
		$redirect_uri = rest_url( $this->namespace . '/connect/callback' );

		// Store the initiating user ID in a five-minute transient. The OAuth callback
		// is a top-level GET navigation back from the backend and cannot carry
		// a WP REST nonce, so cookie-based auth in `rest_cookie_check_errors`
		// would strip the user. Binding the capability to this unguessable
		// state token (already CSRF-validated) lets the callback authenticate
		// as the same user who started the flow.
		$state_store = new ConnectStateStore();
		$state       = $state_store->create( get_current_user_id(), $redirect_uri );

		if ( false === $state ) {
			return $this->error_response(
				'shipbg_connect_state_storage_failed',
				__( 'Unable to prepare a secure connection. Please contact ShipBG support.', 'shipbg-for-woocommerce' ),
				500
			);
		}

		// Build the authorize URL.
		$authorize_url = add_query_arg(
			array(
				'redirect_uri' => $redirect_uri,
				'state'        => $state,
				'site_url'     => home_url(),
				// The Connect page speaks the admin's language when it has copy for it.
				'locale'       => get_user_locale(),
			),
			$connect_url . '/connect/authorize'
		);

		return $this->success_response(
			array(
				'authorize_url' => $authorize_url,
				'state'         => $state,
			)
		);
	}

	/**
	 * Get the browser-facing ShipBG root URL that the Connect popup opens.
	 *
	 * `SHIPBG_CONNECT_URL` sets it where the browser reaches ShipBG on another
	 * host than the server-side API calls do (local Docker: the API is
	 * http://app, the browser needs the backend's host URL). Without it the
	 * popup opens the API URL's root (https://shipbg.com/api/v1 →
	 * https://shipbg.com), the same host in staging and production.
	 *
	 * @return string Root URL without a trailing slash, or '' when no API URL is configured.
	 */
	private function get_connect_url(): string {
		if ( defined( 'SHIPBG_CONNECT_URL' ) && is_string( SHIPBG_CONNECT_URL ) && '' !== SHIPBG_CONNECT_URL ) {
			return rtrim( (string) SHIPBG_CONNECT_URL, '/' );
		}

		$api_url = (string) \ShipBG\WooCommerce\Core\Plugin::get_api_url();

		if ( '' === $api_url ) {
			return '';
		}

		return (string) preg_replace( '#/api/v\d+$#', '', rtrim( $api_url, '/' ) );
	}
}
