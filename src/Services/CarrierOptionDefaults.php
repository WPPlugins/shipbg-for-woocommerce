<?php
/**
 * CarrierOptionDefaults file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.8.5
 */

namespace ShipBG\WooCommerce\Services;

use ShipBG\WooCommerce\Admin\CarrierFieldRegistry;

defined( 'ABSPATH' ) || exit;

/**
 * The effective carrier options for one order, from one place.
 *
 * The order metabox renders its carrier tab from these values and posts
 * whatever the fields then hold. A surface with no form — the orders-list
 * row — has to send the same thing, or the same order produces two different
 * carrier wire bodies depending on where the merchant clicked.
 *
 * Both surfaces read the answer here so the two cannot drift apart. Sending
 * only the schema defaults is not enough: a request option outranks the
 * account default in the backend's resolver, so a merchant who configured
 * `payment_side=SENDER` would have it overwritten with the declared
 * `RECEIVER` — a different payer on a real waybill.
 *
 * Precedence, lowest first:
 *
 *   1. schema default declared on the carrier's Options DTO
 *   2. the merchant's saved account default
 *   3. what was saved against this order in the metabox
 *
 * @since 1.8.5
 */
class CarrierOptionDefaults {

	/**
	 * Order meta holding the metabox form as last saved for this order.
	 *
	 * @var string
	 */
	const META_SAVED_SETTINGS = '_shipbg_metabox_settings';

	/**
	 * Order meta naming the courier account the shipment belongs to.
	 *
	 * @var string
	 */
	const META_CARRIER_ACCOUNT = '_shipbg_carrier_account_id';

	/**
	 * Keys that belong to the shipment itself, not to a carrier's option bag.
	 *
	 * Shared with OrderMetaBox so both surfaces split the saved form the same
	 * way; a key landing in the wrong bag is how a weight ends up as a carrier
	 * option.
	 *
	 * @var string[]
	 */
	const STRUCTURAL_KEYS = array(
		'courier',
		'service_type',
		'service_code',
		'pickup_point_id',
		'pickup_point_name',
		'weight',
		'length',
		'width',
		'height',
		'count',
		'description',
		'cod_amount',
		'declared_value',
		'fragile',
		'note',
	);

	/**
	 * Saved shipment inputs, still in the metabox's store/major units.
	 *
	 * No validation or normalization here: restored COD must reach the same
	 * endpoint guards as submitted COD, including invalid saved input.
	 *
	 * @param \WC_Order $order WooCommerce order.
	 * @return array<string, mixed>
	 */
	public static function saved_shipment_fields( \WC_Order $order ): array {
		$saved = $order->get_meta( self::META_SAVED_SETTINGS, true );
		return is_array( $saved ) ? array_intersect_key( $saved, array_flip( array( 'weight', 'length', 'width', 'height', 'count', 'description', 'cod_amount', 'declared_value', 'fragile', 'note' ) ) ) : array();
	}

	/**
	 * Restore absent form fields without replacing explicit false, zero or blank.
	 *
	 * Order-derived values remain the callers' lowest-precedence layer.
	 *
	 * @param \WC_Order $order WooCommerce order.
	 * @param array     $form_data Submitted form data.
	 * @return array
	 */
	public static function restore_form_data( \WC_Order $order, array $form_data ): array {
		$saved = self::saved_shipment_fields( $order );
		foreach ( array(
			'parcel'  => array( 'weight', 'length', 'width', 'height', 'count', 'description' ),
			'options' => array( 'cod_amount', 'declared_value', 'fragile', 'note' ),
		) as $scope => $keys ) {
			$submitted = isset( $form_data[ $scope ] ) && is_array( $form_data[ $scope ] ) ? $form_data[ $scope ] : array();
			$restored  = array_replace( array_intersect_key( $saved, array_flip( $keys ) ), $submitted );
			if ( ! empty( $restored ) ) {
				$form_data[ $scope ] = $restored;
			}
		}
		return $form_data;
	}

	/**
	 * Carriers that require a goods description and have no form field for it.
	 *
	 * PostOne and Direx reject a create without `content`. Neither declares an
	 * option field for it, so nobody types it: the value is derived from the
	 * order's line items. That derivation has to live here, or the surface
	 * without a form sends nothing and the carrier answers 400.
	 *
	 * @var string[]
	 */
	const CONTENT_REQUIRED_CARRIERS = array( 'postone', 'direx' );

