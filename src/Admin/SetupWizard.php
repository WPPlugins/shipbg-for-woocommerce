<?php
/**
 * SetupWizard file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

declare(strict_types=1);
namespace ShipBG\WooCommerce\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use ShipBG\WooCommerce\Services\AuthService;
use ShipBG\WooCommerce\Core\Capabilities;

/**
 * Setup Wizard controller.
 */
class SetupWizard {

	const MENU_SLUG        = 'shipbg-setup-wizard';
	const OPTION_COMPLETED = 'shipbg_setup_wizard_completed';

	/**
	 * Whether this request is limited to carrier settings.
	 *
	 * @return bool
	 */
	public static function is_carriers_view(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view selection.
		return isset( $_GET['view'] ) && 'carriers' === $_GET['view'];
	}

	/**
	 * Build the canonical carrier setup URL.
	 *
	 * @param string $carrier Optional carrier slug.
	 * @return string
	 */
	public static function carriers_url( string $carrier = '' ): string {
		$url = admin_url( 'admin.php?page=' . self::MENU_SLUG . '&view=carriers' );
		return '' === $carrier ? $url : add_query_arg( array( 'carrier' => $carrier ), $url );
	}

	/**
	 * Whether this request is for the legacy WooCommerce carrier section.
	 *
	 * @return bool
	 */
	public static function is_legacy_carriers_section(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view selection.
		return isset( $_GET['page'], $_GET['tab'], $_GET['section'] ) && 'wc-settings' === $_GET['page'] && 'shipbg' === $_GET['tab'] && 'carriers' === $_GET['section'];
	}

	/**
	 * Read the selected carrier without changing account state.
	 *
	 * @return string
	 */
	public static function requested_carrier(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view selection.
		return isset( $_GET['carrier'] ) && is_string( $_GET['carrier'] ) ? sanitize_key( wp_unslash( $_GET['carrier'] ) ) : '';
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function init_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_hidden_page' ) );
		add_action( 'load-toplevel_page_' . self::MENU_SLUG, array( $this, 'prepare_page' ) );
		add_action( 'admin_init', array( $this, 'maybe_redirect_on_activation' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_filter( 'admin_body_class', array( $this, 'add_body_class' ) );
	}

	/**
	 * Add body class when on the wizard page.
	 *
	 * @param string $classes Existing body classes.
	 * @return string
	 */
	public function add_body_class( string $classes ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['page'] ) && self::MENU_SLUG === $_GET['page'] ) {
			$classes .= ' shipbg-wizard-active';
		}
		return $classes;
	}

