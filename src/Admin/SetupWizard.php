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


use ShipBG\WooCommerce\API\Client;
use ShipBG\WooCommerce\Core\Plugin;
use ShipBG\WooCommerce\Services\AuthService;
use ShipBG\WooCommerce\Services\CarrierService;

defined( 'ABSPATH' ) || exit;

/**
 * Setup Wizard controller.
 */
class SetupWizard {

	const MENU_SLUG                = 'shipbg-setup-wizard';
	const OPTION_COMPLETED         = 'shipbg_setup_wizard_completed';
	const OPTION_STEP              = 'shipbg_wizard_step';
	const OPTION_SELECTED_CARRIERS = 'shipbg_wizard_selected_carriers';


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
		// WordPress populates the page <title> from the global $title on admin screens.
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Required by WP admin chrome.
		$GLOBALS['title'] = __( 'ShipBG Setup Wizard', 'shipbg-for-woocommerce' );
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
			'manage_woocommerce',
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

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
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

		// Base admin styles supply the connection-panel component primitives
		// (plan badge, usage bar, status dot, upgrade notice) that the wizard
		// step-1 account panel reuses; setup-wizard.css layers on top.
		wp_enqueue_style(
			'shipbg-admin',
			$plugin_url . 'assets/css/admin/admin.css',
			array(),
			$version . '-' . filemtime( SHIPBG_PLUGIN_DIR . 'assets/css/admin/admin.css' )
		);

		wp_enqueue_style(
			'shipbg-setup-wizard',
			$plugin_url . 'assets/css/admin/setup-wizard.css',
			array( 'shipbg-admin' ),
			$version . '-' . filemtime( SHIPBG_PLUGIN_DIR . 'assets/css/admin/setup-wizard.css' )
		);

		// Settings JS (handles OAuth connect popup).
		wp_enqueue_script(
			'shipbg-admin-settings',
			$plugin_url . 'assets/js/admin/settings.js',
			array( 'jquery' ),
			$version,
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
					'disconnected' => __( 'Not connected', 'shipbg-for-woocommerce' ),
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
			array(
				'base_url'   => esc_url_raw( rest_url( 'shipbg/v1/' ) ),
				'rest_nonce' => wp_create_nonce( 'wp_rest' ),
			)
		);

		// Wizard orchestration JS.
		wp_enqueue_script(
			'shipbg-setup-wizard',
			$plugin_url . 'assets/js/admin/setup-wizard.js',
			array( 'jquery', 'shipbg-admin-settings', 'shipbg-rest-client' ),
			$version . '-' . filemtime( SHIPBG_PLUGIN_DIR . 'assets/js/admin/setup-wizard.js' ),
			true
		);

		$sender          = new SenderSettings();
		$checkout_notice = new CheckoutFieldsNotice();
		$carrier_service = null;
		$carrier_fields  = array();
		$accounts        = array();
		$api_url         = Plugin::get_api_url();

		if ( $auth_service->is_connected() ) {
			try {
				$token           = $auth_service->get_token();
				$client          = new Client( $api_url, $token );
				$carrier_service = new CarrierService( $client );

				foreach ( CarrierService::get_supported_carriers() as $slug => $name ) {
					$carrier_fields[ $slug ] = array_filter(
						$carrier_service->get_credential_fields( $slug ),
						static function ( array $field ): bool {
							return false !== ( $field['wizard'] ?? true );
						}
					);
				}

				$raw_accounts = $carrier_service->list_accounts();
				foreach ( $raw_accounts as $account ) {
					if ( ! empty( $account['carrier'] ) ) {
						if ( empty( $accounts[ $account['carrier'] ] ) ) {
							$accounts[ $account['carrier'] ] = array();
						}
						$env                                     = ! empty( $account['is_test'] ) ? 'sandbox' : 'production';
						$accounts[ $account['carrier'] ][ $env ] = $account;
					}
				}
			} catch ( \Exception $e ) {
				$carrier_service = null;
			}
		}