	/**
	 * Longest goods description the carriers accept before truncation.
	 *
	 * @var int
	 */
	const CONTENT_MAX_LENGTH = 120;

	/**
	 * Carrier service instance.
	 *
	 * @var CarrierService
	 */
	private CarrierService $carrier_service;

	/**
	 * Cached manifest-declared defaults, per carrier slug.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $schema_cache = array();

	/**
	 * Cached courier accounts, fetched once per request.
	 *
	 * @var array<int, mixed>|null
	 */
	private ?array $accounts_cache = null;

	/**
	 * Constructor.
	 *
	 * @param CarrierService $carrier_service Carrier service instance.
	 */
	public function __construct( CarrierService $carrier_service ) {
		$this->carrier_service = $carrier_service;
	}

	/**
	 * Effective option values for one order's carrier.
	 *
	 * @param \WC_Order $order        The WooCommerce order.
	 * @param string    $carrier_slug Carrier slug.
	 * @return array<string, mixed> Field key to effective value.
	 * @throws \ShipBG\WooCommerce\API\Exceptions\ApiException When the carrier manifest cannot be read or is not valid.
	 */
	public function for_order( \WC_Order $order, string $carrier_slug ): array {
		if ( '' === $carrier_slug ) {
			return array();
		}

		// Form-less create: which keys are handover fields decides what may travel, so an unreadable manifest
		// refuses the create instead of reading as "feature off".
		$handover_keys = $this->handover_field_keys( $carrier_slug );

		$account = $this->account_for_order( $order, $carrier_slug );

		if ( null === $account ) {
			// Without the order's account we cannot say what the merchant
			// configured, and the schema floor must not travel on its own:
			// the caller sends it as an explicit option, which outranks the
			// account's real value in the backend resolver. Only what the
			// merchant set on this order is safe to send; the backend still
			// applies the account's own defaults underneath.
			// Not the derived content either. PostOne and Direx accept a
			// configured `content`, and as an explicit option a description
			// built from line items would overwrite it. Without the account we
			// cannot tell whether one is configured, so only what the merchant
			// set on this order goes out.
			return $this->expand_dotted( $this->saved_for_order( $order, $carrier_slug ) );
		}

		$saved     = $this->saved_for_order( $order, $carrier_slug );
		$effective = array_replace(
			$this->schema_defaults( $carrier_slug ),
			$this->derived_content( $order, $carrier_slug ),
			$this->account_defaults( $account, $carrier_slug ),
			$saved
		);

		// A per-shipment handover field (mode, point) is an explicit choice only when the merchant saved it on
		// this order. An account default or a schema default must stay absent: the backend applies the account's
		// own settings itself, and a point sent here would count as one the merchant chose.
		foreach ( $handover_keys as $key ) {
			if ( array_key_exists( $key, $effective ) && ! array_key_exists( $key, $saved ) ) {
				unset( $effective[ $key ] );
			}
		}

		return $this->expand_dotted( $effective );
	}

	/**
	 * Keys of the metabox fields the backend words or looks up itself (it declares `choices` or a `source`).
	 *
	 * Always strict: an unreadable or invalid manifest is not "no such fields". Both callers sit on a create path
	 * (this class's for_order() and ShipmentService::build_carrier_options()); rendering never calls it and reads the
	 * lenient manifest instead.
	 *
	 * @param string $carrier_slug Carrier slug.
	 * @return array<int, string> Empty while the backend declares none (feature off).
	 * @throws \ShipBG\WooCommerce\API\Exceptions\ApiException When the manifest cannot be read or is not valid for the carrier.
	 */
	public function handover_field_keys( string $carrier_slug ): array {
		$entry = $this->carrier_service->get_carrier_manifest_strict( $carrier_slug );

		$keys = array();
		foreach ( CarrierFieldRegistry::for_surface( $entry, 'metabox' ) as $field ) {
			if ( empty( $field['choices'] ) && ! ( isset( $field['source'] ) && is_array( $field['source'] ) ) ) {
				continue;
			}
			foreach ( array( 'key', 'wire_key' ) as $name ) {
				if ( isset( $field[ $name ] ) && is_string( $field[ $name ] ) ) {
					$keys[] = $field[ $name ];
				}
			}
		}

		return array_values( array_unique( $keys ) );
	}

