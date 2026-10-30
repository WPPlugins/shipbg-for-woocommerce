<?php
/**
 * Connection panel data preparer.
 *
 * @package ShipBG\WooCommerce
 */

declare(strict_types=1);

namespace ShipBG\WooCommerce\Services;

use ShipBG\WooCommerce\API\Client;
use ShipBG\WooCommerce\Services\AuthService;
use ShipBG\WooCommerce\Services\WebhookService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds the variables consumed by templates/admin/partials/connection-panel.php.
 *
 * Lives outside Admin\Settings because Settings extends \WC_Settings_Page,
 * which is only loaded on the WC admin settings screen. The wizard page
 * needs the same data without dragging the WC parent class in.
 */
class ConnectionPanelData {

	/**
	 * Return everything the connection-panel partial needs.
	 *
	 * @return array<string, mixed>
	 */
	public static function prepare(): array {
		$auth         = new AuthService();
		$is_connected = $auth->is_connected();
		$account_info = $auth->get_account_info();
		$status_class = $is_connected ? 'shipbg-status--connected' : 'shipbg-status--disconnected';
		$status_label = $is_connected
			? __( 'Connected', 'shipbg-for-woocommerce' )
			: __( 'Not connected', 'shipbg-for-woocommerce' );
		$account_data = null;

		$integration_pilot_badge = null;

		if ( $is_connected ) {
			$api_url = \ShipBG\WooCommerce\Core\Plugin::get_api_url();
			$token   = $auth->get_token();

			if ( $api_url && $token ) {
				$client = new Client( $api_url, $token );

				try {
					$response     = $client->get( '/account' );
					$account_data = is_array( $response ) ? $response : null;
				} catch ( \Exception $e ) {
					$account_data = null;
				}
			}
		}

		$account_email       = isset( $account_info['email'] ) ? (string) $account_info['email'] : '';
		$domain_value        = isset( $account_info['domain'] ) ? (string) $account_info['domain'] : '';
		$plan_slug           = '';
		$plan_label          = '—';
		$usage_text          = '—';
		$usage_percent       = 0;
		$usage_class         = '';
		$show_usage          = false;
		$manage_url          = '';
		$show_upgrade_notice = false;
		$upgrade_notice_text = '';

		if ( is_array( $account_data ) ) {
			$user_block         = isset( $account_data['user'] ) && is_array( $account_data['user'] ) ? $account_data['user'] : array();
			$domain_block       = isset( $account_data['domain'] ) && is_array( $account_data['domain'] ) ? $account_data['domain'] : array();
			$subscription_block = isset( $account_data['subscription'] ) && is_array( $account_data['subscription'] ) ? $account_data['subscription'] : array();
			$usage_block        = isset( $account_data['usage'] ) && is_array( $account_data['usage'] ) ? $account_data['usage'] : array();
			$integration_block  = isset( $account_data['integration'] ) && is_array( $account_data['integration'] ) ? $account_data['integration'] : array();
			$features_block     = isset( $integration_block['features'] ) && is_array( $integration_block['features'] ) ? $integration_block['features'] : array();
			$api_contract       = isset( $integration_block['api_contract'] ) && is_string( $integration_block['api_contract'] )
				? $integration_block['api_contract']
				: '';

			$account_email      = isset( $user_block['email'] ) ? (string) $user_block['email'] : $account_email;
			$domain_value       = isset( $domain_block['name'] ) ? (string) $domain_block['name'] : $domain_value;
			$plan_slug          = isset( $domain_block['tier'] ) ? strtolower( (string) $domain_block['tier'] ) : '';
			$monthly_shipments  = isset( $usage_block['monthly_shipments'] ) && is_numeric( $usage_block['monthly_shipments'] )
				? (int) $usage_block['monthly_shipments']
				: null;
			$shipment_limit_raw = isset( $usage_block['shipment_limit'] ) ? (int) $usage_block['shipment_limit'] : 0;
			$manage_url         = isset( $subscription_block['manage_url'] ) ? (string) $subscription_block['manage_url'] : '';

			if (
				'2026-08-06' === $api_contract
				&& isset( $features_block['integration_pilot_badge'] )
				&& is_string( $features_block['integration_pilot_badge'] )
				&& in_array( $features_block['integration_pilot_badge'], array( 'enabled', 'hotfix' ), true )
			) {
				$integration_pilot_badge = $features_block['integration_pilot_badge'];
			}

			if ( '' !== $plan_slug ) {
				$plan_label = ucfirst( $plan_slug );
			}

			if ( 'free' === $plan_slug && $shipment_limit_raw > 0 && null !== $monthly_shipments ) {
				$show_usage    = true;
				$ratio         = ( $monthly_shipments / $shipment_limit_raw ) * 100;
				$usage_percent = (int) min( 100, max( 0, round( $ratio ) ) );
				$usage_text    = sprintf(
					/* translators: %1$d: used shipments, %2$d: monthly limit */
					__( '%1$d / %2$d', 'shipbg-for-woocommerce' ),
					$monthly_shipments,
					$shipment_limit_raw
				);

				if ( $monthly_shipments >= $shipment_limit_raw ) {
					$usage_class = ' shipbg-usage__fill--critical';
				} elseif ( $monthly_shipments >= ( $shipment_limit_raw * 0.8 ) ) {
					$usage_class = ' shipbg-usage__fill--warning';
				}

				if ( $monthly_shipments >= $shipment_limit_raw ) {
					$show_upgrade_notice = true;
					$upgrade_notice_text = sprintf(
						/* translators: %d: monthly shipment limit number */
						__( "You\u{2019}ve used all %d shipments included in your plan this month. Upgrade to the Growth plan for unlimited shipments.", 'shipbg-for-woocommerce' ),
						$shipment_limit_raw
					);
				} elseif ( $monthly_shipments >= ( $shipment_limit_raw * 0.8 ) ) {
					$show_upgrade_notice = true;
					$remaining           = $shipment_limit_raw - $monthly_shipments;
					$upgrade_notice_text = sprintf(
						/* translators: %1$d: remaining shipments, %2$d: total limit */
						__( '%1$d of %2$d shipments remaining this month on your current plan. Growth plan includes unlimited shipments.', 'shipbg-for-woocommerce' ),
						$remaining,
						$shipment_limit_raw
					);
				}
			}

			if ( 'pro' === $plan_slug && null !== $monthly_shipments ) {
				$usage_text = sprintf(
					/* translators: %1$d: shipment count, %2$s: 'this month' label, %3$s: plan name */
					__( '%1$d %2$s (%3$s)', 'shipbg-for-woocommerce' ),
					$monthly_shipments,
					__( 'this month', 'shipbg-for-woocommerce' ),
					__( 'Unlimited', 'shipbg-for-woocommerce' )
				);
			}
		}

		// A panel reading "Connected" while ShipBG cannot call the store back is
		// misleading — tracking and status updates silently never arrive (#213).
		$webhook_warning      = WebhookService::describe_registration_failure();
		$show_webhook_warning = null !== $webhook_warning;

		// The account card names the store, not the URL it is served from.
		$domain_value = self::host_only( $domain_value );

		return compact(
			'is_connected',
			'status_class',
			'status_label',
			'account_email',
			'domain_value',
			'plan_slug',
			'plan_label',
			'usage_text',
			'usage_percent',
			'usage_class',
			'show_usage',
			'manage_url',
			'show_upgrade_notice',
			'upgrade_notice_text',
			'integration_pilot_badge',
			'show_webhook_warning',
			'webhook_warning'
		);
	}

	/**
	 * Strip the scheme, port and path from a stored domain value.
	 *
	 * The account domain is recorded from the site URL, so it can carry
	 * "https://" or a path; a bare host is returned unchanged.
	 *
	 * @param string $domain Domain or URL as stored for the account.
	 * @return string
	 */
	private static function host_only( string $domain ): string {
		$host = wp_parse_url( false === strpos( $domain, '://' ) ? '//' . $domain : $domain, PHP_URL_HOST );

		return is_string( $host ) && '' !== $host ? $host : $domain;
	}
}
