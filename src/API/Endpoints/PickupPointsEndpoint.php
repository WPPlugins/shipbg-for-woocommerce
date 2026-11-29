<?php
/**
 * PickupPointsEndpoint file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\API\Endpoints;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


use ShipBG\WooCommerce\API\Client;
use ShipBG\WooCommerce\API\Exceptions\ApiException;
use ShipBG\WooCommerce\API\RestController;
use ShipBG\WooCommerce\Services\AuthService;
use ShipBG\WooCommerce\Services\PickupPointService;

defined( 'ABSPATH' ) || exit;

/**
 * Pickup Points Endpoint class
 *
 * GET /wp-json/shipbg/v1/pickup-points
 *
 * Public endpoint — accessible by checkout guests.
 * Proxies search to ShipBG API for pickup point lookup.
 *
 * @since 1.0.0
 */
class PickupPointsEndpoint extends RestController {

	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected $rest_base = 'pickup-points';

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
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'check_public_permission' ),
					'args'                => $this->get_collection_params(),
				),
			)
		);
	}

	/**
	 * Get collection parameters.
	 *
	 * @return array<string, array<string, mixed>> Collection parameters.
	 */
	public function get_collection_params() {
		return array(
			'carrier'                => array(
				'required'          => false,
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'courier'                => array(
				'required'          => false,
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'account_id'             => array(
				'required'          => false,
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'city'                   => array(
				'required'          => false,
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'bias_city'              => array(
				'required'          => false,
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'type'                   => array(
				'required'          => false,
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'query'                  => array(
				'required'          => false,
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'carrier_point_id'       => array(
				'required'          => false,
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			// The customer's country. The backend leaves out points it records in
			// another country (Speedy lists its partners' lockers abroad too).
			'recipient_country_code' => array(
				'required'          => false,
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'lat'                    => array(
				'required'          => false,
				'type'              => 'number',
				'sanitize_callback' => static function ( $value ) {
					return (float) $value; },
			),
			'lng'                    => array(
				'required'          => false,
				'type'              => 'number',
				'sanitize_callback' => static function ( $value ) {
					return (float) $value; },
			),
			'radius_km'              => array(
				'required'          => false,
				'type'              => 'number',
				'sanitize_callback' => static function ( $value ) {
					return (float) $value; },
			),
			'per_page'               => array(
				'required'          => false,
				'type'              => 'integer',
				'sanitize_callback' => static function ( $value ) {
					return (int) abs( $value ); },
			),
		);
	}
	/**
	 * Handle pickup points search request.
	 *
	 * Proxies the search to the ShipBG API and returns matching pickup points.
	 *
	 * @param  \WP_REST_Request $request  Full details about the request.
	 * @return \WP_REST_Response|\WP_Error Response object on success, WP_Error on failure.
	 */
	public function get_items( $request ) {
		$params = array();

		$carrier = $request->get_param( 'carrier' );
		if ( empty( $carrier ) ) {
			$carrier = $request->get_param( 'courier' );
		}
		if ( ! empty( $carrier ) ) {
			$params['carrier'] = $this->sanitize_string( $carrier );
		}

		$forward_strings = array( 'account_id', 'city', 'type', 'query', 'carrier_point_id', 'bias_city' );
		foreach ( $forward_strings as $key ) {
			$value = $request->get_param( $key );
			if ( ! empty( $value ) ) {
				$params[ $key ] = $this->sanitize_string( $value );
			}
		}

		$country = (string) $request->get_param( 'recipient_country_code' );
		if ( '' !== $country ) {
			$params['recipient_country_code'] = strtoupper( $country );
		}

		$lat = $request->get_param( 'lat' );
		$lng = $request->get_param( 'lng' );
		if ( null !== $lat && null !== $lng ) {
			$params['lat']       = (float) $lat;
			$params['lng']       = (float) $lng;
			$radius_km           = $request->get_param( 'radius_km' );
			$params['radius_km'] = (float) ( ! empty( $radius_km ) ? $radius_km : 20 );
		}

		$per_page = $request->get_param( 'per_page' );
		if ( $per_page ) {
			$params['per_page'] = min( (int) $per_page, 100 );
		}

		try {
			/**
			 * Filters pickup points search parameters before API call.
			 *
			 * @since 1.0.0
			 *
			 * @param  array            $params  Search parameters.
			 * @param  \WP_REST_Request $request The REST request object.
			 */
			$params = apply_filters( 'shipbg_pickup_points_params', $params, $request );

			/**
			 * Allows short-circuiting the API call with cached or mock items.
			 *
			 * Return a non-null array of unified items to skip the API call.
			 *
			 * @since 1.0.0
			 *
			 * @param  array|null       $items   Unified items or null for API call.
			 * @param  array            $params  Search parameters.
			 * @param  \WP_REST_Request $request The REST request object.
			 */
			$items = apply_filters( 'shipbg_pickup_points_response', null, $params, $request );

			if ( null === $items ) {
				$auth    = new AuthService();
				$client  = new Client( \ShipBG\WooCommerce\Core\Plugin::get_api_url(), $auth->get_token() );
				$service = new PickupPointService( $client );
				$items   = $service->search( $params );
			}

			return $this->success_response( array( 'items' => $items ) );
		} catch ( ApiException $e ) {
			return $this->problem_response( $e );
		}
	}
}
