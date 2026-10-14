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
use ShipBG\WooCommerce\Services\LabelService;
use ShipBG\WooCommerce\Services\ShipmentService;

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
						'id'           => array(
							'required'          => true,
							'type'              => 'string',
							'description'       => __( 'Shipment ID.', 'shipbg-for-woocommerce' ),
							'sanitize_callback' => 'sanitize_text_field',
						),
						'label_format' => array(
							'required'          => false,
							'type'              => 'string',
							'description'       => __( 'Carrier-specific label render for this print (e.g. A4, A6, zpl). Omit to use the account default.', 'shipbg-for-woocommerce' ),
							'sanitize_callback' => 'sanitize_text_field',
						),
						'format'       => array(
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

			$client        = new Client( \ShipBG\WooCommerce\Core\Plugin::get_api_url(), $token );
			$label_service = new LabelService( $client );

			// The backend shipment owns its courier account; sending one from
			// WooCommerce could only ever disagree with it. The label format is
			// different: it is a per-print merchant choice, so it travels.
			$label_format = $this->sanitize_string( $request->get_param( 'label_format' ) );
			$label        = $label_service->generate( $shipment_id, $label_format );
			$order        = $this->resolve_order( $shipment_id );

			// Standalone generation (bulk-created drafts) must leave the order
			// meta as truthful as the chained create+generate path does.
			if ( null !== $order ) {
				// `_shipbg_status = label_generated` is the pre-1.8.3 readiness marker.
				$label_was_ready = ! empty( $order->get_meta( '_shipbg_label_ready' ) )
					|| 'label_generated' === (string) $order->get_meta( '_shipbg_status' );

				ShipmentService::project_lifecycle_meta( $order, $label );
				$order->save();

				// Re-rendering an existing label must not tell the customer again
				// that the parcel has shipped.
				if ( ! $label_was_ready && ! empty( $label['label_ready'] ) ) {
					$label_service->announce_generated( $label, $order, $shipment_id );
				}
			}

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

			$client        = new Client( \ShipBG\WooCommerce\Core\Plugin::get_api_url(), $token );
			$label_service = new LabelService( $client );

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
	 * Look up the WooCommerce order that owns a shipment.
	 *
	 * @since 1.8.3
	 *
	 * @param string $shipment_id ShipBG shipment UUID.
	 *
	 * @return \WC_Order|null Owning order, or null when no order carries the shipment.
	 */
	private function resolve_order( string $shipment_id ): ?\WC_Order {
		$orders = wc_get_orders(
			array(
				'meta_key'   => '_shipbg_shipment_id',
				'meta_value' => $shipment_id,
				'limit'      => 1,
			)
		);

		if ( empty( $orders ) || ! $orders[0] instanceof \WC_Order ) {
			return null;
		}

		return $orders[0];
	}
}
