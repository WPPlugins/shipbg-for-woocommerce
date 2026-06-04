( function ( $ ) {
	'use strict';

	var config = window.shipbgWizard || {};
	var settings = window.shipbgSettings || {};

	var currentStep = 1;
	var selectedCarriers = config.selectedCarriers || [];
	// verifiedCarriers[slug] === true means the merchant has successfully saved + live-tested
	// the carrier's credentials in this session, or their pre-existing credentials passed
	// re-verification on step 4 mount. The Next button on step 4 stays disabled until every
	// entry in selectedCarriers has verifiedCarriers[slug] === true.
	var verifiedCarriers = {};

	// editingState[slug + '-' + env] === true means the merchant has explicitly clicked Edit
	// to expand a connected card and replace credentials. Default (undefined) means: render
	// collapsed if the env-side has saved credentials, expanded otherwise.
	var editingState = {};

	// Carrier-specific identifier key used to render "Connected as X" in the collapsed summary.
	var summaryKeyByCarrier = {
		econt: 'username',
		speedy: 'username',
		boxnow: 'partner_id',
		sameday: 'username',
		bgpost: 'portal_username',
		a1post: 'username',
		postone: 'client_id',
	};

	function init() {
		currentStep = parseInt( $( '.shipbg-step-item.is-active' ).data( 'step' ), 10 ) || 1;

		bindNav();
		renderStep( currentStep );
	}

	function bindNav() {
		$( '#shipbg-wizard-next' ).on( 'click', handleNext );
		$( '#shipbg-wizard-back' ).on( 'click', handleBack );
	}

	function showStep( step ) {
		$( '.shipbg-wizard-step' ).hide();
		$( '#shipbg-step-' + step ).show();
		updateStepIndicator( step );
		currentStep = step;
		updateNav();
		saveStep( step );
		renderStep( step );
	}

	function updateStepIndicator( step ) {
		$( '.shipbg-step-item' ).each( function () {
			var itemStep = parseInt( $( this ).data( 'step' ), 10 ) || 0;
			$( this )
				.toggleClass( 'is-active', itemStep === step )
				.toggleClass( 'is-completed', itemStep > 0 && itemStep < step );
		} );
	}

	function updateNav() {
		$( '#shipbg-wizard-back' ).toggle( currentStep > 1 );
		$( '#shipbg-wizard-next' ).toggle( currentStep < 6 );
		refreshNextButton();
	}

	function allSelectedCarriersVerified() {
		if ( ! selectedCarriers.length ) {
			return false;
		}
		for ( var i = 0; i < selectedCarriers.length; i++ ) {
			if ( ! verifiedCarriers[ selectedCarriers[ i ] ] ) {
				return false;
			}
		}
		return true;
	}

	function refreshNextButton() {
		var $next = $( '#shipbg-wizard-next' );
		if ( currentStep !== 4 ) {
			$next.prop( 'disabled', false ).removeAttr( 'title' );
			return;
		}
		if ( allSelectedCarriersVerified() ) {
			$next.prop( 'disabled', false ).removeAttr( 'title' );
		} else {
			$next.prop( 'disabled', true ).attr( 'title', config.i18n.nextDisabledReason || 'Save and verify every selected carrier before continuing.' );
		}
	}

	function saveStep( step ) {
		window.ShipBGRestClient.post( 'wizard/step', { step: step } );
	}

	function handleNext() {
		if ( ! validateStep( currentStep ) ) {
			return;
		}
		saveStepData( currentStep );
		if ( currentStep < 6 ) {
			showStep( currentStep + 1 );
		}
	}

	function handleBack() {
		if ( currentStep > 1 ) {
			showStep( currentStep - 1 );
		}
	}

	function validateStep( step ) {
		if ( step === 1 && ! config.isConnected ) {
			alert( config.i18n.connectRequired );
			return false;
		}
		if ( step === 2 ) {
			var required = [ 'sender_name', 'sender_phone', 'sender_city', 'sender_country_code' ];
			for ( var i = 0; i < required.length; i++ ) {
				var val = $( '#shipbg-' + required[ i ].replace( /_/g, '-' ) ).val();
				if ( ! val || ! val.trim() ) {
					alert( config.i18n.senderRequired );
					return false;
				}
			}
		}
		if ( step === 3 ) {
			var nextSelected = [];
			$( '.shipbg-carrier-check:checked' ).each( function () {
				nextSelected.push( $( this ).val() );
			} );
			if ( nextSelected.length === 0 ) {
				$( '#shipbg-carrier-selection-error' ).show();
				return false;
			}
			$( '#shipbg-carrier-selection-error' ).hide();
			// Drop any prior verifications for carriers that are no longer selected so a
			// deselect+reselect forces a fresh save+test on step 4. Without this, removing
			// a carrier on step 3 then re-adding it could carry an old verified flag.
			var kept = {};
			for ( var k = 0; k < nextSelected.length; k++ ) {
				if ( verifiedCarriers[ nextSelected[ k ] ] ) {
					kept[ nextSelected[ k ] ] = true;
				}
			}
			verifiedCarriers = kept;
			selectedCarriers = nextSelected;
		}
		if ( step === 4 ) {
			if ( ! allSelectedCarriersVerified() ) {
				$( '#shipbg-carrier-config-error' ).show();
				return false;
			}
			$( '#shipbg-carrier-config-error' ).hide();
		}
		return true;
	}

	function saveStepData( step ) {
		if ( step === 2 ) {
			saveSender();
		}
		if ( step === 3 ) {
			saveCarriersSelection();
		}
	}

	function renderStep( step ) {
		switch ( step ) {
			case 2:
				renderStep2();
				break;
			case 3:
				renderStep3();
				break;
			case 4:
				renderStep4();
				break;
			case 5:
				renderStep5();
				break;
			case 6:
				renderStep6();
				break;
		}
	}

	function renderStep2() {
		var data = config.senderData || {};
		$( '#shipbg-sender-name' ).val( data.name || '' );
		$( '#shipbg-sender-company' ).val( data.company || '' );
		$( '#shipbg-sender-phone' ).val( data.phone || '' );
		$( '#shipbg-sender-email' ).val( data.email || '' );
		$( '#shipbg-sender-country-code' ).val( data.country_code || 'BG' );
		$( '#shipbg-sender-city' ).val( data.city || '' );
		$( '#shipbg-sender-postal-code' ).val( data.postal_code || '' );
		$( '#shipbg-sender-street' ).val( data.street || '' );
		$( '#shipbg-sender-street-number' ).val( data.street_number || '' );

		var displayName = data.name || data.company || '';
		if ( displayName ) {
			var greeting = ( config.i18n.senderGreeting || 'Great to know you, {name}' ).replace( '{name}', displayName );
			$( '#shipbg-sender-heading' ).text( greeting );
		}
	}

	function saveSender() {
		var data = {
			sender_name: $( '#shipbg-sender-name' ).val(),
			sender_company: $( '#shipbg-sender-company' ).val(),
			sender_phone: $( '#shipbg-sender-phone' ).val(),
			sender_email: $( '#shipbg-sender-email' ).val(),
			sender_country_code: $( '#shipbg-sender-country-code' ).val(),
			sender_city: $( '#shipbg-sender-city' ).val(),
			sender_postal_code: $( '#shipbg-sender-postal-code' ).val(),
			sender_street: $( '#shipbg-sender-street' ).val(),
			sender_street_number: $( '#shipbg-sender-street-number' ).val(),
		};
		window.ShipBGRestClient.post( 'wizard/sender', data );
	}

	function renderStep3() {
		var $grid = $( '#shipbg-carrier-selection' );
		if ( $grid.children().length > 0 ) {
			return;
		}

		var imagesUrl = ( config.carrierImagesUrl || '' ).replace( /\/$/, '' ) + '/';

		$.each( config.carriers || {}, function ( slug, info ) {
			var unavailable = !! info.unavailable;
			var preselected = ! unavailable && ( info.has_credentials || ( selectedCarriers.indexOf( slug ) !== -1 ) );
			var selectedClass = preselected ? ' is-selected' : '';
			var unavailableClass = unavailable ? ' is-unavailable' : '';
			var checked = preselected ? ' checked' : '';
			var disabled = unavailable ? ' disabled aria-disabled="true"' : '';
			var logoUrl = imagesUrl + slug + '.png';
			var badge = unavailable
				? '<span class="shipbg-coming-soon-badge">' + escapeHtml( info.unavailable_label || config.i18n.comingSoon || 'Coming soon' ) + '</span>'
				: '';
			var html =
				'<label class="shipbg-carrier-card' + selectedClass + unavailableClass + '" data-slug="' + slug + '">' +
				'<input type="checkbox" class="shipbg-carrier-check" value="' + slug + '"' + checked + disabled + ' />' +
				'<img class="shipbg-carrier-logo" src="' + escapeHtml( logoUrl ) + '" alt="" />' +
				'<span class="shipbg-carrier-name">' + escapeHtml( info.name ) + '</span>' +
				badge +
				'</label>';
			$grid.append( html );
		} );

		$grid.on( 'change', '.shipbg-carrier-check', function () {
			var $card = $( this ).closest( '.shipbg-carrier-card' );
			if ( $card.hasClass( 'is-unavailable' ) ) {
				$( this ).prop( 'checked', false );
				return;
			}
			$card.toggleClass( 'is-selected', $( this ).is( ':checked' ) );
		} );
	}

	function saveCarriersSelection() {
		window.ShipBGRestClient.post( 'wizard/carriers', { carriers: selectedCarriers.filter( function ( slug ) {
			return ! ( config.carriers[ slug ] && config.carriers[ slug ].unavailable );
		} ) } );
	}

	function renderStep4() {
		var $container = $( '#shipbg-carrier-configs' );
		$container.empty();

		var toShow = selectedCarriers.length > 0
			? selectedCarriers
			: Object.keys( config.carriers || {} ).filter( function ( slug ) {
				return ! ( config.carriers[ slug ] && config.carriers[ slug ].unavailable );
			} );
		var i18n = config.i18n || {};
		verifiedCarriers = {};

		$.each( toShow, function ( i, slug ) {
			var info = config.carriers[ slug ];
			if ( ! info || info.unavailable ) {
				return;
			}
			var fields = ( config.carrierFields || {} )[ slug ] || {};
			var defaultSandbox = !! ( info.has_sandbox_credentials && ! info.has_prod_credentials );
			var hasActiveAccount = defaultSandbox ? !! info.sandbox_account_id : !! info.account_id;
			if ( hasActiveAccount && ! hasUnsetRequiredDynamicFieldForInfo( slug, info, defaultSandbox ) ) {
				verifiedCarriers[ slug ] = true;
			}
			var html = '<div class="shipbg-carrier-config" data-slug="' + slug + '" data-account-id="' + ( info.account_id || '' ) + '" data-sandbox-account-id="' + ( info.sandbox_account_id || '' ) + '">';
			html += '<div class="shipbg-carrier-config-header">';
			html += '<strong>' + escapeHtml( info.name ) + '</strong>';
			html += '<span class="shipbg-carrier-status" style="display:none;"></span>';
			html += '</div>';
			html += '<p class="shipbg-carrier-help">' + escapeHtml( info.help ) + '</p>';
			html += '<div class="shipbg-carrier-fields">';

			$.each( fields, function ( key, field ) {
				var type = field.type || 'text';
				var isDynamic = 'select' === type && !! field.dynamic_source;
				html += '<div class="shipbg-carrier-field' + ( isDynamic ? ' shipbg-carrier-field--dynamic' : '' ) + '">';
				html += '<label>' + escapeHtml( field.label ) + '</label>';
				if ( 'select' === type ) {
					var dynAttr = isDynamic ? ' data-dynamic-source="' + escapeHtml( String( field.dynamic_source ) ) + '"' : '';
					var emptyLabelAttr = field.dynamic_empty_label ? ' data-dynamic-empty-label="' + escapeHtml( String( field.dynamic_empty_label ) ) + '"' : '';
					var settingsAttr = field.settings_field ? ' data-settings-field="1"' : '';
					html += '<select class="shipbg-credential-input regular-text" data-key="' + key + '"' + dynAttr + emptyLabelAttr + settingsAttr + ( isDynamic ? ' disabled' : '' ) + '>';
					if ( isDynamic ) {
						var loadingLabel = field.dynamic_empty_label || config.i18n.dynamicLoading || ( field.description || 'Save credentials first to populate.' );
						html += '<option value="">' + escapeHtml( String( loadingLabel ) ) + '</option>';
					} else {
						var options = field.options || {};
						var defaultValue = field[ 'default' ] != null ? String( field[ 'default' ] ) : '';
						$.each( options, function ( value, label ) {
							var optValue = String( value );
							var selected = defaultValue === optValue ? ' selected' : '';
							html += '<option value="' + escapeHtml( optValue ) + '"' + selected + '>' + escapeHtml( String( label ) ) + '</option>';
						} );
					}
					html += '</select>';
					if ( field.description ) {
						html += '<p class="shipbg-field-description">' + escapeHtml( String( field.description ) ) + '</p>';
					}
				} else {
					html += '<input type="' + type + '" class="shipbg-credential-input regular-text" data-key="' + key + '" />';
				}
				html += '</div>';
			} );

			html += '</div>';
			if ( info.supports_sandbox === true ) {
				html += '<div class="shipbg-carrier-sandbox">';
				html += '<label class="shipbg-sandbox-label">';
				html += '<input type="checkbox" class="shipbg-sandbox-check"' + ( defaultSandbox ? ' checked' : '' ) + ' /> ';
				html += escapeHtml( config.i18n.useSandbox || 'Use sandbox/test mode' );
				html += '</label>';
				html += '</div>';
			}
			html += '<div class="shipbg-carrier-summary">';
			html += '<span class="shipbg-carrier-summary-text"></span>';
			html += '<button type="button" class="button button-secondary shipbg-edit-carrier">' + escapeHtml( i18n.edit || 'Edit' ) + '</button>';
			html += '<button type="button" class="button-link shipbg-retest-carrier">' + escapeHtml( i18n.retest || 'Re-test' ) + '</button>';
			html += '<button type="button" class="button-link shipbg-remove-carrier">' + escapeHtml( i18n.remove || 'Remove' ) + '</button>';
			html += '<span class="shipbg-carrier-msg shipbg-carrier-msg-summary" aria-live="polite"></span>';
			html += '</div>';
			html += '<div class="shipbg-carrier-actions">';
			html += '<button type="button" class="button button-primary shipbg-save-carrier">' + escapeHtml( i18n.saveAndTest || 'Save & test' ) + '</button>';
			html += '<button type="button" class="button-link shipbg-cancel-edit">' + escapeHtml( i18n.cancel || 'Cancel' ) + '</button>';
			html += '<button type="button" class="button-link shipbg-remove-carrier">' + escapeHtml( i18n.remove || 'Remove' ) + '</button>';
			html += '<span class="shipbg-carrier-msg" aria-live="polite"></span>';
			html += '</div>';
			html += '<div class="shipbg-carrier-pending">';
			html += '<p class="shipbg-pending-msg">' + escapeHtml( i18n.credsSavedPickToFinish || 'Credentials saved. Pick the option above to finish setup.' ) + '</p>';
			html += '<button type="button" class="button-link shipbg-remove-carrier">' + escapeHtml( i18n.remove || 'Remove' ) + '</button>';
			html += '<span class="shipbg-carrier-msg shipbg-carrier-msg-pending" aria-live="polite"></span>';
			html += '</div>';
			html += '</div>';
			$container.append( html );

			populateCredentialFields( $container.find( '.shipbg-carrier-config[data-slug="' + slug + '"]' ), info, defaultSandbox );
		} );

		$container.off( 'click.shipbg-save click.shipbg-remove click.shipbg-edit click.shipbg-retest click.shipbg-cancel change.shipbg-sandbox change.shipbg-dynamic' );
		$container.on( 'click.shipbg-save', '.shipbg-save-carrier', function () {
			var $card = $( this ).closest( '.shipbg-carrier-config' );
			saveAndTestCarrier( $card );
		} );
		$container.on( 'click.shipbg-remove', '.shipbg-remove-carrier', function () {
			var $card = $( this ).closest( '.shipbg-carrier-config' );
			removeCarrier( $card );
		} );
		$container.on( 'click.shipbg-edit', '.shipbg-edit-carrier', function () {
			var $card = $( this ).closest( '.shipbg-carrier-config' );
			editCarrier( $card );
		} );
		$container.on( 'click.shipbg-retest', '.shipbg-retest-carrier', function () {
			var $card = $( this ).closest( '.shipbg-carrier-config' );
			retestCarrier( $card );
		} );
		$container.on( 'click.shipbg-cancel', '.shipbg-cancel-edit', function () {
			var $card = $( this ).closest( '.shipbg-carrier-config' );
			cancelEdit( $card );
		} );
		$container.on( 'change.shipbg-sandbox', '.shipbg-sandbox-check', function () {
			var $card = $( this ).closest( '.shipbg-carrier-config' );
			var slug = $card.data( 'slug' );
			var info = config.carriers[ slug ];
			// Switching env invalidates any prior verification for this carrier card.
			delete verifiedCarriers[ slug ];
			$card.removeData( 'shipbg-verified-snapshot' );
			// Reset edit state on env toggle — new side decides collapsed/expanded based on its own connection status.
			delete editingState[ slug + '-sandbox' ];
			delete editingState[ slug + '-prod' ];
			// Clear any stale failure/success message from the previous side; without this the
			// old red lines persist after env toggle and re-flow next to the buttons.
			$card.find( '.shipbg-carrier-msg' ).empty().removeClass( 'is-error is-success is-stale' );
			populateCredentialFields( $card, info, $( this ).is( ':checked' ) );
			refreshNextButton();
		} );
		$container.on( 'change.shipbg-dynamic', '.shipbg-credential-input[data-dynamic-source]', function () {
			if ( ! $( this ).val() ) {
				return;
			}
			var $card = $( this ).closest( '.shipbg-carrier-config' );
			saveAndTestCarrier( $card );
		} );
		refreshNextButton();
	}

	function hasUnsetRequiredDynamicFieldForInfo( slug, info, isTest ) {
		var fields = ( config.carrierFields || {} )[ slug ] || {};
		var senderConfig = isTest ? ( info.sandbox_sender_config || {} ) : ( info.production_sender_config || {} );
		var hasUnset = false;
		Object.keys( fields ).forEach( function ( key ) {
			var field = fields[ key ];
			if ( ! field || ! field.dynamic_source ) {
				return;
			}
			var value = senderConfig[ key ];
			if ( value != null && value !== '' ) {
				return;
			}
			// Speedy sender_account is stored as sender_type + client_id (not as sender_account directly).
			// Treat the field as configured when either storage key carries a value.
			if ( slug === 'speedy' && key === 'sender_account' ) {
				if ( senderConfig.sender_type === 'private_person' || senderConfig.sender_type === 'company' ) {
					return;
				}
			}
			hasUnset = true;
		} );
		return hasUnset;
	}

	function hasUnsetRequiredDynamicField( $card, info, isTest ) {
		return hasUnsetRequiredDynamicFieldForInfo( $card.data( 'slug' ), info, isTest );
	}

	function populateCredentialFields( $card, info, isTest ) {
		// Seed data-account-id so getCarrierFormData() flips to update mode and omits empty fields.
		if ( info.account_id ) {
			$card.data( 'account-id', info.account_id );
		}
		if ( info.sandbox_account_id ) {
			$card.data( 'sandbox-account-id', info.sandbox_account_id );
		}

		var slug = $card.data( 'slug' );
		var env = isTest ? 'sandbox' : 'prod';
		var senderConfig = isTest ? ( info.sandbox_sender_config || {} ) : ( info.production_sender_config || {} );
		var hasAccount = isTest ? !! info.has_sandbox_credentials : !! info.has_prod_credentials;
		var placeholder = hasAccount ? ( config.i18n.leaveBlankToKeep || '' ) : '';
		var isEditing = !! editingState[ slug + '-' + env ];
		var isCollapsed = hasAccount && ! isEditing;

		var isPending = hasAccount && ! isEditing && hasUnsetRequiredDynamicField( $card, info, isTest );
		if ( isPending ) {
			isCollapsed = false;
		}

		$card.toggleClass( 'is-collapsed', isCollapsed );
		$card.toggleClass( 'is-pending-config', isPending );
		$card.find( '.shipbg-cancel-edit' ).toggle( hasAccount );
		setSummaryText( $card, info, senderConfig, isTest );

		$card.find( '.shipbg-credential-input' ).each( function () {
			var $input = $( this );
			var key = $input.data( 'key' );
			var type = ( $input.attr( 'type' ) || 'text' ).toLowerCase();
			var tag = ( this.tagName || '' ).toLowerCase();
			var prefill = senderConfig ? senderConfig[ key ] : null;

			// Speedy: derive sender_account form value from stored sender_type + client_id.
			if ( slug === 'speedy' && key === 'sender_account' && ( prefill == null || prefill === '' ) && senderConfig ) {
				if ( senderConfig.sender_type === 'private_person' ) {
					prefill = 'private_person';
				} else if ( senderConfig.sender_type === 'company' && senderConfig.client_id != null && senderConfig.client_id !== '' ) {
					prefill = String( senderConfig.client_id );
				}
			}

			// Show "Leave blank to keep current" when stored creds exist AND user is not in Edit mode.
			// In Edit mode, the placeholder is empty so the user is not confused about whether to type.
			if ( hasAccount && ! isEditing && 'select' !== tag ) {
				$input.attr( 'placeholder', placeholder );
			} else if ( isEditing ) {
				$input.removeAttr( 'placeholder' );
			}

			// Prefill non-password fields with stored values UNLESS the user is editing. In Edit
			// mode every field starts blank so the user can re-type cleanly (Q1B sub-decision).
			if ( ! isEditing && 'password' !== type && prefill != null && prefill !== '' ) {
				$input.val( prefill );
				if ( $input.data( 'shipbg-saved-value' ) === undefined ) {
					$input.data( 'shipbg-saved-value', prefill );
				}
			}
		} );

		var $status = $card.find( '.shipbg-carrier-status' );
		if ( hasAccount ) {
			$status.text( isTest ? ( config.i18n.sandboxConnected || '' ) : ( config.i18n.productionConnected || '' ) ).show();
		} else {
			$status.hide();
		}

		var accountId = isTest ? ( info.sandbox_account_id || '' ) : ( info.account_id || '' );
		if ( hasAccount && accountId ) {
			loadDynamicSelects( $card, accountId );
		}

	}

	function setSummaryText( $card, info, senderConfig, isTest ) {
		var slug = $card.data( 'slug' );
		var i18n = config.i18n || {};
		var key = summaryKeyByCarrier[ slug ];
		var identifier = key && senderConfig && senderConfig[ key ] ? String( senderConfig[ key ] ) : '';
		var connectedLabel = isTest
			? ( i18n.sandboxConnected || 'Sandbox connected' )
			: ( i18n.productionConnected || 'Production connected' );
		var text = identifier
			? ( i18n.connectedAs ? i18n.connectedAs.replace( '%s', identifier ) : 'Connected as ' + identifier )
			: connectedLabel;
		$card.find( '.shipbg-carrier-summary-text' ).text( text );
	}

	function loadDynamicSelects( $card, accountId ) {
		var $selects = $card.find( '.shipbg-credential-input[data-dynamic-source]' );
		if ( ! $selects.length || ! accountId ) {
			return;
		}

		window.ShipBGRestClient.get( 'carriers/' + encodeURIComponent( accountId ) + '/discovery' ).then( function ( response ) {
			var payload = response || {};
			if ( payload.data && typeof payload.data === 'object' ) {
				payload = payload.data;
			}
			if ( payload.data && typeof payload.data === 'object' ) {
				payload = payload.data;
			}

			$selects.each( function () {
				var $select = $( this );
				var source = $select.data( 'dynamic-source' );
				var emptyLabel = $select.data( 'dynamic-empty-label' ) || config.i18n.dynamicEmpty || '— Select —';
				var rows = Array.isArray( payload[ source ] ) ? payload[ source ] : [];
				var savedValue = String( $select.data( 'shipbg-saved-value' ) || $select.val() || '' );
				var $card = $select.closest( '.shipbg-carrier-config' );
				var slug = $card.data( 'slug' );
				var key = $select.data( 'key' );
				var field = ( ( config.carrierFields || {} )[ slug ] || {} )[ key ] || {};
				var staticOptions = field.options && typeof field.options === 'object' ? field.options : {};
				var staticKeys = Object.keys( staticOptions );

				$select.empty().prop( 'disabled', false );
				$select.append( $( '<option>' ).val( '' ).text( emptyLabel ) );
				$.each( staticKeys, function ( _, optValue ) {
					$select.append( $( '<option>' ).val( optValue ).text( staticOptions[ optValue ] ) );
				} );

				$.each( rows, function ( _, item ) {
					var value, label;
				if ( source === 'senders' ) {
					value = String( item.id );
					label = ( item.name || item.identifier || item.id ) + ( item.identifier ? ' (' + item.identifier + ')' : '' );
				} else if ( source === 'contracts' ) {
					value = String( item.clientId || item.id || '' );
					label = ( item.name || ( 'Contract ' + value ) ) + ' (' + value + ')';
				} else if ( source === 'pickup_points' ) {
					value = String( item.id );
					var pickupLabel = item.alias || ( 'Pickup Point ' + item.id );
					if ( item.address ) {
						pickupLabel += ' — ' + item.address;
					}
					var cityName = item.city && typeof item.city === 'object' ? item.city.name : item.city;
					if ( cityName ) {
						pickupLabel += ' (' + cityName + ')';
					}
					label = pickupLabel;
				} else {
					value = String( item.id || item.value || item.code || '' );
					label = item.name || item.label || value;
				}
					$select.append( $( '<option>' ).val( value ).text( label ) );
				} );

				if ( savedValue ) {
					$select.val( savedValue );
				}
				// Do NOT auto-select the only option for source='contracts' — empty value ("Send as private person") must remain the explicit user choice.
			} );
		} ).catch( function () {
			$selects.each( function () {
				var $select = $( this );
				var emptyLabel = $select.data( 'dynamic-empty-label' ) || config.i18n.dynamicLoadFailed || 'Failed to load options.';
				$select.empty().prop( 'disabled', false );
				$select.append( $( '<option>' ).val( '' ).text( emptyLabel ) );
			} );
		} );
	}

	function getCarrierFormData( $card ) {
		var credentials = {};
		var settings = {};
		// Update mode = this card already has a stored account on the selected side.
		// In update mode any empty input means "leave the stored value as-is" (matches the
		// placeholder hint); the backend never sees the key and won't re-validate it.
		// In create mode (no stored account) empty values are still sent so the backend
		// applies its required-field validation and the merchant sees the real error.
		var isTest = $card.find( '.shipbg-sandbox-check' ).is( ':checked' );
		var accountId = isTest ? ( $card.data( 'sandbox-account-id' ) || '' ) : ( $card.data( 'account-id' ) || '' );
		var isUpdate = !! accountId;

		$card.find( '.shipbg-credential-input' ).each( function () {
			var $input = $( this );
			var key = $input.data( 'key' );
			var value = $input.val();
			var isSettings = $input.attr( 'data-settings-field' ) === '1';
			var isEmpty = value == null || value === '';

			if ( isUpdate && isEmpty ) {
				return;
			}
			// Create mode: still skip empty password fields. A blank password on create is
			// never a meaningful submit (cred schemas require it) and lets the backend
			// surface a clean required-field error instead of empty-string noise.
			if ( ! isUpdate && ( $input.attr( 'type' ) || '' ).toLowerCase() === 'password' && isEmpty ) {
				return;
			}

			if ( isSettings ) {
				settings[ key ] = value;
			} else {
				credentials[ key ] = value;
			}
		} );
		return { credentials: credentials, settings: settings };
	}

	function saveAndTestCarrier( $card ) {
		if ( $card.data( 'shipbg-saving' ) ) {
			return;
		}
		var slug = $card.data( 'slug' );
		var isTest = $card.find( '.shipbg-sandbox-check' ).is( ':checked' );
		var accountId = isTest ? ( $card.data( 'sandbox-account-id' ) || '' ) : ( $card.data( 'account-id' ) || '' );
		var $msg = $card.find( '.shipbg-carrier-msg' );
		var i18n = config.i18n || {};

		var formData = getCarrierFormData( $card );
		// Q3A: when the card is already verified and the form values are unchanged since the
		// last successful save+test, skip the round-trip. Keeps the green pill and avoids
		// hammering the carrier API on idle button mashes.
		var snapshot = $card.data( 'shipbg-verified-snapshot' );
		var currentSig = JSON.stringify( formData );
		if ( verifiedCarriers[ slug ] && snapshot && snapshot === currentSig ) {
			$msg.text( '✓ ' + ( i18n.verified || 'Verified' ) ).removeClass( 'is-error is-stale' ).addClass( 'is-success' );
			return;
		}

		$msg.empty().removeClass( 'is-error is-success is-stale' );

		// Drop any prior verified flag while the round-trip is in flight. If the merchant
		// hits Next mid-verify, the disabled-Next gate must still hold.
		delete verifiedCarriers[ slug ];
		$card.removeData( 'shipbg-verified-snapshot' );
		refreshNextButton();

		$card.data( 'shipbg-saving', true );
		var $saveBtn = $card.find( '.shipbg-save-carrier' );
		$saveBtn.prop( 'disabled', true );

		window.ShipBGRestClient.post( 'carriers', {
			carrier: slug,
			credentials: formData.credentials,
			carrier_settings: formData.settings,
			is_test: isTest,
			account_id: accountId,
		} ).then( function ( res ) {
			var info = config.carriers[ slug ];
			if ( res.data && res.data.account_id ) {
				if ( isTest ) {
					$card.data( 'sandbox-account-id', res.data.account_id );
					info.sandbox_account_id = res.data.account_id;
					info.has_sandbox_credentials = true;
				} else {
					$card.data( 'account-id', res.data.account_id );
					info.account_id = res.data.account_id;
					info.has_prod_credentials = true;
				}
				info.has_credentials = true;
			}
			var senderConfigKey = isTest ? 'sandbox_sender_config' : 'production_sender_config';
			info[ senderConfigKey ] = info[ senderConfigKey ] || {};
			Object.keys( formData.credentials || {} ).forEach( function ( k ) {
				info[ senderConfigKey ][ k ] = formData.credentials[ k ];
			} );
			Object.keys( formData.settings || {} ).forEach( function ( k ) {
				info[ senderConfigKey ][ k ] = formData.settings[ k ];
			} );
			delete editingState[ slug + '-' + ( isTest ? 'sandbox' : 'prod' ) ];
			populateCredentialFields( $card, info, isTest );
			verifiedCarriers[ slug ] = true;
			// Snapshot the form so a follow-up Save & test with no edits skips the API call.
			$card.data( 'shipbg-verified-snapshot', JSON.stringify( getCarrierFormData( $card ) ) );
			$card.find( '.shipbg-carrier-msg-summary' ).text( '✓ ' + ( i18n.verified || 'Verified' ) ).removeClass( 'is-error is-stale' ).addClass( 'is-success' );
			refreshNextButton();
		} ).catch( function ( res ) {
			var headline = ( res && res.message ) || ( i18n.verifyFailed || 'Verification failed' );
			var errors = res && res.errors;
			delete verifiedCarriers[ slug ];

			// Q1A: dedupe. Backend ProblemDetails often carries the headline both as `message`
			// AND as a single-item entry in `errors[*]`. Render each unique string once. If
			// only one unique string exists, drop the list and just show it as the message.
			var uniqueMessages = [];
			var seen = {};
			var push = function ( raw ) {
				if ( raw == null ) { return; }
				var s = String( raw ).trim();
				if ( ! s || seen[ s ] ) { return; }
				seen[ s ] = true;
				uniqueMessages.push( s );
			};
			push( headline );
			if ( errors && typeof errors === 'object' ) {
				Object.keys( errors ).forEach( function ( field ) {
					var msgs = errors[ field ];
					if ( typeof msgs === 'string' ) { msgs = [ msgs ]; }
					if ( ! Array.isArray( msgs ) ) { return; }
					msgs.forEach( push );
				} );
			}

			if ( uniqueMessages.length <= 1 ) {
				$msg.text( uniqueMessages[ 0 ] || ( i18n.verifyFailed || 'Verification failed' ) ).addClass( 'is-error' );
			} else {
				var items = uniqueMessages.slice( 1 ).map( function ( m ) {
					return '<li>' + escapeHtml( m ) + '</li>';
				} ).join( '' );
				$msg.html( '<strong>' + escapeHtml( uniqueMessages[ 0 ] ) + '</strong><ul class="shipbg-error-list">' + items + '</ul>' ).addClass( 'is-error' );
			}
			refreshNextButton();
		} ).then( clearSaving, clearSaving );

		function clearSaving() {
			$card.removeData( 'shipbg-saving' );
			$saveBtn.prop( 'disabled', false );
		}
	}

	function removeCarrier( $card ) {
		var slug = $card.data( 'slug' );
		var info = config.carriers[ slug ] || {};
		var i18n = config.i18n || {};
		if ( ! window.confirm( i18n.removeConfirm || 'Remove this carrier?' ) ) {
			return;
		}

		var prodId = $card.data( 'account-id' ) || info.account_id || '';
		var sandboxId = $card.data( 'sandbox-account-id' ) || info.sandbox_account_id || '';
		var deletes = [];
		if ( prodId ) {
			deletes.push( window.ShipBGRestClient.del( 'carriers/' + encodeURIComponent( prodId ) ) );
		}
		if ( sandboxId ) {
			deletes.push( window.ShipBGRestClient.del( 'carriers/' + encodeURIComponent( sandboxId ) ) );
		}

		var finish = function () {
			info.account_id = '';
			info.sandbox_account_id = '';
			info.has_prod_credentials = false;
			info.has_sandbox_credentials = false;
			info.has_credentials = false;
			delete verifiedCarriers[ slug ];
			selectedCarriers = selectedCarriers.filter( function ( s ) { return s !== slug; } );
			// Sync the step-3 checkbox grid so the merchant sees the carrier is no longer
			// selected if they navigate back.
			$( '.shipbg-carrier-check[value="' + slug + '"]' ).prop( 'checked', false )
				.closest( '.shipbg-carrier-card' ).removeClass( 'is-selected' );
			saveCarriersSelection();
			$card.remove();
			refreshNextButton();
		};

		if ( ! deletes.length ) {
			finish();
			return;
		}
		Promise.all( deletes.map( function ( p ) { return Promise.resolve( p ).catch( function () { return null; } ); } ) ).then( finish );
	}

	function editCarrier( $card ) {
		var slug = $card.data( 'slug' );
		var isTest = $card.find( '.shipbg-sandbox-check' ).is( ':checked' );
		var info = config.carriers[ slug ] || {};
		// Editing invalidates the verified-this-session flag — user is about to replace creds.
		delete verifiedCarriers[ slug ];
		$card.removeData( 'shipbg-verified-snapshot' );
		editingState[ slug + '-' + ( isTest ? 'sandbox' : 'prod' ) ] = true;
		$card.find( '.shipbg-carrier-msg' ).empty().removeClass( 'is-error is-success is-stale' );
		$card.find( '.shipbg-carrier-msg-summary' ).empty().removeClass( 'is-error is-success is-stale' );
		// Q1B: blank everything on Edit — user re-types all fields.
		$card.find( '.shipbg-credential-input' ).each( function () {
			var $input = $( this );
			var tag = ( this.tagName || '' ).toLowerCase();
			if ( 'select' === tag ) {
				$input.val( $input.find( 'option' ).first().val() );
			} else {
				$input.val( '' );
			}
		} );
		populateCredentialFields( $card, info, isTest );
		refreshNextButton();
	}

	function cancelEdit( $card ) {
		var slug = $card.data( 'slug' );
		var isTest = $card.find( '.shipbg-sandbox-check' ).is( ':checked' );
		var info = config.carriers[ slug ] || {};
		delete editingState[ slug + '-' + ( isTest ? 'sandbox' : 'prod' ) ];
		$card.find( '.shipbg-carrier-msg' ).empty().removeClass( 'is-error is-success is-stale' );
		populateCredentialFields( $card, info, isTest );
	}

	function retestCarrier( $card ) {
		if ( $card.data( 'shipbg-saving' ) ) {
			return;
		}
		var slug = $card.data( 'slug' );
		var isTest = $card.find( '.shipbg-sandbox-check' ).is( ':checked' );
		var accountId = isTest ? ( $card.data( 'sandbox-account-id' ) || '' ) : ( $card.data( 'account-id' ) || '' );
		var $msg = $card.find( '.shipbg-carrier-msg-summary' );
		var i18n = config.i18n || {};

		if ( ! accountId ) {
			return;
		}

		$msg.text( i18n.retesting || 'Re-testing…' ).removeClass( 'is-error is-success is-stale' );
		$card.data( 'shipbg-saving', true );
		var $retestBtn = $card.find( '.shipbg-retest-carrier' );
		$retestBtn.prop( 'disabled', true );

		// verify=true forces the backend to run $verifier->execute() against the merged stored credentials.
		window.ShipBGRestClient.post( 'carriers', {
			carrier: slug,
			credentials: {},
			carrier_settings: {},
			is_test: isTest,
			account_id: accountId,
			verify: true,
		} ).then( function () {
			verifiedCarriers[ slug ] = true;
			$msg.text( '✓ ' + ( i18n.verified || 'Verified' ) ).removeClass( 'is-error is-stale' ).addClass( 'is-success' );
			refreshNextButton();
		} ).catch( function ( res ) {
			var info = config.carriers[ slug ] || {};
			delete verifiedCarriers[ slug ];
			// On Re-test failure expand the card so the merchant can replace credentials.
			editingState[ slug + '-' + ( isTest ? 'sandbox' : 'prod' ) ] = true;
			populateCredentialFields( $card, info, isTest );
			var $msgExp = $card.find( '.shipbg-carrier-msg' ).not( '.shipbg-carrier-msg-summary' );
			var headline = ( res && res.message ) || ( i18n.verifyFailed || 'Verification failed' );
			$msgExp.text( headline ).addClass( 'is-error' );
			refreshNextButton();
		} ).then( function () {
			$card.removeData( 'shipbg-saving' );
			$retestBtn.prop( 'disabled', false );
		}, function () {
			$card.removeData( 'shipbg-saving' );
			$retestBtn.prop( 'disabled', false );
		} );
	}

	var originalNextLabel = null;

	function setStepLoading( loading ) {
		var $next = $( '#shipbg-wizard-next' );
		if ( originalNextLabel === null ) {
			originalNextLabel = $next.text();
		}
		if ( loading ) {
			$next.prop( 'disabled', true ).addClass( 'is-loading' ).text( config.i18n.verifying || 'Verifying...' );
		} else {
			$next.prop( 'disabled', false ).removeClass( 'is-loading' ).text( originalNextLabel );
		}
	}

	function renderSupportBox() {
		return '<div class="shipbg-support-box" role="alert">'
			+ '<strong class="shipbg-support-title">' + escapeHtml( config.i18n.supportTitle || 'Need help?' ) + '</strong>'
			+ '<p class="shipbg-support-message">' + escapeHtml( config.i18n.supportMessage || 'One or more checks did not pass. Please contact us.' ) + '</p>'
			+ '<a class="button button-secondary shipbg-support-cta" href="' + escapeHtml( config.callbackUrl || 'https://shipbg.com/contacts' ) + '" target="_blank" rel="noopener noreferrer">'
			+ escapeHtml( config.i18n.supportCta || 'Contact us' ) + '</a>'
			+ '</div>';
	}

	function renderStep5() {
		setStepLoading( true );
		$( '#shipbg-step-5 .shipbg-support-box' ).remove();

		var ratePromise = runRateVerification();
		$( '#shipbg-rate-verification-rerun' ).off( 'click' ).on( 'click', runRateVerification );

		var $list = $( '#shipbg-preflight-list' );
		$list.html( '<p class="shipbg-preflight-loading"><span class="shipbg-spinner" aria-hidden="true"></span> ' + escapeHtml( config.i18n.checking || 'Checking...' ) + '</p>' );

		var preflightFailed = false;
		var preflightPromise = window.ShipBGRestClient.get( 'wizard/preflight' ).then( function ( res ) {
			if ( res.success && res.data ) {
				var checks = res.data;
				var html = '';
				var hasBlocks = false;

				$.each( checks, function ( id, check ) {
					if ( ! check.ok && ! check.fixable ) {
						preflightFailed = true;
					}
					var icon = check.ok ? '&#10004;' : ( check.fixable ? '&#128295;' : '&#9888;' );
					var fixAttr = check.fixAction ? ' data-fix-action="' + check.fixAction + '"' : '';
					html += '<div class="shipbg-preflight-item' + ( check.ok ? ' is-ok' : '' ) + ( check.fixable ? ' is-fixable' : '' ) + '" data-check="' + id + '"' + fixAttr + '>';
					html += '<span class="shipbg-preflight-icon">' + icon + '</span>';
					html += '<span class="shipbg-preflight-label">' + escapeHtml( check.label ) + '</span>';
					if ( ! check.ok && check.fixable ) {
						html += ' <button type="button" class="button button-small shipbg-fix-btn">Fix</button>';
					}
					html += '</div>';

					if ( id === 'checkout' && ! check.ok ) {
						hasBlocks = true;
					}
				} );

				$list.html( html );
				$( '#shipbg-preflight-blocks' ).toggle( hasBlocks );

				setTimeout( function () {
					$( '.shipbg-fix-btn' ).each( function () {
						$( this ).trigger( 'click' );
					} );
				}, 100 );
			} else {
				preflightFailed = true;
				$list.html( '<p class="shipbg-preflight-error">' + escapeHtml( config.i18n.preflightError || 'Preflight checks failed.' ) + '</p>' );
			}
		} ).catch( function () {
			preflightFailed = true;
			$list.html( '<p class="shipbg-preflight-error">' + escapeHtml( config.i18n.preflightError || 'Preflight checks failed.' ) + '</p>' );
		} );

		Promise.all( [ Promise.resolve( ratePromise ), Promise.resolve( preflightPromise ) ] ).finally( function () {
			setStepLoading( false );
			var rateFailed = $( '#shipbg-rate-verification' ).hasClass( 'has-failure' );
			$( '#shipbg-step-5 .shipbg-support-box' ).remove();
			if ( preflightFailed || rateFailed ) {
				$( '#shipbg-rate-verification' ).after( renderSupportBox() );
			}
		} );

		$list.on( 'click', '.shipbg-fix-btn', function () {
			var $item = $( this ).closest( '.shipbg-preflight-item' );
			var fixAction = $item.data( 'fix-action' );
			var $btn = $( this );
			$btn.prop( 'disabled', true ).text( 'Fixing...' );

			if ( fixAction === 'fix_phone' ) {
				window.ShipBGRestClient.post( 'wizard/fix-phone' ).then( function () {
					$item.addClass( 'is-ok' );
					$item.find( '.shipbg-preflight-icon' ).html( '&#10004;' );
					$btn.remove();
				} );
			} else if ( fixAction === 'setup_zones' ) {
				window.ShipBGRestClient.post( 'wizard/zone' ).then( function () {
					$item.addClass( 'is-ok' );
					$item.find( '.shipbg-preflight-icon' ).html( '&#10004;' );
					$btn.remove();
				} );
			}
		} );
	}

	function runRateVerification() {
		var $wrap = $( '#shipbg-rate-verification' );
		var $list = $( '#shipbg-rate-verification-list' );
		var $empty = $( '#shipbg-rate-verification-empty' );
		var $debug = $( '#shipbg-rate-verification-debug' );

		$wrap.removeClass( 'has-failure is-complete' ).addClass( 'is-loading' );
		$( '#shipbg-step-5 .shipbg-support-box' ).remove();

		$list.html(
			'<div class="shipbg-rate-verification-loading">'
				+ '<span class="shipbg-spinner shipbg-spinner-lg" aria-hidden="true"></span>'
				+ '<p class="shipbg-rate-verification-status">' + escapeHtml( config.i18n.calculating || 'Calculating rates...' ) + '</p>'
				+ '</div>'
		);
		$empty.hide();
		$debug.text( '' );

		var $debugWrap = $( '.shipbg-rate-verification-debug' );

		var ratePromise = window.ShipBGRestClient.post( 'wizard/verify-rates' ).then( function ( res ) {
			if ( ! res.success ) {
				$wrap.addClass( 'has-failure' );
				$list.html( '<p class="shipbg-rate-verification-error">' + escapeHtml( res.message || 'Rate verification failed.' ) + '</p>' );
				$debugWrap.show();
				return;
			}

			var data = res.data || {};
			var scenarios = data.scenarios || [];

			if ( ! scenarios.length ) {
				$wrap.addClass( 'has-failure' );
				$list.html( '<p class="shipbg-rate-verification-error">' + escapeHtml( config.i18n.noRatesForCarrier || 'No applicable destinations.' ) + '</p>' );
				$empty.show();
				$debugWrap.show();
				return;
			}

			var html = '';
			var anyOk = false;
			var hasFailure = false;

			$.each( scenarios, function ( _, scenario ) {
				html += '<div class="shipbg-rate-scenario">';
				html += '<h4 class="shipbg-rate-scenario-title">' + escapeHtml( scenario.name ) + '</h4>';

				if ( scenario.error ) {
					hasFailure = true;
					html += '<div class="shipbg-rate-row-error">' + escapeHtml( scenario.error ) + '</div>';
				}

				$.each( scenario.results || [], function ( _, row ) {
					anyOk = anyOk || row.ok;
					if ( ! row.ok ) { hasFailure = true; }
					html += '<div class="shipbg-rate-row' + ( row.ok ? ' is-ok' : ' is-err' ) + '">';
					html += '<div class="shipbg-rate-row-head">';
					html += '<span class="shipbg-rate-icon">' + ( row.ok ? '&#10004;' : '&#10006;' ) + '</span>';
					html += '<strong>' + escapeHtml( row.name ) + '</strong>';
					html += '</div>';

					html += renderRateGroup( config.i18n.toAddress || 'To address', row.home_rates );
					html += renderRateGroup( config.i18n.toPickupPoint || 'To pickup point', row.pickup_rates );

					if ( ! row.ok ) {
						html += '<div class="shipbg-rate-row-error">' + escapeHtml( config.i18n.noRatesForCarrier || 'No rates returned for this carrier.' ) + '</div>';
					}

					html += '</div>';
				} );

				html += '</div>';
			} );

			$list.html( html );

			if ( anyOk ) {
				$empty.hide();
			} else {
				$empty.show();
			}

			if ( hasFailure ) {
				$wrap.addClass( 'has-failure' );
				$debug.text( JSON.stringify( scenarios.map( function ( s ) { return { scenario: s.id, recipient: s.recipient, debug: s.debug }; } ), null, 2 ) );
				$debugWrap.show();
			} else {
				$debug.text( '' );
				$debugWrap.hide();
			}
		} ).catch( function ( err ) {
			$wrap.addClass( 'has-failure' );
			$list.html( '<p class="shipbg-rate-verification-error">' + escapeHtml( err.message || 'Rate verification failed.' ) + '</p>' );
			$empty.show();
			$debugWrap.show();
		} );

		var cleanup = function () {
			$wrap.removeClass( 'is-loading' ).addClass( 'is-complete' );
			if ( $wrap.hasClass( 'has-failure' ) && ! $( '#shipbg-step-5 .shipbg-support-box' ).length ) {
				$wrap.after( renderSupportBox() );
			}
		};
		return ratePromise.then( cleanup, cleanup );
	}

	function renderRateGroup( label, rates ) {
		if ( ! rates || ! rates.length ) {
			return '';
		}
		var html = '<div class="shipbg-rate-row-group">';
		html += '<span class="shipbg-rate-row-label">' + escapeHtml( label ) + ':</span>';
		var unique = {};
		$.each( rates, function ( _, rate ) {
			var priceObj = rate.price && typeof rate.price === 'object' ? rate.price : null;
			var priceCents = priceObj && priceObj.amount != null
				? priceObj.amount
				: ( typeof rate.price === 'number' ? rate.price : null );
			var currency = ( priceObj && priceObj.currency ) || rate.currency || '';
			var key = ( rate.service_code || rate.service_name || '' ) + '|' + ( priceCents != null ? priceCents : rate.price_formatted );
			if ( unique[ key ] ) { return; }
			unique[ key ] = true;
			var name = rate.service_name || rate.service_code || '—';
			var amount = rate.price_formatted != null && rate.price_formatted !== ''
				? rate.price_formatted
				: ( priceCents != null ? ( priceCents / 100 ).toFixed( 2 ) : '—' );
			html += ' <span class="shipbg-rate-pill">' + escapeHtml( name ) + ': <strong>' + escapeHtml( String( amount ) ) + ' ' + escapeHtml( currency ) + '</strong></span>';
		} );
		html += '</div>';
		return html;
	}

	function renderStep6() {
		$( '#shipbg-wizard-next' ).hide();
		$( '#shipbg-wizard-finish' ).off( 'click' ).on( 'click', function () {
			window.ShipBGRestClient.post( 'wizard/finish' ).then( function ( res ) {
				if ( res.success && res.data && res.data.redirect ) {
					window.location = res.data.redirect;
				}
			} );
		} );
	}

	function escapeHtml( text ) {
		if ( ! text ) {
			return '';
		}
		var map = {
			'&': '&amp;',
			'<': '&lt;',
			'>': '&gt;',
			'"': '&quot;',
			"'": '&#039;',
		};
		return text.replace( /[&<>"']/g, function ( m ) {
			return map[ m ];
		} );
	}

	$( init );
} )( jQuery );
