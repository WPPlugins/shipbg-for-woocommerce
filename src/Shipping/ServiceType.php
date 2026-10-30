<?php
/**
 * ServiceType file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.6.1
 */

namespace ShipBG\WooCommerce\Shipping;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Helpers for the `<sender>_to_<recipient>` service-type label.
 *
 * The composite is OWNED BY THE BACKEND: `/checkout/options` derives the sender
 * side from the merchant's per-carrier `send_from` config and returns a
 * `service_type` per option (e.g. `office_to_office`). The plugin stores that
 * value verbatim as `_shipbg_service_type`. These helpers only normalise the
 * value and fix the recipient side when the customer's live selection differs
 * from the rate the composite was built for — pure string work, no business
 * logic, no carrier config lookups.
 *
 * @since 1.6.1
 */
final class ServiceType {

	/**
	 * Recipient delivery_type values that mean a pickup point (office/locker).
	 *
	 * @var array<int, string>
	 */
	private const PICKUP_DELIVERY_TYPES = array( 'office', 'locker', 'postbox', 'pickup', 'pickup_point' );

	/**
	 * Merchant-facing names of the ShipBG service types.
	 *
	 * @since 1.9.0
	 *
	 * @return array<string, string> Service type => translated name.
	 */
	public static function labels(): array {
		return array(
			'door_to_door'     => __( 'Door to Door', 'shipbg-for-woocommerce' ),
			'door_to_office'   => __( 'Door to Office', 'shipbg-for-woocommerce' ),
			'office_to_door'   => __( 'Office to Door', 'shipbg-for-woocommerce' ),
			'office_to_office' => __( 'Office to Office', 'shipbg-for-woocommerce' ),
		);
	}

	/**
	 * Whether a backend recipient delivery_type is pickup-style (office/locker).
	 *
	 * @param  string $delivery_type Backend recipient delivery_type.
	 * @return bool
	 */
	public static function is_pickup( string $delivery_type ): bool {
		return in_array( $delivery_type, self::PICKUP_DELIVERY_TYPES, true );
	}

	/**
	 * Normalise a backend-provided composite, defaulting only when absent.
	 *
	 * Absence (empty string) means the backend did not supply one — e.g. a
	 * stale cached option from before this field existed. The default keeps the
	 * pre-existing `door` sender behaviour so nothing regresses.
	 *
	 * @param  string $service_type        Backend `service_type` (may be empty).
	 * @param  bool   $recipient_is_pickup Whether the recipient chose office/locker.
	 * @return string
	 */
	public static function from_option( string $service_type, bool $recipient_is_pickup ): string {
		if ( '' !== $service_type ) {
			return $service_type;
		}

		return $recipient_is_pickup ? 'door_to_office' : 'door_to_door';
	}

	/**
	 * Preserve the sender side of a backend composite, set the recipient side.
	 *
	 * Used when the customer's live delivery selection (home vs pickup) can
	 * diverge from the rate the stored composite was built for, so the recipient
	 * half must follow the actual choice while the backend-derived sender half
	 * (office drop-off vs courier pickup) is kept.
	 *
	 * @param  string $service_type        Stored composite (may be empty).
	 * @param  bool   $recipient_is_pickup Whether the recipient chose office/locker.
	 * @return string
	 */
	public static function with_recipient( string $service_type, bool $recipient_is_pickup ): string {
		$sender    = ( 0 === strpos( $service_type, 'office_' ) ) ? 'office' : 'door';
		$recipient = $recipient_is_pickup ? 'office' : 'door';

		return $sender . '_to_' . $recipient;
	}
}
