<?php
/**
 * TrackingHandler file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Webhooks\Handlers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


use ShipBG\WooCommerce\Services\TrackingService;
use ShipBG\WooCommerce\API\Exceptions\ApiException;

defined( 'ABSPATH' ) || exit;

/**
 * Handles tracking.updated webhook events.
 *
 * Fetches fresh tracking events from the ShipBG API and updates
 * the corresponding WooCommerce order metadata.
 *
 * @since 1.0.0
 */
class TrackingHandler {

	/**
	 * Tracking service instance.
	 *
	 * @var TrackingService|null
	 */
	private $tracking_service;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param TrackingService|null $tracking_service Tracking service for API calls.
	 */
	public function __construct( $tracking_service = null ) {
		$this->tracking_service = $tracking_service;
	}

	/**
	 * Handle a tracking.updated webhook event.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $payload Webhook payload.
	 *
	 * @return void
	 */
	public function handle( $payload ) {
		$data = $this->extract_data( $payload );

		if ( empty( $data ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'ShipBG Webhook: tracking.updated event missing data.' );
			return;
		}

		$order_ref = isset( $data['order_ref'] ) ? (string) $data['order_ref'] : '';

		if ( '' === $order_ref ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'ShipBG Webhook: tracking.updated event missing order_ref.' );
			return;
		}

		$order = $this->find_order_by_ref( $order_ref );

		if ( ! $order ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'ShipBG Webhook: Order not found for order_ref: ' . $order_ref );
			return;
		}

		$shipment_id = isset( $data['shipment_id'] ) ? (string) $data['shipment_id'] : '';

		if ( '' === $shipment_id ) {
			$shipment_id = $order->get_meta( '_shipbg_shipment_id' );
		}

		if ( ! is_string( $shipment_id ) || '' === $shipment_id ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'ShipBG Webhook: No shipment ID available for order_ref: ' . $order_ref );
			return;
		}

		$this->fetch_and_update_tracking( $order, $shipment_id );
	}

	/**
	 * Fetch tracking events from the API and update order meta.
	 *
	 * @since 1.0.0
	 *
	 * @param \WC_Order $order       WooCommerce order.
	 * @param string    $shipment_id ShipBG shipment UUID.
	 *
	 * @return void
	 */
	private function fetch_and_update_tracking( $order, $shipment_id ) {
		if ( null === $this->tracking_service ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'ShipBG Webhook: TrackingService unavailable, cannot fetch events.' );
			return;
		}

		try {
			$events = $this->tracking_service->get_events( $shipment_id );
			$this->tracking_service->update_order_from_tracking( $order, $events );
		} catch ( ApiException $exception ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'ShipBG Webhook: Failed to fetch tracking for ' . $shipment_id . ': ' . $exception->getMessage() );
		}
	}

	/**
	 * Extract the data object from a webhook payload.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $payload Full webhook payload.
	 *
	 * @return array<string, mixed>
	 */
	private function extract_data( $payload ) {
		if ( ! is_array( $payload ) ) {
			return array();
		}

		if ( isset( $payload['data'] ) && is_array( $payload['data'] ) ) {
			return $payload['data'];
		}

		return $payload;
	}

	/**
	 * Find a WooCommerce order by its ShipBG order reference.
	 *
	 * @since 1.0.0
	 *
	 * @param string $order_ref The order reference from the webhook payload.
	 *
	 * @return \WC_Order|null
	 */
	private function find_order_by_ref( $order_ref ) {
		$orders = wc_get_orders(
			array(
				'meta_key'   => '_shipbg_order_ref', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => $order_ref, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'limit'      => 1,
			)
		);

		if ( ! empty( $orders ) && is_array( $orders ) ) {
			return $orders[0];
		}

		return null;
	}
}
