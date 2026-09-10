<?php
/**
 * Sameday sender-warehouse account resolution.
 *
 * @package ShipBG\WooCommerce
 */

namespace ShipBG\WooCommerce\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Picks the courier account the sender-warehouse dropdown loads from.
 *
 * Warehouse ids are account-specific, so the dropdown, the quote and the label
 * have to agree on one account. Once an order has been rated the backend pins
 * the account it used, and that pin is authoritative. Before that, this mirrors
 * the backend's own rating precedence rather than taking whichever account the
 * API happened to list first.
 *
 * @see backend/app/Modules/Carriers/Queries/GetCarrierAccountScopingQuery.php
 */
class SamedayWarehouseAccount {

	private const CARRIER = 'sameday';

	/**
	 * Resolve the account id whose warehouses the metabox should offer.
	 *
	 * @param  array<int, array<string, mixed>> $accounts     Carrier accounts as returned by the API.
	 * @param  string                           $pinned_id    Account already pinned to the order, if any.
	 * @return string Account id, or an empty string when Sameday is not configured.
	 */
	public static function resolve( array $accounts, string $pinned_id ): string {
		$sameday = array_values(
			array_filter(
				$accounts,
				static function ( $account ): bool {
					return is_array( $account )
						&& self::CARRIER === ( $account['carrier'] ?? '' )
						&& ! empty( $account['is_active'] );
				}
			)
		);

		if ( '' !== $pinned_id ) {
			foreach ( $sameday as $account ) {
				if ( (string) ( $account['id'] ?? '' ) === $pinned_id ) {
					return $pinned_id;
				}
			}
			// A pin belonging to another carrier tells us nothing about which
			// Sameday account to use, so fall through to precedence.
		}

		usort(
			$sameday,
			static function ( array $a, array $b ): int {
				// Test accounts first, then most recently created — the order
				// the backend rates and ships with.
				$by_env = ( empty( $b['is_test'] ) ? 0 : 1 ) <=> ( empty( $a['is_test'] ) ? 0 : 1 );
				if ( 0 !== $by_env ) {
					return $by_env;
				}

				return strcmp( (string) ( $b['created_at'] ?? '' ), (string) ( $a['created_at'] ?? '' ) );
			}
		);

		return isset( $sameday[0]['id'] ) ? (string) $sameday[0]['id'] : '';
	}

	/**
	 * Options the warehouse select renders with before discovery answers.
	 *
	 * A saved override is rendered as a real option rather than waiting for the
	 * discovery call to introduce it. If that call fails or answers from the
	 * wrong account, an empty select is indistinguishable from a deliberate
	 * "use the account default" — and the shipment would leave from a different
	 * warehouse than the one the price was quoted for.
	 *
	 * @param  string $saved_warehouse_id Warehouse id stored on the order, if any.
	 * @param  string $default_label      Label for the empty "account default" option.
	 * @return array<string, string> Select options, empty option first.
	 */
	public static function initial_options( string $saved_warehouse_id, string $default_label ): array {
		$options = array( '' => $default_label );

		if ( '' !== $saved_warehouse_id ) {
			/* translators: %s: sender warehouse id saved on the order. */
			$options[ $saved_warehouse_id ] = sprintf( __( 'Warehouse %s', 'shipbg-for-woocommerce' ), $saved_warehouse_id );
		}

		return $options;
	}
}
