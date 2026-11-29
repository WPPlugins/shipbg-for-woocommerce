<?php
/**
 * OrderMetaWriter file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Shipping;

use ShipBG\WooCommerce\Services\CarrierService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * OrderMetaWriter.
 *
 * Persists ShipBG-prefixed meta onto both the WC_Order_Item_Shipping and the
 * WC_Order. Extracted from ClassicCheckoutHandler::save_order_shipping_item_meta()
 * with one corrected behaviour:
 *
 *   carrier / service_code / carrier_account_id are sourced from the
 *   user-selected option (looked up via shipbg_selected_option_id in the
 *   shipbg_delivery_options session) — NOT from the rate template's
 *   meta_data. The rate template carries the *cheapest* carrier from
 *   ShipBGShippingMethod::process_delivery_options()'s collapse, which can
 *   diverge from the user's actual pick (e.g. picked Econt office while the
 *   rate template stored Speedy office because Speedy was cheaper).
 *
 * Pickup point id/name, rate amount/currency, and rate snapshot still come
 * from the item meta — they describe the destination + price the user
 * actually agreed to and are correctly written by the rate emission code.
 *
 * @since 1.0.0
 */
class OrderMetaWriter {

	/**
	 * Order meta that checkout derives from the customer's ShipBG choice.
	 *
	 * @var string[]
	 */
	const CHECKOUT_META_KEYS = array(
		'_shipbg_pickup_point_id',
		'_shipbg_pickup_point_name',
		'_shipbg_carrier',
		'_shipbg_service_code',
		'_shipbg_service_name',
		'_shipbg_carrier_account_id',
		'_shipbg_service_type',
		'_shipbg_pickup_fallback',
		'_shipbg_fallback_office_request',
		'_shipbg_rate_amount',
		'_shipbg_rate_currency',
		'_shipbg_rate_snapshot',
	);

	/**
	 * Drop checkout's ShipBG choice from an order that ships with another method.
	 *
	 * Checkout reuses its order: the Blocks draft order, or a classic order
	 * still awaiting payment. A ShipBG pick saved on an earlier pass stays on
	 * that order unless it is removed once the final shipping lines are known.
	 *
	 * @param  \WC_Order $order Order being placed.
	 * @return void
	 */
	public static function forget_on_foreign_order( $order ): void {
		if ( ShipBGMethodId::order_ships_with_shipbg( $order ) ) {
			return;
		}
		foreach ( self::CHECKOUT_META_KEYS as $key ) {
			$order->delete_meta_data( $key );
		}
	}