	/**
	 * Values the merchant saved against this order in the metabox.
	 *
	 * Only the active carrier's bag is ever saved, so every scalar
	 * non-structural key belongs to it.
	 *
	 * @param \WC_Order $order        The WooCommerce order.
	 * @param string    $carrier_slug Carrier slug.
	 * @return array<string, mixed>
	 */
	public function saved_for_order( \WC_Order $order, string $carrier_slug ): array {
		$saved = $order->get_meta( self::META_SAVED_SETTINGS );
		if ( ! is_array( $saved ) ) {
			return array();
		}

		$saved_carrier = sanitize_title( (string) ( $saved['courier'] ?? '' ) );
		if ( '' === $saved_carrier || $saved_carrier !== $carrier_slug ) {
			return array();
		}

		$overrides = array();
		foreach ( $saved as $key => $value ) {
			if ( is_scalar( $value ) && ! in_array( $key, self::STRUCTURAL_KEYS, true ) ) {
				$overrides[ (string) $key ] = $value;
			}
		}

		return $overrides;
	}

	/**
	 * Carrier defaults held by one specific courier account.
	 *
	 * Scoped to the account the order actually used. Merging the live and the
	 * sandbox bag was wrong: `courier_accounts` is unique per
	 * (merchant, domain, carrier, is_test), so both can exist at once, and the
	 * merge let a sandbox payer or office override a live account's settings
	 * on a real waybill.
	 *
	 * @since 1.8.5
	 *
	 * @param array<string, mixed> $account      One entry from GET /carrier-accounts.
	 * @param string               $carrier_slug Carrier slug.
	 *
	 * @return array<string, mixed>
	 */
	public function account_defaults( array $account, string $carrier_slug ): array {
		$settings = isset( $account['settings'] ) && is_array( $account['settings'] )
			? $account['settings']
			: array();

		$bag = isset( $settings[ $carrier_slug . '_defaults' ] ) && is_array( $settings[ $carrier_slug . '_defaults' ] )
			? $settings[ $carrier_slug . '_defaults' ]
			: array();

		return array_diff_key( $bag, array_flip( self::STRUCTURAL_KEYS ) );
	}

	/**
	 * The courier account this order's shipment belongs to.
	 *
	 * Checkout records the chosen account on the order, and
	 * OrderShipmentService sends the same id to the backend, so the options
	 * must be resolved against that account and no other.
	 *
	 * @since 1.8.5
	 *
	 * @param \WC_Order   $order        The WooCommerce order.
	 * @param string      $carrier_slug Carrier slug.
	 *
	 * @param string|null $account_id Explicitly selected account, or null to read the order.
	 * @return array<string, mixed>|null Null when the order names no account we can see.
	 */
	public function account_for_order( \WC_Order $order, string $carrier_slug, ?string $account_id = null ): ?array {
		$account_id = sanitize_text_field( null !== $account_id ? $account_id : (string) $order->get_meta( self::META_CARRIER_ACCOUNT ) );

		if ( '' === $account_id ) {
			return null;
		}

		foreach ( $this->accounts() as $account ) {
			if ( ! is_array( $account ) ) {
				continue;
			}

			$id      = isset( $account['id'] ) ? (string) $account['id'] : '';
			$carrier = isset( $account['carrier'] ) ? (string) $account['carrier'] : '';

			if ( $id === $account_id && $carrier === $carrier_slug ) {
				return $account;
			}
		}

		return null;
	}

	/**
	 * Insurance default from the actual selected account, never merged by slug.
	 *
	 * @param \WC_Order   $order WooCommerce order.
	 * @param string      $carrier Carrier slug.
	 * @param string|null $account_id Explicit account selection, if supplied.
	 * @return bool|null Null means unknown; leave the backend override absent.
	 */
	public function declared_value_enabled_for_order( \WC_Order $order, string $carrier, ?string $account_id = null ): ?bool {
		$account = $this->account_for_order( $order, $carrier, $account_id );
		if ( null === $account ) {
			return null;
		}
		$defaults = $this->account_defaults( $account, $carrier );
		return array_key_exists( 'declared_value_enabled', $defaults ) ? (bool) $defaults['declared_value_enabled'] : null;
	}

