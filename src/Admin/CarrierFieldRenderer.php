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
 * This is the ONLY metabox field renderer; JS never constructs fields or sets
 * values server-side.
 */
final class CarrierFieldRenderer {

	/**
	 * Carrier slug this renderer emits fields for (e.g. 'econt').
	 *
	 * @var string
	 */
	private string $carrier;

	/**
	 * Constructor.
	 *
	 * @param string $carrier Carrier slug (e.g. 'econt').
	 */
	public function __construct( string $carrier ) {
		$this->carrier = $carrier;
	}

	/**
	 * Render one schema field with its current value applied.
	 *
	 * Captures the WC helper's echo output via output buffering and returns the
	 * resulting string so callers can echo or accumulate as needed.
	 *
	 * @param array<string, mixed> $field     One option-field descriptor (manifest shape).
	 * @param string               $value     Current value (default or saved meta).
	 * @param bool                 $is_create Whether the metabox is in the create state.
	 * @return string HTML ('' when the field type cannot be rendered).
	 */
	public function render( array $field, string $value, bool $is_create ): string {
		$type                              = (string) $field['type'];
		$key                               = (string) $field['key'];
		$wire_key                          = (string) ( $field['wire_key'] ?? $key );
		$id                                = sprintf( 'shipbg_%s_%s', $this->carrier, $wire_key );
		$label                             = $this->field_label( $field, $key );
		$applies_when                      = wp_json_encode( (object) ( $field['applies_when'] ?? array() ) );
		$attrs                             = MetaboxField::attrs( 'carrier:' . $this->carrier, $wire_key, $is_create );
		$attrs['data-shipbg-carrier']      = $this->carrier;
		$attrs['data-shipbg-applies-when'] = (string) $applies_when;
		$attrs['autocomplete']             = 'off';

		// A field the backend words itself (choices) or looks up (source) decides which point the
		// quote prices: a change must lock Create at once, not only after the page's settle delay.
		if ( array() !== $this->field_choices( $field ) || ( isset( $field['source'] ) && is_array( $field['source'] ) ) ) {
			$attrs['data-shipbg-recalc-immediate'] = '1';
		}

		// A value shown only because it is the account's own setting: the form neither posts nor stores it until the
		// merchant changes the field.
		if ( ! empty( $field['inherited'] ) ) {
			$attrs['data-shipbg-inherited'] = '1';
		}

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
	 * Resolve a field's label: the backend's own `label` when the descriptor carries one, else the order-metabox label (`<carrier>.<key>.metabox`) when the catalog has one, else the shared label.
	 *
	 * @param array<string, mixed> $field Field descriptor.
	 * @param string               $key   Field key.
	 * @return string Label.
	 */
	private function field_label( array $field, string $key ): string {
		if ( isset( $field['label'] ) && is_string( $field['label'] ) && '' !== $field['label'] ) {
			return $field['label'];
		}

		$metabox_key = $this->carrier . '.' . $key . '.metabox';

		return CarrierFieldLabels::has( $metabox_key )
			? CarrierFieldLabels::get( $metabox_key )
			: CarrierFieldLabels::get( $this->carrier . '.' . $key );
	}

	/**
	 * The backend's `choices` of a descriptor as a value => label map.
	 *
	 * @param array<string, mixed> $field Field descriptor.
	 * @return array<string, string> Empty when the descriptor declares no choices.
	 */
	private function field_choices( array $field ): array {
		$choices = array();
		foreach ( (array) ( $field['choices'] ?? array() ) as $choice ) {
			if ( is_array( $choice ) && isset( $choice['value'], $choice['label'] ) && is_scalar( $choice['value'] ) && is_scalar( $choice['label'] ) ) {
				$choices[ (string) $choice['value'] ] = (string) $choice['label'];
			}
		}

		return $choices;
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
	 * Resolve a manifest field description through the label catalog.
	 *
	 * Manifest descriptions may be literal text or a label-catalog key (e.g.
	 * 'econt.holiday_delivery_day.desc'); CarrierFieldLabels::get() returns the
	 * input unchanged on a catalog miss, so both cases pass through.
	 *
	 * @param array<string, mixed> $field Manifest field descriptor.
	 * @return string Resolved description ('' when none).
	 */
	private function resolve_description( array $field ): string {
		$description = isset( $field['description'] ) ? (string) $field['description'] : '';

		return '' !== $description ? CarrierFieldLabels::get( $description ) : '';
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

		$choices = $this->field_choices( $field );
		if ( array() !== $choices ) {
			// The backend words its own choices; the label catalog is not asked.
			foreach ( $choices as $opt_value => $opt_label ) {
				$options[ (string) $opt_value ] = $opt_label;
			}
		} else {
			foreach ( (array) ( $field['options'] ?? array() ) as $opt_value ) {
				$opt_value             = (string) $opt_value;
				$options[ $opt_value ] = CarrierFieldLabels::get(
					$this->carrier . '.' . $key . '.' . $opt_value
				);
			}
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
				'description'       => '' !== $note ? $note : $this->resolve_description( $field ),
				// Render the help text as WooCommerce's native "?" tooltip next to
				// the field (desc_tip) instead of inline text floating to the right.
				// A note stays inline so aria-describedby can reference it.
				'desc_tip'          => '' === $note && '' !== $this->resolve_description( $field ),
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
		$description   = $this->resolve_description( $field );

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
		$description = $this->resolve_description( $field );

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

		// A descriptor that names its own `source` is searched through the account-scoped
		// shipment-field lookup by one generic initializer: the field key it is looked up
		// under and the shortest query come from the descriptor, nothing else is read.
		$source = isset( $field['source'] ) && is_array( $field['source'] ) ? $field['source'] : null;
		if ( null !== $source ) {
			$css_class .= ' shipbg-source-select';
		}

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
			$choices         = $this->field_choices( $field );
			if ( array_key_exists( '', $choices ) ) {
				$empty_label = $choices[''];
			} else {
				$empty_label = '' !== $empty_label_key
					? CarrierFieldLabels::get( $empty_label_key )
					: '';
			}
			$inner .= sprintf(
				'<option value="">%s</option>',
				esc_html( $empty_label )
			);
		}
		if ( ! $has_empty && null !== $source ) {
			// Select2 needs an empty entry to clear to; it carries no text of its own.
			$inner .= '<option value=""></option>';
		}
		if ( '' !== $value ) {
			$inner .= sprintf(
				'<option value="%s" selected>%s</option>',
				esc_attr( $value ),
				esc_html( $value )
			);
		}

		$data_source = '';
		if ( null !== $source ) {
			$data_source = sprintf(
				' data-shipbg-source="%s" data-shipbg-field-key="%s" data-shipbg-min-query="%d" data-shipbg-recalc-immediate="1"%s%s',
				esc_attr( (string) ( $source['kind'] ?? '' ) ),
				esc_attr( (string) $field['key'] ),
				isset( $source['min_query_length'] ) ? absint( $source['min_query_length'] ) : 0,
				! empty( $field['point_account_id'] ) ? ' data-shipbg-account="' . esc_attr( (string) $field['point_account_id'] ) . '"' : '',
				! empty( $field['point_saved'] ) ? ' data-shipbg-point-saved="1"' : ''
			);
		}
		if ( ! empty( $field['inherited'] ) ) {
			$data_source .= ' data-shipbg-inherited="1"';
		}

		return sprintf(
			'<p class="form-field"><label for="%s">%s</label>'
			. '<select id="%s" name="%s" class="%s"'
			. ' data-shipbg-scope="%s" data-shipbg-key="%s"'
			. ' data-shipbg-carrier="%s" data-shipbg-applies-when="%s"%s%s%s>'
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
			$data_source,
			$disabled,
			$inner
		);
	}
}
