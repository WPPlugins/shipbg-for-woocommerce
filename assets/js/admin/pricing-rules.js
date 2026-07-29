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

	var config    = ShipBGPricingRules;
	var restUrl   = config.restUrl;
	var nonce     = config.nonce;
	var i18n      = config.i18n;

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
		order_total:   'Order total',
		order_weight:  'Order weight',
		product_shipping_class: 'Product shipping class',
		carrier:       'Carrier',
		delivery_type: 'Delivery type',
	};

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
				val = ( c.value / 100 ).toFixed( 2 ) + ' ' + currencySymbol();
			} else if ( c.field === 'carrier' ) {				val = Array.isArray( c.value )
					? c.value.map( carrierLabel ).join( ', ' )
					: carrierLabel( String( c.value ) );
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
					return 'Flat rate: ' + ( a.value / 100 ).toFixed( 2 ) + ' ' + currencySymbol();				case 'percentage_discount':
					return 'Discount: ' + a.value + '%';
				case 'fixed_discount':
					return 'Discount: ' + ( a.value / 100 ).toFixed( 2 ) + ' ' + currencySymbol() + ' off';				case 'merchant_subsidy':
					if ( a.unit === 'percent' ) {
						return 'Subsidy: ' + a.value + '%';
					}

					return 'Subsidy: ' + ( a.value / 100 ).toFixed( 2 ) + ' ' + currencySymbol();				default:
					return a.type;
			}
		} ).join( ', ' );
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
			$( '<span>' ).addClass( 'shipbg-priority-value' ).text( rule.priority )
		);
		$tr.append( $priorityCell );
		// Name.
		$tr.append(
			$( '<td>' ).attr( 'data-label', 'Name' ).text( rule.name )
		);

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
		var ids = [];

		$( '#shipbg-rules-list tr[data-rule-id]' ).each( function ( idx ) {
			ids.push( $( this ).attr( 'data-rule-id' ) );

			// Priority lives inline with the drag handle in the first cell;
			// update just the priority value span so the handle icon stays.
			$( this ).find( '.shipbg-priority-value' ).text( idx );
		} );
		apiFetch( {
			url:    restUrl + '/reorder',
			method: 'PUT',
			data:   { ids: ids },
		} ).catch( function () {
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

		if ( rule ) {
			$( '#shipbg-modal-title' ).text( i18n.editRule );
			$( '#rule-id' ).val( rule.id );
			$( '#rule-name' ).val( rule.name );
			$( '#rule-stop-on-match' ).prop( 'checked', !! rule.stop_on_match );
			$( '#rule-enabled' ).prop( 'checked', !! rule.enabled );

			// Populate action.
			if ( rule.actions && rule.actions.length ) {
				var action = rule.actions[ 0 ];
				$( '#rule-action-type' ).val( action.type ).trigger( 'change' );

				if ( action.type === 'flat_rate' || action.type === 'fixed_discount' ) {
					$( '#action-param-value' ).val( action.value !== undefined ? ( action.value / 100 ).toFixed( 2 ) : '' );
				} else if ( action.type === 'percentage_discount' ) {
					$( '#action-param-percent' ).val( action.value !== undefined ? action.value : '' );
				} else if ( action.type === 'merchant_subsidy' ) {
					if ( action.unit === 'percent' ) {
						$( '#action-param-subsidy-type' ).val( 'percent' ).trigger( 'change' );
						$( '#action-param-percent' ).val( action.value !== undefined ? action.value : '' );
					} else {
						$( '#action-param-subsidy-type' ).val( 'value' ).trigger( 'change' );
						$( '#action-param-value' ).val( action.value !== undefined ? ( action.value / 100 ).toFixed( 2 ) : '' );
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
		$( '#rule-id' ).val( '' );
		$( '#rule-name' ).val( '' );
		$( '#rule-stop-on-match' ).prop( 'checked', true );
		$( '#rule-enabled' ).prop( 'checked', true );
		$( '#rule-action-type' ).val( 'free_shipping' ).trigger( 'change' );
		$( '#rule-conditions-builder' ).empty();
		$( '#shipbg-save-status' ).text( '' );
		$( '#shipbg-template-banner' ).hide();
		$( '#shipbg-template-banner-name' ).text( '' );
	}
	/** -----------------------------------------------------------------
	 * Dynamic action params
	 * ---------------------------------------------------------------- */

	function renderActionParams( type ) {
		var $container = $( '#rule-action-params' ).empty();

		if ( type === 'flat_rate' ) {
			$container.append(
				'<label>' + 'Amount (' + currencySymbol() + '): ' +
				'<input type="number" id="action-param-value" min="0" step="0.01" style="width:100px;" /></label>'
			);		} else if ( type === 'percentage_discount' ) {
			$container.append(
				'<label>' + 'Percent off: ' +
				'<input type="number" id="action-param-percent" min="0" max="100" step="1" style="width:80px;" /> %</label>'
			);
		} else if ( type === 'fixed_discount' ) {
			$container.append(
				'<label>' + 'Amount off (' + currencySymbol() + '): ' +
				'<input type="number" id="action-param-value" min="0" step="0.01" style="width:100px;" /></label>'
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
				'<label style="margin-left:8px;">Amount (' + currencySymbol() + '): <input type="number" id="action-param-value" min="0" step="0.01" style="width:100px;" /></label>'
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

	function buildValueInput( field, $row ) {
		$row.find( '.condition-value' ).remove();

		if ( field === 'carrier' ) {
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
				$inp.attr( 'type', 'number' ).attr( 'step', '0.01' );

				if ( field === 'order_total' ) {
					$inp.attr( 'placeholder', 'amount in ' + ( config.currency || '' ) + ' (e.g. 50.00)' );
				}
			}

			$row.find( '.condition-operator' ).after( $inp );
		}
	}

	function addConditionRow( existing ) {
		var $row  = $( '<div class="shipbg-condition-row" data-testid="shipbg-condition-row" style="display:flex;gap:8px;align-items:center;margin-bottom:6px;">' );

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
				$valInput.val( ( existing.value / 100 ).toFixed( 2 ) );
			} else if ( existing.field === 'carrier' || existing.field === 'delivery_type' ) {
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

	function readFormPayload() {
		var name        = $( '#rule-name' ).val().trim();
		var stopOnMatch = $( '#rule-stop-on-match' ).prop( 'checked' );
		var enabled     = $( '#rule-enabled' ).prop( 'checked' );
		var actionType  = $( '#rule-action-type' ).val();

		// Build action.
		var action = { type: actionType };

		if ( actionType === 'flat_rate' || actionType === 'fixed_discount' ) {
			action.value = Math.round( parseFloat( $( '#action-param-value' ).val() || 0 ) * 100 );
		} else if ( actionType === 'percentage_discount' ) {
			action.value = parseInt( $( '#action-param-percent' ).val() || 0, 10 );
		} else if ( actionType === 'merchant_subsidy' ) {
			var subsidyMode = $( '#action-param-subsidy-type' ).val();

			if ( subsidyMode === 'percent' ) {
				action.value = parseInt( $( '#action-param-percent' ).val() || 0, 10 );
				action.unit  = 'percent';
			} else {
				action.value = Math.round( parseFloat( $( '#action-param-value' ).val() || 0 ) * 100 );
				action.unit  = 'fixed';
			}
		}

		// Build conditions.
		var conditions = [];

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
				value = Math.round( parseFloat( raw ) * 100 );
			} else if ( field === 'order_weight' ) {
				value = parseFloat( raw );
			} else if ( field === 'carrier' || field === 'delivery_type' ) {
				value = ( op === 'in' ) ? [ raw ] : raw;
			} else if ( op === 'in' || op === 'not_in' ) {
				value = raw.split( ',' ).map( function ( v ) {
					return v.trim();
				} ).filter( Boolean );
			} else {
				value = raw;
			}

			conditions.push( { field: field, operator: op, value: value } );
		} );

		return {
			name:          name,
			enabled:       enabled,
			stop_on_match: stopOnMatch,
			conditions:    conditions,
			actions:       [ action ],
		};
	}

	/** -----------------------------------------------------------------
	 * Form submit — create or update
	 * ---------------------------------------------------------------- */

	$( document ).on( 'click', '#shipbg-rule-save', function ( e ) {
		e.preventDefault();

		var id      = $( '#rule-id' ).val();
		var payload = readFormPayload();

		if ( ! payload.name ) {
			showNotice( 'Rule name is required.' );
			return;
		}

		$( '#shipbg-save-status' ).text( i18n.saving );
		$( '#shipbg-rule-save' ).prop( 'disabled', true );

		var isNew   = ! id;
		var url     = isNew ? restUrl : restUrl + '/' + id;
		var method  = isNew ? 'POST' : 'PUT';

		apiFetch( { url: url, method: method, data: payload } )
			.then( function () {
				$( '#shipbg-save-status' ).text( i18n.saved );
				$( '#shipbg-rule-save' ).prop( 'disabled', false );
				closeModal();
				loadRules();
			} )
			.catch( function ( err ) {
				var msg = ( err && err.message ) ? err.message : i18n.errorSaving;
				$( '#shipbg-save-status' ).text( '' );
				$( '#shipbg-rule-save' ).prop( 'disabled', false );
				showNotice( msg );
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
				$( '#action-param-value' ).val( action.value !== undefined ? ( action.value / 100 ).toFixed( 2 ) : '' );
			} else if ( action.type === 'percentage_discount' ) {
				$( '#action-param-percent' ).val( action.value !== undefined ? action.value : '' );
			} else if ( action.type === 'merchant_subsidy' ) {
				if ( action.unit === 'percent' ) {
					$( '#action-param-subsidy-type' ).val( 'percent' ).trigger( 'change' );
					$( '#action-param-percent' ).val( action.value !== undefined ? action.value : '' );
				} else {
					$( '#action-param-subsidy-type' ).val( 'value' ).trigger( 'change' );
					$( '#action-param-value' ).val( action.value !== undefined ? ( action.value / 100 ).toFixed( 2 ) : '' );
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
