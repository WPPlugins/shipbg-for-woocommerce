<?php
/**
 * OrderMetaWriter file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Shipping;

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

		$pickup_id   = (string) $item->get_meta( '_shipbg_pickup_point_id', true );
		$pickup_name = (string) $item->get_meta( '_shipbg_pickup_point_name', true );

		// Optimized mode: the rate's pickup_point_id is the DEFAULT (first nearby
		// option from the backend). If the customer changed it via the optimized
		// sub-form (map modal or search), the override lives in WC session under
		// `shipbg_carrier_point_id` (bare id) + `shipbg_pickup_point_name`.
		if ( 'optimized' === (string) $item->get_meta( '_shipbg_mode', true ) && function_exists( 'WC' ) && is_object( \WC() ) && isset( \WC()->session ) ) {
			$session_pickup_id   = (string) \WC()->session->get( 'shipbg_carrier_point_id', '' );
			$session_pickup_name = (string) \WC()->session->get( 'shipbg_pickup_point_name', '' );
			if ( '' !== $session_pickup_id ) {
				$pickup_id = $session_pickup_id;
			}
			if ( '' !== $session_pickup_name ) {
				$pickup_name = $session_pickup_name;
			}
		}
		$rate_amount   = (string) $item->get_meta( '_shipbg_rate_amount', true );
		$rate_currency = (string) $item->get_meta( '_shipbg_rate_currency', true );
		$rate_snapshot = (string) $item->get_meta( '_shipbg_rate_snapshot', true );

		$chosen_option      = $this->find_selected_delivery_option();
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
	 * Whether the given option delivery_type is pickup-style.
	 *
	 * @param  string $delivery_type Delivery option type.
	 * @return bool
	 */
	private function is_pickup_delivery_type( string $delivery_type ): bool {
		return in_array( $delivery_type, array( 'office', 'locker', 'postbox' ), true );
	}
}
