<?php
/**
 * Extension points around creating a shipment for an order.
 *
 * @package ShipBG\WooCommerce
 * @since   1.10.0
 */

namespace ShipBG\WooCommerce\Services;

use ShipBG\WooCommerce\Core\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Runs the preflight veto and announces failed order shipments.
 *
 * @since 1.10.0
 */
final class OrderShipmentHooks {

	/**
	 * Ask integrations whether an order may be sent to ShipBG now.
	 *
	 * The filter can only add a block: a null answer lets creation continue,
	 * a WP_Error stops this order, anything else is logged and ignored.
	 *
	 * @param \WC_Order            $order   The order about to be sent.
	 * @param array<string, mixed> $context Where the request comes from: `source` and, for batches, `batch_id`.
	 *
	 * @return \WP_Error|null The veto, or null to go ahead.
	 */
	public static function preflight( \WC_Order $order, array $context ): ?\WP_Error {
		/**
		 * Lets an integration veto creating a shipment for an order.
		 *
		 * Fires before the ShipBG backend is called, for single creation
		 * (metabox, orders-list row, legacy REST) and for each order before a batch is sent;
		 * nothing about the attempt is saved yet. Return a WP_Error to stop that
		 * order: its message is shown to the merchant like any validation error.
		 * Return null to allow. Any other value is ignored and logged.
		 *
		 * @since 1.10.0
		 *
		 * @param \WP_Error|null       $veto    Null to allow, a WP_Error to block.
		 * @param \WC_Order            $order   The order about to be sent.
		 * @param array{source: string, batch_id?: string} $context `source` is the creation surface
		 *        (`metabox`, `order_list`, `legacy_rest` or `batch`); `batch_id` is set when
		 *        retrying an existing batch.
		 */
		$veto = apply_filters( 'shipbg_order_shipment_preflight', null, $order, $context );

		if ( null === $veto || $veto instanceof \WP_Error ) {
			return $veto;
		}

		Logger::error( sprintf( 'shipbg_order_shipment_preflight returned %s for order %d; expected null or WP_Error, ignored.', ( is_object( $veto ) ? get_class( $veto ) : gettype( $veto ) ), $order->get_id() ) );

		return null;
	}

	/**
	 * Announce that creating a shipment for an order failed.
	 *
	 * A listener crash must never replace the failure the merchant is shown.
	 *
	 * @param int                  $order_id Order ID.
	 * @param \Throwable           $error    What went wrong.
	 * @param array<string, mixed> $context  Failure context.
	 *
	 * @return void
	 */
	public static function announce_failed( int $order_id, \Throwable $error, array $context ): void {
		try {
			/**
			 * Fires when creating a shipment for an order failed.
			 *
			 * Fires once per failure: when a single creation (metabox, orders-list
			 * row, legacy REST) fails before a shipment exists, and when a batch
			 * item comes back failed or needing a fix (once per batch, status and
			 * reason). A failure after the shipment was created (for example in
			 * label generation) does not fire it. In single creation a preflight
			 * veto is not a failure and does not fire it; in a batch a vetoed
			 * order comes back `needs_fix` and does fire it. Nothing about the
			 * failed attempt is saved on the order, except for batch items,
			 * whose reason is saved as `_shipbg_batch_reason`.
			 *
			 * @since 1.10.0
			 *
			 * @param int        $order_id Order ID.
			 * @param \Throwable $error    The error; for batch items a RuntimeException holding the backend's reason message.
			 *                                 The message can be empty when the backend sends only a reason code; `context.reason_code` then carries the reason.
			 * @param array{source: string, batch_id?: string, item_status?: string, reason_code?: string} $context
			 *        `source` is `metabox`, `order_list`, `legacy_rest` or `batch`; `batch_id` is set for batches;
			 *        `item_status` (`failed` or `needs_fix`) and `reason_code` come from the batch item.
			 */
			do_action( 'shipbg_order_shipment_failed', $order_id, $error, $context );
		} catch ( \Throwable $e ) {
			Logger::error( sprintf( 'shipbg_order_shipment_failed hook error: %s', $e->getMessage() ) );
		}
	}

	/**
	 * Announce a cancelled order shipment.
	 *
	 * The shipment is already cancelled and the order saved, so a listener
	 * crash must not turn into a cancellation error.
	 *
	 * @param \WC_Order            $order       The order whose shipment was cancelled.
	 * @param string               $shipment_id The cancelled ShipBG shipment UUID.
	 * @param array<string, mixed> $result      The shipment as the backend returned it after cancelling.
	 *
	 * @return void
	 */
	public static function announce_cancelled( \WC_Order $order, string $shipment_id, array $result ): void {
		try {
			/**
			 * Fires after a shipment was cancelled for an order and the order's
			 * local cleanup (shipment meta removed, note added) is saved.
			 *
			 * Unlike `shipbg_shipment_cancelled`, which fires inside the API call
			 * before any order is touched and carries no order, this one carries
			 * the order and fires only once the cancellation is confirmed.
			 *
			 * @since 1.10.0
			 *
			 * @param \WC_Order            $order       The order whose shipment was cancelled.
			 * @param string               $shipment_id The cancelled ShipBG shipment UUID.
			 * @param array<string, mixed> $result      The shipment as the backend returned it after cancelling
			 *                                         (for the bulk cancel screen, the bulk-cancel response).
			 */
			do_action( 'shipbg_order_shipment_cancelled', $order, $shipment_id, $result );
		} catch ( \Throwable $e ) {
			Logger::error( sprintf( 'shipbg_order_shipment_cancelled hook error: %s', $e->getMessage() ) );
		}
	}
}
