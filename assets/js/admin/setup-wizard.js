( function ( $ ) {
	'use strict';

	var config = window.shipbgWizard || {};
	var settings = window.shipbgSettings || {};
	var restBase = ( window.shipbg_rest && window.shipbg_rest.base_url ) ? window.shipbg_rest.base_url : '/wp-json/shipbg/v1/';
	var restNonce = ( window.shipbg_rest && window.shipbg_rest.rest_nonce ) ? window.shipbg_rest.rest_nonce : '';

	var currentStep = 1;
	var totalSteps = 6;
	var selectedCarriers = config.selectedCarriers || [];
	// verifiedCarriers[slug] === true means the merchant has successfully saved + live-tested
	// the carrier's credentials in this session, or their pre-existing credentials passed
	// re-verification on configure-step mount. The Next button stays disabled until every
	// entry in selectedCarriers has verifiedCarriers[slug] === true.
	var verifiedCarriers = {};
	var senderReadyCarriers = {};
	var rateScenarioState = [];
	var rateScenarioDefaults = {};
	var rateScenarioCurrent = {};

	// editingState[slug + '-' + env] === true means the merchant has explicitly clicked Edit
	// to expand a connected card and replace credentials. Default (undefined) means: render
	// collapsed if the env-side has saved credentials, expanded otherwise.
	var editingState = {};

	function shouldEnhanceSelect( field, isDynamic ) {
		var options = field && field.options ? Object.keys( field.options ) : [];
		return !! isDynamic || options.length > 5;
	}

	function getSelectClass( field, isDynamic ) {
		return shouldEnhanceSelect( field, isDynamic ) ? 'wc-enhanced-select' : '';
	}

	function getAutocompleteValue( type ) {
		return ( type || '' ).toLowerCase() === 'password' ? 'new-password' : 'off';
	}

	function getNoAutofillName() {
		return 'sbg_na_' + Date.now().toString( 36 ) + '_' + Math.random().toString( 36 ).slice( 2, 10 );
	}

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
		$( '#shipbg-wizard-next' ).toggle( currentStep < totalSteps );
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

	function hasUnverifiedSavedCarrier() {
		for ( var i = 0; i < selectedCarriers.length; i++ ) {
			var slug = selectedCarriers[ i ];
			var info = config.carriers[ slug ] || {};
			if ( verifiedCarriers[ slug ] ) {
				continue;
			}
			if ( info.has_credentials || info.account_id || info.sandbox_account_id ) {
				return true;
			}
		}
		return false;
	}

	function allSelectedCarriersSenderReady() {
		if ( ! selectedCarriers.length ) {
			return false;
		}
		for ( var i = 0; i < selectedCarriers.length; i++ ) {
			if ( ! senderReadyCarriers[ selectedCarriers[ i ] ] ) {
				return false;
			}
		}
		return true;
	}

	function refreshNextButton() {
		var $next = $( '#shipbg-wizard-next' );
		var $configError = $( '#shipbg-carrier-config-error' );
		var $senderError = $( '#shipbg-carrier-sender-error' );
		if ( currentStep !== 3 && currentStep !== 4 ) {
			$next.prop( 'disabled', false ).removeAttr( 'title' );
			$configError.hide();
			$senderError.hide();
			return;
		}
		if ( currentStep === 3 && allSelectedCarriersVerified() ) {
			$next.prop( 'disabled', false ).removeAttr( 'title' );
			$configError.hide();
			return;
		}
		if ( currentStep === 4 && allSelectedCarriersSenderReady() ) {
			$next.prop( 'disabled', false ).removeAttr( 'title' );
			$senderError.hide();
			return;
		}
		if ( currentStep === 3 ) {
			// Surface the "why you can't continue" message proactively — not just
			// on a Next click — so merchants with pre-configured (but untested)
			// carriers immediately see they must Re-test each one.
			$next.prop( 'disabled', true ).attr( 'title', config.i18n.nextDisabledReason || 'Save and verify every selected carrier before continuing.' );
			$configError.toggle( hasUnverifiedSavedCarrier() );
		} else if ( currentStep === 4 ) {
			$next.prop( 'disabled', true ).attr( 'title', config.i18n.senderNextDisabledReason || 'Complete sender information before continuing.' );
			$senderError.show();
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
		if ( currentStep < totalSteps ) {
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
			// deselect+reselect forces a fresh save+test on configure step. Without this, removing
			// a carrier on step 3 then re-adding it could carry an old verified flag.
			var kept = {};
			for ( var k = 0; k < nextSelected.length; k++ ) {
				if ( verifiedCarriers[ nextSelected[ k ] ] ) {
					kept[ nextSelected[ k ] ] = true;
				}
			}
			verifiedCarriers = kept;
			senderReadyCarriers = {};
			selectedCarriers = nextSelected;
		}
		if ( step === 3 ) {
			if ( ! allSelectedCarriersVerified() ) {
				$( '#shipbg-carrier-config-error' ).toggle( hasUnverifiedSavedCarrier() );
				return false;
			}
			$( '#shipbg-carrier-config-error' ).hide();
		}
		if ( step === 4 ) {
			if ( ! allSelectedCarriersSenderReady() ) {
				$( '#shipbg-carrier-sender-error' ).show();
				return false;
			}
			$( '#shipbg-carrier-sender-error' ).hide();
		}
		return true;
	}

	function saveStepData( step ) {
		if ( step === 2 ) {
			saveCarriersSelection();
		}
	}

	function renderStep( step ) {
		switch ( step ) {
			case 2:
				renderStep3();
				break;
			case 3:
				renderAuthStep();
				break;
			case 4:
				renderSenderStep();
				break;
			case 5:
				renderStep5();
				break;
			case 6:
				renderStep6();
				break;
		}
	}

	function renderStep3() {
		var $grid = $( '#shipbg-carrier-selection' );
		if ( $grid.children().length > 0 ) {
			return;
		}

		var imagesUrl = ( config.carrierImagesUrl || '' ).replace( /\/$/, '' ) + '/';

		$.each( config.carriers || {}, function ( slug, info ) {
			var unavailable = !! info.unavailable;
			var preselected = ! unavailable && ( selectedCarriers.indexOf( slug ) !== -1 );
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
				'<input type="checkbox" class="shipbg-carrier-check" value="' + slug + '"' + checked + disabled + ' autocomplete="off" />' +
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

	function renderAuthStep() {
		var $container = $( '#shipbg-carrier-auth-configs' );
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
			var fields = filterCarrierFieldsForStage( ( config.carrierFields || {} )[ slug ] || {}, 'auth', slug );
			var defaultSandbox = !! ( info.has_sandbox_credentials && ! info.has_prod_credentials );
			var hasActiveAccount = defaultSandbox ? !! info.sandbox_account_id : !! info.account_id;
			if ( hasActiveAccount ) {
				verifiedCarriers[ slug ] = true;
			}
			var html = '<div class="shipbg-carrier-config" data-slug="' + slug + '" data-account-id="' + ( info.account_id || '' ) + '" data-sandbox-account-id="' + ( info.sandbox_account_id || '' ) + '">';
			html += '<div class="shipbg-carrier-config-header">';
			html += '<strong>' + escapeHtml( info.name ) + '</strong>';
			html += '<span class="shipbg-carrier-status" style="display:none;"></span>';
			html += '</div>';
			html += '<p class="shipbg-carrier-help">' + ( info.help_html || escapeHtml( info.help ) ) + '</p>';
			html += '<div class="shipbg-carrier-fields">';

			$.each( fields, function ( key, field ) {
				var type = field.type || 'text';
				var isDynamic = 'select' === type && !! field.dynamic_source;
				var settingsAttr = ( field.settings_field || field.sender_config_field ) ? ' data-settings-field="1"' : '';
				html += '<div class="shipbg-carrier-field' + ( isDynamic ? ' shipbg-carrier-field--dynamic' : '' ) + '">';
				html += '<label>' + escapeHtml( field.label ) + '</label>';
				if ( 'select' === type ) {
					var dynAttr = isDynamic ? ' data-dynamic-source="' + escapeHtml( String( field.dynamic_source ) ) + '"' : '';
					var emptyLabelAttr = field.dynamic_empty_label ? ' data-dynamic-empty-label="' + escapeHtml( String( field.dynamic_empty_label ) ) + '"' : '';
					html += '<select class="' + getSelectClass( field, isDynamic ) + ' shipbg-credential-input regular-text" data-key="' + key + '"' + dynAttr + emptyLabelAttr + settingsAttr + ' autocomplete="off"' + ( isDynamic ? ' disabled' : '' ) + '>';
					if ( isDynamic ) {
						var loadingLabel = field.dynamic_empty_label || config.i18n.dynamicLoading || ( field.description || 'Loading options...' );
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
					html += '<input type="' + type + '" class="shipbg-credential-input regular-text" data-key="' + key + '"' + settingsAttr + ' autocomplete="' + getAutocompleteValue( type ) + '" />';
				}
				html += '</div>';
			} );

			html += '</div>';
			if ( info.supports_sandbox === true ) {
				html += '<div class="shipbg-carrier-sandbox">';
				html += '<label class="shipbg-sandbox-label">';
				html += '<input type="checkbox" class="shipbg-sandbox-check"' + ( defaultSandbox ? ' checked' : '' ) + ' autocomplete="off" /> ';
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

			var $card = $container.find( '.shipbg-carrier-config[data-slug="' + slug + '"]' );
			populateCredentialFields( $card, info, defaultSandbox, 'auth' );
			initializeEnhancedSelects( $card );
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
			populateCredentialFields( $card, info, $( this ).is( ':checked' ), 'auth' );
			initializeEnhancedSelects( $card );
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

	function renderSenderStep() {
		var $container = $( '#shipbg-carrier-sender-configs' );
		$container.empty();
		senderReadyCarriers = {};

		var toShow = selectedCarriers.length > 0
			? selectedCarriers
			: Object.keys( config.carriers || {} ).filter( function ( slug ) {
				return ! ( config.carriers[ slug ] && config.carriers[ slug ].unavailable );
			} );
		var i18n = config.i18n || {};

		$.each( toShow, function ( i, slug ) {
			var info = config.carriers[ slug ];
			if ( ! info || info.unavailable ) {
				return;
			}
			var fields = filterCarrierFieldsForStage( ( config.carrierFields || {} )[ slug ] || {}, 'sender', slug );
			var defaultSandbox = !! ( info.has_sandbox_credentials && ! info.has_prod_credentials );
			var html = '<div class="shipbg-carrier-config shipbg-carrier-sender-config" data-slug="' + slug + '" data-account-id="' + ( info.account_id || '' ) + '" data-sandbox-account-id="' + ( info.sandbox_account_id || '' ) + '" data-is-test="' + ( defaultSandbox ? '1' : '0' ) + '">';
			html += '<div class="shipbg-carrier-config-header">';
			html += '<strong>' + escapeHtml( info.name ) + '</strong>';
			html += '<span class="shipbg-carrier-status"></span>';
			html += '</div>';
			html += renderSenderSetupSection( slug, info, defaultSandbox, fields );
			html += renderSenderFields( slug, info, defaultSandbox );
			html += '<div class="shipbg-carrier-actions">';
			html += '<button type="button" class="button button-primary shipbg-save-sender">' + escapeHtml( i18n.saveSenderDetails || 'Save sender information' ) + '</button>';
			html += '<button type="button" class="button-link shipbg-remove-carrier">' + escapeHtml( i18n.remove || 'Remove' ) + '</button>';
			html += '<span class="shipbg-carrier-msg" aria-live="polite"></span>';
			html += '</div>';
			html += '</div>';
			$container.append( html );

			var $card = $container.find( '.shipbg-carrier-config[data-slug="' + slug + '"]' );
			populateCredentialFields( $card, info, defaultSandbox, 'sender' );
			initializeSettingWidgets( $card );
			initializeEnhancedSelects( $card );
			updateSenderCardState( $card );
		} );

		$container.off( 'click.shipbg-save-sender click.shipbg-remove change.shipbg-dynamic change.shipbg-sender input.shipbg-sender' );
		$container.on( 'click.shipbg-save-sender', '.shipbg-save-sender', function () {
			var $card = $( this ).closest( '.shipbg-carrier-config' );
			saveSenderDetails( $card );
		} );
		$container.on( 'click.shipbg-remove', '.shipbg-remove-carrier', function () {
			var $card = $( this ).closest( '.shipbg-carrier-config' );
			removeCarrier( $card );
		} );
		$container.on( 'change.shipbg-dynamic change.shipbg-sender input.shipbg-sender change.shipbg-settings input.shipbg-settings', '.shipbg-carrier-identity-fields .shipbg-credential-input, .shipbg-sender-input, .shipbg-setting-input', function () {
			if ( $( this ).data( 'shipbg-loading-options' ) ) {
				return;
			}
			var $card = $( this ).closest( '.shipbg-carrier-config' );
			var slug = $card.data( 'slug' );
			delete senderReadyCarriers[ slug ];
			$card.data( 'shipbg-sender-dirty', true );
			updateSenderCardState( $card );
		} );
		refreshNextButton();
	}

	function renderSenderSetupSection( slug, info, isTest, credentialFields ) {
		var i18n = config.i18n || {};
		var settingsFields = ( getCarrierSetupSection( slug ).sender_setup_settings || [] );
		if ( ! Object.keys( credentialFields || {} ).length && ! settingsFields.length ) {
			return '';
		}

		var senderConfig = isTest ? ( info.sandbox_sender_config || {} ) : ( info.production_sender_config || {} );
		var defaults = getCarrierDefaults( info, isTest );
		var html = '<div class="shipbg-carrier-settings-section shipbg-carrier-settings-section--sender-setup shipbg-carrier-identity-fields">';
		html += '<h4>' + escapeHtml( i18n.senderSetup || 'Sender setup' ) + '</h4>';
		html += '<p class="shipbg-field-description">' + escapeHtml( i18n.senderSetupHelp || 'Choose how this carrier collects parcels from you, and select the registered sender location or profile when required.' ) + '</p>';

		$.each( credentialFields || {}, function ( key, field ) {
			var value = senderConfig[ key ] != null ? senderConfig[ key ] : ( field[ 'default' ] != null ? field[ 'default' ] : '' );
			html += renderCredentialSetupField( key, field, value, true );
		} );

		$.each( settingsFields, function ( _, field ) {
			html += renderSettingField( field, getFieldValue( field, defaults ) );
		} );

		html += '</div>';
		return html;
	}

	function renderCredentialSetupField( key, field, value, required ) {
		var type = field.type || 'text';
		var isDynamic = 'select' === type && !! field.dynamic_source;
		var requiredMark = required ? ' *' : '';
		var settingsAttr = ( field.settings_field || field.sender_config_field ) ? ' data-settings-field="1"' : '';
		var html = '<div class="shipbg-carrier-field' + ( isDynamic ? ' shipbg-carrier-field--dynamic' : '' ) + '">';
		html += '<label>' + escapeHtml( field.label || key ) + requiredMark + '</label>';

		if ( 'select' === type ) {
			var dynAttr = isDynamic ? ' data-dynamic-source="' + escapeHtml( String( field.dynamic_source ) ) + '"' : '';
			var emptyLabelAttr = field.dynamic_empty_label ? ' data-dynamic-empty-label="' + escapeHtml( String( field.dynamic_empty_label ) ) + '"' : '';
			html += '<select class="' + getSelectClass( field, isDynamic ) + ' shipbg-credential-input regular-text" data-key="' + escapeHtml( key ) + '"' + dynAttr + emptyLabelAttr + settingsAttr + ' autocomplete="off"' + ( isDynamic ? ' disabled' : '' ) + '>';
			if ( isDynamic ) {
				var loadingLabel = field.dynamic_empty_label || config.i18n.dynamicLoading || ( field.description || 'Loading options...' );
				html += '<option value="">' + escapeHtml( String( loadingLabel ) ) + '</option>';
			} else {
				var options = field.options || {};
				var selectedValue = value != null ? String( value ) : '';
				html += '<option value="">' + escapeHtml( field.empty_label || config.i18n.dynamicEmpty || '— Select —' ) + '</option>';
				$.each( options, function ( optionValue, optionLabel ) {
					var optValue = String( optionValue );
					var selected = selectedValue === optValue ? ' selected' : '';
					html += '<option value="' + escapeHtml( optValue ) + '"' + selected + '>' + escapeHtml( String( optionLabel ) ) + '</option>';
				} );
			}
			html += '</select>';
		} else {
			html += '<input type="' + escapeHtml( type ) + '" class="shipbg-credential-input regular-text" data-key="' + escapeHtml( key ) + '"' + settingsAttr + ' value="' + escapeHtml( value || '' ) + '" autocomplete="' + getAutocompleteValue( type ) + '" />';
		}

		if ( field.description ) {
			html += '<p class="shipbg-field-description">' + escapeHtml( String( field.description ) ) + '</p>';
		}
		html += '</div>';
		return html;
	}

	function filterCarrierFieldsForStage( fields, stage, slug ) {
		var filtered = {};
		var sections = ( config.carrierFieldSections || {} )[ slug ] || {};
		var targetSection = stage === 'sender' ? 'sender_setup' : 'authentication';

		$.each( fields || {}, function ( key, field ) {
			var mappedSection = sections[ key ] || '';
			if ( mappedSection ) {
				if ( mappedSection === targetSection ) {
					filtered[ key ] = field;
				}
				return;
			}

			var explicitStage = field.wizard_stage || field.stage || '';
			if ( explicitStage ) {
				if ( explicitStage === stage ) {
					filtered[ key ] = field;
				}
				return;
			}
			var isSenderIdentity = !! field.dynamic_source;
			if ( stage === 'sender' && isSenderIdentity ) {
				filtered[ key ] = field;
			}
			if ( stage === 'auth' && ! isSenderIdentity ) {
				filtered[ key ] = field;
			}
		} );
		return filtered;
	}

	function hasUnsetRequiredDynamicFieldForInfo( slug, info, isTest ) {
		var fields = ( config.carrierFields || {} )[ slug ] || {};
		var senderConfig = isTest ? ( info.sandbox_sender_config || {} ) : ( info.production_sender_config || {} );
		var hasUnset = false;
		Object.keys( fields ).forEach( function ( key ) {
			var field = fields[ key ];
			if ( ! field || ( ! field.dynamic_source && field.wizard_stage !== 'sender' && field.stage !== 'sender' ) ) {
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

	function getCarrierSetupSection( slug ) {
		return ( config.carrierSetupSections || {} )[ slug ] || {};
	}

	function getCarrierDefaults( info, isTest ) {
		return $.extend( {}, isTest ? ( info.sandbox_defaults || {} ) : ( info.production_defaults || {} ) );
	}

	function getFieldValue( field, defaults ) {
		var key = field.storage_key || field.key || '';
		if ( key && defaults && defaults[ key ] != null ) {
			return String( defaults[ key ] );
		}
		if ( field[ 'default' ] != null && ! Array.isArray( field[ 'default' ] ) ) {
			return String( field[ 'default' ] );
		}
		return '';
	}

	function renderSettingField( field, value ) {
		var type = String( field.type || 'text' );
		var key = String( field.storage_key || field.key || '' );
		var label = field.label || key;
		var description = field.description || '';
		var appliesWhen = field.applies_when ? JSON.stringify( field.applies_when ) : '';
		var wrapperAttr = appliesWhen ? ' data-applies-when="' + escapeHtml( appliesWhen ) + '"' : '';
		var html = '<div class="shipbg-carrier-field shipbg-setting-field-wrap"' + wrapperAttr + '>';
		if ( type !== 'checkbox' && type !== 'boolean' ) {
			html += '<label>' + escapeHtml( label ) + '</label>';
		}

		if ( type === 'select' ) {
			html += '<select class="' + getSelectClass( field, false ) + ' shipbg-setting-input regular-text" data-key="' + escapeHtml( key ) + '" autocomplete="off">';
			html += '<option value="">' + escapeHtml( field.empty_label || config.i18n.dynamicEmpty || '— Select —' ) + '</option>';
			$.each( field.options || {}, function ( optionValue, optionLabel ) {
				var optValue = String( optionValue );
				var selected = String( value ) === optValue ? ' selected' : '';
				html += '<option value="' + escapeHtml( optValue ) + '"' + selected + '>' + escapeHtml( String( optionLabel ) ) + '</option>';
			} );
			html += '</select>';
		} else if ( type === 'checkbox' || type === 'boolean' ) {
			var checked = value && value !== '0' && value !== 'false' ? ' checked' : '';
			html += '<label class="shipbg-checkbox-label"><input type="checkbox" class="shipbg-setting-input" data-key="' + escapeHtml( key ) + '" value="1"' + checked + ' autocomplete="off" /> ' + escapeHtml( label ) + '</label>';
		} else if ( type === 'office_search' ) {
			html += '<select class="wc-enhanced-select shipbg-setting-input shipbg-office-search-input regular-text" data-key="' + escapeHtml( key ) + '" data-selected-office="' + escapeHtml( value ) + '" autocomplete="off">';
			if ( value ) {
				html += '<option value="' + escapeHtml( value ) + '" selected>' + escapeHtml( value ) + '</option>';
			}
			html += '</select>';
			html += '<p class="shipbg-office-search-error shipbg-field-description" style="display:none;color:#b32d2e;"></p>';
		} else if ( type === 'async_select' && key === 'cod_agreement_num' ) {
			html += '<select class="wc-enhanced-select shipbg-setting-input shipbg-econt-agreement-input regular-text" data-key="' + escapeHtml( key ) + '" data-selected-value="' + escapeHtml( value ) + '" autocomplete="off">';
			html += '<option value="">' + escapeHtml( field.empty_label || config.i18n.none || 'None' ) + '</option>';
			if ( value ) {
				html += '<option value="' + escapeHtml( value ) + '" selected>' + escapeHtml( value ) + '</option>';
			}
			html += '</select>';
		} else {
			var inputType = type === 'number' ? 'number' : ( type === 'date' ? 'date' : 'text' );
			html += '<input type="' + inputType + '" class="shipbg-setting-input regular-text" data-key="' + escapeHtml( key ) + '" value="' + escapeHtml( value ) + '" autocomplete="off" />';
		}

		if ( description && type !== 'checkbox' && type !== 'boolean' ) {
			html += '<p class="shipbg-field-description">' + escapeHtml( description ) + '</p>';
		}
		html += '</div>';
		return html;
	}

	function populateSettingFields( $card, info, isTest ) {
		var defaults = getCarrierDefaults( info, isTest );

		$card.find( '.shipbg-setting-input' ).each( function () {
			var $input = $( this );
			var key = String( $input.data( 'key' ) || '' );
			var value = key && defaults[ key ] != null ? String( defaults[ key ] ) : String( $input.data( 'selected-office' ) || $input.data( 'selected-value' ) || $input.val() || '' );

			if ( $input.is( ':checkbox' ) ) {
				$input.prop( 'checked', value && value !== '0' && value !== 'false' );
				return;
			}

			if ( value ) {
				$input.val( value );
				if ( $input.hasClass( 'shipbg-office-search-input' ) && ! $input.find( 'option[value="' + value + '"]' ).length ) {
					$input.append( $( '<option>' ).val( value ).text( value ) );
				}
			}
		} );
	}

	function renderSenderFields( slug, info, isTest ) {
		var i18n = config.i18n || {};
		var fields = {
			name: 'Name',
			company: 'Company',
			phone: 'Phone',
			email: 'Email',
			country_code: i18n.country || 'Country',
			city: 'City',
			postal_code: 'Postal Code',
			street: 'Street',
			street_number: 'Street Number',
		};
		var senderConfig = isTest ? ( info.sandbox_sender_config || {} ) : ( info.production_sender_config || {} );
		var required = {};
		getRequiredSenderFields( slug, senderConfig ).forEach( function ( key ) {
			required[ key ] = true;
		} );
		var html = '<div class="shipbg-carrier-sender"><h4>' + escapeHtml( i18n.pickupSenderAddress || 'Sender information' ) + '</h4><p class="shipbg-field-description">' + escapeHtml( i18n.senderAddressHelp || 'Enter the sender contact details ShipBG sends to this carrier. For courier pickup, the carrier uses this address as the pickup location. If you drop parcels at an office or warehouse, select that sender location in Sender setup above. These details should match the sender registered with the carrier.' ) + '</p>';
		$.each( fields, function ( key, label ) {
			html += '<div class="shipbg-carrier-field">';
			html += '<label>' + escapeHtml( label ) + ( required[ key ] ? ' *' : '' ) + '</label>';
			if ( key === 'country_code' ) {
				html += '<select class="wc-enhanced-select shipbg-sender-input shipbg-sender-country-select regular-text" data-key="' + key + '" name="' + getNoAutofillName( slug, key ) + '" autocomplete="off">';
				html += '<option value="">' + escapeHtml( i18n.selectCountry || 'Select country' ) + '</option>';
				html += renderCountryOptions( '' );
				html += '</select>';
			} else {
				html += '<input type="text" class="shipbg-sender-input regular-text" data-key="' + key + '" name="' + getNoAutofillName( slug, key ) + '" autocomplete="off" autocorrect="off" autocapitalize="off" spellcheck="false" />';
			}
			html += '</div>';
		} );
		html += '</div>';
		return html;
	}

	function hasUnsetRequiredDynamicField( $card, info, isTest ) {
		return hasUnsetRequiredDynamicFieldForInfo( $card.data( 'slug' ), info, isTest );
	}

	function populateCredentialFields( $card, info, isTest, stage ) {
		stage = stage || 'auth';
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
		var sender = isTest ? ( info.sandbox_sender || {} ) : ( info.production_sender || {} );
		var hasAccount = isTest ? !! info.has_sandbox_credentials : !! info.has_prod_credentials;
		var placeholder = hasAccount ? ( config.i18n.leaveBlankToKeep || '' ) : '';
		var isEditing = !! editingState[ slug + '-' + env ];
		var isCollapsed = hasAccount && ! isEditing;
		if ( 'sender' === stage ) {
			isCollapsed = false;
		}

		var isPending = false;
		if ( isPending ) {
			isCollapsed = false;
		}

		$card.toggleClass( 'is-collapsed', isCollapsed );
		$card.toggleClass( 'is-pending-config', isPending );
		$card.find( '.shipbg-cancel-edit' ).toggle( hasAccount );
		$card.find( '.shipbg-carrier-summary-text' ).empty().hide();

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
			if ( Array.isArray( prefill ) ) {
				prefill = prefill.join( ',' );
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

		$card.find( '.shipbg-sender-input' ).each( function () {
			var $input = $( this );
			var key = $input.data( 'key' );
			$input.val( sender && sender[ key ] != null ? sender[ key ] : '' );
		} );
		populateSettingFields( $card, info, isTest );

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
		initializeSettingWidgets( $card );

	}

	function getSenderStatus( $card ) {
		var slug = $card.data( 'slug' );
		var isTest = getCardIsTest( $card );
		var info = config.carriers[ slug ] || {};
		var hasAccount = isTest ? !! info.has_sandbox_credentials : !! info.has_prod_credentials;
		var sender = isTest ? ( info.sandbox_sender || {} ) : ( info.production_sender || {} );
		var senderConfig = isTest ? ( info.sandbox_sender_config || {} ) : ( info.production_sender_config || {} );
		var missingSender = getMissingSenderFields( sender, slug, senderConfig );
		var missingIdentity = hasUnsetRequiredDynamicFieldForInfo( slug, info, isTest );

		if ( ! hasAccount ) {
			return 'unauthenticated';
		}
		if ( $card.data( 'shipbg-sender-dirty' ) ) {
			return 'unsaved';
		}
		if ( missingSender.length ) {
			return 'needs_sender';
		}
		if ( missingIdentity ) {
			return 'needs_identity';
		}
		return 'ready';
	}

	function getSenderStatusLabel( status ) {
		var i18n = config.i18n || {};
		var labels = {
			unauthenticated: i18n.authenticated || 'Authenticated',
			needs_sender: i18n.needsSenderDetails || 'Needs sender information',
			needs_identity: i18n.needsCarrierSenderSelection || 'Needs carrier sender selection',
			unsaved: i18n.saveSenderDetails || 'Save sender information',
			ready: i18n.readyForLiveCheck || 'Ready for live check',
		};
		return labels[ status ] || status;
	}

	function updateSenderCardState( $card ) {
		var slug = $card.data( 'slug' );
		var status = getSenderStatus( $card );
		var ready = status === 'ready';
		$card.find( '.shipbg-carrier-status' )
			.text( getSenderStatusLabel( status ) )
			.toggleClass( 'is-warning', ! ready )
			.toggleClass( 'is-ready', ready )
			.show();

		if ( ready ) {
			senderReadyCarriers[ slug ] = true;
		} else {
			delete senderReadyCarriers[ slug ];
		}
		refreshNextButton();
	}

	function getSenderFormStatus( $card ) {
		var slug = $card.data( 'slug' );
		var isTest = getCardIsTest( $card );
		var info = config.carriers[ slug ] || {};
		var hasAccount = isTest ? !! info.has_sandbox_credentials : !! info.has_prod_credentials;
		var sender = collectSenderInputValues( $card );
		var senderConfig = collectSenderConfigInputValues( $card, info, isTest );
		var missingSender = getMissingSenderFields( sender, slug, senderConfig );
		var missingIdentity = hasUnsetRequiredDynamicFieldForCard( $card );

		if ( ! hasAccount ) {
			return 'unauthenticated';
		}
		if ( missingSender.length ) {
			return 'needs_sender';
		}
		if ( missingIdentity ) {
			return 'needs_identity';
		}
		return 'ready';
	}

	function collectSenderInputValues( $card ) {
		var sender = {};
		$card.find( '.shipbg-sender-input' ).each( function () {
			sender[ $( this ).data( 'key' ) ] = $( this ).val();
		} );
		return sender;
	}

	function collectSenderConfigInputValues( $card, info, isTest ) {
		var senderConfig = $.extend( {}, isTest ? ( info.sandbox_sender_config || {} ) : ( info.production_sender_config || {} ) );
		$card.find( '.shipbg-credential-input' ).each( function () {
			var key = $( this ).data( 'key' );
			var value = $( this ).val();
			if ( key && value != null && value !== '' ) {
				senderConfig[ key ] = value;
			}
		} );
		return senderConfig;
	}

	function getRequiredSenderFields( slug, senderConfig ) {
		senderConfig = senderConfig || {};
		if ( slug === 'econt' ) {
			return [ 'name', 'phone', 'country_code', 'city', 'postal_code', 'street', 'street_number' ];
		}
		if ( slug === 'speedy' ) {
			if ( senderConfig.sender_account && senderConfig.sender_account !== 'private_person' ) {
				return [ 'name', 'phone' ];
			}
			if ( senderConfig.sender_type === 'company' && senderConfig.client_id ) {
				return [ 'name', 'phone' ];
			}
			return [ 'name', 'phone', 'country_code', 'city', 'postal_code', 'street', 'street_number' ];
		}
		if ( slug === 'boxnow' ) {
			return [ 'name', 'phone', 'email' ];
		}
		if ( slug === 'pigeon' && senderConfig.pickup_type === 'address' ) {
			return [ 'name', 'phone', 'country_code', 'city', 'postal_code', 'street', 'street_number' ];
		}
		if ( slug === 'postone' ) {
			return [];
		}
		if ( slug === 'direx' ) {
			return [];
		}
		if ( slug === 'sameday' || slug === 'pigeon' ) {
			return [];
		}
		return [ 'name', 'phone', 'country_code' ];
	}

	function getMissingSenderFields( sender, slug, senderConfig ) {
		var missing = [];
		getRequiredSenderFields( slug, senderConfig ).forEach( function ( key ) {
			if ( ! sender[ key ] ) {
				missing.push( key );
			}
		} );
		return missing;
	}

	function hasUnsetRequiredDynamicFieldForCard( $card ) {
		var hasUnset = false;
		$card.find( '.shipbg-carrier-identity-fields .shipbg-credential-input' ).each( function () {
			var value = $( this ).val();
			if ( value == null || value === '' ) {
				hasUnset = true;
			}
		} );
		return hasUnset;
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
				var $selectCard = $select.closest( '.shipbg-carrier-config' );
				var slug = $selectCard.data( 'slug' );
				var key = $select.data( 'key' );
				var info = ( config.carriers || {} )[ slug ] || {};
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
					var pickupLabel = item.alias || item.name || ( 'Pickup Point ' + item.id );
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
				$select.data( 'shipbg-loading-options', true );
				$select.trigger( 'change' );
				$select.removeData( 'shipbg-loading-options' );
				// Do NOT auto-select the only option for source='contracts' — empty value ("Send as private person") must remain the explicit user choice.
			} );
			if ( $card.hasClass( 'shipbg-carrier-sender-config' ) ) {
				updateSenderCardState( $card );
			} else {
				syncLoadedDynamicFields( $card );
			}
			initializeEnhancedSelects( $card );
		} ).catch( function () {
			$selects.each( function () {
				var $select = $( this );
				var emptyLabel = $select.data( 'dynamic-empty-label' ) || config.i18n.dynamicLoadFailed || 'Failed to load options.';
				$select.empty().prop( 'disabled', false );
				$select.append( $( '<option>' ).val( '' ).text( emptyLabel ) );
			} );
			initializeEnhancedSelects( $card );
		} );
	}

	function syncLoadedDynamicFields( $card ) {
		var slug = $card.data( 'slug' );
		var info = ( config.carriers || {} )[ slug ];
		if ( ! info ) {
			return;
		}

		var isTest = getCardIsTest( $card );
		var senderConfigKey = isTest ? 'sandbox_sender_config' : 'production_sender_config';
		info[ senderConfigKey ] = info[ senderConfigKey ] || {};

		$card.find( '.shipbg-credential-input[data-dynamic-source]' ).each( function () {
			var $select = $( this );
			var key = $select.data( 'key' );
			var value = $select.val();
			if ( key && value != null && value !== '' ) {
				info[ senderConfigKey ][ key ] = value;
			}
		} );

		if ( hasUnsetRequiredDynamicFieldForInfo( slug, info, isTest ) ) {
			return;
		}

		verifiedCarriers[ slug ] = true;
		$card.removeClass( 'is-pending-config' );
		$card.find( '.shipbg-carrier-msg-summary, .shipbg-carrier-msg-pending' )
			.text( '✓ ' + ( ( config.i18n || {} ).verified || 'Verified' ) )
			.removeClass( 'is-error is-stale' )
			.addClass( 'is-success' );
		refreshNextButton();
	}

	function getCarrierFormData( $card ) {
		var credentials = {};
		var settings = {};
		// Update mode = this card already has a stored account on the selected side.
		// In update mode any empty input means "leave the stored value as-is" (matches the
		// placeholder hint); the backend never sees the key and won't re-validate it.
		// In create mode (no stored account) empty values are still sent so the backend
		// applies its required-field validation and the merchant sees the real error.
		var isTest = getCardIsTest( $card );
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
				setSettingValue( settings, key, value );
			} else {
				credentials[ key ] = value;
			}
		} );
		$card.find( '.shipbg-sender-input' ).each( function () {
			setSettingValue( settings, 'sender.' + $( this ).data( 'key' ), $( this ).val() );
		} );
		$card.find( '.shipbg-setting-input' ).each( function () {
			var $input = $( this );
			var key = $input.data( 'key' );
			if ( ! key ) {
				return;
			}

			if ( $input.is( ':checkbox' ) ) {
				setSettingValue( settings, key, $input.is( ':checked' ) ? '1' : '0' );
				return;
			}

			setSettingValue( settings, key, $input.val() );
		} );
		return { credentials: credentials, settings: settings };
	}

	function setSettingValue( settings, key, value ) {
		var parts = String( key ).split( '.' );
		if ( parts.length === 1 ) {
			settings[ key ] = value;
			return;
		}

		settings[ parts[ 0 ] ] = settings[ parts[ 0 ] ] || {};
		settings[ parts[ 0 ] ][ parts[ 1 ] ] = value;
	}

	function saveAndTestCarrier( $card ) {
		if ( $card.data( 'shipbg-saving' ) ) {
			return;
		}
		var slug = $card.data( 'slug' );
		var isTest = getCardIsTest( $card );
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
			wizard_stage: 'auth',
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
				if ( k === 'sender' ) {
					info[ isTest ? 'sandbox_sender' : 'production_sender' ] = formData.settings[ k ];
				} else {
					info[ senderConfigKey ][ k ] = formData.settings[ k ];
				}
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
		var isTest = getCardIsTest( $card );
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
		var isTest = getCardIsTest( $card );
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
		var isTest = getCardIsTest( $card );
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
			wizard_stage: 'auth',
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

	function saveSenderDetails( $card ) {
		if ( $card.data( 'shipbg-saving' ) ) {
			return;
		}

		var slug = $card.data( 'slug' );
		var status = getSenderFormStatus( $card );
		var i18n = config.i18n || {};
		var $msg = $card.find( '.shipbg-carrier-msg' );
		if ( status !== 'ready' ) {
			$msg.text( getSenderStatusLabel( status ) ).removeClass( 'is-success is-stale' ).addClass( 'is-error' );
			return;
		}

		var isTest = getCardIsTest( $card );
		var accountId = isTest ? ( $card.data( 'sandbox-account-id' ) || '' ) : ( $card.data( 'account-id' ) || '' );
		if ( ! accountId ) {
			$msg.text( i18n.allCarriersRequired || 'Authenticate this carrier before continuing.' ).removeClass( 'is-success is-stale' ).addClass( 'is-error' );
			return;
		}

		var formData = getCarrierFormData( $card );
		$msg.text( i18n.saving || 'Saving...' ).removeClass( 'is-error is-success is-stale' );
		$card.data( 'shipbg-saving', true );
		var $saveBtn = $card.find( '.shipbg-save-sender' );
		$saveBtn.prop( 'disabled', true );

		window.ShipBGRestClient.post( 'carriers', {
			carrier: slug,
			credentials: formData.credentials,
			carrier_settings: formData.settings,
			is_test: isTest,
			account_id: accountId,
			wizard_stage: 'sender',
		} ).then( function () {
			var info = config.carriers[ slug ];
			var senderConfigKey = isTest ? 'sandbox_sender_config' : 'production_sender_config';
			info[ senderConfigKey ] = info[ senderConfigKey ] || {};
			Object.keys( formData.credentials || {} ).forEach( function ( k ) {
				info[ senderConfigKey ][ k ] = formData.credentials[ k ];
			} );
			Object.keys( formData.settings || {} ).forEach( function ( k ) {
				if ( k === 'sender' ) {
					info[ isTest ? 'sandbox_sender' : 'production_sender' ] = formData.settings[ k ];
				} else {
					info[ senderConfigKey ][ k ] = formData.settings[ k ];
				}
				} );
				senderReadyCarriers[ slug ] = true;
				$card.removeData( 'shipbg-sender-dirty' );
				$msg.text( '✓ ' + ( i18n.readyForLiveCheck || 'Ready for live check' ) ).removeClass( 'is-error is-stale' ).addClass( 'is-success' );
				updateSenderCardState( $card );
				refreshNextButton();
		} ).catch( function ( res ) {
			var headline = ( res && res.message ) || ( i18n.verifyFailed || 'Save failed' );
			delete senderReadyCarriers[ slug ];
			$msg.text( headline ).removeClass( 'is-success is-stale' ).addClass( 'is-error' );
			refreshNextButton();
		} ).then( function () {
			$card.removeData( 'shipbg-saving' );
			$saveBtn.prop( 'disabled', false );
		}, function () {
			$card.removeData( 'shipbg-saving' );
			$saveBtn.prop( 'disabled', false );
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

	function getCardIsTest( $card ) {
		var $checkbox = $card.find( '.shipbg-sandbox-check' );
		if ( $checkbox.length ) {
			return $checkbox.is( ':checked' );
		}

		return String( $card.attr( 'data-is-test' ) || '' ) === '1';
	}

	function getCardAccountId( $card ) {
		if ( getCardIsTest( $card ) ) {
			return $card.data( 'sandbox-account-id' ) || '';
		}

		return $card.data( 'account-id' ) || '';
	}

	function initializeSettingWidgets( $card ) {
		applySettingVisibility( $card );

		$card.off( 'change.shipbg-setting-visibility' ).on( 'change.shipbg-setting-visibility', '.shipbg-setting-input', function () {
			applySettingVisibility( $card );
		} );

		initOfficeSearchFields( $card );
		initEcontAgreementFields( $card );
		initializeEnhancedSelects( $card );
	}

	function applySettingVisibility( $card ) {
		$card.find( '.shipbg-setting-field-wrap' ).each( function () {
			var $wrap = $( this );
			var rules = getSettingVisibilityRules( $card, $wrap );
			if ( ! Object.keys( rules ).length ) {
				return;
			}

			var visible = true;
			$.each( rules, function ( dep, expected ) {
				var $dep = $card.find( '.shipbg-setting-input[data-key="' + dep + '"]' );
				if ( ! $dep.length || String( $dep.val() || '' ) !== String( expected ) ) {
					visible = false;
					return false;
				}
			} );

			$wrap.toggle( visible );
			if ( ! visible ) {
				$wrap.find( '.shipbg-setting-input' ).each( function () {
					if ( $( this ).is( ':checkbox' ) ) {
						$( this ).prop( 'checked', false );
					} else {
						$( this ).val( '' ).trigger( 'change.select2' );
					}
				} );
			}
		} );
	}

	function getSettingVisibilityRules( $card, $wrap ) {
		var raw = $wrap.attr( 'data-applies-when' ) || '';
		var rules = {};

		try {
			rules = raw ? JSON.parse( raw ) : {};
		} catch ( e ) {
			rules = {};
		}

		if ( Object.keys( rules ).length ) {
			return rules;
		}

		var slug = String( $card.data( 'slug' ) || '' );
		var key = String( $wrap.find( '.shipbg-setting-input' ).first().data( 'key' ) || '' );
		if ( ( slug === 'speedy' && key === 'sender_office_id' ) || ( slug === 'econt' && key === 'sender_office_code' ) ) {
			return { send_from: 'office' };
		}

		return {};
	}

	function selectEnhance( $element, options ) {
		if ( $element.data( 'select2' ) || $element.data( 'selectWoo' ) ) {
			return true;
		}

		if ( $.isFunction( $element.selectWoo ) ) {
			$element.selectWoo( options );
			return true;
		}

		if ( $.isFunction( $element.select2 ) ) {
			$element.select2( options );
			return true;
		}

		return false;
	}

	function unifiedItems( response ) {
		if ( ! response || ! response.success || ! response.data ) {
			return [];
		}

		return Array.isArray( response.data.items ) ? response.data.items : [];
	}

	function unifiedToOffice( item ) {
		var fullAddress = ( item.city ? item.city + ', ' : '' ) + ( item.address || '' );
		return {
			id: String( item.code || item.carrier_point_id || item.id || '' ),
			name: String( item.name || '' ),
			address: fullAddress.trim().replace( /^,\s*/, '' ),
		};
	}

	function officeLabel( office ) {
		return office.name + ( office.address ? ' — ' + office.address : '' ) + ' (' + office.id + ')';
	}

	function initOfficeSearchFields( $card ) {
		var accountId = getCardAccountId( $card );
		var slug = String( $card.data( 'slug' ) || '' );

		$card.find( '.shipbg-office-search-input' ).each( function () {
			var $select = $( this );
			var $error = $select.siblings( '.shipbg-office-search-error' );
			var stored = String( $select.data( 'selected-office' ) || $select.val() || '' );

			if ( $select.data( 'shipbg-office-initialized' ) || ! accountId || ! slug ) {
				return;
			}
			$select.data( 'shipbg-office-initialized', true );

			if ( ! selectEnhance( $select, {
				placeholder: config.i18n.searchOffice || 'Search for an office...',
				allowClear: true,
				minimumInputLength: 2,
				width: '100%',
				dropdownParent: $card,
				ajax: {
					url: restBase + 'pickup-points',
					type: 'GET',
					dataType: 'json',
					delay: 300,
					data: function ( params ) {
						return {
							_wpnonce: restNonce,
							carrier: slug,
							account_id: accountId,
							type: 'office',
							query: params.term || '',
						};
					},
					processResults: function ( response ) {
						return {
							results: $.map( unifiedItems( response ), function ( item ) {
								var office = unifiedToOffice( item );
								return { id: office.id, text: officeLabel( office ) };
							} ),
						};
					},
					cache: true,
				},
			} ) ) {
				return;
			}

			if ( ! stored ) {
				return;
			}

			window.ShipBGRestClient.get( 'pickup-points', {
				carrier: slug,
				account_id: accountId,
				type: 'office',
				carrier_point_id: stored,
			} ).then( function ( response ) {
				var items = unifiedItems( response );
				if ( ! items.length ) {
					return;
				}

				var office = unifiedToOffice( items[ 0 ] );
				$select.append( new window.Option( officeLabel( office ), office.id, true, true ) ).trigger( 'change' );
			} ).catch( function () {
				$error.text( config.i18n.failedLoadOffice || 'Failed to load office.' ).show();
			} );
		} );
	}

	function initEcontAgreementFields( $card ) {
		var accountId = getCardAccountId( $card );
		if ( String( $card.data( 'slug' ) || '' ) !== 'econt' || ! accountId ) {
			return;
		}

		$card.find( '.shipbg-econt-agreement-input' ).each( function () {
			var $select = $( this );
			var saved = String( $select.data( 'selected-value' ) || $select.val() || '' );

			if ( $select.data( 'shipbg-agreement-initialized' ) ) {
				return;
			}
			$select.data( 'shipbg-agreement-initialized', true );

			window.ShipBGRestClient.get( 'carriers/lookup/econt-agreements', { account_id: accountId } ).then( function ( response ) {
				$select.empty();
				$select.append( $( '<option>' ).val( '' ).text( config.i18n.none || 'None' ) );

				if ( response.success && response.data.agreements && response.data.agreements.length ) {
					$.each( response.data.agreements, function ( _, agreement ) {
						var parts = [ agreement.num ];
						if ( agreement.name ) {
							parts.push( agreement.name );
						}
						if ( agreement.method ) {
							parts.push( agreement.method );
						}
						$select.append( $( '<option>' ).val( agreement.num ).text( parts.join( ' — ' ) ) );
					} );
				}

				if ( saved ) {
					$select.val( saved );
				}
				$select.trigger( 'change' );
			} );
		} );
	}

	function renderStep5() {
		setStepLoading( true );
		$( '#shipbg-step-5 .shipbg-support-box' ).remove();
		renderCheckoutExposureSummary();

		var ratePromise = runRateVerification();
		$( '#shipbg-rate-verification-rerun' ).off( 'click' ).on( 'click', function () {
			runRateVerification();
		} );

		var $list = $( '#shipbg-preflight-list' );
		var preflightFailed = false;

		// Fetch the preflight checks and render them. Every visible state —
		// icon, label, fix button — comes straight from the backend response,
		// so a green checkmark always reflects the real configuration. Pass
		// autoFix=true to auto-apply the fixable checks on first load.
		function loadPreflight( autoFix ) {
			$list.html( '<p class="shipbg-preflight-loading"><span class="shipbg-spinner" aria-hidden="true"></span> ' + escapeHtml( config.i18n.checking || 'Checking...' ) + '</p>' );

			return window.ShipBGRestClient.get( 'wizard/preflight' ).then( function ( res ) {
				preflightFailed = false;
				if ( res.success && res.data ) {
					var html = '';

					$.each( res.data, function ( id, check ) {
						if ( ! check.ok && ! check.fixable ) {
							preflightFailed = true;
						}
						var icon = check.ok ? '&#10004;' : ( check.fixable ? '&#128295;' : '&#9888;' );
						var fixAttr = check.fixAction ? ' data-fix-action="' + check.fixAction + '"' : '';
						var fixLabel = escapeHtml( check.fixLabel || 'Fix' );
						html += '<div class="shipbg-preflight-item' + ( check.ok ? ' is-ok' : '' ) + ( check.fixable ? ' is-fixable' : '' ) + '" data-check="' + id + '"' + fixAttr + '>';
						html += '<span class="shipbg-preflight-icon">' + icon + '</span>';
						html += '<span class="shipbg-preflight-label">' + escapeHtml( check.label ) + '</span>';
						if ( ! check.ok && check.fixable ) {
							html += ' <button type="button" class="button button-small shipbg-fix-btn" data-fix-label="' + fixLabel + '">' + fixLabel + '</button>';
						}
						html += '</div>';
					} );

					$list.html( html );

					if ( autoFix ) {
						$list.find( '.shipbg-fix-btn' ).trigger( 'click' );
					}
				} else {
					preflightFailed = true;
					$list.html( '<p class="shipbg-preflight-error">' + escapeHtml( config.i18n.preflightError || 'Preflight checks failed.' ) + '</p>' );
				}
			} ).catch( function () {
				preflightFailed = true;
				$list.html( '<p class="shipbg-preflight-error">' + escapeHtml( config.i18n.preflightError || 'Preflight checks failed.' ) + '</p>' );
			} );
		}

		// Delegated handler bound once per render. On a successful fix we
		// re-fetch the whole checklist instead of toggling the row client-side,
		// so the label can never disagree with the icon (the "green ✓ but still
		// says missing" bug).
		$list.off( 'click.shipbgfix' ).on( 'click.shipbgfix', '.shipbg-fix-btn', function () {
			var fixAction = $( this ).closest( '.shipbg-preflight-item' ).data( 'fix-action' );
			var $btn = $( this );
			var endpoint = null;
			if ( 'fix_phone' === fixAction ) {
				endpoint = 'wizard/fix-phone';
			} else if ( 'setup_zones' === fixAction ) {
				endpoint = 'wizard/zone';
			} else if ( 'set_default_location' === fixAction ) {
				endpoint = 'wizard/default-location';
			}
			if ( ! endpoint ) {
				return;
			}
			$btn.prop( 'disabled', true ).text( config.i18n.fixing || 'Fixing...' );
			window.ShipBGRestClient.post( endpoint ).then( function () {
				loadPreflight( false );
			} ).catch( function () {
				$btn.prop( 'disabled', false ).text( $btn.data( 'fix-label' ) || 'Fix' );
			} );
		} );

		var preflightPromise = loadPreflight( true );

		Promise.all( [ Promise.resolve( ratePromise ), Promise.resolve( preflightPromise ) ] ).finally( function () {
			setStepLoading( false );
			var rateFailed = $( '#shipbg-rate-verification' ).hasClass( 'has-failure' );
			$( '#shipbg-step-5 .shipbg-support-box' ).remove();
			if ( preflightFailed || rateFailed ) {
				$( '#shipbg-rate-verification' ).after( renderSupportBox() );
			}
		} );
	}

	function renderCheckoutExposureSummary() {
		var $summary = $( '#shipbg-checkout-exposure-summary' );
		if ( ! $summary.length ) {
			return;
		}

		var i18n = config.i18n || {};
		var selected = selectedCarriers.filter( function ( slug ) {
			return config.carriers[ slug ] && ! config.carriers[ slug ].unavailable;
		} );

		if ( ! selected.length ) {
			$summary
				.html(
					'<h3>' + escapeHtml( i18n.checkoutExposureSummary || 'Checkout exposure' ) + '</h3>'
					+ '<p>' + escapeHtml( i18n.checkoutExposureNone || 'No carriers selected for this setup yet.' ) + '</p>'
				)
				.show();
			return;
		}

		var selectedNames = selected.map( carrierDisplayName );
		var configuredButNotSelected = Object.keys( config.carriers || {} ).filter( function ( slug ) {
			var info = config.carriers[ slug ] || {};
			return ! info.unavailable
				&& selected.indexOf( slug ) === -1
				&& !! ( info.has_credentials || info.has_prod_credentials || info.has_sandbox_credentials );
		} ).map( carrierDisplayName );

		var html = '<h3>' + escapeHtml( i18n.checkoutExposureSummary || 'Checkout exposure' ) + '</h3>';
		html += '<p>' + escapeHtml( i18n.checkoutExposureSummaryHelp || 'The carriers selected here are used for this setup run. Every active connected carrier account participates in ShipBG checkout. Pricing Rules and Carrier Routing can be adjusted after setup.' ) + '</p>';
		html += '<div class="shipbg-checkout-exposure-summary-list">';
		html += '<div class="shipbg-checkout-exposure-summary-row"><strong>' + escapeHtml( i18n.checkoutExposureSelected || 'Selected for this setup' ) + '</strong><span>' + escapeHtml( selectedNames.join( ', ' ) ) + '</span></div>';
		if ( configuredButNotSelected.length ) {
			html += '<div class="shipbg-checkout-exposure-summary-row"><strong>' + escapeHtml( i18n.checkoutExposureConfigured || 'Configured outside this setup' ) + '</strong><span>' + escapeHtml( configuredButNotSelected.join( ', ' ) ) + '</span></div>';
		}
		html += '</div>';

		$summary.html( html ).show();
	}

	function carrierDisplayName( slug ) {
		var info = config.carriers[ slug ] || {};
		return info.name || slug;
	}

	function runRateVerification( options ) {
		options = options || {};
		var $wrap = $( '#shipbg-rate-verification' );
		var $list = $( '#shipbg-rate-verification-list' );
		var $empty = $( '#shipbg-rate-verification-empty' );
		var $debug = $( '#shipbg-rate-verification-debug' );
		var payload = buildRateVerificationPayload( options );
		var requestedScenarioIds = payload.scenario_ids || [];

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

		var ratePromise = window.ShipBGRestClient.post( 'wizard/verify-rates', payload ).then( function ( res ) {
			if ( ! res.success ) {
				$wrap.addClass( 'has-failure' );
				$list.html( '<p class="shipbg-rate-verification-error">' + escapeHtml( res.message || 'Rate verification failed.' ) + '</p>' );
				$debugWrap.show();
				return;
			}

			var data = res.data || {};
			var scenarios = data.scenarios || [];
			if ( requestedScenarioIds.length && rateScenarioState.length ) {
				scenarios = mergeRateScenarioState( rateScenarioState, scenarios );
			}
			rateScenarioState = scenarios;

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
				html += '<div class="shipbg-rate-scenario" data-scenario-id="' + escapeHtml( String( scenario.id || '' ) ) + '">';
				html += renderRateScenarioHeader( scenario );
				html += renderRateScenarioAddressSummary( scenario );
				html += renderRateScenarioAddressForm( scenario );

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

					html += renderRateGroups( row );

					if ( ! row.ok ) {
						html += '<div class="shipbg-rate-row-error">' + escapeHtml( config.i18n.noRatesForCarrier || 'No rates returned for this carrier.' ) + '</div>';
					}

					html += '</div>';
				} );

				html += '</div>';
			} );

			$list.html( html );
			bindRateScenarioActions();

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

	function buildRateVerificationPayload( options ) {
		var scenarioIds = $.map( options.scenarioIds || [], function ( id ) {
			return String( id || '' );
		} ).filter( Boolean );
		var payload = {};
		var overrides = collectRateScenarioOverrides( scenarioIds );

		if ( overrides.length ) {
			payload.scenarios = overrides;
		}
		if ( scenarioIds.length ) {
			payload.scenario_ids = scenarioIds;
		}

		return payload;
	}

	function collectRateScenarioOverrides( scenarioIds ) {
		var only = {};
		$.each( scenarioIds || [], function ( _, id ) {
			only[ id ] = true;
		} );

		var overrides = [];
		$( '.shipbg-rate-address-form' ).each( function () {
			var $form = $( this );
			var scenarioId = String( $form.data( 'scenario-id' ) || '' );
			var defaults = rateScenarioDefaults[ scenarioId ] || {};
			var recipient = {};
			var changed = false;

			if ( ! scenarioId || ( scenarioIds.length && ! only[ scenarioId ] ) ) {
				return;
			}

			$form.find( '.shipbg-rate-address-input' ).each( function () {
				var $input = $( this );
				var field = String( $input.data( 'field' ) || '' );
				var value = String( $input.val() || '' ).trim();

				if ( ! field ) {
					return;
				}

				if ( 'country' === field || 'country_code' === field ) {
					value = value.toUpperCase().slice( 0, 2 );
					$input.val( value );
				}

				recipient[ field ] = value;
				if ( String( defaults[ field ] || '' ) !== value ) {
					changed = true;
				}
			} );

			if ( changed ) {
				overrides.push( {
					id: scenarioId,
					recipient: recipient,
				} );
			}
		} );

		return overrides;
	}

	function mergeRateScenarioState( current, updates ) {
		var byId = {};
		$.each( updates || [], function ( _, scenario ) {
			if ( scenario && scenario.id ) {
				byId[ scenario.id ] = scenario;
			}
		} );

		return $.map( current || [], function ( scenario ) {
			return byId[ scenario.id ] || scenario;
		} );
	}

	function bindRateScenarioActions() {
		$( '#shipbg-rate-verification-list' )
			.off( 'click.shipbgRates' )
			.on( 'click.shipbgRates', '.shipbg-rate-scenario-edit', function () {
				toggleRateScenarioEditing( String( $( this ).data( 'scenario-id' ) || '' ), true );
			} )
			.on( 'click.shipbgRates', '.shipbg-rate-scenario-cancel', function () {
				var scenarioId = String( $( this ).data( 'scenario-id' ) || '' );
				fillRateScenarioForm( scenarioId, rateScenarioCurrent[ scenarioId ] || {} );
				toggleRateScenarioEditing( scenarioId, false );
			} )
			.on( 'click.shipbgRates', '.shipbg-rate-scenario-apply', function () {
				var scenarioId = String( $( this ).data( 'scenario-id' ) || '' );
				if ( scenarioId ) {
					runRateVerification( { scenarioIds: [ scenarioId ] } );
				}
			} )
			.on( 'click.shipbgRates', '.shipbg-rate-scenario-reset', function () {
				fillRateScenarioForm( String( $( this ).data( 'scenario-id' ) || '' ), rateScenarioDefaults[ String( $( this ).data( 'scenario-id' ) || '' ) ] || {} );
			} );
	}

	function toggleRateScenarioEditing( scenarioId, editing ) {
		if ( ! scenarioId ) {
			return;
		}

		$( '.shipbg-rate-scenario[data-scenario-id="' + scenarioId + '"]' ).toggleClass( 'is-editing', !! editing );
		if ( editing ) {
			initializeRateCountrySelects( $( '.shipbg-rate-scenario[data-scenario-id="' + scenarioId + '"]' ) );
		}
	}

	function fillRateScenarioForm( scenarioId, recipient ) {
		var $form = $( '.shipbg-rate-address-form[data-scenario-id="' + scenarioId + '"]' );
		var formRecipient = normalizeRateScenarioFormRecipient( recipient );
		$form.find( '.shipbg-rate-address-input' ).each( function () {
			var $input = $( this );
			var field = String( $input.data( 'field' ) || '' );
			$input.val( formRecipient[ field ] || '' ).trigger( 'change' );
		} );
	}

	function renderRateScenarioHeader( scenario ) {
		var id = String( scenario.id || '' );
		var html = '<div class="shipbg-rate-scenario-head">';
		html += '<h4 class="shipbg-rate-scenario-title">' + escapeHtml( scenario.name || '' ) + '</h4>';
		html += '<div class="shipbg-rate-scenario-actions">';
		html += '<button type="button" class="button-link shipbg-rate-scenario-edit" data-scenario-id="' + escapeHtml( id ) + '">'
			+ escapeHtml( config.i18n.editAddress || 'Edit address' )
			+ '</button>';
		html += '</div>';
		html += '</div>';
		return html;
	}

	function renderRateScenarioAddressSummary( scenario ) {
		var recipient = scenario.recipient || {};
		return '<div class="shipbg-rate-address-summary">'
			+ '<span class="dashicons dashicons-location" aria-hidden="true"></span>'
			+ '<span>' + escapeHtml( formatRateScenarioAddress( recipient ) ) + '</span>'
			+ '</div>';
	}

	function normalizeRateScenarioFormRecipient( recipient ) {
		recipient = recipient || {};

		var streetParts = [ recipient.street || '', recipient.street_number || '' ];
		var address1 = recipient.address_1 != null
			? String( recipient.address_1 )
			: streetParts.join( ' ' ).trim();

		return {
			country: String( recipient.country || recipient.country_code || '' ).toUpperCase(),
			address_1: address1,
			address_2: recipient.address_2 != null ? String( recipient.address_2 ) : String( recipient.address_line || '' ),
			city: String( recipient.city || '' ),
			state: recipient.state != null ? String( recipient.state ) : String( recipient.region || '' ),
			postcode: recipient.postcode != null ? String( recipient.postcode ) : String( recipient.postal_code || '' ),
			phone: String( recipient.phone || '' ),
		};
	}

	function renderRateScenarioAddressForm( scenario ) {
		var id = String( scenario.id || '' );
		var recipient = scenario.recipient || {};
		var formRecipient = normalizeRateScenarioFormRecipient( recipient );
		rateScenarioDefaults[ id ] = normalizeRateScenarioFormRecipient( scenario.default_recipient || recipient );
		rateScenarioCurrent[ id ] = recipient;

		var fields = [
			{ key: 'country', label: config.i18n.country || 'Country', type: 'country', wide: true },
			{ key: 'address_1', label: config.i18n.addressLine1 || 'Street address', wide: true },
			{ key: 'address_2', label: config.i18n.addressLine2 || 'Apartment, suite, etc. (optional)', wide: true },
			{ key: 'city', label: config.i18n.city || 'City' },
			{ key: 'state', label: config.i18n.state || 'State/County' },
			{ key: 'postcode', label: config.i18n.postcode || config.i18n.postalCode || 'Postcode / ZIP' },
			{ key: 'phone', label: config.i18n.phone || 'Phone' },
		];

		var html = '<div class="shipbg-rate-address-form" data-scenario-id="' + escapeHtml( id ) + '">';
		$.each( fields, function ( _, field ) {
			var value = formRecipient[ field.key ] == null ? '' : String( formRecipient[ field.key ] );
			html += '<label class="shipbg-rate-address-field' + ( field.short ? ' is-short' : '' ) + ( field.wide ? ' is-wide' : '' ) + '">';
			html += '<span>' + escapeHtml( field.label ) + '</span>';
			if ( 'country' === field.type ) {
				html += '<select class="wc-enhanced-select shipbg-rate-address-input shipbg-rate-country-select" data-field="' + escapeHtml( field.key ) + '" autocomplete="off">';
				html += renderCountryOptions( value );
				html += '</select>';
			} else {
				html += '<input type="text" class="regular-text shipbg-rate-address-input" data-field="' + escapeHtml( field.key ) + '" value="' + escapeHtml( value ) + '" autocomplete="off">';
			}
			html += '</label>';
		} );
		html += '<div class="shipbg-rate-address-actions">';
		html += '<button type="button" class="button button-primary shipbg-rate-scenario-apply" data-scenario-id="' + escapeHtml( id ) + '">'
			+ escapeHtml( config.i18n.applyAndTestAddress || 'Apply & test address' )
			+ '</button>';
		html += '<button type="button" class="button button-secondary shipbg-rate-scenario-reset" data-scenario-id="' + escapeHtml( id ) + '">'
			+ escapeHtml( config.i18n.resetAddress || 'Reset' )
			+ '</button>';
		html += '<button type="button" class="button-link shipbg-rate-scenario-cancel" data-scenario-id="' + escapeHtml( id ) + '">'
			+ escapeHtml( config.i18n.cancelEdit || 'Cancel edit' )
			+ '</button>';
		html += '</div>';
		html += '</div>';

		return html;
	}

	function formatRateScenarioAddress( recipient ) {
		var address = normalizeRateScenarioFormRecipient( recipient );
		var country = getCountryLabel( address.country || '' );
		var city = [ address.city || '', address.state || '', country ].filter( Boolean ).join( ', ' );
		var parts = [ city, address.address_1 || '', address.address_2 || '', address.postcode || '' ].filter( Boolean );

		return parts.join( ' · ' );
	}

	function getCountryLabel( countryCode ) {
		var countries = config.countries || {};
		var code = String( countryCode || '' ).toUpperCase();
		return countries[ code ] || code;
	}

	function renderCountryOptions( selected ) {
		var countries = config.countries || {};
		var selectedCode = String( selected || '' ).toUpperCase();
		var html = '';

		$.each( countries, function ( code, label ) {
			code = String( code || '' ).toUpperCase();
			html += '<option value="' + escapeHtml( code ) + '"' + ( code === selectedCode ? ' selected' : '' ) + '>'
				+ escapeHtml( String( label || code ) )
				+ '</option>';
		} );

		if ( selectedCode && ! countries[ selectedCode ] ) {
			html = '<option value="' + escapeHtml( selectedCode ) + '" selected>' + escapeHtml( selectedCode ) + '</option>' + html;
		}

		return html;
	}

	function initializeRateCountrySelects( $scope ) {
		$scope.find( '.shipbg-rate-country-select' ).each( function () {
			var $select = $( this );
			var $form = $select.closest( '.shipbg-rate-address-form' );
			var options = {
				width: '100%',
				dropdownParent: $form.length ? $form : $( document.body ),
			};

			if ( $select.data( 'select2' ) || $select.data( 'selectWoo' ) ) {
				return;
			}

			if ( $.isFunction( $select.selectWoo ) ) {
				$select.selectWoo( options );
				return;
			}

			if ( $.isFunction( $select.select2 ) ) {
				$select.select2( options );
			}
		} );
	}

	function initializeEnhancedSelects( $scope ) {
		$scope.find( '.wc-enhanced-select' ).each( function () {
			var $select = $( this );
			var $card = $select.closest( '.shipbg-carrier-config' );
			var options = {
				width: '100%',
				dropdownParent: $card.length ? $card : $( document.body ),
			};

			if ( $select.data( 'select2' ) || $select.data( 'selectWoo' ) ) {
				return;
			}

			if ( $.isFunction( $select.selectWoo ) ) {
				$select.selectWoo( options );
				return;
			}

			if ( $.isFunction( $select.select2 ) ) {
				$select.select2( options );
			}
		} );
	}

	function renderRateGroups( row ) {
		var groups = row.delivery_groups || null;
		var labels = getRateGroupLabels();
		var order = [ 'address', 'office', 'locker', 'postbox', 'pickup' ];
		var html = '';

		if ( groups ) {
			$.each( order, function ( _, key ) {
				html += renderRateGroup( labels[ key ] || key, groups[ key ] || [] );
			} );
			return html;
		}

		html += renderRateGroup( config.i18n.toAddress || 'To address', row.home_rates );
		html += renderRateGroup( config.i18n.toPickupPoint || 'To pickup point', row.pickup_rates );
		return html;
	}

	function getRateGroupLabels() {
		return {
			address: config.i18n.rateGroupAddress || config.i18n.toAddress || 'To address',
			office: config.i18n.rateGroupOffice || 'To office',
			locker: config.i18n.rateGroupLocker || 'To locker',
			postbox: config.i18n.rateGroupPostbox || 'To postbox',
			pickup: config.i18n.toPickupPoint || 'To pickup point',
		};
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
			var key = [
				rate.delivery_type || '',
				rate.pickup_point_id || rate.carrier_point_id || rate.location_id || '',
				rate.service_id || '',
				rate.service_code || rate.service_name || '',
				priceCents != null ? priceCents : rate.price_formatted,
			].join( '|' );
			if ( unique[ key ] ) { return; }
			unique[ key ] = true;
			var name = rate.service_name || rate.service_code || '—';
			var location = rate.location_name || rate.pickup_point_name || rate.office_name || rate.locker_name || '';
			if ( location ) {
				name += ' — ' + location;
			}
			var amount = rate.price_formatted != null && rate.price_formatted !== ''
				? rate.price_formatted
				: ( priceCents != null ? window.ShipBGMoney.format( priceCents ) : '—' );
			html += ' <span class="shipbg-rate-pill">' + escapeHtml( name ) + ': <strong>' + escapeHtml( String( amount ) ) + ' ' + escapeHtml( currency ) + '</strong></span>';
		} );
		html += '</div>';
		return html;
	}

	function renderStep6() {
		$( '#shipbg-wizard-next' ).hide();
		$( '.shipbg-wizard-finish-target' ).off( 'click' ).on( 'click', function () {
			var targetUrl = $( this ).data( 'target-url' ) || '';
			$( '.shipbg-wizard-finish-target' ).prop( 'disabled', true );
			window.ShipBGRestClient.post( 'wizard/finish' ).then( function ( res ) {
				if ( res.success && res.data && res.data.redirect ) {
					window.location = targetUrl || res.data.redirect;
				}
			} ).catch( function () {
				$( '.shipbg-wizard-finish-target' ).prop( 'disabled', false );
			} );
		} );
	}

	function escapeHtml( text ) {
		if ( ! text ) {
			return '';
		}
		text = String( text );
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
