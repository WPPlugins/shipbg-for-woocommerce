<?php
/**
 * Deactivator file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Core;

use ShipBG\WooCommerce\API\Client;
use ShipBG\WooCommerce\Services\AuthService;
use ShipBG\WooCommerce\Services\WebhookService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


defined( 'ABSPATH' ) || exit;

/**
 * Deactivator class
 */
class Deactivator {

	/**
	 * Whether the current explicit deactivation request should delete local data.
	 *
	 * @var bool
	 */
	private static $delete_data = false;

	/**
	 * Set the cleanup policy for the current deactivation request.
	 *
	 * @param bool $delete_data Whether local plugin data should be deleted.
	 */
	public static function set_delete_data( bool $delete_data ): void {
		self::$delete_data = $delete_data;
	}

	/**
	 * Deactivate plugin
	 *
	 * @return void
	 */
	public static function deactivate() {
		// Deregister before data cleanup: the DELETE needs the stored token and webhook id.
		// Use filter to allow extensions to control this behavior.
		$deregister_webhooks = apply_filters( 'shipbg_deregister_webhooks_on_deactivate', false );

		if ( $deregister_webhooks ) {
			self::deregister_webhooks();
		}

		if ( self::$delete_data ) {
			PluginDataCleaner::delete_all();
		}

		// Clear scheduled cron events.
		wp_clear_scheduled_hook( 'shipbg_hourly_health_check' );
		wp_clear_scheduled_hook( 'shipbg_health_retry' );
	}

	/**
	 * Deregister the webhook subscription from the ShipBG API.
	 *
	 * Best-effort: WebhookService::unregister() tolerates an unreachable API.
	 * Connection settings and tokens are left untouched.
	 *
	 * @return void
	 */
	private static function deregister_webhooks() {
		$token   = ( new AuthService() )->get_token();
		$api_url = Plugin::get_api_url();

		if ( empty( $token ) || '' === $api_url ) {
			return;
		}

		( new WebhookService( new Client( $api_url, $token ) ) )->unregister();
	}
}
