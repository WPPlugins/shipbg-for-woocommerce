<?php
/**
 * RateSnapshot value object and helper.
 *
 * @package ShipBG\WooCommerce\Services
 */

namespace ShipBG\WooCommerce\Services;

use WC_Order;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Helper to inspect the rate snapshot stored on an order.
 */
class RateSnapshot {

	/**
	 * Returns the decoded snapshot array for the order, or null when missing/malformed.
	 *
	 * @param WC_Order $order The WooCommerce order instance.
	 * @return array<string, mixed>|null
	 */
	public static function get_snapshot( WC_Order $order ): ?array {
		$snapshot_json = $order->get_meta( '_shipbg_rate_snapshot', true );

		if ( empty( $snapshot_json ) || ! is_string( $snapshot_json ) ) {
			return null;
		}

		$snapshot = json_decode( $snapshot_json, true );

		if ( ! is_array( $snapshot ) ) {
			return null;
		}

		return $snapshot;
	}

	/**
	 * Checks if the shipping rate is intentionally zero due to a pricing rule.
	 *
	 * @param WC_Order $order The WooCommerce order instance.
	 * @return bool True if a valid snapshot with rate_source === 'pricing_rule' is found.
	 */
	public static function is_intentional_zero_rate( WC_Order $order ): bool {
		$snapshot = self::get_snapshot( $order );

		if ( null === $snapshot ) {
			return false;
		}

		return isset( $snapshot['rate_source'] ) && 'pricing_rule' === $snapshot['rate_source'];
	}

	/**
	 * Returns the list of applied pricing-rule labels for display.
	 *
	 * Each entry: { 'rule_id': string, 'label': string, 'action_type': string }.
	 *
	 * @param WC_Order $order The WooCommerce order instance.
	 * @return array<int, array{rule_id: string, label: string, action_type: string}>
	 */
	public static function get_applied_rules( WC_Order $order ): array {
		$snapshot = self::get_snapshot( $order );

		if ( null === $snapshot || ! isset( $snapshot['applied_rules'] ) || ! is_array( $snapshot['applied_rules'] ) ) {
			return array();
		}

		$out = array();
		foreach ( $snapshot['applied_rules'] as $rule ) {
			if ( ! is_array( $rule ) ) {
				continue;
			}
			$out[] = array(
				'rule_id'     => isset( $rule['rule_id'] ) && is_string( $rule['rule_id'] ) ? $rule['rule_id'] : '',
				'label'       => isset( $rule['label'] ) && is_string( $rule['label'] ) ? $rule['label'] : '',
				'action_type' => isset( $rule['action_type'] ) && is_string( $rule['action_type'] ) ? $rule['action_type'] : '',
			);
		}

		return $out;
	}
}
