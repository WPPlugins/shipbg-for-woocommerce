<?php
/**
 * Settings file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

declare(strict_types=1);
namespace ShipBG\WooCommerce\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


use ShipBG\WooCommerce\Core\Capabilities;
use ShipBG\WooCommerce\API\Client;
use ShipBG\WooCommerce\Admin\PricingRulesPage;
use ShipBG\WooCommerce\Admin\CarrierRoutingPage;
use ShipBG\WooCommerce\Services\AiKeyCrypto;
use ShipBG\WooCommerce\Services\AuthService;
use ShipBG\WooCommerce\Services\Money;
use ShipBG\WooCommerce\Services\ParcelCalculator;
use ShipBG\WooCommerce\Shipping\FallbackRateCarriers;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	exit;
}

/**
 * ShipBG Settings Page class.
 */
class Settings extends \WC_Settings_Page {

	/**
	 * Auth service instance.
	 *
	 * @var AuthService
	 */
	private AuthService $auth_service;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->id           = 'shipbg';
		$this->label        = __( 'ShipBG', 'shipbg-for-woocommerce' );
		$this->auth_service = new AuthService();

		parent::__construct();

		add_action( 'woocommerce_admin_field_shipbg_connection', array( $this, 'render_connection_field' ) );
		add_action( 'woocommerce_admin_field_shipbg_checkout_experience', array( $this, 'render_checkout_experience' ) );
		add_filter( 'woocommerce_admin_settings_sanitize_option', array( FallbackRateAmountSanitizer::class, 'sanitize' ), 10, 3 );
		add_filter( 'woocommerce_admin_settings_sanitize_option', array( DefaultParcelSanitizer::class, 'sanitize' ), 10, 3 );
		add_action( 'admin_init', array( $this, 'maybe_redirect_to_wizard' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_scripts' ) );

		// Encrypt BYOK AI key on save; never persist plaintext to wp_options.
		add_filter( 'pre_update_option_shipbg_ai_api_key', array( $this, 'maybe_encrypt_ai_api_key' ), 10, 2 );
		// Mask the rendered value on the Address Normalization admin tab so
		// the encrypted blob isn't visible inside the input element.
		add_filter( 'option_shipbg_ai_api_key', array( $this, 'mask_ai_api_key_for_display' ) );
	}

	const AI_API_KEY_MASK = '••••••••';

	/**
	 * Encrypt incoming AI provider API key before it is written to wp_options.
	 *
	 * Preserves the existing stored value when the submitted form value is
	 * the mask sentinel — that means the merchant didn't touch the field.
	 * Returning the mask itself would round-trip "••••••••" into ciphertext
	 * and silently brick the key on the next save.
	 *
	 * @param  mixed $incoming  Incoming option value from the form.
	 * @param  mixed $existing  Existing stored value.
	 * @return string
	 */
	public function maybe_encrypt_ai_api_key( $incoming, $existing ): string {
		if ( ! is_string( $incoming ) ) {
			$incoming = (string) $incoming;
		}
		if ( '' === $incoming ) {
			return '';
		}
		if ( self::AI_API_KEY_MASK === $incoming ) {
			return is_string( $existing ) ? $existing : '';
		}
		if ( AiKeyCrypto::is_encrypted( $incoming ) ) {
			return $incoming;
		}
		return AiKeyCrypto::encrypt( $incoming );
	}

	/**
	 * Mask the AI API key on the admin Address Normalization settings tab.
	 * Other contexts (REST proxy reads, admin order screens, etc.) see the
	 * raw encrypted value and decrypt via AiKeyCrypto::decrypt().
	 *
	 * @param  mixed $value  Stored option value.
	 * @return mixed
	 */
	public function mask_ai_api_key_for_display( $value ) {
		if ( ! is_string( $value ) || '' === $value ) {
			return $value;
		}
		if ( ! is_admin() ) {
			return $value;
		}
		global $pagenow;
		if ( 'admin.php' !== ( isset( $pagenow ) ? (string) $pagenow : '' ) ) {
			return $value;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only screen-context check.
		$page    = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$tab     = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		$section = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( 'wc-settings' !== $page || 'shipbg' !== $tab || 'address_normalization' !== $section ) {
			return $value;
		}
		return self::AI_API_KEY_MASK;
	}

	/**
	 * Require a connected store before settings output and route retired sections.
	 *
	 * @since 1.0.0
	 */
	public function maybe_redirect_to_wizard(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only screen-context check.
		if ( ! isset( $_GET['page'] ) || 'wc-settings' !== $_GET['page'] ) {
			return;
		}
		if ( ! isset( $_GET['tab'] ) || 'shipbg' !== $_GET['tab'] ) {
			return;
		}
		$section = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( ! Capabilities::current_user_can( 'manage_settings' ) ) {
			return;
		}

		if ( ! $this->auth_service->is_connected() ) {
			wp_safe_redirect( admin_url( 'admin.php?page=' . SetupWizard::MENU_SLUG ) . '#' );
			exit;
		}

		if ( SetupWizard::is_legacy_carriers_section() ) {
			if ( ! Capabilities::current_user_can( 'manage_carriers' ) ) {
				wp_die( esc_html__( 'You do not have permission to access this page.', 'shipbg-for-woocommerce' ) );
			}
			// An empty fragment prevents the browser from carrying over the retired page's screen history.
			wp_safe_redirect( SetupWizard::carriers_url( SetupWizard::requested_carrier() ) . '#' );
			exit;
		}

		if ( '' === $section || 'connection' === $section ) {
			wp_safe_redirect( admin_url( 'admin.php?page=wc-settings&tab=shipbg&section=general' ) . '#' );
			exit;
		}
	}

	/**
	 * Get settings sections.
	 *
	 * @return array<string, string>
	 */
	public function get_sections(): array {
		return array(
			'general'         => __( 'General', 'shipbg-for-woocommerce' ),
			'carriers'        => __( 'Carriers', 'shipbg-for-woocommerce' ),
			'fallback_rates'  => __( 'Fallback Rates', 'shipbg-for-woocommerce' ),
			'pricing_rules'   => __( 'Pricing Rules', 'shipbg-for-woocommerce' ),
			'carrier_routing' => __( 'Carrier Routing', 'shipbg-for-woocommerce' ),
		);
	}

	/**
	 * Get settings for the current section.
	 *
	 * @param  string $current_section  Current section.
	 * @return array<int, array<string, mixed>>
	 */
	public function get_settings( $current_section = '' ): array {
		if ( 'general' === $current_section ) {
			return $this->get_general_settings();
		}

		if ( 'address_normalization' === $current_section ) {
			return $this->get_address_normalization_settings();
		}

		if ( 'fallback_rates' === $current_section ) {
			return $this->get_fallback_rates_settings();
		}

		return $this->get_general_settings();
	}

	/**
	 * Fallback-rate settings fields, one group per carrier.
	 *
	 * When the live rate-calc from the ShipBG backend returns zero
	 * delivery options (carrier down, destination unsupported, API
	 * timeout), the plugin injects a flat rate for every carrier that
	 * has fallback enabled here — so the customer always sees at least
	 * one shipping option instead of losing the order at checkout.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function get_fallback_rates_settings(): array {
		$fields = array(
			array(
				'title' => __( 'Fallback Rates', 'shipbg-for-woocommerce' ),
				'type'  => 'title',
				'id'    => 'shipbg_fallback_rates_title',
				'desc'  => __(
					'If ShipBG gets no live delivery options at all for a checkout, for example while the carriers or ShipBG are unreachable, your customers see these fixed prices instead and can still place the order. Turn on the carriers and delivery types you want and enter a price for each, e.g. 5.50. A delivery type without a price is not shown. The price is charged once per shipment.',
					'shipbg-for-woocommerce'
				),
			),
		);

		foreach ( FallbackRateCarriers::carriers() as $slug => $delivery_types ) {
			$label = FallbackRateCarriers::name( $slug );
			foreach ( $delivery_types as $delivery_type ) {
				$is_pickup = FallbackRateCarriers::PICKUP === $delivery_type;
				$toggle    = array(
					'title'   => $is_pickup ? __( 'Pickup enabled', 'shipbg-for-woocommerce' ) : $label,
					'type'    => 'checkbox',
					'id'      => FallbackRateCarriers::enabled_option( $slug, $delivery_type ),
					'default' => 'no',
				);
				if ( ! $is_pickup ) {
					$toggle['desc'] = sprintf(
						/* translators: %s: carrier name. */
						__( 'Enable %s fallback', 'shipbg-for-woocommerce' ),
						$label
					);
				}
				$fields[] = $toggle;
				$fields[] = array(
					'title'             => $is_pickup ? __( 'Pickup price incl. VAT', 'shipbg-for-woocommerce' ) : __( 'Price incl. VAT', 'shipbg-for-woocommerce' ),
					'type'              => 'text',
					'id'                => FallbackRateCarriers::amount_option( $slug, $delivery_type ),
					'default'           => '',
					'css'               => 'width: 8em;',
					'custom_attributes' => array(
						'inputmode' => 'decimal',
						'pattern'   => '[0-9]+([.,][0-9]{1,2})?',
					),
				);
			}
		}

		$fields[] = array(
			'type' => 'sectionend',
			'id'   => 'shipbg_fallback_rates_end',
		);

		return $fields;
	}

	/**
	 * Get connection settings fields.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function get_connection_settings(): array {
		return apply_filters(
			'shipbg_connection_settings',
			array(
				array(
					'title' => __( 'Your ShipBG', 'shipbg-for-woocommerce' ),
					'type'  => 'title',
					'id'    => 'shipbg_connection_title',
				),
				array(
					'type' => 'shipbg_connection',
					'id'   => 'shipbg_connection_ui',
				),
				array(
					'type' => 'sectionend',
					'id'   => 'shipbg_connection_end',
				),
			)
		);
	}

	/**
	 * Get general settings fields.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function get_general_settings(): array {
		return apply_filters(
			'shipbg_general_settings',
			array_merge(
				$this->get_connection_settings(),
				array(
					array(
						'title' => __( 'Checkout experience', 'shipbg-for-woocommerce' ),
						'type'  => 'title',
						'id'    => 'shipbg_general_title',
					),
					array(
						'type' => 'shipbg_checkout_experience',
						'id'   => 'shipbg_checkout_experience',
					),
					array(
						'title'       => __( 'Standard view: address option label', 'shipbg-for-woocommerce' ),
						'desc'        => __( 'Only used in the Standard view. The name customers see for delivery to an address.', 'shipbg-for-woocommerce' ),
						'id'          => 'shipbg_address_delivery_label',
						'type'        => 'text',
						'default'     => '',
						'placeholder' => __( 'To address', 'shipbg-for-woocommerce' ),
						'desc_tip'    => true,
					),
					array(
						'title'       => __( 'Standard view: pickup option label', 'shipbg-for-woocommerce' ),
						'desc'        => __( 'Only used in the Standard view. The name customers see for delivery to an office or locker.', 'shipbg-for-woocommerce' ),
						'id'          => 'shipbg_pickup_point_label',
						'type'        => 'text',
						'default'     => '',
						'placeholder' => __( 'To pickup point', 'shipbg-for-woocommerce' ),
						'desc_tip'    => true,
					),
				),
				array(
					array(
						'type' => 'sectionend',
						'id'   => 'shipbg_general_end',
					),
					array(
						'title' => __( 'Default package size & weight', 'shipbg-for-woocommerce' ),
						'desc'  => __( 'Used for products that have no weight or dimensions set. These defaults ensure shipping rates can always be calculated.', 'shipbg-for-woocommerce' ),
						'type'  => 'title',
						'id'    => 'shipbg_default_parcel_title',
					),
					array(
						'title'             => sprintf(
							/* translators: %s: weight unit (kg, lbs, etc.) */
							__( 'Default weight (%s)', 'shipbg-for-woocommerce' ),
							get_option( 'woocommerce_weight_unit', 'kg' )
						),
						'desc'              => __( 'Per product.', 'shipbg-for-woocommerce' ),
						'id'                => 'shipbg_default_weight',
						'type'              => 'text',
						'default'           => ParcelCalculator::DEFAULTS['shipbg_default_weight'],
						'custom_attributes' => array(
							'inputmode'    => 'decimal',
							'autocomplete' => 'off',
						),
						'css'               => 'width: 80px;',
						'desc_tip'          => true,
					),
					array(
						'title'             => sprintf(
							/* translators: %s: dimension unit (cm, in, etc.) */
							__( 'Default length (%s)', 'shipbg-for-woocommerce' ),
							get_option( 'woocommerce_dimension_unit', 'cm' )
						),
						'desc'              => __( 'Per product.', 'shipbg-for-woocommerce' ),
						'id'                => 'shipbg_default_length',
						'type'              => 'text',
						'default'           => ParcelCalculator::DEFAULTS['shipbg_default_length'],
						'custom_attributes' => array(
							'inputmode'    => 'decimal',
							'autocomplete' => 'off',
						),
						'css'               => 'width: 80px;',
						'desc_tip'          => true,
					),
					array(
						'title'             => sprintf(
							/* translators: %s: dimension unit (cm, in, etc.) */
							__( 'Default width (%s)', 'shipbg-for-woocommerce' ),
							get_option( 'woocommerce_dimension_unit', 'cm' )
						),
						'desc'              => __( 'Per product.', 'shipbg-for-woocommerce' ),
						'id'                => 'shipbg_default_width',
						'type'              => 'text',
						'default'           => ParcelCalculator::DEFAULTS['shipbg_default_width'],
						'custom_attributes' => array(
							'inputmode'    => 'decimal',
							'autocomplete' => 'off',
						),
						'css'               => 'width: 80px;',
						'desc_tip'          => true,
					),
					array(
						'title'             => sprintf(
							/* translators: %s: dimension unit (cm, in, etc.) */
							__( 'Default height (%s)', 'shipbg-for-woocommerce' ),
							get_option( 'woocommerce_dimension_unit', 'cm' )
						),
						'desc'              => __( 'Per product.', 'shipbg-for-woocommerce' ),
						'id'                => 'shipbg_default_height',
						'type'              => 'text',
						'default'           => ParcelCalculator::DEFAULTS['shipbg_default_height'],
						'custom_attributes' => array(
							'inputmode'    => 'decimal',
							'autocomplete' => 'off',
						),
						'css'               => 'width: 80px;',
						'desc_tip'          => true,
					),
					array(
						'type' => 'sectionend',
						'id'   => 'shipbg_default_parcel_end',
					),
				)
			)
		);
	}

	/**
	 * Dormant map-provider fields, excluded from General until supported.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function get_map_provider_settings(): array {
		return array(
			array(
				'title'   => __( 'Map Provider', 'shipbg-for-woocommerce' ),
				'id'      => 'shipbg_map_provider',
				'type'    => 'select',
				'options' => array(
					'leaflet' => 'Leaflet',
					'google'  => 'Google Maps',
				),
				'default' => 'leaflet',
			),
			array(
				'title' => __( 'Google Maps API Key', 'shipbg-for-woocommerce' ),
				'id'    => 'shipbg_google_maps_api_key',
				'type'  => 'password',
			),
		);
	}

	/**
	 * Get address normalization settings fields.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function get_address_normalization_settings(): array {
		return apply_filters(
			'shipbg_address_normalization_settings',
			array(
				array(
					'title' => __( 'Address Normalization', 'shipbg-for-woocommerce' ),
					'type'  => 'title',
					'desc'  => __( 'Configure AI-powered address normalization. Merchants provide their own API key for the chosen provider. Without a key, addresses are still normalized using rule-based cleanup.', 'shipbg-for-woocommerce' ),
					'id'    => 'shipbg_address_normalization_section',
				),
				array(
					'title'   => __( 'AI Provider', 'shipbg-for-woocommerce' ),
					'id'      => 'shipbg_ai_provider',
					'type'    => 'select',
					'options' => array(
						''           => __( 'None (rule-based only)', 'shipbg-for-woocommerce' ),
						'openai'     => __( 'OpenAI (GPT-4o mini)', 'shipbg-for-woocommerce' ),
						'claude'     => __( 'Claude (Haiku)', 'shipbg-for-woocommerce' ),
						'gemini'     => __( 'Google Gemini (Flash)', 'shipbg-for-woocommerce' ),
						'cloudflare' => __( 'Cloudflare Workers AI', 'shipbg-for-woocommerce' ),
					),
					'default' => '',
					'desc'    => __( 'Select an AI provider for enhanced address normalization. You must provide your own API key.', 'shipbg-for-woocommerce' ),
				),
				array(
					'title'    => __( 'API Key', 'shipbg-for-woocommerce' ),
					'id'       => 'shipbg_ai_api_key',
					'type'     => 'password',
					'default'  => '',
					'desc'     => __( 'Your API key for the selected provider.', 'shipbg-for-woocommerce' ),
					'desc_tip' => true,
				),
				array(
					'title'   => __( 'Model Override', 'shipbg-for-woocommerce' ),
					'id'      => 'shipbg_ai_model',
					'type'    => 'text',
					'default' => '',
					'desc'    => __( 'Optional. Override the default model (e.g., gpt-4o-mini, claude-3-haiku-20240307). Leave blank to use the provider default.', 'shipbg-for-woocommerce' ),
				),
				array(
					'title'   => __( 'Cloudflare Account ID', 'shipbg-for-woocommerce' ),
					'id'      => 'shipbg_ai_account_id',
					'type'    => 'text',
					'default' => '',
					'desc'    => __( 'Required only for Cloudflare Workers AI. Your Cloudflare account ID.', 'shipbg-for-woocommerce' ),
				),
				array(
					'title'   => __( 'Enable at Checkout', 'shipbg-for-woocommerce' ),
					'id'      => 'shipbg_ai_checkout_enabled',
					'type'    => 'checkbox',
					'default' => 'no',
					'desc'    => __( 'Show "Did you mean?" address suggestions at checkout.', 'shipbg-for-woocommerce' ),
				),
				array(
					'type' => 'sectionend',
					'id'   => 'shipbg_address_normalization_section',
				),
			)
		);
	}

	/**
	 * Prepare connection-panel variables.
	 *
	 * Kept for backwards compatibility. Real work lives in ConnectionPanelData
	 * so the wizard page can call it without dragging in \WC_Settings_Page.
	 *
	 * @return array<string, mixed>
	 */
	public static function prepare_connection_data(): array {
		return \ShipBG\WooCommerce\Services\ConnectionPanelData::prepare();
	}

	/**
	 * Render the connection status panel with Connect / Disconnect controls.
	 *
	 * @param  array<string, mixed> $value  Field value from settings array.
	 */
	public function render_connection_field( $value ): void {
		$data = self::prepare_connection_data();
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract
		extract( $data, EXTR_SKIP );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$show_rerun_cta         = ! isset( $_GET['page'] ) || 'shipbg-setup-wizard' !== $_GET['page'];
		$show_api_rollout_badge = true;
		$plugin_dir             = defined( 'SHIPBG_PLUGIN_DIR' ) ? SHIPBG_PLUGIN_DIR : dirname( __DIR__, 2 ) . '/';
		echo '<tr class="shipbg-account-field"><td colspan="2">';
		require $plugin_dir . 'templates/admin/partials/connection-panel.php';
		echo '</td></tr>';
	}

	/**
	 * Render the shared checkout appearance controls in the General settings form.
	 *
	 * @return void
	 */
	public function render_checkout_experience(): void {
		echo '<tr class="shipbg-checkout-field"><td colspan="2" data-shipbg-checkout-auto>';
		CheckoutExperience::render( 'settings' );
		echo '</td></tr>';
	}

	/**
	 * Enqueue admin scripts and styles on the ShipBG settings page.
	 *
	 * @param  string $hook_suffix  Current admin page hook suffix.
	 */
	public function enqueue_scripts( string $hook_suffix ): void {
		if ( 'woocommerce_page_wc-settings' !== $hook_suffix ) {
			return;
		}

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tab = isset( $_GET['tab'] ) ? sanitize_text_field( wp_unslash( $_GET['tab'] ) ) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$section = isset( $_GET['section'] ) ? sanitize_text_field( wp_unslash( $_GET['section'] ) ) : '';

		if ( 'shipbg' !== $tab ) {
			return;
		}

		$plugin_url = defined( 'SHIPBG_PLUGIN_URL' ) ? SHIPBG_PLUGIN_URL : plugin_dir_url( dirname( __DIR__ ) );
		$version    = defined( 'SHIPBG_VERSION' ) ? SHIPBG_VERSION : '1.0.0';

		wp_enqueue_style( 'woocommerce_admin_styles' );
		wp_enqueue_style(
			'shipbg-admin-settings',
			$plugin_url . 'assets/css/admin/admin.css',
			array( 'woocommerce_admin_styles' ),
			$version . '-' . filemtime( SHIPBG_PLUGIN_DIR . 'assets/css/admin/admin.css' )
		);

		// Sections that manage their own save via REST API — hide the WooCommerce "Save changes" button.
		$api_managed_sections = array( 'pricing_rules', 'carrier_routing' );
		if ( in_array( $section, $api_managed_sections, true ) ) {
			wp_add_inline_style( 'shipbg-admin-settings', '.woocommerce-save-button { display: none !important; }' );
		}

		if ( 'general' === $section ) {
			CheckoutExperience::enqueue_assets();
		}

		if ( 'fallback_rates' === $section ) {
			wp_add_inline_style(
				'shipbg-admin-settings',
				'.shipbg-fallback-card{max-width:760px;margin:0 0 16px;border:1px solid #dcdcde;border-radius:6px;background:#fff;}'
				. '.shipbg-fallback-card__head{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:10px 16px;background:#f6f7f7;border-bottom:1px solid #dcdcde;border-radius:6px 6px 0 0;}'
				. '.shipbg-fallback-card__name{font-size:14px;}'
				. '.shipbg-fallback-card__currency{display:flex;align-items:center;gap:6px;font-size:12px;color:#50575e;}'
				. '.shipbg-fallback-card__currency select{width:6em;}'
				. '.shipbg-fallback-row{display:flex;align-items:center;gap:16px;padding:10px 16px;}'
				. '.shipbg-fallback-row+.shipbg-fallback-row{border-top:1px solid #f0f0f1;}'
				. '.shipbg-fallback-row__label{flex:0 0 240px;display:flex;align-items:flex-start;gap:8px;cursor:pointer;margin:0;}'
				. '.shipbg-fallback-row__text{display:flex;flex-direction:column;line-height:1.3;}'
				. '.shipbg-fallback-row__sub{color:#787c82;font-size:12px;}'
				. '.shipbg-fallback-row__price{display:flex;align-items:center;gap:6px;color:#50575e;font-size:13px;}'
				. '.shipbg-fallback-price{width:7em;}'
				. '.shipbg-fallback-price:disabled{background:#f0f0f1;color:#a7aaad;}'
			);
			wp_add_inline_script(
				'jquery',
				"jQuery(function($) {
					function shipbgSyncFallbackRow(cb) {
						var \$cb = $(cb);
						\$cb.closest('.shipbg-fallback-row').find('.shipbg-fallback-price').prop('disabled', ! \$cb.prop('checked'));
					}
					$('.shipbg-fallback-toggle').each(function() { shipbgSyncFallbackRow(this); })
						.on('change', function() { shipbgSyncFallbackRow(this); });
				});"
			);
		}

		if ( 'general' !== $section ) {
			return;
		}

		wp_enqueue_script(
			'shipbg-admin-settings',
			$plugin_url . 'assets/js/admin/settings.js',
			array( 'jquery', 'wc-enhanced-select', 'shipbg-rest-client' ),
			$version . '-' . filemtime( SHIPBG_PLUGIN_DIR . 'assets/js/admin/settings.js' ),
			true
		);

		wp_enqueue_script(
			'shipbg-rest-client',
			$plugin_url . 'assets/js/utils/rest-client.js',
			array( 'jquery' ),
			$version,
			true
		);
		wp_localize_script(
			'shipbg-rest-client',
			'shipbg_rest',
			\ShipBG\WooCommerce\API\Client::rest_script_data()
		);

		wp_localize_script(
			'shipbg-admin-settings',
			'shipbgSettings',
			array(
				'restUrl'         => esc_url_raw( rest_url( 'shipbg/v1/' ) ),
				'nonce'           => wp_create_nonce( 'wp_rest' ),
				'isConnected'     => $this->auth_service->is_connected(),
				'connectStartUrl' => esc_url_raw( rest_url( 'shipbg/v1/connect/start' ) ),
				'i18n'            => array(
					'connecting'    => __( 'Connecting…', 'shipbg-for-woocommerce' ),
					'disconnecting' => __( 'Disconnecting…', 'shipbg-for-woocommerce' ),
					'connected'     => __( 'Connected', 'shipbg-for-woocommerce' ),
					'disconnected'  => __( 'Not connected', 'shipbg-for-woocommerce' ),
					'error'         => __( 'An error occurred. Please try again.', 'shipbg-for-woocommerce' ),
					'emailRequired' => __( 'Email is required.', 'shipbg-for-woocommerce' ),
					'passRequired'  => __( 'Password is required.', 'shipbg-for-woocommerce' ),
					'openingPopup'  => __( 'Opening authorization window…', 'shipbg-for-woocommerce' ),
					// translators: %s is the authorization URL.
					'popupBlocked'  => __( 'Popup blocked. <a href="%s" target="_blank">Click here</a> to open manually.', 'shipbg-for-woocommerce' ),
					'cancelled'     => __( 'Connection cancelled.', 'shipbg-for-woocommerce' ),
				),
			)
		);
	}

	/**
	 * Output settings page.
	 */
	public function output(): void {
		global $current_section;

		if ( 'address_normalization' === $current_section ) {
			$GLOBALS['hide_save_button'] = true;

			// Custom banner, NOT a WP `.notice` — WooCommerce's admin notice
			// handling moves/hides `.notice` elements echoed inside the settings
			// form (they render display:none in place), so a coming-soon notice
			// using that class silently disappears. A plain styled div always shows.
			echo '<div class="shipbg-coming-soon-banner" style="margin: 12px 0; padding: 10px 14px; border-left: 4px solid #dba617; background: #fcf9e8; max-width: 760px;"><strong>';
			echo esc_html__( 'Coming soon', 'shipbg-for-woocommerce' );
			echo '</strong> — ';
			echo esc_html__( 'Address Normalization is temporarily disabled in this plugin version and will return in a future release.', 'shipbg-for-woocommerce' );
			echo '</div>';

			echo '<fieldset disabled="disabled" style="opacity: 0.55; border: 0; padding: 0; margin: 0;">';
			parent::output();
			echo '</fieldset>';

			return;
		}

		if ( 'pricing_rules' === $current_section ) {
			$auth   = new AuthService();
			$token  = $auth->get_token();
			$client = null;

			if ( empty( $token ) ) {
				$this->render_setup_required_placeholder(
					__( 'Pricing rules are available after setup', 'shipbg-for-woocommerce' ),
					__( 'Complete the setup wizard to connect ShipBG before creating pricing rules. Your carrier-specific pricing controls will load here once the store is connected.', 'shipbg-for-woocommerce' )
				);

				return;
			}

			$api_url = (string) \ShipBG\WooCommerce\Core\Plugin::get_api_url();
			$client  = new Client( $api_url, $token );

			$pricing_rules_page = new PricingRulesPage( $client );
			$pricing_rules_page->render_page();

			return;
		}

		if ( 'carrier_routing' === $current_section ) {
			$auth   = new AuthService();
			$token  = $auth->get_token();
			$client = null;

			if ( empty( $token ) ) {
				$this->render_setup_required_placeholder(
					__( 'Carrier routing is available after setup', 'shipbg-for-woocommerce' ),
					__( 'Complete the setup wizard to connect ShipBG before configuring carrier routing. Routing controls will load here once at least one carrier can be managed.', 'shipbg-for-woocommerce' )
				);

				return;
			}

			$api_url = (string) \ShipBG\WooCommerce\Core\Plugin::get_api_url();
			$client  = new Client( $api_url, $token );

			$carrier_routing_page = new CarrierRoutingPage( $client );
			$carrier_routing_page->render_page();

			return;
		}

		if ( 'fallback_rates' === $current_section ) {
			$this->render_fallback_rates();

			return;
		}

		echo '<div class="shipbg-general-settings">';
		parent::output();
		echo '</div>';
	}

	/**
	 * Render a connected-account prerequisite placeholder for API-managed tabs.
	 *
	 * @param string $title       Placeholder title.
	 * @param string $description Placeholder body text.
	 */
	private function render_setup_required_placeholder( string $title, string $description ): void {
		echo '<div class="shipbg-setup-required">';
		echo '<h2>' . esc_html( $title ) . '</h2>';
		echo '<p>' . esc_html( $description ) . '</p>';
		echo '<a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=' . SetupWizard::MENU_SLUG ) ) . '">';
		echo esc_html__( 'Continue setup wizard', 'shipbg-for-woocommerce' );
		echo '</a>';
		echo '</div>';
	}

	/**
	 * Render the Fallback Rates section as a single compact, WordPress-native
	 * table — one row per carrier (Carrier | Enabled | Price | Currency) —
	 * instead of WooCommerce's default one-field-per-row layout, which sprawled
	 * each carrier across three full-width rows.
	 *
	 * Inputs are named after the same option ids declared in
	 * get_fallback_rates_settings(), so the standard WooCommerce save path
	 * (parent::save() → save_fields()) persists them unchanged.
	 */
	private function render_fallback_rates(): void {
		$carriers = FallbackRateCarriers::carriers();

		$shop_currency = (string) get_woocommerce_currency();

		$amount_labels = array();
		foreach ( $carriers as $slug => $delivery_types ) {
			foreach ( $delivery_types as $delivery_type ) {
				$amount_labels[ FallbackRateCarriers::amount_option( $slug, $delivery_type ) ] = sprintf(
					/* translators: 1: carrier name, 2: delivery type, e.g. "To address". */
					__( '%1$s — %2$s', 'shipbg-for-woocommerce' ),
					FallbackRateCarriers::name( $slug ),
					FallbackRateCarriers::PICKUP === $delivery_type ? __( 'To pickup point', 'shipbg-for-woocommerce' ) : __( 'To address', 'shipbg-for-woocommerce' )
				);
			}
		}

		// A saved price that no longer parses is skipped at checkout, which
		// silently removes that carrier's outage safety net: say so here.
		$unparsable = FallbackRateAmountSanitizer::find_unparsable_saved_amounts( array_keys( $amount_labels ) );
		if ( array() !== $unparsable ) {
			// Plain styled div, NOT a WP `.notice` (see the coming-soon banner note in output()).
			echo '<div class="shipbg-fallback-invalid-amount" role="alert" style="margin: 0 0 12px; padding: 10px 16px; border-left: 4px solid #d63638; background: #fcf0f1;"><p style="margin: 0;">';
			echo esc_html(
				sprintf(
					/* translators: %s: comma-separated carrier and delivery type of the invalid fallback prices, e.g. "Speedy — To address". */
					__( 'These fallback prices are not valid amounts, so customers do not see them: %s. Enter a price such as 5.50.', 'shipbg-for-woocommerce' ),
					implode( ', ', array_intersect_key( $amount_labels, array_flip( $unparsable ) ) )
				)
			);
			echo '</p></div>';
		}

		echo '<h2>' . esc_html__( 'Fallback Rates', 'shipbg-for-woocommerce' ) . '</h2>';
		echo '<p class="description" style="max-width: 780px;">';
		echo esc_html__(
			'If ShipBG gets no live delivery options at all for a checkout, for example while the carriers or ShipBG are unreachable, your customers see these fixed prices instead and can still place the order. Turn on the carriers and delivery types you want and enter a price for each, e.g. 5.50. A delivery type without a price is not shown. The price is charged once per shipment.',
			'shipbg-for-woocommerce'
		);
		echo ' ';
		echo esc_html(
			sprintf(
				/* translators: %s: store currency code, e.g. BGN. */
				__( 'Prices are in your store currency (%s).', 'shipbg-for-woocommerce' ),
				$shop_currency
			)
		);
		echo ' ' . esc_html__( 'Prices include VAT; it is not added on top at checkout.', 'shipbg-for-woocommerce' );
		echo '</p>';

		foreach ( $carriers as $slug => $delivery_types ) {
			$label           = FallbackRateCarriers::name( $slug );
			$legacy_currency = (string) get_option( 'shipbg_fallback_' . $slug . '_currency', '' );

			echo '<div class="shipbg-fallback-card" data-carrier="' . esc_attr( $slug ) . '">';

			// Card header: carrier name + the currency that applies to BOTH prices below.
			echo '<div class="shipbg-fallback-card__head">';
			echo '<strong class="shipbg-fallback-card__name">' . esc_html( $label ) . '</strong>';
			echo '<span class="shipbg-fallback-card__currency">';
			echo esc_html(
				sprintf(
					/* translators: %s: store currency code, e.g. BGN. */
					__( 'Currency: %s (store currency)', 'shipbg-for-woocommerce' ),
					$shop_currency
				)
			);
			echo '</span>';
			echo '</div>';

			// Legacy per-carrier currency (no longer selectable or used): warn when
			// it differs from the store currency so the merchant re-checks the amount.
			if ( '' !== $legacy_currency && $legacy_currency !== $shop_currency ) {
				// Plain styled div, NOT a WP `.notice` (see the coming-soon banner note in output()).
				echo '<div class="shipbg-fallback-legacy-currency" role="alert" style="margin: 0; padding: 10px 16px; border-left: 4px solid #dba617; background: #fcf9e8;"><p style="margin: 0;">';
				echo esc_html(
					sprintf(
						/* translators: 1: carrier name, 2: legacy currency code, 3: store currency code. */
						__( 'The fallback price for %1$s was saved in %2$s and is now charged in the store currency %3$s. Check the amount.', 'shipbg-for-woocommerce' ),
						$label,
						$legacy_currency,
						$shop_currency
					)
				);
				echo '</p></div>';
			}

			// One clearly-labelled row per delivery type the carrier offers, so the
			// merchant knows which price is door delivery and which is pickup. Each
			// row has its own toggle; the price input greys out when its toggle is
			// off (see enqueue_scripts).
			foreach ( $delivery_types as $delivery_type ) {
				$enabled_id = FallbackRateCarriers::enabled_option( $slug, $delivery_type );
				$amount_id  = FallbackRateCarriers::amount_option( $slug, $delivery_type );
				$is_pickup  = FallbackRateCarriers::PICKUP === $delivery_type;
				$enabled    = 'yes' === get_option( $enabled_id, 'no' );
				$this->render_fallback_row(
					$enabled_id,
					$amount_id,
					$enabled,
					(string) get_option( $amount_id, '' ),
					$is_pickup ? __( 'To pickup point', 'shipbg-for-woocommerce' ) : __( 'To address', 'shipbg-for-woocommerce' ),
					$is_pickup ? __( 'Office or locker', 'shipbg-for-woocommerce' ) : __( 'Door-to-door delivery', 'shipbg-for-woocommerce' )
				);
			}

			echo '</div>';
		}
	}

	/**
	 * Render one delivery-type row inside a fallback-rate card.
	 *
	 * @param string $enabled_id Option id for the row's enable checkbox.
	 * @param string $amount_id  Option id for the row's price input.
	 * @param bool   $enabled    Whether this delivery type's fallback is enabled.
	 * @param string $amount     Saved price (major units) for this delivery type.
	 * @param string $title      Row title (e.g. "To address").
	 * @param string $subtitle   Row subtitle (e.g. "Door-to-door delivery").
	 */
	private function render_fallback_row( string $enabled_id, string $amount_id, bool $enabled, string $amount, string $title, string $subtitle ): void {
		echo '<div class="shipbg-fallback-row">';

		echo '<label class="shipbg-fallback-row__label">';
		echo '<input type="checkbox" class="shipbg-fallback-toggle" name="' . esc_attr( $enabled_id ) . '" value="1"' . checked( $enabled, true, false ) . ' /> ';
		echo '<span class="shipbg-fallback-row__text">';
		echo '<strong>' . esc_html( $title ) . '</strong>';
		echo '<span class="shipbg-fallback-row__sub">' . esc_html( $subtitle ) . '</span>';
		echo '</span>';
		echo '</label>';

		echo '<label class="shipbg-fallback-row__price">';
		echo esc_html__( 'Price incl. VAT', 'shipbg-for-woocommerce' ) . ' ';
		echo '<span class="screen-reader-text">' . esc_html( $title ) . '</span>';
		echo '<input type="text" class="shipbg-fallback-price" name="' . esc_attr( $amount_id ) . '" value="' . esc_attr( Money::to_merchant_display( $amount ) ) . '" ';
		echo 'inputmode="decimal" pattern="[0-9]+([.,][0-9]{1,2})?" placeholder="0.00"' . disabled( $enabled, false, false ) . ' />';
		echo '</label>';

		echo '</div>';
	}

	/**
	 * Save settings.
	 */
	public function save(): void {
		global $current_section;

		// Carriers, Pricing Rules, and Carrier Routing handle their own saving via REST API.
		if ( 'carriers' === $current_section || 'pricing_rules' === $current_section || 'carrier_routing' === $current_section ) {
			return;
		}

		parent::save();

		do_action( 'shipbg_settings_saved', $current_section );
	}
}