		$carriers = array();
		foreach ( CarrierService::get_supported_carriers() as $slug => $name ) {
			$prod_account          = $accounts[ $slug ]['production'] ?? null;
			$sandbox_account       = $accounts[ $slug ]['sandbox'] ?? null;
			$has_prod              = ! empty( $prod_account ) && ! empty( $prod_account['has_credentials'] );
			$has_sandbox           = ! empty( $sandbox_account ) && ! empty( $sandbox_account['has_credentials'] );
			$prod_sender_config    = is_array( $prod_account['sender_config'] ?? null ) ? $prod_account['sender_config'] : array();
			$sandbox_sender_config = is_array( $sandbox_account['sender_config'] ?? null ) ? $sandbox_account['sender_config'] : array();

			if ( 'speedy' === $slug ) {
				$prod_sender_config['sender_account']    = ( ( $prod_sender_config['sender_type'] ?? '' ) === 'company' && ! empty( $prod_sender_config['client_id'] ) )
					? (string) $prod_sender_config['client_id']
					: '';
				$sandbox_sender_config['sender_account'] = ( ( $sandbox_sender_config['sender_type'] ?? '' ) === 'company' && ! empty( $sandbox_sender_config['client_id'] ) )
					? (string) $sandbox_sender_config['client_id']
					: '';
			}
			$supports_sandbox  = $carrier_service ? $carrier_service->carrier_supports_sandbox( $slug ) : false;
			$is_unavailable    = CarrierService::is_carrier_unavailable( $slug );
			$unavailable_label = CarrierService::get_unavailable_label( $slug );
			$carriers[ $slug ] = array(
				'name'                     => $name,
				'unavailable'              => $is_unavailable,
				'unavailable_label'        => $unavailable_label,
				'has_credentials'          => ! $is_unavailable && ( $has_prod || $has_sandbox ),
				'account_id'               => $prod_account['id'] ?? '',
				'sandbox_account_id'       => $sandbox_account['id'] ?? '',
				'has_prod_credentials'     => ! $is_unavailable && $has_prod,
				'has_sandbox_credentials'  => ! $is_unavailable && $has_sandbox,
				'production_sender_config' => array_filter( $prod_sender_config, static fn( $v ): bool => null !== $v && '' !== $v ),
				'sandbox_sender_config'    => array_filter( $sandbox_sender_config, static fn( $v ): bool => null !== $v && '' !== $v ),
				'supports_sandbox'         => $supports_sandbox,
				'help'                     => $this->get_carrier_help_text( $slug ),
			);
		}

		$preflight = $this->run_preflight_checks();

