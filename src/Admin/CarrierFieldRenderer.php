<?php
/**
 * Carrier field renderer.
 *
 * @package ShipBG\WooCommerce\Admin
 */

declare(strict_types=1);

namespace ShipBG\WooCommerce\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders one schema field to WooCommerce admin markup by delegating to the
 * standard woocommerce_wp_* field helpers (select / checkbox / text_input /
 * textarea_input). For async_select fields — where the option list is fetched
 * at runtime via JS — the hand-rolled <p class="form-field"> block is
 * reproduced exactly as it appears in the metabox template, so that converting
 * the template to call this renderer yields byte-identical HTML.
 *
 * This is the ONLY renderer for both settings and metabox surfaces; JS never
 * constructs fields or sets values server-side.
 */
final class CarrierFieldRenderer {

	/**
	 * Carrier slug this renderer emits fields for (e.g. 'econt').
	 *
	 * @var string
	 */
	private string $carrier;

	/**
	 * Environment prefix used to build settings-surface element ids
	 * (e.g. '' for production, 'sandbox-' for the sandbox tab). Only consulted
	 * when rendering the 'settings' surface; the metabox surface ignores it.
	 *
	 * @var string
	 */
	private string $settings_env_prefix = '';

	/**
	 * Constructor.
	 *
	 * @param string $carrier Carrier slug (e.g. 'econt').
	 */
	public function __construct( string $carrier ) {
		$this->carrier = $carrier;
	}

	/**
	 * Configure the environment prefix for settings-surface rendering.
	 *
	 * The settings page builds per-environment element ids
	 * (`shipbg-{env_prefix}{carrier}-{storage-key}`); the renderer needs the
	 * same prefix to keep those ids — and the `data-setting` storage keys the
	 * save JS posts — byte-identical to the legacy CarrierSettings markup.
	 *
	 * Returns $this for fluent use:
	 *   ( new CarrierFieldRenderer( $slug ) )->for_settings( $env_prefix )
	 *
	 * @param string $env_prefix Environment prefix (e.g. '' or 'sandbox-').
	 * @return self
	 */
	public function for_settings( string $env_prefix ): self {
		$this->settings_env_prefix = $env_prefix;

		return $this;
	}

