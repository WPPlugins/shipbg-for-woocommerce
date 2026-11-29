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

		// NOTE: the Store API extension (ShipBGBlocksExtend) is registered in
		// Plugin::init_hooks() on every request — NOT here. initialize() only runs
		// while the checkout block renders, so registering here would miss the
		// Store API XHRs (cart/extensions) that actually use the 'shipbg' namespace,
		// and would double-register on the render request.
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
			'map_assets'       => $this->get_map_assets(),
			'labels'           => array(
				'delivery_to_address' => $this->translate( 'To address' ),
				'delivery_to_pickup'  => $this->translate( 'To pickup point' ),
				'checkout_title'      => $this->translate( 'ShipBG Delivery' ),
			),
			'label_overrides'  => (object) \ShipBG\WooCommerce\Shipping\PickerLabels::filter( array(), 'blocks' ),
			'enabled_carriers' => $this->get_enabled_carriers(),
			'carrier_icons'    => $this->get_carrier_icons(),
			'carrier_names'    => \ShipBG\WooCommerce\Services\CarrierService::CARRIERS,
		);
	}

	/**
	 * Carrier slug → icon URL map for the block checkout (rate rows + map modal).
	 * Mirrors the classic checkout's icon source so both surfaces render the
	 * same carrier logos.
	 *
	 * @return array<string, string>
	 */
	private function get_carrier_icons(): array {
		if ( ! \function_exists( 'plugin_dir_url' ) || ! \defined( 'SHIPBG_PLUGIN_FILE' ) ) {
			return array();
		}

		$plugin_url = \plugin_dir_url( SHIPBG_PLUGIN_FILE );
		$plugin_dir = \plugin_dir_path( SHIPBG_PLUGIN_FILE );
		$icons      = array();

		$carriers = \ShipBG\WooCommerce\Services\CarrierService::filter_available_carriers(
			array( 'econt', 'speedy', 'boxnow', 'sameday', 'bgpost', 'a1post', 'postone', 'direx', 'pigeon' )
		);
		foreach ( $carriers as $slug ) {
			$path = 'assets/images/carriers/' . $slug . '.png';
			if ( file_exists( $plugin_dir . $path ) ) {
				$icons[ $slug ] = $plugin_url . $path;
			}
		}

		return (array) \apply_filters( 'shipbg_checkout_carrier_icons', $icons );
	}

	/**
	 * Register checkout bundle.
	 */
	private function register_checkout_script(): void {
		$asset_path = $this->plugin_dir() . 'build/index.asset.php';
		$asset_data = file_exists( $asset_path ) ? include $asset_path : array();

		$this->register_map_assets();

		$dependencies = array( 'wc-blocks-checkout', 'wc-blocks-components', 'wc-settings', 'wp-element', 'wp-hooks' );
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

		// The bundle's __() calls only see translations WordPress hands over for
		// this handle, read from languages/<domain>-<locale>-<md5(build/index.js)>.json.
		if ( \function_exists( 'wp_set_script_translations' ) ) {
			\wp_set_script_translations( 'shipbg-blocks-checkout', 'shipbg-for-woocommerce', $this->plugin_dir() . 'languages' );
		}
	}

	/**
	 * Register the bundled Leaflet handle and expose the map asset URLs.
	 *
	 * Leaflet and the marker-cluster plugin ship vendored under assets/vendor/.
	 * They are NOT enqueued with the checkout: the bundle loads them (script and
	 * style) the first time the map modal opens, from the URLs in `map_assets`.
	 */
	private function register_map_assets(): void {
		if ( ! \function_exists( 'wp_register_script' ) ) {
			return;
		}

		$plugin_url = $this->plugin_url();

		if ( ! \wp_script_is( 'leaflet', 'registered' ) ) {
			\wp_register_script( 'leaflet', $plugin_url . 'assets/vendor/leaflet/leaflet.js', array(), '1.9.4', true );
		}

		// The block checkout bundle shares the frontend stylesheet (build/index.css,
		// compiled from assets/css/frontend/checkout.css) so the map modal, rate
		// rows and pickup UI use the SAME styling as classic checkout.
		if ( \function_exists( 'wp_enqueue_style' ) && ! \wp_style_is( 'shipbg-blocks-checkout', 'enqueued' ) ) {
			\wp_enqueue_style(
				'shipbg-blocks-checkout',
				$plugin_url . 'build/index.css',
				array(),
				$this->plugin_version()
			);
		}
	}

	/**
	 * Versioned URLs of the map libraries the bundle loads on first map open.
	 *
	 * @return array<string, string>
	 */
	private function get_map_assets(): array {
		$base = $this->plugin_url() . 'assets/vendor/';

		return array(
			'leaflet_js'  => $base . 'leaflet/leaflet.js?ver=1.9.4',
			'leaflet_css' => $base . 'leaflet/leaflet.css?ver=1.9.4',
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
