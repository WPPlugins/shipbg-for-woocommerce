<?php
/**
 * ParcelCalculator file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.10.2
 */

declare(strict_types=1);
namespace ShipBG\WooCommerce\Services;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use ShipBG\WooCommerce\Core\Logger;

/**
 * Turns cart or order items into one parcel (weight and dimensions).
 *
 * The checkout quote, shipment creation and the order screen all use this
 * class, so the parcel the buyer pays for is the parcel sent for the label.
 * Values are in the store's weight and dimension units; callers convert them
 * with UnitConverter.
 *
 * @since 1.10.2
 */
final class ParcelCalculator {

	/**
	 * Order line meta: 'yes' | 'no', whether the line needed shipping when it was ordered.
	 *
	 * @var string
	 */
	public const META_NEEDS_SHIPPING = '_shipbg_needs_shipping';

	/**
	 * Key of a package content entry carrying the recorded needs-shipping answer of an order line.
	 *
	 * @var string
	 */
	private const LINE_NEEDS_SHIPPING_KEY = 'shipbg_needs_shipping';

	/**
	 * Default parcel values, used for products without a weight or dimension.
	 *
	 * The only source of these defaults; the settings page shows them.
	 *
	 * @var array<string, string>
	 */
	public const DEFAULTS = array(
		'shipbg_default_weight' => '1',
		'shipbg_default_length' => '20',
		'shipbg_default_width'  => '15',
		'shipbg_default_height' => '10',
	);

	/**
	 * Read a default parcel option, or its constant when the merchant set none.
	 *
	 * @since 1.10.2
	 *
	 * @param string $option One of the DEFAULTS keys.
	 * @return string
	 * @throws \InvalidArgumentException When the option is not a default parcel option.
	 */
	public static function default_option( string $option ): string {
		if ( ! array_key_exists( $option, self::DEFAULTS ) ) {
			throw new \InvalidArgumentException( 'Unknown default parcel option: ' . esc_html( $option ) );
		}

		return (string) get_option( $option, self::DEFAULTS[ $option ] );
	}

	/**
	 * The four default parcel values as numbers.
	 *
	 * @since 1.10.2
	 *
	 * @return array{weight: float, length: float, width: float, height: float}
	 */
	public static function defaults(): array {
		return array(
			'weight' => (float) self::default_option( 'shipbg_default_weight' ),
			'length' => (float) self::default_option( 'shipbg_default_length' ),
			'width'  => (float) self::default_option( 'shipbg_default_width' ),
			'height' => (float) self::default_option( 'shipbg_default_height' ),
		);
	}

