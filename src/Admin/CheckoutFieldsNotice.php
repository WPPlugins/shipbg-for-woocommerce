<?php
/**
 * CheckoutFieldsNotice file.
 *
 * @package ShipBG\WooCommerce
 * @since   1.0.0
 */

namespace ShipBG\WooCommerce\Admin;

use ShipBG\WooCommerce\API\Exceptions\ApiException;
use ShipBG\WooCommerce\Core\Logger;
use ShipBG\WooCommerce\Services\CarrierService;
use ShipBG\WooCommerce\Services\DefaultCustomerLocation;
use ShipBG\WooCommerce\Services\ParcelCalculator;
use ShipBG\WooCommerce\Shipping\OptimizedFieldsMutator;

defined( 'ABSPATH' ) || exit;

/**
 * Checkout fields health-check notice.
 *
 * Hooks into admin_notices and — for Classic Checkout — into
 * woocommerce_checkout_fields (priority 9999) to capture the final
 * field configuration after all third-party plugins have run.
 *
 * @since 1.0.0
 */
class CheckoutFieldsNotice {

	/**
	 * Transient key for cached field-state snapshot.
	 * Expires after 1 hour; cleared when WC settings are saved.
	 * The suffix changes with the cached issue format or the checks, so an
	 * update never shows issues computed by older checks (v3: office/locker
	 * renders no longer store City and Street address issues).
	 *
	 * @var string
	 */
	const TRANSIENT_KEY = 'shipbg_checkout_field_issues_v3';

	/**
	 * Stable identifier for the persistent-dismiss mechanism.
	 *
	 * @var string
	 */
	const NOTICE_ID = 'checkout_fields';

	/**
	 * Transient TTL in seconds.
	 *
	 * @var int
	 */
	const TRANSIENT_TTL = HOUR_IN_SECONDS;

	/**
	 * Reads the store's carriers and what each needs; null where the store is
	 * not connected to ShipBG.
	 *
	 * @var CarrierService|null
	 */
	private $carrier_service;

	/**
	 * Fully-filtered checkout fields captured at priority 9999.
	 * Populated on the frontend (checkout page) and stored in a transient.
	 *
	 * @var array<string, array<string, mixed>>|null
	 * @phpstan-ignore property.onlyWritten
	 */
	private $captured_fields = null;

	/**
	 * Constructor.
	 *
	 * @param CarrierService|null $carrier_service Reads the store's carriers; null where the store is not connected.
	 */
	public function __construct( ?CarrierService $carrier_service = null ) {
		$this->carrier_service = $carrier_service;
	}

	/**
	 * Register WordPress hooks.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function init_hooks(): void {
		// Capture the fully-filtered field list on the checkout page (Classic).
		add_filter( 'woocommerce_checkout_fields', array( $this, 'capture_checkout_fields' ), 9999 );

		// Show admin notice.
		add_action( 'admin_notices', array( $this, 'maybe_show_notice' ) );

		// Clear transient when WC settings are saved so notice re-evaluates.
		add_action( 'woocommerce_settings_saved', array( $this, 'clear_cache' ) );
	}

	// -------------------------------------------------------------------------
	// Field capture (Classic Checkout — runs on frontend)
	// -------------------------------------------------------------------------

	/**
	 * Capture the fully-filtered checkout fields and persist them.
	 *
	 * Hooked at priority 9999 so we see the field array after every other
	 * plugin has made its changes. We store the result in a transient so the
	 * admin notice can read it without re-running the filter chain.
	 *
	 * @since  1.0.0
	 * @param  array<string, array<string, mixed>> $fields WooCommerce checkout fields.
	 * @return array<string, array<string, mixed>>         Unmodified fields (pass-through).
	 */
	public function capture_checkout_fields( array $fields ): array {
		// Only capture on an actual checkout page load, not admin.
		if ( is_admin() ) {
			return $fields;
		}

		// With an office/locker rate chosen ShipBG itself makes the address
		// optional, so this render does not show what address delivery
		// requires. Keep the issues of the last address render.
		if ( $this->has_pickup_relaxed_fields( $fields ) ) {
			return $fields;
		}

		$issues = $this->analyse_classic_fields( $fields );
		set_transient( self::TRANSIENT_KEY, $issues, self::TRANSIENT_TTL );

		return $fields;
	}

