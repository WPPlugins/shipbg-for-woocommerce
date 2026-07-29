<?php
/**
 * Deactivator file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Core;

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
		if ( self::$delete_data ) {
			PluginDataCleaner::delete_all();
		}

		// Clear scheduled cron events.
		wp_clear_scheduled_hook( 'shipbg_hourly_health_check' );

		// Optionally deregister webhooks from ShipBG API
		// Use filter to allow extensions to control this behavior.
		$deregister_webhooks = apply_filters( 'shipbg_deregister_webhooks_on_deactivate', false );

		if ( $deregister_webhooks ) {
			self::deregister_webhooks();
		}
	}

	/**
	 * Deregister webhooks from ShipBG API
	 *
	 * Best-effort operation - doesn't fail if API is unreachable.
	 *
	 * @return void
	 */
	private static function deregister_webhooks() {
		// This is a placeholder for webhook deregistration logic
		// Actual implementation will depend on the API client
		// and webhook management system (Task 9).

		/**
		 * Example implementation (when API client is available):
		 *
		 * $api_token = get_option('shipbg_api_token');
		 * if (empty($api_token)) {
		 *     return;
		 * }
		 *
		 * try {
		 *     $api_client = new API\Client($api_token);
		 *     $webhooks = $api_client->get_webhooks();
		 *     foreach ($webhooks as $webhook) {
		 *         $api_client->delete_webhook($webhook['id']);
		 *     }
		 * } catch (\Exception $e) {
		 *     // Log error but don't fail
		 *     error_log('ShipBG webhook deregistration failed: ' . $e->getMessage());
		 * }
		 */
	}
}
