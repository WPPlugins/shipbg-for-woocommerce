<?php
/**
 * TrackingHandler file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Webhooks\Handlers;

use ShipBG\WooCommerce\API\Exceptions\ApiException;
use ShipBG\WooCommerce\Services\TrackingService;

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

	use ResolvesWebhookOrder;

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

		$shipment_id = isset( $data['shipment_id'] ) ? (string) $data['shipment_id'] : '';
		$event       = isset( $data['event'] ) && is_array( $data['event'] ) ? $data['event'] : array();
		$status      = isset( $event['status'] ) && is_string( $event['status'] ) ? $event['status'] : '';

		if ( '' === $shipment_id || '' === $status ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'ShipBG Webhook: tracking.updated event missing shipment_id or event.status.' );
			return;
		}

		$order = $this->find_order_by_shipment_id( $shipment_id );

		if ( ! $order ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'ShipBG Webhook: Order not found for shipment_id: ' . $shipment_id );
			return;
		}

		$this->fetch_and_update_tracking( $order, $shipment_id, $status );
	}

	/**
	 * Fetch tracking events from the API and update order meta.
	 *
	 * @since 1.0.0
	 *
	 * @param \WC_Order $order         WooCommerce order.
	 * @param string    $shipment_id   ShipBG shipment UUID.
	 * @param string    $latest_status Authoritative tracking status from the webhook.
	 *
	 * @return void
	 */
	private function fetch_and_update_tracking( $order, $shipment_id, $latest_status ) {
		if ( null === $this->tracking_service ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'ShipBG Webhook: TrackingService unavailable, cannot fetch events.' );
			return;
		}

		try {
			$events = $this->tracking_service->get_events( $shipment_id );
			$this->tracking_service->update_order_from_tracking( $order, $events, $latest_status, 'webhook' );
		} catch ( ApiException $exception ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'ShipBG Webhook: Failed to fetch tracking for ' . $shipment_id . ': ' . $exception->getMessage() );
		}
	}
}
