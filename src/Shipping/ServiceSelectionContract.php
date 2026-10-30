<?php
/**
 * Which checkout shape the served API contract asks for.
 *
 * @package ShipBG\WooCommerce\Shipping
 */

namespace ShipBG\WooCommerce\Shipping;

defined( 'ABSPATH' ) || exit;

/**
 * From contract `2026-10-28` on the backend quotes every carrier service the
 * merchant offers, and the checkout shows one choice per carrier service.
 * Under the contracts before it the checkout keeps one choice per carrier.
 *
 * The contract the backend served travels with the delivery options as
 * `_api_version` (stamped by RateService from the response header). Options
 * without it are treated as served before `2026-10-28`.
 */
final class ServiceSelectionContract {

	/**
	 * First contract whose checkout lists every carrier service.
	 */
	public const SINCE = '2026-10-28';

	/**
	 * Delivery options key holding the contract that served them.
	 */
	public const VERSION_KEY = '_api_version';

	/**
	 * Whether these delivery options list every carrier service.
	 *
	 * Contract ids are ISO dates (`2026-07` included), so string order is
	 * contract order.
	 *
	 * @param  array<string, mixed> $delivery_options Delivery options payload.
	 * @return bool
	 */
	public static function lists_every_service( array $delivery_options ): bool {
		$version = isset( $delivery_options[ self::VERSION_KEY ] ) ? (string) $delivery_options[ self::VERSION_KEY ] : '';

		return '' !== $version && strcmp( $version, self::SINCE ) >= 0;
	}

	/**
	 * Service name the order keeps for the order screen (`_shipbg_service_name`).
	 *
	 * The backend's `checkout_name` when the merchant named the service,
	 * else the carrier's `service_name`. Checkout itself shows a service name
	 * only when the merchant gave one.
	 *
	 * @param  array<string, mixed> $option Backend option.
	 * @return string Empty when the option carries neither.
	 */
	public static function order_service_name( array $option ): string {
		foreach ( array( 'checkout_name', 'service_name' ) as $key ) {
			$name = isset( $option[ $key ] ) && is_string( $option[ $key ] ) ? trim( $option[ $key ] ) : '';
			if ( '' !== $name ) {
				return $name;
			}
		}

		return '';
	}

	/**
	 * Name of a pickup option whose carrier offers several services at its office.
	 *
	 * Returns "<office name> · <checkout name>" (`location_name`, and the
	 * backend's `checkout_name`: the name the merchant gave the service; an
	 * unnamed service has none) when the carrier quotes more than one service at the option's
	 * `pickup_point_id`. Otherwise, or when either name is missing, returns an
	 * empty string and the checkout keeps its usual pickup label.
	 *
	 * @param  array<string, mixed> $option         Backend pickup option.
	 * @param  array<int, mixed>    $pickup_options Every pickup option of the payload.
	 * @return string
	 */
	public static function pickup_service_label( array $option, array $pickup_options ): string {
		$office        = isset( $option['location_name'] ) ? trim( (string) $option['location_name'] ) : '';
		$checkout_name = isset( $option['checkout_name'] ) ? trim( (string) $option['checkout_name'] ) : '';
		$carrier       = isset( $option['carrier'] ) ? (string) $option['carrier'] : '';
		$point         = isset( $option['pickup_point_id'] ) ? (string) $option['pickup_point_id'] : '';
		if ( '' === $office || '' === $checkout_name || '' === $carrier || '' === $point ) {
			return '';
		}

		$services = array();
		foreach ( $pickup_options as $other ) {
			if ( is_array( $other ) && (string) ( $other['carrier'] ?? '' ) === $carrier && (string) ( $other['pickup_point_id'] ?? '' ) === $point ) {
				$services[ (string) ( $other['service_code'] ?? '' ) ] = true;
			}
		}

		return count( $services ) > 1 ? $office . ' · ' . $checkout_name : '';
	}

	/**
	 * Service code segment of a backend option id (`carrier:service_code:type[:point]`).
	 *
	 * @param  string $option_id Backend option id.
	 * @return string Empty when the id carries no service segment.
	 */
	public static function service_code_from_option_id( string $option_id ): string {
		$parts = explode( ':', $option_id );

		return isset( $parts[1] ) ? (string) $parts[1] : '';
	}
}
