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

use ShipBG\WooCommerce\Core\Capabilities;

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
	 * Checks that the current user can manage WooCommerce. Not filterable: it
	 * guards connect, disconnect and provisioning.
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
	 * Build a permission callback guarded by the capability of an operation.
	 *
	 * @param string $operation Operation key accepted by Capabilities::for().
	 *
	 * @return \Closure Permission callback taking the REST request.
	 */
	protected function operation_permission( string $operation ): \Closure {
		return function ( $request ) use ( $operation ) {
			return $this->check_operation_permission( $operation, $request );
		};
	}

	/**
	 * Check that the current user holds the capability of an operation.
	 *
	 * @param string           $operation Operation key accepted by Capabilities::for().
	 * @param \WP_REST_Request $request   Full details about the request.
	 *
	 * @return bool|\WP_Error True if permitted, WP_Error otherwise.
	 */
	protected function check_operation_permission( string $operation, $request ) {
		$order_param = $request->get_param( 'order_id' );
		$order_id    = is_numeric( $order_param ) ? (int) $order_param : null;

		return Capabilities::rest_permission( $operation, $order_id );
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
	 * Answer a REST request with the backend's problem exactly as it arrived.
	 *
	 * The body is the normalized failure the JS renders (`type`, `title`, `detail`, `errors`,
	 * `carrier_message`, `actions`), plus `message` as an alias of `title` for the order screen and
	 * checkout code that reads it. The status is the backend's own. An exception with no backend
	 * answer behind it is a transport failure.
	 *
	 * @param Exceptions\ApiException $exception The API exception.
	 *
	 * @return \WP_REST_Response
	 */
	protected function problem_response( Exceptions\ApiException $exception ) {
		$problem = $exception->problem();
		if ( array() === $problem ) {
			$problem = Client::transport_problem();
		}

		return $this->plugin_problem_response( $problem, $exception->get_status_code() );
	}

	/**
	 * Answer with a problem the plugin itself words (not connected, transport failure).
	 *
	 * @param array<string, mixed> $problem Problem body with at least `type` and `title`.
	 * @param int                  $status  HTTP status code.
	 *
	 * @return \WP_REST_Response
	 */
	protected function plugin_problem_response( array $problem, int $status ) {
		if ( $status < 400 || $status > 599 ) {
			$status = 503;
		}

		// `message` is the legacy alias screens outside the wizard read: the specific text, i.e. `detail` when the
		// backend sent one (its `title` is a fixed English heading there), else `title`. Same rule as ApiException::getMessage().
		$has_detail = isset( $problem['detail'] ) && is_string( $problem['detail'] ) && '' !== trim( $problem['detail'] );

		return new \WP_REST_Response(
			array_merge( $problem, array( 'message' => $has_detail ? $problem['detail'] : $problem['title'] ) ),
			$status,
			array( 'Content-Type' => 'application/problem+json' )
		);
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
