<?php
/**
 * CarrierFieldRegistry file.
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
 * Registry of carrier-specific configuration fields.
 */
class CarrierFieldRegistry {

	/**
	 * Get the field schema for a given carrier.
	 *
	 * @param string $carrier Carrier slug.
	 * @return array<int, array<string, mixed>> List of field definitions.
	 */
	public static function get_fields( string $carrier ): array {
		switch ( $carrier ) {
			case 'boxnow':
				return self::boxnow_fields();
			case 'postone':
				return self::postone_fields();
			case 'speedy':
				return self::speedy_fields();
			case 'econt':
				return self::econt_fields();
			case 'pigeon':
				return self::pigeon_fields();
			default:
				return array();
		}
	}

	/**
	 * BoxNow carrier field schema.
	 *
	 * @return array<int, array<string, mixed>> Field definitions.
	 */
	private static function boxnow_fields(): array {
		return array(
			array(
				'key'          => 'cod_enabled',
				'type'         => 'checkbox',
				'id_suffix'    => 'cod-enabled',
				'label'        => __( 'Cash on Delivery', 'shipbg-for-woocommerce' ),
				'default'      => '0',
				'label_inline' => __( 'Enable COD for BoxNow (requires BoxNow contract with COD)', 'shipbg-for-woocommerce' ),
			),
			array(
				'key'       => 'payment_mode',
				'type'      => 'select',
				'id_suffix' => 'payment-mode',
				'label'     => __( 'Default Payment Mode', 'shipbg-for-woocommerce' ),
				'default'   => 'prepaid',
				'options'   => array(
					'prepaid' => __( 'Prepaid (sender pays)', 'shipbg-for-woocommerce' ),
					'cod'     => __( 'Cash on delivery', 'shipbg-for-woocommerce' ),
				),
			),
			array(
				'key'       => 'parcel_size',
				'type'      => 'select',
				'id_suffix' => 'parcel-size',
				'label'     => __( 'Default Parcel Size', 'shipbg-for-woocommerce' ),
				'default'   => '2',
				'options'   => array(
					'1' => __( 'Small (S)', 'shipbg-for-woocommerce' ),
					'2' => __( 'Medium (M)', 'shipbg-for-woocommerce' ),
					'3' => __( 'Large (L)', 'shipbg-for-woocommerce' ),
				),
			),
			array(
				'key'          => 'allow_return',
				'type'         => 'checkbox',
				'id_suffix'    => 'allow-return',
				'label'        => __( 'Allow Returns', 'shipbg-for-woocommerce' ),
				'default'      => '0',
				'label_inline' => __( 'Allow recipients to return parcels via the BoxNow network', 'shipbg-for-woocommerce' ),
			),
			array(
				'key'          => 'notify_customer_on_accepted_email',
				'type'         => 'checkbox',
				'id_suffix'    => 'notify-customer-on-accepted-email',
				'label'        => __( 'Notify Customer via Email', 'shipbg-for-woocommerce' ),
				'label_inline' => __( 'Send a parcel-accepted email to the customer using their order email.', 'shipbg-for-woocommerce' ),
			),
			array(
				'key'         => 'notify_on_accepted',
				'type'        => 'text',
				'id_suffix'   => 'notify-on-accepted',
				'label'       => __( 'Custom Notification Email', 'shipbg-for-woocommerce' ),
				'placeholder' => 'merchant@example.com',
				'description' => __( 'Optional: send the accepted notification to a fixed email instead of the customer (used only when "Notify Customer via Email" is off).', 'shipbg-for-woocommerce' ),
			),
			array(
				'key'          => 'notify_customer_on_accepted_sms',
				'type'         => 'checkbox',
				'id_suffix'    => 'notify-customer-on-accepted-sms',
				'label'        => __( 'Notify Customer via SMS', 'shipbg-for-woocommerce' ),
				'label_inline' => __( 'Send a parcel-accepted SMS to the customer using their order phone.', 'shipbg-for-woocommerce' ),
			),
			array(
				'key'         => 'notify_sms_on_accepted',
				'type'        => 'text',
				'id_suffix'   => 'notify-sms-on-accepted',
				'label'       => __( 'Custom Notification SMS', 'shipbg-for-woocommerce' ),
				'placeholder' => '+359...',
				'description' => __( 'Optional: send the accepted SMS to a fixed number instead of the customer (used only when "Notify Customer via SMS" is off).', 'shipbg-for-woocommerce' ),
			),
		);
	}