	/**
	 * Copy canonical shipping meta from the rate / session onto the item + order.
	 *
	 * @param  \WC_Order_Item_Shipping $item   Shipping item.
	 * @param  \WC_Order               $order  Order object.
	 * @return void
	 */
	public function persist( $item, $order ): void {
		if ( ! is_object( $item ) || ! method_exists( $item, 'update_meta_data' ) ) {
			return;
		}
		if ( ! is_object( $order ) || ! method_exists( $order, 'update_meta_data' ) ) {
			return;
		}
		// The checkout hook fires for every shipping line. A line of another
		// method (flat rate, local pickup, another carrier's plugin) is not a
		// ShipBG shipment, even when the session still holds a ShipBG pick.
		if ( ! ShipBGMethodId::is_shipbg( (string) $item->get_method_id() ) ) {
			return;
		}

		// The quoted point's display data belongs to the checkout rate only.
		$item->delete_meta_data( PickupRatePoint::META_KEY );

		$pickup_id   = (string) $item->get_meta( '_shipbg_pickup_point_id', true );
		$pickup_name = (string) $item->get_meta( '_shipbg_pickup_point_name', true );

		// Optimized mode: the rate is quoted to its own pickup point, so the order
		// keeps that point. The session's point name (with the address) is only
		// taken for the same point; checkout validation refuses any other point,
		// and it is never substituted here.
		if ( 'optimized' === (string) $item->get_meta( '_shipbg_mode', true ) && function_exists( 'WC' ) && is_object( \WC() ) && isset( \WC()->session ) ) {
			$session_pickup_id   = (string) \WC()->session->get( 'shipbg_carrier_point_id', '' );
			$session_pickup_name = (string) \WC()->session->get( 'shipbg_pickup_point_name', '' );
			$is_fallback_rate    = 'yes' === (string) $item->get_meta( ShipBGShippingMethod::FALLBACK_RATE_META_KEY, true );
			// The outage fallback rate has no point: the buyer's free-text office is kept.
			if ( '' !== $session_pickup_name && ( $is_fallback_rate || ( '' !== $pickup_id && $session_pickup_id === $pickup_id ) ) ) {
				$pickup_name = $session_pickup_name;
			}
		}
		$rate_amount   = (string) $item->get_meta( '_shipbg_rate_amount', true );
		$rate_currency = (string) $item->get_meta( '_shipbg_rate_currency', true );
		$rate_snapshot = (string) $item->get_meta( '_shipbg_rate_snapshot', true );

		// A Blocks rate carries its own identity. The classic session selection
		// is not written for Blocks, so it must not name the carrier of the order.
		$chosen_option      = 'block' === (string) $item->get_meta( '_shipbg_mode', true ) ? null : $this->find_selected_delivery_option();
		$carrier            = $this->resolve_carrier( $item, $chosen_option );
		$service_code       = $this->resolve_service_code( $item, $chosen_option );
		$carrier_account_id = $this->resolve_carrier_account_id( $item, $chosen_option );
		$service_type       = $this->resolve_service_type( $item, $chosen_option, $pickup_id );

		$is_fallback_office = in_array( $service_type, array( 'door_to_office', 'office_to_office' ), true ) && '' === trim( $pickup_id ) && '' !== trim( $pickup_name );

		$item->update_meta_data( '_shipbg_pickup_point_id', $pickup_id );
		$item->update_meta_data( '_shipbg_pickup_point_name', $pickup_name );
		$item->update_meta_data( '_shipbg_carrier', $carrier );
		$item->update_meta_data( '_shipbg_service_code', $service_code );
		$item->update_meta_data( '_shipbg_carrier_account_id', $carrier_account_id );
		$item->update_meta_data( '_shipbg_service_type', $service_type );
		$item->update_meta_data( 'service_type', $service_type );
		$item->update_meta_data( '_shipbg_pickup_fallback', $is_fallback_office ? 'yes' : 'no' );

		$order->update_meta_data( '_shipbg_pickup_point_id', $pickup_id );
		$order->update_meta_data( '_shipbg_pickup_point_name', $pickup_name );
		$order->update_meta_data( '_shipbg_carrier', $carrier );
		$order->update_meta_data( '_shipbg_service_code', $service_code );
		$order->update_meta_data( '_shipbg_carrier_account_id', $carrier_account_id );
		$order->update_meta_data( '_shipbg_service_type', $service_type );
		$order->update_meta_data( '_shipbg_pickup_fallback', $is_fallback_office ? 'yes' : 'no' );

		if ( $is_fallback_office ) {
			$item->update_meta_data( '_shipbg_fallback_office_request', $pickup_name );
			$order->update_meta_data( '_shipbg_fallback_office_request', $pickup_name );
		}

		if ( '' !== $rate_amount && is_numeric( $rate_amount ) ) {
			$order->update_meta_data( '_shipbg_rate_amount', (string) (int) $rate_amount );
		}
		if ( '' !== $rate_currency ) {
			$order->update_meta_data( '_shipbg_rate_currency', $rate_currency );
		}
		if ( '' !== $rate_snapshot ) {
			$item->update_meta_data( '_shipbg_rate_snapshot', $rate_snapshot );
			$order->update_meta_data( '_shipbg_rate_snapshot', $rate_snapshot );
		}

		$service_name = $this->resolve_service_name( $item, $chosen_option );
		if ( '' !== $service_name ) {
			$item->update_meta_data( '_shipbg_service_name', $service_name );
			$order->update_meta_data( '_shipbg_service_name', $service_name );
		} else {
			$item->delete_meta_data( '_shipbg_service_name' );
		}

		$this->name_carrier_in_title( $item, $carrier );
	}

