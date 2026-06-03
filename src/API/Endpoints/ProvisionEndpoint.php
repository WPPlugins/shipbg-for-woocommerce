<?php
/**
 * ProvisionEndpoint file.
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
 * Provision Endpoint class
 *
 * POST /wp-json/shipbg/v1/provision
 *
 * Receives provisioning data from the ShipBG backend and stores it locally.
 * Requires WooCommerce admin permissions (via Application Password).
 *
 * @since 1.2.0
 */
class ProvisionEndpoint extends RestController {

	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected $rest_base = 'provision';

	/**
	 * Auth service instance.
	 *
	 * @var AuthService
	 */
	private AuthService $auth_service;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->auth_service = new AuthService();
	}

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
					'args'                => array(
						'api_url'          => array(
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => 'esc_url_raw',
						),
						'api_token'        => array(
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'token_id'         => array(
							'required'          => false,
							'type'              => 'integer',
							'sanitize_callback' => 'absint',
						),
						'user_id'          => array(
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'domain_id'        => array(
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'user_email'       => array(
							'required'          => false,
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_email',
						),
						'user_name'        => array(
							'required'          => false,
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'connected_domain' => array(
							'required'          => false,
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
			)
		);
	}

	/**
	 * Handle provision request.
	 *
	 * Stores API URL and merchant token information.
	 * Idempotent — safe to call multiple times.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_item( $request ) {
		$api_url          = (string) $request->get_param( 'api_url' );
		$api_token        = (string) $request->get_param( 'api_token' );
		$token_id         = (int) $request->get_param( 'token_id' );
		$user_id          = (string) $request->get_param( 'user_id' );
		$domain_id        = (string) $request->get_param( 'domain_id' );
		$user_email       = (string) $request->get_param( 'user_email' );
		$user_name        = (string) $request->get_param( 'user_name' );
		$connected_domain = (string) $request->get_param( 'connected_domain' );

		if ( empty( $api_url ) || empty( $api_token ) || empty( $user_id ) || empty( $domain_id ) ) {
			return $this->error_response(
				'shipbg_missing_required_fields',
				__( 'Missing required fields: api_url, api_token, user_id, domain_id.', 'shipbg-for-woocommerce' ),
				400
			);
		}

		// The plugin resolves the API URL via the SHIPBG_API_URL constant or
		// `shipbg_api_url` filter (see Plugin::get_api_url). The provisioned
		// value is still required so the backend contract stays intact, but
		// the plugin no longer persists it.
		unset( $api_url );

		$connect_data = array(
			'token'  => $api_token,
			'user'   => array(
				'id'    => $user_id,
				'email' => $user_email,
				'name'  => $user_name,
			),
			'domain' => $connected_domain,
		);

		// If token_id is provided, add it to the data.
		if ( $token_id > 0 ) {
			$connect_data['token_id'] = $token_id;
		}

		$this->auth_service->store_connect_token( $connect_data );

		do_action( 'shipbg_connected', $connect_data );

		$response_data = array(
			'success'        => true,
			'plugin_version' => defined( 'SHIPBG_VERSION' ) ? SHIPBG_VERSION : '1.0.0',
		);

		return $this->success_response( $response_data, 200 );
	}
}