	/**
	 * PostOne carrier field schema.
	 *
	 * @return array<int, array<string, mixed>> Field definitions.
	 */
	private static function postone_fields(): array {
		return array(
			array(
				'key'         => 'default_content',
				'type'        => 'text',
				'id_suffix'   => 'default-content',
				'label'       => __( 'Default Shipment Content', 'shipbg-for-woocommerce' ),
				'placeholder' => __( 'e.g., Package', 'shipbg-for-woocommerce' ),
				'description' => __( 'Default content description for all PostOne shipments (e.g., supplements, cosmetics, electronics).', 'shipbg-for-woocommerce' ),
			),
			array(
				'key'                  => 'default_hs_tariff_code',
				'type'                 => 'select',
				'id_suffix'            => 'default-hs-tariff-code',
				'label'                => __( 'Default HS Tariff Code', 'shipbg-for-woocommerce' ),
				'input_class'          => 'shipbg-setting-field shipbg-postone-hs-tariff-code',
				'input_style'          => 'min-width:300px;',
				'preserve_saved_value' => true,
				'description'          => __( 'Default HS tariff code for non-EU shipments. Applied when no per-order code is specified.', 'shipbg-for-woocommerce' ),
			),
			array(
				'key'       => 'default_priority',
				'type'      => 'select',
				'id_suffix' => 'default-priority',
				'label'     => __( 'Default Priority', 'shipbg-for-woocommerce' ),
				'default'   => 'E',
				'options'   => array(
					'E' => __( 'Express', 'shipbg-for-woocommerce' ),
					'F' => __( 'Economy', 'shipbg-for-woocommerce' ),
				),
			),
			array(
				'key'       => 'default_goods_type',
				'type'      => 'select',
				'id_suffix' => 'default-goods-type',
				'label'     => __( 'Default Goods Type', 'shipbg-for-woocommerce' ),
				'default'   => 'GOODS',
				'options'   => array(
					'GOODS'     => __( 'Goods', 'shipbg-for-woocommerce' ),
					'SAMPLE'    => __( 'Sample', 'shipbg-for-woocommerce' ),
					'DOCUMENTS' => __( 'Documents', 'shipbg-for-woocommerce' ),
					'GIFT'      => __( 'Gift', 'shipbg-for-woocommerce' ),
				),
			),
			array(
				'key'       => 'default_terms_of_delivery',
				'type'      => 'select',
				'id_suffix' => 'default-terms-of-delivery',
				'label'     => __( 'Default Terms of Delivery', 'shipbg-for-woocommerce' ),
				'default'   => 'DAP',
				'options'   => array(
					'DAP' => 'DAP',
					'DDP' => 'DDP',
					'EXW' => 'EXW',
					'FCA' => 'FCA',
					'FAS' => 'FAS',
					'FOB' => 'FOB',
					'CFR' => 'CFR',
					'CIF' => 'CIF',
					'CPT' => 'CPT',
					'CIP' => 'CIP',
					'DAT' => 'DAT',
				),
			),
			array(
				'key'       => 'regulated_goods',
				'type'      => 'select',
				'id_suffix' => 'regulated-goods',
				'label'     => __( 'Regulated Goods', 'shipbg-for-woocommerce' ),
				'default'   => '',
				'options'   => array(
					''   => __( '— None —', 'shipbg-for-woocommerce' ),
					'LQ' => __( 'LQ — Liquids & Gels (non-flammable)', 'shipbg-for-woocommerce' ),
					'FL' => __( 'FL — Flammable liquids', 'shipbg-for-woocommerce' ),
					'BN' => __( 'BN — Batteries (non-lithium)', 'shipbg-for-woocommerce' ),
					'BL' => __( 'BL — Batteries (lithium)', 'shipbg-for-woocommerce' ),
					'AE' => __( 'AE — Aerosols', 'shipbg-for-woocommerce' ),
				),
			),
			array(
				'key'          => 'notify_receiver',
				'type'         => 'checkbox',
				'id_suffix'    => 'notify-receiver',
				'label'        => __( 'Notify Receiver', 'shipbg-for-woocommerce' ),
				'default'      => '0',
				'label_inline' => __( 'Send delivery notification to receiver by default', 'shipbg-for-woocommerce' ),
			),
			array(
				'key'       => 'sending_method',
				'type'      => 'select',
				'id_suffix' => 'sending-method',
				'label'     => __( 'Manifest Sending Method', 'shipbg-for-woocommerce' ),
				'default'   => '2',
				'options'   => array(
					'1' => __( 'Courier pickup', 'shipbg-for-woocommerce' ),
					'2' => __( 'Drop-off at office', 'shipbg-for-woocommerce' ),
				),
			),
			array(
				'key'         => 'default_country_origin',
				'type'        => 'text',
				'id_suffix'   => 'default-country-origin',
				'label'       => __( 'Default Country of Origin', 'shipbg-for-woocommerce' ),
				'input_class' => 'small-text shipbg-setting-field',
				'maxlength'   => 2,
				'placeholder' => 'BG',
				'description' => __( 'ISO 3166 country code for customs (e.g., BG, DE, FR).', 'shipbg-for-woocommerce' ),
			),
			array(
				'key'       => 'default_unit_value_currency',
				'type'      => 'select',
				'id_suffix' => 'default-currency',
				'label'     => __( 'Default Unit Value Currency', 'shipbg-for-woocommerce' ),
				'default'   => 'EUR',
				'options'   => array(
					'EUR' => 'EUR',
					'BGN' => 'BGN',
					'USD' => 'USD',
					'GBP' => 'GBP',
					'CHF' => 'CHF',
					'JPY' => 'JPY',
					'RUB' => 'RUB',
				),
			),
			array(
				'key'         => 'default_local_vat_number',
				'type'        => 'text',
				'id_suffix'   => 'default-local-vat',
				'label'       => __( 'Default Local VAT Number', 'shipbg-for-woocommerce' ),
				'placeholder' => 'GB123456789',
				'description' => __( 'Your VAT number in the destination country for DDP services.', 'shipbg-for-woocommerce' ),
			),
			array(
				'key'                  => 'default_insurance',
				'type'                 => 'select',
				'id_suffix'            => 'default-insurance',
				'label'                => __( 'Default Insurance', 'shipbg-for-woocommerce' ),
				'input_class'          => 'shipbg-setting-field shipbg-postone-insurance',
				'preserve_saved_value' => true,
				'default'              => '',
				'options'              => array( '' => __( '— No insurance —', 'shipbg-for-woocommerce' ) ),
				'description'          => __( 'Default insurance value applied to PostOne shipments. Loaded live from PostOne; merchant can override per order.', 'shipbg-for-woocommerce' ),
			),
		);
	}

