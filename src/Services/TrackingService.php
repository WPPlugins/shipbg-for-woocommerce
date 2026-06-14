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
 * synchronizes tracking data with WooCommerce order metadata.
 *
 * Hooks:
 * - Filter `shipbg_tracking_events`: Modify events before display.
 * - Filter `shipbg_tracking_status_label`: Customize status labels.
 * - Filter `shipbg_auto_complete_on_delivery`: Enable auto-complete on delivery (default: false).
 * - Action `shipbg_tracking_status_changed`: Fires when tracking status changes.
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
	 * Shipment status map: API status => English label.
	 *
	 * Based on the ShipBG Integration Guide shipment status enum.
	 *
	 * @var array<string, string>
	 */
	const STATUS_LABELS_EN = array(
		'pending'          => 'Pending',
		'registered'       => 'Registered with carrier',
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
	 * Shipment status map: API status => Bulgarian label.
	 *
	 * @var array<string, string>
	 */
	const STATUS_LABELS_BG = array(
		'pending'          => 'Изчакване',
		'registered'       => 'Регистрирана при куриера',
		'accepted'         => 'Приета от куриер',
		'picked_up'        => 'Взета',
		'in_transit'       => 'В транзит',
		'out_for_delivery' => 'За доставка',
		'delivered'        => 'Доставена',
		'returned'         => 'Върната на подател',
		'failed_delivery'  => 'Неуспешен опит за доставка',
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
	 * @throws ApiException      If the API request fails.
	 * @throws NotFoundException If the shipment is not found.
	 */
	public function get_events( string $shipment_id ): array {
		$response = $this->client->get( '/shipments/' . rawurlencode( $shipment_id ) . '/tracking-events' );

		// Paginated envelope: data array of events plus meta with cursor, has_more, count.
		if ( isset( $response['data'] ) && is_array( $response['data'] ) ) {
			$events = $response['data'];
		} elseif ( isset( $response['events'] ) && is_array( $response['events'] ) ) {
			$events = $response['events'];
		} else {
			$events = is_array( $response ) ? $response : array();
		}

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
		$response = $this->client->post( '/shipments/' . rawurlencode( $shipment_id ) . '/tracking:refresh' );

		// Same paginated envelope as get_events: data array of events.
		if ( isset( $response['data'] ) && is_array( $response['data'] ) ) {
			$events = $response['data'];
		} elseif ( isset( $response['events'] ) && is_array( $response['events'] ) ) {
			$events = $response['events'];
		} else {
			$events = is_array( $response ) ? $response : array();
		}

		/** This filter is documented in this class's get_events() method. */
		return apply_filters( 'shipbg_tracking_events', $events, $shipment_id );
	}

	/**
	 * Get the latest tracking status for a shipment.
	 *
	 * Fetches all events and returns the status string from the
	 * most recent event, or an empty string if no events exist.
	 *
	 * @since 1.0.0
	 *
	 * @param string $shipment_id ShipBG shipment UUID.
	 *
	 * @return string Latest status string, or empty string if unavailable.
	 *
	 * @throws ApiException If the API request fails.
	 */
	public function get_latest_status( string $shipment_id ): string {
		$events = $this->get_events( $shipment_id );

		if ( empty( $events ) ) {
			return '';
		}

		$latest = end( $events );

		if ( ! is_array( $latest ) || ! isset( $latest['status'] ) ) {
			return '';
		}

		return (string) $latest['status'];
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
	 * Stores tracking events and the latest status in order meta.
	 * Fires the `shipbg_tracking_status_changed` action when the status changes.
	 *
	 * If the new status is `delivered`, optionally auto-completes the WooCommerce
	 * order (disabled by default, controlled by the `shipbg_auto_complete_on_delivery` filter).
	 *
	 * If the new status is `returned`, adds an order note.
	 *
	 * @since 1.0.0
	 *
	 * @param \WC_Order                        $order  WooCommerce order instance.
	 * @param array<int, array<string, mixed>> $events Tracking events from the API.
	 *
	 * @return void
	 */
	public function update_order_from_tracking( \WC_Order $order, array $events ): void {
		$old_status = $order->get_meta( self::META_TRACKING_STATUS );

		if ( ! is_string( $old_status ) ) {
			$old_status = '';
		}

		// Determine latest status from events.
		$new_status = '';
		if ( ! empty( $events ) ) {
			$latest = end( $events );
			if ( is_array( $latest ) && isset( $latest['status'] ) ) {
				$new_status = (string) $latest['status'];
			}
		}

		// Store events and status in order meta.
		$order->update_meta_data( self::META_TRACKING_EVENTS, $events );
		$order->update_meta_data( self::META_TRACKING_STATUS, $new_status );
		$order->save();

		// Fire status changed action when status differs.
		if ( '' !== $new_status && $new_status !== $old_status ) {
			/**
			 * Fires when the tracking status changes for an order.
			 *
			 * @since 1.0.0
			 *
			 * @param string    $old_status Previous tracking status.
			 * @param string    $new_status New tracking status.
			 * @param \WC_Order $order      The WooCommerce order instance.
			 */
			do_action( 'shipbg_tracking_status_changed', $old_status, $new_status, $order );

			// Handle delivered status.
			if ( 'delivered' === $new_status ) {
				$this->handle_delivered_status( $order );
			}

			// Handle returned status.
			if ( 'returned' === $new_status ) {
				$this->handle_returned_status( $order );
			}
		}
	}

	/**
	 * Get a human-readable label for a tracking status.
	 *
	 * Returns the label in the specified locale. Supports 'en' (English)
	 * and 'bg' (Bulgarian). Falls back to the raw status string if
	 * no label is found.
	 *
	 * @since 1.0.0
	 *
	 * @param string $status Tracking status string from the API.
	 * @param string $locale Locale code: 'en' or 'bg'. Default 'en'.
	 *
	 * @return string Human-readable status label.
	 */
	public function get_status_label( string $status, string $locale = 'en' ): string {
		$labels = 'bg' === $locale ? self::STATUS_LABELS_BG : self::STATUS_LABELS_EN;
		$label  = $labels[ $status ] ?? $status;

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

	/**
	 * Handle delivered status for an order.
	 *
	 * Optionally auto-completes the WooCommerce order. This behaviour
	 * is disabled by default and must be explicitly enabled via the
	 * `shipbg_auto_complete_on_delivery` filter.
	 *
	 * @since 1.0.0
	 *
	 * @param \WC_Order $order WooCommerce order instance.
	 *
	 * @return void
	 */
	private function handle_delivered_status( \WC_Order $order ): void {
		/**
		 * Filters whether to auto-complete orders on delivery.
		 *
		 * Return true to automatically set the WooCommerce order status
		 * to 'completed' when tracking shows delivery. Default: false.
		 *
		 * @since 1.0.0
		 *
		 * @param bool      $auto_complete Whether to auto-complete. Default false.
		 * @param \WC_Order $order         The WooCommerce order instance.
		 */
		$auto_complete = apply_filters( 'shipbg_auto_complete_on_delivery', false, $order );

		if ( $auto_complete ) {
			$order->update_status(
				'completed',
				__( 'Order auto-completed: shipment delivered (ShipBG tracking).', 'shipbg-for-woocommerce' )
			);
		}
	}

	/**
	 * Handle returned status for an order.
	 *
	 * Adds an order note informing the merchant that the shipment
	 * has been returned to sender.
	 *
	 * @since 1.0.0
	 *
	 * @param \WC_Order $order WooCommerce order instance.
	 *
	 * @return void
	 */
	private function handle_returned_status( \WC_Order $order ): void {
		$order->add_order_note(
			__( 'ShipBG: Shipment has been returned to sender.', 'shipbg-for-woocommerce' )
		);
	}
}
