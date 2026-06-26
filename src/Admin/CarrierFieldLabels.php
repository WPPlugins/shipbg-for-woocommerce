<?php
/**
 * Carrier field label catalog.
 *
 * @package ShipBG\WooCommerce\Admin
 */

declare(strict_types=1);

namespace ShipBG\WooCommerce\Admin;

/**
 * Single catalog mapping stable schema keys to translated, human-readable
 * labels. The backend ships structure (keys); this file owns presentation.
 * A miss returns the raw key so an untranslated field is visible, never blank.
 */
final class CarrierFieldLabels {

	/**
	 * Returns the full catalog of schema-key → translated-label pairs.
	 *
	 * @return array<string, string>
	 */
	private static function map(): array {
		return array(
			'econt.sender_office'                   => __( 'Sender Office', 'shipbg-for-woocommerce' ),
			'econt.sender_office.desc'              => __( 'The Econt office you hand parcels in at. Shown only when Send From is set to Office.', 'shipbg-for-woocommerce' ),
			'econt.receiver_office'                 => __( 'Receiver Office', 'shipbg-for-woocommerce' ),
			'econt.send_from'                       => __( 'Send From', 'shipbg-for-woocommerce' ),
			'econt.send_from.address'               => __( 'Address (courier pickup)', 'shipbg-for-woocommerce' ),
			'econt.send_from.office'                => __( 'Office (drop-off)', 'shipbg-for-woocommerce' ),
			'econt.send_from.desc'                  => __( 'Where Econt collects the parcel — courier pickup from your address, or you drop it at an Econt office.', 'shipbg-for-woocommerce' ),
			'econt.payment_side'                    => __( 'Shipping payer', 'shipbg-for-woocommerce' ),
			'econt.payment_side.SENDER'             => __( 'Sender (you pay)', 'shipbg-for-woocommerce' ),
			'econt.payment_side.RECEIVER'           => __( 'Recipient (client pays)', 'shipbg-for-woocommerce' ),
			'econt.payment_side.desc'               => __( 'Who pays the courier charge — you or the customer.', 'shipbg-for-woocommerce' ),
			'econt.payment_method'                  => __( 'Payment Method', 'shipbg-for-woocommerce' ),
			'econt.payment_method.cash'             => __( 'Cash', 'shipbg-for-woocommerce' ),
			'econt.payment_method.credit'           => __( 'Credit', 'shipbg-for-woocommerce' ),
			'econt.payment_method.voucher'          => __( 'Voucher (sender only)', 'shipbg-for-woocommerce' ),
			'econt.payment_method.empty'            => __( 'None', 'shipbg-for-woocommerce' ),
			'econt.payment_method.desc'             => __( 'How the courier charge is paid: cash on handover, on your Econt credit account (invoiced), or by voucher (sender only).', 'shipbg-for-woocommerce' ),
			'econt.pay_after'                       => __( 'Pay After', 'shipbg-for-woocommerce' ),
			'econt.pay_after.accept'                => __( 'Inspect before paying', 'shipbg-for-woocommerce' ),
			'econt.pay_after.test'                  => __( 'Test before paying', 'shipbg-for-woocommerce' ),
			'econt.pay_after.empty'                 => __( 'None', 'shipbg-for-woocommerce' ),
			'econt.pay_after.desc'                  => __( 'Let the recipient open or test the contents before paying. Leave None for normal delivery.', 'shipbg-for-woocommerce' ),
			'econt.cod_agreement_num'               => __( 'COD Agreement Number', 'shipbg-for-woocommerce' ),
			'econt.cod_agreement_num.empty'         => __( 'None', 'shipbg-for-woocommerce' ),
			'econt.cod_agreement_num.desc'          => __( 'Your Econt COD agreement that cash-on-delivery payouts settle against.', 'shipbg-for-woocommerce' ),
			'econt.include_shipping_in_cod'         => __( 'Include shipping price in COD', 'shipbg-for-woocommerce' ),
			'econt.include_shipping_in_cod.desc'    => __( 'Add the shipping charge on top of the COD amount collected from the recipient.', 'shipbg-for-woocommerce' ),
			'econt.sms_notification'                => __( 'Notify recipient by SMS', 'shipbg-for-woocommerce' ),
			'econt.sms_notification.desc'           => __( 'Econt sends the recipient an SMS with delivery details.', 'shipbg-for-woocommerce' ),
			'econt.delivery_to_floor'               => __( 'Delivery to floor', 'shipbg-for-woocommerce' ),
			'econt.delivery_to_floor.desc'          => __( 'Ask the courier to carry the parcel to the recipient\'s floor (surcharge may apply).', 'shipbg-for-woocommerce' ),
			'econt.send_date'                       => __( 'Send date', 'shipbg-for-woocommerce' ),
			'econt.send_date.desc'                  => __( 'Shipment handover date. Leave empty unless Econt asks you to choose a delivery day.', 'shipbg-for-woocommerce' ),
			'econt.delivery_time'                   => __( 'Delivery Time Window', 'shipbg-for-woocommerce' ),
			'econt.delivery_time.desc'              => __( 'Preferred delivery date and time for this shipment.', 'shipbg-for-woocommerce' ),
			'econt.partial_delivery'                => __( 'Allow partial delivery', 'shipbg-for-woocommerce' ),
			'econt.partial_delivery.desc'           => __( 'Let the recipient accept only part of a multi-item shipment.', 'shipbg-for-woocommerce' ),
			'econt.saturday_delivery'               => __( 'Saturday delivery', 'shipbg-for-woocommerce' ),
			'econt.saturday_delivery.desc'          => __( 'Request Saturday delivery where Econt offers it (surcharge may apply).', 'shipbg-for-woocommerce' ),
			'econt.holiday_delivery_day'            => __( 'Holiday Delivery', 'shipbg-for-woocommerce' ),
			'econt.holiday_delivery_day.workday'    => __( 'Workday', 'shipbg-for-woocommerce' ),
			'econt.holiday_delivery_day.halfday'    => __( 'Half-workday', 'shipbg-for-woocommerce' ),
			'econt.holiday_delivery_day.holiday'    => __( 'Holiday', 'shipbg-for-woocommerce' ),
			'econt.holiday_delivery_day.empty'      => __( 'None', 'shipbg-for-woocommerce' ),
			'econt.holiday_delivery_day.desc'       => __( 'Which kind of day the recipient prefers for delivery.', 'shipbg-for-woocommerce' ),
			'econt.label_type'                      => __( 'Label size', 'shipbg-for-woocommerce' ),
			'econt.label_type.A4'                   => __( 'A4', 'shipbg-for-woocommerce' ),
			'econt.label_type.A6'                   => __( 'A6', 'shipbg-for-woocommerce' ),
			'econt.label_type.desc'                 => __( 'Paper size for the printed Econt label — A4 sheet or A6 thermal.', 'shipbg-for-woocommerce' ),
			'speedy.send_from'                      => __( 'Send From', 'shipbg-for-woocommerce' ),
			'speedy.send_from.address'              => __( 'Address (courier pickup)', 'shipbg-for-woocommerce' ),
			'speedy.send_from.office'               => __( 'Office (drop-off)', 'shipbg-for-woocommerce' ),
			'speedy.send_from.desc'                 => __( 'Where Speedy collects the parcel — courier pickup from your address, or you drop it at a Speedy office.', 'shipbg-for-woocommerce' ),
			'speedy.sender_office_id'               => __( 'Sender Office', 'shipbg-for-woocommerce' ),
			'speedy.sender_office_id.desc'          => __( 'The Speedy office you drop parcels at. Used when Send From is set to Office.', 'shipbg-for-woocommerce' ),
			'speedy.sender_email'                   => __( 'Sender email for notifications', 'shipbg-for-woocommerce' ),
			'speedy.sender_email.desc'              => __( 'Speedy sends shipment status notifications to this email (e.g. tracking updates). Leave empty to use your sender address email.', 'shipbg-for-woocommerce' ),
			'speedy.open_before_payment'            => __( 'Pay After', 'shipbg-for-woocommerce' ),
			'speedy.open_before_payment.OPEN'       => __( 'Inspect before paying', 'shipbg-for-woocommerce' ),
			'speedy.open_before_payment.TEST'       => __( 'Test before paying', 'shipbg-for-woocommerce' ),
			'speedy.open_before_payment.empty'      => __( 'None', 'shipbg-for-woocommerce' ),
			'speedy.open_before_payment.desc'       => __( 'Let the recipient open or test the contents before paying. Leave None for normal delivery.', 'shipbg-for-woocommerce' ),
			'speedy.payer'                          => __( 'Shipping payer', 'shipbg-for-woocommerce' ),
			'speedy.payer.SENDER'                   => __( 'Sender (you pay)', 'shipbg-for-woocommerce' ),
			'speedy.payer.RECIPIENT'                => __( 'Recipient (client pays)', 'shipbg-for-woocommerce' ),
			'speedy.payer.desc'                     => __( 'Who pays the courier (shipping) charge — you or the customer.', 'shipbg-for-woocommerce' ),
			'speedy.cod_payer'                      => __( 'COD Fee Payer', 'shipbg-for-woocommerce' ),
			'speedy.cod_payer.SENDER'               => __( 'Sender (you pay)', 'shipbg-for-woocommerce' ),
			'speedy.cod_payer.RECIPIENT'            => __( 'Recipient (client pays)', 'shipbg-for-woocommerce' ),
			'speedy.cod_payer.desc'                 => __( 'Who pays Speedy\'s cash-on-delivery handling fee — you or the customer.', 'shipbg-for-woocommerce' ),
			'speedy.declared_value_payer'           => __( 'Insurance Payer', 'shipbg-for-woocommerce' ),
			'speedy.declared_value_payer.SENDER'    => __( 'Sender (you pay)', 'shipbg-for-woocommerce' ),
			'speedy.declared_value_payer.RECIPIENT' => __( 'Recipient (client pays)', 'shipbg-for-woocommerce' ),
			'speedy.declared_value_payer.desc'      => __( 'Who pays the insurance (declared value) premium — you or the customer.', 'shipbg-for-woocommerce' ),
			'speedy.declared_value_enabled'         => __( 'Declared value (insurance)', 'shipbg-for-woocommerce' ),
			'sameday.declared_value_enabled'        => __( 'Declared value (insurance)', 'shipbg-for-woocommerce' ),
			'sameday.declared_value_enabled.desc'   => __( 'Include the order value as insured value in Sameday quotes and shipments. The insurance premium is priced into checkout and metabox rates alike.', 'shipbg-for-woocommerce' ),
			'speedy.declared_value_enabled.desc'    => __( 'Include the order goods value as Speedy declared value (insurance). The insurance premium is added to both checkout quotes and shipment prices.', 'shipbg-for-woocommerce' ),
			'speedy.cod_processing_type'            => __( 'COD Processing', 'shipbg-for-woocommerce' ),
			'speedy.cod_processing_type.CASH'       => __( 'Cash', 'shipbg-for-woocommerce' ),
			'speedy.cod_processing_type.POSTAL_MONEY_TRANSFER' => __( 'Postal money transfer', 'shipbg-for-woocommerce' ),
			'speedy.cod_processing_type.empty'      => __( 'None', 'shipbg-for-woocommerce' ),
			'speedy.cod_processing_type.desc'       => __( 'How Speedy pays the collected COD out to you: cash or postal money transfer. Leave None for your account default.', 'shipbg-for-woocommerce' ),
			'speedy.package_type'                   => __( 'Package Type', 'shipbg-for-woocommerce' ),
			'speedy.package_type.BOX'               => __( 'Box', 'shipbg-for-woocommerce' ),
			'speedy.package_type.ENVELOPE'          => __( 'Envelope', 'shipbg-for-woocommerce' ),
			'speedy.package_type.PALLET'            => __( 'Pallet', 'shipbg-for-woocommerce' ),
			'speedy.package_type.desc'              => __( 'Packaging type declared to Speedy.', 'shipbg-for-woocommerce' ),
			'speedy.saturday_delivery'              => __( 'Saturday delivery', 'shipbg-for-woocommerce' ),
			'speedy.saturday_delivery.desc'         => __( 'Request Saturday delivery where Speedy offers it (surcharge may apply).', 'shipbg-for-woocommerce' ),
			'speedy.include_shipping_price'         => __( 'Include shipping price in COD', 'shipbg-for-woocommerce' ),
			'speedy.include_shipping_price.desc'    => __( 'Add the shipping charge on top of the COD amount collected from the recipient.', 'shipbg-for-woocommerce' ),
			'speedy.card_payment_forbidden'         => __( 'Forbid card payment', 'shipbg-for-woocommerce' ),
			'speedy.card_payment_forbidden.desc'    => __( 'Block the recipient from paying COD by card — cash only.', 'shipbg-for-woocommerce' ),
			'speedy.delivery_to_floor'              => __( 'Delivery to floor', 'shipbg-for-woocommerce' ),
			'speedy.delivery_to_floor.desc'         => __( 'Ask the courier to carry the parcel to the recipient\'s floor (surcharge may apply).', 'shipbg-for-woocommerce' ),
			'speedy.fixed_time_delivery'            => __( 'Fixed time delivery', 'shipbg-for-woocommerce' ),
			'speedy.fixed_time_delivery.desc'       => __( 'Request delivery within a fixed time slot (per Speedy\'s allowed windows).', 'shipbg-for-woocommerce' ),
			'speedy.fragile'                        => __( 'Fragile', 'shipbg-for-woocommerce' ),
			'speedy.fragile.desc'                   => __( 'Mark the parcel as fragile for careful handling.', 'shipbg-for-woocommerce' ),
			'speedy.ref1'                           => __( 'Order Reference (ref1)', 'shipbg-for-woocommerce' ),
			'speedy.ref1.desc'                      => __( 'Your own reference, printed on the Speedy label and shown in tracking.', 'shipbg-for-woocommerce' ),
			'speedy.parcels'                        => __( 'Multi-parcel breakdown', 'shipbg-for-woocommerce' ),
			'speedy.parcels.desc'                   => __( 'Split the shipment into multiple parcels with individual weights and sizes.', 'shipbg-for-woocommerce' ),
			'speedy.paper_size'                     => __( 'Label size', 'shipbg-for-woocommerce' ),
			'speedy.paper_size.A4'                  => __( 'A4', 'shipbg-for-woocommerce' ),
			'speedy.paper_size.A6'                  => __( 'A6', 'shipbg-for-woocommerce' ),
			'speedy.paper_size.A4_4xA6'             => __( 'A4 (4×A6)', 'shipbg-for-woocommerce' ),
			'speedy.paper_size.desc'                => __( 'Paper size for the printed Speedy label.', 'shipbg-for-woocommerce' ),
			'postone.content'                       => __( 'Shipment Content', 'shipbg-for-woocommerce' ),
			'postone.content.desc'                  => __( 'Free-text description of the contents for customs.', 'shipbg-for-woocommerce' ),
			'postone.hs_code'                       => __( 'HS Tariff Code', 'shipbg-for-woocommerce' ),
			'postone.hs_code.desc'                  => __( 'Default HS tariff code classifying the goods for customs.', 'shipbg-for-woocommerce' ),
			'postone.priority'                      => __( 'Priority', 'shipbg-for-woocommerce' ),
			'postone.priority.E'                    => __( 'Express', 'shipbg-for-woocommerce' ),
			'postone.priority.F'                    => __( 'Economy', 'shipbg-for-woocommerce' ),
			'postone.priority.desc'                 => __( 'Service speed — Express or Economy.', 'shipbg-for-woocommerce' ),
			'postone.country_origin'                => __( 'Country of Origin', 'shipbg-for-woocommerce' ),
			'postone.country_origin.desc'           => __( 'Country where the goods were produced, for customs.', 'shipbg-for-woocommerce' ),
			'postone.insurance'                     => __( 'Declared value (insurance)', 'shipbg-for-woocommerce' ),
			'postone.insurance.desc'                => __( 'Insure the shipment for its declared value.', 'shipbg-for-woocommerce' ),
			'postone.sending_method'                => __( 'Manifest Sending Method', 'shipbg-for-woocommerce' ),
			'postone.sending_method.1'              => __( 'Courier pickup', 'shipbg-for-woocommerce' ),
			'postone.sending_method.2'              => __( 'Drop-off at office', 'shipbg-for-woocommerce' ),
			'postone.sending_method.desc'           => __( 'How parcels reach PostOne — courier pickup or drop-off at an office.', 'shipbg-for-woocommerce' ),
			'postone.regulated_goods'               => __( 'Regulated Goods', 'shipbg-for-woocommerce' ),
			'postone.regulated_goods.LQ'            => __( 'LQ — Liquids & Gels (non-flammable)', 'shipbg-for-woocommerce' ),
			'postone.regulated_goods.FL'            => __( 'FL — Flammable liquids', 'shipbg-for-woocommerce' ),
			'postone.regulated_goods.BN'            => __( 'BN — Batteries (non-lithium)', 'shipbg-for-woocommerce' ),
			'postone.regulated_goods.BL'            => __( 'BL — Batteries (lithium)', 'shipbg-for-woocommerce' ),
			'postone.regulated_goods.AE'            => __( 'AE — Aerosols', 'shipbg-for-woocommerce' ),
			'postone.regulated_goods.empty'         => __( '— None —', 'shipbg-for-woocommerce' ),
			'postone.regulated_goods.desc'          => __( 'Dangerous-goods class, if any. Leave None for normal goods.', 'shipbg-for-woocommerce' ),
			'postone.notify_receiver'               => __( 'Notify recipient by SMS', 'shipbg-for-woocommerce' ),
			'postone.notify_receiver.desc'          => __( 'PostOne notifies the recipient about the shipment.', 'shipbg-for-woocommerce' ),
			'postone.currency'                      => __( 'Unit Value Currency', 'shipbg-for-woocommerce' ),
			'postone.currency.BGN'                  => __( 'BGN', 'shipbg-for-woocommerce' ),
			'postone.currency.EUR'                  => __( 'EUR', 'shipbg-for-woocommerce' ),
			'postone.currency.USD'                  => __( 'USD', 'shipbg-for-woocommerce' ),
			'postone.currency.GBP'                  => __( 'GBP', 'shipbg-for-woocommerce' ),
			'postone.currency.CHF'                  => __( 'CHF', 'shipbg-for-woocommerce' ),
			'postone.currency.JPY'                  => __( 'JPY', 'shipbg-for-woocommerce' ),
			'postone.currency.RUB'                  => __( 'RUB', 'shipbg-for-woocommerce' ),
			'postone.currency.desc'                 => __( 'Currency of the declared item value in customs data.', 'shipbg-for-woocommerce' ),
			'postone.goods_type'                    => __( 'Goods Type', 'shipbg-for-woocommerce' ),
			'postone.goods_type.GOODS'              => __( 'Goods', 'shipbg-for-woocommerce' ),
			'postone.goods_type.SAMPLE'             => __( 'Sample', 'shipbg-for-woocommerce' ),
			'postone.goods_type.DOCUMENTS'          => __( 'Documents', 'shipbg-for-woocommerce' ),
			'postone.goods_type.GIFT'               => __( 'Gift', 'shipbg-for-woocommerce' ),
			'postone.goods_type.desc'               => __( 'Customs category of the shipment contents.', 'shipbg-for-woocommerce' ),
			'postone.terms_of_delivery'             => __( 'Terms of Delivery', 'shipbg-for-woocommerce' ),
			'postone.terms_of_delivery.DAP'         => __( 'DAP (Delivered at Place)', 'shipbg-for-woocommerce' ),
			'postone.terms_of_delivery.DDP'         => __( 'DDP (Delivered Duty Paid)', 'shipbg-for-woocommerce' ),
			'postone.terms_of_delivery.EXW'         => __( 'EXW (Ex Works)', 'shipbg-for-woocommerce' ),
			'postone.terms_of_delivery.FCA'         => __( 'FCA (Free Carrier)', 'shipbg-for-woocommerce' ),
			'postone.terms_of_delivery.FAS'         => __( 'FAS (Free Alongside Ship)', 'shipbg-for-woocommerce' ),
			'postone.terms_of_delivery.FOB'         => __( 'FOB (Free on Board)', 'shipbg-for-woocommerce' ),
			'postone.terms_of_delivery.CFR'         => __( 'CFR (Cost and Freight)', 'shipbg-for-woocommerce' ),
			'postone.terms_of_delivery.CIF'         => __( 'CIF (Cost, Insurance & Freight)', 'shipbg-for-woocommerce' ),
			'postone.terms_of_delivery.CPT'         => __( 'CPT (Carriage Paid To)', 'shipbg-for-woocommerce' ),
			'postone.terms_of_delivery.CIP'         => __( 'CIP (Carriage & Insurance Paid)', 'shipbg-for-woocommerce' ),
			'postone.terms_of_delivery.DAT'         => __( 'DAT (Delivered at Terminal)', 'shipbg-for-woocommerce' ),
			'postone.terms_of_delivery.desc'        => __( 'Incoterms rule for who pays duties and taxes.', 'shipbg-for-woocommerce' ),
			'postone.local_vat_number'              => __( 'Local VAT Number', 'shipbg-for-woocommerce' ),
			'postone.local_vat_number.desc'         => __( 'Your VAT number, sent in customs data for international shipments.', 'shipbg-for-woocommerce' ),
			'postone.receiver_vat_number'           => __( 'Receiver VAT Number', 'shipbg-for-woocommerce' ),
			'postone.receiver_vat_number.desc'      => __( 'The recipient\'s VAT number, when customs requires it.', 'shipbg-for-woocommerce' ),
			'pigeon.service_type'                   => __( 'Service Type', 'shipbg-for-woocommerce' ),
			'pigeon.service_type.standard'          => __( 'Standard', 'shipbg-for-woocommerce' ),
			'pigeon.service_type.express'           => __( 'Express (requires contract)', 'shipbg-for-woocommerce' ),
			'pigeon.service_type.desc'              => __( 'Pigeon service level — Express requires a contract.', 'shipbg-for-woocommerce' ),
			'pigeon.who_pays'                       => __( 'Shipping payer', 'shipbg-for-woocommerce' ),
			'pigeon.who_pays.sender'                => __( 'Sender (you pay)', 'shipbg-for-woocommerce' ),
			'pigeon.who_pays.receiver'              => __( 'Recipient (client pays)', 'shipbg-for-woocommerce' ),
			'pigeon.who_pays.desc'                  => __( 'Who pays the courier charge — you or the customer.', 'shipbg-for-woocommerce' ),
			'pigeon.pay_after'                      => __( 'Pay After', 'shipbg-for-woocommerce' ),
			'pigeon.pay_after.accept'               => __( 'Inspect before paying', 'shipbg-for-woocommerce' ),
			'pigeon.pay_after.test'                 => __( 'Test before paying', 'shipbg-for-woocommerce' ),
			'pigeon.pay_after.empty'                => __( 'None', 'shipbg-for-woocommerce' ),
			'pigeon.pay_after.desc'                 => __( 'Let the recipient open or test the contents before paying. Leave None for normal delivery.', 'shipbg-for-woocommerce' ),
			'pigeon.declared_value_enabled'         => __( 'Declared value (insurance)', 'shipbg-for-woocommerce' ),
			'pigeon.declared_value_enabled.desc'    => __( 'Insure the shipment for the order value. Pigeon adds an insurance premium to the rate.', 'shipbg-for-woocommerce' ),
			'pigeon.return_at_my_expense'           => __( 'Return at my expense', 'shipbg-for-woocommerce' ),
			'pigeon.return_at_my_expense.desc'      => __( 'If the parcel is returned, you cover the return shipping cost.', 'shipbg-for-woocommerce' ),
			'pigeon.service_codes'                  => __( 'Additional Services', 'shipbg-for-woocommerce' ),
			'pigeon.service_codes.desc'             => __( 'Extra Pigeon services to add to the shipment.', 'shipbg-for-woocommerce' ),
			'boxnow.payment_mode'                   => __( 'Default Payment Mode', 'shipbg-for-woocommerce' ),
			'boxnow.payment_mode.prepaid'           => __( 'Prepaid (sender pays)', 'shipbg-for-woocommerce' ),
			'boxnow.payment_mode.cod'               => __( 'Cash on delivery', 'shipbg-for-woocommerce' ),
			'boxnow.payment_mode.desc'              => __( 'Cash on delivery tells BoxNow to collect payment at the locker. COD requires a COD-eligible BoxNow account — contact BoxNow to enable it first.', 'shipbg-for-woocommerce' ),
			'boxnow.parcel_size'                    => __( 'Default Parcel Size', 'shipbg-for-woocommerce' ),
			'boxnow.parcel_size.1'                  => __( 'Small — 8×45×60 cm', 'shipbg-for-woocommerce' ),
			'boxnow.parcel_size.2'                  => __( 'Medium — 17×45×60 cm', 'shipbg-for-woocommerce' ),
			'boxnow.parcel_size.3'                  => __( 'Large — 36×45×60 cm', 'shipbg-for-woocommerce' ),
			'boxnow.parcel_size.desc'               => __( 'Default locker compartment size to reserve (S/M/L).', 'shipbg-for-woocommerce' ),
			'boxnow.allow_return'                   => __( 'Allow Returns', 'shipbg-for-woocommerce' ),
			'boxnow.allow_return.desc'              => __( 'Allow the customer to return the parcel through the BoxNow locker network.', 'shipbg-for-woocommerce' ),
			'boxnow.notify_on_accepted_email'       => __( 'Notify recipient by email', 'shipbg-for-woocommerce' ),
			'boxnow.notify_on_accepted_email.desc'  => __( 'Email the recipient when the parcel is accepted into the BoxNow network.', 'shipbg-for-woocommerce' ),
			'boxnow.notify_on_accepted_sms'         => __( 'Notify recipient by SMS', 'shipbg-for-woocommerce' ),
			'boxnow.notify_on_accepted_sms.desc'    => __( 'SMS the recipient when the parcel is accepted into the BoxNow network.', 'shipbg-for-woocommerce' ),
		);
	}

	/**
	 * Returns the translated label for a schema key, or the key itself if unknown.
	 *
	 * @param string $key Stable dot-notation schema key (e.g. "econt.sender_office").
	 * @return string Human-readable label, or the raw key when not in the catalog.
	 */
	public static function get( string $key ): string {
		$map = self::map();

		return $map[ $key ] ?? $key;
	}

	/**
	 * Returns all catalog keys (dot-notation).
	 *
	 * Used by drift-gate tests to enumerate the catalog and verify bidirectional
	 * coverage: every key the catalog declares must correspond to a known schema
	 * field or option value, and vice versa.
	 *
	 * @return list<string>
	 */
	public static function keys(): array {
		return array_keys( self::map() );
	}
}