	/**
	 * Compute the parcel of a WooCommerce shipping package.
	 *
	 * Items with a quantity below 1, and items whose product does not need
	 * shipping, are skipped. Weight is the sum of product weights times quantity; dimensions are the largest value per side (or the
	 * per-side sum under the `sum` strategy). Missing product values take the
	 * defaults. Dimensions are returned unrounded; the weight is rounded to
	 * 6 decimals only to strip float-sum noise.
	 *
	 * @since 1.10.2
	 *
	 * @param array<string, mixed> $package WooCommerce shipping package.
	 * @param \WC_Order|null       $order   The order being shipped; null at checkout.
	 * @return array{weight: float, length: float, width: float, height: float}
	 */
	public function for_package( array $package, ?\WC_Order $order = null ): array {
		$defaults = self::defaults();
		$contents = isset( $package['contents'] ) && is_array( $package['contents'] ) ? $package['contents'] : array();

		$total_weight = 0.0;
		$largest      = array(
			'length' => 0.0,
			'width'  => 0.0,
			'height' => 0.0,
		);
		$sum          = $largest;

		foreach ( $contents as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			$product = isset( $item['data'] ) && is_object( $item['data'] ) ? $item['data'] : null;
			if ( ! $product ) {
				continue;
			}

			$quantity = isset( $item['quantity'] ) ? (int) $item['quantity'] : 1;
			if ( $quantity < 1 ) {
				continue;
			}

			// A cart item (no order) is judged by its live product. An order line
			// counts unless the checkout recorded that it needed no shipping, so an
			// order from before that record is not reclassified by today's catalogue.
			if ( null === $order ) {
				$needs_shipping = self::product_needs_shipping( $product );
			} else {
				$needs_shipping = ! isset( $item[ self::LINE_NEEDS_SHIPPING_KEY ] ) || (bool) $item[ self::LINE_NEEDS_SHIPPING_KEY ];
			}
			if ( ! $needs_shipping ) {
				continue;
			}

			if ( method_exists( $product, 'get_weight' ) ) {
				$weight        = (float) $product->get_weight();
				$total_weight += ( $weight > 0 ? $weight : $defaults['weight'] ) * $quantity;
			}

			if ( ! method_exists( $product, 'get_length' ) || ! method_exists( $product, 'get_width' ) || ! method_exists( $product, 'get_height' ) ) {
				continue;
			}

			$sides = array(
				'length' => (float) $product->get_length(),
				'width'  => (float) $product->get_width(),
				'height' => (float) $product->get_height(),
			);

			foreach ( $sides as $side => $value ) {
				if ( $value <= 0 ) {
					$value = $defaults[ $side ];
				}

				$largest[ $side ] = max( $largest[ $side ], $value );
				$sum[ $side ]    += $value * $quantity;
			}
		}

		if ( $total_weight <= 0 ) {
			$total_weight = $defaults['weight'];
		}

		/**
		 * Filters the computed package weight.
		 *
		 * Applies to the checkout quote AND to shipment creation / the order
		 * screen; `$order` is null at checkout and the order being shipped
		 * otherwise. The value is in the store's weight unit.
		 *
		 * @since 1.10.0
		 * @since 1.10.2 Also applies to shipment creation and the order screen; `$order` added.
		 *
		 * @param float                $total_weight Computed weight.
		 * @param array<string, mixed> $package      WooCommerce shipping package.
		 * @param \WC_Order|null       $order        The order being shipped; null at checkout.
		 */
		$weight = round( (float) apply_filters( 'shipbg_package_weight', $total_weight, $package, $order ), 6 );

		/**
		 * Filters how item dimensions combine into the package dimensions.
		 *
		 * Applies to the checkout quote AND to shipment creation / the order
		 * screen; `$order` is null at checkout and the order being shipped
		 * otherwise. `sum` adds each side times quantity; any other value
		 * means `largest` (the largest value per side).
		 *
		 * @since 1.10.0
		 * @since 1.10.2 Also applies to shipment creation and the order screen; `$order` added.
		 *
		 * @param string               $strategy `largest` or `sum`.
		 * @param array<string, mixed> $package  WooCommerce shipping package.
		 * @param \WC_Order|null       $order    The order being shipped; null at checkout.
		 */
		$strategy   = (string) apply_filters( 'shipbg_package_dimensions_strategy', 'largest', $package, $order );
		$dimensions = 'sum' === $strategy ? $sum : $largest;

		if ( $dimensions['length'] <= 0 && $dimensions['width'] <= 0 && $dimensions['height'] <= 0 ) {
			$dimensions = array(
				'length' => $defaults['length'],
				'width'  => $defaults['width'],
				'height' => $defaults['height'],
			);
		}

		return array( 'weight' => $weight ) + $this->filter_dimensions( $dimensions, $package, $strategy, $order );
	}

