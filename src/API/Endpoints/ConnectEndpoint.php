<?php
/**
 * ConnectEndpoint file.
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
 * Connect Endpoint class
 *
 * POST /wp-json/shipbg/v1/connect
 *
 * Authenticates with ShipBG API using email and password.
 * On success, stores the encrypted token and merchant info.
 * Requires WooCommerce admin permissions.
 *
 * @since 1.0.0
 */
class ConnectEndpoint extends RestController {

	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected $rest_base = 'connect';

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
					'args'                => $this->get_endpoint_args(),
				),
			)
		);
	}

	/**
	 * Get endpoint arguments.
	 *
	 * @return array<string, array<string, mixed>> Endpoint arguments.
	 */
	private function get_endpoint_args() {
		return array(
			'email'    => array(
				'required'          => true,
				'type'              => 'string',
				'description'       => __( 'ShipBG account email.', 'shipbg-for-woocommerce' ),
				'format'            => 'email',
				'sanitize_callback' => 'sanitize_email',
				'validate_callback' => function ( $value ) {
					if ( ! is_email( $value ) ) {
						return new \WP_Error(
							'shipbg_invalid_email',
							__( 'Please enter a valid email address.', 'shipbg-for-woocommerce' )
						);
					}
					return true;
				},
			),
			'password' => array(
				'required'          => true,
				'type'              => 'string',
				'description'       => __( 'ShipBG account password.', 'shipbg-for-woocommerce' ),
				'sanitize_callback' => function ( $value ) {
					// Passwords should not be trimmed or altered.
					return (string) $value;
				},
				'validate_callback' => function ( $value ) {
					if ( empty( $value ) ) {
						return new \WP_Error(
							'shipbg_invalid_password',
							__( 'Password cannot be empty.', 'shipbg-for-woocommerce' )
						);
					}
					return true;
				},
			),
		);
	}
	/**
	 * Handle connect request.
	 *
	 * Authenticates with the ShipBG API and stores the encrypted token.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 *
	 * @return \WP_REST_Response|\WP_Error Response object on success, WP_Error on failure.
	 */
	public function create_item( $request ) {
		$email    = sanitize_email( $request->get_param( 'email' ) );
		$password = (string) $request->get_param( 'password' );

		/**
		 * Fires before the ShipBG API connection attempt.
		 *
		 * @since 1.0.0
		 *
		 * @param string $email The email being used to authenticate.
		 */
		do_action( 'shipbg_before_connect', $email );

		$auth   = new AuthService();
		$result = $auth->connect( $email, $password );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		/**
		 * Fires after a successful ShipBG API connection.
		 *
		 * @since 1.0.0
		 *
		 * @param array $result Connection result with token, user, and account_id.
		 */
		do_action( 'shipbg_after_connect', $result );

		return $this->success_response(
			array(
				'message'    => __( 'Successfully connected to ShipBG.', 'shipbg-for-woocommerce' ),
				'account_id' => $result['account_id'],
			)
		);
	}
}
