<?php
/**
 * Plugin Name: ShipBG for WooCommerce
 * Plugin URI: https://shipbg.com
 * Description: Shipping integration for WooCommerce with ShipBG
 * Version: 1.10.6
 * Author: SK Software
 * Author URI: https://sk-soft.net
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: shipbg-for-woocommerce
 * Domain Path: /languages
 * WC requires at least: 8.0
 * WC tested up to: 10.8
 * Requires PHP: 7.4
 * Requires at least: 5.0
 * Requires Plugins: woocommerce
 *
 * @package ShipBG\WooCommerce
 */

defined( 'ABSPATH' ) || exit;

// Define plugin constants.
define( 'SHIPBG_VERSION', '1.10.6' );
define( 'SHIPBG_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'SHIPBG_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'SHIPBG_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );
define( 'SHIPBG_PLUGIN_FILE', __FILE__ );

// Load Composer autoloader.
require_once SHIPBG_PLUGIN_DIR . 'vendor/autoload.php';
require_once SHIPBG_PLUGIN_DIR . 'src/functions.php';

register_activation_hook( SHIPBG_PLUGIN_FILE, array( 'ShipBG\WooCommerce\Core\Activator', 'activate' ) );
register_deactivation_hook( SHIPBG_PLUGIN_FILE, array( 'ShipBG\WooCommerce\Core\Deactivator', 'deactivate' ) );

// Initialize plugin after all plugins have loaded so WooCommerce class is available.
add_action(
	'plugins_loaded',
	static function (): void {
		\ShipBG\WooCommerce\Core\Plugin::instance();
	},
	20
);

// Add "Setup Wizard" plugin action link.
add_filter(
	'plugin_action_links_' . SHIPBG_PLUGIN_BASENAME,
	static function ( array $links ): array {
		$wizard_link = '<a href="' . esc_url( admin_url( 'admin.php?page=shipbg-setup-wizard' ) ) . '">' . esc_html__( 'Setup Wizard', 'shipbg-for-woocommerce' ) . '</a>';
		array_unshift( $links, $wizard_link );
		return $links;
	}
);