	/**
	 * Compute the parcel of a whole order.
	 *
	 * The package passed to the filters is built from the order lines: each
	 * `contents` item carries the cart item keys `product_id`, `variation_id`,
	 * `variation`, `quantity`, `data`, `line_tax_data`, `line_subtotal`,
	 * `line_subtotal_tax`, `line_total` and `line_tax`; the package carries
	 * `contents_cost` and `destination`. Cart-only keys (`applied_coupons`,
	 * `user`, `cart_subtotal`) are absent; the order is the filters' last argument.
	 *
	 * @since 1.10.2
	 *
	 * @param \WC_Order $order Order being shipped.
	 * @return array{weight: float, length: float, width: float, height: float}
	 */
	public function for_order( \WC_Order $order ): array {
		$contents      = array();
		$contents_cost = 0.0;

		foreach ( $order->get_items() as $item_id => $item ) {
			$product = $item->get_product();

			if ( ! $product ) {
				continue;
			}

			// The keys WooCommerce gives a cart item, so a package filter reads
			// the same fields at checkout and for the label.
			$contents[ $item_id ] = array(
				'product_id'        => (int) $item->get_product_id(),
				'variation_id'      => (int) $item->get_variation_id(),
				'variation'         => self::item_variation( $item ),
				'quantity'          => (int) $item->get_quantity(),
				'data'              => $product,
				'line_tax_data'     => $item->get_taxes(),
				'line_subtotal'     => (float) $item->get_subtotal(),
				'line_subtotal_tax' => (float) $item->get_subtotal_tax(),
				'line_total'        => (float) $item->get_total(),
				'line_tax'          => (float) $item->get_total_tax(),
			);
			// Only a line the checkout recorded as not shipped carries the key.
			if ( false === self::recorded_needs_shipping( $item ) ) {
				$contents[ $item_id ][ self::LINE_NEEDS_SHIPPING_KEY ] = false;
			}
			$contents_cost += (float) $item->get_total();
		}

		$package = array(
			'contents'      => $contents,
			'contents_cost' => $contents_cost,
			'destination'   => array(
				'country'   => $order->get_shipping_country(),
				'state'     => $order->get_shipping_state(),
				'postcode'  => $order->get_shipping_postcode(),
				'city'      => $order->get_shipping_city(),
				'address'   => $order->get_shipping_address_1(),
				'address_2' => $order->get_shipping_address_2(),
			),
		);

		return $this->for_package( $package, $order );
	}

	/**
	 * Whether an order line was shipped, as the order was placed.
	 *
	 * The checkout records it on the line (META_NEEDS_SHIPPING), so a later
	 * change of the catalogue (a product made virtual, a bundle changed) does
	 * not reclassify a placed order. An order from before that record has no
	 * value and its lines all count, as they did before the record existed;
	 * only a recorded 'no' leaves a line out.
	 *
	 * @param \WC_Order_Item $item Order line item.
	 * @return bool
	 */
	public static function line_needs_shipping( $item ): bool {
		$recorded = self::recorded_needs_shipping( $item );

		return null === $recorded || $recorded;
	}

	/**
	 * What the checkout recorded on an order line, or null for an order from before the record.
	 *
	 * @param \WC_Order_Item $item Order line item.
	 * @return bool|null
	 */
	private static function recorded_needs_shipping( $item ): ?bool {
		$recorded = method_exists( $item, 'get_meta' ) ? (string) $item->get_meta( self::META_NEEDS_SHIPPING, true ) : '';

		return in_array( $recorded, array( 'yes', 'no' ), true ) ? 'yes' === $recorded : null;
	}

	/**
	 * Record on a new order line whether its product needs shipping.
	 *
	 * Hooked to `woocommerce_checkout_create_order_line_item`, which classic
	 * and Store API checkout both fire for each line.
	 *
	 * @param \WC_Order_Item_Product $item          Order line item.
	 * @param string                 $cart_item_key Cart item key.
	 * @param array<string, mixed>   $values        Cart item values.
	 * @return void
	 */
	public static function record_needs_shipping( $item, $cart_item_key, $values ): void {
		unset( $cart_item_key );

		$product = is_array( $values ) && isset( $values['data'] ) && is_object( $values['data'] ) ? $values['data'] : null;
		if ( null === $product || ! method_exists( $item, 'add_meta_data' ) ) {
			return;
		}

		$item->add_meta_data( self::META_NEEDS_SHIPPING, self::product_needs_shipping( $product ) ? 'yes' : 'no', true );
	}

