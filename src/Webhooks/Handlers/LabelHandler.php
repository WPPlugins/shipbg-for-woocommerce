<?php
/**
 * LabelHandler file.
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
 * Handles label.ready webhook events.
 *
 * Updates the WooCommerce order with the label URL from the
 * webhook payload and adds an informational order note.
 *
 * @since 1.0.0
 */
class LabelHandler {

	/**
	 * Order meta key for label URL.
	 *
	 * @var string
	 */
	const META_LABEL_URL = '_shipbg_label_url';

	/**
	 * Handle a label.ready webhook event.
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
			error_log( 'ShipBG Webhook: label.ready event missing data.' );
			return;
		}

		$order_ref = isset( $data['order_ref'] ) ? (string) $data['order_ref'] : '';

		if ( '' === $order_ref ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'ShipBG Webhook: label.ready event missing order_ref.' );
			return;
		}

		$order = $this->find_order_by_ref( $order_ref );

		if ( ! $order ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'ShipBG Webhook: Order not found for order_ref: ' . $order_ref );
			return;
		}

		$label_url = isset( $data['label_url'] ) ? esc_url_raw( (string) $data['label_url'] ) : '';

		if ( '' === $label_url ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'ShipBG Webhook: label.ready event missing label_url for order_ref: ' . $order_ref );
			return;
		}

		$order->update_meta_data( self::META_LABEL_URL, $label_url );
		$order->save();

		$order->add_order_note(
			__( 'ShipBG: Shipping label is ready for download.', 'shipbg-for-woocommerce' )
		);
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
