<?php
/**
 * ResolvesWebhookOrder trait file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Webhooks\Handlers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


defined( 'ABSPATH' ) || exit;

/**
 * Shared order-resolution logic for inbound webhook handlers.
 *
 * Backend webhook envelopes carry the ShipBG shipment UUID as
 * `data.shipment_id` — never a WooCommerce order reference. The canonical
 * join key on the store side is the `_shipbg_shipment_id` order meta written
 * by ShipmentService when the shipment is created. Every handler resolves the
 * order through that key, so this trait centralises the lookup instead of
 * duplicating it (previously each handler queried a non-existent
 * `_shipbg_order_ref` meta and silently bailed).
 *
 * @since 1.0.0
 */
trait ResolvesWebhookOrder {

	/**
	 * Extract the event data object from a webhook envelope.
	 *
	 * The backend sends `{ id, event, delivery_id, created_at, data: {...} }`.
	 * Handlers only care about the inner `data` object; the top-level envelope
	 * is accepted as a fallback for direct-data payloads.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $payload Full webhook envelope.
	 *
	 * @return array<string, mixed> Event data array, or empty array on failure.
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
	 * Resolve the WooCommerce order referenced by a webhook data object.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $data Webhook event data (must contain `shipment_id`).
	 *
	 * @return \WC_Order|null The order instance, or null if unresolved.
	 */
	private function resolve_order_from_data( array $data ) {
		$shipment_id = isset( $data['shipment_id'] ) ? (string) $data['shipment_id'] : '';

		if ( '' === $shipment_id ) {
			return null;
		}

		return $this->find_order_by_shipment_id( $shipment_id );
	}

	/**
	 * Find a WooCommerce order by its ShipBG shipment UUID.
	 *
	 * @since 1.0.0
	 *
	 * @param string $shipment_id The ShipBG shipment UUID from the webhook payload.
	 *
	 * @return \WC_Order|null The order instance, or null if not found.
	 */
	private function find_order_by_shipment_id( $shipment_id ) {
		$orders = wc_get_orders(
			array(
				'limit'      => 1,
				'meta_key'   => '_shipbg_shipment_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => $shipment_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);

		if ( ! empty( $orders ) && is_array( $orders ) ) {
			return $orders[0];
		}

		return null;
	}
}
