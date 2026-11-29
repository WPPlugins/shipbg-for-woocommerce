<?php
/**
 * SelectionSyncService file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Shipping;

use ShipBG\WooCommerce\Blocks\ShipBGBlocksExtend;
use ShipBG\WooCommerce\Settings\CheckoutModeSetting;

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
	 * Forget the checkout selection (delivery type, pickup point, selected option, recipient coordinates).
	 *
	 * The selection belongs to the cart: it ends when the cart is emptied.
	 * Covers the classic keys and the Blocks pickup point alike.
	 */
	public static function forget_selection(): void {
		$session = WC()->session;
		if ( ! is_object( $session ) ) {
			return;
		}

		foreach ( array_merge( self::SELECTION_FIELDS, array( ShipBGBlocksExtend::PICKUP_POINT_KEY ) ) as $key ) {
			$session->set( $key, null );
		}
	}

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

		if ( CheckoutModeSetting::is_optimized() ) {
			$this->sync_optimized_native_rate_selection( $wc, $data );
			return;
		}

		$this->sync_chosen_shipping_method( $wc, $data );
	}

	/**
	 * In optimized classic checkout, Woo's native `shipping_method[0]` radio is
	 * the primary selected-rate state. Keep the chosen native rate in Woo state
	 * and clear stale hidden selected-option state once rate meta proves this is
	 * a ShipBG rate.
	 *
	 * Pickup stays special: the selected pickup point continues to live in the
	 * sub-form hidden fields until pickup is moved to a fully native rate model.
	 *
	 * @param  object               $wc    WooCommerce container.
	 * @param  array<string, mixed> $data  Posted checkout data.
	 * @return void
	 */
	private function sync_optimized_native_rate_selection( object $wc, array $data ): void {
		$rate_id = $this->shipping_method_from_data( $data );
		if ( '' === $rate_id ) {
			return;
		}

		$chosen    = $wc->session->get( 'chosen_shipping_methods', array() );
		$chosen    = is_array( $chosen ) ? $chosen : array();
		$chosen[0] = $rate_id;
		$wc->session->set( 'chosen_shipping_methods', $chosen );

		$meta = $this->rate_meta_for_rate_id( $wc, $rate_id );
		if ( empty( $meta ) ) {
			return;
		}

		$delivery_type = isset( $meta['_shipbg_delivery_type'] ) ? (string) $meta['_shipbg_delivery_type'] : '';
		if ( ServiceType::is_pickup( $delivery_type ) ) {
			$wc->session->set( 'shipbg_selected_option_id', '' );
			$wc->session->set( 'shipbg_delivery_type', 'pickup' );
			return;
		}

		$wc->session->set( 'shipbg_selected_option_id', '' );
		$wc->session->set( 'shipbg_delivery_type', 'address' );
	}

	/**
	 * Read the posted first-package Woo shipping method.
	 *
	 * @param  array<string, mixed> $data  Posted checkout data.
	 * @return string
	 */
	private function shipping_method_from_data( array $data ): string {
		if ( empty( $data['shipping_method'] ) || ! is_array( $data['shipping_method'] ) || ! isset( $data['shipping_method'][0] ) ) {
			return '';
		}

		return is_scalar( $data['shipping_method'][0] ) ? sanitize_text_field( (string) $data['shipping_method'][0] ) : '';
	}

	/**
	 * Find cached rate meta for a native Woo rate id.
	 *
	 * @param  object $wc       WooCommerce container.
	 * @param  string $rate_id  Woo shipping rate id.
	 * @return array<string, mixed>
	 */
	private function rate_meta_for_rate_id( object $wc, string $rate_id ): array {
		$all_meta = $wc->session->get( ShipBGShippingMethod::SESSION_RATE_META_KEY, array() );
		$all_meta = is_array( $all_meta ) ? $all_meta : array();

		$normalized_rate_id = (string) preg_replace( '/:\d+$/', '', $rate_id );

		foreach ( $all_meta as $package_meta ) {
			if ( ! is_array( $package_meta ) ) {
				continue;
			}
			foreach ( array( $rate_id, $normalized_rate_id ) as $candidate ) {
				if ( isset( $package_meta[ $candidate ] ) && is_array( $package_meta[ $candidate ] ) ) {
					return $package_meta[ $candidate ];
				}
			}
		}

		return array();
	}

	/**
	 * Keep WooCommerce's chosen shipping method aligned with ShipBG's selected
	 * option. Checkout refreshes can otherwise submit a pickup hidden selection
	 * with the address WC method, producing mixed order meta.
	 *
	 * @param  object $wc  WooCommerce container.
	 * @param  array  $data Parsed checkout data.
	 * @return void
	 */
	private function sync_chosen_shipping_method( object $wc, array $data ): void {
		$posted_shipping_method = self::shipbg_method_from_rate_id( $this->shipping_method_from_data( $data ) );
		if ( null !== $posted_shipping_method ) {
			$chosen    = $wc->session->get( 'chosen_shipping_methods', array() );
			$chosen    = is_array( $chosen ) ? $chosen : array();
			$chosen[0] = $posted_shipping_method;
			$wc->session->set( 'chosen_shipping_methods', $chosen );
		}

		$selected_option_id = (string) $wc->session->get( 'shipbg_selected_option_id', '' );
		$shipping_method    = self::shipping_method_from_selected_option_id( $selected_option_id );

		if ( null === $shipping_method ) {
			return;
		}

		$chosen    = $wc->session->get( 'chosen_shipping_methods', array() );
		$chosen    = is_array( $chosen ) ? $chosen : array();
		$chosen[0] = $shipping_method;

		$wc->session->set( 'chosen_shipping_methods', $chosen );
	}

	/**
	 * Resolve the WC method that corresponds to a ShipBG selected-option id.
	 *
	 * @param  string $selected_option_id  Selected option id from hidden input.
	 * @return string|null
	 */
	private static function shipping_method_from_selected_option_id( string $selected_option_id ): ?string {
		if ( '' === $selected_option_id ) {
			return null;
		}

		$id = strtolower( $selected_option_id );
		foreach ( array( ':office:', ':locker:', ':postbox:', '_office', '_locker', '_postbox', '_pickup' ) as $marker ) {
			if ( false !== strpos( $id, $marker ) ) {
				return 'shipbg_pickup_point';
			}
		}

		return 'shipbg_to_address';
	}

	/**
	 * Resolve a posted Woo rate ID to the binary ShipBG method, if applicable.
	 *
	 * @param string $rate_id Posted Woo shipping rate ID.
	 * @return string|null
	 */
	private static function shipbg_method_from_rate_id( string $rate_id ): ?string {
		if ( '' === $rate_id ) {
			return null;
		}

		$base = (string) preg_replace( '/:\d+$/', '', $rate_id );
		if ( in_array( $base, array( 'shipbg_to_address', 'shipbg_pickup_point' ), true ) ) {
			return $base;
		}

		return null;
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
