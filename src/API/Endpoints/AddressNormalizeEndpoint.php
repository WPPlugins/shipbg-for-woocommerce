<?php
/**
 * AddressNormalizeEndpoint file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

declare(strict_types=1);

namespace ShipBG\WooCommerce\API\Endpoints;

defined( 'ABSPATH' ) || exit;

use ShipBG\WooCommerce\API\Client;
use ShipBG\WooCommerce\API\Exceptions\ApiException;
use ShipBG\WooCommerce\API\RestController;
use ShipBG\WooCommerce\Services\AddressNormalizationService;
use ShipBG\WooCommerce\Services\AuthService;

/**
 * AI Address Normalization Endpoint
 *
 * POST /wp-json/shipbg/v1/address/normalize
 *
 * Public endpoint — accessible by checkout guests (the merchant-facing
 * BYOK credentials live server-side; the customer's browser never sees them).
 *
 * @since 1.0.0
 */
class AddressNormalizeEndpoint extends RestController {

	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected $rest_base = 'address/normalize';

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
					'permission_callback' => array( $this, 'check_public_permission' ),
					'args'                => array(
						'address'     => array(
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => array( $this, 'sanitize_string' ),
						),
						'city'        => array(
							'required'          => false,
							'type'              => 'string',
							'sanitize_callback' => array( $this, 'sanitize_string' ),
						),
						'postal_code' => array(
							'required'          => false,
							'type'              => 'string',
							'sanitize_callback' => array( $this, 'sanitize_string' ),
						),
						'country'     => array(
							'required'          => false,
							'type'              => 'string',
							'sanitize_callback' => array( $this, 'sanitize_string' ),
						),
					),
				),
			)
		);
	}

	/**
	 * Handle the normalize request.
	 *
	 * @param  \WP_REST_Request $request  Full details about the request.
	 * @return \WP_REST_Response|\WP_Error Response object on success, WP_Error on failure.
	 */
	public function create_item( $request ) {
		if ( ! AddressNormalizationService::is_checkout_enabled() ) {
			return $this->error_response(
				'shipbg_address_normalize_disabled',
				__( 'Address normalization is disabled by the merchant.', 'shipbg-for-woocommerce' ),
				404
			);
		}

		$address = (string) $request->get_param( 'address' );
		if ( '' === trim( $address ) ) {
			return $this->error_response(
				'shipbg_address_normalize_empty',
				__( 'Address is required.', 'shipbg-for-woocommerce' ),
				400
			);
		}

		$input = array(
			'address'     => $address,
			'city'        => $request->get_param( 'city' ),
			'postal_code' => $request->get_param( 'postal_code' ),
			'country'     => $request->get_param( 'country' ),
		);

		try {
			$auth   = new AuthService();
			$client = new Client( \ShipBG\WooCommerce\Core\Plugin::get_api_url(), $auth->get_token() );

			$service = new AddressNormalizationService( $client );
			$result  = $service->normalize( $input );

			return $this->success_response( $result );
		} catch ( ApiException $e ) {
			return $this->handle_api_exception( $e );
		}
	}
}
