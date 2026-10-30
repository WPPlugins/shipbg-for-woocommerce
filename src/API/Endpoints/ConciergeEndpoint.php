<?php
/**
 * ConciergeEndpoint file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.7.0
 */

namespace ShipBG\WooCommerce\API\Endpoints;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use ShipBG\WooCommerce\API\Client;
use ShipBG\WooCommerce\API\Exceptions\ApiException;
use ShipBG\WooCommerce\API\RestController;
use ShipBG\WooCommerce\Core\Plugin;
use ShipBG\WooCommerce\Services\AuthService;
use ShipBG\WooCommerce\Services\CarrierService;

/**
 * Concierge onboarding proxy endpoint.
 */
class ConciergeEndpoint extends RestController {

	/**
	 * REST base path.
	 *
	 * @var string
	 */
	protected $rest_base = 'concierge';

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
					'callback'            => array( $this, 'show' ),
					'permission_callback' => $this->operation_permission( 'manage_settings' ),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'store' ),
					'permission_callback' => $this->operation_permission( 'manage_settings' ),
					'args'                => array(
						'source'            => array(
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => array( $this, 'sanitize_source' ),
						),
						'selected_carriers' => array(
							'required' => false,
							'type'     => 'array',
							'default'  => array(),
						),
						'contact_email'     => array(
							'required'          => false,
							'type'              => 'string',
							'sanitize_callback' => array( $this, 'sanitize_contact_email' ),
						),
						'contact_phone'     => array(
							'required'          => false,
							'type'              => 'string',
							'sanitize_callback' => array( $this, 'sanitize_contact_phone' ),
						),
						'message'           => array(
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
	 * Return backend concierge status.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function show() {
		$client = $this->client();

		if ( ! $client instanceof Client ) {
			return $this->success_response(
				array(
					'pending' => false,
					'status'  => null,
				)
			);
		}

		try {
			return $this->success_response( $client->get( '/onboarding/concierge' ) );
		} catch ( ApiException $exception ) {
			return $this->problem_response( $exception );
		}
	}

	/**
	 * Submit a concierge request to the backend.
	 *
	 * @param \WP_REST_Request $request Full request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function store( \WP_REST_Request $request ) {
		$client = $this->client();

		if ( ! $client instanceof Client ) {
			return $this->error_response(
				'shipbg_concierge_not_connected',
				__( 'Connect your store to ShipBG first, then try again.', 'shipbg-for-woocommerce' ),
				409
			);
		}

		$selected = $request->get_param( 'selected_carriers' );
		$selected = is_array( $selected )
			? CarrierService::filter_available_carriers( array_map( array( $this, 'sanitize_slug' ), $selected ) )
			: array();
		$payload  = array(
			'source'            => $request->get_param( 'source' ),
			'selected_carriers' => $selected,
		);

		$contact_email = $this->sanitize_contact_email( $request->get_param( 'contact_email' ) );
		$contact_phone = $this->sanitize_contact_phone( $request->get_param( 'contact_phone' ) );

		if ( '' !== $contact_email ) {
			$payload['contact_email'] = $contact_email;
		}

		if ( '' !== $contact_phone ) {
			$payload['contact_phone'] = $contact_phone;
		}

		$message = sanitize_text_field( (string) $request->get_param( 'message' ) );

		if ( '' !== $message ) {
			$payload['message'] = $message;
		}

		try {
			$response = $client->post(
				'/onboarding/concierge',
				$payload
			);
		} catch ( ApiException $exception ) {
			return $this->problem_response( $exception );
		}

		return $this->success_response( $response, 201 );
	}

	/**
	 * Sanitize and normalize the source param.
	 *
	 * @param mixed $value Source value.
	 */
	public function sanitize_source( $value ): string {
		$value = $this->sanitize_slug( $value );

		return 'settings' === $value ? 'settings' : 'wizard';
	}

	/**
	 * Normalize a carrier/source slug without depending on WordPress globals.
	 *
	 * @param mixed $value Raw value.
	 */
	public function sanitize_slug( $value ): string {
		$slug = preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) );

		return null === $slug ? '' : $slug;
	}

	/**
	 * Sanitize the optional contact email.
	 *
	 * @param mixed $value Raw value.
	 */
	public function sanitize_contact_email( $value ): string {
		return sanitize_email( (string) $value );
	}

	/**
	 * Sanitize the optional contact phone.
	 *
	 * @param mixed $value Raw value.
	 */
	public function sanitize_contact_phone( $value ): string {
		return sanitize_text_field( (string) $value );
	}

	/**
	 * Build API client from stored auth token.
	 */
	private function client(): ?Client {
		$token = ( new AuthService() )->get_token();

		if ( empty( $token ) ) {
			return null;
		}

		return new Client( (string) Plugin::get_api_url(), $token );
	}
}