		wp_localize_script(
			'shipbg-setup-wizard',
			'shipbgWizard',
			array(
				'restUrl'          => esc_url_raw( rest_url( 'shipbg/v1/' ) ),
				'nonce'            => wp_create_nonce( 'wp_rest' ),
				'carrierNonce'     => wp_create_nonce( 'wp_rest' ),
				'isConnected'      => $auth_service->is_connected(),
				'senderData'       => $sender->get_sender_address(),
				'carriers'         => $carriers,
				'carrierFields'    => $carrier_fields,
				'callbackUrl'      => 'https://shipbg.com/contacts',
				'preflight'        => $preflight,
				'isBlocksCheckout' => $checkout_notice->is_blocks_checkout(),
				'settingsUrl'      => admin_url( 'admin.php?page=wc-settings&tab=shipbg' ),
				'shopUrl'          => home_url( '/' ),
				'carrierImagesUrl' => $plugin_url . 'assets/images/carriers/',
				'selectedCarriers' => CarrierService::filter_available_carriers( get_option( self::OPTION_SELECTED_CARRIERS, array() ) ),
				'i18n'             => array(
					'connectRequired'        => __( 'Please connect to ShipBG before continuing.', 'shipbg-for-woocommerce' ),
					'senderRequired'         => __( 'Please fill in the required sender fields.', 'shipbg-for-woocommerce' ),
					'allCarriersRequired'    => __( 'Each carrier you selected must be saved and verified before you can continue. Go back to remove any you can\'t get working.', 'shipbg-for-woocommerce' ),
					'sandboxConnected'       => __( 'Sandbox connected', 'shipbg-for-woocommerce' ),
					'productionConnected'    => __( 'Production connected', 'shipbg-for-woocommerce' ),
					'leaveBlankToKeep'       => __( 'Leave blank to keep current', 'shipbg-for-woocommerce' ),
					'credsSavedPickToFinish' => __( '✓ Credentials saved. Choose the option above to finish setup.', 'shipbg-for-woocommerce' ),
					'calculating'            => __( 'Calculating rates...', 'shipbg-for-woocommerce' ),
					'toAddress'              => __( 'To address', 'shipbg-for-woocommerce' ),
					'toPickupPoint'          => __( 'To pickup point', 'shipbg-for-woocommerce' ),
					'noRatesForCarrier'      => __( 'No rates returned for this carrier.', 'shipbg-for-woocommerce' ),
					'finishSuccess'          => __( 'Your store is ready to ship with ShipBG!', 'shipbg-for-woocommerce' ),
					'senderGreeting'         => __( 'Great to know you, {name}', 'shipbg-for-woocommerce' ),
					'saveAndTest'            => __( 'Save & test', 'shipbg-for-woocommerce' ),
					'edit'                   => __( 'Edit', 'shipbg-for-woocommerce' ),
					'retest'                 => __( 'Re-test', 'shipbg-for-woocommerce' ),
					'retesting'              => __( 'Re-testing…', 'shipbg-for-woocommerce' ),
					'cancel'                 => __( 'Cancel', 'shipbg-for-woocommerce' ),
					/* translators: %s: connection identifier (e.g. username, client_id, partner_id) */
					'connectedAs'            => __( 'Connected as %s', 'shipbg-for-woocommerce' ),
					'saving'                 => __( 'Saving...', 'shipbg-for-woocommerce' ),
					'verified'               => __( 'Verified', 'shipbg-for-woocommerce' ),
					'verifyFailed'           => __( 'Verification failed', 'shipbg-for-woocommerce' ),
					'verificationStale'      => __( 'Please re-test these credentials.', 'shipbg-for-woocommerce' ),
					'remove'                 => __( 'Remove', 'shipbg-for-woocommerce' ),
					'removeConfirm'          => __( 'Remove this carrier from the setup? You can add it back from the previous step.', 'shipbg-for-woocommerce' ),
					'removed'                => __( 'Carrier removed.', 'shipbg-for-woocommerce' ),
					'comingSoon'             => __( 'Coming soon', 'shipbg-for-woocommerce' ),
					'nextDisabledReason'     => __( 'Save and verify every selected carrier before continuing.', 'shipbg-for-woocommerce' ),
					'useSandbox'             => __( 'Use sandbox/test mode', 'shipbg-for-woocommerce' ),
					'verifying'              => __( 'Verifying...', 'shipbg-for-woocommerce' ),
					'checking'               => __( 'Checking...', 'shipbg-for-woocommerce' ),
					'preflightError'         => __( 'Preflight checks failed. Please try again.', 'shipbg-for-woocommerce' ),
					'supportTitle'           => __( 'Need help?', 'shipbg-for-woocommerce' ),
					'supportMessage'         => __( 'One or more checks did not pass. The issue may be with your account, your store settings, or a carrier service. Get in touch with our team and we will help you fix it.', 'shipbg-for-woocommerce' ),
					'supportCta'             => __( 'Contact us', 'shipbg-for-woocommerce' ),
					'dynamicLoading'         => __( 'Save credentials first to populate options.', 'shipbg-for-woocommerce' ),
					'dynamicEmpty'           => __( '— Select —', 'shipbg-for-woocommerce' ),
					'dynamicLoadFailed'      => __( 'Failed to load options. Please try saving again.', 'shipbg-for-woocommerce' ),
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
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'shipbg-for-woocommerce' ) );
		}

		if ( 'yes' === get_option( self::OPTION_COMPLETED ) ) {
			update_option( self::OPTION_STEP, 1 );
		}

		$step = max( 1, (int) get_option( self::OPTION_STEP, 1 ) );

		$plugin_dir = defined( 'SHIPBG_PLUGIN_DIR' ) ? SHIPBG_PLUGIN_DIR : dirname( __DIR__, 2 ) . '/';
		$template   = $plugin_dir . 'templates/admin/setup-wizard.php';