	/**
	 * Whether ShipBG relaxed any address field for an office/locker rate.
	 *
	 * @param  array<string, array<string, mixed>> $fields WooCommerce checkout fields.
	 * @return bool
	 */
	private function has_pickup_relaxed_fields( array $fields ): bool {
		foreach ( array( 'billing', 'shipping' ) as $section ) {
			if ( empty( $fields[ $section ] ) || ! is_array( $fields[ $section ] ) ) {
				continue;
			}
			foreach ( $fields[ $section ] as $field ) {
				if ( OptimizedFieldsMutator::is_relaxed_for_pickup( $field ) ) {
					return true;
				}
			}
		}

		return false;
	}

	// -------------------------------------------------------------------------
	// Admin notice
	// -------------------------------------------------------------------------

	/**
	 * Show the consolidated notice when required fields have problems.
	 *
	 * @since  1.0.0
	 * @return void
	 */
	public function maybe_show_notice(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$issues = $this->get_issues();

		if ( empty( $issues ) ) {
			return;
		}

		// Persistent dismissal, keyed to the exact set of issues. If a new or
		// different field issue appears later, the signature changes and the
		// notice re-surfaces instead of staying silently hidden.
		$signature = $this->issues_signature( $issues );

		if ( DismissibleNotices::is_dismissed( self::NOTICE_ID, $signature ) ) {
			return;
		}

		$settings_url = admin_url( 'admin.php?page=wc-settings&tab=account' );
		$using_blocks = $this->is_blocks_checkout();

		$checkout_edit_url = '';
		if ( $using_blocks ) {
			/** Checkout page id. @var int $checkout_page_id */
			$checkout_page_id  = (int) wc_get_page_id( 'checkout' );
			$checkout_edit_url = $checkout_page_id > 0
				? (string) get_edit_post_link( $checkout_page_id )
				: admin_url( 'post.php' );
		}

		$issue_count = count( $issues );

		wp_enqueue_script(
			'shipbg-rest-client',
			plugins_url( 'assets/js/utils/rest-client.js', SHIPBG_PLUGIN_FILE ),
			array( 'jquery' ),
			SHIPBG_VERSION,
			true
		);

		wp_localize_script(
			'shipbg-rest-client',
			'shipbg_rest',
			\ShipBG\WooCommerce\API\Client::rest_script_data()
		);

		wp_register_script( 'shipbg-checkout-fields-notice', false, array( 'shipbg-rest-client' ), defined( 'SHIPBG_VERSION' ) ? SHIPBG_VERSION : '1.0.0', true );
		wp_enqueue_script( 'shipbg-checkout-fields-notice' );

		$script = '(function(){'
			. 'var btn=document.querySelector(".shipbg-fix-phone-btn");'
			. 'if(!btn){return;}'
			. 'btn.addEventListener("click",function(e){'
			. 'e.preventDefault();'
			. 'var originalText=btn.textContent;'
			. 'btn.textContent=' . wp_json_encode( __( 'Applying…', 'shipbg-for-woocommerce' ) ) . ';'
			. 'btn.disabled=true;'
			. 'window.ShipBGRestClient.post("checkout/fix-phone",{})'
			. '.then(function(response){'
			. 'if(response.success){window.location.reload();return;}'
			. 'btn.textContent=originalText;btn.disabled=false;'
			. '})'
			. '.catch(function(){btn.textContent=originalText;btn.disabled=false;});'
			. '});'
			. '}());';

		wp_add_inline_script( 'shipbg-checkout-fields-notice', $script );
		?>
		<div class="notice notice-error shipbg-checkout-fields-notice" style="border-left-width:4px;padding:12px 16px;" <?php echo wp_kses_post( DismissibleNotices::container_attrs( self::NOTICE_ID, $signature ) ); ?>>
			<h3 style="margin:0 0 8px;font-size:14px;display:flex;align-items:center;gap:8px;">
				<span style="font-size:18px;">⚠️</span>
				<?php
				echo esc_html(
					sprintf(
						/* translators: %d: number of field issues found */
						_n(
							'ShipBG: %d checkout field issue will prevent shipment creation',
							'ShipBG: %d checkout field issues will prevent shipment creation',
							$issue_count,
							'shipbg-for-woocommerce'
						),
						$issue_count
					)
				);
				?>
			</h3>

			<p style="margin:0 0 8px;color:#3c434a;">
				<?php esc_html_e( 'ShipBG needs the following fields to be present and required at checkout in order to create shipment labels with carriers:', 'shipbg-for-woocommerce' ); ?>
			</p>

			<ul style="margin:0 0 12px;padding-left:20px;color:#3c434a;">
				<?php foreach ( $issues as $issue ) : ?>
				<li style="margin-bottom:4px;">
					<strong><?php echo esc_html( $issue['label'] ); ?></strong>
					<?php if ( ! empty( $issue['detail'] ) ) : ?>
					— <span style="color:#646970;"><?php echo esc_html( $issue['detail'] ); ?></span>
					<?php endif; ?>

					<?php if ( ! empty( $issue['fix_phone'] ) ) : ?>
					<button type="button"
						class="button button-small shipbg-fix-phone-btn"
						style="margin-left:8px;vertical-align:middle;">
						<?php esc_html_e( 'Fix automatically', 'shipbg-for-woocommerce' ); ?>
					</button>
					<?php endif; ?>
				</li>
				<?php endforeach; ?>
			</ul>

			<p style="margin:0;font-size:13px;color:#646970;">
				<?php if ( $using_blocks ) : ?>
					<?php esc_html_e( 'Using Checkout block?', 'shipbg-for-woocommerce' ); ?>
					<?php if ( $checkout_edit_url ) : ?>
					<a href="<?php echo esc_url( $checkout_edit_url ); ?>"><?php esc_html_e( 'Edit checkout page', 'shipbg-for-woocommerce' ); ?></a>
						<?php esc_html_e( '→ click the Billing / Shipping Address block → review required fields.', 'shipbg-for-woocommerce' ); ?>
					<?php endif; ?>
					<?php esc_html_e( 'Or use', 'shipbg-for-woocommerce' ); ?>
					<a href="<?php echo esc_url( $settings_url ); ?>"><?php esc_html_e( 'WooCommerce → Settings → Accounts & Privacy', 'shipbg-for-woocommerce' ); ?></a>
					<?php esc_html_e( 'to adjust field visibility.', 'shipbg-for-woocommerce' ); ?>
				<?php else : ?>
					<?php esc_html_e( 'Adjust field visibility in', 'shipbg-for-woocommerce' ); ?>
					<a href="<?php echo esc_url( $settings_url ); ?>"><?php esc_html_e( 'WooCommerce → Settings → Accounts & Privacy', 'shipbg-for-woocommerce' ); ?></a>
					<?php esc_html_e( 'or check if another plugin is removing required fields.', 'shipbg-for-woocommerce' ); ?>
				<?php endif; ?>
			</p>
			<p style="margin:8px 0 0;">
				<?php echo wp_kses_post( DismissibleNotices::dismiss_button() ); ?>
			</p>
		</div>

		<?php
	}