	/**
	 * Render one schema field with its current value applied.
	 *
	 * Captures the WC helper's echo output via output buffering and returns the
	 * resulting string so callers can echo or accumulate as needed.
	 *
	 * @param array<string, mixed> $field     One option-field descriptor (manifest shape).
	 * @param string               $surface   'settings' or 'metabox'.
	 * @param string               $value     Current value (default or saved meta).
	 * @param bool                 $is_create Whether the metabox is in the create state.
	 * @return string HTML ('' when the field type cannot be rendered on this surface).
	 */
	public function render( array $field, string $surface, string $value, bool $is_create ): string {
		$type = (string) $field['type'];

		// Settings surface emits WordPress settings-table rows
		// (<tr><th><td>…) wired for assets/js/admin/carrier-settings.js
		// (.shipbg-setting-field[data-setting]) — a different DOM contract from
		// the metabox <p class="form-field"> blocks below. Only the plain
		// data-driven types are rendered here; carrier-specific search widgets
		// (office search, agreement panels, HS-code select2) remain in
		// CarrierSettings because they are JS-coupled settings-page chrome, not
		// manifest field rendering.
		if ( 'settings' === $surface ) {
			return $this->render_for_settings( $field, $value );
		}

		$key                               = (string) $field['key'];
		$wire_key                          = (string) ( $field['wire_key'] ?? $key );
		$id                                = sprintf( 'shipbg_%s_%s', $this->carrier, $wire_key );
		$label                             = CarrierFieldLabels::get( $this->carrier . '.' . $key );
		$applies_when                      = wp_json_encode( (object) ( $field['applies_when'] ?? array() ) );
		$attrs                             = MetaboxField::attrs( 'carrier:' . $this->carrier, $wire_key, $is_create );
		$attrs['data-shipbg-carrier']      = $this->carrier;
		$attrs['data-shipbg-applies-when'] = (string) $applies_when;
		$attrs['autocomplete']             = 'off';

		// Pure wire-body shapers (e.g. PostOne customs) don't affect the rate;
		// the flag suppresses the "recalculate before create" nag in JS.
		if ( ! empty( $field['no_recalc'] ) ) {
			$attrs['data-shipbg-no-recalc'] = '1';
		}

		switch ( $type ) {
			case 'select':
				// The template sets `payer_locked` when there is nothing to collect on
				// delivery, or when a pricing rule applies and this is the transport
				// payer (`payer_lock_reason` picks the explanation); a payer select declaring `prepaid_value` then offers only
				// that value. Draft, label and view states keep the saved value.
				$prepaid_value = isset( $field['prepaid_value'] ) && is_string( $field['prepaid_value'] ) ? $field['prepaid_value'] : '';
				if ( $is_create && ! empty( $field['payer_locked'] ) && '' !== $prepaid_value ) {
					$note_id                   = $id . '_locked_note';
					$field['options']          = array( $prepaid_value );
					$field['empty_option']     = false;
					$attrs['aria-describedby'] = $note_id;
					// Looks locked (greyed), but JS still reads and sends the value;
					// distinct from `data-shipbg-locked` (a shipment already exists).
					$attrs['disabled']                   = 'disabled';
					$attrs['data-shipbg-prepaid-locked'] = '1';
					$note_text                           = 'pricing_rule' === ( $field['payer_lock_reason'] ?? '' )
						? __( 'Sender pays because a pricing rule applies', 'shipbg-for-woocommerce' )
						: __( 'Sender pays: nothing to collect on delivery', 'shipbg-for-woocommerce' );
					$note                                = sprintf(
						'<span id="%1$s" data-testid="shipbg-prepaid-locked-note">%2$s</span>',
						esc_attr( $note_id ),
						esc_html( $note_text )
					);
					return $this->render_select( $field, $key, $id, $label, $prepaid_value, $attrs, $note );
				}
				return $this->render_select( $field, $key, $id, $label, $value, $attrs );

			case 'checkbox':
				return $this->render_checkbox( $field, $id, $label, $value, $attrs );

			case 'text':
			case 'date':
				return $this->render_text( $field, $type, $id, $label, $value, $attrs );

			case 'textarea':
				return $this->render_textarea( $id, $label, $value, $attrs );

			case 'async_select':
				return $this->render_async_select( $field, $id, $label, $value, $is_create );

			case 'office_search':
				return $this->render_async_select( $field, $id, $label, $value, $is_create, 'shipbg-office-search' );

			case 'custom':
				return $this->render_custom( $field, $wire_key, $value, $is_create );

			default:
				// Unmodelled / not-yet-implemented type (e.g. checkbox_group).
				// Skip-with-a-logged-notice rather than throwing, so one
				// unrenderable field can never fatal the whole carrier section.
				$this->log_unhandled_type( $type, $key );

				return '';
		}
	}

	/**
	 * Decide whether a metabox field is a locked payer and say why.
	 *
	 * Prepaid orders (nothing to collect on delivery) lock every payer select
	 * that declares a prepaid value. A pricing-rule quote locks ONLY the
	 * backend-flagged transport payer (`transport_payer === true`), never the
	 * insurance or COD payer; an absent flag means no lock.
	 *
	 * @param array<string, mixed> $field             Backend field descriptor.
	 * @param bool                 $prepaid           Nothing to collect on delivery.
	 * @param bool                 $pricing_rule_rate The quote was priced by a pricing rule.
	 * @return array<string, mixed> The descriptor, with `payer_locked`/`payer_lock_reason` set when locked.
	 */
	public static function with_payer_lock( array $field, bool $prepaid, bool $pricing_rule_rate ): array {
		if ( $prepaid ) {
			$field['payer_locked']      = true;
			$field['payer_lock_reason'] = 'prepaid';
		} elseif ( $pricing_rule_rate && true === ( $field['transport_payer'] ?? false ) ) {
			$field['payer_locked']      = true;
			$field['payer_lock_reason'] = 'pricing_rule';
		}

		return $field;
	}