	/**
	 * Speedy carrier field schema.
	 *
	 * @return array<int, array<string, mixed>> Field definitions.
	 */
	private static function speedy_fields(): array {
		return array(
			array(
				'key'         => 'payer',
				'type'        => 'select',
				'id_suffix'   => 'payer',
				'label'       => __( 'Courier Service Payer', 'shipbg-for-woocommerce' ),
				'default'     => 'RECIPIENT',
				'options'     => array(
					'SENDER'    => __( 'Изпращач (SENDER)', 'shipbg-for-woocommerce' ),
					'RECIPIENT' => __( 'Получател (RECIPIENT)', 'shipbg-for-woocommerce' ),
				),
				'description' => __( 'Who pays the shipping fee (courierServicePayer).', 'shipbg-for-woocommerce' ),
			),
			array(
				'key'         => 'cod_payer',
				'type'        => 'select',
				'id_suffix'   => 'cod-payer',
				'label'       => __( 'COD Fee Payer', 'shipbg-for-woocommerce' ),
				'default'     => 'RECIPIENT',
				'options'     => array(
					'SENDER'    => __( 'Изпращач (SENDER)', 'shipbg-for-woocommerce' ),
					'RECIPIENT' => __( 'Получател (RECIPIENT)', 'shipbg-for-woocommerce' ),
				),
				'description' => __( 'Who pays the cash-on-delivery commission (codPayer). Separate from the courier service fee.', 'shipbg-for-woocommerce' ),
			),
			array(
				'key'         => 'declared_value_payer',
				'type'        => 'select',
				'id_suffix'   => 'declared-value-payer',
				'label'       => __( 'Insurance Payer', 'shipbg-for-woocommerce' ),
				'default'     => 'RECIPIENT',
				'options'     => array(
					'SENDER'    => __( 'Изпращач (SENDER)', 'shipbg-for-woocommerce' ),
					'RECIPIENT' => __( 'Получател (RECIPIENT)', 'shipbg-for-woocommerce' ),
				),
				'description' => __( 'Who pays the declared-value (insurance) premium (declaredValuePayer).', 'shipbg-for-woocommerce' ),
			),
			array(
				'key'         => 'send_from',
				'type'        => 'select',
				'id_suffix'   => 'send-from',
				'label'       => __( 'Send From', 'shipbg-for-woocommerce' ),
				'default'     => 'address',
				'input_class' => 'shipbg-setting-field shipbg-speedy-send-from',
				'options'     => array(
					'address' => __( 'Address (courier pickup)', 'shipbg-for-woocommerce' ),
					'office'  => __( 'Office (drop off)', 'shipbg-for-woocommerce' ),
				),
				'description' => __( 'Choose whether parcels are picked up from your address or dropped off at a Speedy office.', 'shipbg-for-woocommerce' ),
			),
			array(
				'type'         => 'conditional_group',
				'depends_on'   => 'send_from',
				'show_when'    => 'office',
				'container_id' => 'office-row',
				'children'     => array(
					array(
						'key'               => 'sender_office_id',
						'type'              => 'office_search',
						'id_suffix'         => 'default-office',
						'label'             => __( 'Sender Office', 'shipbg-for-woocommerce' ),
						'search_class'      => 'shipbg-speedy-default-office shipbg-speedy-sender-office',
						'data_selected_key' => 'sender_office_id',
						'search_style'      => 'min-width: 300px;',
						'description'       => __( 'Override the sender office for Speedy shipments. Leave blank to use the main sender office above.', 'shipbg-for-woocommerce' ),
						'error_class'       => 'shipbg-speedy-default-office-error',
					),
				),
			),
			array(
				'key'       => 'cod_processing_type',
				'type'      => 'select',
				'id_suffix' => 'cod-processing-type',
				'label'     => __( 'COD Processing Type', 'shipbg-for-woocommerce' ),
				'default'   => 'CASH',
				'options'   => array(
					'CASH'                  => __( 'Cash on delivery', 'shipbg-for-woocommerce' ),
					'POSTAL_MONEY_TRANSFER' => __( 'Postal money transfer', 'shipbg-for-woocommerce' ),
				),
			),
			array(
				'key'       => 'obp_option',
				'type'      => 'select',
				'id_suffix' => 'obp-option',
				'label'     => __( 'Pay After', 'shipbg-for-woocommerce' ),
				'default'   => '',
				'options'   => array(
					''     => __( 'None', 'shipbg-for-woocommerce' ),
					'OPEN' => __( 'Inspect before paying', 'shipbg-for-woocommerce' ),
					'TEST' => __( 'Test before paying', 'shipbg-for-woocommerce' ),
				),
			),
			array(
				'type'            => 'conditional_group',
				'depends_on'      => 'obp_option',
				'show_when_not'   => '',
				'container_id'    => 'obp-sub-fields',
				'container_style' => 'display: none; padding: 0 12px;',
				'children'        => array(
					array(
						'key'       => 'obp_only_cod',
						'type'      => 'select',
						'id_suffix' => 'obp-only-cod',
						'label'     => __( 'Pay After only for COD', 'shipbg-for-woocommerce' ),
						'default'   => '1',
						'options'   => array(
							'1' => __( 'Yes', 'shipbg-for-woocommerce' ),
							'0' => __( 'No', 'shipbg-for-woocommerce' ),
						),
					),
					array(
						'key'       => 'obp_return_payer',
						'type'      => 'select',
						'id_suffix' => 'obp-return-payer',
						'label'     => __( 'Return Payer (Pay After)', 'shipbg-for-woocommerce' ),
						'default'   => 'RECIPIENT',
						'options'   => array(
							'SENDER'    => __( 'Изпращач (SENDER)', 'shipbg-for-woocommerce' ),
							'RECIPIENT' => __( 'Получател (RECIPIENT)', 'shipbg-for-woocommerce' ),
						),
					),
					array(
						'key'     => 'obp_return_service_id',
						'type'    => 'select',
						'label'   => __( 'Return Service', 'shipbg-for-woocommerce' ),
						'default' => '505',
						'options' => array(
							'505' => __( 'Standard 24h (505)', 'shipbg-for-woocommerce' ),
							'501' => __( 'Economy (501)', 'shipbg-for-woocommerce' ),
						),
					),
				),
			),
			array(
				'key'          => 'include_shipping_price',
				'type'         => 'checkbox',
				'id_suffix'    => 'include-shipping-price',
				'label'        => __( 'Include Shipping in COD', 'shipbg-for-woocommerce' ),
				'default'      => '0',
				'label_inline' => __( 'Include shipping cost in COD amount', 'shipbg-for-woocommerce' ),
			),
			array(
				'key'          => 'saturday_delivery',
				'type'         => 'checkbox',
				'id_suffix'    => 'saturday-delivery',
				'label'        => __( 'Saturday Delivery', 'shipbg-for-woocommerce' ),
				'default'      => '0',
				'label_inline' => __( 'Enable Saturday delivery', 'shipbg-for-woocommerce' ),
			),
			array(
				'key'          => 'card_payment_forbidden',
				'type'         => 'checkbox',
				'id_suffix'    => 'card-payment-forbidden',
				'label'        => __( 'Forbid card payment at delivery', 'shipbg-for-woocommerce' ),
				'default'      => '0',
				'label_inline' => __( 'Recipient must pay COD in cash only (no card).', 'shipbg-for-woocommerce' ),
			),
			array(
				'key'          => 'delivery_to_floor',
				'type'         => 'checkbox',
				'id_suffix'    => 'delivery-to-floor',
				'label'        => __( 'Delivery to floor', 'shipbg-for-woocommerce' ),
				'default'      => '0',
				'label_inline' => __( 'Request delivery to the recipient\'s floor (surcharge applies).', 'shipbg-for-woocommerce' ),
			),
			array(
				'key'         => 'sender_email',
				'type'        => 'text',
				'id_suffix'   => 'sender-email',
				'label'       => __( 'Sender email for notifications', 'shipbg-for-woocommerce' ),
				'input_class' => 'regular-text shipbg-setting-field',
				'placeholder' => 'shop@example.com',
				'description' => __( 'Speedy will send shipment notifications to this email.', 'shipbg-for-woocommerce' ),
			),
			array(
				'key'          => 'declared_value_enabled',
				'type'         => 'checkbox',
				'id_suffix'    => 'declared-value-enabled',
				'label'        => __( 'Declared Value Enabled', 'shipbg-for-woocommerce' ),
				'default'      => '0',
				'label_inline' => __( 'Include declared value in shipments', 'shipbg-for-woocommerce' ),
			),
			array(
				'key'          => 'fragile_enabled',
				'type'         => 'checkbox',
				'id_suffix'    => 'fragile-enabled',
				'label'        => __( 'Fragile Label', 'shipbg-for-woocommerce' ),
				'default'      => '0',
				'label_inline' => __( 'Mark shipments as fragile', 'shipbg-for-woocommerce' ),
			),
			array(
				'key'     => 'default_package_type',
				'type'    => 'select',
				'label'   => __( 'Default Package Type', 'shipbg-for-woocommerce' ),
				'default' => 'BOX',
				'options' => array(
					'BOX'      => __( 'Box', 'shipbg-for-woocommerce' ),
					'ENVELOPE' => __( 'Envelope', 'shipbg-for-woocommerce' ),
					'PALLET'   => __( 'Pallet', 'shipbg-for-woocommerce' ),
				),
			),
			array(
				'key'       => 'label_paper_size',
				'type'      => 'select',
				'id_suffix' => 'label-paper-size',
				'label'     => __( 'Label Paper Size', 'shipbg-for-woocommerce' ),
				'default'   => 'A4',
				'options'   => array(
					'A4'      => 'A4',
					'A6'      => 'A6',
					'A4_4xA6' => 'A4_4xA6',
				),
			),
		);
	}

