<?php
/**
 * TrackingService file.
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
use ShipBG\WooCommerce\API\Exceptions\NotFoundException;

/**
 * Shipment tracking service.
 *
 * Provides tracking event retrieval from the ShipBG API and
 * projects backend tracking data into WooCommerce order metadata.
 *
 * Hooks:
 * - Filter `shipbg_tracking_events`: Modify events before display.
 * - Filter `shipbg_tracking_status_label`: Customize status labels.
 * - Action `shipbg_tracking_status_changed`: Fires when tracking status changes.
 * - Action `shipbg_tracking_refreshed`: Fires when saved tracking events changed.
 *
 * @since 1.0.0
 */
class TrackingService {

	/**
	 * Order meta key for tracking events.
	 *
	 * @var string
	 */
	const META_TRACKING_EVENTS = '_shipbg_tracking_events';

	/**
	 * Order meta key for latest tracking status.
	 *
	 * @var string
	 */
	const META_TRACKING_STATUS = '_shipbg_tracking_status';

	/**
	 * Order meta key for the tracking code.
	 *
	 * @var string
	 */
	const META_TRACKING_CODE = '_shipbg_tracking_code';

	/**
	 * Tracking status map: API status => English label.
	 *
	 * Based on the ShipBG Integration Guide shipment status enum.
	 *
	 * @var array<string, string>
	 */
	const STATUS_LABELS_EN = array(
		'registered'       => 'Registered',
		'accepted'         => 'Accepted by carrier',
		'picked_up'        => 'Picked up',
		'in_transit'       => 'In transit',
		'out_for_delivery' => 'Out for delivery',
		'delivered'        => 'Delivered',
		'returned'         => 'Returned to sender',
		'failed_delivery'  => 'Delivery attempt failed',
		'cancelled'        => 'Cancelled',
	);

	/**
	 * Tracking status map: API status => Bulgarian label.
	 *
	 * @var array<string, string>
	 */
	const STATUS_LABELS_BG = array(
		'registered'       => 'Регистрирана',
		'accepted'         => 'Приета',
		'picked_up'        => 'Взета',
		'in_transit'       => 'На път',
		'out_for_delivery' => 'За доставка',
		'delivered'        => 'Доставена',
		'returned'         => 'Върната',
		'failed_delivery'  => 'Неуспешна доставка',
		'cancelled'        => 'Отменена',
	);

	/**
	 * API client instance.
	 *
	 * @var Client
	 */
	private $client;

	/**
	 * Constructor.
	 *
	 * @param Client $client API client instance.
	 */
	public function __construct( Client $client ) {
		$this->client = $client;
	}

	/**
	 * Get tracking events for a shipment.
	 *
	 * Calls GET /shipments/{shipment_id}/tracking-events on the ShipBG API and
	 * returns the array of tracking event data. The backend wraps results in
	 * a paginated envelope ({data: [...], meta: {cursor, has_more, count}});
	 * this method unwraps that envelope and returns just the event array.
	 *
	 * @since 1.0.0
	 *
	 * @param string $shipment_id ShipBG shipment UUID.
	 *
	 * @return array<int, array<string, mixed>> Array of tracking event data.
	 *
	 * @throws ApiException If the API request fails or pagination is incomplete.
	 */
	public function get_events( string $shipment_id ): array {
		$endpoint = '/shipments/' . rawurlencode( $shipment_id ) . '/tracking-events';
		$query    = array( 'limit' => 100 );
		$events   = array();

		do {
			$page      = $this->client->get_paginated( $endpoint, $query );
			$page_data = $page['data'] ?? null;
			$meta      = $page['meta'] ?? null;

			if ( ! is_array( $page_data ) || ! is_array( $meta ) ) {
				throw new ApiException( 'Tracking history pagination metadata is missing.' );
			}

			$events   = array_merge( $events, $page_data );
			$has_more = true === ( $meta['has_more'] ?? false );

			if ( $has_more ) {
				$cursor = $meta['cursor'] ?? null;
				if ( ! is_string( $cursor ) || '' === $cursor ) {
					throw new ApiException( 'Tracking history cursor is missing.' );
				}

				$query['cursor'] = $cursor;
			}
		} while ( $has_more );

		/**
		 * Filters tracking events before display.
		 *
		 * Allows developers to modify, filter, or enrich tracking events
		 * before they are returned to the caller.
		 *
		 * @since 1.0.0
		 *
		 * @param array<int, array<string, mixed>> $events      Array of tracking events.
		 * @param string                           $shipment_id The ShipBG shipment UUID.
		 */
		return apply_filters( 'shipbg_tracking_events', $events, $shipment_id );
	}

