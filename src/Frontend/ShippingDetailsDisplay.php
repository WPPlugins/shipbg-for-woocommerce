<?php
/**
 * ShippingDetailsDisplay file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

declare(strict_types=1);
namespace ShipBG\WooCommerce\Frontend;

use ShipBG\WooCommerce\Services\CarrierService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


defined( 'ABSPATH' ) || exit;

/**
 * ShippingDetailsDisplay class
 */
class ShippingDetailsDisplay {
	/**
	 * Initialize hooks
	 *
	 * @return void
	 */
	public function init(): void {
		// Thank you page + My Account order view.
		add_action( 'woocommerce_order_details_after_customer_details', array( $this, 'render_shipping_details' ), 5 );

		// Order emails (after order table).
		add_action( 'woocommerce_email_after_order_table', array( $this, 'render_shipping_details_email' ), 10, 4 );

		// Say "Free" where WooCommerce would repeat the method name.
		add_filter( 'woocommerce_order_shipping_to_display', array( $this, 'filter_free_shipping_display' ), 10, 2 );

		// Office and locker orders: no shipping address, as for WooCommerce's local pickup.
		add_filter( 'woocommerce_order_needs_shipping_address', array( $this, 'needs_shipping_address' ), 10, 3 );
	}

	/**
	 * An office or locker order needs no shipping address.
	 *
	 * The parcel goes to the pickup point that Shipping Details names; the
	 * order's shipping address is the customer's street, or empty and shown as
	 * "N/A". WooCommerce asks this after its own local-pickup check. The stored
	 * address is not changed.
	 *
	 * @param bool  $needs_address Whether WooCommerce shows the shipping address.
	 * @param mixed $hide          Shipping method IDs whose orders show none.
	 * @param mixed $order         The order.
	 * @return bool
	 */
	public function needs_shipping_address( $needs_address, $hide, $order ): bool {
		unset( $hide );

		return (bool) $needs_address && ! ( $order instanceof \WC_Order && self::is_pickup( $order ) );
	}

	/**
	 * Whether the order ships to an office or a locker.
	 *
	 * @param \WC_Order $order The order object.
	 *
	 * @return bool
	 */
	private static function is_pickup( \WC_Order $order ): bool {
		// The backend names every pickup, office or locker, `<sender>_to_office`.
		return in_array( (string) $order->get_meta( '_shipbg_service_type' ), array( 'door_to_office', 'office_to_office' ), true );
	}

	/**
	 * Render shipping details on thank you page and My Account order view
	 *
	 * @param \WC_Order $order The order object.
	 *
	 * @return void
	 */
	public function render_shipping_details( $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		$carrier = $order->get_meta( '_shipbg_carrier' );
		if ( empty( $carrier ) ) {
			return;
		}

		$carrier_label     = CarrierService::display_name( (string) $carrier );
		$tracking_code     = $order->get_meta( '_shipbg_tracking_code' );
		$pickup_point_name = $order->get_meta( '_shipbg_pickup_point_name' );
		$is_pickup         = self::is_pickup( $order );

		echo '<section class="shipbg-shipping-details">';
		echo '<h2>' . esc_html__( 'Shipping Details', 'shipbg-for-woocommerce' ) . '</h2>';
		echo '<table class="woocommerce-table"><tbody>';

		echo '<tr><th>' . esc_html__( 'Carrier', 'shipbg-for-woocommerce' ) . '</th>';
		echo '<td>' . esc_html( $carrier_label ) . '</td></tr>';

		if ( $is_pickup && ! empty( $pickup_point_name ) ) {
			echo '<tr><th>' . esc_html__( 'Pickup Location', 'shipbg-for-woocommerce' ) . '</th>';
			echo '<td>' . esc_html( $pickup_point_name ) . '</td></tr>';
		}

		if ( ! empty( $tracking_code ) ) {
			echo '<tr><th>' . esc_html__( 'Tracking Code', 'shipbg-for-woocommerce' ) . '</th>';
			echo '<td><code>' . esc_html( $tracking_code ) . '</code></td></tr>';
		}

		echo '</tbody></table></section>';
	}

