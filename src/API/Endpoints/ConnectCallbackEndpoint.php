<?php
/**
 * ConnectCallbackEndpoint file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\API\Endpoints;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


use ShipBG\WooCommerce\API\Client;
use ShipBG\WooCommerce\API\RestController;
use ShipBG\WooCommerce\Core\Logger;
use ShipBG\WooCommerce\Services\AuthService;
use ShipBG\WooCommerce\Services\ConnectStateStore;

defined( 'ABSPATH' ) || exit;

/**
 * Connect Callback Endpoint class
 *
 * GET /wp-json/shipbg/v1/connect/callback?code=...&state=...
 *
 * This endpoint is the redirect_uri passed to the backend's authorize screen.
 * After the user logs in or registers on the backend, they are redirected here
 * with a one-time auth code. This endpoint:
 *   1. Verifies and consumes the stored state.
 *   2. Makes a server-to-server POST to {backend}/connect/token.
 *   3. Stores the resulting Sanctum token via AuthService.
 *   4. Renders an HTML page that signals the opener and closes itself.
 *
 * @since 1.1.0
 */
class ConnectCallbackEndpoint extends RestController {

	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected $rest_base = 'connect/callback';

	/**
	 * Auth service instance.
	 *
	 * @var AuthService
	 */
	private AuthService $auth_service;

	/**
	 * Connect state persistence.
	 *
	 * @var ConnectStateStore
	 */
	private ConnectStateStore $state_store;

