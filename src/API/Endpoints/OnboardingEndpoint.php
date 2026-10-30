<?php
/**
 * Backend-driven carrier setup proxy.
 *
 * @package ShipBG\WooCommerce
 */

namespace ShipBG\WooCommerce\API\Endpoints;

use ShipBG\WooCommerce\API\Client;
use ShipBG\WooCommerce\API\Exceptions\ApiException;
use ShipBG\WooCommerce\API\RestController;
use ShipBG\WooCommerce\Core\Plugin;
use ShipBG\WooCommerce\Services\AuthService;
use ShipBG\WooCommerce\Services\CarrierService;

defined( 'ABSPATH' ) || exit;

/**
 * Passes setup descriptors and answers through, preserving error types.
 */
class OnboardingEndpoint extends RestController {

	/**
	 * Register admin-only routes used by the existing wizard.
	 *
	 * @return void
	 */
	public function register_routes() {
		$routes = array(
			'/onboarding/carriers/(?P<carrier>[a-z0-9_-]+)/check' => array( 'POST', 'check_connection' ),
			// Onboarding v1 transport (platform-neutral document).
			'/onboarding/v1/carriers' => array( 'GET', 'v1_list_carriers' ),
			'/onboarding/v1/carriers/(?P<carrier>[a-z0-9_-]+)' => array( 'GET', 'v1_get_carrier' ),
			'/onboarding/v1/carriers/(?P<carrier>[a-z0-9_-]+)/connections' => array( 'POST', 'v1_connect' ),
			'/onboarding/v1/carriers/(?P<carrier>[a-z0-9_-]+)/questions/(?P<question>[a-z0-9_]+)' => array( 'PUT', 'v1_save_question' ),
			'/onboarding/v1/carriers/(?P<carrier>[a-z0-9_-]+)/questions/(?P<question>[a-z0-9_]+)/refresh' => array( 'POST', 'v1_refresh_question' ),
			'/onboarding/v1/carriers/(?P<carrier>[a-z0-9_-]+)/questions/(?P<question>[a-z0-9_]+)/controls/(?P<control>[a-z0-9_]+)/options' => array( 'GET', 'v1_control_options' ),
		);
		foreach ( $routes as $path => $route ) {
			register_rest_route(
				$this->namespace,
				$path,
				array(
					'methods'             => $route[0],
					'callback'            => array( $this, $route[1] ),
					'permission_callback' => $this->operation_permission( 'manage_carriers' ),
				)
			);
		}
	}

	/**
	 * V1 carrier list.
	 *
	 * @return \WP_REST_Response
	 */
	public function v1_list_carriers() {
		return $this->proxy( 'GET', '/onboarding/carriers' );
	}

	/**
	 * V1 carrier document, optionally for one environment.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function v1_get_carrier( \WP_REST_Request $request ) {
		$environment = $request->get_param( 'environment' );
		return $this->proxy( 'GET', $this->carrier_path( $request ), null, is_string( $environment ) && '' !== $environment ? array( 'environment' => $environment ) : array() );
	}

	/**
	 * V1 save_question operation.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function v1_save_question( \WP_REST_Request $request ) {
		return $this->proxy(
			'PUT',
			$this->carrier_path( $request ) . '/questions/' . rawurlencode( (string) $request->get_param( 'question' ) ),
			array_merge( array( 'values' => $this->values_body( $request ) ), $this->environment_body( $request ) ),
			array(),
			true
		);
	}

	/**
	 * V1 refresh_question operation. No client data is forwarded.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function v1_refresh_question( \WP_REST_Request $request ) {
		return $this->proxy( 'POST', $this->carrier_path( $request ) . '/questions/' . rawurlencode( (string) $request->get_param( 'question' ) ) . '/refresh', null, array(), true );
	}

	/**
	 * V1 connect_environment operation.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function v1_connect( \WP_REST_Request $request ) {
		$environment = $request->get_param( 'environment' );
		return $this->proxy(
			'POST',
			$this->carrier_path( $request ) . '/connections',
			array(
				'environment' => is_string( $environment ) ? $environment : '',
				'values'      => $this->values_body( $request ),
			),
			array(),
			true
		);
	}

	/**
	 * V1 control options: scalar search and dependency parameters only.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function v1_control_options( \WP_REST_Request $request ) {
		return $this->proxy(
			'GET',
			$this->carrier_path( $request ) . '/questions/' . rawurlencode( (string) $request->get_param( 'question' ) ) . '/controls/' . rawurlencode( (string) $request->get_param( 'control' ) ) . '/options',
			null,
			$this->option_query( $request )
		);
	}

	/**
	 * Check one environment's account (the active one when none is given) without forwarding credentials or settings.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function check_connection( \WP_REST_Request $request ) {
		return $this->proxy( 'POST', $this->carrier_path( $request ) . '/check', $this->environment_body( $request ) );
	}

	/**
	 * The optional `environment` body member, forwarded only when the page names one.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string, string>
	 */
	private function environment_body( \WP_REST_Request $request ): array {
		$environment = $request->get_param( 'environment' );
		return is_string( $environment ) && '' !== $environment ? array( 'environment' => $environment ) : array();
	}

	/**
	 * Scalar query parameters without WordPress transport keys.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string, string>
	 */
	private function option_query( \WP_REST_Request $request ): array {
		$query = array();
		foreach ( $request->get_query_params() as $key => $value ) {
			if ( ! in_array( $key, array( '_wpnonce', '_locale', 'rest_route' ), true ) && is_string( $value ) && '' !== $value ) {
				$query[ $key ] = $value;
			}
		}
		return $query;
	}

	/**
	 * The `values` body member; an empty map must encode as a JSON object.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|object
	 */
	private function values_body( \WP_REST_Request $request ) {
		$values = $request->get_param( 'values' );
		return is_array( $values ) && array() !== $values ? $values : (object) array();
	}

	/**
	 * Carrier path from the constrained route parameter.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return string
	 */
	private function carrier_path( \WP_REST_Request $request ): string {
		return '/onboarding/carriers/' . rawurlencode( (string) $request->get_param( 'carrier' ) );
	}

	/**
	 * Preserve the backend envelope, error type and status for the wizard.
	 *
	 * @param string     $method HTTP method.
	 * @param string     $path   Backend path.
	 * @param array|null $body   JSON body.
	 * @param array      $query  Query parameters.
	 * @param bool       $idempotent Whether the write has external side effects and needs an Idempotency-Key.
	 * @return \WP_REST_Response
	 */
	private function proxy( string $method, string $path, ?array $body = null, array $query = array(), bool $idempotent = false ) {
		$token = ( new AuthService() )->get_token();
		if ( empty( $token ) ) {
			return $this->plugin_problem_response(
				array(
					'type'    => 'shipbg_not_connected',
					'status'  => 409,
					'title'   => __( 'Please connect to ShipBG before continuing.', 'shipbg-for-woocommerce' ),
					'errors'  => array(),
					'actions' => array(),
				),
				409
			);
		}
		$client = new Client( (string) Plugin::get_api_url(), $token );
		$args   = array( 'headers' => array( 'Accept-Language' => Client::accept_language() ) );
		if ( $idempotent ) {
			$args['idempotent'] = true;
		}
		try {
			$result = 'GET' === $method
				? $client->get( $path, $query, $args )
				: $client->{strtolower( $method )}( $path, (array) $body, $args );
			if ( 'GET' !== $method ) {
				( new CarrierService( $client ) )->flush_caches();
			}
			return new \WP_REST_Response( array( 'data' => $result ), 200 );
		} catch ( ApiException $exception ) {
			return $this->problem_response( $exception );
		}
	}
}
