<?php
/**
 * OrderShipmentService file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Services;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use ShipBG\WooCommerce\API\Client;
use ShipBG\WooCommerce\API\Exceptions\ApiException;
use ShipBG\WooCommerce\API\Exceptions\ConnectionException;
use ShipBG\WooCommerce\API\Exceptions\RateLimitException;
use ShipBG\WooCommerce\Admin\SenderSettings;
use ShipBG\WooCommerce\Core\Logger;
use ShipBG\WooCommerce\Core\Plugin;
use ShipBG\WooCommerce\Shipping\CODHandler;
use ShipBG\WooCommerce\Shipping\ServiceSelectionContract;
use ShipBG\WooCommerce\Shipping\ServiceType;

/**
 * Order shipment service.
 *
 * Handles shipment-related operations for the order metabox.
 *
 * @since 1.0.0
 */
class OrderShipmentService {

	/**
	 * Sender settings instance.
	 *
	 * @var SenderSettings
	 */
	private $sender_settings;

	/**
	 * Order address service instance.
	 *
	 * @var OrderAddressService
	 */
	private $order_address_service;

	/**
	 * Declared carrier option defaults, for callers with no form behind them.
	 *
	 * @since 1.8.5
	 * @var CarrierOptionDefaults|null
	 */
	private ?CarrierOptionDefaults $carrier_option_defaults;

	/**
	 * Constructor.
	 *
	 * @param SenderSettings             $sender_settings         Sender settings instance.
	 * @param OrderAddressService        $order_address_service   Order address service instance.
	 * @param CarrierOptionDefaults|null $carrier_option_defaults Declared carrier option defaults, when the API is reachable.
	 */
	public function __construct(
		SenderSettings $sender_settings,
		OrderAddressService $order_address_service,
		?CarrierOptionDefaults $carrier_option_defaults = null
	) {
		$this->sender_settings         = $sender_settings;
		$this->order_address_service   = $order_address_service;
		$this->carrier_option_defaults = $carrier_option_defaults;
	}

	/**
	 * Recalculate shipping for an order.
	 *
	 * @param int   $order_id  Order ID.
	 * @param array $form_data Form data from the request.
	 * @return array<string, mixed>
	 */
	public function recalculate_shipping( int $order_id, array $form_data ): array {
		return $this->quote_order( $order_id, $form_data, false );
	}

	/**
	 * Every service of the order's carrier for the metabox Service select (contract 2026-10-28).
	 *
	 * Quotes the parcel the metabox posts (`form_data`, parsed and validated
	 * exactly as Recalculate does) once and writes nothing. Priced services come
	 * first in quote order, then the services the carrier refused, disabled with
	 * its reason.
	 *
	 * @param int   $order_id  Order ID.
	 * @param array $form_data Metabox form data as posted for Recalculate.
	 * @return array{success: bool, options?: array<int, array{value: string, label: string, disabled: bool, reason: string|null}>, error?: string}
	 */
	public function service_options( int $order_id, array $form_data ): array {
		return $this->quote_order( $order_id, $form_data, true );
	}

	/**
	 * Quote the order and either apply the matching rate (recalculation) or list the carrier's services.
	 *
	 * @param int   $order_id      Order ID.
	 * @param array $form_data     Form data from the request.
	 * @param bool  $list_services List the quoted services instead of applying a rate.
	 * @return array<string, mixed>
	 */
	private function quote_order( int $order_id, array $form_data, bool $list_services ): array {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return array(
				'success' => false,
				'error'   => __( 'Order not found', 'shipbg-for-woocommerce' ),
				'type'    => 'shipbg_order_not_found',
			);
		}

		if ( 0 === count( $order->get_items() ) ) {
			return array(
				'success' => false,
				'error'   => __( 'Add products before recalculating shipping', 'shipbg-for-woocommerce' ),
				'type'    => 'shipbg_order_has_no_items',
			);
		}

		$form_data = CarrierOptionDefaults::restore_form_data( $order, $form_data );

		$posted_numbers = PostedNumbers::normalize( $form_data );
		if ( null !== $posted_numbers['error'] ) {
			return array(
				'success' => false,
				'error'   => $posted_numbers['error'],
				'type'    => 'shipbg_number_invalid',
			);
		}
		$form_data = $posted_numbers['form_data'];

		$parcel_error = self::validate_parcel_input( isset( $form_data['parcel'] ) && is_array( $form_data['parcel'] ) ? $form_data['parcel'] : array() );
		if ( null !== $parcel_error ) {
			return $parcel_error;
		}

		$root = isset( $form_data['root'] ) && is_array( $form_data['root'] ) ? $form_data['root'] : array();

		$delivery_address = $this->order_address_service->read_delivery_address( $order );
		if ( '' === trim( $delivery_address['city'] ) && '' === self::resolve_pickup_point_id( $order, $root ) ) {
			return array(
				'success' => false,
				'error'   => __( 'Set a shipping address first', 'shipbg-for-woocommerce' ),
				'type'    => 'shipbg_shipping_address_missing',
			);
		}

		$active_shipment_error = self::get_active_shipment_error( $order );
		if ( null !== $active_shipment_error ) {
			return $active_shipment_error;
		}

		$carrier_meta = isset( $root['courier'] ) && '' !== (string) $root['courier']
			? sanitize_title( (string) $root['courier'] )
			: sanitize_title( (string) $order->get_meta( '_shipbg_carrier' ) );

		$service_type_meta = isset( $root['service_type'] ) && '' !== (string) $root['service_type']
			? sanitize_text_field( (string) $root['service_type'] )
			: sanitize_text_field( (string) $order->get_meta( '_shipbg_service_type' ) );

		if ( '' === $carrier_meta || '' === $service_type_meta ) {
			return array(
				'success' => false,
				'error'   => __( 'Carrier and service type are required', 'shipbg-for-woocommerce' ),
				'type'    => 'shipbg_carrier_service_required',
			);
		}

		$pickup_point_id   = isset( $root['pickup_point_id'] ) ? sanitize_text_field( (string) $root['pickup_point_id'] ) : '';
		$pickup_point_name = isset( $root['pickup_point_name'] ) ? sanitize_text_field( (string) $root['pickup_point_name'] ) : '';

		$parcel = isset( $form_data['parcel'] ) && is_array( $form_data['parcel'] ) ? $form_data['parcel'] : array();
		$weight = isset( $parcel['weight'] ) && is_numeric( $parcel['weight'] ) ? (float) $parcel['weight'] : 0.0;
		if ( $weight <= 0 ) {
			return array(
				'success' => false,
				'error'   => __( 'Weight is required for recalculation', 'shipbg-for-woocommerce' ),
				'type'    => 'shipbg_parcel_weight_required',
			);
		}

		$auth_service = new AuthService();
		$token        = $auth_service->get_token();
		if ( empty( $token ) ) {
			return array(
				'success' => false,
				'error'   => __( 'ShipBG is not connected', 'shipbg-for-woocommerce' ),
				'type'    => 'shipbg_not_connected',
			);
		}