	/**
	 * Redirect URI the consumed state was authorized with.
	 *
	 * Set by the permission check; the token exchange repeats it exactly.
	 *
	 * @var string|null
	 */
	private ?string $authorized_redirect_uri = null;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->auth_service = new AuthService();
		$this->state_store  = new ConnectStateStore();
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
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'check_callback_permission' ),
					'args'                => array(
						'code'  => array(
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'state' => array(
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
			)
		);
	}

	/**
	 * Validate access to the connect callback endpoint.
	 *
	 * @param \WP_REST_Request $request Full request object.
	 *
	 * @return bool|\WP_Error
	 */
	public function check_callback_permission( $request ) {
		$state = (string) $request->get_param( 'state' );
		if ( '' === $state ) {
			return new \WP_Error(
				'shipbg_connect_missing_state',
				Client::connect_failed_problem()['title'],
				array( 'status' => 400 )
			);
		}

		$record = $this->state_store->consume( $state );

		if ( false === $record ) {
			return new \WP_Error(
				'shipbg_connect_invalid_state',
				Client::connect_failed_problem()['title'],
				array( 'status' => 400 )
			);
		}

		// The durable state record holds the ID of the user who started the flow.
		// `current_user_can()` cannot be used here: the popup returns from the
		// backend as a top-level GET navigation with no `_wpnonce`, and WP's
		// `rest_cookie_check_errors()` strips the current user in that case.
		// The state token is unguessable (256 bits of entropy, 5 min TTL) and
		// was issued only to a user with `manage_woocommerce`, so it is a
		// safe capability bearer. The record is consumed before the token exchange
		// to prevent replay.
		$user_id                       = $record['user_id'];
		$this->authorized_redirect_uri = $record['redirect_uri'];

		if ( $user_id <= 0 || ! user_can( $user_id, 'manage_woocommerce' ) ) {
			return new \WP_Error(
				'shipbg_connect_forbidden',
				Client::connect_failed_problem()['title'],
				array( 'status' => 403 )
			);
		}

		wp_set_current_user( $user_id );

		return true;
	}
		/**
		 * Handle the callback request.
		 *
		 * Verifies state, exchanges code for token, stores token, renders popup-close page.
		 *
		 * @param  \WP_REST_Request $request  Full details about the request.
		 * @return \WP_REST_Response|\WP_Error
		 */
	public function get_item( $request ) {
		$code = (string) $request->get_param( 'code' );

		if ( null === $this->authorized_redirect_uri ) {
			return new \WP_Error(
				'shipbg_connect_invalid_state',
				Client::connect_failed_problem()['title'],
				array( 'status' => 400 )
			);
		}

		// Exchange the code for a token server-to-server, repeating the exact
		// redirect URI sent at start: rebuilding it with rest_url() here can differ
		// (language plugins add a prefix such as `/bg/` to home_url() per request).
		$result = $this->exchange_code_for_token( $code, $this->authorized_redirect_uri );

		if ( is_wp_error( $result ) ) {
			// The raw cause is for the log; the merchant gets the one generic message.
			Logger::error( 'Connect token exchange failed: ' . $result->get_error_message() );
			$this->render_result_page( false, Client::connect_failed_problem()['title'] );

			return new \WP_REST_Response( null, 200 );
		}

		// Store the token and account info.
		$this->auth_service->store_connect_token( $result );

		$this->render_result_page( true, '' );

		return new \WP_REST_Response( null, 200 );
	}

		/**
		 * Exchange an auth code for a token via server-to-server request.
		 *
		 * @param  string $code  One-time authorization code from the backend.
		 * @param  string $redirect_uri  The redirect_uri that was used in the authorize step.
		 * @return array<string, mixed>|\WP_Error Token data on success, WP_Error on failure.
		 */
	private function exchange_code_for_token( string $code, string $redirect_uri ) {
		$backend_url = $this->get_backend_url();

		if ( empty( $backend_url ) ) {
			return new \WP_Error(
				'shipbg_no_backend_url',
				__( 'ShipBG API URL is not configured.', 'shipbg-for-woocommerce' )
			);
		}

		$token_url = rtrim( $backend_url, '/' ) . '/connect/token';

		$request_body = wp_json_encode(
			array(
				'code'         => $code,
				'redirect_uri' => $redirect_uri,
			)
		);

		if ( false === $request_body ) {
			return new \WP_Error(
				'shipbg_encoding_error',
				__( 'Failed to encode token exchange request.', 'shipbg-for-woocommerce' )
			);
		}

		$response = wp_remote_post(
			$token_url,
			array(
				'headers' => array(
					'Content-Type' => 'application/json',
					'Accept'       => 'application/json',
					'User-Agent'   => 'ShipBG-WooCommerce/' . $this->get_plugin_version(),
				),
				'body'    => $request_body,
				'timeout' => 30,
			)
		);

		if ( is_wp_error( $response ) ) {
				return new \WP_Error(
					'shipbg_token_exchange_failed',
					sprintf(
					/* translators: %s: error message */
						__( 'Token exchange failed: %s', 'shipbg-for-woocommerce' ),
						$response->get_error_message()
					)
				);
		}

			$http_code = (int) wp_remote_retrieve_response_code( $response );
			$body      = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 200 !== $http_code ) {
			$error_message = __( 'Token exchange failed.', 'shipbg-for-woocommerce' );

			if ( is_array( $body ) && isset( $body['error']['message'] ) && is_string( $body['error']['message'] ) ) {
				$error_message = $body['error']['message'];
			}

			return new \WP_Error( 'shipbg_token_exchange_error', $error_message );
		}

		if ( ! is_array( $body ) || ! isset( $body['data'] ) || ! is_array( $body['data'] ) ) {
			return new \WP_Error(
				'shipbg_invalid_response',
				__( 'Invalid response from ShipBG API.', 'shipbg-for-woocommerce' )
			);
		}

			return $body['data'];
	}

		/**
		 * Render the popup-close HTML page.
		 *
		 * On success: signals the opener window and closes the popup.
		 * On failure: displays the error message so the user can see what happened.
		 *
		 * @param  bool   $success  Whether the connection succeeded.
		 * @param  string $message  Error message (empty on success).
		 */
	private function render_result_page( bool $success, string $message ): void {

		// Bypass the REST API JSON response — output raw HTML.
		if ( ! headers_sent() ) {
			header( 'Content-Type: text/html; charset=utf-8' );
		}

		$this->enqueue_result_page_assets( $success, $message );

		$body_class  = $success ? 'shipbg-connect-success' : 'shipbg-connect-error';
		$box_class   = $success ? 'box' : 'box box-error';
		$title       = $success ? __( 'Connected', 'shipbg-for-woocommerce' ) : __( 'Connection Failed', 'shipbg-for-woocommerce' );
		$title_class = $success ? 'success-title' : 'error-title';
		?>
		<!DOCTYPE html>
		<html lang="en">
		<head>
			<meta charset="UTF-8">
			<title><?php echo esc_html( $title ); ?></title>
			<?php wp_print_styles( array( 'shipbg-connect-callback' ) ); ?>
		</head>
		<body class="<?php echo esc_attr( $body_class ); ?>">
			<div class="<?php echo esc_attr( $box_class ); ?>">
				<div class="icon"><?php echo $success ? '✅' : '❌'; ?></div>
				<h1 class="<?php echo esc_attr( $title_class ); ?>">
					<?php
					if ( $success ) {
						esc_html_e( 'Connected!', 'shipbg-for-woocommerce' );
					} else {
						esc_html_e( 'Connection Failed', 'shipbg-for-woocommerce' );
					}
					?>
				</h1>
				<?php
				if ( $success ) :
					?>
					<p><?php esc_html_e( 'This window will close automatically…', 'shipbg-for-woocommerce' ); ?></p>
					<?php
				else :
					?>
					<p class="error-message"><?php echo esc_html( $message ); ?></p>
					<button type="button" class="close-button">
						<?php esc_html_e( 'Start again', 'shipbg-for-woocommerce' ); ?>
					</button>
				<?php endif; ?>
			</div>
			<?php wp_print_scripts( array( 'shipbg-connect-callback' ) ); ?>
		</body>
		</html>
		
		<?php
		exit;
	}

	/**
	 * Enqueue result page assets.
	 *
	 * @param bool   $success Whether the connection succeeded.
	 * @param string $message Error message.
	 */
	private function enqueue_result_page_assets( bool $success, string $message ): void {

		wp_register_style(
			'shipbg-connect-callback',
			SHIPBG_PLUGIN_URL . 'assets/css/connect-callback.css',
			array(),
			$this->get_plugin_version()
		);
		wp_enqueue_style( 'shipbg-connect-callback' );

		wp_register_script(
			'shipbg-connect-callback',
			SHIPBG_PLUGIN_URL . 'assets/js/connect-callback.js',
			array(),
			$this->get_plugin_version(),
			true
		);
		wp_add_inline_script(
			'shipbg-connect-callback',
			'var shipbgConnectData = ' . wp_json_encode(
				array(
					'success'      => $success,
					'errorMessage' => $message,
				)
			) . ';',
			'before'
		);
		wp_enqueue_script( 'shipbg-connect-callback' );
	}
		/**
		 * Get the backend base URL (strips /api/v1 suffix from stored API URL).
		 */
	private function get_backend_url(): string {
		$api_url = \ShipBG\WooCommerce\Core\Plugin::get_api_url();

		if ( empty( $api_url ) ) {
			return '';
		}

		$url = rtrim( $api_url, '/' );
		$url = preg_replace( '#/api/v\d+$#', '', $url );

		return (string) $url;
	}

		/**
		 * Get the plugin version string.
		 */
	private function get_plugin_version(): string {
		if ( defined( 'SHIPBG_VERSION' ) ) {
			return (string) constant( 'SHIPBG_VERSION' );
		}

		return '1.0.0';
	}
}
