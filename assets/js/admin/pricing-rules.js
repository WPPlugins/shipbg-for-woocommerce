/* global ShipBGPricingRules, wp */
/**
 * ShipBG Pricing Rules Admin JS
 *
 * Handles the pricing rules admin page:
 * - Load and render rules list
 * - Add / Edit rules via modal
 * - Delete rules
 * - Toggle enabled state inline
 * - Drag-to-reorder via jQuery UI Sortable
 * - Dynamic condition builder and action param inputs
 *
 * @since 1.0.0
 */
( function ( $ ) {
	'use strict';

	var config      = ShipBGPricingRules;
	var restUrl     = config.restUrl;
	var nonce       = config.nonce;
	var i18n        = config.i18n;
	var Money       = window.ShipBGMoney;
	var editingRule = null;

	/** -----------------------------------------------------------------
	 * Helpers
	 * ---------------------------------------------------------------- */

	function apiFetch( options ) {
		return wp.apiFetch( $.extend(
			{
				headers: { 'X-WP-Nonce': nonce },
			},
			options
		) );
	}

	function showNotice( message, type ) {
		type = type || 'error';
		$( '#shipbg-rules-notices' ).html(
			'<div class="notice notice-' + type + ' is-dismissible"><p>' +
			$( '<span>' ).text( message ).html() +
			'</p><button type="button" class="notice-dismiss"><span class="screen-reader-text">Dismiss</span></button></div>'
		);

		$( '#shipbg-rules-notices .notice-dismiss' ).on( 'click', function () {
			$( this ).closest( '.notice' ).remove();
		} );
	}

	function clearNotices() {
		$( '#shipbg-rules-notices' ).empty();
	}

	function currencySymbol() {
		return config.currencySymbol || config.currency || '';
	}

	/** -----------------------------------------------------------------
	 * Condition display helpers
	 * ---------------------------------------------------------------- */
	var fieldLabels = {
		order_total:   config.orderTotalLabel,
		order_weight:  'Order weight',
		product_shipping_class: 'Product shipping class',
		carrier:       'Carrier',
		delivery_type: 'Delivery type',
		service:       'Service',
	};

	// Carrier services (`<carrier>:<key>`) the Service condition can name.
	// PricingRulesPage sends them only under contract 2026-10-28.
	var services = Array.isArray( config.services ) ? config.services : null;

	function serviceLabel( value ) {
		var list = services || [];

		for ( var i = 0; i < list.length; i++ ) {
			if ( list[ i ].value === value ) {
				return list[ i ].label;
			}
		}

		return value;
	}

	var deliveryTypeLabels = {
		home_delivery: 'Door to door',
		pickup_point:  'Pickup point / Office',
	};
	function carrierLabel( slug ) {
		var carriers = config.carriers || [];

		for ( var i = 0; i < carriers.length; i++ ) {
			if ( carriers[ i ].slug === slug ) {
				return carriers[ i ].name;
			}
		}

		return slug;
	}

	var operatorLabels = {
		'>=':   '≥',
		'<=':   '≤',
		'=':    '=',
		'!=':   '≠',
		'>':    '>',
		'<':    '<',
		'in':   'in',
		not_in: 'not in',
		contains: 'contains',
	};

	function summariseConditions( conditions ) {
		if ( ! conditions || ! conditions.length ) {
			return '<em>Always</em>';
		}

		return conditions.map( function ( c ) {
			var field = fieldLabels[ c.field ] || c.field;
			var op    = operatorLabels[ c.operator ] || c.operator;
			var val;

			if ( ( c.field === 'order_total' ) && typeof c.value === 'number' ) {
				val = Money.format( c.value ) + ' ' + currencySymbol();
			} else if ( c.field === 'carrier' ) {				val = Array.isArray( c.value )
					? c.value.map( carrierLabel ).join( ', ' )
					: carrierLabel( String( c.value ) );
			} else if ( c.field === 'service' ) {
				val = Array.isArray( c.value )
					? c.value.map( serviceLabel ).join( ', ' )
					: serviceLabel( String( c.value ) );
			} else if ( c.field === 'delivery_type' ) {
				val = Array.isArray( c.value )
					? c.value.map( function ( v ) { return deliveryTypeLabels[ v ] || v; } ).join( ', ' )
					: ( deliveryTypeLabels[ c.value ] || String( c.value ) );
			} else {
				val = Array.isArray( c.value ) ? c.value.join( ', ' ) : String( c.value );
			}

			return '<code>' + field + ' ' + op + ' ' + $( '<span>' ).text( val ).html() + '</code>';
		} ).join( ' <small>&amp;</small> ' );
	}

	function summariseActions( actions ) {
		if ( ! actions || ! actions.length ) {
			return '—';
		}

		return actions.map( function ( a ) {
			switch ( a.type ) {
				case 'free_shipping':
					return 'Free shipping';
				case 'flat_rate':
					return 'Flat rate: ' + Money.format( a.value ) + ' ' + currencySymbol();				case 'percentage_discount':
					return 'Discount: ' + a.value + '%';
				case 'fixed_discount':
					return 'Discount: ' + Money.format( a.value ) + ' ' + currencySymbol() + ' off';				case 'merchant_subsidy':
					if ( a.unit === 'percent' ) {
						return 'Subsidy: ' + a.value + '%';
					}

					return 'Subsidy: ' + Money.format( a.value ) + ' ' + currencySymbol();				default:
					return a.type;
			}
		} ).join( ', ' );
	}

	/** -----------------------------------------------------------------
	 * Start/end dates
	 * ---------------------------------------------------------------- */

	// PricingRulesPage turns the dates on only under contract 2026-10-28; an
	// older contract neither shows nor sends them.
	var datedRules = Boolean( config.datedRules );

	if ( datedRules ) {
		$( '.shipbg-rule-dates-row' ).prop( 'hidden', false );
	}

	var scheduleLabels = {
		active:    i18n.scheduleActive,
		scheduled: i18n.scheduleScheduled,
		expired:   i18n.scheduleExpired,
	};

	// The backend sends dates as YYYY-MM-DD; the list shows them as DD.MM.YYYY.
	function displayDate( isoDate ) {
		var parts = isoDate.split( '-' );

		return parts[ 2 ] + '.' + parts[ 1 ] + '.' + parts[ 0 ];
	}

	function buildSchedule( rule ) {
		var $wrap = $( '<div class="shipbg-rule-schedule">' );

		$wrap.append(
			$( '<span class="shipbg-rule-schedule-status">' )
				.attr( 'data-testid', 'shipbg-rule-schedule-status' )
				.attr( 'data-status', rule.schedule_status )
				.text( scheduleLabels[ rule.schedule_status ] )
		);

		if ( rule.starts_on || rule.ends_on ) {
			$wrap.append(
				$( '<small class="shipbg-rule-schedule-dates">' )
					.attr( 'data-testid', 'shipbg-rule-schedule-dates' )
					.text( ' ' + ( rule.starts_on ? displayDate( rule.starts_on ) : '…' ) + ' – ' + ( rule.ends_on ? displayDate( rule.ends_on ) : '…' ) )
			);
		}

		return $wrap;
	}

	/** -----------------------------------------------------------------
	 * Rules list rendering
	 * ---------------------------------------------------------------- */

	function loadRules() {
		$( '#shipbg-rules-list' ).html(
			'<tr id="shipbg-rules-loading"><td colspan="6">' +
			$( '<span>' ).text( 'Loading…' ).html() +
			'</td></tr>'
		);

		apiFetch( { url: restUrl, method: 'GET' } )
			.then( function ( resp ) {
				var rules = ( resp && resp.data ) ? resp.data : [];
				renderRules( rules );
			} )
			.catch( function () {
				showNotice( i18n.errorLoading );
				$( '#shipbg-rules-list' ).html(
					'<tr><td colspan="6">' + $( '<span>' ).text( i18n.errorLoading ).html() + '</td></tr>'
				);
			} );
	}
	function renderRules( rules ) {
		var $tbody = $( '#shipbg-rules-list' ).empty();

		if ( ! rules.length ) {
			$tbody.html(
				'<tr><td colspan="6">' + $( '<span>' ).text( i18n.noRules ).html() + '</td></tr>'
			);
			return;
		}
		$.each( rules, function ( idx, rule ) {
			$tbody.append( buildRow( rule ) );
		} );

		initSortable();
	}

	function buildRow( rule ) {
		var $tr = $( '<tr>' )
			.attr( 'data-rule-id', rule.id )
			.attr( 'data-priority', rule.priority )
			.attr( 'data-testid', 'shipbg-rule-row' );

		// Drag handle is rendered inline at the start of the Priority cell
		// so it shares the column header instead of leaving an unlabelled
		// column above the row, which caused header/body misalignment.
		var $priorityCell = $( '<td>' ).attr( 'data-label', 'Priority' );
		$priorityCell.append(
			$( '<span>' )
				.addClass( 'dashicons dashicons-menu shipbg-drag-handle' )
				.attr( 'data-testid', 'shipbg-drag-handle' )
				.attr( 'title', 'Drag to reorder' )
				.css( {
					cursor:        'move',
					color:         '#999',
					marginRight:   '6px',
					verticalAlign: 'middle',
				} )
		);
		$priorityCell.append(
			$( '<span>' )
				.addClass( 'shipbg-priority-value' )
				.attr( 'data-testid', 'shipbg-rule-priority' )
				.text( rule.priority )
		);
		$tr.append( $priorityCell );
		// Name, with where the rule stands on its dates.
		var $nameCell = $( '<td>' ).attr( 'data-label', 'Name' ).append( $( '<span>' ).text( rule.name ) );

		if ( rule.schedule_status ) {
			$nameCell.append( buildSchedule( rule ) );
		}

		$tr.append( $nameCell );

		// Conditions summary.
		$tr.append(
			$( '<td>' ).attr( 'data-label', 'Conditions' ).html( summariseConditions( rule.conditions ) )
		);

		// Action summary.
		$tr.append(
			$( '<td>' ).attr( 'data-label', 'Action' ).html( $( '<span>' ).text( summariseActions( rule.actions ) ).html() )
		);

		// Enabled toggle.
		var $toggle = $( '<input type="checkbox">' )
			.prop( 'checked', !! rule.enabled )
			.attr( 'title', 'Toggle enabled' )
			.attr( 'data-testid', 'shipbg-rule-toggle' )
			.on( 'change', function () {				toggleEnabled( rule, $( this ).prop( 'checked' ), $( this ) );
			} );
		$tr.append( $( '<td>' ).attr( 'data-label', 'Enabled' ).append( $toggle ) );

		// Edit / Delete buttons.
		var $editBtn = $( '<button type="button" class="button button-small">' )
			.text( 'Edit' )
			.on( 'click', function () {
				openModal( rule );
			} );

		var $deleteBtn = $( '<button type="button" class="button button-small button-link-delete">' )
			.text( 'Delete' )
			.css( 'margin-left', '4px' )
			.on( 'click', function () {
				deleteRule( rule.id, $tr );
			} );

		$tr.append( $( '<td>' ).attr( 'data-label', 'Actions' ).append( $editBtn ).append( $deleteBtn ) );

		return $tr;
	}

	/** -----------------------------------------------------------------
	 * Sortable drag-to-reorder
	 * ---------------------------------------------------------------- */

	function initSortable() {
		$( '#shipbg-rules-list' ).sortable( {
			handle:      '.dashicons-menu',
			axis:        'y',
			placeholder: 'ui-state-highlight',
			stop:        onSortStop,
		} );
	}

	function onSortStop() {
		var ids   = [];
		var $rows = $( '#shipbg-rules-list tr[data-rule-id]' );

		$rows.each( function ( idx ) {
			ids.push( $( this ).attr( 'data-rule-id' ) );

			// Priority lives inline with the drag handle in the first cell;
			// update just the priority value span so the handle icon stays.
			// Mirrors the backend reorder: the top row gets the highest number.
			$( this ).find( '.shipbg-priority-value' ).text( $rows.length - idx );
		} );
		apiFetch( {
			url:    restUrl + '/reorder',
			method: 'PUT',
			data:   { ids: ids },
		} )
			// Re-render from the saved order so the next toggle or edit sends
			// each rule's new priority instead of the one it was loaded with.
			.then( loadRules )
			.catch( function () {
				showNotice( i18n.errorReordering );
			} );
	}

	/** -----------------------------------------------------------------
	 * Toggle enabled
	 * ---------------------------------------------------------------- */

	function toggleEnabled( rule, enabled, $checkbox ) {
		// Backend UpdatePricingRuleCommand requires name + conditions + actions
		// on every PUT, so the inline toggle must re-send the full payload.
		var payload = {
			name:          rule.name,
			enabled:       enabled,
			priority:      rule.priority,
			stop_on_match: !! rule.stop_on_match,
			conditions:    rule.conditions || [],
			actions:       rule.actions || [],
		};

		apiFetch( {
			url:    restUrl + '/' + rule.id,
			method: 'PUT',
			data:   payload,
		} )
			.then( function () {
				rule.enabled = enabled;
			} )
			.catch( function () {
				showNotice( i18n.errorSaving );
				// Revert checkbox on failure.
				$checkbox.prop( 'checked', ! enabled );
			} );
	}
	/** -----------------------------------------------------------------
	 * Delete rule
	 * ---------------------------------------------------------------- */

	function deleteRule( id, $tr ) {
		if ( ! window.confirm( i18n.confirmDelete ) ) { // eslint-disable-line no-alert
			return;
		}

		apiFetch( {
			url:    restUrl + '/' + id,
			method: 'DELETE',
		} )
			.then( function () {
				$tr.remove();

				if ( ! $( '#shipbg-rules-list tr[data-rule-id]' ).length ) {
					$( '#shipbg-rules-list' ).html(
						'<tr><td colspan="6">' + $( '<span>' ).text( i18n.noRules ).html() + '</td></tr>'
					);
				}			} )
			.catch( function () {
				showNotice( i18n.errorDeleting );
			} );
	}

	/** -----------------------------------------------------------------
	 * Modal — open / close
	 * ---------------------------------------------------------------- */

	function openModal( rule ) {
		clearNotices();
		resetModal();
		editingRule = rule || null;

		if ( rule ) {
			$( '#shipbg-modal-title' ).text( i18n.editRule );
			$( '#rule-id' ).val( rule.id );
			$( '#rule-name' ).val( rule.name );
			$( '#rule-stop-on-match' ).prop( 'checked', !! rule.stop_on_match );
			$( '#rule-enabled' ).prop( 'checked', !! rule.enabled );
			$( '#rule-starts-on' ).val( rule.starts_on || '' );
			$( '#rule-ends-on' ).val( rule.ends_on || '' );

			// Populate action.
			if ( rule.actions && rule.actions.length ) {
				var action = rule.actions[ 0 ];
				$( '#rule-action-type' ).val( action.type ).trigger( 'change' );

				if ( action.type === 'flat_rate' || action.type === 'fixed_discount' ) {
					$( '#action-param-value' ).val( action.value !== undefined ? inputAmount( action.value ) : '' );
				} else if ( action.type === 'percentage_discount' ) {
					$( '#action-param-percent' ).val( action.value !== undefined ? action.value : '' );
				} else if ( action.type === 'merchant_subsidy' ) {
					if ( action.unit === 'percent' ) {
						$( '#action-param-subsidy-type' ).val( 'percent' ).trigger( 'change' );
						$( '#action-param-percent' ).val( action.value !== undefined ? action.value : '' );
					} else {
						$( '#action-param-subsidy-type' ).val( 'value' ).trigger( 'change' );
						$( '#action-param-value' ).val( action.value !== undefined ? inputAmount( action.value ) : '' );
					}
				}
			}

			// Populate conditions.
			if ( rule.conditions && rule.conditions.length ) {
				$.each( rule.conditions, function ( idx, c ) {
					addConditionRow( c );
				} );
			}
		} else {
			$( '#shipbg-modal-title' ).text( i18n.addRule );
		}

		$( '#shipbg-rule-modal' ).show();
	}

	function closeModal() {
		$( '#shipbg-rule-modal' ).hide();
		resetModal();
	}

	function resetModal() {
		editingRule = null;
		$( '#rule-id' ).val( '' );
		$( '#rule-name' ).val( '' );
		$( '#rule-stop-on-match' ).prop( 'checked', true );
		$( '#rule-enabled' ).prop( 'checked', true );
		$( '#rule-starts-on, #rule-ends-on' ).val( '' );
		$( '#rule-action-type' ).val( 'free_shipping' ).trigger( 'change' );
		$( '#rule-conditions-builder' ).empty();
		$( '#shipbg-save-status' ).text( '' );
		clearFieldErrors();
		$( '#shipbg-template-banner' ).hide();
		$( '#shipbg-template-banner-name' ).text( '' );
	}
	/** -----------------------------------------------------------------
	 * Dynamic action params
	 * ---------------------------------------------------------------- */

	// Escaped label text with the store currency symbol in place of %s.
	function withCurrency( label ) {
		return $( '<span>' ).text( label.replace( '%s', currencySymbol() ) ).html();
	}

	function renderActionParams( type ) {
		var $container = $( '#rule-action-params' ).empty();

		if ( type === 'flat_rate' ) {
			$container.append(
				'<label>' + withCurrency( i18n.amountInclVat ) + ' ' +
				'<input type="text" inputmode="decimal" autocomplete="off" id="action-param-value" style="width:100px;" /></label>'
			);		} else if ( type === 'percentage_discount' ) {
			$container.append(
				'<label>' + 'Percent off: ' +
				'<input type="number" id="action-param-percent" min="0" max="100" step="1" style="width:80px;" /> %</label>'
			);
		} else if ( type === 'fixed_discount' ) {
			$container.append(
				'<label>' + withCurrency( i18n.amountOffInclVat ) + ' ' +
				'<input type="text" inputmode="decimal" autocomplete="off" id="action-param-value" style="width:100px;" /></label>'
			);		} else if ( type === 'merchant_subsidy' ) {
			var $sel = $( '<select id="action-param-subsidy-type"><option value="value">Fixed amount (' + currencySymbol() + ')</option><option value="percent">Percentage</option></select>' );			$container.append( $sel );
			$sel.on( 'change', function () {
				renderSubsidyParam( $( this ).val() );
			} );
			renderSubsidyParam( 'value' );
		}
		// free_shipping — no extra params.
	}

	function renderSubsidyParam( mode ) {
		$( '#action-param-value, #action-param-percent' ).remove();

		if ( mode === 'value' ) {
			$( '#rule-action-params' ).append(
				'<label style="margin-left:8px;">' + withCurrency( i18n.subsidyInclVat ) + ' <input type="text" inputmode="decimal" autocomplete="off" id="action-param-value" style="width:100px;" /></label>'
			);		} else {
			$( '#rule-action-params' ).append(
				'<label style="margin-left:8px;">Percent: <input type="number" id="action-param-percent" min="0" max="100" step="1" style="width:80px;" /> %</label>'
			);
		}
	}

	/** -----------------------------------------------------------------
	 * Dynamic condition builder
	 * ---------------------------------------------------------------- */

	var conditionFieldOperators = {
		order_total:   [ [ '>=', '≥' ], [ '<=', '≤' ], [ '>', '>' ], [ '<', '<' ], [ '=', '=' ] ],
		order_weight:  [ [ '>=', '≥' ], [ '<=', '≤' ], [ '>', '>' ], [ '<', '<' ], [ '=', '=' ] ],
		product_shipping_class: [ [ 'not_in', 'does not contain' ], [ 'contains', 'contains' ] ],
		carrier:       [ [ '=', '=' ], [ 'in', 'in' ] ],
		delivery_type: [ [ '=', '=' ] ],
	};

	if ( services ) {
		conditionFieldOperators.service = [ [ 'in', 'in' ] ];
	}

	function buildValueInput( field, $row ) {
		$row.find( '.condition-value' ).remove();

		if ( field === 'service' ) {
			var $serviceSelect = $( '<select class="condition-value" data-testid="shipbg-condition-value">' );

			$.each( services || [], function ( i, service ) {
				$serviceSelect.append( $( '<option>' ).val( service.value ).text( service.label ) );
			} );

			$row.find( '.condition-operator' ).after( $serviceSelect );
		} else if ( field === 'carrier' ) {
			var $sel = $( '<select class="condition-value" data-testid="shipbg-condition-value">' );			var carriers = config.carriers || [];

			if ( carriers.length ) {
				$.each( carriers, function ( i, c ) {
					$sel.append( $( '<option>' ).val( c.slug ).text( c.name ) );
				} );
			} else {
				$sel.append( $( '<option value="">No carriers configured</option>' ) );
			}

			$row.find( '.condition-operator' ).after( $sel );
		} else if ( field === 'product_shipping_class' ) {
			var $classSelect = $( '<select class="condition-value" data-testid="shipbg-condition-value">' );
			var shippingClasses = config.shippingClasses || [];

			if ( shippingClasses.length ) {
				$.each( shippingClasses, function ( i, shippingClass ) {
					$classSelect.append( $( '<option>' ).val( shippingClass.slug ).text( shippingClass.name ) );
				} );
			} else {
				$classSelect.append( $( '<option value="">No shipping classes configured</option>' ) );
			}

			$row.find( '.condition-operator' ).after( $classSelect );
		} else if ( field === 'delivery_type' ) {
			var $dsel = $( '<select class="condition-value" data-testid="shipbg-condition-value">' );			$dsel.append( $( '<option>' ).val( 'home_delivery' ).text( 'Door to door' ) );
			$dsel.append( $( '<option>' ).val( 'pickup_point' ).text( 'Pickup point / Office' ) );
			$row.find( '.condition-operator' ).after( $dsel );
		} else {
			var $inp = $( '<input type="text" class="condition-value regular-text" data-testid="shipbg-condition-value" style="max-width:160px;" placeholder="value">' );

			if ( field === 'order_total' || field === 'order_weight' ) {
				$inp.attr( { inputmode: 'decimal', autocomplete: 'off' } );

				if ( field === 'order_total' ) {
					$inp.attr( 'placeholder', 'amount in ' + ( config.currency || '' ) + ' (e.g. 50.00)' );
				}
			}

			$row.find( '.condition-operator' ).after( $inp );
		}
	}

	function addConditionRow( existing ) {
		var $row  = $( '<div class="shipbg-condition-row" data-testid="shipbg-condition-row" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-bottom:6px;">' );

		// Field selector.
		var $field = $( '<select class="condition-field" data-testid="shipbg-condition-field">' );		$.each( conditionFieldOperators, function ( k ) {
			$field.append( $( '<option>' ).val( k ).text( fieldLabels[ k ] || k ) );
		} );

		// Operator selector (populated on field change).
		var $op = $( '<select class="condition-operator" data-testid="shipbg-condition-operator">' );
		// Remove button.
		var $del = $( '<button type="button" class="button button-small button-link-delete" title="Remove condition">&times;</button>' )
			.on( 'click', function () {
				$row.remove();
			} );

		$row.append( $field, $op, $del );
		$( '#rule-conditions-builder' ).append( $row );

		$field.on( 'change', function () {
			var f = $( this ).val();
			$op.empty();
			$.each( conditionFieldOperators[ f ] || [], function ( i, pair ) {
				$op.append( $( '<option>' ).val( pair[ 0 ] ).text( pair[ 1 ] ) );
			} );
			buildValueInput( f, $row );
		} ).trigger( 'change' );

		// Populate from existing condition.
		if ( existing ) {
			$field.val( existing.field ).trigger( 'change' );
			$op.val( existing.operator );

			var $valInput = $row.find( '.condition-value' );

			if ( existing.field === 'order_total' && typeof existing.value === 'number' ) {
				$valInput.val( inputAmount( existing.value ) );
			} else if ( existing.field === 'carrier' || existing.field === 'delivery_type' || existing.field === 'service' ) {
				var singleVal = Array.isArray( existing.value ) ? existing.value[ 0 ] : existing.value;
				$valInput.val( singleVal );
			} else if ( Array.isArray( existing.value ) ) {
				$valInput.val( existing.value.join( ', ' ) );
			} else {
				$valInput.val( existing.value );
			}
		}
	}

	/** -----------------------------------------------------------------
	 * Read form values → rule payload
	 * ---------------------------------------------------------------- */

	var submittedConditionRows = [];

	function readFormPayload() {
		clearFieldErrors();

		var name        = $( '#rule-name' ).val().trim();
		var stopOnMatch = $( '#rule-stop-on-match' ).prop( 'checked' );
		var enabled     = $( '#rule-enabled' ).prop( 'checked' );
		var actionType  = $( '#rule-action-type' ).val();

		// Build action.
		var action = { type: actionType };

		var errors = [];

		if ( actionType === 'flat_rate' || actionType === 'fixed_discount' ) {
			action.value = readCents( '#action-param-value', errors );
		} else if ( actionType === 'percentage_discount' ) {
			action.value = parseInt( $( '#action-param-percent' ).val() || 0, 10 );
		} else if ( actionType === 'merchant_subsidy' ) {
			var subsidyMode = $( '#action-param-subsidy-type' ).val();

			if ( subsidyMode === 'percent' ) {
				action.value = parseInt( $( '#action-param-percent' ).val() || 0, 10 );
				action.unit  = 'percent';
			} else {
				action.value = readCents( '#action-param-value', errors );
				action.unit  = 'fixed';
			}
		}

		// Build conditions.
		var conditions = [];
		submittedConditionRows = [];

		$( '.shipbg-condition-row' ).each( function () {
			var field = $( this ).find( '.condition-field' ).val();
			var op    = $( this ).find( '.condition-operator' ).val();
			var raw   = $( this ).find( '.condition-value' ).val();

			if ( raw !== null && typeof raw === 'string' ) {
				raw = raw.trim();
			}

			if ( ! field || ! op || ! raw ) {
				return;
			}

			var value;

			if ( field === 'order_total' ) {
				var parsed = Money.parse( raw );
				if ( parsed.error ) {
					flagInvalid( $( this ).find( '.condition-value' ), errors );
					return;
				}
				value = parsed.cents;
			} else if ( field === 'order_weight' ) {
				var parsedWeight = Money.parseNumber( raw, 6 );
				if ( parsedWeight.error ) {
					flagInvalid( $( this ).find( '.condition-value' ), errors, i18n.invalidNumber );
					return;
				}
				value = parseFloat( parsedWeight.text );
			} else if ( field === 'carrier' || field === 'delivery_type' || field === 'service' ) {
				value = ( op === 'in' ) ? [ raw ] : raw;
			} else if ( op === 'in' || op === 'not_in' ) {
				value = raw.split( ',' ).map( function ( v ) {
					return v.trim();
				} ).filter( Boolean );
			} else {
				value = raw;
			}

			conditions.push( { field: field, operator: op, value: value } );
			submittedConditionRows.push( $( this ) );
		} );

		var payload = {
			name:          name,
			enabled:       enabled,
			stop_on_match: stopOnMatch,
			conditions:    conditions,
			actions:       [ action ],
			errors:        errors,
		};

		if ( datedRules ) {
			// An empty field clears that date; ISO YYYY-MM-DD strings compare in date order.
			payload.starts_on = $( '#rule-starts-on' ).val() || null;
			payload.ends_on   = $( '#rule-ends-on' ).val() || null;

			if ( payload.starts_on && payload.ends_on && payload.ends_on < payload.starts_on ) {
				flagInvalid( $( '#rule-ends-on' ), errors, i18n.endBeforeStart );
			}
		}

		return payload;
	}

	/**
	 * Read a money input as integer cents. Invalid or blank input is flagged
	 * on the field and recorded in `errors` so the form is never submitted
	 * with a guessed amount (e.g. "4,50" must not silently become 400).
	 */
	function inputAmount( cents ) {
		return Money.toDisplay( Money.format( cents ), config.decimalSeparator );
	}

	function readCents( selector, errors ) {
		var $input = $( selector );
		var parsed = Money.parse( $input.val() );

		if ( parsed.error || parsed.absent ) {
			flagInvalid( $input, errors );
			return null;
		}

		return parsed.cents;
	}

	var fieldErrorCount = 0;

	/**
	 * Mark an amount field as invalid and show the message right under it,
	 * inside the modal (the page-level notices area sits behind the backdrop).
	 */
	function flagInvalid( $input, errors, message ) {
		var id     = 'shipbg-field-error-' + ( ++fieldErrorCount );
		var $err   = $( '<p class="shipbg-field-error" role="alert">' )
			.attr( 'id', id )
			.text( message || i18n.invalidAmount );
		var $row   = $input.closest( '.shipbg-condition-row' );
		var $label = $input.closest( 'label' );

		if ( $row.length ) {
			$row.append( $err );
		} else if ( $label.length ) {
			$label.after( $err );
		} else {
			$input.after( $err );
		}

		$input.addClass( 'form-invalid' ).attr( { 'aria-invalid': 'true', 'aria-describedby': id } );
		errors.push( $input );
	}

	function clearFieldError( $input ) {
		var id = $input.attr( 'aria-describedby' );

		if ( id && id.indexOf( 'shipbg-field-error-' ) === 0 ) {
			$( '#' + id ).remove();
			$input.removeAttr( 'aria-describedby' );
		}

		$input.removeClass( 'form-invalid' ).removeAttr( 'aria-invalid' );
	}

	function clearFieldErrors() {
		$( '#shipbg-rule-modal .shipbg-field-error, #shipbg-rule-modal .shipbg-modal-error' ).remove();
		$( '#shipbg-rule-modal [aria-invalid="true"]' ).each( function () {
			clearFieldError( $( this ) );
		} );
	}

	// The message goes away as soon as the merchant edits the field.
	$( document ).on( 'input change', '#shipbg-rule-modal [aria-invalid="true"]', function () {
		clearFieldError( $( this ) );
	} );

	/**
	 * Find the form input a backend field key (e.g. "name", "actions.0.value",
	 * "conditions.1.value") belongs to. Returns null when there is none.
	 */
	function inputForBackendField( key ) {
		var parts = key.split( '.' );

		if ( key === 'name' ) {
			return $( '#rule-name' );
		}

		if ( key === 'starts_on' || key === 'ends_on' ) {
			return $( key === 'starts_on' ? '#rule-starts-on' : '#rule-ends-on' );
		}

		if ( parts[ 0 ] === 'actions' && parts[ 1 ] === '0' ) {
			var map = {
				type:  '#rule-action-type',
				value: '#action-param-value, #action-param-percent',
				unit:  '#action-param-subsidy-type',
			};

			return map[ parts[ 2 ] ] ? $( map[ parts[ 2 ] ] ).first() : null;
		}

		if ( parts[ 0 ] === 'conditions' && submittedConditionRows[ parts[ 1 ] ] ) {
			var cell = { field: '.condition-field', operator: '.condition-operator', value: '.condition-value' }[ parts[ 2 ] ];

			return cell ? submittedConditionRows[ parts[ 1 ] ].find( cell ).first() : null;
		}

		return null;
	}

	/**
	 * Show a failed save inside the modal (the page-level notices area sits
	 * behind the backdrop). Backend field messages go under their field when the
	 * field is on the form; everything else is listed above the Save button.
	 */
	function showSaveError( err ) {
		var fieldErrors = ( err && err.data && err.data.errors ) ? err.data.errors : {};
		var loose       = [];
		var $first      = null;

		$.each( fieldErrors, function ( key, messages ) {
			var $input = inputForBackendField( key );

			if ( $input && $input.length ) {
				flagInvalid( $input, [], messages.join( ' ' ) );
				$first = $first || $input;
			} else {
				loose = loose.concat( messages );
			}
		} );

		if ( $first ) {
			$first.trigger( 'focus' );
		}

		if ( ! $first && ! loose.length ) {
			loose = [ ( err && err.message ) ? err.message : i18n.errorSaving ];
		}

		if ( loose.length ) {
			var $box = $( '<div class="shipbg-modal-error" role="alert">' );

			$.each( loose, function ( i, message ) {
				$box.append( $( '<p>' ).text( message ) );
			} );

			$box.insertBefore( '#shipbg-rule-form .submit' );
		}
	}

	/** -----------------------------------------------------------------
	 * Form submit — create or update
	 * ---------------------------------------------------------------- */

	$( document ).on( 'click', '#shipbg-rule-save', function ( e ) {
		e.preventDefault();

		var id      = $( '#rule-id' ).val();
		var payload = readFormPayload();

		if ( ! payload.name ) {
			flagInvalid( $( '#rule-name' ), payload.errors, i18n.nameRequired );
			payload.errors.unshift( payload.errors.pop() );
		}

		if ( payload.errors.length ) {
			// Each invalid field already shows its own message in the modal.
			payload.errors[ 0 ].trigger( 'focus' );
			return;
		}
		delete payload.errors;

		$( '#shipbg-save-status' ).text( i18n.saving );
		$( '#shipbg-rule-save' ).prop( 'disabled', true );

		var isNew   = ! id;
		var url     = isNew ? restUrl : restUrl + '/' + id;
		var method  = isNew ? 'POST' : 'PUT';

		// The form has no priority field; an update without it would move the
		// rule to priority 0, so keep the edited rule where it is in the order.
		if ( ! isNew && editingRule ) {
			payload.priority = editingRule.priority;
		}

		apiFetch( { url: url, method: method, data: payload } )
			.then( function () {
				$( '#shipbg-save-status' ).text( i18n.saved );
				$( '#shipbg-rule-save' ).prop( 'disabled', false );
				closeModal();
				loadRules();
			} )
			.catch( function ( err ) {
				$( '#shipbg-save-status' ).text( '' );
				$( '#shipbg-rule-save' ).prop( 'disabled', false );
				showSaveError( err );
			} );
	} );

	/** -----------------------------------------------------------------
	 * Event bindings
	 * ---------------------------------------------------------------- */

	$( document ).on( 'click', '#shipbg-add-rule', function () {
		openModal( null );
	} );

	$( document ).on( 'click', '#shipbg-modal-cancel, #shipbg-rule-modal-backdrop', function () {
		closeModal();
	} );

	$( document ).on( 'change', '#rule-action-type', function () {
		renderActionParams( $( this ).val() );
	} );

	$( document ).on( 'click', '#add-condition', function () {
		addConditionRow( null );
	} );

	$( document ).on( 'click', '#rule-dates-clear', function () {
		$( '#rule-starts-on, #rule-ends-on' ).val( '' ).trigger( 'change' );
	} );

	// Keyboard close on Escape.
	$( document ).on( 'keydown', function ( e ) {
		if ( e.key === 'Escape' && $( '#shipbg-rule-modal' ).is( ':visible' ) ) {
			closeModal();
		}
	} );

	/** -----------------------------------------------------------------
	 * Template picker — fetches templates from the backend, filters by
	 * configured carriers (client-side), and pre-fills the rule editor.
	 * No client-side cache — every picker open refetches.
	 * ---------------------------------------------------------------- */

	function isApplicable( template, configuredSlugs ) {
		if ( ! template.required_any_carrier || ! template.required_any_carrier.length ) {
			return true;
		}

		for ( var i = 0; i < template.required_any_carrier.length; i++ ) {
			if ( configuredSlugs.indexOf( template.required_any_carrier[ i ] ) !== -1 ) {
				return true;
			}
		}

		return false;
	}

	function templatePreviewLine( template ) {
		var cond = summariseConditions( template.conditions || [] );
		var act  = $( '<span>' ).text( summariseActions( template.actions || [] ) ).html();
		return cond + ' &nbsp;→&nbsp; ' + act;
	}

	function renderTemplateList( templates ) {
		var $list = $( '#shipbg-template-list' ).empty();

		if ( ! templates.length ) {
			$list.append( $( '<li>' ).text( i18n.noTemplatesAvailable ) );
			return;
		}

		$.each( templates, function ( idx, t ) {
			var $li = $( '<li>' )
				.attr( 'data-template-id', t.id )
				.attr( 'data-testid', 'shipbg-template-item' )
				.css( {
					padding:      '10px 12px',
					border:       '1px solid #c3c4c7',
					borderRadius: '3px',
					marginBottom: '8px',
					cursor:       'pointer',
					background:   '#fff',
				} );

			$li.append( $( '<strong>' ).text( t.name ) );
			$li.append( $( '<p>' ).css( { margin: '4px 0', color: '#646970' } ).text( t.description ) );
			$li.append( $( '<small>' ).html( '<em>' + templatePreviewLine( t ) + '</em>' ) );

			$li.on( 'click', function () {
				selectTemplate( t );
			} );

			$list.append( $li );
		} );
	}

	function openTemplatePicker() {
		clearNotices();

		apiFetch( { url: restUrl + '/templates', method: 'GET' } )
			.then( function ( resp ) {
				var templates       = ( resp && resp.data ) ? resp.data : [];
				var configuredSlugs = ( config.carriers || [] ).map( function ( c ) {
					return c.slug;
				} );
				var applicable      = templates.filter( function ( t ) {
					return isApplicable( t, configuredSlugs );
				} );

				renderTemplateList( applicable );
				$( '#shipbg-template-picker-modal' ).show();
			} )
			.catch( function () {
				showNotice( i18n.errorLoadingTemplates );
			} );
	}

	function closeTemplatePicker() {
		$( '#shipbg-template-picker-modal' ).hide();
	}

	function selectTemplate( template ) {
		closeTemplatePicker();
		openModalFromTemplate( template );
	}

	function openModalFromTemplate( template ) {
		clearNotices();
		resetModal();

		$( '#shipbg-modal-title' ).text( i18n.addRule );
		$( '#rule-id' ).val( '' );
		$( '#rule-name' ).val( template.name );
		$( '#rule-stop-on-match' ).prop( 'checked', !! template.stop_on_match );
		$( '#rule-enabled' ).prop( 'checked', true );

		if ( template.actions && template.actions.length ) {
			var action = template.actions[ 0 ];
			$( '#rule-action-type' ).val( action.type ).trigger( 'change' );

			if ( action.type === 'flat_rate' || action.type === 'fixed_discount' ) {
				$( '#action-param-value' ).val( action.value !== undefined ? inputAmount( action.value ) : '' );
			} else if ( action.type === 'percentage_discount' ) {
				$( '#action-param-percent' ).val( action.value !== undefined ? action.value : '' );
			} else if ( action.type === 'merchant_subsidy' ) {
				if ( action.unit === 'percent' ) {
					$( '#action-param-subsidy-type' ).val( 'percent' ).trigger( 'change' );
					$( '#action-param-percent' ).val( action.value !== undefined ? action.value : '' );
				} else {
					$( '#action-param-subsidy-type' ).val( 'value' ).trigger( 'change' );
					$( '#action-param-value' ).val( action.value !== undefined ? inputAmount( action.value ) : '' );
				}
			}
		}

		if ( template.conditions && template.conditions.length ) {
			$.each( template.conditions, function ( idx, c ) {
				addConditionRow( c );
			} );
		}

		$( '#shipbg-template-banner-name' ).text( template.name );
		$( '#shipbg-template-banner' ).show();

		$( '#shipbg-rule-modal' ).show();
	}

	function dismissTemplateBanner() {
		$( '#shipbg-template-banner' ).hide();
		$( '#shipbg-template-banner-name' ).text( '' );
	}

	$( document ).on( 'click', '#shipbg-from-template', function () {
		openTemplatePicker();
	} );

	$( document ).on( 'click', '#shipbg-template-cancel, #shipbg-template-picker-backdrop', function () {
		closeTemplatePicker();
	} );

	$( document ).on( 'click', '#shipbg-template-banner-clear', function ( e ) {
		e.preventDefault();
		dismissTemplateBanner();
	} );

	$( document ).on( 'keydown', function ( e ) {
		if ( e.key === 'Escape' && $( '#shipbg-template-picker-modal' ).is( ':visible' ) ) {
			closeTemplatePicker();
		}
	} );

	/** -----------------------------------------------------------------
	 * Init
	 * ---------------------------------------------------------------- */
	$( function () {
		// Trigger initial action params render.
		renderActionParams( 'free_shipping' );
		loadRules();
	} );

}( jQuery ) );