	/**
	 * The merchant's courier accounts, fetched once per request.
	 *
	 * @since 1.8.5
	 *
	 * @return array<int, mixed>
	 */
	private function accounts(): array {
		if ( null === $this->accounts_cache ) {
			$response = $this->carrier_service->list_accounts();
			$data     = isset( $response['data'] ) && is_array( $response['data'] )
				? $response['data']
				: $response;

			$this->accounts_cache = is_array( $data ) ? array_values( $data ) : array();
		}

		return $this->accounts_cache;
	}

	/**
	 * Field defaults declared on the carrier's Options DTO.
	 *
	 * Read from the manifest the metabox renders its form from, so there is
	 * one declaration rather than a second copy to keep in sync.
	 *
	 * @param string $carrier_slug Carrier slug.
	 * @return array<string, mixed>
	 */
	public function schema_defaults( string $carrier_slug ): array {
		if ( isset( $this->schema_cache[ $carrier_slug ] ) ) {
			return $this->schema_cache[ $carrier_slug ];
		}

		$manifest = $this->carrier_service->get_carrier_manifest();
		$entry    = isset( $manifest[ $carrier_slug ] ) && is_array( $manifest[ $carrier_slug ] )
			? $manifest[ $carrier_slug ]
			: array();

		$fields = isset( $entry['option_fields'] ) && is_array( $entry['option_fields'] )
			? $entry['option_fields']
			: array();

		$defaults = array();

		foreach ( $fields as $field ) {
			if ( ! is_array( $field ) || ! isset( $field['key'] ) ) {
				continue;
			}

			$surfaces = isset( $field['surfaces'] ) && is_array( $field['surfaces'] ) ? $field['surfaces'] : array();
			if ( ! in_array( 'metabox', $surfaces, true ) ) {
				continue;
			}

			$declared = array_key_exists( 'default', $field ) ? $field['default'] : null;
			$type     = isset( $field['type'] ) ? (string) $field['type'] : '';

			// An unticked checkbox posts false, so the metabox request always
			// carries one whether or not a default is declared. Matching that
			// is the difference between the two surfaces agreeing and drifting.
			if ( null === $declared && 'checkbox' === $type ) {
				$declared = false;
			}

			if ( null === $declared ) {
				continue;
			}

			$defaults[ (string) $field['key'] ] = $declared;
		}

		$this->schema_cache[ $carrier_slug ] = $defaults;

		return $defaults;
	}

	/**
	 * Goods description derived from the order's line items.
	 *
	 * Only for carriers that demand one and offer no field to type it in. It
	 * sits below the account default and the per-order value on purpose: a
	 * merchant who configured a description means it, and this is the floor
	 * that keeps a create from being refused outright.
	 *
	 * @since 1.8.5
	 *
	 * @param \WC_Order $order        The WooCommerce order.
	 * @param string    $carrier_slug Carrier slug.
	 *
	 * @return array<string, mixed>
	 */
	public function derived_content( \WC_Order $order, string $carrier_slug ): array {
		if ( ! in_array( $carrier_slug, self::CONTENT_REQUIRED_CARRIERS, true ) ) {
			return array();
		}

		$content = $this->content_from_items( $order );

		return '' === $content ? array() : array( 'content' => $content );
	}

	/**
	 * Join the order's line-item names into one goods description.
	 *
	 * @since 1.8.5
	 *
	 * @param \WC_Order $order The WooCommerce order.
	 *
	 * @return string Empty when the order has no nameable items.
	 */
	public function content_from_items( \WC_Order $order ): string {
		$names = array();

		foreach ( $order->get_items() as $item ) {
			$name = trim( (string) $item->get_name() );
			if ( '' !== $name ) {
				$names[] = $name;
			}
		}

		if ( empty( $names ) ) {
			return '';
		}

		$joined = wp_strip_all_tags( implode( ', ', $names ) );

		if ( mb_strlen( $joined ) > self::CONTENT_MAX_LENGTH ) {
			$joined = rtrim( mb_substr( $joined, 0, self::CONTENT_MAX_LENGTH - 3 ) ) . '...';
		}

		return $joined;
	}