	/**
	 * Service name of the chosen option for the order screen (contract 2026-10-28), falling back to the rate-item meta.
	 *
	 * From that contract on it is the merchant's `checkout_name`, else the
	 * carrier's `service_name` (ServiceSelectionContract::order_service_name());
	 * the backend sends no `checkout_name` before it.
	 *
	 * @param  \WC_Order_Item_Shipping   $item           Shipping item.
	 * @param  array<string, mixed>|null $chosen_option  Looked-up option.
	 * @return string
	 */
	private function resolve_service_name( $item, ?array $chosen_option ): string {
		if ( null !== $chosen_option ) {
			if ( $this->serves_every_service() ) {
				return ServiceSelectionContract::order_service_name( $chosen_option );
			}
			return isset( $chosen_option['checkout_name'] ) && is_string( $chosen_option['checkout_name'] ) ? trim( $chosen_option['checkout_name'] ) : '';
		}
		return trim( (string) $item->get_meta( '_shipbg_service_name', true ) );
	}

	/**
	 * Put the carrier the customer chose into a Standard checkout line's name.
	 *
	 * Standard checkout has two rows, "To address" and "To pickup point"; the
	 * carrier is picked afterwards on the delivery cards. Without this the
	 * order's "Shipping:" line, emails and invoices read "via To pickup point"
	 * with no carrier. Per-option rows (Optimized, Blocks) carry `_shipbg_mode`
	 * and already name their carrier; the merchant's outage fallback names none.
	 *
	 * @param \WC_Order_Item_Shipping $item    Shipping item.
	 * @param string                  $carrier Chosen carrier slug.
	 */
	private function name_carrier_in_title( $item, string $carrier ): void {
		// The marker is only needed here, during order creation; WooCommerce
		// copied it from the rate onto the item, so drop it once read.
		$own_label = (string) $item->get_meta( '_shipbg_own_label', true );
		$item->delete_meta_data( '_shipbg_own_label' );

		if ( ! method_exists( $item, 'get_method_title' ) || ! method_exists( $item, 'set_method_title' ) ) {
			return;
		}
		if ( '' !== (string) $item->get_meta( '_shipbg_mode', true ) || '' === $carrier || 'fallback' === $carrier ) {
			return;
		}

		// Only a title the plugin itself assigned: the rate records the label it
		// built before the label filter ran, and records nothing when a filter
		// changed it. An extension's title is never touched.
		$title = (string) $item->get_method_title();
		$name  = CarrierService::display_name( $carrier );
		if ( '' === $title || $title !== $own_label || false !== stripos( $title, $name ) ) {
			return;
		}

		$item->set_method_title(
			sprintf(
				/* translators: 1: carrier name, 2: delivery type, e.g. "To address". */
				__( '%1$s — %2$s', 'shipbg-for-woocommerce' ),
				$name,
				$title
			)
		);
	}

	/**
	 * Carrier of the user-selected option, falling back to the rate-item meta.
	 *
	 * @param  \WC_Order_Item_Shipping   $item           Shipping item.
	 * @param  array<string, mixed>|null $chosen_option  Looked-up option.
	 * @return string
	 */
	private function resolve_carrier( $item, ?array $chosen_option ): string {
		if ( null !== $chosen_option && true === ( $chosen_option['metadata']['fallback'] ?? false ) ) {
			return 'fallback';
		}
		if ( 'yes' === (string) $item->get_meta( ShipBGShippingMethod::FALLBACK_RATE_META_KEY, true ) ) {
			return 'fallback';
		}
		if ( null !== $chosen_option && isset( $chosen_option['carrier'] ) && '' !== (string) $chosen_option['carrier'] ) {
			return (string) $chosen_option['carrier'];
		}
		return (string) $item->get_meta( '_shipbg_carrier', true );
	}

	/**
	 * Service code of the user-selected option, falling back to the rate-item meta.
	 *
	 * @param  \WC_Order_Item_Shipping   $item           Shipping item.
	 * @param  array<string, mixed>|null $chosen_option  Looked-up option.
	 * @return string
	 */
	private function resolve_service_code( $item, ?array $chosen_option ): string {
		if ( null !== $chosen_option && isset( $chosen_option['service_code'] ) && '' !== (string) $chosen_option['service_code'] ) {
			return (string) $chosen_option['service_code'];
		}
		return (string) $item->get_meta( '_shipbg_service_code', true );
	}