	/**
	 * Whether a line's product is shipped in the parcel.
	 *
	 * WC_Product::needs_shipping() is false for virtual and downloadable products and
	 * for whatever a product-bundle plugin does not ship on its own, for a cart item
	 * and for an order line alike. Counting those lines would inflate the parcel.
	 *
	 * @param object $product The line's product.
	 * @return bool
	 */
	public static function product_needs_shipping( $product ): bool {
		return ! method_exists( $product, 'needs_shipping' ) || (bool) $product->needs_shipping();
	}

	/**
	 * The variation attributes of an order line, keyed like a cart item's `variation`.
	 *
	 * Mirrors how WooCommerce rebuilds a cart from an order (order again).
	 *
	 * @param \WC_Order_Item_Product $item Order line.
	 * @return array<string, mixed>
	 */
	private static function item_variation( $item ): array {
		$variation = array();

		if ( ! $item->get_variation_id() ) {
			return $variation;
		}

		foreach ( $item->get_meta_data() as $meta ) {
			$data = $meta->get_data();
			if ( taxonomy_is_product_attribute( $data['key'] ) || meta_is_product_attribute( $data['key'], $data['value'], $item->get_product_id() ) ) {
				$variation[ 'attribute_' . $data['key'] ] = $data['value'];
			}
		}

		return $variation;
	}

	/**
	 * Apply the `shipbg_package_dimensions` filter and validate its result.
	 *
	 * @param array{length: float, width: float, height: float} $dimensions Computed dimensions.
	 * @param array<string, mixed>                              $package    WooCommerce shipping package.
	 * @param string                                            $strategy   Strategy that produced them.
	 * @param \WC_Order|null                                    $order      The order being shipped; null at checkout.
	 * @return array{length: float, width: float, height: float}
	 */
	private function filter_dimensions( array $dimensions, array $package, string $strategy, ?\WC_Order $order ): array {
		/**
		 * Filters the computed package dimensions.
		 *
		 * Applies to the checkout quote AND to shipment creation / the order
		 * screen; `$order` is null at checkout and the order being shipped
		 * otherwise. Runs before the quote request (and its cache key) is
		 * built, so the quote reflects the filtered value. Values are in the
		 * store's dimension unit, like the computed ones.
		 *
		 * Invariants: the result must be an array with exactly the numeric keys
		 * `length`, `width` and `height`, each greater than zero. An invalid
		 * result is logged and the computed dimensions are kept.
		 *
		 * @since 1.10.0
		 * @since 1.10.2 Also applies to shipment creation and the order screen; `$order` added.
		 *
		 * @param array{length: float, width: float, height: float} $dimensions Computed dimensions.
		 * @param array<string, mixed>                              $package    WooCommerce shipping package.
		 * @param string                                            $strategy   Strategy that produced them (`largest` or `sum`).
		 * @param \WC_Order|null                                    $order      The order being shipped; null at checkout.
		 */
		$filtered = apply_filters( 'shipbg_package_dimensions', $dimensions, $package, $strategy, $order );

		$valid = is_array( $filtered ) && 3 === count( $filtered );
		if ( $valid ) {
			foreach ( array( 'length', 'width', 'height' ) as $key ) {
				if ( ! isset( $filtered[ $key ] ) || ! is_numeric( $filtered[ $key ] ) || (float) $filtered[ $key ] <= 0 ) {
					$valid = false;
					break;
				}
			}
		}

		if ( ! $valid ) {
			Logger::error( 'shipbg_package_dimensions returned invalid dimensions; keeping the computed ones.' );
			return $dimensions;
		}

		return array(
			'length' => (float) $filtered['length'],
			'width'  => (float) $filtered['width'],
			'height' => (float) $filtered['height'],
		);
	}
}