	/**
	 * Trigger a live carrier poll for a shipment, then return its full event
	 * timeline. Backs the on-demand "refresh tracking" button so the merchant
	 * sees fresh status without waiting for the backend's scheduled poll.
	 *
	 * @param string $shipment_id ShipBG shipment UUID.
	 *
	 * @return array<int, array<string, mixed>> Array of tracking event data.
	 *
	 * @throws NotFoundException If the shipment is not found.
	 */
	public function refresh_events( string $shipment_id ): array {
		$this->client->post( '/shipments/' . rawurlencode( $shipment_id ) . '/tracking:refresh' );

		return $this->get_events( $shipment_id );
	}

	/**
	 * Get tracking events for a WooCommerce order.
	 *
	 * Reads the shipment ID from order meta and fetches tracking events.
	 * Returns an empty array if the order has no shipment ID.
	 *
	 * @since 1.0.0
	 *
	 * @param \WC_Order $order WooCommerce order instance.
	 *
	 * @return array<int, array<string, mixed>> Array of tracking events.
	 *
	 * @throws ApiException If the API request fails.
	 */
	public function get_tracking_for_order( \WC_Order $order ): array {
		$shipment_id = $order->get_meta( '_shipbg_shipment_id' );

		if ( ! is_string( $shipment_id ) || '' === $shipment_id ) {
			return array();
		}

		return $this->get_events( $shipment_id );
	}

	/**
	 * Update WooCommerce order meta from tracking events.
	 *
	 * Stores tracking events and the backend-provided status in order meta.
	 * Fires the `shipbg_tracking_status_changed` action when the status changes.
	 *
	 * @since 1.0.0
	 *
	 * @param \WC_Order                        $order         WooCommerce order instance.
	 * @param array<int, array<string, mixed>> $events        Tracking events from the API.
	 * @param string                           $latest_status Authoritative status from the webhook event.
	 * @param string                           $source        What produced the events: `refresh` or `webhook`.
	 *
	 * @return void
	 */
	public function update_order_from_tracking( \WC_Order $order, array $events, string $latest_status, string $source ): void {
		$old_status = $order->get_meta( self::META_TRACKING_STATUS );
		$old_events = $order->get_meta( self::META_TRACKING_EVENTS );

		if ( ! is_string( $old_status ) ) {
			$old_status = '';
		}

		$order->update_meta_data( self::META_TRACKING_EVENTS, $events );
		$order->update_meta_data( self::META_TRACKING_STATUS, $latest_status );
		$order->save();

		if ( $old_events !== $events && ! ( array() === $events && ! $old_events ) ) {
			/**
			 * Fires after tracking events were fetched and saved on an order, and
			 * only when the saved events differ from the ones stored before. The
			 * events and the tracking status are already saved on the order.
			 *
			 * @since 1.10.0
			 *
			 * @param \WC_Order                        $order       The WooCommerce order.
			 * @param string                           $shipment_id ShipBG shipment UUID of the order.
			 * @param array<int, array<string, mixed>> $events      The saved tracking events, newest first.
			 * @param string                           $source      `refresh` (admin/customer timeline refresh)
			 *                                                      or `webhook` (tracking webhook).
			 */
			do_action( 'shipbg_tracking_refreshed', $order, (string) $order->get_meta( ShipmentService::META_SHIPMENT_ID ), $events, $source );
		}

		if ( '' !== $latest_status && $latest_status !== $old_status ) {
			/**
			 * Fires when the tracking status changes for an order.
			 *
			 * @since 1.0.0
			 *
			 * @param string    $old_status Previous tracking status.
			 * @param string    $new_status New tracking status.
			 * @param \WC_Order $order      The WooCommerce order instance.
			 */
			do_action( 'shipbg_tracking_status_changed', $old_status, $latest_status, $order );
		}
	}