	/**
	 * Render shipping details in order emails
	 *
	 * @param \WC_Order $order         The order object.
	 * @param bool      $sent_to_admin Whether email is sent to admin.
	 * @param bool      $plain_text    Whether email is plain text.
	 * @param \WC_Email $email         The email object.
	 *
	 * @return void
	 */
	public function render_shipping_details_email( $order, $sent_to_admin, $plain_text, $email ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		$carrier = $order->get_meta( '_shipbg_carrier' );
		if ( empty( $carrier ) ) {
			return;
		}

		$carrier_label     = CarrierService::display_name( (string) $carrier );
		$tracking_code     = $order->get_meta( '_shipbg_tracking_code' );
		$pickup_point_name = $order->get_meta( '_shipbg_pickup_point_name' );
		$is_pickup         = self::is_pickup( $order );

		if ( $plain_text ) {
			echo "\n" . esc_html__( 'Shipping Details', 'shipbg-for-woocommerce' ) . "\n";
			echo esc_html__( 'Carrier', 'shipbg-for-woocommerce' ) . ': ' . esc_html( $carrier_label ) . "\n";
			if ( $is_pickup && ! empty( $pickup_point_name ) ) {
				echo esc_html__( 'Pickup Location', 'shipbg-for-woocommerce' ) . ': ' . esc_html( $pickup_point_name ) . "\n";
			}
			if ( ! empty( $tracking_code ) ) {
				echo esc_html__( 'Tracking Code', 'shipbg-for-woocommerce' ) . ': ' . esc_html( $tracking_code ) . "\n";
			}
			return;
		}

		echo '<h2>' . esc_html__( 'Shipping Details', 'shipbg-for-woocommerce' ) . '</h2>';
		echo '<table cellspacing="0" cellpadding="6" border="1" style="border-collapse:collapse; width:100%; margin-bottom:20px;">';

		echo '<tr><th style="text-align:left; padding:6px;">' . esc_html__( 'Carrier', 'shipbg-for-woocommerce' ) . '</th>';
		echo '<td style="padding:6px;">' . esc_html( $carrier_label ) . '</td></tr>';

		if ( $is_pickup && ! empty( $pickup_point_name ) ) {
			echo '<tr><th style="text-align:left; padding:6px;">' . esc_html__( 'Pickup Location', 'shipbg-for-woocommerce' ) . '</th>';
			echo '<td style="padding:6px;">' . esc_html( $pickup_point_name ) . '</td></tr>';
		}

		if ( ! empty( $tracking_code ) ) {
			echo '<tr><th style="text-align:left; padding:6px;">' . esc_html__( 'Tracking Code', 'shipbg-for-woocommerce' ) . '</th>';
			echo '<td style="padding:6px;"><code>' . esc_html( $tracking_code ) . '</code></td></tr>';
		}

		echo '</table>';
	}

	/**
	 * Show "Free" when a ShipBG order's shipping cost nothing.
	 *
	 * WooCommerce shows a charged amount itself ("€5.73 via …"), but for free
	 * shipping it shows only the method name, which emails already print next
	 * to the row's label. The carrier and pickup point are in the order's
	 * Shipping Details.
	 *
	 * WooCommerce runs refunds through this filter too, whenever something
	 * lists a refund's totals: Bulgarisation for WooCommerce does, for its
	 * refund documents. A refund has none of the order's ShipBG meta, so its
	 * display stays WooCommerce's.
	 *
	 * @param string             $shipping WooCommerce's display: the formatted amount when
	 *                                     shipping was charged, otherwise the method name.
	 * @param \WC_Abstract_Order $order    The order, or a refund of it.
	 *
	 * @return string
	 */
	public function filter_free_shipping_display( string $shipping, \WC_Abstract_Order $order ): string {
		// The same test WooCommerce uses to decide whether $shipping holds an amount.
		if ( empty( $order->get_meta( '_shipbg_carrier' ) ) || 0 < abs( (float) $order->get_shipping_total() ) ) {
			return $shipping;
		}

		return esc_html__( 'Free', 'shipbg-for-woocommerce' );
	}
}