	/**
	 * Econt carrier field schema.
	 *
	 * @return array<int, array<string, mixed>> Field definitions.
	 */
	private static function econt_fields(): array {
		return array(
			array(
				'key'       => 'payment_side',
				'type'      => 'select',
				'id_suffix' => 'payment-side',
				'label'     => __( 'Payment Side', 'shipbg-for-woocommerce' ),
				'default'   => 'RECEIVER',
				'options'   => array(
					'SENDER'   => __( 'Sender pays', 'shipbg-for-woocommerce' ),
					'RECEIVER' => __( 'Receiver pays', 'shipbg-for-woocommerce' ),
				),
			),
			array(
				'key'         => 'send_from',
				'type'        => 'select',
				'id_suffix'   => 'send-from',
				'label'       => __( 'Send From', 'shipbg-for-woocommerce' ),
				'default'     => 'address',
				'input_class' => 'shipbg-setting-field shipbg-econt-send-from',
				'options'     => array(
					'address' => __( 'Address (courier pickup)', 'shipbg-for-woocommerce' ),
					'office'  => __( 'Office (drop off)', 'shipbg-for-woocommerce' ),
				),
				'description' => __( 'Choose whether parcels are picked up from your address or dropped off at an Econt office.', 'shipbg-for-woocommerce' ),
			),
			array(
				'type'            => 'conditional_group',
				'depends_on'      => 'send_from',
				'show_when'       => 'office',
				'container_id'    => 'office-row',
				'container_class' => 'shipbg-econt-office-selector',
				'container_style' => 'margin: 16px 0; padding: 12px; background: #fff; border: 1px solid #ddd; border-radius: 4px;',
				'children'        => array(
					array(
						'key'               => 'sender_office_code',
						'type'              => 'office_search',
						'id_suffix'         => 'sender-office',
						'panel_title'       => __( 'Sender Office', 'shipbg-for-woocommerce' ),
						'panel_description' => __( 'Search for Econt office by name or city.', 'shipbg-for-woocommerce' ),
						'search_class'      => 'shipbg-econt-sender-office',
						'hidden_key'        => 'sender_office_code',
						'hidden_id_suffix'  => 'sender-office-code',
						'search_style'      => 'width: 100%;',
						'error_class'       => 'shipbg-econt-offices-error',
					),
				),
			),
			array(
				'key'       => 'payment_method',
				'type'      => 'select',
				'id_suffix' => 'payment-method',
				'label'     => __( 'Payment Method', 'shipbg-for-woocommerce' ),
				'default'   => 'cash',
				'options'   => array(
					'cash'    => __( 'Cash', 'shipbg-for-woocommerce' ),
					'credit'  => __( 'Credit', 'shipbg-for-woocommerce' ),
					'voucher' => __( 'Voucher (sender only)', 'shipbg-for-woocommerce' ),
				),
			),
			array(
				'key'               => 'cod_agreement_num',
				'type'              => 'agreement_search',
				'id_suffix'         => 'cod-agreement',
				'panel_title'       => __( 'COD Agreement', 'shipbg-for-woocommerce' ),
				'panel_description' => __( 'Select COD collection agreement from your Econt profile.', 'shipbg-for-woocommerce' ),
				'search_class'      => 'shipbg-econt-cod-agreement',
				'hidden_key'        => 'cod_agreement_num',
				'hidden_id_suffix'  => 'cod-agreement-num',
				'search_style'      => 'min-width: 300px;',
				'error_class'       => 'shipbg-econt-agreements-error',
			),
			array(
				'key'       => 'pay_after',
				'type'      => 'select',
				'id_suffix' => 'pay-after',
				'label'     => __( 'Pay After', 'shipbg-for-woocommerce' ),
				'default'   => '',
				'options'   => array(
					''       => __( 'None', 'shipbg-for-woocommerce' ),
					'accept' => __( 'Inspect before paying', 'shipbg-for-woocommerce' ),
					'test'   => __( 'Test before paying', 'shipbg-for-woocommerce' ),
				),
			),
			array(
				'key'          => 'include_shipping_in_cod',
				'type'         => 'checkbox',
				'label'        => __( 'Include Shipping in COD', 'shipbg-for-woocommerce' ),
				'default'      => '1',
				'label_inline' => __( 'Include shipping cost in COD amount', 'shipbg-for-woocommerce' ),
			),
			array(
				'key'          => 'sms_notification',
				'type'         => 'checkbox',
				'label'        => __( 'SMS Notification', 'shipbg-for-woocommerce' ),
				'default'      => '0',
				'label_inline' => __( 'Send SMS to receiver', 'shipbg-for-woocommerce' ),
			),
			array(
				'key'          => 'delivery_to_floor',
				'type'         => 'checkbox',
				'label'        => __( 'Delivery to Floor', 'shipbg-for-woocommerce' ),
				'default'      => '0',
				'label_inline' => __( 'Carry the parcel up to the recipient\'s floor (surcharge applies)', 'shipbg-for-woocommerce' ),
			),
			array(
				'key'     => 'holiday_delivery_day',
				'type'    => 'select',
				'label'   => __( 'Holiday Delivery', 'shipbg-for-woocommerce' ),
				'default' => 'workday',
				'options' => array(
					'workday' => __( 'Workday', 'shipbg-for-woocommerce' ),
					'halfday' => __( 'Half-workday', 'shipbg-for-woocommerce' ),
					'holiday' => __( 'Holiday', 'shipbg-for-woocommerce' ),
				),
			),
			array(
				'key'          => 'saturday_delivery',
				'type'         => 'checkbox',
				'id_suffix'    => 'saturday-delivery',
				'label'        => __( 'Saturday Delivery', 'shipbg-for-woocommerce' ),
				'default'      => '0',
				'label_inline' => __( 'Enable Saturday delivery (surcharge applies)', 'shipbg-for-woocommerce' ),
			),
			array(
				'key'       => 'label_type',
				'type'      => 'select',
				'id_suffix' => 'label-type',
				'label'     => __( 'Label Size', 'shipbg-for-woocommerce' ),
				'default'   => 'A6',
				'options'   => array(
					'A4' => 'A4',
					'A6' => 'A6',
				),
			),
		);
	}

