<?php
/**
 * OptimizedCheckoutPresentation file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.8.0
 */

namespace ShipBG\WooCommerce\Shipping;

use ShipBG\WooCommerce\Blocks\BlockCheckoutContext;
use ShipBG\WooCommerce\Settings\CheckoutModeSetting;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adds enhanced-checkout presentation through native WooCommerce hooks.
 *
 * @since 1.8.0
 */
class OptimizedCheckoutPresentation {

	/**
	 * Default carrier order for enhanced checkout.
	 *
	 * @var array<int, string>
	 */
	private const DEFAULT_CARRIER_ORDER = array( 'econt', 'speedy', 'sameday', 'boxnow', 'pigeon', 'postone', 'direx', 'bgpost', 'a1post' );

	/**
	 * Default delivery-type order within each carrier.
	 *
	 * @var array<int, string>
	 */
	private const DEFAULT_DELIVERY_TYPE_ORDER = array( 'home_delivery', 'office', 'locker', 'postbox', 'pickup' );

	/**
	 * Register checkout hooks and filters.
	 *
	 * @return void
	 */
	public function init_hooks(): void {
		\add_action( 'woocommerce_before_checkout_billing_form', array( $this, 'handle_before_checkout_billing_form' ), 5 );
		\add_filter( 'woocommerce_cart_item_name', array( $this, 'filter_checkout_cart_item_name' ), 20, 3 );
		\add_filter( 'woocommerce_cart_needs_shipping_address', array( $this, 'filter_cart_needs_shipping_address' ) );
		\add_filter( 'woocommerce_checkout_posted_data', array( $this, 'filter_checkout_posted_data' ) );
		\add_filter( 'woocommerce_cart_shipping_method_full_label', array( $this, 'filter_shipping_method_label' ), 20, 2 );
		\add_filter( 'woocommerce_package_rates', array( $this, 'filter_package_rates' ), 20, 2 );
	}

	/**
	 * Group enhanced-checkout rates by carrier and then delivery type.
	 *
	 * @param array<string, mixed> $rates   WooCommerce package rates.
	 * @param array<string, mixed> $package WooCommerce package data.
	 * @return array<string, mixed>
	 */
	public function filter_package_rates( $rates, $package ): array {
		if ( ! $this->is_active_checkout() || ! is_array( $rates ) ) {
			return is_array( $rates ) ? $rates : array();
		}

		/**
		 * Filters carrier order in Enhanced checkout.
		 *
		 * Carriers omitted from the list remain grouped after listed carriers.
		 * Non-ShipBG WooCommerce methods remain after ShipBG rates.
		 *
		 * @param array<int, string> $carrier_order Carrier slugs in display order.
		 * @param array<string, mixed> $package WooCommerce package data.
		 *
		 * @since 1.8.0
		 */
		$carrier_order = \apply_filters( 'shipbg_enhanced_checkout_carrier_order', self::DEFAULT_CARRIER_ORDER, $package );

		/**
		 * Filters delivery-type order within every Enhanced checkout carrier group.
		 *
		 * @param array<int, string> $delivery_type_order Delivery type slugs.
		 * @param array<string, mixed> $package WooCommerce package data.
		 *
		 * @since 1.8.0
		 */
		$delivery_type_order = \apply_filters( 'shipbg_enhanced_checkout_delivery_type_order', self::DEFAULT_DELIVERY_TYPE_ORDER, $package );

		$carrier_order       = is_array( $carrier_order ) ? array_values( $carrier_order ) : self::DEFAULT_CARRIER_ORDER;
		$delivery_type_order = is_array( $delivery_type_order ) ? array_values( $delivery_type_order ) : self::DEFAULT_DELIVERY_TYPE_ORDER;
		$carrier_ranks       = array_flip( $carrier_order );
		$delivery_type_ranks = array_flip( $delivery_type_order );
		$sorted              = array();

		foreach ( $rates as $rate_id => $rate ) {
			$meta     = $this->shipbg_rate_meta( $rate );
			$carrier  = $meta['carrier'];
			$type     = $meta['delivery_type'];
			$sorted[] = array(
				'id'           => $rate_id,
				'rate'         => $rate,
				'index'        => count( $sorted ),
				'is_shipbg'    => '' !== $carrier && '' !== $type,
				'carrier'      => $carrier,
				'carrier_rank' => isset( $carrier_ranks[ $carrier ] ) ? (int) $carrier_ranks[ $carrier ] : count( $carrier_ranks ),
				'type_rank'    => isset( $delivery_type_ranks[ $type ] ) ? (int) $delivery_type_ranks[ $type ] : count( $delivery_type_ranks ),
			);
		}

		usort(
			$sorted,
			static function ( array $left, array $right ): int {
				if ( $left['is_shipbg'] !== $right['is_shipbg'] ) {
					return $left['is_shipbg'] ? -1 : 1;
				}
				if ( ! $left['is_shipbg'] ) {
					return $left['index'] <=> $right['index'];
				}
				if ( $left['carrier_rank'] !== $right['carrier_rank'] ) {
					return $left['carrier_rank'] <=> $right['carrier_rank'];
				}
				if ( $left['carrier'] !== $right['carrier'] ) {
					return strcmp( $left['carrier'], $right['carrier'] );
				}
				if ( $left['type_rank'] !== $right['type_rank'] ) {
					return $left['type_rank'] <=> $right['type_rank'];
				}

				return $left['index'] <=> $right['index'];
			}
		);

		$rates = array();
		foreach ( $sorted as $entry ) {
			$rates[ $entry['id'] ] = $entry['rate'];
		}

		return $rates;
	}

