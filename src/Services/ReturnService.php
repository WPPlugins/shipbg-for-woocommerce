<?php
/**
 * ReturnService file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Services;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


defined( 'ABSPATH' ) || exit;

use ShipBG\WooCommerce\API\Client;
use ShipBG\WooCommerce\API\Exceptions\ApiException;

/**
 * Return shipment management service.
 *
 * Provides CRUD operations for return shipments via the ShipBG API,
 * plus WooCommerce order integration for storing return data in order meta.
 *
 * Returns must be explicitly initiated by the admin — no auto-creation.
 *
 * Hooks:
 * - Filter `shipbg_return_data`: Modify return request data before API call.
 * - Action `shipbg_return_created`: Fires after successful return creation with return data and order.
 *
 * @since 1.0.0
 */
class ReturnService {

	/**
	 * Order meta key for the ShipBG return ID.
	 *
	 * @var string
	 */
	const META_RETURN_ID = '_shipbg_return_id';

	/**
	 * Order meta key for the return tracking code.
	 *
	 * @var string
	 */
	const META_RETURN_TRACKING_CODE = '_shipbg_return_tracking_code';

	/**
	 * Order meta key for the return label URL.
	 *
	 * @var string
	 */
	const META_RETURN_LABEL_URL = '_shipbg_return_label_url';

	/**
	 * API client instance.
	 *
	 * @var Client
	 */
	private $client;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param Client $client API client instance.
	 */
	public function __construct( Client $client ) {
		$this->client = $client;
	}

	/**
	 * Create a return shipment via the ShipBG API.
	 *
	 * Sends a return request to POST /shipments/{shipment_id}/return.
	 *
	 * @since 1.0.0
	 *
	 * @param string $shipment_id ShipBG shipment UUID to create return for.
	 * @param string $reason      Reason for the return.
	 * @param string $notes       Optional additional notes.
	 *
	 * @return array<string, mixed> Created return data from the API (id, tracking_code, label_url, status).
	 *
	 * @throws ApiException|\InvalidArgumentException If the API request fails or input is invalid.
	 */
	public function create_return( $shipment_id, $reason, $notes = '' ) {
		if ( empty( $shipment_id ) ) {
			throw new \InvalidArgumentException(
				esc_html__( 'Shipment ID is required to create a return.', 'shipbg-for-woocommerce' )
			);
		}

		if ( empty( $reason ) ) {
			throw new \InvalidArgumentException(
				esc_html__( 'Return reason is required.', 'shipbg-for-woocommerce' )
			);
		}

		$data = array(
			'reason' => (string) $reason,
		);

		if ( ! empty( $notes ) ) {
			$data['notes'] = (string) $notes;
		}

		/**
		 * Filters return request data before sending to the ShipBG API.
		 *
		 * Allows modification of return parameters before the API call.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, mixed> $data        Return data to send.
		 * @param string               $shipment_id The shipment UUID.
		 *
		 * @return array<string, mixed> Modified return data.
		 */
		$data = apply_filters( 'shipbg_return_data', $data, $shipment_id );

		$response = $this->client->post( '/shipments/' . $shipment_id . '/returns', $data, array( 'idempotent' => true ) );

		return isset( $response['data'] ) ? $response['data'] : $response;
	}

	/**
	 * List return shipments from the ShipBG API with optional filters.
	 *
	 * Returns paginated return data including links and meta.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $filters Query filters (shipment_id, status, page, per_page, etc.).
	 *
	 * @return array<string, mixed> Paginated response with data, links, and meta keys.
	 *
	 * @throws ApiException If the API request fails.
	 */
	public function list_returns( array $filters = array() ) {
		return $this->client->get_paginated( '/returns', $filters );
	}

	/**
	 * Get a return by ID from the ShipBG API.
	 *
	 * @since 1.0.0
	 *
	 * @param string $return_id ShipBG return UUID.
	 *
	 * @return array<string, mixed> Return data from the API.
	 *
	 * @throws ApiException If the API request fails.
	 */
	public function get_return( $return_id ) {
		$response = $this->client->get( '/returns/' . $return_id );

		return isset( $response['data'] ) ? $response['data'] : $response;
	}