	/**
	 * Carrier account ID of the user-selected option, falling back to the rate-item meta.
	 *
	 * @param  \WC_Order_Item_Shipping   $item           Shipping item.
	 * @param  array<string, mixed>|null $chosen_option  Looked-up option.
	 * @return string
	 */
	private function resolve_carrier_account_id( $item, ?array $chosen_option ): string {
		if ( null !== $chosen_option && isset( $chosen_option['carrier_account_id'] ) && '' !== (string) $chosen_option['carrier_account_id'] ) {
			return (string) $chosen_option['carrier_account_id'];
		}
		return (string) $item->get_meta( '_shipbg_carrier_account_id', true );
	}

	/**
	 * Service type. Derives from the chosen option's delivery_type when
	 * available; otherwise falls back to the item's existing meta; finally
	 * inferred from the presence of a pickup_point_id.
	 *
	 * The composite (including the office-vs-door sender side) is owned by the
	 * backend and carried on each option's `service_type`; the plugin stores it
	 * verbatim — see {@see ServiceType}.
	 *
	 * @param  \WC_Order_Item_Shipping   $item           Shipping item.
	 * @param  array<string, mixed>|null $chosen_option  Looked-up option.
	 * @param  string                    $pickup_id      Pickup point id from the item meta.
	 * @return string
	 */
	private function resolve_service_type( $item, ?array $chosen_option, string $pickup_id ): string {
		if ( null !== $chosen_option && isset( $chosen_option['delivery_type'] ) && '' !== (string) $chosen_option['delivery_type'] ) {
			return ServiceType::from_option(
				isset( $chosen_option['service_type'] ) ? (string) $chosen_option['service_type'] : '',
				$this->is_pickup_delivery_type( (string) $chosen_option['delivery_type'] )
			);
		}
		$existing = (string) $item->get_meta( '_shipbg_service_type', true );
		if ( '' !== $existing ) {
			return $existing;
		}
		return ServiceType::from_option( '', '' !== $pickup_id );
	}

	/**
	 * Find the user-selected delivery option in the cached session payload.
	 *
	 * @return array<string, mixed>|null
	 */
	private function find_selected_delivery_option(): ?array {
		$wc = WC();
		if ( ! is_object( $wc ) || ! isset( $wc->session ) || ! is_object( $wc->session ) ) {
			return null;
		}

		$selected_id      = (string) $wc->session->get( 'shipbg_selected_option_id', '' );
		$delivery_options = $wc->session->get( 'shipbg_delivery_options', null );

		if ( '' === $selected_id || ! is_array( $delivery_options ) ) {
			return null;
		}

		foreach ( array( 'home_options', 'pickup_options', 'recommended' ) as $group ) {
			if ( empty( $delivery_options[ $group ] ) || ! is_array( $delivery_options[ $group ] ) ) {
				continue;
			}
			foreach ( $delivery_options[ $group ] as $option ) {
				if ( is_array( $option ) && isset( $option['id'] ) && (string) $option['id'] === $selected_id ) {
					return $option;
				}
			}
		}

		return null;
	}

	/**
	 * Whether the delivery options in session were served from contract 2026-10-28 on.
	 *
	 * @return bool
	 */
	private function serves_every_service(): bool {
		$wc               = WC();
		$delivery_options = is_object( $wc ) && isset( $wc->session ) && is_object( $wc->session ) ? $wc->session->get( 'shipbg_delivery_options', null ) : null;

		return is_array( $delivery_options ) && ServiceSelectionContract::lists_every_service( $delivery_options );
	}

	/**
	 * Whether the given option delivery_type is pickup-style.
	 *
	 * @param  string $delivery_type Delivery option type.
	 * @return bool
	 */
	private function is_pickup_delivery_type( string $delivery_type ): bool {
		return in_array( $delivery_type, array( 'office', 'locker', 'postbox' ), true );
	}
}