	/**
	 * Use the billing address for delivery in enhanced checkout.
	 *
	 * This removes WooCommerce's "Ship to a different address?" branch while
	 * leaving the classic checkout and every native billing field untouched.
	 *
	 * @param bool $needs_shipping_address Whether WooCommerce needs separate shipping fields.
	 * @return bool
	 */
	public function filter_cart_needs_shipping_address( $needs_shipping_address ): bool {
		if ( ! $this->is_active_checkout() ) {
			return (bool) $needs_shipping_address;
		}

		return false;
	}

	/**
	 * Persist the billing address as the shipping address in enhanced checkout.
	 *
	 * Hiding the separate shipping fieldset makes WooCommerce skip the shipping
	 * fields while reading the posted checkout. Mirror the native copy in
	 * WC_Checkout::get_posted_data(): only for a cart that needs shipping, and
	 * every shipping field is written, as an empty string when billing did not
	 * post the counterpart.
	 *
	 * @param mixed $data Posted checkout data.
	 * @return mixed
	 */
	public function filter_checkout_posted_data( $data ) {
		if ( ! is_array( $data ) || ! $this->is_active_checkout() || ! empty( $data['ship_to_different_address'] ) ) {
			return $data;
		}

		if ( ! function_exists( 'WC' ) || ! is_object( \WC() ) ) {
			return $data;
		}

		$cart = \WC()->cart;
		if ( ! $cart || ! $cart->needs_shipping() ) {
			return $data;
		}

		foreach ( array_keys( \WC()->checkout()->get_checkout_fields( 'shipping' ) ) as $key ) {
			$billing_key  = 'billing_' . substr( (string) $key, 9 );
			$data[ $key ] = isset( $data[ $billing_key ] ) ? $data[ $billing_key ] : '';
		}

		return $data;
	}

	/**
	 * Keep native rate labels scannable in the enhanced card layout.
	 *
	 * WooCommerce omits the price entirely for zero-cost methods. Enhanced
	 * checkout labels those methods as free and removes only the punctuation
	 * WooCommerce places immediately before a formatted price.
	 *
	 * @param string            $label  Native shipping-method label HTML.
	 * @param \WC_Shipping_Rate $method Shipping rate.
	 * @return string
	 */
	public function filter_shipping_method_label( $label, $method ): string {
		$label = (string) $label;
		if ( ! $this->is_active_checkout() || ! is_object( $method ) || ! method_exists( $method, 'get_cost' ) ) {
			return $label;
		}

		$meta = $this->shipbg_rate_meta( $method );
		if ( '' !== $meta['carrier'] && '' !== $meta['delivery_type'] && method_exists( $method, 'get_label' ) ) {
			$native_label = (string) $method->get_label();

			/**
			 * Filters one ShipBG rate label in Enhanced checkout.
			 *
			 * @param string            $rate_label    Current plain-text rate label.
			 * @param string            $carrier      Carrier slug.
			 * @param string            $delivery_type Delivery type slug.
			 * @param \WC_Shipping_Rate $method        WooCommerce shipping rate.
			 *
			 * @since 1.8.0
			 */
			$rate_label = (string) \apply_filters(
				'shipbg_enhanced_checkout_rate_label',
				$native_label,
				$meta['carrier'],
				$meta['delivery_type'],
				$method
			);

			$label = (string) preg_replace(
				'/^' . preg_quote( $native_label, '/' ) . '/',
				\esc_html( $rate_label ),
				$label,
				1
			);
		}

		if ( $this->is_unpriced_unavailable( $method ) ) {
			// No price was ever quoted for this cart: label and reason only.
			$label = (string) preg_replace( '/:\s*(?=<span[^>]*woocommerce-Price-amount)/', '', $label, 1 );
		} elseif ( 0.0 === (float) $method->get_cost() ) {
			$label .= '<span class="shipbg-enhanced-rate-price">' . \esc_html__( 'Free', 'shipbg-for-woocommerce' ) . '</span>';
		} else {
			$label = (string) preg_replace( '/:\s*(?=<span[^>]*woocommerce-Price-amount)/', '', $label, 1 );
		}

		return $label . $this->unavailable_reason_markup( $method );
	}