	/**
	 * Rebuild dotted keys into the nested shape the metabox posts.
	 *
	 * Sameday declares `order.observation`, `order.client_internal_reference` and friends;
	 * Pigeon declares `service_codes.<code>`. The metabox stores them dotted,
	 * but `collectFormData()` splits each key on the dot before sending, so the
	 * carrier DTO receives `order: { observation: … }`. A surface without a
	 * form has to do the same, or the saved instruction lands in a key the
	 * backend does not read and quietly goes missing.
	 *
	 * @since 1.8.5
	 *
	 * @param array<string, mixed> $options Flat option values, keys possibly dotted.
	 *
	 * @return array<string, mixed>
	 */
	public function expand_dotted( array $options ): array {
		$expanded = array();

		foreach ( $options as $key => $value ) {
			$key = (string) $key;

			// strpos, not str_contains: the plugin declares WordPress 5.0 as its
			// floor and the polyfill only arrived in 5.9.
			if ( false === strpos( $key, '.' ) ) {
				$expanded[ $key ] = $value;
				continue;
			}

			$segments = explode( '.', $key );
			$leaf     = array_pop( $segments );
			$cursor   = &$expanded;

			foreach ( $segments as $segment ) {
				if ( ! isset( $cursor[ $segment ] ) || ! is_array( $cursor[ $segment ] ) ) {
					$cursor[ $segment ] = array();
				}

				$cursor = &$cursor[ $segment ];
			}

			$cursor[ $leaf ] = $value;
			unset( $cursor );
		}

		return $expanded;
	}

	/**
	 * Carrier defaults for every carrier, resolved per account.
	 *
	 * The metabox renders a tab per carrier and used to fill them from
	 * `array_merge(live, test)`, which handed the slug to whichever bag came
	 * last. That is the same defect the row had: a sandbox account could set
	 * the payer on a live order. The account this order names wins for its own
	 * carrier; for the rest an unambiguous single account is used, and an
	 * ambiguous pair contributes nothing rather than a guess.
	 *
	 * @since 1.8.5
	 *
	 * @param \WC_Order $order The WooCommerce order, or null on screens without one.
	 *
	 * @return array<string, array<string, mixed>> Carrier slug to defaults.
	 */
	public function defaults_by_carrier( ?\WC_Order $order ): array {
		$named = null;

		if ( $order instanceof \WC_Order ) {
			$named = sanitize_text_field( (string) $order->get_meta( self::META_CARRIER_ACCOUNT ) );
			$named = '' === $named ? null : $named;
		}

		$by_slug = array();

		foreach ( $this->accounts() as $account ) {
			if ( ! is_array( $account ) || ! isset( $account['carrier'] ) ) {
				continue;
			}

			$id = isset( $account['id'] ) ? (string) $account['id'] : '';

			// A disabled account cannot ship, so it cannot be a candidate for
			// a new one either — GET /carrier-accounts returns it, unlike the
			// defaults endpoint this replaced, which filtered is_active. Left
			// in, a disabled sandbox row beside a live one made the pair look
			// ambiguous and dropped the whole bag, and the form then fell back
			// to the declared defaults: a configured SENDER became RECEIVER.
			//
			// An account the order names is kept whatever its state. It is the
			// account that order ships on, and substituting another one would
			// hide that it has been disabled.
			if ( empty( $account['is_active'] ) && ( null === $named || $id !== $named ) ) {
				continue;
			}

			$slug               = (string) $account['carrier'];
			$by_slug[ $slug ][] = $account;
		}

		$defaults = array();

		foreach ( $by_slug as $slug => $candidates ) {
			$chosen = null;

			foreach ( $candidates as $candidate ) {
				if ( null !== $named && isset( $candidate['id'] ) && (string) $candidate['id'] === $named ) {
					$chosen = $candidate;
					break;
				}
			}

			if ( null === $chosen && 1 === count( $candidates ) ) {
				$chosen = $candidates[0];
			}

			if ( null === $chosen ) {
				continue;
			}

			$settings = isset( $chosen['settings'] ) && is_array( $chosen['settings'] )
				? $chosen['settings']
				: array();

			$bag = isset( $settings[ $slug . '_defaults' ] ) && is_array( $settings[ $slug . '_defaults' ] )
				? $settings[ $slug . '_defaults' ]
				: array();

			$defaults[ $slug ] = array_merge(
				$bag,
				array(
					'carrier'       => $slug,
					'sender'        => isset( $settings['sender'] ) && is_array( $settings['sender'] ) ? $settings['sender'] : array(),
					'sender_config' => isset( $settings['sender_config'] ) && is_array( $settings['sender_config'] ) ? $settings['sender_config'] : array(),
					'service_code'  => $settings['default_service_code'] ?? null,
					'is_test'       => (bool) ( $chosen['is_test'] ?? false ),
				)
			);
		}

		return $defaults;
	}
}