		try {
			$recipient_name = trim( $order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name() );
			$recipient      = array(
				'name'         => '' !== $recipient_name ? $recipient_name : trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
				'phone'        => $order->get_shipping_phone() ? $order->get_shipping_phone() : $order->get_billing_phone(),
				'city'         => $delivery_address['city'],
				'postal_code'  => $delivery_address['postcode'],
				'country_code' => $delivery_address['country'],
				'street'       => $delivery_address['address_1'],
			);

			$sender = array();

			$parcel_payload = array( 'weight' => $weight );
			// The quote must price the same N parcels the label will carry; the
			// create path already forwards the count (#381).
			if ( isset( $parcel['count'] ) && is_numeric( $parcel['count'] ) && (int) $parcel['count'] >= 1 ) {
				$parcel_payload['count'] = (int) $parcel['count'];
			}
			// Exactly what the merchant entered: a blank dimension is omitted,
			// never filled in (create reads the same projection).
			foreach ( self::project_posted_dimensions( $parcel ) as $dim => $dimension ) {
				if ( null !== $dimension ) {
					$parcel_payload[ $dim ] = $dimension;
				}
			}
			if ( isset( $parcel['description'] ) && '' !== (string) $parcel['description'] ) {
				$parcel_payload['description'] = sanitize_textarea_field( (string) $parcel['description'] );
			}

			$options = array();
			if ( isset( $form_data['options'] ) && is_array( $form_data['options'] ) ) {
				$posted_options = $form_data['options'];

				try {
					$posted_declared_value = self::parse_posted_declared_value( $posted_options );
				} catch ( InvalidMoneyException $e ) {
					return array(
						'success' => false,
						'error'   => self::declared_value_error_message(),
						'type'    => 'shipbg_declared_value_invalid',
					);
				}
				if ( null !== $posted_declared_value ) {
					$options['declared_value'] = $posted_declared_value;
				}

				try {
					$manual_cod_amount = self::parse_posted_cod_amount( $posted_options );
				} catch ( InvalidMoneyException $e ) {
					return array(
						'success' => false,
						'error'   => self::cod_amount_error_message(),
						'type'    => 'shipbg_cod_amount_invalid',
					);
				}
				if ( null !== $manual_cod_amount ) {
					$options['cod_amount_cents'] = $manual_cod_amount;
				}

				if ( isset( $posted_options['fragile'] ) ) {
					$options['fragile'] = (bool) $posted_options['fragile'];
				}

				if ( isset( $posted_options['note'] ) ) {
					$options['note'] = sanitize_text_field( (string) $posted_options['note'] );
				}
			}

			// Same rule as the cod block sent on create and the metabox payer lock:
			// anything still owed (shipping included) makes the quote cash on
			// delivery. The amount is the goods still owed; when only shipping is
			// owed it is that remainder, so the backend sees a positive COD amount.
			if ( ! isset( $options['cod_amount_cents'] ) && CODHandler::has_amount_to_collect( $order ) ) {
				$paid_amount                 = $order->get_meta( '_paid_amount', true );
				$paid                        = is_numeric( $paid_amount ) ? Money::from_store_amount( $paid_amount ) : 0;
				$shipping_total              = Money::from_store_sum( $order->get_shipping_total(), $order->get_shipping_tax() );
				$goods_owed                  = Money::from_store_amount( $order->get_total() ) - $shipping_total - $paid;
				$options['cod_amount_cents'] = $goods_owed > 0 ? $goods_owed : Money::from_store_amount( $order->get_total() ) - $paid;
			}

			// Default declared_value to the order's net total (same as
			// CreateShipmentAction) so rate-calculation triggers Speedy
			// insurance premium even when the metabox JS doesn't echo
			// declared_value back in form_data.
			if ( ! isset( $options['declared_value'] ) ) {
				$subtotal = Money::from_store_amount( $order->get_subtotal() );
				if ( $subtotal > 0 ) {
					$options['declared_value'] = $subtotal;
				}
			}

			$carrier_options = isset( $form_data['carrier_options'] ) && is_array( $form_data['carrier_options'] )
				? $form_data['carrier_options']
				: array();

			// The selected office travels in carrier_options only. `to_address`
			// is an AddressData DTO with no office field, so an office_id there
			// was silently discarded by the backend.
			if ( ! empty( $root['pickup_point_id'] ) ) {
				if ( ! isset( $carrier_options[ $carrier_meta ] ) || ! is_array( $carrier_options[ $carrier_meta ] ) ) {
					$carrier_options[ $carrier_meta ] = array();
				}
				$carrier_options[ $carrier_meta ]['pickup_point_id'] = sanitize_text_field( (string) $root['pickup_point_id'] );
			}

			$carrier_options = self::normalize_carrier_options_for_rates( $carrier_options );

			$categories       = array();
			$shipping_classes = array();
			foreach ( $order->get_items() as $item ) {
				$terms = get_the_terms( $item->get_product_id(), 'product_cat' );
				if ( $terms && ! is_wp_error( $terms ) ) {
					$categories = array_merge( $categories, wp_list_pluck( $terms, 'slug' ) );
				}

				$product = $item->get_product();
				if ( $product instanceof \WC_Product ) {
					$shipping_class = $product->get_shipping_class();
					if ( '' !== $shipping_class ) {
						$shipping_classes[] = $shipping_class;
					}
				}
			}

			$context = array(
				'calculation_source'       => 'order',
				'order_total'              => Money::from_store_amount( $order->get_subtotal() ),
				'product_categories'       => array_values( array_unique( $categories ) ),
				'product_shipping_classes' => array_values( array_unique( $shipping_classes ) ),
				'carrier_options'          => $carrier_options,
			);

			$client       = new Client( (string) \ShipBG\WooCommerce\Core\Plugin::get_api_url(), $token );
			$rate_service = new RateService( $client );

			$is_pickup_service = in_array( $service_type_meta, array( 'door_to_office', 'office_to_office' ), true );
			$rate_type         = $is_pickup_service ? 'pickup' : 'home';
			$result            = $rate_service->calculate( $sender, $recipient, ( new UnitConverter() )->convert_parcel( $parcel_payload ), $options, array( $carrier_meta ), $context );
			$rates             = isset( $result['rates'] ) && is_array( $result['rates'] ) ? $result['rates'] : array();

			if ( 0 === count( $rates ) ) {
				$error_messages = array();
				if ( isset( $result['errors'] ) && is_array( $result['errors'] ) ) {
					foreach ( $result['errors'] as $err ) {
						if ( is_array( $err ) && ! empty( $err['message'] ) ) {
							$error_messages[] = sanitize_text_field( (string) $err['message'] );
						}
					}
				}

				return array(
					'success' => false,
					'error'   => ! empty( $error_messages )
						? implode( ' ', array_unique( $error_messages ) )
						: __( 'No rates available for this destination. Check the shipping address and carrier settings.', 'shipbg-for-woocommerce' ),
					'type'    => 'shipbg_no_rates',
				);
			}

			if ( $list_services ) {
				return array(
					'success' => true,
					'options' => self::service_options_from_quote( $rates, isset( $result['errors'] ) && is_array( $result['errors'] ) ? $result['errors'] : array(), $carrier_meta, $is_pickup_service ),
				);
			}

			// From contract 2026-10-28 on the order has a carrier service: the
			// rate must be that service's (the one picked in the metabox, else the
			// one the customer paid for), never another one of the carrier.
			$wanted_service = '';
			if ( ServiceSelectionContract::lists_every_service( array( ServiceSelectionContract::VERSION_KEY => $client->last_api_version() ) ) ) {
				$wanted_service = isset( $root['service_code'] ) && '' !== (string) $root['service_code']
					? sanitize_text_field( (string) $root['service_code'] )
					: sanitize_text_field( (string) $order->get_meta( '_shipbg_service_code' ) );
			}

			$matched_rate = null;
			foreach ( $rates as $candidate_rate ) {
				if ( ! is_array( $candidate_rate ) ) {
					continue;
				}

				$candidate_carrier  = isset( $candidate_rate['carrier'] ) ? sanitize_title( (string) $candidate_rate['carrier'] ) : '';
				$candidate_delivery = isset( $candidate_rate['delivery_type'] ) ? sanitize_text_field( (string) $candidate_rate['delivery_type'] ) : '';

				// Backend rates emit canonical pickup delivery types (office /
				// locker / postbox); 'pickup_point' is only the legacy alias.
				// Match any of them so an office/locker order recalculates
				// instead of failing with "no matching rate".
				$candidate_is_pickup = in_array( $candidate_delivery, array( 'pickup_point', 'office', 'locker', 'postbox' ), true );
				$candidate_service   = isset( $candidate_rate['service_code'] ) ? (string) $candidate_rate['service_code'] : '';
				if ( $carrier_meta === $candidate_carrier && $is_pickup_service === $candidate_is_pickup && ( '' === $wanted_service || $wanted_service === $candidate_service ) ) {
					$matched_rate = $candidate_rate;
					break;
				}
			}

			if ( ! is_array( $matched_rate ) && '' !== $wanted_service ) {
				return array(
					'success' => false,
					'error'   => self::service_error_message( isset( $result['errors'] ) && is_array( $result['errors'] ) ? $result['errors'] : array(), $wanted_service ),
				);
			}

			if ( ! is_array( $matched_rate ) ) {
				return array(
					'success' => false,
					'error'   => __( 'No matching rate found for the selected carrier and service type', 'shipbg-for-woocommerce' ),
					'type'    => 'shipbg_rate_not_matched',
				);
			}

			if ( 'pickup' === $rate_type && '' === $pickup_point_id ) {
				return array(
					'success' => false,
					'error'   => __( 'Pickup point is required for this service type', 'shipbg-for-woocommerce' ),
					'type'    => 'shipbg_pickup_point_required',
				);
			}

			$selected_rate = self::normalize_selected_rate( $matched_rate );

			// A zero price is only legitimate when THIS quote carries a pricing
			// rule that produced it. The order's previous snapshot describes the
			// carrier the merchant is moving away from and must not license a
			// free rate on the new one.
			if ( $selected_rate['price'] <= 0 && array() === $selected_rate['applied_rules'] ) {
				return array(
					'success' => false,
					'error'   => __( 'Cannot recalculate to zero rate — no pricing rule applied. Check carrier account configuration.', 'shipbg-for-woocommerce' ),
					'type'    => 'shipbg_rate_zero',
				);
			}

			if ( '' === $selected_rate['account_id'] ) {
				return array(
					'success' => false,
					'error'   => __( 'The quote did not identify which carrier account priced it. Reconnect the carrier in ShipBG settings and recalculate.', 'shipbg-for-woocommerce' ),
					'type'    => 'shipbg_rate_account_missing',
				);
			}

			$metabox_settings                      = isset( $form_data['raw'] ) && is_array( $form_data['raw'] ) ? $form_data['raw'] : array();
			$metabox_settings['courier']           = $carrier_meta;
			$metabox_settings['service_type']      = $service_type_meta;
			$metabox_settings['pickup_point_id']   = 'pickup' === $rate_type ? $pickup_point_id : '';
			$metabox_settings['pickup_point_name'] = 'pickup' === $rate_type ? $pickup_point_name : '';

			$selection = array(
				'service_type'      => $service_type_meta,
				'rate_type'         => $rate_type,
				'pickup_point_id'   => $pickup_point_id,
				'pickup_point_name' => $pickup_point_name,
				'metabox_settings'  => $metabox_settings,
			);

			$current_shipping = self::get_shipbg_shipping_total_cents( $order );
			$price            = $selected_rate['price'];

			if ( $current_shipping > 0 && $price !== $current_shipping ) {
				set_transient(
					'shipbg_pending_rate_' . $order_id,
					array(
						'selected_rate' => $selected_rate,
						'selection'     => $selection,
					),
					600
				);

				return array(
					'success'            => true,
					'needs_confirmation' => true,
					'old_price'          => $current_shipping,
					'new_price'          => $price,
					'delta'              => $price - $current_shipping,
					'currency'           => $selected_rate['currency'],
					'carrier'            => $selected_rate['carrier'],
					'service_type'       => $service_type_meta,
					'payment_method'     => $order->get_payment_method(),
					'is_cod'             => CODHandler::is_cod_order( $order ),
					'order_status'       => $order->get_status(),
				);
			}

			$price_unchanged = $current_shipping > 0 && $price === $current_shipping;

			$this->apply_selected_rate( $order, $selected_rate, $selection );

			if ( ! $price_unchanged ) {
				$order->calculate_totals();
			}

			$note = self::build_applied_rate_note( $selected_rate, $selection );
			$order->add_order_note( $note );
			$order->save();

			return array(
				'success' => true,
				'message' => $price_unchanged
					? __( 'Shipping rate confirmed — no price change.', 'shipbg-for-woocommerce' )
					: $note,
			);
		} catch ( RateLimitException $e ) {
			Logger::error( 'recalculate_shipping rate limited: ' . $e->getMessage() );
			return self::rate_limit_failure( $e );
		} catch ( ConnectionException $e ) {
			Logger::error( 'recalculate_shipping timeout: ' . $e->getMessage() );
			return array(
				'success' => false,
				'error'   => __( 'Rate calculation timed out. The carrier API may be slow — try again.', 'shipbg-for-woocommerce' ),
				'type'    => self::exception_type( $e, 'shipbg_unreachable' ),
			);
		} catch ( ApiException $e ) {
			Logger::error( 'recalculate_shipping API error: ' . $e->getMessage() );
			return self::failure_from_exception( $e, 'shipbg_rate_calculation_failed' );
		} catch ( \Throwable $e ) {
			Logger::error( 'recalculate_shipping error: ' . $e->getMessage() );
			return array(
				'success' => false,
				'error'   => __( 'Unexpected error during rate calculation.', 'shipbg-for-woocommerce' ),
				'type'    => 'shipbg_rate_calculation_failed',
			);
		}
	}

	/**
	 * Service options of the order's carrier from one quote.
	 *
	 * @param array<int, mixed> $rates      Normalized quoted rates, in quote order.
	 * @param array<int, mixed> $errors     Quote errors.
	 * @param string            $carrier    Order carrier slug.
	 * @param bool              $is_pickup  Whether the order ships to a pickup point.
	 * @return array<int, array{value: string, label: string, disabled: bool, reason: string|null}>
	 */
	private static function service_options_from_quote( array $rates, array $errors, string $carrier, bool $is_pickup ): array {
		$options = array();
		foreach ( $rates as $rate ) {
			$code = is_array( $rate ) && isset( $rate['service_code'] ) ? (string) $rate['service_code'] : '';
			if ( '' === $code || isset( $options[ $code ] ) || sanitize_title( (string) ( $rate['carrier'] ?? '' ) ) !== $carrier ) {
				continue;
			}
			if ( ServiceType::is_pickup( (string) ( $rate['delivery_type'] ?? '' ) ) !== $is_pickup ) {
				continue;
			}
			$options[ $code ] = array(
				'value'    => $code,
				// The service's checkout name; the backend's service_label can be generic ("Speedy service 302").
				'label'    => isset( $rate['checkout_name'] ) && '' !== (string) $rate['checkout_name'] ? (string) $rate['checkout_name'] : (string) ( $rate['service_label'] ?? '' ),
				'disabled' => false,
				'reason'   => null,
			);
		}

		foreach ( $errors as $error ) {
			$code = is_array( $error ) && isset( $error['service_code'] ) ? (string) $error['service_code'] : '';
			if ( '' === $code || isset( $options[ $code ] ) || sanitize_title( (string) ( $error['carrier'] ?? '' ) ) !== $carrier ) {
				continue;
			}
			$options[ $code ] = array(
				'value'    => $code,
				'label'    => (string) ( $error['service_name'] ?? '' ),
				'disabled' => true,
				'reason'   => sanitize_text_field( (string) ( $error['message'] ?? '' ) ),
			);
		}

		return array_values( $options );
	}

	/**
	 * Why the order's service was not quoted: the carrier's own error for it, when it sent one.
	 *
	 * @param array<int, mixed> $errors       Quote errors.
	 * @param string            $service_code Service the order needs.
	 * @return string
	 */
	private static function service_error_message( array $errors, string $service_code ): string {
		foreach ( $errors as $error ) {
			if ( is_array( $error ) && (string) ( $error['service_code'] ?? '' ) === $service_code && ! empty( $error['message'] ) ) {
				return sanitize_text_field( (string) $error['message'] );
			}
		}

		return __( 'The carrier did not quote the service of this order. Choose another service and recalculate.', 'shipbg-for-woocommerce' );
	}

	/**
	 * Apply a previously recalculated shipping rate.
	 *
	 * @param int    $order_id          Order ID.
	 * @param string $financial_action  Financial action.
	 * @return array<string, mixed>
	 */
	public function apply_recalculated_rate( int $order_id, string $financial_action ): array {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return array(
				'success' => false,
				'error'   => __( 'Order not found', 'shipbg-for-woocommerce' ),
				'type'    => 'shipbg_order_not_found',
			);
		}

		$allowed_actions = array( 'update_total', 'absorb', 'refund', 'credit' );
		if ( ! in_array( $financial_action, $allowed_actions, true ) ) {
			return array(
				'success' => false,
				'error'   => __( 'Invalid financial action', 'shipbg-for-woocommerce' ),
				'type'    => 'shipbg_financial_action_invalid',
			);
		}

		$active_shipment_error = self::get_active_shipment_error( $order );
		if ( null !== $active_shipment_error ) {
			return $active_shipment_error;
		}

		$pending_key  = 'shipbg_pending_rate_' . $order_id;
		$pending_data = get_transient( $pending_key );

		if ( ! is_array( $pending_data ) ) {
			return array(
				'success' => false,
				'error'   => __( 'Rate expired, please recalculate again', 'shipbg-for-woocommerce' ),
				'type'    => 'shipbg_rate_expired',
			);
		}

		delete_transient( $pending_key );

		$selected_rate = isset( $pending_data['selected_rate'] ) && is_array( $pending_data['selected_rate'] )
			? self::normalize_selected_rate( $pending_data['selected_rate'] )
			: null;
		$selection     = isset( $pending_data['selection'] ) && is_array( $pending_data['selection'] )
			? $pending_data['selection']
			: array();

		if (
			null === $selected_rate
			|| '' === $selected_rate['carrier']
			|| '' === $selected_rate['account_id']
			|| $selected_rate['price'] <= 0
			|| empty( $selection['service_type'] )
		) {
			return array(
				'success' => false,
				'error'   => __( 'Stored rate data is invalid. Please recalculate again.', 'shipbg-for-woocommerce' ),
				'type'    => 'shipbg_rate_invalid',
			);
		}

		$price                    = $selected_rate['price'];
		$old_shipping_total_cents = self::get_shipbg_shipping_total_cents( $order );
		$price_delta              = $price - $old_shipping_total_cents;

		$this->apply_selected_rate( $order, $selected_rate, $selection );

		$this->execute_financial_action( $order, $financial_action, $price_delta );

		$delta_display = Money::format( abs( $price_delta ), $selected_rate['currency'] );
		$note          = self::build_applied_rate_note( $selected_rate, $selection );

		$action_notes = array(
			'update_total' => __( 'Order totals were updated.', 'shipbg-for-woocommerce' ),
			'absorb'       => __( 'Merchant absorbed the shipping difference (order totals unchanged).', 'shipbg-for-woocommerce' ),
			/* translators: %s: refund amount with currency. */
			'refund'       => sprintf( __( 'Automatic refund attempt for %s was triggered.', 'shipbg-for-woocommerce' ), $delta_display ),
			/* translators: %s: credit amount with currency. */
			'credit'       => sprintf( __( 'Store credit coupon flow was triggered for %s.', 'shipbg-for-woocommerce' ), $delta_display ),
		);

		if ( isset( $action_notes[ $financial_action ] ) ) {
			$note .= ' ' . $action_notes[ $financial_action ];
		}

		$order->add_order_note( $note );
		$order->save();

		return array( 'success' => true );
	}

	/**
	 * Read the metabox declared value (major-unit decimal) as minor units.
	 *
	 * @param array<string, mixed> $options Posted options.
	 * @return int|null Minor units; null when the field was not entered (blank). 0 is a real value.
	 * @throws InvalidMoneyException When a value was entered but is not a valid amount.
	 */
	private static function parse_posted_declared_value( array $options ): ?int {
		if ( ! array_key_exists( 'declared_value', $options ) ) {
			return null;
		}
		$raw = $options['declared_value'];
		if ( null === $raw || ( is_string( $raw ) && '' === trim( $raw ) ) ) {
			return null;
		}

		return Money::parse_merchant_decimal( $raw );
	}

	/**
	 * Read the metabox manual COD amount (major-unit decimal) as minor units.
	 *
	 * @param array<string, mixed> $options Posted options.
	 * @return int|null Positive minor units; null when blank (automatic COD amount).
	 * @throws InvalidMoneyException When a value was entered but is not a positive amount.
	 */
	private static function parse_posted_cod_amount( array $options ): ?int {
		if ( ! array_key_exists( 'cod_amount', $options ) ) {
			return null;
		}
		$raw = $options['cod_amount'];
		if ( null === $raw || ( is_string( $raw ) && '' === trim( $raw ) ) ) {
			return null;
		}

		$minor_units = Money::parse_merchant_decimal( $raw );
		if ( $minor_units <= 0 ) {
			throw new InvalidMoneyException( 'Cash on delivery amount must be positive.' );
		}

		return $minor_units;
	}

	/**
	 * Merchant-facing error for an invalid manual COD amount.
	 *
	 * @return string
	 */
	private static function cod_amount_error_message(): string {
		return __( 'Cash on delivery amount must be a positive number with no more than two decimal places, for example 4.50 or 4,50.', 'shipbg-for-woocommerce' );
	}

	/**
	 * Merchant-facing error for an invalid declared value.
	 *
	 * @return string
	 */
	private static function declared_value_error_message(): string {
		return __( 'Declared value must be a non-negative number with no more than two decimal places, for example 4.50 or 4,50.', 'shipbg-for-woocommerce' );
	}

	/**
	 * Reduce a normalized `/rates:quote` rate to the canonical selected-rate
	 * value the whole recalculation flow travels on.
	 *
	 * @param array<string, mixed> $rate Rate as returned by RateService::normalize_rates().
	 * @return array{carrier: string, account_id: string, service_code: string, price: int, currency: string, estimated_days: int, applied_rules: array<int, mixed>, rate_source: string}
	 */
	private static function normalize_selected_rate( array $rate ): array {
		$applied_rules = isset( $rate['applied_rules'] ) && is_array( $rate['applied_rules'] )
			? array_values( $rate['applied_rules'] )
			: array();

		$price = isset( $rate['price'] ) && is_numeric( $rate['price'] )
			? (int) $rate['price']
			: Money::from_store_amount( isset( $rate['rate_amount'] ) && is_numeric( $rate['rate_amount'] ) ? $rate['rate_amount'] : 0 );

		return array(
			'carrier'        => isset( $rate['carrier'] ) ? sanitize_title( (string) $rate['carrier'] ) : '',
			'account_id'     => isset( $rate['account_id'] )
				? sanitize_text_field( (string) $rate['account_id'] )
				: ( isset( $rate['carrier_account_id'] ) ? sanitize_text_field( (string) $rate['carrier_account_id'] ) : '' ),
			'service_code'   => isset( $rate['service_code'] ) ? sanitize_text_field( (string) $rate['service_code'] ) : '',
			'price'          => $price,
			'currency'       => isset( $rate['currency'] )
				? sanitize_text_field( (string) $rate['currency'] )
				: ( isset( $rate['rate_currency'] ) ? sanitize_text_field( (string) $rate['rate_currency'] ) : '' ),
			'estimated_days' => isset( $rate['estimated_days'] ) ? absint( $rate['estimated_days'] ) : 0,
			'applied_rules'  => $applied_rules,
			'rate_source'    => isset( $rate['rate_source'] ) && is_string( $rate['rate_source'] ) && '' !== $rate['rate_source']
				? (string) $rate['rate_source']
				: RateSnapshot::derive_rate_source( $applied_rules ),
			'checkout_name'  => isset( $rate['checkout_name'] ) && is_string( $rate['checkout_name'] ) ? sanitize_text_field( $rate['checkout_name'] ) : '',
		);
	}

	/**
	 * Sum of the order's ShipBG shipping lines, in minor units.
	 *
	 * @param \WC_Order $order WooCommerce order instance.
	 * @return int
	 */
	private static function get_shipbg_shipping_total_cents( \WC_Order $order ): int {
		$total = 0;

		foreach ( $order->get_shipping_methods() as $item ) {
			$mid = (string) $item->get_method_id();
			if ( 'shipbg' === $mid || 0 === strpos( $mid, 'shipbg_' ) ) {
				$total += Money::from_store_amount( $item->get_total() );
			}
		}

		return $total;
	}

	/**
	 * Refuse rate work while the order still points at a shipment.
	 *
	 * Cancellation is an explicit merchant action: an order that already has a
	 * shipment must be cancelled through the Cancel Shipment button — and the
	 * backend must confirm it — before its rate can be replaced. Recalculating
	 * around a live shipment would leave the carrier holding a parcel booked
	 * against pricing the order no longer describes.
	 *
	 * @param \WC_Order $order WooCommerce order instance.
	 * @return array<string, mixed>|null Error payload when blocked, null when free to proceed.
	 */
	private static function get_active_shipment_error( \WC_Order $order ): ?array {
		if ( '' === (string) $order->get_meta( '_shipbg_shipment_id' ) ) {
			return null;
		}

		return array(
			'success' => false,
			'error'   => __( 'This order already has a shipment. Cancel it first, then recalculate the shipping rate.', 'shipbg-for-woocommerce' ),
			'type'    => 'shipbg_shipment_exists',
		);
	}

	/**
	 * Problem type of a failure caused by an exception.
	 *
	 * An answer from ShipBG keeps the type ShipBG gave it (for example `https://shipbg.com/errors/carrier_rejected`),
	 * which the metabox matches on. An exception that has no ShipBG answer behind it is the named plugin failure of the operation.
	 *
	 * @param \Throwable $e           What went wrong.
	 * @param string     $plugin_type Type of the operation's own failure.
	 * @return string
	 */
	private static function exception_type( \Throwable $e, string $plugin_type ): string {
		if ( $e instanceof ApiException ) {
			$problem = $e->problem();
			if ( isset( $problem['type'] ) && is_string( $problem['type'] ) && '' !== $problem['type'] ) {
				return $problem['type'];
			}
			if ( null !== $e->get_type() ) {
				return $e->get_type();
			}
		}

		return $plugin_type;
	}

	/**
	 * Failure result for an exception, carrying what ShipBG answered.
	 *
	 * For a ShipBG answer `error` is the problem title, `detail` its separate detail and every other member of
	 * the problem (`errors`, `carrier_message`, `actions`, extensions) travels unchanged.
	 *
	 * @param \Throwable $e           What went wrong.
	 * @param string     $plugin_type Type of the operation's own failure, for an exception with no ShipBG answer behind it.
	 * @return array<string, mixed>
	 */
	private static function failure_from_exception( \Throwable $e, string $plugin_type ): array {
		// A ShipBG answer is already a whole problem (Client::is_usable_problem guarantees its type and title):
		// pass it on as it came, the endpoint answers it as the plugin's problem again.
		$problem = $e instanceof ApiException ? $e->problem() : array();
		if ( array() !== $problem ) {
			return array_merge(
				$problem,
				array(
					'success' => false,
					'error'   => $problem['title'],
				)
			);
		}

		return array(
			'success' => false,
			'error'   => self::exception_message( $e ),
			'type'    => self::exception_type( $e, $plugin_type ),
		);
	}

	/**
	 * What the merchant reads for an exception with no ShipBG answer: its message, or, when it has none,
	 * which kind of error it was (an empty title would read as "ShipBG did not respond").
	 *
	 * @param \Throwable $e What went wrong.
	 * @return string
	 */
	private static function exception_message( \Throwable $e ): string {
		if ( '' !== trim( $e->getMessage() ) ) {
			return $e->getMessage();
		}

		/* translators: %s: PHP class of the error, e.g. TypeError. */
		return sprintf( __( 'Unexpected error (%s).', 'shipbg-for-woocommerce' ), get_debug_type( $e ) );
	}

	/**
	 * Failure result for ShipBG asking the merchant to slow down.
	 *
	 * @param RateLimitException $e The rate-limit answer.
	 * @return array<string, mixed>
	 */
	private static function rate_limit_failure( RateLimitException $e ): array {
		return array(
			'success'     => false,
			'error'       => sprintf(
				/* translators: %d: number of seconds to wait before retrying. */
				__( 'Too many requests. Please try again in %d seconds.', 'shipbg-for-woocommerce' ),
				$e->get_retry_after()
			),
			'retry_after' => $e->get_retry_after(),
			'type'        => self::exception_type( $e, 'shipbg_rate_limited' ),
		);
	}

	/**
	 * Resolve the pickup point the order is going to, if any.
	 *
	 * Reads the metabox selection first so an in-flight change of point is
	 * honoured, then the order meta the checkout wrote, then the ShipBG
	 * shipping item — the same three places the metabox itself looks
	 * (OrderMetaBox::get_shipment_defaults).
	 *
	 * @param \WC_Order            $order WooCommerce order instance.
	 * @param array<string, mixed> $root  Metabox root form data.
	 * @return string Pickup point id, or an empty string for a home delivery.
	 */
	private static function resolve_pickup_point_id( \WC_Order $order, array $root ): string {
		if ( isset( $root['pickup_point_id'] ) && '' !== (string) $root['pickup_point_id'] ) {
			return sanitize_text_field( (string) $root['pickup_point_id'] );
		}

		$order_meta = (string) $order->get_meta( '_shipbg_pickup_point_id' );
		if ( '' !== $order_meta ) {
			return sanitize_text_field( $order_meta );
		}

		foreach ( $order->get_shipping_methods() as $method ) {
			if ( ! method_exists( $method, 'get_meta' ) ) {
				continue;
			}

			$item_meta = (string) $method->get_meta( '_shipbg_pickup_point_id' );
			if ( '' !== $item_meta ) {
				return sanitize_text_field( $item_meta );
			}
		}

		return '';
	}

	/**
	 * Write one selected rate onto the order and its ShipBG shipping item.
	 *
	 * The single writer for all three recalculation outcomes (no price change,
	 * immediate apply, confirmed price change) so carrier, courier account,
	 * service, price and pricing snapshot can never drift apart. Totals and the
	 * order note stay with the caller — the confirmed-change path decides those
	 * from the merchant's financial action.
	 *
	 * @param \WC_Order                                                                                                                                                                  $order         WooCommerce order instance.
	 * @param array{carrier: string, account_id: string, service_code: string, price: int, currency: string, estimated_days: int, applied_rules: array<int, mixed>, rate_source: string} $selected_rate Canonical selected rate.
	 * @param array<string, mixed>                                                                                                                                                       $selection     Metabox selection context.
	 * @return void
	 */
	private function apply_selected_rate( \WC_Order $order, array $selected_rate, array $selection ): void {
		$service_type      = isset( $selection['service_type'] ) ? sanitize_text_field( (string) $selection['service_type'] ) : '';
		$is_pickup         = 'pickup' === ( isset( $selection['rate_type'] ) ? sanitize_key( (string) $selection['rate_type'] ) : 'home' );
		$pickup_point_id   = $is_pickup && isset( $selection['pickup_point_id'] ) ? sanitize_text_field( (string) $selection['pickup_point_id'] ) : '';
		$pickup_point_name = $is_pickup && isset( $selection['pickup_point_name'] ) ? sanitize_text_field( (string) $selection['pickup_point_name'] ) : '';

		// Read before the line and the order's choice are replaced below.
		$previous_title = '';
		$previous_line  = null;
		foreach ( $order->get_shipping_methods() as $item_id => $item ) {
			$mid = (string) $item->get_method_id();
			if ( 'shipbg' === $mid || 0 === strpos( $mid, 'shipbg_' ) ) {
				if ( '' === $previous_title ) {
					$previous_title = (string) $item->get_method_title();
				}
				if ( null === $previous_line ) {
					$previous_line = array(
						'total' => Money::from_store_amount( $item->get_total() ),
						'taxes' => $item->get_taxes(),
					);
				}
				$order->remove_item( $item_id );
			}
		}
		$same_choice = (string) $order->get_meta( '_shipbg_carrier' ) === $selected_rate['carrier']
			&& (string) $order->get_meta( '_shipbg_service_type' ) === $service_type
			&& (string) $order->get_meta( '_shipbg_pickup_point_id' ) === $pickup_point_id;

		$shipping_item = new \WC_Order_Item_Shipping();
		$shipping_item->set_method_id( $is_pickup ? 'shipbg_pickup_point' : 'shipbg_to_address' );
		// A recalculation that changes only the price keeps the checkout's name
		// for the line, the wording on the order page, in emails and on invoices.
		// Another carrier, service or pickup point gets the carrier's name: the
		// old one can name the old carrier or office.
		$shipping_item->set_method_title(
			$same_choice && '' !== $previous_title ? $previous_title : CarrierService::display_name( $selected_rate['carrier'] )
		);
		$shipping_item->set_total( Money::to_decimal( $selected_rate['price'] ) );
		// The same price keeps the tax WooCommerce charged on it. The order's
		// totals are not recalculated for an unchanged price, so a line without
		// its tax would no longer add up to the order total.
		if ( null !== $previous_line && $previous_line['total'] === $selected_rate['price'] && is_array( $previous_line['taxes'] ) ) {
			$shipping_item->set_taxes( $previous_line['taxes'] );
		}
		$shipping_item->add_meta_data( 'carrier', $selected_rate['carrier'] );
		$shipping_item->add_meta_data( 'carrier_account_id', $selected_rate['account_id'] );
		$shipping_item->add_meta_data( 'service_type', $service_type );
		$shipping_item->add_meta_data( 'service_code', $selected_rate['service_code'] );
		$shipping_item->add_meta_data( 'estimated_days', $selected_rate['estimated_days'] );
		$shipping_item->add_meta_data( 'currency', $selected_rate['currency'] );

		if ( $is_pickup ) {
			$shipping_item->add_meta_data( 'pickup_point_id', $pickup_point_id );
			$shipping_item->add_meta_data( 'pickup_point_name', $pickup_point_name );
		}

		$snapshot = RateSnapshot::build(
			array(
				'carrier'            => $selected_rate['carrier'],
				'carrier_account_id' => $selected_rate['account_id'],
				'service_code'       => $selected_rate['service_code'],
				'final_amount'       => $selected_rate['price'],
				'currency'           => $selected_rate['currency'],
				'applied_rules'      => $selected_rate['applied_rules'],
				'rate_source'        => $selected_rate['rate_source'],
			)
		);

		// Mirror the canonical rate onto the item as well as the order: the
		// checkout writer does the same, and ShipmentService reads the order
		// copy when it builds the create-shipment body.
		$shipping_item->add_meta_data( '_shipbg_rate_amount', (string) $selected_rate['price'] );
		$shipping_item->add_meta_data( '_shipbg_rate_currency', $selected_rate['currency'] );
		$shipping_item->add_meta_data( '_shipbg_rate_snapshot', $snapshot );

		// The service name the order screen shows follows the applied rate. A
		// rate without a checkout name keeps the stored name only for the same
		// service; another service's old name is removed, never left stale.
		$service_name = (string) ( $selected_rate['checkout_name'] ?? '' );
		if ( '' === $service_name && (string) $order->get_meta( '_shipbg_service_code' ) === $selected_rate['service_code'] ) {
			$service_name = (string) $order->get_meta( '_shipbg_service_name' );
		}
		if ( '' !== $service_name ) {
			$shipping_item->add_meta_data( '_shipbg_service_name', $service_name );
			$order->update_meta_data( '_shipbg_service_name', $service_name );
		} else {
			$order->delete_meta_data( '_shipbg_service_name' );
		}

		$order->add_item( $shipping_item );

		$order->update_meta_data( '_shipbg_carrier', $selected_rate['carrier'] );
		$order->update_meta_data( '_shipbg_carrier_account_id', $selected_rate['account_id'] );
		$order->update_meta_data( '_shipbg_service_type', $service_type );
		$order->update_meta_data( '_shipbg_service_code', $selected_rate['service_code'] );
		$order->update_meta_data( '_shipbg_delivery_type', ServiceType::with_recipient( $service_type, $is_pickup ) );
		$order->update_meta_data( '_shipbg_pickup_point_id', $pickup_point_id );
		$order->update_meta_data( '_shipbg_pickup_point_name', $pickup_point_name );
		$order->update_meta_data( '_shipbg_rate_amount', (string) $selected_rate['price'] );
		$order->update_meta_data( '_shipbg_rate_currency', $selected_rate['currency'] );
		$order->update_meta_data( '_shipbg_rate_snapshot', $snapshot );

		if ( isset( $selection['metabox_settings'] ) && is_array( $selection['metabox_settings'] ) ) {
			$order->update_meta_data( '_shipbg_metabox_settings', $selection['metabox_settings'] );
		}
	}

	/**
	 * Compose the order note describing an applied rate.
	 *
	 * @param array{carrier: string, account_id: string, service_code: string, price: int, currency: string, estimated_days: int, applied_rules: array<int, mixed>, rate_source: string} $selected_rate Canonical selected rate.
	 * @param array<string, mixed>                                                                                                                                                       $selection     Metabox selection context.
	 * @return string
	 */
	private static function build_applied_rate_note( array $selected_rate, array $selection ): string {
		$service_type = isset( $selection['service_type'] ) ? (string) $selection['service_type'] : '';

		$note = sprintf(
			/* translators: 1: carrier name. 2: service type. 3: price with currency. */
			__( 'ShipBG: Recalculated and applied shipping rate — %1$s %2$s (%3$s).', 'shipbg-for-woocommerce' ),
			ucfirst( $selected_rate['carrier'] ),
			str_replace( '_', ' ', $service_type ),
			Money::format( $selected_rate['price'], $selected_rate['currency'] )
		);

		$pickup_point_name = isset( $selection['pickup_point_name'] ) ? (string) $selection['pickup_point_name'] : '';
		if ( 'pickup' === ( isset( $selection['rate_type'] ) ? (string) $selection['rate_type'] : '' ) && '' !== $pickup_point_name ) {
			$note .= ' ' . sprintf(
				/* translators: %s: pickup point display name. */
				__( 'Pickup point: %s.', 'shipbg-for-woocommerce' ),
				$pickup_point_name
			);
		}

		return $note;
	}

	/**
	 * Execute the selected financial action after applying a new shipping rate.
	 *
	 * @param \WC_Order $order              WooCommerce order instance.
	 * @param string    $action             Selected financial action.
	 * @param int       $price_delta_cents  Difference between new and old shipping amount in cents.
	 * @return void
	 */
	private function execute_financial_action( \WC_Order $order, string $action, int $price_delta_cents ): void {
		$delta_amount = Money::to_decimal( abs( $price_delta_cents ) );

		switch ( $action ) {
			case 'update_total':
				$order->calculate_totals();
				break;

			case 'absorb':
				break;

			case 'refund':
				if ( $price_delta_cents >= 0 ) {
					break;
				}

				$refund = wc_create_refund(
					array(
						'amount'         => $delta_amount,
						'reason'         => __( 'Shipping rate adjustment', 'shipbg-for-woocommerce' ),
						'order_id'       => $order->get_id(),
						'refund_payment' => true,
					)
				);

				if ( is_wp_error( $refund ) ) {
					$order->add_order_note(
						sprintf(
							/* translators: 1: refund amount with currency. 2: error message returned by the gateway. */
							__( 'ShipBG: Automatic refund of %1$s failed: %2$s. Please process manually.', 'shipbg-for-woocommerce' ),
							wc_price( $delta_amount ),
							$refund->get_error_message()
						)
					);
				}

				$order->calculate_totals();
				break;

			case 'credit':
				if ( $price_delta_cents >= 0 ) {
					break;
				}

				$coupon_code = 'shipbg-credit-' . $order->get_id() . '-' . wp_generate_password( 6, false );
				$coupon      = new \WC_Coupon();
				$coupon->set_code( $coupon_code );
				$coupon->set_discount_type( 'fixed_cart' );
				$coupon->set_amount( $delta_amount );
				$coupon->set_usage_limit( 1 );
				$coupon->set_email_restrictions( array( $order->get_billing_email() ) );
				$coupon->set_description( sprintf( 'ShipBG shipping credit from order #%s', $order->get_order_number() ) );
				$coupon->save();

				$order->update_meta_data( '_shipbg_credit_coupon', $coupon_code );
				$order->add_order_note(
					sprintf(
						/* translators: 1: generated coupon code. 2: coupon amount with currency. */
						__( 'ShipBG: Store credit coupon %1$s created for %2$s.', 'shipbg-for-woocommerce' ),
						$coupon_code,
						wc_price( $delta_amount )
					)
				);

				$order->calculate_totals();
				break;
		}
	}

	/**
	 * Everything a shipment request for this order carries, without sending it.
	 *
	 * The one order → request mapping shared by every surface that creates a
	 * shipment — the metabox, the orders-list row and order batches — so the
	 * same order reaches the carrier the same way wherever the merchant acted.
	 * A surface without a form passes an empty `$form_data`; the values the
	 * metabox form would have held are filled in.
	 *
	 * @since 1.9.0
	 *
	 * @param \WC_Order            $order     The order.
	 * @param array<string, mixed> $form_data Posted metabox form, or empty for a formless surface.
	 * @return array<string, mixed> `success` false with an `error`, or `success` true with `overrides`, `carrier` and `service_type`.
	 * @throws ApiException When the carrier option defaults cannot be read from ShipBG.
	 */
	public function prepare_shipment( \WC_Order $order, array $form_data ): array {
		$prepared = $this->prepare_overrides( $order, $form_data );
		if ( ! $prepared['success'] ) {
			return $prepared;
		}

		return array(
			'success'      => true,
			'overrides'    => $this->with_effective_carrier_options( $order, $prepared['overrides'], $prepared['carrier_options'], $prepared['carrier'] ),
			'carrier'      => $prepared['carrier'],
			'service_type' => $prepared['service_type'],
		);
	}

	/**
	 * Validate the form and turn it, with the order's saved choices, into
	 * create overrides. Reads no API.
	 *
	 * @param \WC_Order            $order     The order.
	 * @param array<string, mixed> $form_data Posted metabox form.
	 * @return array<string, mixed>
	 */
	private function prepare_overrides( \WC_Order $order, array $form_data ): array {
		$form_data = CarrierOptionDefaults::restore_form_data( $order, $form_data );

		$posted_numbers = PostedNumbers::normalize( $form_data );
		if ( null !== $posted_numbers['error'] ) {
			return array(
				'success' => false,
				'error'   => $posted_numbers['error'],
				'type'    => 'shipbg_number_invalid',
			);
		}
		$form_data = $posted_numbers['form_data'];

		$parcel_error = self::validate_parcel_input( isset( $form_data['parcel'] ) && is_array( $form_data['parcel'] ) ? $form_data['parcel'] : array() );
		if ( null !== $parcel_error ) {
			return $parcel_error;
		}

		$root    = isset( $form_data['root'] ) && is_array( $form_data['root'] ) ? $form_data['root'] : array();
		$parcel  = isset( $form_data['parcel'] ) && is_array( $form_data['parcel'] ) ? $form_data['parcel'] : array();
		$options = isset( $form_data['options'] ) && is_array( $form_data['options'] ) ? $form_data['options'] : array();

		$carrier_meta      = sanitize_title( (string) $order->get_meta( '_shipbg_carrier' ) );
		$service_type_meta = sanitize_text_field( (string) $order->get_meta( '_shipbg_service_type' ) );
		$service_code_meta = sanitize_text_field( (string) $order->get_meta( '_shipbg_service_code' ) );

		if ( '' === $carrier_meta || '' === $service_type_meta ) {
			return array(
				'success' => false,
				'error'   => __( 'Carrier and service type must be set before creating a shipment', 'shipbg-for-woocommerce' ),
				'type'    => 'shipbg_carrier_service_required',
			);
		}

		$overrides = array(
			'courier'      => $carrier_meta,
			'service_type' => $service_type_meta,
		);

		if ( '' !== $service_code_meta ) {
			$overrides['service_code'] = $service_code_meta;
		}

		$carrier_account_id = sanitize_text_field( (string) $order->get_meta( '_shipbg_carrier_account_id' ) );
		if ( '' !== $carrier_account_id ) {
			$overrides['carrier_account_id'] = $carrier_account_id;
		}

		if ( isset( $parcel['weight'] ) && is_numeric( $parcel['weight'] ) ) {
			$overrides['weight'] = (float) $parcel['weight'];
		}
		if ( isset( $parcel['count'] ) && is_numeric( $parcel['count'] ) ) {
			$overrides['count'] = (int) $parcel['count'];
		}
		if ( isset( $parcel['description'] ) && '' !== (string) $parcel['description'] ) {
			$overrides['description'] = sanitize_textarea_field( (string) $parcel['description'] );
		}
		// A posted-but-blank dimension travels as null so the create path
		// omits it too, instead of inheriting the product or default size.
		foreach ( self::project_posted_dimensions( $parcel ) as $dim => $dimension ) {
			$overrides[ $dim ] = $dimension;
		}

		// The metabox posts a major-unit decimal; convert once here. Zero is a
		// real value and a blank field means "not entered".
		try {
			$posted_declared_value = self::parse_posted_declared_value( $options );
		} catch ( InvalidMoneyException $e ) {
			return array(
				'success' => false,
				'error'   => self::declared_value_error_message(),
				'type'    => 'shipbg_declared_value_invalid',
			);
		}
		if ( null !== $posted_declared_value ) {
			$overrides['declared_value'] = $posted_declared_value;
		}
		try {
			$manual_cod_amount = self::parse_posted_cod_amount( $options );
		} catch ( InvalidMoneyException $e ) {
			return array(
				'success' => false,
				'error'   => self::cod_amount_error_message(),
				'type'    => 'shipbg_cod_amount_invalid',
			);
		}
		if ( null !== $manual_cod_amount ) {
			$overrides['cod_amount_cents'] = $manual_cod_amount;
		}
		if ( isset( $options['fragile'] ) ) {
			$overrides['fragile'] = (bool) $options['fragile'];
		}
		if ( isset( $options['note'] ) && '' !== (string) $options['note'] ) {
			$overrides['note'] = sanitize_text_field( (string) $options['note'] );
		}

		$pickup_point_id = sanitize_text_field( (string) $order->get_meta( '_shipbg_pickup_point_id' ) );
		if ( '' !== $pickup_point_id ) {
			$overrides['pickup_point_id']   = $pickup_point_id;
			$overrides['pickup_point_name'] = sanitize_text_field( (string) $order->get_meta( '_shipbg_pickup_point_name' ) );
		}

		$carrier_options = isset( $form_data['carrier_options'] ) && is_array( $form_data['carrier_options'] )
			? $form_data['carrier_options']
			: array();

		return array(
			'success'         => true,
			'overrides'       => $overrides,
			'carrier_options' => $carrier_options,
			'carrier'         => $carrier_meta,
			'service_type'    => $service_type_meta,
		);
	}

	/**
	 * Add the effective carrier options a formless surface must send.
	 *
	 * @param \WC_Order            $order           The order.
	 * @param array<string, mixed> $overrides       Create overrides.
	 * @param array<string, mixed> $carrier_options Carrier options posted by the form.
	 * @param string               $carrier_meta    Carrier slug.
	 * @return array<string, mixed>
	 * @throws ApiException When the carrier option defaults cannot be read from ShipBG.
	 */
	private function with_effective_carrier_options( \WC_Order $order, array $overrides, array $carrier_options, string $carrier_meta ): array {
		// A surface without a form posts nothing here. Send the effective
		// values the metabox form would have held — schema default, then
		// the merchant's account default, then whatever was saved against
		// this order — so the same order produces the same carrier wire
		// body wherever the merchant clicked.
		//
		// Resolving those values calls the API: callers run this inside their
		// error handling, so a failure reaches the merchant as the reason
		// rather than escaping as an unhandled error.
		if ( empty( $carrier_options ) && $this->carrier_option_defaults instanceof CarrierOptionDefaults ) {
			$effective = $this->carrier_option_defaults->for_order( $order, $carrier_meta );
			if ( ! empty( $effective ) ) {
				$carrier_options = array( $carrier_meta => $effective );
			}
		}

		if ( ! empty( $carrier_options ) ) {
			$overrides['carrier_options'] = $carrier_options;
		}

		return $overrides;
	}

	/**
	 * Create a shipment for an order.
	 *
	 * @since 1.8.5 Accepts the calling surface so the recorded origin is true.
	 *
	 * @param int    $order_id        Order ID.
	 * @param array  $form_data       Form data.
	 * @param string $creation_source Surface the request came from.
	 * @return array<string, mixed>
	 */
	public function create_shipment( int $order_id, array $form_data, string $creation_source = 'metabox' ): array {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return array(
				'success' => false,
				'error'   => __( 'Order not found', 'shipbg-for-woocommerce' ),
				'type'    => 'shipbg_order_not_found',
			);
		}

		$auth_service = new AuthService();
		$token        = $auth_service->get_token();
		if ( empty( $token ) ) {
			return array(
				'success' => false,
				'error'   => __( 'ShipBG is not connected', 'shipbg-for-woocommerce' ),
				'type'    => 'shipbg_not_connected',
			);
		}

		$veto = OrderShipmentHooks::preflight( $order, array( 'source' => $creation_source ) );
		if ( null !== $veto ) {
			return array(
				'success' => false,
				'error'   => '' !== trim( $veto->get_error_message() )
					? $veto->get_error_message()
					/* translators: %s: error code the integration returned, e.g. blocked. */
					: sprintf( __( 'Blocked by an integration (%s).', 'shipbg-for-woocommerce' ), (string) $veto->get_error_code() ),
				'type'    => 'shipbg_shipment_vetoed',
			);
		}

		$created = false;

		try {
			// Inside the try: resolving the carrier option defaults calls the
			// API, and a failure must reach the merchant as the reason.
			$prepared = $this->prepare_shipment( $order, $form_data );
			if ( ! $prepared['success'] ) {
				return $prepared;
			}

			$overrides    = $prepared['overrides'];
			$carrier_meta = $prepared['carrier'];

			$client       = new Client( (string) \ShipBG\WooCommerce\Core\Plugin::get_api_url(), $token );
			$shipment_svc = new ShipmentService( $client, $this->sender_settings );
			$shipment     = $shipment_svc->create_from_order( $order, $overrides, array( 'creation_source' => $creation_source ) );
			$created      = true;

			$shipment_id = isset( $shipment['id'] ) ? (string) $shipment['id'] : '';
			$note_parts  = array(
				sprintf(
					/* translators: %s: carrier name. */
					__( 'ShipBG: Shipment created — %s.', 'shipbg-for-woocommerce' ),
					CarrierService::display_name( $carrier_meta )
				),
			);

			// The backend's POST /shipments only persists the shipment record;
			// it does NOT call the carrier's separate "render label" endpoint
			// for carriers like Speedy where label bytes only exist after a
			// dedicated POST /shipments/{id}:generate-label call. Plugin must
			// chain the generate-label step here so /shipments/{id}/label
			// can actually return PDF bytes when the user clicks Print Label.
			$label_url    = '';
			$label_result = array();
			$label_svc    = new LabelService( $client );
			if ( ! empty( $shipment_id ) ) {
				try {
					$label_result = $label_svc->generate( $shipment_id );

					$label_url = rest_url( 'shipbg/v1/shipments/' . $shipment_id . '/label' )
						. '?download=1&inline=1&_wpnonce=' . wp_create_nonce( 'wp_rest' );
					ShipmentService::project_lifecycle_meta( $order, $label_result );

					if ( ! empty( $label_result['tracking_code'] ) ) {
						$shipment['tracking_code'] = $label_result['tracking_code'];
					}
				} catch ( ApiException $e ) {
					Logger::error( 'generate_label after create failed: ' . $e->getMessage() );
					/* translators: %s: error message from the label generation. */
					$note_parts[] = sprintf( __( 'Label generation failed: %s', 'shipbg-for-woocommerce' ), esc_html( $e->getMessage() ) );
				}
			}

			// A ready label's listeners note the tracking number themselves.
			$label_ready = ! empty( $label_result['label_ready'] );
			if ( ! empty( $shipment['tracking_code'] ) && ! $label_ready ) {
				/* translators: %s: carrier tracking code. */
				$note_parts[] = sprintf( __( 'Tracking: %s.', 'shipbg-for-woocommerce' ), $shipment['tracking_code'] );
			}

			$order->add_order_note( implode( ' ', $note_parts ) );

			if ( ! empty( $shipment['tracking_code'] ) ) {
				$order->update_meta_data( '_shipbg_tracking_code', sanitize_text_field( (string) $shipment['tracking_code'] ) );
			}

			$order->save();

			if ( $label_ready ) {
				$label_svc->announce_generated( $label_result, $order, $shipment_id );
			}

			return array(
				'success'            => true,
				'label_url'          => $label_url,
				'message'            => implode( ' ', $note_parts ),
				'tracking_code'      => isset( $shipment['tracking_code'] ) ? sanitize_text_field( (string) $shipment['tracking_code'] ) : '',
				// Backend-computed review block; present only when the
				// carrier_adjustment_review feature is active and the carrier
				// changed the destination. Passed through untouched.
				'carrier_adjustment' => self::sanitize_carrier_adjustment( $shipment['carrier_adjustment'] ?? null ),
			);
		} catch ( RateLimitException $e ) {
			Logger::error( 'create_shipment rate limited: ' . $e->getMessage() );
			if ( ! $created ) {
				OrderShipmentHooks::announce_failed( $order_id, $e, array( 'source' => $creation_source ) );
			}
			return self::rate_limit_failure( $e );
		} catch ( \Throwable $e ) {
			Logger::error( 'create_shipment error: ' . $e->getMessage() );
			if ( ! $created ) {
				OrderShipmentHooks::announce_failed( $order_id, $e, array( 'source' => $creation_source ) );
			}
			return self::failure_from_exception( $e, 'shipbg_shipment_create_failed' );
		}
	}

	/**
	 * Keep only the scalar fields of the backend carrier_adjustment block.
	 *
	 * Pure shape guard for the JS layer; it never computes or infers values.
	 *
	 * @param mixed $block Raw `carrier_adjustment` value from the backend.
	 * @return array<string, mixed>|null Sanitized block, or null when absent/malformed.
	 */
	public static function sanitize_carrier_adjustment( $block ): ?array {
		if ( ! is_array( $block ) ) {
			return null;
		}

		$scalar = static function ( $value ) {
			return is_scalar( $value ) ? $value : null;
		};

		$point = static function ( $raw ) use ( $scalar ): array {
			$raw = is_array( $raw ) ? $raw : array();
			return array(
				'id'     => $scalar( $raw['id'] ?? null ),
				'type'   => $scalar( $raw['type'] ?? null ),
				'name'   => $scalar( $raw['name'] ?? null ),
				'amount' => $scalar( $raw['amount'] ?? null ),
			);
		};

		return array(
			'requested'         => $point( $block['requested'] ?? null ),
			'actual'            => $point( $block['actual'] ?? null ),
			'difference_amount' => $scalar( $block['difference_amount'] ?? null ),
			'currency'          => $scalar( $block['currency'] ?? null ),
			'payer'             => $scalar( $block['payer'] ?? null ),
			'cancellable'       => isset( $block['cancellable'] ) ? (bool) $block['cancellable'] : false,
		);
	}

	/**
	 * Fetch the carrier_adjustment block of the order's current shipment.
	 *
	 * @param int $order_id Order ID.
	 * @return array<string, mixed>|null Block, or null when there is no shipment or no adjustment.
	 * @throws \RuntimeException When the plugin is not connected (backend request failures surface as ApiException).
	 */
	public function get_carrier_adjustment( int $order_id ): ?array {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return null;
		}

		$shipment_id = (string) $order->get_meta( '_shipbg_shipment_id' );
		if ( '' === $shipment_id ) {
			return null;
		}

		$token = ( new AuthService() )->get_token();
		if ( empty( $token ) ) {
			throw new \RuntimeException( 'ShipBG is not connected' );
		}

		$client   = new Client( (string) Plugin::get_api_url(), $token );
		$shipment = ( new ShipmentService( $client, $this->sender_settings ) )->get( $shipment_id );

		return self::sanitize_carrier_adjustment( $shipment['carrier_adjustment'] ?? null );
	}

	/**
	 * Cancel a shipment.
	 *
	 * @param int $order_id Order ID.
	 * @return array<string, mixed>
	 * @throws ApiException Re-thrown when the carrier rejects the cancellation for a reason other than already cancelled.
	 */
	public function cancel_shipment( int $order_id ): array {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return array(
				'success' => false,
				'error'   => __( 'Order not found', 'shipbg-for-woocommerce' ),
				'type'    => 'shipbg_order_not_found',
			);
		}

		$shipment_id = (string) $order->get_meta( '_shipbg_shipment_id' );
		if ( '' === $shipment_id ) {
			return array(
				'success' => false,
				'error'   => __( 'No shipment to cancel', 'shipbg-for-woocommerce' ),
				'type'    => 'shipbg_no_shipment_to_cancel',
			);
		}

		$auth_service = new AuthService();
		$token        = $auth_service->get_token();
		if ( empty( $token ) ) {
			return array(
				'success' => false,
				'error'   => __( 'ShipBG is not connected', 'shipbg-for-woocommerce' ),
				'type'    => 'shipbg_not_connected',
			);
		}

		try {
			$client       = new Client( (string) \ShipBG\WooCommerce\Core\Plugin::get_api_url(), $token );
			$shipment_svc = new ShipmentService( $client, $this->sender_settings );

			$shipment = $shipment_svc->cancel( $shipment_id );

			// Backend shipment status is the only authority on whether the
			// carrier actually released the parcel. It answers idempotently for
			// an already-cancelled shipment, so nothing has to be inferred from
			// error prose — and a carrier rejection stays a failure with every
			// order field intact.
			$status = isset( $shipment['status'] ) ? (string) $shipment['status'] : '';
			if ( 'cancelled' !== $status ) {
				return array(
					'success' => false,
					'error'   => sprintf(
						/* translators: %s: shipment status reported by the ShipBG backend. */
						__( 'ShipBG did not confirm the cancellation (shipment status: %s). The shipment is still active.', 'shipbg-for-woocommerce' ),
						'' !== $status ? $status : __( 'unknown', 'shipbg-for-woocommerce' )
					),
					'type'    => 'shipbg_cancel_unconfirmed',
				);
			}

			// Clear only what the cancelled shipment owned.
			foreach ( ShipmentService::SHIPMENT_META_KEYS as $key ) {
				$order->delete_meta_data( $key );
			}
			$order->add_order_note(
				sprintf(
					/* translators: %s: ShipBG shipment identifier. */
					__( 'ShipBG: Shipment %s cancelled.', 'shipbg-for-woocommerce' ),
					$shipment_id
				)
			);
			$order->save();

			OrderShipmentHooks::announce_cancelled( $order, $shipment_id, $shipment );

			return array( 'success' => true );
		} catch ( RateLimitException $e ) {
			Logger::error( 'cancel_shipment rate limited: ' . $e->getMessage() );
			return self::rate_limit_failure( $e );
		} catch ( \Throwable $e ) {
			Logger::error( 'cancel_shipment error: ' . $e->getMessage() );
			return self::failure_from_exception( $e, 'shipbg_shipment_cancel_failed' );
		}
	}

	/**
	 * Get order sync data for the metabox.
	 *
	 * @param int $order_id Order ID.
	 * @return array<string, mixed>|null
	 */
	/**
	 * Convert metabox flat fields into the nested shape the backend's
	 * QuoteRateCommand + RateRequestBuilder expect. The shipment-create
	 * path runs the same transform inside ShipmentService; mirror it here
	 * so /rates:quote sees the same options and the calculated price
	 * matches the actual carrier invoice.
	 *
	 * @param array<string, mixed> $carrier_options Flat per-carrier options posted from the metabox.
	 * @return array<string, mixed>
	 */
	private static function normalize_carrier_options_for_rates( array $carrier_options ): array {
		if (
			isset( $carrier_options['speedy']['obp_option'] )
			&& is_string( $carrier_options['speedy']['obp_option'] )
			&& '' !== $carrier_options['speedy']['obp_option']
		) {
			if ( ! isset( $carrier_options['speedy']['open_before_payment'] ) ) {
				$carrier_options['speedy']['open_before_payment'] = array(
					'option' => $carrier_options['speedy']['obp_option'],
				);
			}
			unset( $carrier_options['speedy']['obp_option'] );
		}

		return $carrier_options;
	}

	/**
	 * Reject parcel values the merchant entered but that cannot be a parcel.
	 *
	 * Blank values mean "not entered" and keep the product/default behaviour;
	 * a present value that is invalid must fail visibly instead of silently
	 * becoming an order-derived one.
	 *
	 * @param array<string, mixed> $parcel Posted or saved parcel fields.
	 * @return array{success: false, error: string, type: string}|null Error result or null when valid.
	 */
	private static function validate_parcel_input( array $parcel ): ?array {
		$present = static function ( string $key ) use ( $parcel ): bool {
			return isset( $parcel[ $key ] ) && '' !== trim( (string) $parcel[ $key ] );
		};

		if ( $present( 'weight' ) && ( ! is_numeric( $parcel['weight'] ) || (float) $parcel['weight'] <= 0 ) ) {
			return array(
				'success' => false,
				'error'   => __( 'Parcel weight must be a number greater than 0.', 'shipbg-for-woocommerce' ),
				'type'    => 'shipbg_parcel_weight_invalid',
			);
		}

		if ( $present( 'count' ) && ( ! is_numeric( $parcel['count'] ) || (float) $parcel['count'] < 1 || floor( (float) $parcel['count'] ) !== (float) $parcel['count'] ) ) {
			return array(
				'success' => false,
				'error'   => __( 'Parcel count must be a whole number of at least 1.', 'shipbg-for-woocommerce' ),
				'type'    => 'shipbg_parcel_count_invalid',
			);
		}

		$dimension_errors = array(
			'length' => array(
				'type'  => 'shipbg_parcel_length_invalid',
				'error' => __( 'Parcel length must be a number of 0 or more.', 'shipbg-for-woocommerce' ),
			),
			'width'  => array(
				'type'  => 'shipbg_parcel_width_invalid',
				'error' => __( 'Parcel width must be a number of 0 or more.', 'shipbg-for-woocommerce' ),
			),
			'height' => array(
				'type'  => 'shipbg_parcel_height_invalid',
				'error' => __( 'Parcel height must be a number of 0 or more.', 'shipbg-for-woocommerce' ),
			),
		);
		foreach ( $dimension_errors as $dim => $failure ) {
			if ( $present( $dim ) && ( ! is_numeric( $parcel[ $dim ] ) || (float) $parcel[ $dim ] < 0 ) ) {
				return array(
					'success' => false,
					'error'   => $failure['error'],
					'type'    => $failure['type'],
				);
			}
		}

		return null;
	}

	/**
	 * Project the posted metabox dimensions: the single reading of what the
	 * merchant entered, shared by Recalculate and Create.
	 *
	 * Only keys the form actually posted appear in the result. A numeric value
	 * becomes a float; a posted blank (or non-numeric) value becomes null,
	 * meaning "the merchant left it empty" — callers send no dimension rather
	 * than inventing one. Callers that post no dimension key are unaffected.
	 *
	 * @since 1.9.0
	 *
	 * @param array<string, mixed> $parcel Posted parcel fields.
	 *
	 * @return array<string, float|null> Dimension => entered value or null.
	 */
	public static function project_posted_dimensions( array $parcel ): array {
		$projected = array();

		foreach ( array( 'length', 'width', 'height' ) as $dim ) {
			if ( ! array_key_exists( $dim, $parcel ) ) {
				continue;
			}

			$projected[ $dim ] = is_numeric( $parcel[ $dim ] ) ? (float) $parcel[ $dim ] : null;
		}

		return $projected;
	}

	/**
	 * Return the canonical shipment-sync payload for an order so the metabox
	 * and recalc paths build identical bodies against the backend.
	 *
	 * @param int $order_id WooCommerce order ID.
	 * @return array<string, mixed>|null Sync payload or null when the order is missing.
	 */
	public function get_order_sync_data( int $order_id ): ?array {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return null;
		}

		$total_weight = 0.0;
		foreach ( $order->get_items() as $item ) {
			$product = $item->get_product();
			if ( $product && $product->get_weight() ) {
				$total_weight += (float) $product->get_weight() * (int) $item->get_quantity();
			}
		}

		if ( $total_weight <= 0 ) {
			$total_weight = 1.0;
		}

		return array(
			'weight'         => round( $total_weight, 2 ),
			'shipping_total' => round( (float) $order->get_shipping_total(), 2 ),
			'declared_value' => Money::to_merchant_display( Money::to_decimal( Money::from_store_amount( $order->get_subtotal() ) ) ),
		);
	}
}