	/**
	 * True for a refused rate emitted without any known price.
	 *
	 * @param object $method WooCommerce shipping rate.
	 * @return bool
	 */
	private function is_unpriced_unavailable( object $method ): bool {
		if ( ! method_exists( $method, 'get_meta_data' ) ) {
			return false;
		}

		$meta = (array) $method->get_meta_data();

		return 'yes' === ( $meta[ UnavailableRate::UNPRICED_META_KEY ] ?? '' ) && ! empty( $meta[ UnavailableRate::META_KEY ] );
	}

	/**
	 * The carrier's refusal under a rate kept on screen after the address was rejected.
	 *
	 * The rate keeps its last known price for orientation; this line tells the
	 * customer why it cannot be ordered and what to do. See
	 * {@see ShipBGShippingMethod::keep_rejected_home_options()}.
	 *
	 * @param object $method WooCommerce shipping rate.
	 * @return string Empty when the rate is orderable.
	 */
	private function unavailable_reason_markup( object $method ): string {
		if ( ! method_exists( $method, 'get_meta_data' ) ) {
			return '';
		}

		$meta   = (array) $method->get_meta_data();
		$reason = isset( $meta[ UnavailableRate::META_KEY ] ) ? trim( (string) $meta[ UnavailableRate::META_KEY ] ) : '';
		if ( '' === $reason ) {
			return '';
		}

		return '<span class="shipbg-enhanced-rate-unavailable" role="alert">' . \esc_html( UnavailableRate::customer_notice( $reason ) ) . '</span>';
	}

	/**
	 * Render the identity-section heading before WooCommerce's native fields.
	 *
	 * @internal
	 *
	 * @return void
	 */
	public function handle_before_checkout_billing_form(): void {
		if ( ! $this->is_active_checkout() ) {
			return;
		}

		/**
		 * Filters whether ShipBG should render its generic identity heading.
		 *
		 * Checkout builders may return false when their native fieldset owns
		 * the equivalent heading.
		 *
		 * @param bool $render Whether to render the heading.
		 *
		 * @since 1.8.3
		 */
		if ( ! \apply_filters( 'shipbg_enhanced_checkout_render_identity_heading', true ) ) {
			return;
		}

		echo '<h3 class="shipbg-enhanced-section-title shipbg-enhanced-section-title--identity">' . \esc_html__( 'Your details', 'shipbg-for-woocommerce' ) . '</h3>';
	}

	/**
	 * Add the native product thumbnail to checkout review item names.
	 *
	 * @param string $product_name  Filtered product name HTML.
	 * @param array  $cart_item     WooCommerce cart item.
	 * @param string $cart_item_key Cart item key.
	 * @return string
	 */
	public function filter_checkout_cart_item_name( $product_name, $cart_item, $cart_item_key ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		if ( ! $this->is_active_checkout() || false !== strpos( (string) $product_name, 'shipbg-enhanced-product' ) ) {
			return (string) $product_name;
		}

		$product = is_array( $cart_item ) ? ( $cart_item['data'] ?? null ) : null;
		if ( ! is_object( $product ) || ! method_exists( $product, 'get_image' ) ) {
			return (string) $product_name;
		}

		$thumbnail = $product->get_image(
			'woocommerce_thumbnail',
			array( 'class' => 'shipbg-enhanced-product__image' )
		);

		if ( '' === trim( (string) $thumbnail ) ) {
			return (string) $product_name;
		}

		return sprintf(
			'<span class="shipbg-enhanced-product">%1$s<span class="shipbg-enhanced-product__name">%2$s</span></span>',
			\wp_kses_post( $thumbnail ),
			\wp_kses_post( (string) $product_name )
		);
	}

	/**
	 * Whether the current request renders the enhanced classic checkout.
	 *
	 * @return bool
	 */
	private function is_active_checkout(): bool {
		if ( ! CheckoutModeSetting::is_optimized() || ! function_exists( 'is_checkout' ) || ! \is_checkout() ) {
			return false;
		}
		if ( BlockCheckoutContext::is_block_request() ) {
			return false;
		}

		return ! function_exists( 'is_order_received_page' ) || ! \is_order_received_page();
	}

	/**
	 * Read the ShipBG metadata used only for presentation.
	 *
	 * @param mixed $method WooCommerce shipping rate.
	 * @return array{carrier: string, delivery_type: string}
	 */
	private function shipbg_rate_meta( $method ): array {
		if ( ! is_object( $method ) || ! method_exists( $method, 'get_meta_data' ) ) {
			return array(
				'carrier'       => '',
				'delivery_type' => '',
			);
		}

		$meta = (array) $method->get_meta_data();

		return array(
			'carrier'       => isset( $meta['_shipbg_carrier'] ) ? (string) $meta['_shipbg_carrier'] : '',
			'delivery_type' => isset( $meta['_shipbg_delivery_type'] ) ? (string) $meta['_shipbg_delivery_type'] : '',
		);
	}
}
