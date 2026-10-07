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
	 * Build the canonical JSON snapshot for a priced rate.
	 *
	 * One shape for every writer — checkout rate emission and admin metabox
	 * recalculation — so `is_intentional_zero_rate()` and the backend's
	 * `rate_snapshot` consumer read the same fields no matter which surface
	 * produced the decision.
	 *
	 * @param array{carrier: string, carrier_account_id: string, service_code: string, final_amount: int, currency: string, applied_rules: array<int, mixed>, base_amount?: int|null, rate_source?: string|null} $rate Priced-rate facts; `rate_source` is derived from `applied_rules` when omitted.
	 * @return string JSON snapshot.
	 */
	public static function build( array $rate ): string {
		$applied_rules = isset( $rate['applied_rules'] ) && is_array( $rate['applied_rules'] ) ? $rate['applied_rules'] : array();

		$rate_source = isset( $rate['rate_source'] ) && is_string( $rate['rate_source'] ) && '' !== $rate['rate_source']
			? $rate['rate_source']
			: self::derive_rate_source( $applied_rules );

		$snapshot = array(
			'rate_source'        => $rate_source,
			'applied_rules'      => $applied_rules,
			'base_amount'        => isset( $rate['base_amount'] ) && is_numeric( $rate['base_amount'] ) ? (int) $rate['base_amount'] : null,
			'final_amount'       => isset( $rate['final_amount'] ) ? (int) $rate['final_amount'] : 0,
			'currency'           => isset( $rate['currency'] ) ? (string) $rate['currency'] : '',
			'snapshotted_at'     => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'carrier'            => isset( $rate['carrier'] ) ? (string) $rate['carrier'] : '',
			'carrier_account_id' => isset( $rate['carrier_account_id'] ) ? (string) $rate['carrier_account_id'] : '',
			'service_code'       => isset( $rate['service_code'] ) ? (string) $rate['service_code'] : '',
		);

		return (string) wp_json_encode( $snapshot );
	}

	/**
	 * A rate is pricing-rule sourced exactly when a rule actually changed it.
	 *
	 * @param array<int, mixed> $applied_rules Applied pricing rules from the quote.
	 * @return string Either `pricing_rule` or `carrier`.
	 */
	public static function derive_rate_source( array $applied_rules ): string {
		return array() === $applied_rules ? 'carrier' : 'pricing_rule';
	}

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
	 * Whether the order's stored quote was priced by a pricing rule.
	 *
	 * Mirrors the backend rule: `rate_source` is `pricing_rule` AND at least one
	 * rule was actually applied.
	 *
	 * @param WC_Order $order The WooCommerce order instance.
	 * @return bool
	 */
	public static function is_pricing_rule_rate( WC_Order $order ): bool {
		$snapshot = self::get_snapshot( $order );

		return null !== $snapshot
			&& isset( $snapshot['rate_source'] ) && 'pricing_rule' === $snapshot['rate_source']
			&& ! empty( $snapshot['applied_rules'] ) && is_array( $snapshot['applied_rules'] );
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