	// -------------------------------------------------------------------------
	// Issue detection
	// -------------------------------------------------------------------------

	/**
	 * Get the list of current field issues.
	 *
	 * Checks the transient first (populated by Classic Checkout capture).
	 * Falls back to a direct option-based check for fields WooCommerce
	 * exposes as native settings (phone, company, address_2).
	 *
	 * @since  1.0.0
	 * @return array<int, array{label: string, detail: string, fix_phone?: bool, recipient_email?: bool}> Issue list.
	 */
	public function get_issues(): array {
		// Try the transient captured from the last live checkout page load.
		$cached = get_transient( self::TRANSIENT_KEY );

		// Transient not set yet (no one has visited checkout since last clear):
		// fall back to checking the WooCommerce native options only — these
		// cover the most common cases without needing the filter pipeline.
		$issues = is_array( $cached ) ? $cached : $this->analyse_native_options();

		return $this->for_active_carriers( $issues );
	}

	/**
	 * Name the carriers behind the recipient-email issue, or drop the issue
	 * when the store uses none of them.
	 *
	 * The carrier manifest says which carriers need the email and the store's
	 * carrier accounts say which it uses; CarrierService caches both. When
	 * either cannot be read, or the manifest does not say it for a carrier the
	 * store uses (a backend from before the rule was published), the issue
	 * stays as captured.
	 *
	 * @param  array<int, array{label: string, detail: string, fix_phone?: bool, recipient_email?: bool}> $issues Issues.
	 * @return array<int, array{label: string, detail: string, fix_phone?: bool, recipient_email?: bool}>
	 */
	private function for_active_carriers( array $issues ): array {
		if ( null === $this->carrier_service || ! in_array( true, array_column( $issues, 'recipient_email' ), true ) ) {
			return $issues;
		}

		$manifest = $this->carrier_service->get_carrier_manifest();
		if ( array() === $manifest ) {
			return $issues;
		}

		try {
			$accounts = $this->carrier_service->get_active_carriers();
		} catch ( ApiException $e ) {
			Logger::error( 'Checkout field check could not read the carrier accounts: ' . $e->getMessage() );

			return $issues;
		}

		$carriers = array();
		foreach ( $accounts as $account ) {
			$slug  = isset( $account['carrier'] ) ? (string) $account['carrier'] : '';
			$entry = isset( $manifest[ $slug ] ) && is_array( $manifest[ $slug ] ) ? $manifest[ $slug ] : array();
			if ( ! array_key_exists( 'requires_recipient_email', $entry ) ) {
				return $issues;
			}
			if ( true === $entry['requires_recipient_email'] ) {
				$carriers[ $slug ] = (string) ( $entry['name'] ?? $slug );
			}
		}

		$kept = array();
		foreach ( $issues as $issue ) {
			if ( ! empty( $issue['recipient_email'] ) ) {
				if ( array() === $carriers ) {
					continue;
				}
				$issue['detail'] = sprintf(
					/* translators: %s: carrier names, e.g. BoxNow. */
					__( '%s needs the recipient\'s email to create shipments.', 'shipbg-for-woocommerce' ),
					implode( ', ', $carriers )
				);
			}
			$kept[] = $issue;
		}

		return $kept;
	}

