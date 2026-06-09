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

	use ResolvesWebhookOrder;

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

		$order = $this->resolve_order_from_data( $data );

		if ( ! $order ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'ShipBG Webhook: Order not found for shipment_id: ' . ( isset( $data['shipment_id'] ) ? (string) $data['shipment_id'] : '(missing)' ) );
			return;
		}

		$label_url = isset( $data['label_url'] ) ? esc_url_raw( (string) $data['label_url'] ) : '';

		if ( '' === $label_url ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'ShipBG Webhook: label.ready event missing label_url for shipment_id: ' . ( isset( $data['shipment_id'] ) ? (string) $data['shipment_id'] : '(missing)' ) );
			return;
		}

		$order->update_meta_data( self::META_LABEL_URL, $label_url );
		$order->save();

		$order->add_order_note(
			__( 'ShipBG: Shipping label is ready for download.', 'shipbg-for-woocommerce' )
		);
	}
}
