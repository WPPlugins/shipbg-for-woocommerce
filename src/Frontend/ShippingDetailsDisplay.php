<?php
/**
 * ShippingDetailsDisplay file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

declare(strict_types=1);
namespace ShipBG\WooCommerce\Frontend;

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

		// Override shipping method label in order details table.
		add_filter( 'woocommerce_order_shipping_to_display', array( $this, 'filter_shipping_display' ), 10, 2 );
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

		$carrier_label     = ucfirst( $carrier );
		$tracking_code     = $order->get_meta( '_shipbg_tracking_code' );
		$pickup_point_name = $order->get_meta( '_shipbg_pickup_point_name' );
		$service_type      = $order->get_meta( '_shipbg_service_type' );
		$is_pickup         = in_array( $service_type, array( 'door_to_office', 'office_to_office' ), true );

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

		$carrier_label     = ucfirst( $carrier );
		$tracking_code     = $order->get_meta( '_shipbg_tracking_code' );
		$pickup_point_name = $order->get_meta( '_shipbg_pickup_point_name' );
		$service_type      = $order->get_meta( '_shipbg_service_type' );
		$is_pickup         = in_array( $service_type, array( 'door_to_office', 'office_to_office' ), true );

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
	 * Filter shipping method display to include carrier and pickup point
	 *
	 * @param string    $shipping The formatted shipping string.
	 * @param \WC_Order $order    The order object.
	 *
	 * @return string
	 */
	public function filter_shipping_display( string $shipping, \WC_Order $order ): string {
		$carrier = $order->get_meta( '_shipbg_carrier' );
		if ( empty( $carrier ) ) {
			return $shipping;
		}

		$carrier_label     = ucfirst( $carrier );
		$pickup_point_name = $order->get_meta( '_shipbg_pickup_point_name' );
		$service_type      = $order->get_meta( '_shipbg_service_type' );
		$is_pickup         = in_array( $service_type, array( 'door_to_office', 'office_to_office' ), true );

		// Extract the price portion from the original string.
		// WC format: "Method name: <amount>" or just "<amount>".
		preg_match( '/[€$£]\s*[\d.,]+/', $shipping, $price_match );
		$price = ! empty( $price_match[0] ) ? $price_match[0] : '';

		$label = $carrier_label;
		if ( $is_pickup && ! empty( $pickup_point_name ) ) {
			$label .= ' — ' . $pickup_point_name;
		}

		if ( $price ) {
			return $label . ': ' . $price;
		}

		return $label;
	}
}
