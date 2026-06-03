<?php
/**
 * RestController file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\API;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


defined( 'ABSPATH' ) || exit;

/**
 * Base REST Controller class
 *
 * All ShipBG REST API endpoints extend this class.
 * Provides common functionality: namespace, response helpers, permission checks.
 *
 * @since 1.0.0
 */
abstract class RestController extends \WP_REST_Controller {

	/**
	 * API namespace.
	 *
	 * @var string
	 */
	protected $namespace = 'shipbg/v1';

	/**
	 * Permission callback for admin endpoints.
	 *
	 * Checks that the current user can manage WooCommerce.
	 * Used for endpoints that require shop manager or admin access.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 *
	 * @return bool|\WP_Error True if the request has permission, WP_Error otherwise.
	 */
	public function check_admin_permission( $request ) {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return new \WP_Error(
				'shipbg_rest_forbidden',
				__( 'You do not have permission to access this resource.', 'shipbg-for-woocommerce' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Permission callback for public endpoints.
	 *
	 * Allows any request (authenticated or not).
	 * Used for checkout-facing endpoints (pickup-points, rates).
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 *
	 * @return bool Always true.
	 */
	public function check_public_permission( $request ) {
		return true;
	}

	/**
	 * Create a success response.
	 *
	 * @param mixed $data    Response data.
	 * @param int   $status  HTTP status code. Default 200.
	 *
	 * @return \WP_REST_Response
	 */
	protected function success_response( $data = null, $status = 200 ) {
		$response = array(
			'success' => true,
		);

		if ( null !== $data ) {
			$response['data'] = $data;
		}

		return new \WP_REST_Response( $response, $status );
	}

	/**
	 * Create an error response.
	 *
	 * @param string               $code    Error code.
	 * @param string               $message Error message.
	 * @param int                  $status  HTTP status code. Default 400.
	 * @param array<string, mixed> $data    Additional error data. Default empty array.
	 *
	 * @return \WP_Error
	 */
	protected function error_response( $code, $message, $status = 400, $data = array() ) {
		$error_data = array_merge(
			array( 'status' => $status ),
			$data
		);

		return new \WP_Error( $code, $message, $error_data );
	}

	/**
	 * Handle API exceptions and return appropriate REST response.
	 *
	 * Catches ShipBG API exceptions and converts them to WP_Error responses
	 * with matching HTTP status codes.
	 *
	 * @param Exceptions\ApiException $exception The API exception.
	 *
	 * @return \WP_Error
	 */
	protected function handle_api_exception( Exceptions\ApiException $exception ) {
		$status = $exception->get_status_code();
		if ( $status < 400 || $status > 599 ) {
			$status = 500;
		}

		$code = 'shipbg_api_error';

		if ( $exception instanceof Exceptions\AuthenticationException ) {
			$code = 'shipbg_authentication_error';
		} elseif ( $exception instanceof Exceptions\AuthorizationException ) {
			$code = 'shipbg_authorization_error';
		} elseif ( $exception instanceof Exceptions\ValidationException ) {
			$code   = 'shipbg_validation_error';
			$errors = $exception->get_errors();

			return $this->error_response(
				$code,
				$exception->getMessage(),
				$status,
				array( 'errors' => $errors )
			);
		} elseif ( $exception instanceof Exceptions\NotFoundException ) {
			$code = 'shipbg_not_found';
		} elseif ( $exception instanceof Exceptions\RateLimitException ) {
			$code = 'shipbg_rate_limit';
		} elseif ( $exception instanceof Exceptions\ConnectionException ) {
			$code = 'shipbg_connection_error';
		}

		return $this->error_response( $code, $exception->getMessage(), $status );
	}

	/**
	 * Sanitize a string parameter.
	 *
	 * @param mixed $value Value to sanitize.
	 *
	 * @return string Sanitized value.
	 */
	public function sanitize_string( $value ) {
		return sanitize_text_field( wp_unslash( $value ) );
	}

	/**
	 * Sanitize an integer parameter.
	 *
	 * @param mixed $value Value to sanitize.
	 *
	 * @return int Sanitized value.
	 */
	public function sanitize_integer( $value ) {
		return absint( $value );
	}
}
