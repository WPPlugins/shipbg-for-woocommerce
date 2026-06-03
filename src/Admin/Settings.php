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


use ShipBG\WooCommerce\API\Client;
use ShipBG\WooCommerce\Admin\PricingRulesPage;
use ShipBG\WooCommerce\Admin\CarrierRoutingPage;
use ShipBG\WooCommerce\Services\AiKeyCrypto;
use ShipBG\WooCommerce\Services\AuthService;
use ShipBG\WooCommerce\Services\CarrierService;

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
	 * Send disconnected merchants to the Setup Wizard when they land on the
	 * ShipBG Connection screen.
	 *
	 * Fires on `admin_init`, before any settings-page output, so the redirect
	 * is safe. Only the empty section (the Connection landing) jumps to the
	 * wizard — other sections handle their own gating when disconnected.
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

		if ( '' !== $section ) {
			return;
		}

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		if ( $this->auth_service->is_connected() ) {
			return;
		}

		wp_safe_redirect( admin_url( 'admin.php?page=' . SetupWizard::MENU_SLUG ) );
		exit;
	}

	/**
	 * Get settings sections.
	 *
	 * @return array<string, string>
	 */
	public function get_sections(): array {
		return array(
			''                      => __( 'Connection', 'shipbg-for-woocommerce' ),
			'general'               => __( 'General', 'shipbg-for-woocommerce' ),
			'sender'                => __( 'Sender Address', 'shipbg-for-woocommerce' ),
			'carriers'              => __( 'Carriers', 'shipbg-for-woocommerce' ),
			'fallback_rates'        => __( 'Fallback Rates', 'shipbg-for-woocommerce' ),
			'pricing_rules'         => __( 'Pricing Rules', 'shipbg-for-woocommerce' ),
			'carrier_routing'       => __( 'Carrier Routing', 'shipbg-for-woocommerce' ),
			'address_normalization' => __( 'Address Normalization', 'shipbg-for-woocommerce' ),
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

		if ( 'sender' === $current_section ) {
			return $this->get_sender_settings();
		}

		if ( 'address_normalization' === $current_section ) {
			return $this->get_address_normalization_settings();
		}

		if ( 'fallback_rates' === $current_section ) {
			return $this->get_fallback_rates_settings();
		}

		// Default: Connection section.
		return $this->get_connection_settings();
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
		$carriers = array(
			'speedy'  => __( 'Speedy', 'shipbg-for-woocommerce' ),
			'econt'   => __( 'Econt', 'shipbg-for-woocommerce' ),
			'sameday' => __( 'Sameday', 'shipbg-for-woocommerce' ),
			'boxnow'  => __( 'BoxNow', 'shipbg-for-woocommerce' ),
			'bgpost'  => __( 'Bulgarian Posts', 'shipbg-for-woocommerce' ),
			'a1post'  => __( 'A1 Post', 'shipbg-for-woocommerce' ),
			'postone' => __( 'PostOne', 'shipbg-for-woocommerce' ),
		);

		$currency_options = array(
			'EUR' => 'EUR',
			'BGN' => 'BGN',
			'GBP' => 'GBP',
			'USD' => 'USD',
			'RON' => 'RON',
		);

		$fields = array(
			array(
				'title' => __( 'Fallback Rates', 'shipbg-for-woocommerce' ),
				'type'  => 'title',
				'id'    => 'shipbg_fallback_rates_title',
				'desc'  => __(
					'Guaranteed rate to offer when the live rate calculation fails for all carriers. When any fallback below is enabled AND the backend returns no rates, the plugin registers a flat shipping option per enabled carrier so the customer can still complete checkout. Prices are per-package, entered in major currency units (e.g. 5.50).',
					'shipbg-for-woocommerce'
				),
			),
		);

		foreach ( $carriers as $slug => $label ) {
			$fields[] = array(
				'title'   => $label,
				'type'    => 'checkbox',
				'id'      => 'shipbg_fallback_' . $slug . '_enabled',
				'default' => 'no',
				'desc'    => sprintf(
					/* translators: %s: carrier name. */
					__( 'Enable %s fallback', 'shipbg-for-woocommerce' ),
					$label
				),
			);
			$fields[] = array(
				'title'             => __( 'Price', 'shipbg-for-woocommerce' ),
				'type'              => 'text',
				'id'                => 'shipbg_fallback_' . $slug . '_amount',
				'default'           => '',
				'css'               => 'width: 8em;',
				'custom_attributes' => array(
					'inputmode' => 'decimal',
					'pattern'   => '[0-9]+([.][0-9]+)?',
				),
			);
			$fields[] = array(
				'title'   => __( 'Currency', 'shipbg-for-woocommerce' ),
				'type'    => 'select',
				'id'      => 'shipbg_fallback_' . $slug . '_currency',
				'default' => 'EUR',
				'options' => $currency_options,
				'css'     => 'width: 6em;',
			);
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
					'title' => __( 'ShipBG API Connection', 'shipbg-for-woocommerce' ),
					'desc'  => __( 'Connect your WooCommerce store to the ShipBG shipping platform.', 'shipbg-for-woocommerce' ),
					'type'  => 'title',
					'id'    => 'shipbg_connection_title',
				),
				array(
					'type' => 'shipbg_connection',
					'id'   => 'shipbg_connection_ui',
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
			array(
				array(
					'title' => __( 'General Settings', 'shipbg-for-woocommerce' ),
					'type'  => 'title',
					'id'    => 'shipbg_general_title',
				),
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
					'type'  => 'text',
				),
				array(
					'title'    => __( 'Address delivery label', 'shipbg-for-woocommerce' ),
					'desc'     => __( 'Shipping method name shown at checkout for door-to-door delivery.', 'shipbg-for-woocommerce' ),
					'id'       => 'shipbg_address_delivery_label',
					'type'     => 'text',
					'default'  => __( 'To address', 'shipbg-for-woocommerce' ),
					'desc_tip' => true,
				),
				array(
					'title'    => __( 'Pickup point label', 'shipbg-for-woocommerce' ),
					'desc'     => __( 'Shipping method name shown at checkout for pickup point delivery.', 'shipbg-for-woocommerce' ),
					'id'       => 'shipbg_pickup_point_label',
					'type'     => 'text',
					'default'  => __( 'To pickup point', 'shipbg-for-woocommerce' ),
					'desc_tip' => true,
				),
				array(
					'title'    => __( 'Pickup point countries', 'shipbg-for-woocommerce' ),
					'desc'     => __( 'The "To pickup point" shipping option will only appear when the customer selects one of these countries at checkout.', 'shipbg-for-woocommerce' ),
					'id'       => 'shipbg_pickup_point_countries',
					'type'     => 'multiselect',
					'class'    => 'wc-enhanced-select',
					'options'  => $this->get_country_options(),
					'default'  => array( 'BG' ),
					'css'      => 'min-width:350px;',
					'desc_tip' => true,
				),
				array(
					'type' => 'sectionend',
					'id'   => 'shipbg_general_end',
				),
				array(
					'title' => __( 'Default Parcel Settings', 'shipbg-for-woocommerce' ),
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
					'type'              => 'number',
					'default'           => '1',
					'custom_attributes' => array(
						'min'  => '0.01',
						'step' => '0.01',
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
					'type'              => 'number',
					'default'           => '20',
					'custom_attributes' => array(
						'min'  => '1',
						'step' => '1',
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
					'type'              => 'number',
					'default'           => '15',
					'custom_attributes' => array(
						'min'  => '1',
						'step' => '1',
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
					'type'              => 'number',
					'default'           => '10',
					'custom_attributes' => array(
						'min'  => '1',
						'step' => '1',
					),
					'css'               => 'width: 80px;',
					'desc_tip'          => true,
				),
				array(
					'type' => 'sectionend',
					'id'   => 'shipbg_default_parcel_end',
				),
			)
		);
	}

	/**
	 * Get sender address settings fields.
	 *
	 * Uses the same option keys that SenderSettings reads via get_option().
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function get_sender_settings(): array {
		return apply_filters(
			'shipbg_sender_settings',
			array(
				array(
					'title' => __( 'Sender Address', 'shipbg-for-woocommerce' ),
					'desc'  => __( 'This address will appear as the sender on all shipments created through ShipBG.', 'shipbg-for-woocommerce' ),
					'type'  => 'title',
					'id'    => 'shipbg_sender_title',
				),
				array(
					'title' => __( 'Name', 'shipbg-for-woocommerce' ),
					'id'    => 'sender_name',
					'type'  => 'text',
				),
				array(
					'title' => __( 'Company', 'shipbg-for-woocommerce' ),
					'id'    => 'sender_company',
					'type'  => 'text',
				),
				array(
					'title' => __( 'Phone', 'shipbg-for-woocommerce' ),
					'id'    => 'sender_phone',
					'type'  => 'text',
				),
				array(
					'title' => __( 'Email', 'shipbg-for-woocommerce' ),
					'id'    => 'sender_email',
					'type'  => 'email',
				),
				array(
					'title' => __( 'Country Code', 'shipbg-for-woocommerce' ),
					'id'    => 'sender_country_code',
					'type'  => 'text',
					'desc'  => __( 'ISO 3166-1 alpha-2 code, e.g. BG', 'shipbg-for-woocommerce' ),
				),
				array(
					'title' => __( 'City', 'shipbg-for-woocommerce' ),
					'id'    => 'sender_city',
					'type'  => 'text',
				),
				array(
					'title' => __( 'Postal Code', 'shipbg-for-woocommerce' ),
					'id'    => 'sender_postal_code',
					'type'  => 'text',
				),
				array(
					'title' => __( 'Street', 'shipbg-for-woocommerce' ),
					'id'    => 'sender_street',
					'type'  => 'text',
				),
				array(
					'title' => __( 'Street Number', 'shipbg-for-woocommerce' ),
					'id'    => 'sender_street_number',
					'type'  => 'text',
				),
				array(
					'title' => __( 'Apartment', 'shipbg-for-woocommerce' ),
					'id'    => 'sender_apartment',
					'type'  => 'text',
				),
				array(
					'title' => __( 'Floor', 'shipbg-for-woocommerce' ),
					'id'    => 'sender_floor',
					'type'  => 'text',
				),
				array(
					'title' => __( 'Entrance', 'shipbg-for-woocommerce' ),
					'id'    => 'sender_entrance',
					'type'  => 'text',
				),
				array(
					'title' => __( 'Block', 'shipbg-for-woocommerce' ),
					'id'    => 'sender_block',
					'type'  => 'text',
				),
				array(
					'title' => __( 'Note', 'shipbg-for-woocommerce' ),
					'id'    => 'sender_note',
					'type'  => 'text',
				),
				array(
					'type' => 'sectionend',
					'id'   => 'shipbg_sender_end',
				),
			)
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
	 * Render the connection status panel with Connect / Disconnect controls.
	 *
	 * @param  array<string, mixed> $value  Field value from settings array.
	 */
	public function render_connection_field( $value ): void {
		$is_connected = $this->auth_service->is_connected();
		$account_info = $this->auth_service->get_account_info();
		$status_class = $is_connected ? 'shipbg-status--connected' : 'shipbg-status--disconnected';
		$status_label = $is_connected
			? __( 'Connected', 'shipbg-for-woocommerce' )
			: __( 'Not connected', 'shipbg-for-woocommerce' );
		$account_data = null;

		if ( $is_connected ) {
			$api_url = \ShipBG\WooCommerce\Core\Plugin::get_api_url();
			$token   = $this->auth_service->get_token();

			if ( $api_url && $token ) {
				$client = new \ShipBG\WooCommerce\API\Client( $api_url, $token );

				try {
					$response     = $client->get( '/account' );
					$account_data = is_array( $response ) ? $response : null;
				} catch ( \Exception $e ) {
					$account_data = null;
				}
			}
		}

		$account_email        = isset( $account_info['email'] ) ? (string) $account_info['email'] : '';
		$domain_value         = isset( $account_info['domain'] ) ? (string) $account_info['domain'] : '';
		$plan_slug            = '';
		$plan_label           = '—';
		$usage_text           = '—';
		$usage_percent        = 0;
		$usage_class          = '';
		$show_usage           = false;
		$manage_url           = '';
		$show_upgrade_notice  = false;
		$upgrade_notice_level = '';
		$upgrade_notice_text  = '';

		if ( is_array( $account_data ) ) {
			$user_block         = isset( $account_data['user'] ) && is_array( $account_data['user'] ) ? $account_data['user'] : array();
			$domain_block       = isset( $account_data['domain'] ) && is_array( $account_data['domain'] ) ? $account_data['domain'] : array();
			$subscription_block = isset( $account_data['subscription'] ) && is_array( $account_data['subscription'] ) ? $account_data['subscription'] : array();
			$usage_block        = isset( $account_data['usage'] ) && is_array( $account_data['usage'] ) ? $account_data['usage'] : array();

			$account_email      = isset( $user_block['email'] ) ? (string) $user_block['email'] : $account_email;
			$domain_value       = isset( $domain_block['name'] ) ? (string) $domain_block['name'] : $domain_value;
			$plan_slug          = isset( $domain_block['tier'] ) ? strtolower( (string) $domain_block['tier'] ) : '';
			$monthly_shipments  = isset( $usage_block['monthly_shipments'] ) ? (int) $usage_block['monthly_shipments'] : 0;
			$shipment_limit_raw = isset( $usage_block['shipment_limit'] ) ? (int) $usage_block['shipment_limit'] : 0;
			$manage_url         = isset( $subscription_block['manage_url'] ) ? (string) $subscription_block['manage_url'] : '';

			if ( '' !== $plan_slug ) {
				$plan_label = ucfirst( $plan_slug );
			}

			if ( 'free' === $plan_slug && $shipment_limit_raw > 0 ) {
				$show_usage    = true;
				$ratio         = ( $monthly_shipments / $shipment_limit_raw ) * 100;
				$usage_percent = (int) min( 100, max( 0, round( $ratio ) ) );
				$usage_text    = sprintf(
					/* translators: %1$d: used shipments, %2$d: monthly limit */
					__( '%1$d / %2$d', 'shipbg-for-woocommerce' ),
					$monthly_shipments,
					$shipment_limit_raw
				);

				if ( $monthly_shipments >= $shipment_limit_raw ) {
					$usage_class = ' shipbg-usage__fill--critical';
				} elseif ( $monthly_shipments >= ( $shipment_limit_raw * 0.8 ) ) {
					$usage_class = ' shipbg-usage__fill--warning';
				}
			}

			if ( 'free' === $plan_slug && $shipment_limit_raw > 0 ) {
				if ( $monthly_shipments >= $shipment_limit_raw ) {
					$show_upgrade_notice  = true;
					$upgrade_notice_level = 'critical';
					$upgrade_notice_text  = sprintf(
						/* translators: %d: monthly shipment limit number */
						__( "You\u{2019}ve used all %d shipments included in your plan this month. Consider upgrading for unlimited shipments and all carriers.", 'shipbg-for-woocommerce' ),
						$shipment_limit_raw
					);
				} elseif ( $monthly_shipments >= ( $shipment_limit_raw * 0.8 ) ) {
					$show_upgrade_notice  = true;
					$upgrade_notice_level = 'warning';
					$remaining            = $shipment_limit_raw - $monthly_shipments;
					$upgrade_notice_text  = sprintf(
						/* translators: %1$d: remaining shipments, %2$d: total limit */
						__( '%1$d of %2$d shipments remaining this month on your current plan. Growth plan includes unlimited shipments.', 'shipbg-for-woocommerce' ),
						$remaining,
						$shipment_limit_raw
					);
				}
			}

			if ( 'pro' === $plan_slug ) {
				$usage_text = sprintf(
					/* translators: %1$d: shipment count, %2$s: 'this month' label, %3$s: plan name */
					__( '%1$d %2$s (%3$s)', 'shipbg-for-woocommerce' ),
					$monthly_shipments,
					__( 'this month', 'shipbg-for-woocommerce' ),
					__( 'Unlimited', 'shipbg-for-woocommerce' )
				);
			}
		}
		?>
		<div id="shipbg-connection" class="shipbg-connection-panel <?php echo esc_attr( $status_class ); ?>">
			<h3 class="shipbg-connection-panel__title">
				<?php esc_html_e( 'Connection Status', 'shipbg-for-woocommerce' ); ?>
			</h3>

			<div class="shipbg-connection-panel__status">
				<span class="shipbg-status-indicator"></span>
				<strong id="shipbg-status-text"><?php echo esc_html( $status_label ); ?></strong>
			</div>

			<?php if ( $is_connected ) { ?>
				<div class="shipbg-account-details">
					<div class="shipbg-account-row">
						<span class="shipbg-account-label"><?php esc_html_e( 'Account', 'shipbg-for-woocommerce' ); ?></span>
						<span class="shipbg-account-value"><?php echo '' !== $account_email ? esc_html( $account_email ) : '&mdash;'; ?></span>
					</div>
					<div class="shipbg-account-row">
						<span class="shipbg-account-label"><?php esc_html_e( 'Domain', 'shipbg-for-woocommerce' ); ?></span>
						<span class="shipbg-account-value">
						<?php
						if ( '' !== $domain_value ) {
							?>
							<code><?php echo esc_html( $domain_value ); ?></code>
							<?php
						} else {
							?>
							&mdash;<?php } ?></span>
					</div>
					<div class="shipbg-account-row">
						<span class="shipbg-account-label"><?php esc_html_e( 'Plan', 'shipbg-for-woocommerce' ); ?></span>
						<span class="shipbg-account-value">
							<?php if ( '' !== $plan_slug ) { ?>
								<span class="shipbg-plan-badge shipbg-plan-badge--<?php echo esc_attr( $plan_slug ); ?>"><?php echo esc_html( $plan_label ); ?></span>
							<?php } else { ?>
								&mdash;
							<?php } ?>
						</span>
					</div>
					<div class="shipbg-account-row">
						<span class="shipbg-account-label"><?php esc_html_e( 'Shipments', 'shipbg-for-woocommerce' ); ?></span>
						<span class="shipbg-account-value">
							<div class="shipbg-usage">
								<?php if ( $show_usage ) { ?>
									<div class="shipbg-usage__bar">
										<div class="shipbg-usage__fill<?php echo esc_attr( $usage_class ); ?>" style="width: <?php echo esc_attr( (string) $usage_percent ); ?>%"></div>
									</div>
								<?php } ?>
								<span class="shipbg-usage__text"><?php echo esc_html( $usage_text ); ?></span>
							</div>
						</span>
					</div>
				<?php if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) { ?>
					<div class="shipbg-account-row shipbg-account-row--meta">
						<span class="shipbg-account-label"><?php esc_html_e( 'API endpoint', 'shipbg-for-woocommerce' ); ?></span>
						<span class="shipbg-account-value">
							<code><?php echo esc_html( \ShipBG\WooCommerce\Core\Plugin::get_api_url() ); ?></code>
							<small class="shipbg-endpoint-source">
								<?php
								$api_source = \ShipBG\WooCommerce\Core\Plugin::get_api_url_source();
								if ( 'constant' === $api_source ) {
									esc_html_e( 'via SHIPBG_API_URL constant', 'shipbg-for-woocommerce' );
								} elseif ( 'filter' === $api_source ) {
									esc_html_e( 'via shipbg_api_url filter', 'shipbg-for-woocommerce' );
								} else {
									esc_html_e( 'production default', 'shipbg-for-woocommerce' );
								}
								?>
							</small>
						</span>
					</div>
				<?php } ?>
					<?php if ( $show_upgrade_notice ) { ?>
						<div class="shipbg-upgrade-notice">
							<svg class="shipbg-upgrade-notice__icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor">
								<path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7-4a1 1 0 11-2 0 1 1 0 012 0zM9 9a.75.75 0 000 1.5h.253a.25.25 0 01.244.304l-.459 2.066A1.75 1.75 0 0010.747 15H11a.75.75 0 000-1.5h-.253a.25.25 0 01-.244-.304l.459-2.066A1.75 1.75 0 009.253 9H9z" clip-rule="evenodd"/>
							</svg>
							<div class="shipbg-upgrade-notice__body">
								<p class="shipbg-upgrade-notice__text"><?php echo esc_html( $upgrade_notice_text ); ?></p>
								<?php if ( '' !== $manage_url ) { ?>
									<a href="<?php echo esc_url( $manage_url ); ?>" target="_blank" rel="noopener noreferrer" class="shipbg-upgrade-notice__cta">
										<?php esc_html_e( 'Upgrade to Growth', 'shipbg-for-woocommerce' ); ?> &rarr;
									</a>
								<?php } ?>
							</div>
						</div>
					<?php } ?>
					<div class="shipbg-account-actions">
						<?php
						if ( '' !== $manage_url ) {
							?>
							<a href="<?php echo esc_url( $manage_url ); ?>" target="_blank" rel="noopener noreferrer" class="button button-secondary"><?php esc_html_e( 'Manage Subscription', 'shipbg-for-woocommerce' ); ?> &nearr;</a>
						<?php } ?>
						<button type="button" id="shipbg-disconnect" class="button button-link-delete">
							<?php esc_html_e( 'Disconnect', 'shipbg-for-woocommerce' ); ?>
						</button>
					</div>
				</div>
			<?php } else { ?>
				<p class="shipbg-connection-panel__actions">
					<button type="button" id="shipbg-connect" class="button button-primary">
						<?php esc_html_e( 'Connect to ShipBG', 'shipbg-for-woocommerce' ); ?>
					</button>
					<span id="shipbg-connect-status" class="shipbg-connect-status"></span>
				</p>
			<?php } ?>

			<?php
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( ! isset( $_GET['page'] ) || 'shipbg-setup-wizard' !== $_GET['page'] ) {
				?>
				<div class="shipbg-wizard-cta">
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . SetupWizard::MENU_SLUG ) ); ?>" class="button">
						<?php esc_html_e( 'Re-run setup wizard', 'shipbg-for-woocommerce' ); ?>
					</a>
				</div>
				<?php
			}
			?>

			<div id="shipbg-connection-notice" class="notice inline" style="display:none;"></div>
		</div>
		<?php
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

		wp_enqueue_style(
			'shipbg-admin-settings',
			$plugin_url . 'assets/css/admin/admin.css',
			array(),
			$version
		);

		// Sections that manage their own save via REST API — hide the WooCommerce "Save changes" button.
		$api_managed_sections = array( 'carriers', 'pricing_rules', 'carrier_routing' );
		if ( in_array( $section, $api_managed_sections, true ) ) {
			wp_add_inline_style( 'shipbg-admin-settings', '.woocommerce-save-button { display: none !important; }' );
		}

		if ( 'general' === $section ) {
			wp_add_inline_script(
				'jquery',
				"jQuery(function($) {
					var \$provider = $('#shipbg_map_provider');
					var \$apiKeyRow = $('#shipbg_google_maps_api_key').closest('tr');
					function shipbgToggleMapApiKey() {
						\$apiKeyRow.toggle(\$provider.val() === 'google');
					}
					\$provider.on('change', shipbgToggleMapApiKey);
					shipbgToggleMapApiKey();
				});"
			);
		}

		if ( '' !== $section ) {
			return;
		}

		wp_enqueue_script(
			'shipbg-admin-settings',
			$plugin_url . 'assets/js/admin/settings.js',
			array( 'jquery', 'wc-enhanced-select' ),
			$version,
			true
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

			echo '<div class="notice notice-warning inline" style="margin: 12px 0;"><p><strong>';
			echo esc_html__( 'Coming soon', 'shipbg-for-woocommerce' );
			echo '</strong> — ';
			echo esc_html__( 'Address Normalization is temporarily disabled in this plugin version and will return in a future release.', 'shipbg-for-woocommerce' );
			echo '</p></div>';

			echo '<fieldset disabled="disabled" style="opacity: 0.55; border: 0; padding: 0; margin: 0;">';
			parent::output();
			echo '</fieldset>';

			return;
		}

		if ( 'carriers' === $current_section ) {
			$auth    = new AuthService();
			$token   = $auth->get_token();
			$api_url = (string) \ShipBG\WooCommerce\Core\Plugin::get_api_url();

			if ( empty( $token ) ) {
				echo '<div class="notice notice-warning inline"><p>';
				echo esc_html__( 'Please connect your store to ShipBG before configuring carrier accounts.', 'shipbg-for-woocommerce' );
				echo '</p></div>';

				return;
			}

			$client           = new Client( $api_url, $token );
			$carrier_service  = new CarrierService( $client );
			$carrier_settings = new CarrierSettings( $carrier_service );
			$carrier_settings->render();

			return;
		}

		if ( 'pricing_rules' === $current_section ) {
			$auth   = new AuthService();
			$token  = $auth->get_token();
			$client = null;

			if ( ! empty( $token ) ) {
				$api_url = (string) \ShipBG\WooCommerce\Core\Plugin::get_api_url();
				$client  = new Client( $api_url, $token );
			}

			$pricing_rules_page = new PricingRulesPage( $client );
			$pricing_rules_page->render_page();

			return;
		}

		if ( 'carrier_routing' === $current_section ) {
			$auth   = new AuthService();
			$token  = $auth->get_token();
			$client = null;

			if ( ! empty( $token ) ) {
				$api_url = (string) \ShipBG\WooCommerce\Core\Plugin::get_api_url();
				$client  = new Client( $api_url, $token );
			}

			$carrier_routing_page = new CarrierRoutingPage( $client );
			$carrier_routing_page->render_page();

			return;
		}

		// Connection, General, and Sender all use the standard WC settings output.
		parent::output();
	}

	/**
	 * Build the country options array for WooCommerce multiselect fields.
	 *
	 * @return array<string, string>
	 */
	private function get_country_options(): array {
		if ( function_exists( 'WC' ) && WC()->countries ) {
			// @phpstan-ignore method.notFound
			return WC()->countries->get_countries();
		}

		return array( 'BG' => __( 'Bulgaria', 'shipbg-for-woocommerce' ) );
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
