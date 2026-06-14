<?php
/**
 * Pigeon service-codes partial (COD card fee + return receipt checkboxes).
 *
 * Injected into the manifest-driven 'service_codes' custom field container
 * (data-shipbg-render="pigeon_service_codes") via the
 * `shipbg_render_carrier_field_pigeon_service_codes` action.
 *
 * The wire shape is nested — the dotted data-shipbg-key values
 * (`service_codes.cod_card_fee` / `service_codes.return_receipt`) are
 * collected into carrier_options.pigeon.service_codes.{code} by
 * collectFormData() and MUST stay identical.
 *
 * Required variables (provided by OrderMetaBox::register_custom_field_partials()):
 *   $is_create       (bool)  — whether the metabox is in the create state.
 *   $pigeon_defaults (array) — pigeon defaults bag (flat cod_card_fee /
 *                              return_receipt keys).
 *
 * @package ShipBG\WooCommerce\Templates
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

woocommerce_wp_checkbox(
	array(
		'id'                => 'shipbg_pigeon_cod_card_fee',
		'name'              => 'shipbg_pigeon_cod_card_fee',
		'label'             => esc_html__( 'Allow COD card payment', 'shipbg-for-woocommerce' ),
		'value'             => ! empty( $pigeon_defaults['cod_card_fee'] ) ? '1' : '',
		'cbvalue'           => '1',
		'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs( 'carrier:pigeon', 'service_codes.cod_card_fee', $is_create ),
	)
);
woocommerce_wp_checkbox(
	array(
		'id'                => 'shipbg_pigeon_return_receipt',
		'name'              => 'shipbg_pigeon_return_receipt',
		'label'             => esc_html__( 'Return receipt (electronic)', 'shipbg-for-woocommerce' ),
		'value'             => ! empty( $pigeon_defaults['return_receipt'] ) ? '1' : '',
		'cbvalue'           => '1',
		'custom_attributes' => \ShipBG\WooCommerce\Admin\MetaboxField::attrs( 'carrier:pigeon', 'service_codes.return_receipt', $is_create ),
	)
);
