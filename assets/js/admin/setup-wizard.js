( function ( $ ) {
	'use strict';

	var config = window.shipbgWizard || {};
	var settings = window.shipbgSettings || {};

	var currentStep = 1;
	var selectedCarriers = config.selectedCarriers || [];
	var testedCarriers = {};
	var savedCarriers = {};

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
		$( '.shipbg-step-item' ).removeClass( 'is-active' );
		$( '.shipbg-step-item[data-step="' + step + '"]' ).addClass( 'is-active' );
		currentStep = step;
		updateNav();
		saveStep( step );
		renderStep( step );
	}

	function updateNav() {
		$( '#shipbg-wizard-back' ).toggle( currentStep > 1 );
		$( '#shipbg-wizard-next' ).toggle( currentStep < 6 );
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
			selectedCarriers = [];
			$( '.shipbg-carrier-check:checked' ).each( function () {
				selectedCarriers.push( $( this ).val() );
			} );
			if ( selectedCarriers.length === 0 ) {
				$( '#shipbg-carrier-selection-error' ).show();
				return false;
			}
			$( '#shipbg-carrier-selection-error' ).hide();
		}
		if ( step === 4 ) {
			var toCheck = selectedCarriers.length > 0 ? selectedCarriers : Object.keys( config.carriers || {} );
			var hasOne = false;
			for ( var i = 0; i < toCheck.length; i++ ) {
				var slug = toCheck[ i ];
				var info = ( config.carriers || {} )[ slug ];
				if ( ( info && info.configured ) || testedCarriers[ slug ] || savedCarriers[ slug ] ) {
					hasOne = true;
					break;
				}
			}
			if ( ! hasOne ) {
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
			case 1:
				renderStep1();
				break;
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

	function renderStep1() {
		if ( config.isConnected ) {
			$( '#shipbg-connect-status .shipbg-status-dot' ).removeClass( 'is-disconnected' ).addClass( 'is-connected' );
			$( '#shipbg-connect-status .shipbg-status-text' ).text( settings.i18n.connected || 'Connected' );
			$( '#shipbg-connect' ).prop( 'disabled', true ).text( settings.i18n.connected || 'Connected' );
		} else {
			$( '#shipbg-connect-status .shipbg-status-dot' ).removeClass( 'is-connected' ).addClass( 'is-disconnected' );
			$( '#shipbg-connect-status .shipbg-status-text' ).text( settings.i18n.disconnected || 'Not connected' );
			$( '#shipbg-connect' ).prop( 'disabled', false ).text( 'Connect to ShipBG' );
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
			var selectedClass = info.configured ? ' is-selected' : '';
			var checked = info.configured ? ' checked' : '';
			var logoUrl = imagesUrl + slug + '.png';
			var html =
				'<label class="shipbg-carrier-card' + selectedClass + '" data-slug="' + slug + '">' +
				'<input type="checkbox" class="shipbg-carrier-check" value="' + slug + '"' + checked + ' />' +
				'<img class="shipbg-carrier-logo" src="' + escapeHtml( logoUrl ) + '" alt="" />' +
				'<span class="shipbg-carrier-name">' + escapeHtml( info.name ) + '</span>' +
				'</label>';
			$grid.append( html );
		} );

		$grid.on( 'change', '.shipbg-carrier-check', function () {
			$( this ).closest( '.shipbg-carrier-card' ).toggleClass( 'is-selected', $( this ).is( ':checked' ) );
		} );
	}

	function saveCarriersSelection() {
		window.ShipBGRestClient.post( 'wizard/carriers', { carriers: selectedCarriers } );
	}

	function renderStep4() {
		var $container = $( '#shipbg-carrier-configs' );
		$container.empty();

		var toShow = selectedCarriers.length > 0 ? selectedCarriers : Object.keys( config.carriers || {} );

		$.each( toShow, function ( i, slug ) {
			var info = config.carriers[ slug ];
			var fields = ( config.carrierFields || {} )[ slug ] || {};
			var defaultSandbox = !! ( info.has_sandbox_credentials && ! info.has_prod_credentials );
			var html = '<div class="shipbg-carrier-config" data-slug="' + slug + '" data-account-id="' + ( info.account_id || '' ) + '" data-sandbox-account-id="' + ( info.sandbox_account_id || '' ) + '">';
			html += '<div class="shipbg-carrier-config-header">';
			html += '<strong>' + escapeHtml( info.name ) + '</strong>';
			html += '<span class="shipbg-carrier-status" style="display:none;"></span>';
			html += '</div>';
			html += '<p class="shipbg-carrier-help">' + escapeHtml( info.help ) + '</p>';
			html += '<div class="shipbg-carrier-fields">';

			$.each( fields, function ( key, field ) {
				var type = field.type || 'text';
				html += '<div class="shipbg-carrier-field">';
				html += '<label>' + escapeHtml( field.label ) + '</label>';
				if ( 'select' === type ) {
					var isDynamic = !! field.dynamic_source;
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
			html += '<div class="shipbg-carrier-actions">';
			html += '<button type="button" class="button shipbg-save-carrier">' + escapeHtml( config.i18n.save ) + '</button>';
			html += '<span class="shipbg-carrier-msg"></span>';
			html += '</div>';
			html += '</div>';
			$container.append( html );

			populateCredentialFields( $container.find( '.shipbg-carrier-config[data-slug="' + slug + '"]' ), info, defaultSandbox );
		} );

		$container.on( 'click', '.shipbg-save-carrier', function () {
			var $card = $( this ).closest( '.shipbg-carrier-config' );
			saveCarrier( $card );
		} );
		$container.on( 'change', '.shipbg-sandbox-check', function () {
			var $card = $( this ).closest( '.shipbg-carrier-config' );
			var slug = $card.data( 'slug' );
			var info = config.carriers[ slug ];
			populateCredentialFields( $card, info, $( this ).is( ':checked' ) );
		} );
		$container.on( 'change', '.shipbg-credential-input[data-dynamic-source]', function () {
			var $card = $( this ).closest( '.shipbg-carrier-config' );
			saveCarrier( $card );
		} );
	}

	function populateCredentialFields( $card, info, isTest ) {
		var senderConfig = isTest ? ( info.sandbox_sender_config || {} ) : ( info.production_sender_config || {} );
		var hasAccount = isTest ? !! info.has_sandbox_credentials : !! info.has_prod_credentials;
		var placeholder = hasAccount ? ( config.i18n.leaveBlankToKeep || '' ) : '';

		$card.find( '.shipbg-credential-input' ).each( function () {
			var $input = $( this );
			var key = $input.data( 'key' );
			var type = ( $input.attr( 'type' ) || 'text' ).toLowerCase();
			var prefill = senderConfig ? senderConfig[ key ] : null;

			if ( 'password' === type ) {
				$input.attr( 'placeholder', placeholder );
			} else if ( prefill != null && prefill !== '' ) {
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

				$select.empty().prop( 'disabled', false );
				$select.append( $( '<option>' ).val( '' ).text( emptyLabel ) );

				$.each( rows, function ( _, item ) {
					var value, label;
					if ( source === 'senders' ) {
						value = String( item.id );
						label = ( item.name || item.identifier || item.id ) + ( item.identifier ? ' (' + item.identifier + ')' : '' );
					} else if ( source === 'contracts' ) {
						value = String( item.clientId || item.id || '' );
						label = ( item.name || ( 'Contract ' + value ) ) + ' (' + value + ')';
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
		$card.find( '.shipbg-credential-input' ).each( function () {
			var $input = $( this );
			var key = $input.data( 'key' );
			var type = ( $input.attr( 'type' ) || 'text' ).toLowerCase();
			var value = $input.val();
			var isSettings = $input.attr( 'data-settings-field' ) === '1';

			// Skip empty password fields so re-saves don't blank a previously stored secret.
			if ( 'password' === type && ( value == null || value === '' ) ) {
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

	function saveCarrier( $card ) {
		if ( $card.data( 'shipbg-saving' ) ) {
			return;
		}
		var slug = $card.data( 'slug' );
		var isTest = $card.find( '.shipbg-sandbox-check' ).is( ':checked' );
		var accountId = isTest ? ( $card.data( 'sandbox-account-id' ) || '' ) : ( $card.data( 'account-id' ) || '' );
		var $msg = $card.find( '.shipbg-carrier-msg' );

		$msg.text( config.i18n.saving ).removeClass( 'is-error is-success' );

		var formData = getCarrierFormData( $card );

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
			savedCarriers[ slug ] = true;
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
				info.configured = true;
				populateCredentialFields( $card, info, isTest );
			}
			$msg.text( config.i18n.saved ).addClass( 'is-success' );
		} ).catch( function ( res ) {
			var headline = ( res && res.message ) || 'Save failed';
			var errors = res && res.errors;
			var hasFields = errors && typeof errors === 'object' && Object.keys( errors ).length > 0;
			if ( ! hasFields ) {
				$msg.text( headline ).addClass( 'is-error' );
				return;
			}
			var items = [];
			Object.keys( errors ).forEach( function ( field ) {
				var msgs = errors[ field ];
				if ( typeof msgs === 'string' ) { msgs = [ msgs ]; }
				if ( ! Array.isArray( msgs ) ) { return; }
				msgs.forEach( function ( m ) { items.push( '<li>' + escapeHtml( m ) + '</li>' ); } );
			} );
			$msg.html( '<strong>' + escapeHtml( headline ) + '</strong><ul class="shipbg-error-list">' + items.join( '' ) + '</ul>' ).addClass( 'is-error' );
		} ).then( clearSaving, clearSaving );

		function clearSaving() {
			$card.removeData( 'shipbg-saving' );
			$saveBtn.prop( 'disabled', false );
		}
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