	/**
	 * Build the step-5 preflight checklist.
	 *
	 * Shared by the wizard page render (SetupWizard) and the live "re-test"
	 * REST endpoint (WizardEndpoint) so both surfaces stay identical. Labels
	 * are state-dependent: a failing check states the problem and that it can
	 * be auto-fixed; a passing check states the resolved state.
	 *
	 * @since  1.7.1
	 * @return array<string, array<string, mixed>>
	 */
	public function get_preflight_checks(): array {
		$phone_ok                = $this->is_phone_required_by_native_option();
		$zone_coverage           = ShippingZoneSetup::coverage();
		$zones_ok                = $zone_coverage['configured'];
		$default_location_status = DefaultCustomerLocation::status();
		$blocks_checkout         = $this->is_blocks_checkout();

		$parcel_detail = sprintf(
			/* translators: 1: weight, 2: weight unit, 3: length, 4: width, 5: height, 6: dimension unit */
			__( '%1$s %2$s, %3$s×%4$s×%5$s %6$s', 'shipbg-for-woocommerce' ),
			ParcelCalculator::default_option( 'shipbg_default_weight' ),
			get_option( 'woocommerce_weight_unit', 'kg' ),
			ParcelCalculator::default_option( 'shipbg_default_length' ),
			ParcelCalculator::default_option( 'shipbg_default_width' ),
			ParcelCalculator::default_option( 'shipbg_default_height' ),
			get_option( 'woocommerce_dimension_unit', 'cm' )
		);

		$checks = array(
			'phone'    => array(
				'ok'        => $phone_ok,
				'label'     => $phone_ok
					? __( 'Phone number is required at checkout', 'shipbg-for-woocommerce' )
					: __( "Customers aren't asked for a phone number yet", 'shipbg-for-woocommerce' ),
				'fixable'   => true,
				'fixAction' => 'fix_phone',
				'fixLabel'  => __( 'Make it required', 'shipbg-for-woocommerce' ),
			),
			'zones'    => array(
				'ok'        => $zones_ok,
				'label'     => $zones_ok
					? sprintf(
						/* translators: %d: number of WooCommerce shipping zones with ShipBG enabled. */
						_n( 'ShipBG is active in %d shipping zone', 'ShipBG is active in %d shipping zones', $zone_coverage['enabled_zone_count'], 'shipbg-for-woocommerce' ),
						$zone_coverage['enabled_zone_count']
					)
					: __( "ShipBG isn't enabled in a WooCommerce shipping zone yet", 'shipbg-for-woocommerce' ),
				'fixable'   => ! $zones_ok,
				'fixAction' => $zones_ok ? '' : 'setup_zones',
				'fixLabel'  => $zones_ok ? '' : __( 'Enable in all zones', 'shipbg-for-woocommerce' ),
			),
			'location' => array(
				'ok'        => $default_location_status['ok'],
				'label'     => $this->default_customer_location_label( $default_location_status['code'] ),
				'fixable'   => $default_location_status['fixable'],
				'fixAction' => $default_location_status['fixable'] ? 'set_default_location' : '',
				'fixLabel'  => __( 'Use shop base address', 'shipbg-for-woocommerce' ),
			),
			'parcel'   => array(
				'ok'      => true,
				'label'   => sprintf(
					/* translators: %s: configured default parcel summary, e.g. "1 kg, 20×15×10 cm" */
					__( 'Default parcel size set: %s', 'shipbg-for-woocommerce' ),
					$parcel_detail
				),
				'fixable' => false,
			),
			'checkout' => array(
				'ok'      => true,
				'label'   => $blocks_checkout
					? __( 'Blocks checkout detected and supported', 'shipbg-for-woocommerce' )
					: __( 'Classic checkout detected and supported', 'shipbg-for-woocommerce' ),
				'fixable' => false,
			),
		);

		foreach ( $this->get_issues() as $issue ) {
			$label = $issue['label'];
			if ( ! empty( $issue['detail'] ) ) {
				$label .= ' — ' . $issue['detail'];
			}
			$checks[] = array(
				'ok'        => false,
				'label'     => $label,
				'fixable'   => ! empty( $issue['fix_phone'] ),
				'fixAction' => ! empty( $issue['fix_phone'] ) ? 'fix_phone' : '',
				'fixLabel'  => ! empty( $issue['fix_phone'] ) ? __( 'Make it required', 'shipbg-for-woocommerce' ) : '',
			);
		}

		return $checks;
	}

