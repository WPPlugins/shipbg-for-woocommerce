<?php
/**
 * ProductCustomsFields file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.8.0
 */

namespace ShipBG\WooCommerce\Admin;

use ShipBG\WooCommerce\Services\ParcelCalculator;
use ShipBG\WooCommerce\Services\UnitConverter;

defined( 'ABSPATH' ) || exit;

/**
 * Stores merchant-supplied customs data on products and snapshots it on orders.
 *
 * The values are descriptive merchant data, not ShipBG classification or
 * validation. Carrier APIs remain authoritative when a shipment is created.
 *
 * @since 1.8.0
 */
class ProductCustomsFields {

	/** Product/order-item HS tariff code meta key. */
	public const META_HS_CODE = '_shipbg_hs_code';

	/** Product/order-item country of origin meta key. */
	public const META_ORIGIN_COUNTRY = '_shipbg_origin_country';

	/** Order-item unit weight snapshot, normalized to kilograms. */
	public const META_UNIT_WEIGHT_KG = '_shipbg_unit_weight_kg';

	/** Variation HS code form field; distinct from the parent's so PHP does not merge them. */
	private const VARIATION_FIELD_HS_CODE = '_shipbg_variation_hs_code';

	/** Variation country of origin form field; distinct from the parent's. */
	private const VARIATION_FIELD_ORIGIN_COUNTRY = '_shipbg_variation_origin_country';