	/**
	 * Pigeon carrier field schema.
	 *
	 * @return array<int, array<string, mixed>> Field definitions.
	 */
	private static function pigeon_fields(): array {
		return array(
			array(
				'key'         => 'api_key',
				'type'        => 'password',
				'id_suffix'   => 'api-key',
				'label'       => __( 'API Key', 'shipbg-for-woocommerce' ),
				'description' => __( 'Your Pigeon X-API-Key from the Pigeon Express merchant portal.', 'shipbg-for-woocommerce' ),
			),
			array(
				'key'         => 'api_secret',
				'type'        => 'password',
				'id_suffix'   => 'api-secret',
				'label'       => __( 'API Secret', 'shipbg-for-woocommerce' ),
				'description' => __( 'Your Pigeon X-API-Secret from the Pigeon Express merchant portal.', 'shipbg-for-woocommerce' ),
			),
			array(
				'key'          => 'sandbox',
				'type'         => 'checkbox',
				'id_suffix'    => 'sandbox',
				'label'        => __( 'Sandbox Mode', 'shipbg-for-woocommerce' ),
				'default'      => '0',
				'label_inline' => __( 'Use the Pigeon sandbox environment for testing', 'shipbg-for-woocommerce' ),
			),
			array(
				'key'         => 'service_type',
				'type'        => 'select',
				'id_suffix'   => 'service-type',
				'label'       => __( 'Default Service Type', 'shipbg-for-woocommerce' ),
				'default'     => 'standard',
				'options'     => array(
					'standard' => __( 'Standard', 'shipbg-for-woocommerce' ),
					'express'  => __( 'Express (requires contract)', 'shipbg-for-woocommerce' ),
				),
				'description' => __( 'Express delivery requires a separate contract with Pigeon.', 'shipbg-for-woocommerce' ),
			),
			array(
				'key'         => 'who_pays',
				'type'        => 'select',
				'id_suffix'   => 'who-pays',
				'label'       => __( 'Who Pays', 'shipbg-for-woocommerce' ),
				'default'     => 'sender',
				'options'     => array(
					'sender'   => __( 'Sender', 'shipbg-for-woocommerce' ),
					'receiver' => __( 'Receiver', 'shipbg-for-woocommerce' ),
				),
				'description' => __( 'Who pays the courier service fee.', 'shipbg-for-woocommerce' ),
			),
		);
	}
}