	/**
	 * Present actionable store checks without changing any merchant settings.
	 *
	 * @return array<string, array<string, mixed>> Checks for the checkout appearance step.
	 */
	public function get_wizard_checks(): array {
		$checks = array_intersect_key( $this->get_preflight_checks(), array_flip( array( 'phone', 'zones', 'location' ) ) );
		if ( ! $checks['location']['ok'] && ! $checks['location']['fixable'] ) {
			$checks['location']['fixUrl'] = admin_url( 'admin.php?page=wc-settings&tab=general' );
		}
		if ( $checks['zones']['ok'] ) {
			$checks = $this->insert_after( $checks, 'zones', 'other_methods', $this->other_methods_check() );
		}
		$issues           = array_values( array_filter( $this->get_issues(), static fn( array $issue ): bool => empty( $issue['fix_phone'] ) ) );
		$checks['fields'] = array(
			'ok'      => empty( $issues ),
			'label'   => empty( $issues )
				? __( 'Other checkout fields are ready', 'shipbg-for-woocommerce' )
				: sprintf( /* translators: %s: checkout fields needing attention. */ __( 'Check these fields: %s', 'shipbg-for-woocommerce' ), implode( ', ', array_column( $issues, 'label' ) ) ),
			'fixable' => false,
			'fixUrl'  => $this->is_blocks_checkout()
				? get_edit_post_link( wc_get_page_id( 'checkout' ), 'raw' )
				: admin_url( 'admin.php?page=wc-settings&tab=account' ),
		);
		return $checks;
	}

