<?php
/**
 * RatesEndpoint file.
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
use ShipBG\WooCommerce\Services\Money;
use ShipBG\WooCommerce\Services\RateService;

defined( 'ABSPATH' ) || exit;

/**
 * Rates Endpoint class
 *
 * POST /wp-json/shipbg/v1/rates
 *
 * Public endpoint — accessible by checkout guests.
 * Proxies rate calculation to ShipBG API.
 *
 * @since 1.0.0
 */
class RatesEndpoint extends RestController {

	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected $rest_base = 'rates';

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
			'destination_city'         => array(
				'required'          => true,
				'type'              => 'string',
				'description'       => __( 'Destination city name.', 'shipbg-for-woocommerce' ),
				'sanitize_callback' => 'sanitize_text_field',
			),
			'destination_country_code' => array(
				'required'          => false,
				'type'              => 'string',
				'description'       => __( 'Destination country code (ISO 3166-1 alpha-2).', 'shipbg-for-woocommerce' ),
				'sanitize_callback' => 'sanitize_text_field',
			),
			'destination_postal_code'  => array(
				'required'          => false,
				'type'              => 'string',
				'description'       => __( 'Destination postal code.', 'shipbg-for-woocommerce' ),
				'sanitize_callback' => 'sanitize_text_field',
			),
			'weight'                   => array(
				'required'          => true,
				'type'              => 'number',
				'description'       => __( 'Package weight in kg.', 'shipbg-for-woocommerce' ),
				'sanitize_callback' => function ( $value ) {
					return floatval( $value );
				},
				'validate_callback' => function ( $value ) {
					if ( ! is_numeric( $value ) || floatval( $value ) <= 0 ) {
						return new \WP_Error(
							'shipbg_invalid_weight',
							__( 'Weight must be a positive number.', 'shipbg-for-woocommerce' )
						);
					}

					return true;
				},
			),
			'courier'                  => array(
				'required'          => false,
				'type'              => 'string',
				'description'       => __( 'Courier identifier.', 'shipbg-for-woocommerce' ),
				'sanitize_callback' => 'sanitize_text_field',
			),
			'service_type'             => array(
				'required'          => false,
				'type'              => 'string',
				'description'       => __( 'Service type (e.g., door-to-door, door-to-office).', 'shipbg-for-woocommerce' ),
				'sanitize_callback' => 'sanitize_text_field',
			),
		);
	}

	/**
	 * Handle rate calculation request.
	 *
	 * Proxies the calculation to the ShipBG API and returns available rates.
	 *
	 * @param  \WP_REST_Request $request  Full details about the request.
	 * @return \WP_REST_Response|\WP_Error Response object on success, WP_Error on failure.
	 */
	public function create_item( $request ) {
		$params = array(
			'destination_city' => $this->sanitize_string( $request->get_param( 'destination_city' ) ),
			'weight'           => floatval( $request->get_param( 'weight' ) ),
		);

		$postal_code = $request->get_param( 'destination_postal_code' );
		if ( ! empty( $postal_code ) ) {
			$params['destination_postal_code'] = $this->sanitize_string( $postal_code );
		}

		$country_code = $request->get_param( 'destination_country_code' );
		if ( ! empty( $country_code ) ) {
			$params['destination_country_code'] = strtoupper( $this->sanitize_string( $country_code ) );
		}

		$courier = $request->get_param( 'courier' );
		if ( ! empty( $courier ) ) {
			$params['courier'] = $this->sanitize_string( $courier );
		}

		$service_type = $request->get_param( 'service_type' );
		if ( ! empty( $service_type ) ) {
			$params['service_type'] = $this->sanitize_string( $service_type );
		}

		try {
			/**
			 * Filters rate calculation parameters before API call.
			 *
			 * @since 1.0.0
			 *
			 * @param  array  $params  Rate calculation parameters.
			 * @param  \WP_REST_Request  $request  The REST request object.
			 */
			$params = apply_filters( 'shipbg_rates_params', $params, $request );

			$auth  = new AuthService();
			$token = $auth->get_token();

			if ( empty( $token ) ) {
				return $this->error_response(
					'shipbg_not_connected',
					__( 'ShipBG API is not connected.', 'shipbg-for-woocommerce' ),
					503
				);
			}

			$client       = new Client( \ShipBG\WooCommerce\Core\Plugin::get_api_url(), $token );
			$rate_service = new RateService( $client );
			$sender       = array();

			$recipient = array(
				'city'         => $params['destination_city'],
				'country_code' => isset( $params['destination_country_code'] ) ? $params['destination_country_code'] : 'BG',
			);

			if ( isset( $params['destination_postal_code'] ) ) {
				$recipient['postal_code'] = $params['destination_postal_code'];
			}

			$parcel = array(
				'weight' => $params['weight'],
			);

			$options  = array();
			$carriers = null;

			if ( isset( $params['courier'] ) ) {
				$carriers = array( $params['courier'] );
			}

			$result = $rate_service->calculate( $sender, $recipient, $parcel, $options, $carriers, $this->build_order_context() );
			$rates  = isset( $result['rates'] ) ? $result['rates'] : array();

			/**
			 * Filters the rates response from the API.
			 *
			 * @since 1.0.0
			 *
			 * @param  array  $rates  Rate data from API.
			 * @param  array  $params  Rate calculation parameters.
			 * @param  \WP_REST_Request  $request  The REST request object.
			 */
			$rates = apply_filters( 'shipbg_rates_response', $rates, $params, $request );

			return $this->success_response( $rates );
		} catch ( ApiException $e ) {
			return $this->handle_api_exception( $e );
		}
	}
	/**
	 * Build order context from the current WooCommerce cart.
	 *
	 * Collects order_total, product categories, and shipping classes for the active cart.
	 * Returns an empty array when WooCommerce or the cart is unavailable (e.g. REST context).
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed>
	 */
	private function build_order_context(): array {
		if ( ! function_exists( 'WC' ) || WC() === null || ! isset( WC()->cart ) || ! WC()->cart ) {
			return array();
		}

		$cart = WC()->cart;

		if ( ! is_object( $cart ) || ! method_exists( $cart, 'get_cart' ) || ! method_exists( $cart, 'get_cart_contents_total' ) ) {
			return array();
		}

		$categories       = array();
		$shipping_classes = array();

		foreach ( (array) call_user_func( array( $cart, 'get_cart' ) ) as $item ) {
			$terms = function_exists( 'get_the_terms' )
				? call_user_func( 'get_the_terms', (int) $item['product_id'], 'product_cat' )
				: false;

			if ( $terms && ! is_wp_error( $terms ) ) {
				foreach ( $terms as $term ) {
					$categories[] = $term->slug;
				}
			}

			$product = is_array( $item ) ? ( $item['data'] ?? null ) : null;
			if ( $product instanceof \WC_Product ) {
				$shipping_class = $product->get_shipping_class();
				if ( '' !== $shipping_class ) {
					$shipping_classes[] = $shipping_class;
				}
			}
		}

		return array(
			'order_total'              => Money::from_store_amount( call_user_func( array( $cart, 'get_cart_contents_total' ) ) ),
			'product_categories'       => array_values( array_unique( $categories ) ),
			'product_shipping_classes' => array_values( array_unique( $shipping_classes ) ),
			'currency'                 => get_woocommerce_currency(),
		);
	}
}
