<?php
/**
 * UnavailableRate file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.8.5
 */

declare(strict_types=1);

namespace ShipBG\WooCommerce\Shipping;

defined( 'ABSPATH' ) || exit;

/**
 * Shared vocabulary for a ShipBG rate the carrier has just refused.
 *
 * When a carrier rejects the recipient address (Econt: "Несъответствие между
 * населено място и пощенски код"), the backend drops that carrier's home
 * option and reports the reason in `errors[]`. {@see ShipBGShippingMethod}
 * keeps emitting the last known home rate under the SAME WooCommerce rate id,
 * flagged with the reason, so the customer's selection and the address form
 * survive and the customer can see what to fix. The flag lives in three
 * places, all defined here:
 *
 *  - rate meta {@see self::META_KEY} → the label under the rate row;
 *  - session {@see self::SESSION_KEY} → checkout validation (classic + Store API)
 *    and the block extension payload;
 *  - session {@see self::SNAPSHOT_SESSION_KEY} → the remembered home options.
 *
 * @since 1.8.5
 */
final class UnavailableRate {

	/**
	 * Rate meta key carrying the customer-facing rejection reason.
	 *
	 * @var string
	 */
	public const META_KEY = '_shipbg_unavailable_reason';

	/**
	 * Session key: `rate_id => customer message` for the latest quote only.
	 *
	 * Rewritten on every optimized/block rate emission (empty when nothing is
	 * flagged) so it can never describe a stale package.
	 *
	 * @var string
	 */
	public const SESSION_KEY = 'shipbg_unavailable_rates';

	/**
	 * Session key: last home options per carrier where home delivery was quoted.
	 *
	 * @var string
	 */
	public const SNAPSHOT_SESSION_KEY = 'shipbg_home_option_snapshot';

	/**
	 * Backend `errors[].code` values that mean "the carrier refused THIS address".
	 *
	 * Deliberately narrow. Production errors[] also carry per-method
	 * diagnostics that never justify resurrecting a home rate:
	 * `pickup_point_unavailable` (no office/locker nearby),
	 * `delivery_method_disabled` (merchant switched the method off),
	 * `route_not_supported` (country change), `sender_address_required` /
	 * `carrier_account_required` / `carrier_unavailable` (merchant setup).
	 *
	 * @var string[]
	 */
	public const RESTORABLE_ERROR_CODES = array( 'carrier_rejected' );

	/**
	 * Turn a raw carrier error into text a shopper can act on.
	 *
	 * Only a message in the backend convention is shown: carrier name, bracketed
	 * code, an optional recipient marker `получател:`, then the sentence, e.g.
	 * `Econt [ExInvalidParam] получател: Несъответствие …` or
	 * `Econt [city_or_postcode_required] Моля, въведете …` (#472). Only the
	 * sentence is shown. Sender problems (`подател:`) are not the shopper's to
	 * fix. Anything else (internal text without the convention, an HTTP status
	 * code, an empty sentence) gets the generic text.
	 *
	 * @param  string $carrier_message Raw `errors[].message` from the backend.
	 * @return string
	 */
	public static function customer_message( string $carrier_message ): string {
		$generic = \__( 'The carrier cannot deliver to this address.', 'shipbg-for-woocommerce' );

		if ( 1 !== preg_match( '/^[A-Za-z0-9 ]+\s*\[[^\]]+\]\s*(?:(получател|подател)\s*:)?\s*(.*)$/us', trim( $carrier_message ), $m ) ) {
			return $generic;
		}

		$sentence = trim( $m[2] );
		if ( '' === $sentence || 'подател' === $m[1] || 1 === preg_match( '/\[HTTP\s*\d+\]/i', $carrier_message ) ) {
			return $generic;
		}

		return $sentence;
	}

	/**
	 * The reason followed by what the shopper can do about it.
	 *
	 * @param  string $reason Customer-facing reason ({@see self::customer_message()}).
	 * @return string
	 */
	public static function customer_notice( string $reason ): string {
		return trim( $reason ) . ' ' . \__( 'Correct the address or choose an office / locker.', 'shipbg-for-woocommerce' );
	}

	/**
	 * Read the flagged reason for a WooCommerce rate id from the session map.
	 *
	 * @param  mixed  $session_map Value stored under {@see self::SESSION_KEY}.
	 * @param  string $rate_id     Chosen WC rate id, with or without the `:instance` suffix.
	 * @return string Empty when the rate is not flagged.
	 */
	public static function reason_for_rate( $session_map, string $rate_id ): string {
		if ( ! is_array( $session_map ) || '' === $rate_id ) {
			return '';
		}

		$base = (string) preg_replace( '/:\d+$/', '', $rate_id );
		foreach ( array( $rate_id, $base ) as $candidate ) {
			if ( isset( $session_map[ $candidate ] ) && is_string( $session_map[ $candidate ] ) && '' !== $session_map[ $candidate ] ) {
				return $session_map[ $candidate ];
			}
		}

		return '';
	}
}
