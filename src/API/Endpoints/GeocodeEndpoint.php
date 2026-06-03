<?php
/**
 * GeocodeEndpoint file.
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

/**
 * Geocode Endpoint — thin proxy to backend address search.
 *
 * @since 1.0.0
 */
class GeocodeEndpoint extends RestController {

	/**
	 * REST base path for this endpoint.
	 *
	 * @var string
	 */
	protected $rest_base = 'geocode';

	/**
	 * Register the REST routes exposed by this endpoint.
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

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/autocomplete',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_autocomplete' ),
					'permission_callback' => array( $this, 'check_public_permission' ),
					'args'                => array(
						'q'       => array(
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'country' => array(
							'required'          => false,
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'limit'   => array(
							'required'          => false,
							'type'              => 'integer',
							'sanitize_callback' => static function ( $v ) {
								$n = (int) $v;
								return $n > 0 ? min( $n, 20 ) : 5;
							},
						),
					),
				),
			)
		);
	}

	/**
	 * Handle the GET /geocode/autocomplete REST request.
	 *
	 * Proxies the request to the backend autocomplete endpoint and reshapes
	 * the suggestions into a Photon-compatible FeatureCollection so that the
	 * existing checkout JS map can read `features[]` without changes.
	 *
	 * @param \WP_REST_Request $request Incoming REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_autocomplete( $request ) {
		$limit_param = $request->get_param( 'limit' );
		$query       = array(
			'query' => $this->sanitize_string( (string) $request->get_param( 'q' ) ),
			'limit' => null !== $limit_param ? (int) $limit_param : 5,
		);

		$country = $request->get_param( 'country' );
		if ( ! empty( $country ) ) {
			$query['country'] = $this->sanitize_string( $country );
		}

		try {
			$auth   = new AuthService();
			$client = new Client( \ShipBG\WooCommerce\Core\Plugin::get_api_url(), $auth->get_token() );
			$data   = $client->get( '/geocode/autocomplete', $query );

			$suggestions = isset( $data['suggestions'] ) && is_array( $data['suggestions'] ) ? $data['suggestions'] : array();
			$features    = array();
			foreach ( $suggestions as $s ) {
				if ( ! isset( $s['latitude'], $s['longitude'] ) ) {
					continue;
				}
				$features[] = array(
					'geometry'   => array(
						'type'        => 'Point',
						'coordinates' => array( (float) $s['longitude'], (float) $s['latitude'] ),
					),
					'properties' => array(
						'name'       => isset( $s['address'] ) ? (string) $s['address'] : '',
						'provider'   => $s['provider'] ?? null,
						'confidence' => $s['confidence'] ?? null,
					),
				);
			}

			return $this->success_response( array( 'features' => $features ) );
		} catch ( ApiException $e ) {
			return $this->success_response( array( 'features' => array() ) );
		}
	}

	/**
	 * Allowed query parameters for the geocode endpoint.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function get_collection_params() {
		return array(
			'q'        => array(
				'required'          => true,
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'country'  => array(
				'required'          => false,
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'limit'    => array(
				'required'          => false,
				'type'              => 'integer',
				'sanitize_callback' => static function ( $v ) {
										return (int) $v; },
			),
			'city'     => array(
				'required'          => false,
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'postcode' => array(
				'required'          => false,
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'lat'      => array(
				'required' => false,
				'type'     => 'number',
			),
			'lon'      => array(
				'required' => false,
				'type'     => 'number',
			),
		);
	}

	/**
	 * Forward a geocode lookup to the ShipBG backend and shape the response.
	 *
	 * @param \WP_REST_Request $request Incoming REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_items( $request ) {
		$params = array( 'address' => $this->sanitize_string( (string) $request->get_param( 'q' ) ) );

		$country = $request->get_param( 'country' );
		if ( ! empty( $country ) ) {
			$params['country'] = $this->sanitize_string( $country );
		}

		$city = $request->get_param( 'city' );
		if ( ! empty( $city ) ) {
			$params['city'] = $this->sanitize_string( $city );
		}

		$postcode = $request->get_param( 'postcode' );
		if ( ! empty( $postcode ) ) {
			$params['postal_code'] = $this->sanitize_string( $postcode );
		}

		try {
			$auth   = new AuthService();
			$client = new Client( \ShipBG\WooCommerce\Core\Plugin::get_api_url(), $auth->get_token() );
			$data   = $client->post( 'geocode', $params );

			$latitude  = isset( $data['latitude'] ) ? (float) $data['latitude'] : null;
			$longitude = isset( $data['longitude'] ) ? (float) $data['longitude'] : null;

			if ( null === $latitude || null === $longitude ) {
				return $this->success_response( array( 'features' => array() ) );
			}

			$resolved = isset( $data['address'] ) && is_string( $data['address'] ) ? trim( $data['address'] ) : '';
			if ( '' === $resolved ) {
				return $this->success_response( array( 'features' => array() ) );
			}
			$display = $resolved;

			return $this->success_response(
				array(
					'features' => array(
						array(
							'geometry'   => array(
								'type'        => 'Point',
								'coordinates' => array( $longitude, $latitude ),
							),
							'properties' => array(
								'name'       => $display,
								'city'       => $params['city'] ?? '',
								'postcode'   => $params['postal_code'] ?? '',
								'country'    => $params['country'] ?? '',
								'provider'   => $data['provider'] ?? null,
								'confidence' => $data['confidence'] ?? null,
							),
						),
					),
				)
			);
		} catch ( ApiException $e ) {
			return $this->success_response( array( 'features' => array() ) );
		}
	}
}
