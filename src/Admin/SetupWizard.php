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
		wp_enqueue_style( 'woocommerce_admin_styles' );
		wp_enqueue_style(
			'shipbg-admin',
			$plugin_url . 'assets/css/admin/admin.css',
			array( 'woocommerce_admin_styles' ),
			$version . '-' . filemtime( SHIPBG_PLUGIN_DIR . 'assets/css/admin/admin.css' )
		);
		$setup_style_deps = array( 'shipbg-admin' );
		if ( wp_style_is( 'select2', 'registered' ) ) {
			wp_enqueue_style( 'select2' );
			$setup_style_deps[] = 'select2';
		} elseif ( function_exists( 'WC' ) && WC() ) {
			wp_enqueue_style(
				'select2',
				WC()->plugin_url() . '/assets/css/select2.css',
				array(),
				WC()->version
			);
			$setup_style_deps[] = 'select2';
		}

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

		wp_register_script(
			'shipbg-money',
			$plugin_url . 'assets/js/utils/money.js',
			array(),
			$version . '-' . filemtime( SHIPBG_PLUGIN_DIR . 'assets/js/utils/money.js' ),
			true
		);

		// Wizard orchestration JS.
		wp_enqueue_script(
			'shipbg-setup-wizard',
			$plugin_url . 'assets/js/admin/setup-wizard.js',
			array( 'jquery', 'wc-enhanced-select', 'shipbg-admin-settings', 'shipbg-rest-client', 'shipbg-money' ),
			$version . '-' . filemtime( SHIPBG_PLUGIN_DIR . 'assets/js/admin/setup-wizard.js' ),
			true
		);

		wp_enqueue_script(
			'shipbg-concierge-offer',
			$plugin_url . 'assets/js/admin/concierge-offer.js',
			array( 'jquery', 'shipbg-rest-client', 'wc-backbone-modal' ),
			$version . '-' . filemtime( SHIPBG_PLUGIN_DIR . 'assets/js/admin/concierge-offer.js' ),
			true
		);
		wp_localize_script(
			'shipbg-concierge-offer',
			'shipbgConcierge',
			array(
				'i18n' => array(
					'sending'         => __( 'Sending...', 'shipbg-for-woocommerce' ),
					'sentTitle'       => __( 'Thanks - we\'ll be in touch', 'shipbg-for-woocommerce' ),
					'sentBody'        => __( 'Your request was sent to the ShipBG team.', 'shipbg-for-woocommerce' ),
					'error'           => __( 'Couldn\'t send the request. Try again.', 'shipbg-for-woocommerce' ),
					'modalTitle'      => __( 'How should we contact you?', 'shipbg-for-woocommerce' ),
					'contactRequired' => __( 'Add both email and phone before sending the request.', 'shipbg-for-woocommerce' ),
				),
			)
		);

		$checkout_notice        = new CheckoutFieldsNotice();
		$carrier_service        = null;
		$carrier_fields         = array();
		$carrier_field_sections = array();
		$carrier_setup_sections = array();
		$accounts               = array();
		$api_url                = Plugin::get_api_url();

		if ( $auth_service->is_connected() ) {
			try {
				$token           = $auth_service->get_token();
				$client          = new Client( $api_url, $token );
				$carrier_service = new CarrierService( $client );

				foreach ( CarrierService::get_supported_carriers() as $slug => $name ) {
					unset( $name );
					$carrier_fields[ $slug ]         = $this->get_wizard_credential_fields( $slug, $carrier_service->get_credential_fields( $slug ) );
					$carrier_field_sections[ $slug ] = $this->get_wizard_credential_sections( $slug, $carrier_fields[ $slug ] );
					$carrier_setup_sections[ $slug ] = array(
						'sender_setup_settings' => $this->get_wizard_manifest_settings_fields( $carrier_service, $slug, CarrierSetupSections::SENDER_SETUP ),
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

		$carriers                 = array();
		$configured_carrier_slugs = array();
		foreach ( CarrierService::get_supported_carriers() as $slug => $name ) {
			$prod_account          = $accounts[ $slug ]['production'] ?? null;
			$sandbox_account       = $accounts[ $slug ]['sandbox'] ?? null;
			$has_prod              = ! empty( $prod_account ) && ! empty( $prod_account['has_credentials'] );
			$has_sandbox           = ! empty( $sandbox_account ) && ! empty( $sandbox_account['has_credentials'] );
			$prod_sender_config    = is_array( $prod_account['sender_config'] ?? null ) ? $prod_account['sender_config'] : array();
			$sandbox_sender_config = is_array( $sandbox_account['sender_config'] ?? null ) ? $sandbox_account['sender_config'] : array();
			$prod_settings         = is_array( $prod_account['settings'] ?? null ) ? $prod_account['settings'] : array();
			$sandbox_settings      = is_array( $sandbox_account['settings'] ?? null ) ? $sandbox_account['settings'] : array();
			$prod_sender           = is_array( $prod_settings['sender'] ?? null ) ? $prod_settings['sender'] : array();
			$sandbox_sender        = is_array( $sandbox_settings['sender'] ?? null ) ? $sandbox_settings['sender'] : array();

			if ( 'speedy' === $slug ) {
				$prod_sender_type                        = (string) ( $prod_sender_config['sender_type'] ?? '' );
				$sandbox_sender_type                     = (string) ( $sandbox_sender_config['sender_type'] ?? '' );
				$prod_sender_config['sender_account']    = 'private_person' === $prod_sender_type
					? 'private_person'
					: ( ( in_array( $prod_sender_type, array( 'company', 'contract' ), true ) && ! empty( $prod_sender_config['client_id'] ) )
						? (string) $prod_sender_config['client_id']
						: '' );
				$sandbox_sender_config['sender_account'] = 'private_person' === $sandbox_sender_type
					? 'private_person'
					: ( ( in_array( $sandbox_sender_type, array( 'company', 'contract' ), true ) && ! empty( $sandbox_sender_config['client_id'] ) )
						? (string) $sandbox_sender_config['client_id']
						: '' );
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
				'production_sender'        => array_filter( $prod_sender, static fn( $v ): bool => null !== $v && '' !== $v ),
				'sandbox_sender'           => array_filter( $sandbox_sender, static fn( $v ): bool => null !== $v && '' !== $v ),
				'production_sender_config' => array_filter( $prod_sender_config, static fn( $v ): bool => null !== $v && '' !== $v ),
				'sandbox_sender_config'    => array_filter( $sandbox_sender_config, static fn( $v ): bool => null !== $v && '' !== $v ),
				'production_defaults'      => $this->get_account_defaults( $slug, $prod_settings ),
				'sandbox_defaults'         => $this->get_account_defaults( $slug, $sandbox_settings ),
				'supports_sandbox'         => $supports_sandbox,
				'help'                     => $this->get_carrier_help_text( $slug ),
				'help_html'                => $this->get_carrier_help_html( $slug ),
			);

			if ( ! $is_unavailable && ( $has_prod || $has_sandbox ) ) {
				$configured_carrier_slugs[] = $slug;
			}
		}

		$preflight       = $this->run_preflight_checks( $carrier_service );
		$stored_selected = get_option( self::OPTION_SELECTED_CARRIERS, null );
		$selected        = is_array( $stored_selected ) ? CarrierService::normalize_carrier_slugs( $stored_selected ) : array();
		if ( ! is_array( $stored_selected ) && 'yes' === get_option( self::OPTION_COMPLETED ) ) {
			$selected = $configured_carrier_slugs;
		}

		wp_localize_script(
			'shipbg-setup-wizard',
			'shipbgWizard',
			array(
				'restUrl'              => esc_url_raw( rest_url( 'shipbg/v1/' ) ),
				'nonce'                => wp_create_nonce( 'wp_rest' ),
				'carrierNonce'         => wp_create_nonce( 'wp_rest' ),
				'isConnected'          => $auth_service->is_connected(),
				'carriers'             => $carriers,
				'carrierFields'        => $carrier_fields,
				'carrierFieldSections' => $carrier_field_sections,
				'carrierSetupSections' => $carrier_setup_sections,
				'callbackUrl'          => 'https://shipbg.com/contacts',
				'preflight'            => $preflight,
				'isBlocksCheckout'     => $checkout_notice->is_blocks_checkout(),
				'settingsUrl'          => admin_url( 'admin.php?page=wc-settings&tab=shipbg' ),
				'carriersUrl'          => admin_url( 'admin.php?page=wc-settings&tab=shipbg&section=carriers' ),
				'pricingRulesUrl'      => admin_url( 'admin.php?page=wc-settings&tab=shipbg&section=pricing_rules' ),
				'carrierRoutingUrl'    => admin_url( 'admin.php?page=wc-settings&tab=shipbg&section=carrier_routing' ),
				'shopUrl'              => home_url( '/' ),
				'carrierImagesUrl'     => $plugin_url . 'assets/images/carriers/',
				'selectedCarriers'     => $selected,
				'countries'            => $this->get_country_options(),
				'i18n'                 => array(
					'connectRequired'             => __( 'Please connect to ShipBG before continuing.', 'shipbg-for-woocommerce' ),
					'allCarriersRequired'         => __( 'Each carrier you selected must be saved and verified before you can continue. Go back to remove any you can\'t get working.', 'shipbg-for-woocommerce' ),
					'sandboxConnected'            => __( 'Sandbox connected', 'shipbg-for-woocommerce' ),
					'productionConnected'         => __( 'Production connected', 'shipbg-for-woocommerce' ),
					'leaveBlankToKeep'            => __( 'Leave blank to keep current', 'shipbg-for-woocommerce' ),
					'credsSavedPickToFinish'      => __( '✓ Credentials saved. Choose the option above to finish setup.', 'shipbg-for-woocommerce' ),
					'calculating'                 => __( 'Calculating rates...', 'shipbg-for-woocommerce' ),
					'toAddress'                   => __( 'To address', 'shipbg-for-woocommerce' ),
					'toPickupPoint'               => __( 'To pickup point', 'shipbg-for-woocommerce' ),
					'rateGroupAddress'            => __( 'To address', 'shipbg-for-woocommerce' ),
					'rateGroupOffice'             => __( 'To office', 'shipbg-for-woocommerce' ),
					'rateGroupLocker'             => __( 'To locker', 'shipbg-for-woocommerce' ),
					'rateGroupPostbox'            => __( 'To postbox', 'shipbg-for-woocommerce' ),
					'editAddress'                 => __( 'Edit address', 'shipbg-for-woocommerce' ),
					'cancelEdit'                  => __( 'Cancel edit', 'shipbg-for-woocommerce' ),
					'applyAndTestAddress'         => __( 'Apply & test address', 'shipbg-for-woocommerce' ),
					'resetAddress'                => __( 'Reset', 'shipbg-for-woocommerce' ),
					'country'                     => __( 'Country', 'shipbg-for-woocommerce' ),
					'addressLine1'                => __( 'Street address', 'shipbg-for-woocommerce' ),
					'addressLine2'                => __( 'Apartment, suite, etc. (optional)', 'shipbg-for-woocommerce' ),
					'city'                        => __( 'City', 'shipbg-for-woocommerce' ),
					'state'                       => __( 'State/County', 'shipbg-for-woocommerce' ),
					'postcode'                    => __( 'Postcode / ZIP', 'shipbg-for-woocommerce' ),
					'postalCode'                  => __( 'Postal code', 'shipbg-for-woocommerce' ),
					'street'                      => __( 'Street', 'shipbg-for-woocommerce' ),
					'streetNumber'                => __( 'No.', 'shipbg-for-woocommerce' ),
					'phone'                       => __( 'Phone', 'shipbg-for-woocommerce' ),
					'noRatesForCarrier'           => __( 'No rates returned for this carrier.', 'shipbg-for-woocommerce' ),
					'finishSuccess'               => __( 'Your store is ready to ship with ShipBG!', 'shipbg-for-woocommerce' ),
					'saveAndTest'                 => __( 'Save & test', 'shipbg-for-woocommerce' ),
					'edit'                        => __( 'Edit', 'shipbg-for-woocommerce' ),
					'retest'                      => __( 'Re-test', 'shipbg-for-woocommerce' ),
					'retesting'                   => __( 'Re-testing…', 'shipbg-for-woocommerce' ),
					'cancel'                      => __( 'Cancel', 'shipbg-for-woocommerce' ),
					'saving'                      => __( 'Saving...', 'shipbg-for-woocommerce' ),
					'verified'                    => __( 'Verified', 'shipbg-for-woocommerce' ),
					'verifyFailed'                => __( 'Verification failed', 'shipbg-for-woocommerce' ),
					'verificationStale'           => __( 'Please re-test these credentials.', 'shipbg-for-woocommerce' ),
					'remove'                      => __( 'Remove', 'shipbg-for-woocommerce' ),
					'removeConfirm'               => __( 'Remove this carrier from the setup? You can add it back from the previous step.', 'shipbg-for-woocommerce' ),
					'removed'                     => __( 'Carrier removed.', 'shipbg-for-woocommerce' ),
					'comingSoon'                  => __( 'Coming soon', 'shipbg-for-woocommerce' ),
					'nextDisabledReason'          => __( 'Save and verify every selected carrier before continuing.', 'shipbg-for-woocommerce' ),
					'senderNextDisabledReason'    => __( 'Complete sender information for every selected carrier before continuing.', 'shipbg-for-woocommerce' ),
					'useSandbox'                  => __( 'Use sandbox/test mode', 'shipbg-for-woocommerce' ),
					'verifying'                   => __( 'Verifying...', 'shipbg-for-woocommerce' ),
					'checking'                    => __( 'Checking...', 'shipbg-for-woocommerce' ),
					'preflightError'              => __( 'Preflight checks failed. Please try again.', 'shipbg-for-woocommerce' ),
					'supportTitle'                => __( 'Need help?', 'shipbg-for-woocommerce' ),
					'supportMessage'              => __( 'One or more checks did not pass. The issue may be with your account, your store settings, or a carrier service. Get in touch with our team and we will help you fix it.', 'shipbg-for-woocommerce' ),
					'supportCta'                  => __( 'Contact us', 'shipbg-for-woocommerce' ),
					'dynamicLoading'              => __( 'Loading options...', 'shipbg-for-woocommerce' ),
					'dynamicEmpty'                => __( '— Select —', 'shipbg-for-woocommerce' ),
					'dynamicLoadFailed'           => __( 'Failed to load options. Please try saving again.', 'shipbg-for-woocommerce' ),
					'authenticated'               => __( 'Authenticated', 'shipbg-for-woocommerce' ),
					'needsSenderDetails'          => __( 'Needs sender information', 'shipbg-for-woocommerce' ),
					'needsCarrierSenderSelection' => __( 'Needs carrier sender selection', 'shipbg-for-woocommerce' ),
					'readyForLiveCheck'           => __( 'Ready for live check', 'shipbg-for-woocommerce' ),
					'pickupSenderAddress'         => CarrierSetupSections::section_title( CarrierSetupSections::SENDER_INFORMATION ),
					'senderSetup'                 => CarrierSetupSections::section_title( CarrierSetupSections::SENDER_SETUP ),
					'senderSetupHelp'             => CarrierSetupSections::section_description( CarrierSetupSections::SENDER_SETUP ),
					'senderAddressHelp'           => CarrierSetupSections::section_description( CarrierSetupSections::SENDER_INFORMATION ),
					'checkoutExposureSummary'     => CarrierSetupSections::section_title( CarrierSetupSections::CHECKOUT ),
					'checkoutExposureSummaryHelp' => CarrierSetupSections::checkout_summary_description(),
					'checkoutExposureSelected'    => __( 'Selected for this setup', 'shipbg-for-woocommerce' ),
					'checkoutExposureConfigured'  => __( 'Configured outside this setup', 'shipbg-for-woocommerce' ),
					'checkoutExposureNone'        => __( 'No carriers selected for this setup yet.', 'shipbg-for-woocommerce' ),
					'saveSenderDetails'           => __( 'Save sender information', 'shipbg-for-woocommerce' ),
					'selectCountry'               => __( 'Select country', 'shipbg-for-woocommerce' ),
					'searchOffice'                => __( 'Search for an office...', 'shipbg-for-woocommerce' ),
					'failedLoadOffice'            => __( 'Failed to load office.', 'shipbg-for-woocommerce' ),
					'none'                        => __( 'None', 'shipbg-for-woocommerce' ),
				),
			)
		);
	}

	/**
	 * Filter credential fields that the setup wizard can render.
	 *
	 * @param string                      $slug   Carrier slug.
	 * @param array<string, array<mixed>> $fields Raw credential fields.
	 * @return array<string, array<mixed>>
	 */
	private function get_wizard_credential_fields( string $slug, array $fields ): array {
		$wizard_fields = array();

		foreach ( $fields as $field_key => $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}

			$field_key     = (string) $field_key;
			$section       = CarrierSetupSections::credential_field_section( $slug, $field_key, $field );
			$force_visible = CarrierSetupSections::force_credential_field_visible( $slug, $field_key, $section );
			if ( false === ( $field['wizard'] ?? true ) && ! $force_visible ) {
				continue;
			}

			if ( ! CarrierSetupSections::is_renderable_credential_field( $field, $force_visible, true ) ) {
				continue;
			}

			$wizard_fields[ $field_key ] = $field;
		}

		return $wizard_fields;
	}

	/**
	 * Map wizard credential fields to their setup section.
	 *
	 * @param string                      $slug   Carrier slug.
	 * @param array<string, array<mixed>> $fields Wizard credential fields.
	 * @return array<string, string>
	 */
	private function get_wizard_credential_sections( string $slug, array $fields ): array {
		$sections = array();

		foreach ( $fields as $field_key => $field ) {
			if ( is_array( $field ) ) {
				$sections[ (string) $field_key ] = CarrierSetupSections::credential_field_section( $slug, (string) $field_key, $field );
			}
		}

		return $sections;
	}

	/**
	 * Get manifest settings fields for a wizard section.
	 *
	 * @param CarrierService $carrier_service Carrier service.
	 * @param string         $slug            Carrier slug.
	 * @param string         $section         Section key.
	 * @return list<array<string, mixed>>
	 */
	private function get_wizard_manifest_settings_fields( CarrierService $carrier_service, string $slug, string $section ): array {
		$manifest = $carrier_service->get_carrier_manifest();
		$entry    = isset( $manifest[ $slug ] ) && is_array( $manifest[ $slug ] ) ? $manifest[ $slug ] : null;

		if ( null === $entry ) {
			return array();
		}

		$fields = array();
		foreach ( CarrierFieldRegistry::for_surface( $entry, 'settings' ) as $field ) {
			if ( ! is_array( $field ) || ! empty( $field['render'] ) ) {
				continue;
			}

			$storage_key     = $this->field_storage_key( $field );
			$is_sender_setup = CarrierSetupSections::is_sender_setup_setting_field( $slug, $storage_key );
			if ( CarrierSetupSections::SENDER_SETUP === $section && ! $is_sender_setup ) {
				continue;
			}
			if ( CarrierSetupSections::SHIPMENT_DEFAULTS === $section && $is_sender_setup ) {
				continue;
			}

			$fields[] = $this->normalise_wizard_setting_field( $slug, $field );
		}

		return $fields;
	}

	/**
	 * Normalize a backend manifest field to the compact JS shape the wizard uses.
	 *
	 * @param string               $slug  Carrier slug.
	 * @param array<string, mixed> $field Manifest field descriptor.
	 * @return array<string, mixed>
	 */
	private function normalise_wizard_setting_field( string $slug, array $field ): array {
		$key         = (string) ( $field['key'] ?? '' );
		$storage_key = $this->field_storage_key( $field );
		$type        = (string) ( $field['type'] ?? 'text' );

		$out = array(
			'key'         => $key,
			'storage_key' => $storage_key,
			'type'        => $type,
			'label'       => CarrierFieldLabels::get( $slug . '.' . $key ),
			'description' => $this->resolve_field_description( $field ),
			'options'     => $this->normalise_wizard_field_options( $slug, $key, is_array( $field['options'] ?? null ) ? $field['options'] : array() ),
		);

		if ( array_key_exists( 'default', $field ) ) {
			$out['default'] = $field['default'];
		}

		$dependencies = isset( $field['applies_when'] ) && is_array( $field['applies_when'] )
			? $field['applies_when']
			: $this->get_wizard_field_dependencies( $slug, $storage_key );
		if ( ! empty( $dependencies ) ) {
			$out['applies_when'] = $dependencies;
		}

		if ( isset( $field['empty_label_key'] ) ) {
			$out['empty_label'] = CarrierFieldLabels::get( (string) $field['empty_label_key'] );
		}

		return $out;
	}

	/**
	 * Return wizard-only dependencies for fields whose backend manifest cannot express them yet.
	 *
	 * @param string $slug        Carrier slug.
	 * @param string $storage_key Field storage key.
	 * @return array<string, string>
	 */
	private function get_wizard_field_dependencies( string $slug, string $storage_key ): array {
		if ( 'speedy' === $slug && 'sender_office_id' === $storage_key ) {
			return array( 'send_from' => 'office' );
		}

		return array();
	}

	/**
	 * Normalize manifest select options to value => translated label.
	 *
	 * @param string $slug    Carrier slug.
	 * @param string $key     Field schema key.
	 * @param array  $options Raw options.
	 * @return array<string, string>
	 */
	private function normalise_wizard_field_options( string $slug, string $key, array $options ): array {
		if ( empty( $options ) ) {
			return array();
		}

		$normalised = array();
		$is_list    = array_keys( $options ) === range( 0, count( $options ) - 1 );
		foreach ( $options as $option_value => $option_label ) {
			$value = $is_list ? (string) $option_label : (string) $option_value;
			$label = $is_list ? CarrierFieldLabels::get( $slug . '.' . $key . '.' . $value ) : CarrierFieldLabels::get( (string) $option_label );

			if ( $label === (string) $option_label && ! $is_list ) {
				$label = CarrierFieldLabels::get( $slug . '.' . $key . '.' . $value );
			}

			$normalised[ $value ] = $label;
		}

		return $normalised;
	}

	/**
	 * Resolve a manifest field description through the label catalog.
	 *
	 * @param array<string, mixed> $field Field descriptor.
	 */
	private function resolve_field_description( array $field ): string {
		$description = isset( $field['description'] ) ? (string) $field['description'] : '';

		return '' !== $description ? CarrierFieldLabels::get( $description ) : '';
	}

	/**
	 * Get manifest field storage key.
	 *
	 * @param array<string, mixed> $field Field descriptor.
	 */
	private function field_storage_key( array $field ): string {
		return (string) ( $field['wire_key'] ?? $field['key'] ?? '' );
	}

	/**
	 * Read saved default values for one carrier account settings bag.
	 *
	 * @param string               $slug     Carrier slug.
	 * @param array<string, mixed> $settings Carrier account settings.
	 * @return array<string, mixed>
	 */
	private function get_account_defaults( string $slug, array $settings ): array {
		$key = $slug . '_defaults';

		return isset( $settings[ $key ] ) && is_array( $settings[ $key ] ) ? $settings[ $key ] : array();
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

		$stored_step = (int) get_option( self::OPTION_STEP, 1 );
		if ( 'yes' === get_option( self::OPTION_COMPLETED ) && $stored_step <= 1 ) {
			$stored_step = 2;
		}

		$step = max( 1, min( 6, $stored_step ) );

		$plugin_dir = defined( 'SHIPBG_PLUGIN_DIR' ) ? SHIPBG_PLUGIN_DIR : dirname( __DIR__, 2 ) . '/';
		$template   = $plugin_dir . 'templates/admin/setup-wizard.php';

		if ( file_exists( $template ) ) {
			require $template;
		}
	}

	/**
	 * Run preflight checks for step 5.
	 *
	 * @param CarrierService|null $carrier_service Reads the store's carriers; null when not connected.
	 * @return array<string, mixed>
	 */
	private function run_preflight_checks( ?CarrierService $carrier_service ): array {
		return ( new CheckoutFieldsNotice( $carrier_service ) )->get_preflight_checks();
	}

	/**
	 * Get WooCommerce countries for the live rate address editor.
	 *
	 * @return array<string, string>
	 */
	private function get_country_options(): array {
		if ( function_exists( 'WC' ) && WC() && isset( WC()->countries ) ) {
			$countries = WC()->countries->get_countries();
			if ( is_array( $countries ) && ! empty( $countries ) ) {
				return $countries;
			}
		}

		return array(
			'BG' => __( 'Bulgaria', 'shipbg-for-woocommerce' ),
			'RO' => __( 'Romania', 'shipbg-for-woocommerce' ),
			'CY' => __( 'Cyprus', 'shipbg-for-woocommerce' ),
			'DE' => __( 'Germany', 'shipbg-for-woocommerce' ),
			'US' => __( 'United States (US)', 'shipbg-for-woocommerce' ),
		);
	}

	/**
	 * Get help text for a carrier explaining how to obtain credentials.
	 *
	 * @param string $carrier Carrier slug.
	 * @return string
	 */
	private function get_carrier_help_text( string $carrier ): string {
		$texts = array(
			'econt'   => __( 'Register or log in to the Econt account you will send from at login.econt.com/register. Then open e-Econt: Профил → Интеграция за онлайн магазини → Създай потребителско име и парола. Use that integration username and password here.', 'shipbg-for-woocommerce' ),
			'speedy'  => __( 'Register as a Speedy client at myspeedy.speedy.bg/signup, then email api.registration@speedy.bg to request API credentials (include your name, company, client number and phone).', 'shipbg-for-woocommerce' ),
			'boxnow'  => __( 'Become a BoxNow partner at boxnow.bg/get-in-touch. Their team issues your client ID, secret, partner ID and warehouse ID, plus Partner Portal access.', 'shipbg-for-woocommerce' ),
			'pigeon'  => __( 'Request API access at pigeonexpress.com/contact or call 0700 111 33 — Pigeon will issue your API Key and Secret.', 'shipbg-for-woocommerce' ),
			'sameday' => __( 'Onboard at newcustomers.sameday.bg — sign the contract online and you\'ll receive your eAWB username and password.', 'shipbg-for-woocommerce' ),
			'postone' => __( 'Register at postone.eu/registration, then sign in to the API Portal at api.postone.eu to generate your client ID and secret.', 'shipbg-for-woocommerce' ),
			'direx'   => __( 'Sign in to the Direx API Portal at api.direx.bg to find your client ID and secret.', 'shipbg-for-woocommerce' ),
			'bgpost'  => __( 'Contact Bulgarian Posts to arrange API access for your business account.', 'shipbg-for-woocommerce' ),
			'a1post'  => __( 'Contact A1 Post for API access credentials.', 'shipbg-for-woocommerce' ),
		);

		return $texts[ $carrier ] ?? '';
	}

	/**
	 * Get sanitized help HTML for carrier credential setup.
	 *
	 * Link markup intentionally lives in the translated string so translators can
	 * move the anchor around the sentence. URLs stay as escaped placeholders.
	 *
	 * @param string $carrier Carrier slug.
	 * @return string
	 */
	private function get_carrier_help_html( string $carrier ): string {
		$allowed_html = array(
			'a' => array(
				'href'   => array(),
				'target' => array(),
				'rel'    => array(),
			),
		);

		switch ( $carrier ) {
			case 'econt':
				$html = sprintf(
					/* translators: 1: Econt registration/login URL. 2: e-Econt URL. */
					__( 'Register or log in to the Econt account you will send from at <a href="%1$s" target="_blank" rel="noopener noreferrer">login.econt.com/register</a>. Then open <a href="%2$s" target="_blank" rel="noopener noreferrer">e-Econt</a>: Профил → Интеграция за онлайн магазини → Създай потребителско име и парола. Use that integration username and password here.', 'shipbg-for-woocommerce' ),
					esc_url( 'https://login.econt.com/register/' ),
					esc_url( 'https://ee.econt.com/index.php' )
				);
				break;

			case 'speedy':
				$html = sprintf(
					/* translators: 1: Speedy signup URL. 2: Speedy API registration email link. */
					__( 'Register as a Speedy client at <a href="%1$s" target="_blank" rel="noopener noreferrer">myspeedy.speedy.bg/signup</a>, then email <a href="%2$s">api.registration@speedy.bg</a> to request API credentials (include your name, company, client number and phone).', 'shipbg-for-woocommerce' ),
					esc_url( 'https://myspeedy.speedy.bg/signup' ),
					esc_url( 'mailto:api.registration@speedy.bg' )
				);
				break;

			case 'boxnow':
				$html = sprintf(
					/* translators: %s: BoxNow partner inquiry URL. */
					__( 'Become a BoxNow partner at <a href="%s" target="_blank" rel="noopener noreferrer">boxnow.bg/get-in-touch</a>. Their team issues your client ID, secret, partner ID and warehouse ID, plus Partner Portal access.', 'shipbg-for-woocommerce' ),
					esc_url( 'https://boxnow.bg/get-in-touch' )
				);
				break;

			case 'pigeon':
				$html = sprintf(
					/* translators: %s: Pigeon contact URL. */
					__( 'Request API access at <a href="%s" target="_blank" rel="noopener noreferrer">pigeonexpress.com/contact</a> or call 0700 111 33 — Pigeon will issue your API Key and Secret.', 'shipbg-for-woocommerce' ),
					esc_url( 'https://pigeonexpress.com/contact' )
				);
				break;

			case 'sameday':
				$html = sprintf(
					/* translators: %s: Sameday onboarding URL. */
					__( 'Onboard at <a href="%s" target="_blank" rel="noopener noreferrer">newcustomers.sameday.bg</a> — sign the contract online and you\'ll receive your eAWB username and password.', 'shipbg-for-woocommerce' ),
					esc_url( 'https://newcustomers.sameday.bg' )
				);
				break;

			case 'postone':
				$html = sprintf(
					/* translators: 1: PostOne registration URL. 2: PostOne API Portal URL. */
					__( 'Register at <a href="%1$s" target="_blank" rel="noopener noreferrer">postone.eu/registration</a>, then sign in to the API Portal at <a href="%2$s" target="_blank" rel="noopener noreferrer">api.postone.eu</a> to generate your client ID and secret.', 'shipbg-for-woocommerce' ),
					esc_url( 'https://postone.eu/registration' ),
					esc_url( 'https://api.postone.eu' )
				);
				break;

			case 'direx':
				$html = sprintf(
					/* translators: %s: Direx API Portal URL. */
					__( 'Sign in to the Direx API Portal at <a href="%s" target="_blank" rel="noopener noreferrer">api.direx.bg</a> to find your client ID and secret.', 'shipbg-for-woocommerce' ),
					esc_url( 'https://api.direx.bg' )
				);
				break;

			default:
				$html = esc_html( $this->get_carrier_help_text( $carrier ) );
				break;
		}

		return wp_kses( $html, $allowed_html );
	}
}