	/**
	 * Persist the latest tracking projection from a freshly fetched timeline.
	 *
	 * The backend returns events newest-first, so the first event carries the
	 * current status. Used by the tracking read/refresh endpoints so the
	 * order-list projection stays correct on stores where webhook delivery is
	 * not configured — without this the webhook handler is the only writer.
	 *
	 * An empty timeline or an event without a status persists nothing: an
	 * absent carrier update is not a value and must not blank an existing
	 * projection.
	 *
	 * @since 1.8.5
	 *
	 * @param \WC_Order                        $order  WooCommerce order instance.
	 * @param array<int, array<string, mixed>> $events Tracking events from the API, newest first.
	 * @param string                           $source What produced the events: `refresh` or `webhook`.
	 *
	 * @return void
	 */
	public function project_latest_from_events( \WC_Order $order, array $events, string $source ): void {
		if ( array() === $events ) {
			return;
		}

		$latest_status = isset( $events[0]['status'] ) && is_string( $events[0]['status'] )
			? $events[0]['status']
			: '';

		if ( '' === $latest_status ) {
			return;
		}

		$this->update_order_from_tracking( $order, $events, $latest_status, $source );
	}

	/**
	 * Get a human-readable label for a tracking status.
	 *
	 * Returns the label in the specified locale. Supports 'en' (English)
	 * and 'bg' (Bulgarian). Unverified statuses return an empty marker while
	 * their exact carrier description remains visible.
	 *
	 * @since 1.0.0
	 *
	 * @param string $status Tracking status string from the API.
	 * @param string $locale Locale code: 'en' or 'bg'. Default 'en'.
	 *
	 * @return string Human-readable status label.
	 */
	public function get_status_label( string $status, string $locale = 'en' ): string {
		return self::status_label( $status, $locale );
	}

	/**
	 * Get the filtered status label without a service instance.
	 *
	 * Shared by get_status_label() and callers that have no API client, such
	 * as the order-note handler, so every surface applies the same filter.
	 *
	 * @since 1.10.0
	 *
	 * @param string $status Tracking status string from the API.
	 * @param string $locale Locale code: 'en' or 'bg'.
	 *
	 * @return string Human-readable status label, or '' for an unverified status.
	 */
	public static function status_label( string $status, string $locale ): string {
		$labels = 'bg' === $locale ? self::STATUS_LABELS_BG : self::STATUS_LABELS_EN;
		$label  = $labels[ $status ] ?? '';

		/**
		 * Filters the human-readable tracking status label.
		 *
		 * Allows developers to customize status labels for display.
		 *
		 * @since 1.0.0
		 *
		 * @param string $label  The human-readable label.
		 * @param string $status The raw API status string.
		 * @param string $locale The locale code ('en' or 'bg').
		 */
		return apply_filters( 'shipbg_tracking_status_label', $label, $status, $locale );
	}

	/**
	 * Get all supported tracking statuses with labels.
	 *
	 * @since 1.0.0
	 *
	 * @param string $locale Locale code: 'en' or 'bg'. Default 'en'.
	 *
	 * @return array<string, string> Map of status slug to label.
	 */
	public function get_all_status_labels( string $locale = 'en' ): array {
		return 'bg' === $locale ? self::STATUS_LABELS_BG : self::STATUS_LABELS_EN;
	}
}
