<?php
/**
 * ShipBGBlocksIntegration file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Blocks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


use Automattic\WooCommerce\Blocks\Integrations\IntegrationInterface;

defined( 'ABSPATH' ) || exit;

/**
 * Integration for WooCommerce Checkout Blocks.
 */
class ShipBGBlocksIntegration implements IntegrationInterface {

	/**
	 * Get integration name.
	 */
	public function get_name(): string {
		return 'shipbg';
	}

	/**
	 * Initialize scripts and Store API extensions.
	 */
	public function initialize(): void {
		$this->register_checkout_script();

		$extend = new ShipBGBlocksExtend();
		$extend->register();
	}

	/**
	 * Get checkout frontend script handles.
	 *
	 * @return string[]
	 */
	public function get_script_handles(): array {
		return array( 'shipbg-blocks-checkout' );
	}

	/**
	 * Get editor script handles.
	 *
	 * @return string[]
	 */
	public function get_editor_script_handles(): array {
		return array();
	}

	/**
	 * Get script data localized for checkout blocks.
	 *
	 * @return array<string, mixed>
	 */
	public function get_script_data(): array {
		return array(
			'rest_url'         => $this->rest_url(),
			'nonce'            => $this->create_rest_nonce(),
			'map_provider'     => (string) $this->get_option( 'shipbg_map_provider', 'leaflet' ),
			'google_maps_key'  => (string) $this->get_option( 'shipbg_google_maps_api_key', '' ),
			'labels'           => array(
				'delivery_to_address' => $this->translate( 'To address' ),
				'delivery_to_pickup'  => $this->translate( 'To pickup point' ),
				'checkout_title'      => $this->translate( 'ShipBG Delivery' ),
			),
			'enabled_carriers' => $this->get_enabled_carriers(),
		);
	}

	/**
	 * Register checkout bundle.
	 */
	private function register_checkout_script(): void {
		$asset_path = $this->plugin_dir() . 'build/index.asset.php';
		$asset_data = file_exists( $asset_path ) ? include $asset_path : array();

		$dependencies = array( 'wc-blocks-checkout', 'wp-element' );
		$version      = $this->plugin_version();

		if ( is_array( $asset_data ) ) {
			$asset_dependencies = isset( $asset_data['dependencies'] ) && is_array( $asset_data['dependencies'] ) ? $asset_data['dependencies'] : array();
			$dependencies       = array_values( array_unique( array_merge( $dependencies, $asset_dependencies ) ) );
			$version            = isset( $asset_data['version'] ) ? (string) $asset_data['version'] : $this->plugin_version();
		}

		$this->register_script(
			'shipbg-blocks-checkout',
			$this->plugin_url() . 'build/index.js',
			$dependencies,
			$version,
			true
		);
	}

	/**
	 * Read enabled carrier slugs from saved accounts.
	 *
	 * @return string[]
	 */
	private function get_enabled_carriers(): array {
		try {
			$client   = new \ShipBG\WooCommerce\API\Client(
				\ShipBG\WooCommerce\Core\Plugin::get_api_url(),
				( new \ShipBG\WooCommerce\Services\AuthService() )->get_token()
			);
			$service  = new \ShipBG\WooCommerce\Services\CarrierService( $client );
			$accounts = $service->list_accounts();
		} catch ( \Throwable $e ) {
			return array();
		}

		$carriers = array();
		foreach ( $accounts as $account ) {
			if ( ! empty( $account['carrier'] ) ) {
				$carriers[] = sanitize_title( $account['carrier'] );
			}
		}

		return array_values( array_unique( $carriers ) );
	}

	/**
	 * Build ShipBG REST base URL.
	 */
	private function rest_url(): string {
		if ( \function_exists( 'rest_url' ) && \function_exists( 'esc_url_raw' ) ) {
			$rest_url = \call_user_func( 'rest_url', 'shipbg/v1/' );

			return (string) \call_user_func( 'esc_url_raw', $rest_url );
		}

		return '';
	}

	/**
	 * Generate Store API nonce.
	 */
	private function create_rest_nonce(): string {
		if ( \function_exists( 'wp_create_nonce' ) ) {
			return (string) \call_user_func( 'wp_create_nonce', 'wp_rest' );
		}

		return '';
	}

	/**
	 * Read WordPress option safely.
	 *
	 * @param  string $key  Option key.
	 * @param  mixed  $default_value  Fallback value.
	 * @return mixed
	 */
	private function get_option( string $key, $default_value = '' ) {
		if ( \function_exists( 'get_option' ) ) {
			return \call_user_func( 'get_option', $key, $default_value );
		}

		return $default_value;
	}

	/**
	 * Register a script in WordPress.
	 *
	 * @param  string   $handle  Script handle.
	 * @param  string   $src  Script URL.
	 * @param  string[] $dependencies  Script dependencies.
	 * @param  string   $version  Script version.
	 * @param  bool     $in_footer  Whether to load in footer.
	 */
	private function register_script( string $handle, string $src, array $dependencies, string $version, bool $in_footer ): void {
		if ( \function_exists( 'wp_register_script' ) ) {
			\call_user_func( 'wp_register_script', $handle, $src, $dependencies, $version, $in_footer );
		}
	}

	/**
	 * Translate text in ShipBG domain.
	 *
	 * @param  string $message  Message text.
	 */
	private function translate( string $message ): string {
		if ( \function_exists( '__' ) ) {
			if ( 'To address' === $message ) {
				return (string) \__( 'To address', 'shipbg-for-woocommerce' );
			}

			if ( 'To pickup point' === $message ) {
				return (string) \__( 'To pickup point', 'shipbg-for-woocommerce' );
			}

			if ( 'ShipBG Delivery' === $message ) {
				return (string) \__( 'ShipBG Delivery', 'shipbg-for-woocommerce' );
			}
		}

		return $message;
	}

	/**
	 * Get plugin directory path.
	 */
	private function plugin_dir(): string {
		return \defined( 'SHIPBG_PLUGIN_DIR' ) ? (string) SHIPBG_PLUGIN_DIR : '';
	}

	/**
	 * Get plugin base URL.
	 */
	private function plugin_url(): string {
		return \defined( 'SHIPBG_PLUGIN_URL' ) ? (string) SHIPBG_PLUGIN_URL : '';
	}

	/**
	 * Get plugin version.
	 */
	private function plugin_version(): string {
		return \defined( 'SHIPBG_VERSION' ) ? (string) SHIPBG_VERSION : '1.0.0';
	}
}
