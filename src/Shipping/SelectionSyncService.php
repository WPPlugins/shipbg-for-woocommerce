<?php
/**
 * SelectionSyncService file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Shipping;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * SelectionSyncService.
 *
 * Owns the parsing + sanitization + persistence of ShipBG checkout-selection
 * hidden inputs into the WooCommerce session. Extracted from
 * ClassicCheckoutHandler so future optimized-mode rendering can share the
 * same single-source-of-truth without duplicating the sanitization rules.
 *
 * The corresponding JS side (`assets/js/checkout/classic-checkout.js`)
 * treats these hidden inputs as authoritative; this service is the
 * counterpart that materializes them into WC()->session on every
 * update_order_review AJAX call and on form submission.
 *
 * @since 1.0.0
 */
class SelectionSyncService {

	/**
	 * Hidden-input field names rendered inside the review-order fragment.
	 *
	 * @var array<int, string>
	 */
	private const SELECTION_FIELDS = array(
		'shipbg_delivery_type',
		'shipbg_pickup_point_id',
		'shipbg_carrier_point_id',
		'shipbg_pickup_point_name',
		'shipbg_selected_option_id',
		'shipbg_recipient_lat',
		'shipbg_recipient_lng',
	);

	/**
	 * Sync session from the update_order_review AJAX post_data string.
	 *
	 * `$post_data` is a URL-encoded form serialization
	 * (`shipping_method[0]=shipbg_pickup_point&shipbg_pickup_point_id=...`).
	 * WooCommerce hands it to this method before recalculating shipping rates.
	 *
	 * @param  string $post_data  Serialized form data.
	 * @return void
	 */
	public function sync_from_review( $post_data ): void {
		$parsed = array();
		if ( is_string( $post_data ) && '' !== $post_data ) {
			parse_str( $post_data, $parsed );
		}
		$this->write_to_session( $parsed );
	}

	/**
	 * Sync session from $_POST on form submission.
	 *
	 * Nonce is verified by WC_Checkout::process_checkout() before this hook
	 * fires, so $_POST is already authenticated. Every individual field is
	 * still sanitized in write_to_session() via sanitize_text_field().
	 *
	 * @return void
	 */
	public function sync_from_post(): void {
		if ( ! $this->has_valid_checkout_nonce() ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by has_valid_checkout_nonce() above.
		$this->write_to_session( wp_unslash( $_POST ) );
	}

	/**
	 * Parse selection fields out of a data array and persist them to the session.
	 *
	 * Silently ignores missing keys — partial updates (e.g. only delivery_type)
	 * are legal because the user-visible toggle can change one field at a time.
	 *
	 * @param  array<string, mixed> $data  Input array (parsed post_data or $_POST).
	 * @return void
	 */
	public function write_to_session( array $data ): void {
		$wc = WC();
		if ( ! is_object( $wc ) || ! isset( $wc->session ) || ! is_object( $wc->session ) ) {
			return;
		}

		foreach ( self::SELECTION_FIELDS as $key ) {
			if ( ! isset( $data[ $key ] ) ) {
				continue;
			}
			$value = is_scalar( $data[ $key ] ) ? sanitize_text_field( (string) $data[ $key ] ) : '';
			$wc->session->set( $key, $value );
		}
	}

	/**
	 * Determine whether the current checkout POST is nonce-verified.
	 *
	 * @return bool
	 */
	private function has_valid_checkout_nonce(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- This method performs the nonce verification.
		if ( ! isset( $_POST['woocommerce-process-checkout-nonce'] ) ) {
			return false;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- This method performs the nonce verification.
		$nonce = sanitize_text_field( wp_unslash( (string) $_POST['woocommerce-process-checkout-nonce'] ) );

		return false !== wp_verify_nonce( $nonce, 'woocommerce-process_checkout' );
	}
}
