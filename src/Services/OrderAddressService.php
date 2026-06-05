<?php
/**
 * OrderAddressService file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

declare(strict_types=1);

namespace ShipBG\WooCommerce\Services;

defined( 'ABSPATH' ) || exit;

use WC_Order;

/**
 * Reads and writes the native WooCommerce order delivery address. The delivery
 * source is the shipping address, falling back to billing when shipping is
 * empty. Writes go back to whichever source is in use, so corrections persist
 * on the whole order (not a ShipBG-only override).
 *
 * @since 1.0.0
 */
final class OrderAddressService {

	/**
	 * Return the delivery address fields together with the source that was
	 * chosen ('shipping' or 'billing').
	 *
	 * An order has a populated shipping address when address_1 OR city is
	 * non-empty after trimming. All other cases fall back to billing.
	 *
	 * @param  WC_Order $order  The order to read from.
	 * @return array{source:string,address_1:string,address_2:string,city:string,postcode:string,country:string}
	 */
	public function read_delivery_address( WC_Order $order ): array {
		$has_shipping = '' !== trim( (string) $order->get_shipping_address_1() )
			|| '' !== trim( (string) $order->get_shipping_city() );

		if ( $has_shipping ) {
			return array(
				'source'    => 'shipping',
				'address_1' => (string) $order->get_shipping_address_1(),
				'address_2' => (string) $order->get_shipping_address_2(),
				'city'      => (string) $order->get_shipping_city(),
				'postcode'  => (string) $order->get_shipping_postcode(),
				'country'   => (string) $order->get_shipping_country(),
			);
		}

		return array(
			'source'    => 'billing',
			'address_1' => (string) $order->get_billing_address_1(),
			'address_2' => (string) $order->get_billing_address_2(),
			'city'      => (string) $order->get_billing_city(),
			'postcode'  => (string) $order->get_billing_postcode(),
			'country'   => (string) $order->get_billing_country(),
		);
	}

	/**
	 * Write corrected address fields back to the order, targeting whichever
	 * source (shipping or billing) is currently in use. Only keys present in
	 * $fields are updated; absent keys are left untouched. Calls $order->save()
	 * after applying any changes.
	 *
	 * The order's `country` is intentionally NOT writable here — it is
	 * tax-relevant and set at checkout; address correction must not change it.
	 *
	 * @param  WC_Order                                                                 $order   Order to update.
	 * @param  array{address_1?:string,address_2?:string,city?:string,postcode?:string} $fields  Fields to write.
	 */
	public function write_delivery_address( WC_Order $order, array $fields ): void {
		if ( empty( $fields ) ) {
			return;
		}

		$source = $this->read_delivery_address( $order )['source'];

		if ( 'shipping' === $source ) {
			if ( isset( $fields['address_1'] ) ) {
				$order->set_shipping_address_1( sanitize_text_field( $fields['address_1'] ) );
			}
			if ( isset( $fields['address_2'] ) ) {
				$order->set_shipping_address_2( sanitize_text_field( $fields['address_2'] ) );
			}
			if ( isset( $fields['city'] ) ) {
				$order->set_shipping_city( sanitize_text_field( $fields['city'] ) );
			}
			if ( isset( $fields['postcode'] ) ) {
				$order->set_shipping_postcode( sanitize_text_field( $fields['postcode'] ) );
			}
		} else {
			if ( isset( $fields['address_1'] ) ) {
				$order->set_billing_address_1( sanitize_text_field( $fields['address_1'] ) );
			}
			if ( isset( $fields['address_2'] ) ) {
				$order->set_billing_address_2( sanitize_text_field( $fields['address_2'] ) );
			}
			if ( isset( $fields['city'] ) ) {
				$order->set_billing_city( sanitize_text_field( $fields['city'] ) );
			}
			if ( isset( $fields['postcode'] ) ) {
				$order->set_billing_postcode( sanitize_text_field( $fields['postcode'] ) );
			}
		}

		$order->save();
	}
}
