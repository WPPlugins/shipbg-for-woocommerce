<?php
/**
 * CarrierSetupSections file.
 *
 * @package ShipBG\WooCommerce
 */

declare(strict_types=1);

namespace ShipBG\WooCommerce\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shared ownership map for carrier account setup sections.
 *
 * The backend manifest owns the field schema, but the plugin owns where those
 * fields appear in merchant setup. Keep that routing in one place so the
 * carrier settings page and setup wizard do not drift.
 */
final class CarrierSetupSections {

	public const AUTHENTICATION     = 'authentication';
	public const SENDER_SETUP       = 'sender_setup';
	public const SENDER_INFORMATION = 'sender_information';
	public const SHIPMENT_DEFAULTS  = 'shipment_defaults';
	public const CHECKOUT           = 'checkout';

	/**
	 * Credential keys that configure where parcels are handed to the carrier.
	 *
	 * @var array<string, list<string>>
	 */
	private const SENDER_SETUP_CREDENTIAL_FIELDS = array(
		'postone' => array( 'sender_id' ),
		'direx'   => array( 'sender_id' ),
		'pigeon'  => array( 'pickup_type', 'pickup_office_id' ),
	);

	/**
	 * Manifest setting wire keys that belong to sender setup, not shipment defaults.
	 *
	 * @var array<string, list<string>>
	 */
	private const SENDER_SETUP_SETTING_FIELDS = array(
		'econt'   => array( 'send_from', 'sender_office_code' ),
		'postone' => array( 'sending_method' ),
		'direx'   => array( 'sending_method' ),
		'speedy'  => array( 'send_from', 'sender_office_id' ),
	);

	/**
	 * Resolve the visual section for a credential-backed field.
	 *
	 * @param string               $slug      Carrier slug.
	 * @param string               $field_key Credential field key.
	 * @param array<string, mixed> $field     Field descriptor.
	 */
	public static function credential_field_section( string $slug, string $field_key, array $field ): string {
		if ( in_array( $field_key, self::SENDER_SETUP_CREDENTIAL_FIELDS[ $slug ] ?? array(), true ) ) {
			return self::SENDER_SETUP;
		}

		if ( ! empty( $field['settings_field'] ) ) {
			return self::SENDER_SETUP;
		}

		return self::AUTHENTICATION;
	}

	/**
	 * Return credential fields assigned to one visual section.
	 *
	 * @param string                      $slug                    Carrier slug.
	 * @param array<string, array<mixed>> $fields                  Credential field definitions.
	 * @param string                      $section                 Section key.
	 * @param bool                        $include_settings_fields Include credential-backed setting selectors.
	 * @return array<string, array<mixed>>
	 */
	public static function credential_fields_for_section( string $slug, array $fields, string $section, bool $include_settings_fields = false ): array {
		$section_fields = array();

		foreach ( $fields as $field_key => $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}

			$field_key = (string) $field_key;
			if ( self::credential_field_section( $slug, $field_key, $field ) !== $section ) {
				continue;
			}

			$force_visible = self::force_credential_field_visible( $slug, $field_key, $section );
			if ( ! self::is_renderable_credential_field( $field, $force_visible, $include_settings_fields ) ) {
				continue;
			}

			$section_fields[ $field_key ] = $field;
		}

		return $section_fields;
	}

	/**
	 * Whether a credential-backed field should be rendered despite ui_hidden.
	 *
	 * @param string $slug      Carrier slug.
	 * @param string $field_key Credential field key.
	 * @param string $section   Section key.
	 */
	public static function force_credential_field_visible( string $slug, string $field_key, string $section ): bool {
		return self::SENDER_SETUP === $section && 'pigeon' === $slug && 'pickup_type' === $field_key;
	}

	/**
	 * Whether a credential-backed field can render as a merchant setup row.
	 *
	 * @param array<string, mixed> $field                   Field descriptor.
	 * @param bool                 $force_visible           Whether ui_hidden should be ignored.
	 * @param bool                 $include_settings_fields Whether settings_field selectors should be included.
	 */
	public static function is_renderable_credential_field( array $field, bool $force_visible = false, bool $include_settings_fields = false ): bool {
		$input_type = $field['type'] ?? 'text';
		if ( ! in_array( $input_type, array( 'text', 'password', 'number', 'select' ), true ) ) {
			return false;
		}

		if ( ! $include_settings_fields && ! empty( $field['settings_field'] ) ) {
			return false;
		}

		return $force_visible || empty( $field['ui_hidden'] );
	}

	/**
	 * Return sender-setup manifest setting wire keys for a carrier.
	 *
	 * @param string $slug Carrier slug.
	 * @return list<string>
	 */
	public static function sender_setup_setting_keys( string $slug ): array {
		return self::SENDER_SETUP_SETTING_FIELDS[ $slug ] ?? array();
	}

	/**
	 * Whether a manifest setting wire key belongs to sender setup.
	 *
	 * @param string $slug     Carrier slug.
	 * @param string $wire_key Manifest setting wire key.
	 */
	public static function is_sender_setup_setting_field( string $slug, string $wire_key ): bool {
		return in_array( $wire_key, self::sender_setup_setting_keys( $slug ), true );
	}

	/**
	 * Return shared merchant-facing title for a setup section.
	 *
	 * @param string $section Section key.
	 */
	public static function section_title( string $section ): string {
		switch ( $section ) {
			case self::AUTHENTICATION:
				return __( 'Authentication', 'shipbg-for-woocommerce' );
			case self::SENDER_SETUP:
				return __( 'Sender setup', 'shipbg-for-woocommerce' );
			case self::SENDER_INFORMATION:
				return __( 'Sender information', 'shipbg-for-woocommerce' );
			case self::CHECKOUT:
				return __( 'Checkout exposure', 'shipbg-for-woocommerce' );
			default:
				return '';
		}
	}

	/**
	 * Return shared merchant-facing help text for a setup section.
	 *
	 * @param string $section Section key.
	 */
	public static function section_description( string $section ): string {
		switch ( $section ) {
			case self::AUTHENTICATION:
				return __( 'Enter the API credentials from your carrier account. Sender, drop-off, and checkout controls are configured in the sections below.', 'shipbg-for-woocommerce' );
			case self::SENDER_SETUP:
				return __( 'Choose how this carrier collects parcels from you, and select the registered sender location or profile when required.', 'shipbg-for-woocommerce' );
			case self::SENDER_INFORMATION:
				return __( 'Enter the sender contact details ShipBG sends to this carrier. For courier pickup, the carrier uses this address as the pickup location. If you drop parcels at an office or warehouse, select that sender location in Sender setup above. These details should match the sender registered with the carrier.', 'shipbg-for-woocommerce' );
			case self::CHECKOUT:
				return __( 'Control which checkout options this carrier can show and where it is excluded. Customer prices normally come from live carrier rates; use Pricing Rules for fixed prices, free shipping, discounts, or markups, and Carrier Routing for priority, delivery-method availability, or destination exclusions across carriers.', 'shipbg-for-woocommerce' );
			default:
				return '';
		}
	}

	/**
	 * Return wizard-only checkout summary help text.
	 */
	public static function checkout_summary_description(): string {
		return __( 'The carriers selected here are used for this setup run. Every active connected carrier account participates in ShipBG checkout. Pricing Rules and Carrier Routing can be adjusted after setup.', 'shipbg-for-woocommerce' );
	}
}