	/**
	 * Get the return label PDF from the ShipBG API.
	 *
	 * Returns the raw label response which may be a PDF binary or a URL.
	 * The caller is responsible for handling the response appropriately
	 * (e.g., streaming PDF to browser or redirecting to URL).
	 *
	 * @since 1.0.0
	 *
	 * @param string $return_id ShipBG return UUID.
	 *
	 * @return array<string, mixed> Label response data (may contain url or raw content).
	 *
	 * @throws ApiException If the API request fails.
	 */
	public function get_return_label( $return_id ) {
		$response = $this->client->get( '/returns/' . $return_id . '/label' );

		return isset( $response['data'] ) ? $response['data'] : $response;
	}

	/**
	 * Create a return shipment from a WooCommerce order.
	 *
	 * Higher-level method that reads the shipment ID from order meta,
	 * creates a return via the API, and stores the return data in order meta.
	 * Also adds an order note with the return tracking code.
	 *
	 * This must be called explicitly by the admin — no auto-creation.
	 *
	 * @since 1.0.0
	 *
	 * @param \WC_Order $order  WooCommerce order instance.
	 * @param string    $reason Reason for the return.
	 * @param string    $notes  Optional additional notes.
	 *
	 * @return array<string, mixed> Created return data from the API.
	 *
	 * @throws ApiException|\InvalidArgumentException If the API request fails or no shipment found.
	 */
	public function create_return_from_order( \WC_Order $order, $reason, $notes = '' ) {
		$shipment_id = $order->get_meta( ShipmentService::META_SHIPMENT_ID );

		if ( empty( $shipment_id ) ) {
			throw new \InvalidArgumentException(
				sprintf(
					/* translators: %s: WooCommerce order number. */
					esc_html__( 'No shipment found for order #%s. A shipment must exist before creating a return.', 'shipbg-for-woocommerce' ),
					esc_html( (string) $order->get_order_number() )
				)
			);
		}

		$return_data = $this->create_return( $shipment_id, $reason, $notes );

		// Store return data in order meta.
		if ( ! empty( $return_data['id'] ) ) {
			$order->update_meta_data( self::META_RETURN_ID, $return_data['id'] );
		}

		if ( ! empty( $return_data['tracking_code'] ) ) {
			$order->update_meta_data( self::META_RETURN_TRACKING_CODE, $return_data['tracking_code'] );
		}

		// The backend's label_url is never a carrier-hosted URL (issue #276) and
		// the label is served through the proxy route built from the return id,
		// so there is nothing to stamp here. META_RETURN_LABEL_URL is kept for
		// reading, exporting and erasing meta written by pre-1.8.3 releases.

		$order->save();

		// Add order note with return tracking code.
		$tracking_code = ! empty( $return_data['tracking_code'] ) ? $return_data['tracking_code'] : '';

		$order->add_order_note(
			sprintf(
				/* translators: %s: Return tracking code. */
				__( 'Return shipment created. Return tracking: %s', 'shipbg-for-woocommerce' ),
				$tracking_code
			)
		);

		/**
		 * Fires after a return shipment is created from an order.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, mixed> $return_data The created return data from the API.
		 * @param \WC_Order            $order       The WooCommerce order.
		 * @param string               $shipment_id The original shipment UUID.
		 */
		do_action( 'shipbg_return_created', $return_data, $order, $shipment_id );

		return $return_data;
	}

	/**
	 * Check if an order already has a return shipment.
	 *
	 * @since 1.0.0
	 *
	 * @param \WC_Order $order WooCommerce order instance.
	 *
	 * @return bool True if order has a return ID stored in meta.
	 */
	public function order_has_return( \WC_Order $order ) {
		$return_id = $order->get_meta( self::META_RETURN_ID );

		return ! empty( $return_id );
	}

	/**
	 * Get return data stored in order meta.
	 *
	 * Returns the locally cached return data from order meta without
	 * making API calls. Useful for template rendering.
	 *
	 * @since 1.0.0
	 *
	 * @param \WC_Order $order WooCommerce order instance.
	 *
	 * @return array<string, string> Return data with id, tracking_code, and label_url keys.
	 */
	public function get_order_return_data( \WC_Order $order ) {
		return array(
			'id'            => (string) $order->get_meta( self::META_RETURN_ID ),
			'tracking_code' => (string) $order->get_meta( self::META_RETURN_TRACKING_CODE ),
			'label_url'     => (string) $order->get_meta( self::META_RETURN_LABEL_URL ),
		);
	}
}