	/**
	 * Warn about other shipping methods that show next to ShipBG at checkout.
	 *
	 * Not a blocker: a merchant may keep, say, local pickup on purpose. The
	 * check names the methods and links to the zone that lists them.
	 *
	 * @return array<string, mixed>
	 */
	private function other_methods_check(): array {
		$zones = ShippingZoneSetup::other_methods_beside_shipbg();
		if ( array() === $zones ) {
			return array(
				'ok'      => true,
				'label'   => __( 'Only ShipBG delivery options show at checkout', 'shipbg-for-woocommerce' ),
				'fixable' => false,
			);
		}

		$parts = array();
		foreach ( $zones as $zone ) {
			$parts[] = sprintf(
				/* translators: 1: shipping method names, e.g. "Flat rate, Free shipping", 2: WooCommerce shipping zone name. */
				__( '%1$s (zone %2$s)', 'shipbg-for-woocommerce' ),
				implode( ', ', $zone['methods'] ),
				$zone['zone_name']
			);
		}

		$single = 1 === count( $zones );

		return array(
			'ok'       => false,
			'label'    => sprintf(
				/* translators: %s: shipping methods with their zone, e.g. "Flat rate, Free shipping (zone Bulgaria)". */
				__( 'Other shipping methods show next to ShipBG: %s. Customers see them as extra choices beside the ShipBG delivery options. Turn them off in the zone if ShipBG should be the only choice.', 'shipbg-for-woocommerce' ),
				implode( '; ', $parts )
			),
			'fixable'  => false,
			'fixUrl'   => $single
				? admin_url( 'admin.php?page=wc-settings&tab=shipping&zone_id=' . $zones[0]['zone_id'] )
				: admin_url( 'admin.php?page=wc-settings&tab=shipping' ),
			'fixLabel' => $single
				? __( 'Open the zone', 'shipbg-for-woocommerce' )
				: __( 'Open shipping zones', 'shipbg-for-woocommerce' ),
		);
	}

	/**
	 * Insert a keyed entry right after another key, keeping the order.
	 *
	 * @param array<string, mixed> $items Ordered entries.
	 * @param string               $after Key to insert after.
	 * @param string               $key   New key.
	 * @param mixed                $value New value.
	 * @return array<string, mixed>
	 */
	private function insert_after( array $items, string $after, string $key, $value ): array {
		$result = array();
		foreach ( $items as $item_key => $item ) {
			$result[ $item_key ] = $item;
			if ( $item_key === $after ) {
				$result[ $key ] = $value;
			}
		}

		return $result;
	}

	/**
	 * Human-readable setup label for the default customer location requirement.
	 *
	 * @param  string $code Status code from DefaultCustomerLocation.
	 * @return string
	 */
	private function default_customer_location_label( string $code ): string {
		if ( 'base' === $code ) {
			return __( 'Default customer location uses your shop base address', 'shipbg-for-woocommerce' );
		}

		if ( 'base_incomplete' === $code ) {
			return __( 'Shop base address needs a country and city before ShipBG can use it for initial checkout rates', 'shipbg-for-woocommerce' );
		}

		return __( 'WooCommerce default customer location is not set to your shop base address', 'shipbg-for-woocommerce' );
	}

