<?php
/**
 * LabelEndpoint file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\API\Endpoints;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


use ShipBG\WooCommerce\API\Exceptions\ApiException;
use ShipBG\WooCommerce\API\RestController;
use ShipBG\WooCommerce\API\Client;
use ShipBG\WooCommerce\Services\AuthService;
use ShipBG\WooCommerce\Services\CarrierService;
use ShipBG\WooCommerce\Services\LabelService;

defined( 'ABSPATH' ) || exit;

/**
 * Label Endpoint class
 *
 * POST /wp-json/shipbg/v1/shipments/{id}/generate-label — Generate a shipping label.
 * GET  /wp-json/shipbg/v1/shipments/{id}/label — Get label download URL.
 *
 * Requires WooCommerce admin permissions.
 *
 * @since 1.0.0
 */
class LabelEndpoint extends RestController {

	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected $rest_base = 'shipments';

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\w-]+)/generate-label',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'generate_label' ),
					'permission_callback' => array( $this, 'check_admin_permission' ),
					'args'                => array(
						'id'                 => array(
							'required'          => true,
							'type'              => 'string',
							'description'       => __( 'Shipment ID.', 'shipbg-for-woocommerce' ),
							'sanitize_callback' => 'sanitize_text_field',
						),
						'format'             => array(
							'required'          => false,
							'type'              => 'string',
							'default'           => 'pdf',
							'description'       => __( 'Label format (pdf or zpl).', 'shipbg-for-woocommerce' ),
							'sanitize_callback' => 'sanitize_text_field',
							'validate_callback' => function ( $value ) {
								$allowed = array( 'pdf', 'zpl' );
								if ( ! in_array( $value, $allowed, true ) ) {
									return new \WP_Error(
										'shipbg_invalid_format',
										/* translators: %s: Allowed formats */
										sprintf( __( 'Format must be one of: %s.', 'shipbg-for-woocommerce' ), implode( ', ', $allowed ) )
									);
								}
								return true;
							},
						),
						'carrier_account_id' => array(
							'required'          => false,
							'type'              => 'string',
							'description'       => __( 'Carrier account UUID.', 'shipbg-for-woocommerce' ),
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\w-]+)/label',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_label' ),
					'permission_callback' => array( $this, 'check_admin_permission' ),
					'args'                => array(
						'id'       => array(
							'required'          => true,
							'type'              => 'string',
							'description'       => __( 'Shipment ID.', 'shipbg-for-woocommerce' ),
							'sanitize_callback' => 'sanitize_text_field',
						),
						'download' => array(
							'required'    => false,
							'type'        => 'boolean',
							'default'     => false,
							'description' => __( 'Stream the label PDF directly instead of returning JSON.', 'shipbg-for-woocommerce' ),
						),
						'inline'   => array(
							'required'    => false,
							'type'        => 'boolean',
							'default'     => false,
							'description' => __( 'Display the label inline in the browser instead of as an attachment.', 'shipbg-for-woocommerce' ),
						),
					),
				),
			)
		);
	}

	/**
	 * Handle label generation request.
	 *
	 * Generates a shipping label for the specified shipment via ShipBG API.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 *
	 * @return \WP_REST_Response|\WP_Error Response object on success, WP_Error on failure.
	 */
	public function generate_label( $request ) {
		$shipment_id = $this->sanitize_string( $request->get_param( 'id' ) );
		$format      = $this->sanitize_string( $request->get_param( 'format' ) );

		if ( empty( $format ) ) {
			$format = 'pdf';
		}

		try {
			/**
			 * Fires before label generation.
			 *
			 * @since 1.0.0
			 *
			 * @param string $shipment_id The shipment ID.
			 * @param string $format      The label format.
			 */
			do_action( 'shipbg_before_generate_label', $shipment_id, $format );

			$auth  = new AuthService();
			$token = $auth->get_token();

			if ( empty( $token ) ) {
				return $this->error_response(
					'shipbg_not_connected',
					__( 'ShipBG API is not connected.', 'shipbg-for-woocommerce' ),
					503
				);
			}

			$client          = new Client( \ShipBG\WooCommerce\Core\Plugin::get_api_url(), $token );
			$carrier_service = new CarrierService( $client );
			$label_service   = new LabelService( $client, $carrier_service );

			$carrier_account_id = $this->sanitize_string( $request->get_param( 'carrier_account_id' ) );

			// If not provided in the request, resolve from order meta.
			if ( empty( $carrier_account_id ) ) {
				$carrier_account_id = $this->resolve_carrier_account_id( $shipment_id );
			}

			if ( empty( $carrier_account_id ) ) {
				return $this->error_response(
					'shipbg_missing_carrier_account',
					__( 'Could not determine carrier account. Please select a carrier account.', 'shipbg-for-woocommerce' ),
					422
				);
			}

			$label = $label_service->generate( $shipment_id, $carrier_account_id );

			/**
			 * Fires after successful label generation.
			 *
			 * @since 1.0.0
			 *
			 * @param array  $label       The label data.
			 * @param string $shipment_id The shipment ID.
			 */
			do_action( 'shipbg_after_generate_label', $label, $shipment_id );

			return $this->success_response( $label, 201 );
		} catch ( ApiException $e ) {
			return $this->handle_api_exception( $e );
		}
	}

	/**
	 * Handle get label request.
	 *
	 * Returns the label download URL for a shipment.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 *
	 * @return \WP_REST_Response|\WP_Error Response object on success, WP_Error on failure.
	 */
	public function get_label( $request ) {
		$shipment_id = $this->sanitize_string( $request->get_param( 'id' ) );
		$download    = (bool) $request->get_param( 'download' );
		$inline      = (bool) $request->get_param( 'inline' );

		try {
			$auth  = new AuthService();
			$token = $auth->get_token();

			if ( empty( $token ) ) {
				return $this->error_response(
					'shipbg_not_connected',
					__( 'ShipBG API is not connected.', 'shipbg-for-woocommerce' ),
					503
				);
			}

			$client          = new Client( \ShipBG\WooCommerce\Core\Plugin::get_api_url(), $token );
			$carrier_service = new CarrierService( $client );
			$label_service   = new LabelService( $client, $carrier_service );

			if ( $download ) {
				$label_service->download_label( $shipment_id, 'pdf', $inline );
			}

			$label = $label_service->get_label_url( $shipment_id );

			return $this->success_response( $label );
		} catch ( ApiException $e ) {
			return $this->handle_api_exception( $e );
		}
	}

	/**
	 * Resolve the carrier account ID from order meta.
	 *
	 * Looks up the WooCommerce order associated with the given shipment ID
	 * via `_shipbg_shipment_id` order meta, then reads `_shipbg_carrier_account_id`.
	 *
	 * @since 1.0.0
	 *
	 * @param string $shipment_id ShipBG shipment UUID.
	 *
	 * @return string Carrier account UUID, or empty string if not found.
	 */
	private function resolve_carrier_account_id( string $shipment_id ): string {
		$orders = wc_get_orders(
			array(
				'meta_key'   => '_shipbg_shipment_id',
				'meta_value' => $shipment_id,
				'limit'      => 1,
			)
		);

		if ( empty( $orders ) ) {
			return '';
		}

		$order = $orders[0];

		return (string) $order->get_meta( '_shipbg_carrier_account_id' );
	}
}
