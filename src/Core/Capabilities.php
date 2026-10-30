<?php
/**
 * Capabilities helper.
 *
 * @package ShipBG\WooCommerce
 * @since   1.10.0
 */

namespace ShipBG\WooCommerce\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves the WordPress capability that guards each ShipBG operation.
 *
 * @since 1.10.0
 */
final class Capabilities {

	/**
	 * Capability each operation requires today, before any filter runs.
	 *
	 * @var array<string, string>
	 */
	private const DEFAULTS = array(
		'create_shipment'  => 'manage_woocommerce',
		'print_label'      => 'manage_woocommerce',
		'cancel_shipment'  => 'manage_woocommerce',
		'create_return'    => 'manage_woocommerce',
		'refresh_tracking' => 'manage_woocommerce',
		'run_bulk'         => 'edit_shop_orders',
		'manage_carriers'  => 'manage_woocommerce',
		'manage_settings'  => 'manage_woocommerce',
	);

	/**
	 * Capability required for an operation.
	 *
	 * @since 1.10.0
	 *
	 * @param string   $operation Operation key, one of the keys of self::DEFAULTS.
	 * @param int|null $order_id  Order the operation targets, when it targets one.
	 *
	 * @return string Capability name.
	 *
	 * @throws \InvalidArgumentException When the operation is not known.
	 */
	public static function for( string $operation, ?int $order_id = null ): string {
		if ( ! isset( self::DEFAULTS[ $operation ] ) ) {
			throw new \InvalidArgumentException( sprintf( 'Unknown ShipBG operation "%s".', esc_html( $operation ) ) );
		}

		$default = self::DEFAULTS[ $operation ];

		/**
		 * Filters the capability that guards a ShipBG operation.
		 *
		 * Applies to the REST endpoints and admin pages of the operation, not to
		 * webhook signature checks, connect/provision callbacks or public
		 * checkout endpoints. Default is `manage_woocommerce`, except `run_bulk`
		 * (`edit_shop_orders`). Fires at permission-check time, nothing is saved.
		 *
		 * @since 1.10.0
		 *
		 * @param string   $capability Capability to check with current_user_can().
		 * @param string   $operation  One of create_shipment, print_label, cancel_shipment,
		 *                             create_return, refresh_tracking, run_bulk,
		 *                             manage_carriers, manage_settings.
		 * @param int|null $order_id   Order the operation targets, null when not order-bound.
		 */
		$capability = apply_filters( 'shipbg_operation_capability', $default, $operation, $order_id );

		if ( ! is_string( $capability ) || '' === $capability ) {
			Logger::error( sprintf( 'shipbg_operation_capability returned an invalid value for "%s"; using "%s".', $operation, $default ) );
			return $default;
		}

		return $capability;
	}

	/**
	 * Whether the current user may perform an operation.
	 *
	 * @since 1.10.0
	 *
	 * @param string   $operation Operation key.
	 * @param int|null $order_id  Order the operation targets, when it targets one.
	 *
	 * @return bool
	 */
	public static function current_user_can( string $operation, ?int $order_id = null ): bool {
		return current_user_can( self::for( $operation, $order_id ) ); // phpcs:ignore WordPress.WP.Capabilities.Undetermined
	}

	/**
	 * REST permission result for an operation.
	 *
	 * @since 1.10.0
	 *
	 * @param string   $operation Operation key.
	 * @param int|null $order_id  Order the operation targets, when it targets one.
	 *
	 * @return bool|\WP_Error True if permitted, WP_Error otherwise.
	 */
	public static function rest_permission( string $operation, ?int $order_id = null ) {
		if ( ! self::current_user_can( $operation, $order_id ) ) {
			return new \WP_Error(
				'shipbg_rest_forbidden',
				__( 'You do not have permission to access this resource.', 'shipbg-for-woocommerce' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}
}