		if ( file_exists( $template ) ) {
			require $template;
		}
	}

	/**
	 * Run preflight checks for step 5.
	 *
	 * @return array<string, mixed>
	 */
	private function run_preflight_checks(): array {
		$checkout_notice = new CheckoutFieldsNotice();
		$issues          = $checkout_notice->get_issues();
		$phone_ok        = 'required' === get_option( 'woocommerce_checkout_phone_field', 'optional' );
		$zones_ok        = get_option( 'shipbg_shipping_zone_setup_done' ) === '1';
		$blocks_checkout = $checkout_notice->is_blocks_checkout();

		$checks = array(
			'phone'    => array(
				'ok'        => $phone_ok,
				'label'     => __( 'Phone number required in checkout', 'shipbg-for-woocommerce' ),
				'fixable'   => true,
				'fixAction' => 'fix_phone',
			),
			'zones'    => array(
				'ok'        => $zones_ok,
				'label'     => __( 'ShipBG added to shipping zones', 'shipbg-for-woocommerce' ),
				'fixable'   => true,
				'fixAction' => 'setup_zones',
			),
			'parcel'   => array(
				'ok'      => true,
				'label'   => __( 'Default parcel settings configured', 'shipbg-for-woocommerce' ),
				'fixable' => false,
			),
			'checkout' => array(
				'ok'      => ! $blocks_checkout,
				'label'   => __( 'Classic checkout enabled (Blocks checkout not supported)', 'shipbg-for-woocommerce' ),
				'fixable' => false,
			),
		);

		foreach ( $issues as $issue ) {
			$label = $issue['label'];
			if ( ! empty( $issue['detail'] ) ) {
				$label .= ' — ' . $issue['detail'];
			}
			$checks[] = array(
				'ok'        => false,
				'label'     => $label,
				'fixable'   => ! empty( $issue['fix_phone'] ),
				'fixAction' => ! empty( $issue['fix_phone'] ) ? 'fix_phone' : '',
			);
		}

		return $checks;
	}

	/**
	 * Check whether at least one production carrier account is configured.
	 *
	 * @return bool
	 */
	private function has_configured_carriers(): bool {
		$auth  = new AuthService();
		$token = $auth->get_token();

		if ( empty( $token ) ) {
			return false;
		}

		try {
			$api_url  = Plugin::get_api_url();
			$client   = new Client( $api_url, $token );
			$service  = new CarrierService( $client );
			$accounts = $service->list_accounts();

			foreach ( $accounts as $account ) {
				if ( ! empty( $account['has_credentials'] ) && empty( $account['is_test'] ) ) {
					return true;
				}
			}
		} catch ( \Exception $e ) {
			return false;
		}

		return false;
	}

	/**
	 * Get help text for a carrier explaining how to obtain credentials.
	 *
	 * @param string $carrier Carrier slug.
	 * @return string
	 */
	private function get_carrier_help_text( string $carrier ): string {
		$texts = array(
			'econt'   => __( 'Use your e-Econt portal credentials. Don\'t have one? Register at econt.com.', 'shipbg-for-woocommerce' ),
			'speedy'  => __( 'Contact your Speedy account manager or email api.support@speedy.bg to request API credentials.', 'shipbg-for-woocommerce' ),
			'sameday' => __( 'API credentials are provided when you sign your Sameday contract. Contact your Sameday representative.', 'shipbg-for-woocommerce' ),
			'boxnow'  => __( 'Email integrationsupport@boxnow.bg to register as a partner and receive API credentials.', 'shipbg-for-woocommerce' ),
			'bgpost'  => __( 'Contact Bulgarian Posts to arrange API access for your business account.', 'shipbg-for-woocommerce' ),
			'a1post'  => __( 'Contact A1 Post for API access credentials.', 'shipbg-for-woocommerce' ),
			'postone' => __( 'Register at postone.eu and generate API credentials from api.postone.eu.', 'shipbg-for-woocommerce' ),
		);

		return $texts[ $carrier ] ?? '';
	}
}