	/**
	 * Prepare the wizard page before admin-header.php is loaded.
	 *
	 * @return void
	 */
	public function prepare_page(): void {
		if ( self::is_carriers_view() && ! ( new AuthService() )->is_connected() ) {
			wp_safe_redirect( admin_url( 'admin.php?page=' . self::MENU_SLUG ) . '#' );
			exit;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Redirects a retired read-only prototype URL.
		if ( isset( $_GET['view'] ) && 'settings' === $_GET['view'] ) {
			wp_safe_redirect( self::carriers_url( self::requested_carrier() ) . '#' );
			exit;
		}
		// WordPress populates the page <title> from the global $title on admin screens.
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Required by WP admin chrome.
		$GLOBALS['title'] = self::is_carriers_view() ? __( 'Carriers', 'shipbg-for-woocommerce' ) : __( 'ShipBG Setup Wizard', 'shipbg-for-woocommerce' );
	}

	/**
	 * Register the wizard as a hidden admin page.
	 *
	 * @return void
	 */
	public function register_hidden_page(): void {
		// Register as a top-level page so we get a predictable hook suffix,
		// then immediately remove it from the visible menu.
		add_menu_page(
			__( 'ShipBG Setup Wizard', 'shipbg-for-woocommerce' ),
			__( 'ShipBG Setup Wizard', 'shipbg-for-woocommerce' ),
			Capabilities::for( 'manage_settings' ),
			self::MENU_SLUG,
			array( $this, 'render_page' ),
			'',
			9999
		);
		remove_menu_page( self::MENU_SLUG );
	}

	/**
	 * Redirect to wizard after activation when not yet configured.
	 *
	 * @return void
	 */
	public function maybe_redirect_on_activation(): void {
		if ( ! get_transient( 'shipbg_activation_redirect' ) ) {
			return;
		}

		delete_transient( 'shipbg_activation_redirect' );

		if ( is_network_admin() || wp_doing_ajax() ) {
			return;
		}

		if ( ! Capabilities::current_user_can( 'manage_settings' ) ) {
			return;
		}

		// Only redirect if the wizard has not been completed.
		if ( 'yes' === get_option( self::OPTION_COMPLETED ) ) {
			return;
		}

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::MENU_SLUG ) );
		exit;
	}

	/**
	 * Enqueue wizard assets.
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 * @return void
	 */
	public function enqueue_assets( string $hook_suffix ): void {
		if ( 'toplevel_page_' . self::MENU_SLUG !== $hook_suffix ) {
			return;
		}

		$plugin_url = defined( 'SHIPBG_PLUGIN_URL' ) ? SHIPBG_PLUGIN_URL : plugin_dir_url( dirname( __DIR__ ) );
		$version    = defined( 'SHIPBG_VERSION' ) ? SHIPBG_VERSION : '1.0.0';

		// Shared connection controls are used by the not-connected screen.
		wp_enqueue_style( 'woocommerce_admin_styles' );
		wp_enqueue_style(
			'shipbg-admin',
			$plugin_url . 'assets/css/admin/admin.css',
			array( 'woocommerce_admin_styles' ),
			$version . '-' . filemtime( SHIPBG_PLUGIN_DIR . 'assets/css/admin/admin.css' )
		);
		$setup_style_deps = array( 'shipbg-admin' );

		wp_enqueue_style(
			'shipbg-setup-wizard',
			$plugin_url . 'assets/css/admin/setup-wizard.css',
			$setup_style_deps,
			$version . '-' . filemtime( SHIPBG_PLUGIN_DIR . 'assets/css/admin/setup-wizard.css' )
		);

		// Settings JS (handles OAuth connect popup).
		wp_enqueue_script(
			'shipbg-admin-settings',
			$plugin_url . 'assets/js/admin/settings.js',
			array( 'jquery', 'shipbg-rest-client' ),
			$version . '-' . filemtime( SHIPBG_PLUGIN_DIR . 'assets/js/admin/settings.js' ),
			true
		);

		$auth_service = new AuthService();
		wp_localize_script(
			'shipbg-admin-settings',
			'shipbgSettings',
			array(
				'restUrl'         => esc_url_raw( rest_url( 'shipbg/v1/' ) ),
				'nonce'           => wp_create_nonce( 'wp_rest' ),
				'isConnected'     => $auth_service->is_connected(),
				'connectStartUrl' => esc_url_raw( rest_url( 'shipbg/v1/connect/start' ) ),
				'i18n'            => array(
					'connecting'   => __( 'Connecting…', 'shipbg-for-woocommerce' ),
					'connected'    => __( 'Connected', 'shipbg-for-woocommerce' ),
					'error'        => __( 'An error occurred. Please try again.', 'shipbg-for-woocommerce' ),
					'openingPopup' => __( 'Opening authorization window…', 'shipbg-for-woocommerce' ),
					// translators: %s is the authorization URL.
					'popupBlocked' => __( 'Popup blocked. <a href="%s" target="_blank">Click here</a> to open manually.', 'shipbg-for-woocommerce' ),
					'cancelled'    => __( 'Connection cancelled.', 'shipbg-for-woocommerce' ),
				),
			)
		);

		// Shared REST client.
		wp_enqueue_script(
			'shipbg-rest-client',
			$plugin_url . 'assets/js/utils/rest-client.js',
			array(),
			$version,
			true
		);
		wp_localize_script(
			'shipbg-rest-client',
			'shipbg_rest',
			\ShipBG\WooCommerce\API\Client::rest_script_data()
		);

		// Wizard orchestration JS.
		CheckoutExperience::enqueue_assets();
		wp_register_script( 'shipbg-money', $plugin_url . 'assets/js/utils/money.js', array(), $version . '-' . filemtime( SHIPBG_PLUGIN_DIR . 'assets/js/utils/money.js' ), true );
		wp_enqueue_script(
			'shipbg-setup-wizard',
			$plugin_url . 'assets/js/admin/setup-wizard.js',
			array( 'jquery', 'shipbg-admin-settings', 'shipbg-rest-client', 'shipbg-concierge-offer', 'shipbg-checkout-settings', 'shipbg-money' ),
			$version . '-' . filemtime( SHIPBG_PLUGIN_DIR . 'assets/js/admin/setup-wizard.js' ),
			true
		);

		wp_enqueue_script(
			'shipbg-concierge-offer',
			$plugin_url . 'assets/js/admin/concierge-offer.js',
			array( 'shipbg-rest-client' ),
			$version . '-' . filemtime( SHIPBG_PLUGIN_DIR . 'assets/js/admin/concierge-offer.js' ),
			true
		);
		wp_localize_script(
			'shipbg-concierge-offer',
			'shipbgConcierge',
			array(
				'i18n' => array(
					'sending'         => __( 'Sending...', 'shipbg-for-woocommerce' ),
					'modalTitle'      => __( 'How should we contact you?', 'shipbg-for-woocommerce' ),
					'contactRequired' => __( 'Add both email and phone before sending the request.', 'shipbg-for-woocommerce' ),
				),
			)
		);

		wp_localize_script(
			'shipbg-setup-wizard',
			'shipbgWizard',
			array(
				'isConnected'      => $auth_service->is_connected(),
				'carriersOnly'     => self::is_carriers_view(),
				'setupCarrier'     => self::requested_carrier(),
				'wizardUrl'        => self::is_carriers_view() ? self::carriers_url() : admin_url( 'admin.php?page=' . self::MENU_SLUG ),
				'carrierImagesUrl' => $plugin_url . 'assets/images/carriers/',
				'decimalSeparator' => wc_get_price_decimal_separator(),
				'locale'           => get_user_locale(),
				'prefillValues'    => array(
					'store_name'     => get_bloginfo( 'name' ),
					'store_phone'    => (string) get_option( 'woocommerce_store_phone', '' ),
					'store_email'    => (string) get_option( 'admin_email', '' ),
					'store_country'  => explode( ':', (string) get_option( 'woocommerce_default_country', '' ) )[0],
					'store_city'     => (string) get_option( 'woocommerce_store_city', '' ),
					'store_address'  => (string) get_option( 'woocommerce_store_address', '' ),
					'store_postcode' => (string) get_option( 'woocommerce_store_postcode', '' ),
				),
				'i18n'             => array(
					'settingsDisconnect'     => __( 'Remove connection', 'shipbg-for-woocommerce' ),
					'settingsConfirm'        => __( 'Remove this connection?', 'shipbg-for-woocommerce' ),
					'settingsDisconnectHelp' => __( 'The saved access and settings for this account will be removed.', 'shipbg-for-woocommerce' ),
					'checkoutFix'            => __( 'Fix', 'shipbg-for-woocommerce' ),
					'hubSoon'                => __( 'Soon', 'shipbg-for-woocommerce' ),
					'hubContinue'            => __( 'Continue', 'shipbg-for-woocommerce' ),
					'hubLoading'             => _x( 'Loading…', 'Carrier setup feedback', 'shipbg-for-woocommerce' ),
					'hubRequired'            => __( 'Set up at least one carrier to continue.', 'shipbg-for-woocommerce' ),
					'invalidAmount'          => __( 'Enter amounts as a non-negative number with one "." or "," and at most two decimals (e.g. 4.50 or 4,50).', 'shipbg-for-woocommerce' ),
					'hubLocationDone'        => __( 'Done', 'shipbg-for-woocommerce' ),
					/* translators: 1: context name, 2: current screen, 3: screen count. */
					'hubScreenProgress'      => __( '%1$s, screen %2$d of %3$d', 'shipbg-for-woocommerce' ),
					'hubToCarriers'          => __( 'Back to carriers', 'shipbg-for-woocommerce' ),
					'hubShowPassword'        => __( 'Show password', 'shipbg-for-woocommerce' ),
					'hubHidePassword'        => __( 'Hide password', 'shipbg-for-woocommerce' ),
					'hubSupportSent'         => __( 'We received your request. The ShipBG team will contact you.', 'shipbg-for-woocommerce' ),
					'cancel'                 => __( 'Cancel', 'shipbg-for-woocommerce' ),
				),
			)
		);
	}

	/**
	 * Render the wizard page.
	 *
	 * @return void
	 */
	public function render_page(): void {
		if ( ! Capabilities::current_user_can( 'manage_settings' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'shipbg-for-woocommerce' ) );
		}

		$plugin_dir = defined( 'SHIPBG_PLUGIN_DIR' ) ? SHIPBG_PLUGIN_DIR : dirname( __DIR__, 2 ) . '/';
		$template   = $plugin_dir . 'templates/admin/setup-wizard.php';

		if ( file_exists( $template ) ) {
			require $template;
		}
	}
}