	/**
	 * Analyse the fully-filtered Classic Checkout field array for issues.
	 *
	 * Checks the combined billing + shipping field arrays after all plugins
	 * have had a chance to modify them.
	 *
	 * @since  1.0.0
	 * @param  array<string, array<string, mixed>> $fields All checkout fields keyed by section.
	 * @return array<int, array{label: string, detail: string, fix_phone?: bool, recipient_email?: bool}> Issues found.
	 */
	private function analyse_classic_fields( array $fields ): array {
		$billing  = isset( $fields['billing'] ) && is_array( $fields['billing'] ) ? $fields['billing'] : array();
		$shipping = isset( $fields['shipping'] ) && is_array( $fields['shipping'] ) ? $fields['shipping'] : array();
		$issues   = array();

		// --- Name ---
		// The label carries first and last name joined, so one active name
		// field (e.g. a single "full name" field) is enough.
		$name_ok = $this->is_field_active( $billing, 'billing_first_name' )
			|| $this->is_field_active( $billing, 'billing_last_name' )
			|| $this->is_field_active( $shipping, 'shipping_first_name' )
			|| $this->is_field_active( $shipping, 'shipping_last_name' );

		if ( ! $name_ok ) {
			$issues[] = array(
				'label'  => __( 'Name', 'shipbg-for-woocommerce' ),
				'detail' => __( 'Neither billing nor shipping name field is active. Recipients will have no name on their shipment label.', 'shipbg-for-woocommerce' ),
			);
		}

		// --- Phone (billing only — WC has no shipping phone) ---
		if ( ! $this->is_field_active( $billing, 'billing_phone' ) ) {
			$issues[] = array(
				'label'     => __( 'Billing phone', 'shipbg-for-woocommerce' ),
				'detail'    => __( 'Hidden or not required. All carriers need a recipient phone number.', 'shipbg-for-woocommerce' ),
				'fix_phone' => true,
			);
		}

		// --- Email (billing only) ---
		// Only some carriers need it; get_issues() names them, and drops this
		// issue when the store uses none of them.
		if ( ! $this->is_field_active( $billing, 'billing_email' ) ) {
			$issues[] = array(
				'label'           => __( 'Billing email', 'shipbg-for-woocommerce' ),
				'detail'          => __( 'Some carriers need the recipient\'s email to create shipments.', 'shipbg-for-woocommerce' ),
				'recipient_email' => true,
			);
		}

		// --- City ---
		$city_billing_ok  = $this->is_field_active( $billing, 'billing_city' );
		$city_shipping_ok = $this->is_field_active( $shipping, 'shipping_city' );

		if ( ! $city_billing_ok && ! $city_shipping_ok ) {
			$issues[] = array(
				'label'  => __( 'City', 'shipbg-for-woocommerce' ),
				'detail' => __( 'Required for rate calculation and shipment routing.', 'shipbg-for-woocommerce' ),
			);
		}

		// --- Country ---
		$country_billing_ok  = $this->is_field_active( $billing, 'billing_country' );
		$country_shipping_ok = $this->is_field_active( $shipping, 'shipping_country' );

		if ( ! $country_billing_ok && ! $country_shipping_ok ) {
			$issues[] = array(
				'label'  => __( 'Country', 'shipbg-for-woocommerce' ),
				'detail' => __( 'Required for international shipping and carrier selection.', 'shipbg-for-woocommerce' ),
			);
		}

		// --- Street address (address_1) ---
		// Only a hard requirement for door-to-door delivery.
		// We flag it if BOTH billing and shipping address_1 are gone,
		// with a note that it only matters for door-to-door shipments.
		$addr_billing_ok  = $this->is_field_active( $billing, 'billing_address_1' );
		$addr_shipping_ok = $this->is_field_active( $shipping, 'shipping_address_1' );

		if ( ! $addr_billing_ok && ! $addr_shipping_ok ) {
			$issues[] = array(
				'label'  => __( 'Street address', 'shipbg-for-woocommerce' ),
				'detail' => __( 'Required for door-to-door deliveries. Office/locker shipments are not affected.', 'shipbg-for-woocommerce' ),
			);
		}

		return $issues;
	}

	/**
	 * Fallback analysis using WooCommerce native options only.
	 *
	 * Used when no transient is available (no recent checkout page visit).
	 * Only covers fields that WooCommerce exposes via built-in settings;
	 * third-party plugin removals are not detected here.
	 *
	 * @since  1.0.0
	 * @return array<int, array{label: string, detail: string, fix_phone?: bool}> Issues found.
	 */
	private function analyse_native_options(): array {
		$issues = array();

		// Phone: woocommerce_checkout_phone_field = required | optional | hidden.
		$phone_setting = (string) get_option( 'woocommerce_checkout_phone_field', 'required' );

		if ( 'required' !== $phone_setting ) {
			$detail = 'optional' === $phone_setting
				? __( 'Set to optional — customers may skip it. All carriers need a phone number.', 'shipbg-for-woocommerce' )
				: __( 'Hidden — customers cannot enter a phone number. Shipment creation will fail.', 'shipbg-for-woocommerce' );

			$issues[] = array(
				'label'     => __( 'Billing phone', 'shipbg-for-woocommerce' ),
				'detail'    => $detail,
				'fix_phone' => true,
			);
		}

		return $issues;
	}

