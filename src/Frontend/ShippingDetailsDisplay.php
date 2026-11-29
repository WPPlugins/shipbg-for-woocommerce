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
	 * Longest line of a plain-text email that WooCommerce leaves as it is.
	 *
	 * WC_Email::get_content() wraps the plain body with wordwrap( $body, 70 ) and the
	 * text part of a multipart email with wordwrap( $body, 75 ); both count bytes, so a
	 * Cyrillic letter counts twice.
	 */
	private const PLAIN_LINE_BYTES = 70;

	/**
	 * ID of the order whose plain-text order table WooCommerce is printing, or null.
	 *
	 * @var int|null
	 */
	private $plain_table_order_id = null;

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

		// Plain-text emails: the "Shipping:" row names the carrier, not the line's name.
		add_action( 'woocommerce_email_before_order_table', array( $this, 'start_plain_order_table' ), 10, 3 );
		add_action( 'woocommerce_email_after_order_table', array( $this, 'end_plain_order_table' ), 1 );
		add_filter( 'woocommerce_order_shipping_method', array( $this, 'plain_shipping_method' ), 10, 2 );

		// Say "Free" where WooCommerce would repeat the method name.
		add_filter( 'woocommerce_order_shipping_to_display', array( $this, 'filter_free_shipping_display' ), 10, 2 );

		// Office and locker orders: no shipping address, as for WooCommerce's local pickup.
		add_filter( 'woocommerce_order_needs_shipping_address', array( $this, 'needs_shipping_address' ), 10, 3 );
	}

	/**
	 * Note the order whose plain-text order table WooCommerce starts to print.
	 *
	 * @param mixed $order         The order.
	 * @param mixed $sent_to_admin Whether the email goes to the admin.
	 * @param mixed $plain_text    Whether the email is plain text.
	 * @return void
	 */
	public function start_plain_order_table( $order, $sent_to_admin, $plain_text ): void {
		unset( $sent_to_admin );

		$this->plain_table_order_id = $plain_text && $order instanceof \WC_Order ? $order->get_id() : null;
	}

	/**
	 * The order table is printed; the "Shipping:" row is behind it.
	 *
	 * @return void
	 */
	public function end_plain_order_table(): void {
		$this->plain_table_order_id = null;
	}

	/**
	 * Name the carrier on the "Shipping:" row of a plain-text order email.
	 *
	 * In the Blocks checkout the shipping line is named after the office from
	 * the carrier's catalog. WooCommerce prints that name on its "Shipping:"
	 * row ("€5.00 via …") and wraps the plain body itself, so the catalog text
	 * could start a line that reads like one of ours. The row names the
	 * carrier; the office is in the Shipping Details (Martin, 26.11.2026,
	 * option А of #843). HTML emails, the order page and invoices keep the
	 * line's name. Outage-fallback orders keep it too: their line is named by
	 * the plugin, not by a catalog.
	 *
	 * @param string             $method WooCommerce's names of the order's shipping lines.
	 * @param \WC_Abstract_Order $order  The order.
	 * @return string
	 */
	public function plain_shipping_method( string $method, \WC_Abstract_Order $order ): string {
		if ( null === $this->plain_table_order_id || $order->get_id() !== $this->plain_table_order_id ) {
			return $method;
		}

		$carrier = strtolower( (string) $order->get_meta( '_shipbg_carrier' ) );
		if ( ! isset( CarrierService::CARRIERS[ $carrier ] ) ) {
			return $method;
		}

		return CarrierService::display_name( $carrier );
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
			// A plain-text email is not HTML. HTML entities would reach the customer as text,
			// and WooCommerce's final plain-text pass drops `&#039;` ("O'Brien" -> "OBrien"),
			// so the values go out as text with any tags removed, in lines of our own.
			$lines = self::plain_field( __( 'Carrier', 'shipbg-for-woocommerce' ), $carrier_label );
			if ( $is_pickup && ! empty( $pickup_point_name ) ) {
				$lines .= self::plain_field( __( 'Pickup Location', 'shipbg-for-woocommerce' ), (string) $pickup_point_name );
			}
			if ( ! empty( $tracking_code ) ) {
				$lines .= self::plain_field( __( 'Tracking Code', 'shipbg-for-woocommerce' ), (string) $tracking_code );
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plain-text email body: tags stripped, lines built by plain_field().
			echo "\n" . wp_strip_all_tags( __( 'Shipping Details', 'shipbg-for-woocommerce' ) ) . "\n" . $lines;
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
	 * One field of the plain-text Shipping Details, "Label: value", in lines we wrap ourselves.
	 *
	 * The value is carrier or catalog text, so it must not start a line of its own that
	 * reads like one of ours ("Tracking Code: …"). Its tags are removed, and every space,
	 * control character and line or paragraph separator becomes one space, so it carries
	 * no line break of its own: in bytes, spaces, C0 controls and DEL, the C1 controls
	 * (U+0080–U+009F, NEL among them), U+2028 and U+2029.
	 *
	 * The field is then wrapped at spaces into lines of at most PLAIN_LINE_BYTES, and every
	 * line after the first starts with a tab (WooCommerce turns a run of spaces into one).
	 * A word too long for a line is cut, at a character boundary. WooCommerce's final pass
	 * would start a continuation of its own at the left margin, but it only wraps lines
	 * longer than that; its other steps (tags, entities, runs of spaces) only shorten a
	 * line, so every line here reaches the customer as it is written.
	 *
	 * @param string $label Field label, translated.
	 * @param string $value Field value.
	 * @return string The field's lines, each ending in "\n"; empty when the value is.
	 */
	private static function plain_field( string $label, string $value ): string {
		$value = trim( (string) preg_replace( '/(?:[\x00-\x20\x7F]|\xC2[\x80-\x9F]|\xE2\x80[\xA8\xA9])+/', ' ', wp_strip_all_tags( $value ) ) );
		if ( '' === $value ) {
			return '';
		}

		$lines = array();
		$line  = wp_strip_all_tags( $label, true ) . ':';
		foreach ( explode( ' ', $value ) as $word ) {
			if ( strlen( $line ) + 1 + strlen( $word ) <= self::PLAIN_LINE_BYTES ) {
				$line .= ' ' . $word;
				continue;
			}
			$lines[] = $line;
			$length  = strlen( $word );
			while ( $length >= self::PLAIN_LINE_BYTES ) {
				// Cut before a UTF-8 lead byte, never into an empty piece.
				$cut = self::PLAIN_LINE_BYTES - 1;
				while ( $cut > 1 && 0x80 === ( ord( $word[ $cut ] ) & 0xC0 ) ) {
					--$cut;
				}
				$lines[] = "\t" . substr( $word, 0, $cut );
				$word    = substr( $word, $cut );
				$length -= $cut;
			}
			$line = "\t" . $word;
		}
		$lines[] = $line;

		return implode( "\n", $lines ) . "\n";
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
