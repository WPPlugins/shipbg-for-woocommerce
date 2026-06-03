<?php
/**
 * SenderSettings file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


defined( 'ABSPATH' ) || exit;

/**
 * Sender Settings class
 *
 * Handles sender address configuration with auto-population from WooCommerce
 * and WordPress settings. Provides methods to retrieve and validate sender data.
 *
 * @since 1.0.0
 */
class SenderSettings {

	/**
	 * Option key for sender settings
	 *
	 * @var string
	 */
	const OPTION_KEY = 'shipbg_sender_address';

	/**
	 * Sender address fields
	 *
	 * @var array
	 */
	private $fields = array(
		'sender_name',
		'sender_phone',
		'sender_email',
		'sender_company',
		'sender_city',
		'sender_postal_code',
		'sender_street',
		'sender_street_number',
		'sender_apartment',
		'sender_floor',
		'sender_entrance',
		'sender_block',
		'sender_note',
		'sender_country_code',
	);

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->init_hooks();
	}

	/**
	 * Initialize hooks
	 *
	 * @return void
	 */
	private function init_hooks() {
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_init', array( $this, 'maybe_auto_populate' ) );
	}

	/**
	 * Register settings
	 *
	 * Registers all sender address fields with WordPress settings API.
	 *
	 * @return void
	 */
	public function register_settings() {

		foreach ( $this->fields as $field ) {
			register_setting(
				'shipbg_sender_settings',
				$field,
				array(
					'type'              => 'string',
					'sanitize_callback' => function ( $value ) use ( $field ) {

						return $this->sanitize_field( $field, $value );
					},
					'show_in_rest'      => false,
				)
			);
		}
	}
	/**
	 * Auto-populate sender address from WooCommerce and WordPress settings
	 *
	 * Only populates on first load when all fields are empty.
	 * Does not overwrite user-edited values on subsequent loads.
	 *
	 * @return void
	 */
	public function maybe_auto_populate() {
		// Check if any sender field is already set.
		$existing_values = array();
		foreach ( $this->fields as $field ) {
			$value = get_option( $field );
			if ( ! empty( $value ) ) {
				$existing_values[ $field ] = $value;
			}
		}

		// If any field is set, don't auto-populate (user has already configured).
		if ( ! empty( $existing_values ) ) {
			return;
		}

		// Auto-populate from WooCommerce and WordPress settings.
		$defaults = $this->get_default_values();

		foreach ( $defaults as $field => $value ) {
			if ( ! empty( $value ) ) {
				update_option( $field, $value );
			}
		}
	}

	/**
	 * Get default values from WooCommerce and WordPress settings
	 *
	 * @return array Default values for sender fields
	 */
	private function get_default_values() {
		$defaults = array(
			'sender_name'          => get_option( 'blogname' ),
			'sender_email'         => get_option( 'admin_email' ),
			'sender_company'       => get_option( 'blogname' ),
			'sender_city'          => get_option( 'woocommerce_store_city' ),
			'sender_postal_code'   => get_option( 'woocommerce_store_postcode' ),
			'sender_street'        => get_option( 'woocommerce_store_address' ),
			'sender_country_code'  => $this->get_base_country(),
			'sender_phone'         => '',
			'sender_street_number' => '',
			'sender_apartment'     => '',
			'sender_floor'         => '',
			'sender_entrance'      => '',
			'sender_block'         => '',
			'sender_note'          => '',
		);

		return $defaults;
	}

	/**
	 * Get WooCommerce base country code
	 *
	 * @return string ISO 3166-1 alpha-2 country code
	 */
	private function get_base_country() {
		if ( function_exists( 'WC' ) && WC()->countries ) {
			return WC()->countries->get_base_country();
		}
		return 'BG';
	}

	/**
	 * Sanitize field value
	 *
	 * @param string $field Field key being sanitized.
	 * @param mixed  $value Field value to sanitize.
	 *
	 * @return string Sanitized value
	 */
	public function sanitize_field( string $field, $value ) {

		if ( is_array( $value ) ) {
			return '';
		}

		$value = (string) $value;

		if ( 'sender_email' === $field ) {
			return sanitize_email( $value );
		}

		if ( 'sender_note' === $field ) {
			return sanitize_textarea_field( $value );
		}

		if ( 'sender_country_code' === $field ) {
			return substr( strtoupper( sanitize_text_field( $value ) ), 0, 2 );
		}

		return sanitize_text_field( $value );
	}
	/**
	 * Get sender address
	 *
	 * Returns formatted sender address array matching ShipBG API sender object shape.
	 * Applies shipbg_sender_address filter to allow modification.
	 *
	 * @return array Sender address array with keys: name, phone, city, email, company,
	 *               postal_code, street, street_number, apartment, floor, entrance,
	 *               block, note, country_code
	 */
	public function get_sender_address() {
		$sender = array(
			'name'          => get_option( 'sender_name' ),
			'phone'         => get_option( 'sender_phone' ),
			'city'          => get_option( 'sender_city' ),
			'email'         => get_option( 'sender_email' ),
			'company'       => get_option( 'sender_company' ),
			'postal_code'   => get_option( 'sender_postal_code' ),
			'street'        => get_option( 'sender_street' ),
			'street_number' => get_option( 'sender_street_number' ),
			'apartment'     => get_option( 'sender_apartment' ),
			'floor'         => get_option( 'sender_floor' ),
			'entrance'      => get_option( 'sender_entrance' ),
			'block'         => get_option( 'sender_block' ),
			'note'          => get_option( 'sender_note' ),
			'country_code'  => get_option( 'sender_country_code' ),
		);

		// Remove empty values.
		$sender = array_filter( $sender );

		/**
		 * Filter sender address before use
		 *
		 * Allows modification of sender address data before it's used in API calls.
		 *
		 * @since 1.0.0
		 *
		 * @param array $sender Sender address array
		 *
		 * @return array Modified sender address array
		 */
		return apply_filters( 'shipbg_sender_address', $sender );
	}

	/**
	 * Validate phone format
	 *
	 * Validates Bulgarian phone number patterns:
	 * - +359 prefix (international)
	 * - 0 prefix (domestic)
	 * - 10 digits after prefix
	 *
	 * @param string $phone Phone number to validate.
	 *
	 * @return bool True if valid, false otherwise
	 */
	public function validate_phone( $phone ) {
		if ( empty( $phone ) ) {
			return true; // Phone is optional.
		}

		// Bulgarian phone patterns.
		// +359 followed by 9 digits (international format).
		// 0 followed by 9 digits (domestic format).
		$pattern = '/^(\+359|0)\d{9}$/';

		return (bool) preg_match( $pattern, str_replace( array( ' ', '-' ), '', $phone ) );
	}

	/**
	 * Get all sender fields
	 *
	 * @return array List of sender field names
	 */
	public function get_fields() {
		return $this->fields;
	}

	/**
	 * Get sender field value
	 *
	 * @param string $field Field name.
	 *
	 * @return string Field value
	 */
	public function get_field( $field ) {
		if ( ! in_array( $field, $this->fields, true ) ) {
			return '';
		}

		return get_option( $field );
	}

	/**
	 * Update sender field
	 *
	 * @param string $field Field name.
	 * @param string $value Field value.
	 *
	 * @return bool True on success, false on failure
	 */
	public function update_field( $field, $value ) {
		if ( ! in_array( $field, $this->fields, true ) ) {
			return false;
		}

		return update_option( $field, $this->sanitize_field( $value ) );
	}
}