	/**
	 * Whether WooCommerce's native billing-phone setting is required.
	 *
	 * WooCommerce treats a missing option as its default "required" state, so
	 * the wizard must not report a missing option as an optional phone field.
	 *
	 * @return bool True when checkout phone is required.
	 */
	private function is_phone_required_by_native_option(): bool {
		return 'required' === get_option( 'woocommerce_checkout_phone_field', 'required' );
	}

	/**
	 * Determine whether a specific checkout field is active and required.
	 *
	 * A field is considered "not active" if any of the following are true:
	 * - The key is absent from the fields array (removed by a plugin/filter).
	 * - The field has 'type' => 'hidden'.
	 * - The field's 'class' array contains 'hidden' or 'form-row-hidden'.
	 *
	 * A field is considered "not required" but still present if:
	 * - The 'required' key is false/absent.
	 *   (We still warn: optional fields can lead to empty data.)
	 *
	 * Note: for core fields like phone, email, first_name, last_name, city,
	 * country, and address_1 we treat missing OR non-required the same way —
	 * a customer who leaves them blank breaks shipment creation just as much
	 * as the field being gone.
	 *
	 * @since  1.0.0
	 * @param  array<string, mixed> $section_fields Fields for one checkout section (billing/shipping).
	 * @param  string               $field_key      Full field key e.g. 'billing_phone'.
	 * @return bool True if the field exists AND is not hidden.
	 */
	private function is_field_active( array $section_fields, string $field_key ): bool {
		if ( ! isset( $section_fields[ $field_key ] ) ) {
			return false;
		}

		$field = $section_fields[ $field_key ];

		if ( ! is_array( $field ) ) {
			return false;
		}

		// Hidden input type.
		if ( isset( $field['type'] ) && 'hidden' === $field['type'] ) {
			return false;
		}

		// CSS-hidden class patterns used by plugins.
		$classes = isset( $field['class'] ) ? (array) $field['class'] : array();

		if ( in_array( 'hidden', $classes, true ) || in_array( 'form-row-hidden', $classes, true ) ) {
			return false;
		}

		// Not required (treated as a problem for our critical fields).
		if ( empty( $field['required'] ) ) {
			return false;
		}

		return true;
	}

	// -------------------------------------------------------------------------
	// Blocks checkout detection
	// -------------------------------------------------------------------------

	/**
	 * Detect whether the WooCommerce Blocks checkout is active.
	 *
	 * @since  1.0.0
	 * @return bool
	 */
	public function is_blocks_checkout(): bool {
		if ( ! function_exists( 'wc_get_page_id' ) || ! function_exists( 'has_block' ) ) {
			return false;
		}

		$checkout_page_id = (int) wc_get_page_id( 'checkout' );

		if ( $checkout_page_id <= 0 ) {
			return false;
		}

		return has_block( 'woocommerce/checkout', $checkout_page_id );
	}

	// -------------------------------------------------------------------------
	// Cache helpers
	// -------------------------------------------------------------------------

	/**
	 * Build a stable signature for the current set of issues.
	 *
	 * Used so a persistent dismissal only suppresses the notice while the same
	 * problems persist; a different/new issue produces a new signature and the
	 * notice returns.
	 *
	 * @param  array<int, array{label: string, detail: string, fix_phone?: bool, recipient_email?: bool}> $issues Issue list.
	 * @return string Hash of the sorted issue labels.
	 */
	private function issues_signature( array $issues ): string {
		$labels = array_map(
			static fn ( array $issue ): string => (string) ( $issue['label'] ?? '' ),
			$issues
		);
		sort( $labels );

		return md5( implode( '|', $labels ) );
	}

	/**
	 * Clear the transient cache so issues are re-evaluated on next load.
	 *
	 * @since  1.0.0
	 * @return void
	 */
	public function clear_cache(): void {
		delete_transient( self::TRANSIENT_KEY );
	}
}
