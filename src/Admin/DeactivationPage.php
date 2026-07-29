<?php
/**
 * Plugin deactivation confirmation modal.
 *
 * @package ShipBG\WooCommerce
 */

declare(strict_types=1);

namespace ShipBG\WooCommerce\Admin;

use ShipBG\WooCommerce\Core\Deactivator;
use ShipBG\WooCommerce\Core\Logger;
use ShipBG\WooCommerce\Core\PluginDataCleanupException;

defined( 'ABSPATH' ) || exit;

/**
 * Adds an explicit keep-or-delete choice before plugin deactivation.
 */
final class DeactivationPage {

	private const ACTION   = 'shipbg_deactivate';
	private const MODAL_ID = 'shipbg-deactivation-modal';

	/**
	 * Register WordPress admin hooks.
	 */
	public function register_hooks(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_footer-plugins.php', array( $this, 'render_modal' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle_deactivation' ) );
		add_filter( 'plugin_action_links_' . $this->plugin_basename(), array( $this, 'replace_deactivate_link' ) );
	}

	/**
	 * Enqueue the native WooCommerce modal on the Plugins screen.
	 *
	 * @param string $hook_suffix Current admin page hook.
	 */
	public function enqueue_assets( string $hook_suffix ): void {
		if ( 'plugins.php' !== $hook_suffix ) {
			return;
		}

		wp_enqueue_style( 'woocommerce_admin_styles' );
		wp_enqueue_script(
			'shipbg-deactivation',
			SHIPBG_PLUGIN_URL . 'assets/js/admin/deactivation.js',
			array( 'jquery', 'wc-backbone-modal' ),
			SHIPBG_VERSION . '-' . filemtime( SHIPBG_PLUGIN_DIR . 'assets/js/admin/deactivation.js' ),
			true
		);
	}

	/**
	 * Render the modal template on the Plugins screen.
	 */
	public function render_modal(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		$action   = self::ACTION;
		$modal_id = self::MODAL_ID;

		require SHIPBG_PLUGIN_DIR . 'templates/admin/partials/deactivation-modal.php';
	}

	/**
	 * Route the standard Deactivate action through the confirmation modal.
	 *
	 * @param array<string, string> $links Plugin action links.
	 * @return array<string, string>
	 */
	public function replace_deactivate_link( array $links ): array {
		if ( isset( $links['deactivate'] ) ) {
			$links['deactivate'] = sprintf(
				'<a href="#%1$s" class="shipbg-deactivate-trigger" aria-haspopup="dialog">%2$s</a>',
				esc_attr( self::MODAL_ID ),
				esc_html__( 'Deactivate', 'shipbg-for-woocommerce' )
			);
		}

		return $links;
	}

	/**
	 * Apply the selected cleanup policy and deactivate the plugin.
	 */
	public function handle_deactivation(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			wp_die( esc_html__( 'You do not have permission to deactivate plugins.', 'shipbg-for-woocommerce' ) );
		}

		check_admin_referer( self::ACTION );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified immediately above.
		$data_action = isset( $_POST['shipbg_data_action'] ) ? sanitize_key( wp_unslash( $_POST['shipbg_data_action'] ) ) : '';
		if ( ! in_array( $data_action, array( 'keep', 'delete' ), true ) ) {
			wp_die( esc_html__( 'Choose whether to keep or delete the local data.', 'shipbg-for-woocommerce' ) );
		}

		Deactivator::set_delete_data( 'delete' === $data_action );
		try {
			deactivate_plugins( $this->plugin_basename() );
		} catch ( PluginDataCleanupException $exception ) {
			Logger::error( 'Plugin deactivation stopped: ' . $exception->getMessage() );
			wp_die(
				esc_html__( 'ShipBG could not delete all local data. The plugin remains active. Check WooCommerce logs and try again.', 'shipbg-for-woocommerce' )
			);
		}

		wp_safe_redirect( admin_url( 'plugins.php?deactivate=true' ) );
		exit;
	}

	/**
	 * Get the plugin basename from the canonical plugin file.
	 */
	private function plugin_basename(): string {
		if ( defined( 'SHIPBG_PLUGIN_BASENAME' ) ) {
			return SHIPBG_PLUGIN_BASENAME;
		}

		return plugin_basename( SHIPBG_PLUGIN_FILE );
	}
}