	/**
	 * Register WooCommerce hooks.
	 *
	 * @return void
	 */
	public function init_hooks(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'woocommerce_product_options_shipping', array( $this, 'render_product_fields' ) );
		add_action( 'woocommerce_process_product_meta', array( $this, 'save_product_fields' ) );
		add_action( 'woocommerce_product_after_variable_attributes', array( $this, 'render_variation_fields' ), 10, 3 );
		add_action( 'woocommerce_save_product_variation', array( $this, 'save_variation_fields' ), 10, 2 );
		add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'handle_woocommerce_checkout_create_order_line_item' ), 10, 4 );
		add_action( 'woocommerce_checkout_create_order_line_item', array( ParcelCalculator::class, 'record_needs_shipping' ), 10, 3 );
	}

	/**
	 * Enqueue catalog-assisted HS selection on product edit screens.
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 *
	 * @return void
	 */
	public function enqueue_assets( string $hook_suffix ): void {
		unset( $hook_suffix );

		$screen = get_current_screen();
		if ( ! $screen || 'product' !== $screen->post_type ) {
			return;
		}

		wp_enqueue_script(
			'shipbg-product-customs',
			SHIPBG_PLUGIN_URL . 'assets/js/admin/product-customs.js',
			array( 'jquery', 'wc-enhanced-select' ),
			SHIPBG_VERSION,
			true
		);

		wp_localize_script(
			'shipbg-product-customs',
			'shipbgProductCustoms',
			array(
				'lookupUrl'   => rest_url( 'shipbg/v1/carriers/lookup/hs-codes' ),
				'nonce'       => wp_create_nonce( 'wp_rest' ),
				'placeholder' => __( 'Search a labeled catalog or enter an exact HS code', 'shipbg-for-woocommerce' ),
			)
		);
	}

	/**
	 * Render simple-product customs fields in the Shipping panel.
	 *
	 * @return void
	 */
	public function render_product_fields(): void {
		global $post;

		$hs_code = $post instanceof \WP_Post ? (string) get_post_meta( $post->ID, self::META_HS_CODE, true ) : '';
		woocommerce_wp_select(
			array(
				'id'          => self::META_HS_CODE,
				'label'       => esc_html__( 'HS tariff code', 'shipbg-for-woocommerce' ),
				'description' => esc_html__( 'Optional merchant-supplied customs classification. Catalog results are suggestions; the carrier validates the exact code when creating an international shipment.', 'shipbg-for-woocommerce' ),
				'desc_tip'    => true,
				'class'       => 'select short shipbg-product-hs-code-select',
				'value'       => $hs_code,
				'options'     => self::selected_hs_code_options( $hs_code ),
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'                => self::META_ORIGIN_COUNTRY,
				'label'             => esc_html__( 'Country of origin', 'shipbg-for-woocommerce' ),
				'description'       => esc_html__( 'Optional ISO 3166-1 alpha-2 country code, for example BG.', 'shipbg-for-woocommerce' ),
				'desc_tip'          => true,
				'custom_attributes' => array(
					'maxlength' => '2',
				),
			)
		);
	}

	/**
	 * Save simple-product customs fields.
	 *
	 * WooCommerce verifies the product edit nonce before this hook runs.
	 *
	 * @param int $product_id Product ID.
	 *
	 * @return void
	 */
	public function save_product_fields( int $product_id ): void {
		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			return;
		}

		$this->save_posted_values( $product, self::META_HS_CODE, self::META_ORIGIN_COUNTRY );
	}

	/**
	 * Render customs fields for a variation.
	 *
	 * @param int          $loop           Variation loop index.
	 * @param array<mixed> $variation_data Variation data.
	 * @param \WP_Post     $variation      Variation post.
	 *
	 * @return void
	 */
	public function render_variation_fields( int $loop, array $variation_data, \WP_Post $variation ): void {
		unset( $variation_data );

		$hs_code = (string) get_post_meta( $variation->ID, self::META_HS_CODE, true );
		woocommerce_wp_select(
			array(
				'id'            => self::VARIATION_FIELD_HS_CODE . '_' . $loop,
				'name'          => self::VARIATION_FIELD_HS_CODE . '[' . $loop . ']',
				'label'         => esc_html__( 'HS tariff code', 'shipbg-for-woocommerce' ),
				'value'         => $hs_code,
				'options'       => self::selected_hs_code_options( $hs_code ),
				'class'         => 'select short shipbg-product-hs-code-select',
				'wrapper_class' => 'form-row form-row-first',
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'                => self::VARIATION_FIELD_ORIGIN_COUNTRY . '_' . $loop,
				'name'              => self::VARIATION_FIELD_ORIGIN_COUNTRY . '[' . $loop . ']',
				'label'             => esc_html__( 'Country of origin', 'shipbg-for-woocommerce' ),
				'value'             => (string) get_post_meta( $variation->ID, self::META_ORIGIN_COUNTRY, true ),
				'wrapper_class'     => 'form-row form-row-last',
				'custom_attributes' => array(
					'maxlength' => '2',
				),
			)
		);
	}

	/**
	 * Save variation customs fields.
	 *
	 * WooCommerce verifies the product edit nonce before this hook runs.
	 *
	 * @param int $variation_id Variation product ID.
	 * @param int $loop         Variation loop index.
	 *
	 * @return void
	 */
	public function save_variation_fields( int $variation_id, int $loop ): void {
		$product = wc_get_product( $variation_id );
		if ( ! $product ) {
			return;
		}

		$this->save_posted_values( $product, self::VARIATION_FIELD_HS_CODE, self::VARIATION_FIELD_ORIGIN_COUNTRY, $loop );
	}

	/**
	 * Snapshot customs values on the immutable order line item.
	 *
	 * @param \WC_Order_Item_Product $item          Order line item.
	 * @param string                 $cart_item_key Cart item key.
	 * @param array<string, mixed>   $values        Cart item values.
	 * @param \WC_Order              $order         Order being created.
	 *
	 * @return void
	 */
	public function handle_woocommerce_checkout_create_order_line_item( $item, string $cart_item_key, array $values, $order ): void {
		unset( $cart_item_key, $order );

		$product = $values['data'] ?? null;
		if ( ! is_object( $product ) || ! method_exists( $product, 'get_meta' ) ) {
			return;
		}

		$hs_code = trim( (string) $product->get_meta( self::META_HS_CODE, true ) );
		if ( '' !== $hs_code ) {
			$item->add_meta_data( self::META_HS_CODE, $hs_code, true );
		}

		$origin_country = self::normalize_country_code( (string) $product->get_meta( self::META_ORIGIN_COUNTRY, true ) );
		if ( '' !== $origin_country ) {
			$item->add_meta_data( self::META_ORIGIN_COUNTRY, $origin_country, true );
		}

		if ( method_exists( $product, 'get_weight' ) ) {
			$weight = (float) $product->get_weight();
			if ( $weight > 0 ) {
				$item->add_meta_data( self::META_UNIT_WEIGHT_KG, ( new UnitConverter() )->weight_to_kg( $weight ), true );
			}
		}
	}

	/**
	 * Save posted customs values on a product or variation.
	 *
	 * Only a string posted for this product's own field is written; a missing or
	 * non-string value belongs to no field of this product and leaves its meta as is.
	 *
	 * @param \WC_Product $product        Product instance.
	 * @param string      $hs_code_field  Posted HS code field name.
	 * @param string      $origin_field   Posted country of origin field name.
	 * @param int|null    $loop           Variation loop index, or null for a product.
	 *
	 * @return void
	 */
	private function save_posted_values( $product, string $hs_code_field, string $origin_field, ?int $loop = null ): void {
		$hs_code = self::posted_string( $hs_code_field, $loop );
		if ( null !== $hs_code ) {
			$product->update_meta_data( self::META_HS_CODE, sanitize_text_field( $hs_code ) );
		}

		$origin = self::posted_string( $origin_field, $loop );
		if ( null !== $origin ) {
			$product->update_meta_data( self::META_ORIGIN_COUNTRY, self::normalize_country_code( $origin ) );
		}

		$product->save_meta_data();
	}

	/**
	 * Read one posted string field, indexed by the variation loop when given.
	 *
	 * @param string   $field Posted field name.
	 * @param int|null $loop  Variation loop index, or null for a product field.
	 *
	 * @return string|null Null when the field was not posted as a string.
	 */
	private static function posted_string( string $field, ?int $loop ): ?string {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the product edit nonce before firing these hooks.
		if ( ! isset( $_POST[ $field ] ) ) {
			return null;
		}

		$value = wp_unslash( $_POST[ $field ] );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( null !== $loop ) {
			$value = is_array( $value ) && isset( $value[ $loop ] ) ? $value[ $loop ] : null;
		}

		return is_string( $value ) ? $value : null;
	}

	/**
	 * Normalize an optional ISO alpha-2 country code without inventing one.
	 *
	 * @param string $country_code Merchant-entered country code.
	 *
	 * @return string
	 */
	private static function normalize_country_code( string $country_code ): string {
		$country_code = strtoupper( trim( sanitize_text_field( $country_code ) ) );

		return 2 === strlen( $country_code ) ? $country_code : '';
	}

	/**
	 * Seed a Select2 control with the exact stored merchant value.
	 *
	 * @param string $hs_code Stored HS code.
	 *
	 * @return array<string, string>
	 */
	private static function selected_hs_code_options( string $hs_code ): array {
		$options = array( '' => '' );
		if ( '' !== $hs_code ) {
			$options[ $hs_code ] = $hs_code;
		}

		return $options;
	}
}