	/**
	 * Emit a non-fatal developer notice for a field type this renderer cannot
	 * yet draw, instead of throwing and taking down the surrounding metabox /
	 * settings section.
	 *
	 * @param string $type Field type slug (e.g. 'checkbox_group').
	 * @param string $key  Field key, for log context.
	 * @return void
	 */
	private function log_unhandled_type( string $type, string $key ): void {
		if ( function_exists( 'error_log' ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Dev notice for unsupported manifest fields.
			error_log(
				sprintf(
					'CarrierFieldRenderer::log_unhandled_type: unhandled field type "%s" for %s.%s — field skipped.',
					$type,
					$this->carrier,
					$key
				)
			);
		}
	}

	/**
	 * Render one manifest field as a WordPress settings-table row.
	 *
	 * Reproduces the markup CarrierSettings historically emitted for the
	 * 'settings' surface: a `<tr><th><label></th><td><input|select></td></tr>`
	 * carrying `class="…shipbg-setting-field"` and
	 * `data-setting="{field key}"` so assets/js/admin/carrier-settings.js posts
	 * the manifest field key — merchant defaults are saved under
	 * `courier_account.settings.{carrier}_defaults` keyed by that same key.
	 *
	 * Only plain data-driven types (text/date/select/checkbox) are handled.
	 * async_select / office_search carry settings-page-specific search widgets
	 * (select2, agreement/office panels) and stay in CarrierSettings; passing
	 * one here returns '' so the caller can render its bespoke widget instead.
	 *
	 * @param array<string, mixed> $field Manifest field descriptor.
	 * @param string               $value Current value (storage-keyed, resolved by the caller).
	 * @return string HTML row ('' for types not rendered on the settings surface).
	 */
	private function render_for_settings( array $field, string $value ): string {
		$type        = (string) ( $field['type'] ?? 'text' );
		$key         = (string) $field['key'];
		$storage_key = (string) ( $field['wire_key'] ?? $key );
		$input_id    = $this->settings_input_id( $storage_key );
		$label       = CarrierFieldLabels::get( $this->carrier . '.' . $key );

		switch ( $type ) {
			case 'select':
				return $this->render_settings_select( $field, $key, $storage_key, $input_id, $label, $value );

			case 'checkbox':
				return $this->render_settings_checkbox( $field, $storage_key, $input_id, $label, $value );

			case 'text':
			case 'date':
				return $this->render_settings_text( $field, $storage_key, $input_id, $label, $value );

			default:
				// async_select / office_search / custom: rendered by
				// CarrierSettings' bespoke (JS-coupled) settings widgets.
				return '';
		}
	}

	/**
	 * Build the settings-surface element id for a manifest field.
	 *
	 * Mirrors CarrierSettings::field_input_id():
	 * `shipbg-{env_prefix}{carrier}-{storage-key-with-dashes}`.
	 *
	 * @param string $suffix Id suffix (storage key).
	 * @return string Element id.
	 */
	private function settings_input_id( string $suffix ): string {
		return 'shipbg-' . $this->settings_env_prefix . $this->carrier . '-' . str_replace( '_', '-', $suffix );
	}

	/**
	 * Resolve a manifest field description through the label catalog.
	 *
	 * Manifest descriptions may be literal text or a label-catalog key (e.g.
	 * 'econt.holiday_delivery_day.desc'); CarrierFieldLabels::get() returns the
	 * input unchanged on a catalog miss, so both cases pass through.
	 *
	 * @param array<string, mixed> $field Manifest field descriptor.
	 * @return string Resolved description ('' when none).
	 */
	private function resolve_settings_description( array $field ): string {
		$description = isset( $field['description'] ) ? (string) $field['description'] : '';

		return '' !== $description ? CarrierFieldLabels::get( $description ) : '';
	}

	/**
	 * Render a text/date manifest field as a settings-table row.
	 *
	 * The settings surface has always emitted `type="text"` for both text and
	 * date fields (date pickers are a metabox-only affordance), so this keeps
	 * that exact behaviour for byte-identical output.
	 *
	 * @param array<string, mixed> $field       Field descriptor.
	 * @param string               $storage_key Manifest field key (data-setting).
	 * @param string               $input_id    Element id.
	 * @param string               $label       Resolved field label.
	 * @param string               $value       Current value.
	 * @return string HTML row.
	 */
	private function render_settings_text( array $field, string $storage_key, string $input_id, string $label, string $value ): string {
		$description = $this->resolve_settings_description( $field );
		$input_class = $this->settings_input_class( $field, 'regular-text shipbg-setting-field' );

		ob_start();
		?>
		<tr>
			<th scope="row">
				<label for="<?php echo esc_attr( $input_id ); ?>"><?php echo esc_html( $label ); ?></label>
			</th>
			<td>
				<input
					type="text"
					id="<?php echo esc_attr( $input_id ); ?>"
					class="<?php echo esc_attr( $input_class ); ?>"
					data-setting="<?php echo esc_attr( $storage_key ); ?>"
					value="<?php echo esc_attr( $value ); ?>"
					autocomplete="off"
				/>
				<?php if ( '' !== $description ) { ?>
					<p class="description"><?php echo esc_html( $description ); ?></p>
				<?php } ?>
			</td>
		</tr>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Render a select manifest field as a settings-table row.
	 *
	 * Options come from the manifest as a flat list of values; their labels
	 * (and the field label) resolve via CarrierFieldLabels. When empty_option
	 * is set, a leading blank option is prepended using empty_label_key.
	 *
	 * @param array<string, mixed> $field       Field descriptor.
	 * @param string               $key         Field key (for option label look-ups).
	 * @param string               $storage_key Manifest field key (data-setting).
	 * @param string               $input_id    Element id.
	 * @param string               $label       Resolved field label.
	 * @param string               $value       Currently selected value.
	 * @return string HTML row.
	 */
	private function render_settings_select( array $field, string $key, string $storage_key, string $input_id, string $label, string $value ): string {
		$description = $this->resolve_settings_description( $field );
		$input_class = $this->settings_input_class( $field, 'shipbg-setting-field' );

		$options = array();
		if ( ! empty( $field['empty_option'] ) ) {
			$empty_label_key = (string) ( $field['empty_label_key'] ?? '' );
			$options['']     = '' !== $empty_label_key ? CarrierFieldLabels::get( $empty_label_key ) : '';
		}
		foreach ( (array) ( $field['options'] ?? array() ) as $option_value ) {
			$option_value             = (string) $option_value;
			$options[ $option_value ] = CarrierFieldLabels::get( $this->carrier . '.' . $key . '.' . $option_value );
		}

		ob_start();
		?>
		<tr>
			<th scope="row">
				<label for="<?php echo esc_attr( $input_id ); ?>"><?php echo esc_html( $label ); ?></label>
			</th>
			<td>
				<select id="<?php echo esc_attr( $input_id ); ?>" class="<?php echo esc_attr( $input_class ); ?>" data-setting="<?php echo esc_attr( $storage_key ); ?>" autocomplete="off">
					<?php foreach ( $options as $option_value => $option_label ) { ?>
						<option value="<?php echo esc_attr( (string) $option_value ); ?>" <?php selected( $value, (string) $option_value ); ?>><?php echo esc_html( $option_label ); ?></option>
					<?php } ?>
				</select>
				<?php if ( '' !== $description ) { ?>
					<p class="description"><?php echo esc_html( $description ); ?></p>
				<?php } ?>
			</td>
		</tr>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Render a checkbox manifest field as a settings-table row.
	 *
	 * A non-empty, non-'0' value counts as checked (mirrors the metabox
	 * renderer and the legacy settings markup — the label sits directly in the
	 * <th>, with no `for` association, exactly as before).
	 *
	 * @param array<string, mixed> $field       Manifest field descriptor.
	 * @param string               $storage_key Manifest field key (data-setting).
	 * @param string               $input_id    Element id.
	 * @param string               $label       Resolved field label.
	 * @param string               $value       Current value.
	 * @return string HTML row.
	 */
	private function render_settings_checkbox( array $field, string $storage_key, string $input_id, string $label, string $value ): string {
		$is_checked  = '' !== $value && '0' !== $value;
		$description = $this->resolve_settings_description( $field );
		$input_class = $this->settings_input_class( $field, 'shipbg-setting-field' );

		ob_start();
		?>
		<tr>
			<th scope="row">
				<?php echo esc_html( $label ); ?>
			</th>
			<td>
				<label>
					<input
						type="checkbox"
						id="<?php echo esc_attr( $input_id ); ?>"
						class="<?php echo esc_attr( $input_class ); ?>"
						data-setting="<?php echo esc_attr( $storage_key ); ?>"
						value="1"
						autocomplete="off"
					<?php checked( $is_checked ); ?>
					/>
				</label>
				<?php if ( '' !== $description ) { ?>
					<p class="description"><?php echo esc_html( $description ); ?></p>
				<?php } ?>
			</td>
		</tr>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Resolve settings-surface input classes while preserving the save hook class.
	 *
	 * @param array<string, mixed> $field        Field descriptor.
	 * @param string               $default_base Default class list.
	 * @return string Input class list.
	 */
	private function settings_input_class( array $field, string $default_base ): string {
		$class = isset( $field['settings_input_class'] ) ? trim( (string) $field['settings_input_class'] ) : '';
		if ( '' === $class ) {
			$class = $default_base;
		}

		if ( false === strpos( ' ' . $class . ' ', ' shipbg-setting-field ' ) ) {
			$class = trim( $default_base . ' ' . $class );
		}

		return $class;
	}

	// -----------------------------------------------------------------------
	// Private per-type renderers
	// -----------------------------------------------------------------------

	/**
	 * Render a <select> field via woocommerce_wp_select.
	 *
	 * Options come from the field manifest as a flat list of values; labels are
	 * resolved via CarrierFieldLabels. When empty_option is set in the manifest
	 * a leading blank option is prepended using empty_label_key for its label.
	 *
	 * @param array<string, mixed> $field  Field descriptor.
	 * @param string               $key   Field key (for label catalog look-ups).
	 * @param string               $id    id/name value.
	 * @param string               $label Human-readable label.
	 * @param string               $value Currently selected value.
	 * @param array<string,string> $attrs Custom attributes (scope/key/disabled).
	 * @param string               $note  Escaped inline note shown instead of the help tip ('' for none).
	 * @return string HTML.
	 */
	private function render_select(
		array $field,
		string $key,
		string $id,
		string $label,
		string $value,
		array $attrs,
		string $note = ''
	): string {
		$options = array();

		if ( ! empty( $field['empty_option'] ) ) {
			$empty_label_key = (string) ( $field['empty_label_key'] ?? '' );
			$options['']     = '' !== $empty_label_key
				? CarrierFieldLabels::get( $empty_label_key )
				: '';
		}

		foreach ( (array) ( $field['options'] ?? array() ) as $opt_value ) {
			$opt_value             = (string) $opt_value;
			$options[ $opt_value ] = CarrierFieldLabels::get(
				$this->carrier . '.' . $key . '.' . $opt_value
			);
		}

		ob_start();
		woocommerce_wp_select(
			array(
				'id'                => $id,
				'name'              => $id,
				'label'             => $label,
				'value'             => $value,
				'options'           => $options,
				'class'             => (string) ( $field['css_class'] ?? 'short' ),
				'custom_attributes' => $attrs,
				'description'       => '' !== $note ? $note : $this->resolve_settings_description( $field ),
				// Render the help text as WooCommerce's native "?" tooltip next to
				// the field (desc_tip) instead of inline text floating to the right.
				// A note stays inline so aria-describedby can reference it.
				'desc_tip'          => '' === $note && '' !== $this->resolve_settings_description( $field ),
			)
		);
		return (string) ob_get_clean();
	}

	/**
	 * Render a checkbox field via woocommerce_wp_checkbox.
	 *
	 * A non-empty, non-'0' value counts as checked (mirrors the metabox template
	 * pattern `! empty( $defaults['field'] ) ? '1' : ''`).
	 *
	 * @param array<string, mixed> $field Manifest field descriptor.
	 * @param string               $id    id/name value.
	 * @param string               $label Human-readable label.
	 * @param string               $value Current stored value.
	 * @param array<string,string> $attrs Custom attributes.
	 * @return string HTML.
	 */
	private function render_checkbox(
		array $field,
		string $id,
		string $label,
		string $value,
		array $attrs
	): string {
		$checked_value = ( '' !== $value && '0' !== $value ) ? '1' : '';
		$description   = $this->resolve_settings_description( $field );

		ob_start();
		woocommerce_wp_checkbox(
			array(
				'id'                => $id,
				'name'              => $id,
				'label'             => $label,
				'value'             => $checked_value,
				'cbvalue'           => '1',
				'custom_attributes' => $attrs,
				'description'       => $description,
				'desc_tip'          => '' !== $description,
			)
		);
		return (string) ob_get_clean();
	}

	/**
	 * Render a text (or date) input via woocommerce_wp_text_input.
	 *
	 * @param array<string, mixed> $field  Field descriptor.
	 * @param string               $type  Field type ('text'|'date').
	 * @param string               $id    id/name value.
	 * @param string               $label Human-readable label.
	 * @param string               $value Current value.
	 * @param array<string,string> $attrs Custom attributes.
	 * @return string HTML.
	 */
	private function render_text(
		array $field,
		string $type,
		string $id,
		string $label,
		string $value,
		array $attrs
	): string {
		$input_type  = isset( $field['input_type'] )
			? (string) $field['input_type']
			: ( 'date' === $type ? 'datetime-local' : 'text' );
		$description = $this->resolve_settings_description( $field );

		if ( 'date' === $type ) {
			ob_start();
			?>
			<p class="form-field <?php echo esc_attr( $id ); ?>_field">
				<label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label>
				<input
					type="<?php echo esc_attr( $input_type ); ?>"
					class="<?php echo esc_attr( (string) ( $field['css_class'] ?? 'short' ) ); ?>"
					name="<?php echo esc_attr( $id ); ?>"
					id="<?php echo esc_attr( $id ); ?>"
					value="<?php echo esc_attr( $value ); ?>"
					<?php echo wp_kses_data( $this->render_html_attributes( $attrs ) ); ?>
				/>
				<?php
				if ( '' !== $description ) {
					echo wp_kses_post( wc_help_tip( $description ) );
				}
				?>
			</p>
			<?php
			return (string) ob_get_clean();
		}

		ob_start();
		woocommerce_wp_text_input(
			array(
				'id'                => $id,
				'name'              => $id,
				'label'             => $label,
				'value'             => $value,
				'type'              => $input_type,
				'class'             => (string) ( $field['css_class'] ?? 'short' ),
				'custom_attributes' => $attrs,
				'description'       => $description,
				// Render the help text as WooCommerce's native "?" tooltip next to
				// the field (desc_tip) instead of inline text floating to the right.
				'desc_tip'          => '' !== $description,
			)
		);
		return (string) ob_get_clean();
	}

	/**
	 * Render HTML attributes.
	 *
	 * @param array<string,string> $attrs Attributes.
	 * @return string HTML attributes.
	 */
	private function render_html_attributes( array $attrs ): string {
		$html = '';

		foreach ( $attrs as $name => $value ) {
			$html .= sprintf( ' %s="%s"', esc_attr( $name ), esc_attr( $value ) );
		}

		return $html;
	}

	/**
	 * Render a textarea field via woocommerce_wp_textarea_input.
	 *
	 * @param string               $id    id/name value.
	 * @param string               $label Human-readable label.
	 * @param string               $value Current value.
	 * @param array<string,string> $attrs Custom attributes.
	 * @return string HTML.
	 */
	private function render_textarea(
		string $id,
		string $label,
		string $value,
		array $attrs
	): string {
		ob_start();
		woocommerce_wp_textarea_input(
			array(
				'id'                => $id,
				'name'              => $id,
				'label'             => $label,
				'value'             => $value,
				'custom_attributes' => $attrs,
			)
		);
		return (string) ob_get_clean();
	}

	/**
	 * Render a custom field as an empty container that carrier-specific JS hooks
	 * (ShipBGCarrierHooks) fill at runtime, plus a PHP action so server-side
	 * partials can inject markup inside the container.
	 *
	 * The container carries the render id from the manifest descriptor's
	 * 'render' key so both JS and PHP sides can target the right slot.
	 *
	 * @param array<string, mixed> $field     Field descriptor (manifest shape, has 'render').
	 * @param string               $wire_key  Wire key for the field.
	 * @param string               $value     Current value (default or saved meta).
	 * @param bool                 $is_create Whether the metabox is in the create state.
	 * @return string HTML.
	 */
	private function render_custom( array $field, string $wire_key, string $value, bool $is_create ): string {
		$render_id = (string) ( $field['render'] ?? '' );

		ob_start();
		/**
		 * Fires inside a custom carrier-field container so PHP-side partials can
		 * inject markup for the field. The dynamic suffix is the descriptor's
		 * render id (e.g. 'speedy_parcels').
		 *
		 * @since 1.7.0
		 *
		 * @param array<string, mixed> $field     Field descriptor (manifest shape).
		 * @param string               $value     Current value (default or saved meta).
		 * @param bool                 $is_create Whether the metabox is in the create state.
		 */
		do_action( 'shipbg_render_carrier_field_' . $render_id, $field, $value, $is_create );
		$injected = (string) ob_get_clean();

		return sprintf(
			'<div class="form-field shipbg-custom-field" data-shipbg-render="%s" data-shipbg-carrier="%s" data-shipbg-key="%s">%s</div>',
			esc_attr( $render_id ),
			esc_attr( $this->carrier ),
			esc_attr( $wire_key ),
			$injected
		);
	}

	/**
	 * Render an async_select (or office_search) field as the hand-rolled
	 * <p class="form-field"> block that the metabox template emits.
	 *
	 * Two variants exist:
	 *
	 * 1. empty_option = false  (sender_office_code / office_search style)
	 *    - No data-selected-value attribute.
	 *    - Empty <select> when no value; seeds <option value="V" selected>V</option>
	 *      when a value is present.
	 *
	 * 2. empty_option = true   (cod_agreement_num style)
	 *    - data-selected-value="VALUE" always present.
	 *    - A leading <option value="">LABEL</option> always present.
	 *    - When value is non-empty, a seeded <option value="V" selected>V</option>
	 *      follows the empty option.
	 *
	 * The disabled attribute is managed by MetaboxField::attrs / $is_create and
	 * is emitted inline on the <select> tag when not in create mode.
	 *
	 * When $extra_class is provided (e.g. 'shipbg-office-search' for office_search
	 * fields) it is appended to the <select> class attribute so that the generic
	 * JS label-resolver can target all office-search selects by class.
	 *
	 * @param array<string, mixed> $field       Field descriptor.
	 * @param string               $id          id/name value.
	 * @param string               $label       Human-readable label.
	 * @param string               $value       Current stored value.
	 * @param bool                 $is_create   Whether the metabox is in create state.
	 * @param string               $extra_class Additional CSS class(es) for the <select>.
	 * @return string HTML.
	 */
	private function render_async_select(
		array $field,
		string $id,
		string $label,
		string $value,
		bool $is_create,
		string $extra_class = ''
	): string {
		$wire_key  = (string) ( $field['wire_key'] ?? $field['key'] );
		$has_empty = ! empty( $field['empty_option'] );
		$scope     = 'carrier:' . $this->carrier;
		// Locked by the create-state (a shipment exists) — keep it disabled and
		// mark it so the visibility evaluator never re-enables it on show.
		$disabled     = $is_create ? '' : ' disabled data-shipbg-locked="1"';
		$applies_when = wp_json_encode( (object) ( $field['applies_when'] ?? array() ) );
		$css_class    = '' !== $extra_class ? 'short ' . $extra_class : 'short';

		// Build the data-selected-value attribute (only for cod_agreement_num style).
		$data_selected = '';
		if ( $has_empty ) {
			$data_selected = sprintf(
				' data-selected-value="%s"',
				esc_attr( $value )
			);
		}

		// Build inner options.
		$inner = '';
		if ( $has_empty ) {
			$empty_label_key = (string) ( $field['empty_label_key'] ?? '' );
			$empty_label     = '' !== $empty_label_key
				? CarrierFieldLabels::get( $empty_label_key )
				: '';
			$inner          .= sprintf(
				'<option value="">%s</option>',
				esc_html( $empty_label )
			);
		}
		if ( '' !== $value ) {
			$inner .= sprintf(
				'<option value="%s" selected>%s</option>',
				esc_attr( $value ),
				esc_html( $value )
			);
		}

		return sprintf(
			'<p class="form-field"><label for="%s">%s</label>'
			. '<select id="%s" name="%s" class="%s"'
			. ' data-shipbg-scope="%s" data-shipbg-key="%s"'
			. ' data-shipbg-carrier="%s" data-shipbg-applies-when="%s"%s%s>'
			. '%s'
			. '</select></p>',
			esc_attr( $id ),
			esc_html( $label ),
			esc_attr( $id ),
			esc_attr( $id ),
			esc_attr( $css_class ),
			esc_attr( $scope ),
			esc_attr( $wire_key ),
			esc_attr( $this->carrier ),
			esc_attr( (string) $applies_when ),
			$data_selected,
			$disabled,
			$inner
		);
	}
}
