( function( $ ) {
	'use strict';

	var config = window.shipbgCarrierSettings || {};
	var i18n = config.i18n || {};
	var restBase = ( window.shipbg_rest && window.shipbg_rest.base_url ) ? window.shipbg_rest.base_url : '/wp-json/shipbg/v1/';
	var restNonce = ( window.shipbg_rest && window.shipbg_rest.rest_nonce ) ? window.shipbg_rest.rest_nonce : '';

	function escapeHtml( s ) {
		return String( s == null ? '' : s )
			.replace( /&/g, '&amp;' )
			.replace( /</g, '&lt;' )
			.replace( />/g, '&gt;' )
			.replace( /"/g, '&quot;' )
			.replace( /'/g, '&#39;' );
	}

	function renderErrorInto( $target, response, fallback ) {
		var errors = response && response.errors;
		var hasFields = errors && typeof errors === 'object' && Object.keys( errors ).length > 0;
		var headline = ( response && response.message ) || fallback || 'An error occurred.';
		if ( ! hasFields ) {
			$target.addClass( 'error' ).text( headline ).show();
			return;
		}
		var items = [];
		Object.keys( errors ).forEach( function ( field ) {
			var msgs = errors[ field ];
			if ( typeof msgs === 'string' ) { msgs = [ msgs ]; }
			if ( ! Array.isArray( msgs ) ) { return; }
			msgs.forEach( function ( m ) { items.push( '<li>' + escapeHtml( m ) + '</li>' ); } );
		} );
		$target.addClass( 'error' ).html( '<strong>' + escapeHtml( headline ) + '</strong><ul class="shipbg-error-list">' + items.join( '' ) + '</ul>' ).show();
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

	function collectCredentials( $form ) {
		var credentials = {};

		$form.find( '.shipbg-credential-field' ).each( function() {
			var key = $( this ).data( 'field' );
			var value = $( this ).val();

			if ( key && ( value || 'enabled_products' === key ) ) {
				credentials[ key ] = value;
			}
		} );

		return credentials;
	}

	function collectSettings( $form ) {
		var settings = {};

		$form.find( '.shipbg-setting-field' ).each( function() {
			var key = $( this ).data( 'setting' );

			if ( ! key ) {
				return;
			}

			if ( $( this ).is( ':checkbox' ) ) {
				setSettingValue( settings, key, $( this ).is( ':checked' ) ? '1' : '0' );
				return;
			}

			setSettingValue( settings, key, $( this ).val() );
		} );

		return settings;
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

	function getCarrierSaveStage( $form ) {
		if ( $form.data( 'account-id' ) ) {
			return 'sender';
		}

		var carrier = String( $form.data( 'carrier' ) || '' );
		var stagedSenderCarriers = [ 'speedy', 'sameday', 'postone', 'direx', 'pigeon' ];

		return $.inArray( carrier, stagedSenderCarriers ) !== -1 ? 'auth' : '';
	}

	function validateProductSelection( $form, $result ) {
		var carrier = String( $form.data( 'carrier' ) || '' );
		if ( 'postone' !== carrier && 'direx' !== carrier ) {
			return true;
		}

		var $selector = $form.find( '.shipbg-' + carrier + '-product-selector' );
		var $boxes = $selector.find( 'input[type="checkbox"]' );
		if ( ! $selector.length || ! $boxes.length ) {
			return true;
		}

		if ( $boxes.filter( ':checked' ).length > 0 ) {
			return true;
		}

		var message = i18n.selectCarrierProduct || 'Select at least one carrier service offered by your contract.';
		$selector.find( '.shipbg-' + carrier + '-products-error' ).text( message ).show();
		$result.addClass( 'error' ).text( message ).show();
		return false;
	}

	function bindCarrierActions() {
		$( '.shipbg-configure-carrier' ).on( 'click', function() {
			var carrier = $( this ).data( 'carrier' );
			$( '.shipbg-carrier-config[data-carrier="' + carrier + '"]' ).toggle();
		} );

		$( document ).on( 'click', '.shipbg-env-tab', function() {
			var $tab = $( this );
			var env = $tab.data( 'env' );
			var $wrapper = $tab.closest( '.shipbg-carrier-config-tabs' );

			$wrapper.find( '.shipbg-env-tab' ).removeClass( 'active' );
			$tab.addClass( 'active' );

			$wrapper.find( '.shipbg-env-panel' ).removeClass( 'active' );
			$wrapper.find( '.shipbg-env-panel[data-env="' + env + '"]' ).addClass( 'active' );
		} );

		$( document ).on( 'click', '.shipbg-save-carrier', function() {
			var $button = $( this );
			if ( $button.prop( 'disabled' ) || $button.data( 'shipbg-saving' ) ) {
				return;
			}
			var $form = $button.closest( '.shipbg-carrier-config-form' );
			var $result = $form.find( '.shipbg-test-result' );

			if ( ! validateProductSelection( $form, $result ) ) {
				return;
			}

			$button.data( 'shipbg-saving', true ).prop( 'disabled', true ).text( i18n.saving || 'Saving...' );
			$result.removeClass( 'success error' ).hide();

			window.ShipBGRestClient.post( 'carriers', {
				carrier: $form.data( 'carrier' ),
				credentials: collectCredentials( $form ),
				carrier_settings: collectSettings( $form ),
				is_test: parseInt( $form.data( 'is-test' ), 10 ) ? 1 : 0,
				account_id: $form.data( 'account-id' ) || '',
				wizard_stage: getCarrierSaveStage( $form ),
			} ).then( function( response ) {
				if ( response.success ) {
					$result.addClass( 'success' ).text( response.data.message ).show();
					try {
						window.sessionStorage.setItem( 'shipbg_just_saved', JSON.stringify( {
							carrier: $form.data( 'carrier' ),
							env: $form.data( 'env' )
						} ) );
					} catch ( e ) {}
					window.location.reload();
					return;
				}

				renderErrorInto( $result, response.data || {}, i18n.genericError || 'An error occurred.' );
			} ).catch( function( response ) {
				renderErrorInto( $result, response || {}, i18n.connectionFailed || 'Connection failed. Please try again.' );
			} ).then( function() {
				$button.removeData( 'shipbg-saving' ).prop( 'disabled', false ).text( i18n.saveConnect || 'Save & Connect' );
			} );
		} );

		$( document ).on( 'click', '.shipbg-test-carrier', function() {
			var $button = $( this );
			if ( $button.prop( 'disabled' ) || $button.data( 'shipbg-testing' ) ) {
				return;
			}
			var $form = $button.closest( '.shipbg-carrier-config-form' );
			var $result = $form.find( '.shipbg-test-result' );

			$button.data( 'shipbg-testing', true ).prop( 'disabled', true ).text( i18n.testing || 'Testing...' );
			$result.removeClass( 'success error' ).hide();

			window.ShipBGRestClient.post( 'carriers/test', {
				carrier: $form.data( 'carrier' ),
				credentials: collectCredentials( $form ),
				account_id: $form.data( 'account-id' ) || '',
				is_test: parseInt( $form.data( 'is-test' ), 10 ) ? 1 : 0,
			} ).then( function( response ) {
				if ( response.success ) {
					$result.addClass( 'success' ).text( response.data.message ).show();
					return;
				}

				renderErrorInto( $result, response.data || {}, i18n.connectionTestFailed || 'Connection test failed.' );
			} ).catch( function( response ) {
				renderErrorInto( $result, response || {}, i18n.connectionFailed || 'Connection failed. Please try again.' );
			} ).then( function() {
				$button.removeData( 'shipbg-testing' ).prop( 'disabled', false ).text( i18n.testConnection || 'Test Connection' );
			} );
		} );

		$( document ).on( 'click', '.shipbg-delete-carrier', function() {
			var $button = $( this );
			if ( $button.prop( 'disabled' ) || $button.data( 'shipbg-deleting' ) ) {
				return;
			}
			var $form = $button.closest( '.shipbg-carrier-config-form' );
			var accountId = $form.data( 'account-id' ) || '';

			if ( ! accountId ) {
				return;
			}

			if ( ! window.confirm( i18n.confirmDisconnectEnv || '' ) ) {
				return;
			}

			$button.data( 'shipbg-deleting', true ).prop( 'disabled', true );

			window.ShipBGRestClient.del( 'carriers/' + accountId, {} ).then( function( response ) {
				if ( response.success ) {
					window.location.reload();
					return;
				}

				window.alert( response.data.message || i18n.failedDisconnectCarrier || 'Failed to disconnect carrier.' );
			} ).catch( function( response ) {
				window.alert( response.message || i18n.connectionFailed || 'Connection failed. Please try again.' );
			} ).then( function() {
				$button.removeData( 'shipbg-deleting' ).prop( 'disabled', false );
			} );
		} );

		$( document ).on( 'change', '.shipbg-carrier-toggle', function() {
			var $checkbox = $( this );
			var $form = $checkbox.closest( '.shipbg-carrier-config-form' );
			var accountId = $form.data( 'account-id' ) || '';
			var isActive = $checkbox.is( ':checked' ) ? 1 : 0;

			if ( ! accountId ) {
				return;
			}

			window.ShipBGRestClient.patch( 'carriers/' + accountId, {
				is_active: isActive,
				carrier: $form.data( 'carrier' ),
			} ).then( function() {
				if ( isActive ) {
					var slug = $form.data( 'carrier' );
					$( '.shipbg-carrier-config-form[data-carrier="' + slug + '"]' ).not( $form ).each( function() {
						$( this ).find( '.shipbg-carrier-toggle' ).prop( 'checked', false );
					} );
				}
			} ).catch( function() {
				$checkbox.prop( 'checked', ! isActive );
				window.alert( i18n.failedUpdateCarrierStatus || 'Failed to update carrier status.' );
			} );
		} );

	}

	function initDeliveryMethods() {
		$( '.shipbg-delivery-methods-selector' ).each( function() {
			var $panel = $( this );
			var $checkboxes = $panel.find( '.shipbg-delivery-method-checkbox' );
			var $hidden = $panel.find( 'input.shipbg-setting-field[data-setting="allowed_delivery_methods"]' );

			if ( ! $checkboxes.length || ! $hidden.length ) {
				return;
			}

			var syncHidden = function() {
				var selected = [];

				$checkboxes.filter( ':checked' ).each( function() {
					selected.push( $( this ).val() );
				} );

				$hidden.val( selected.join( ',' ) );
			};

			$checkboxes.on( 'change', syncHidden );
		} );
	}

	function initPostOneProducts() {
		$( '.shipbg-postone-product-selector' ).each( function() {
			var $panel = $( this );
			var $list = $panel.find( '.shipbg-postone-products-list' );
			var $hidden = $panel.find( 'input.shipbg-credential-field[data-field="enabled_products"]' );
			var $error = $panel.find( '.shipbg-postone-products-error' );
			var $form = $panel.closest( '.shipbg-carrier-config-form' );
			var accountId = $form.data( 'account-id' ) || '';
			var savedProducts = String( $hidden.val() || '' );

			if ( ! $list.length || ! $hidden.length || ! accountId ) {
				return;
			}

			var syncHidden = function() {
				var $boxes = $list.find( '.shipbg-postone-product-checkbox' );
				var $checked = $boxes.filter( ':checked' );

				var selected = [];
				$checked.each( function() {
					selected.push( String( $( this ).val() ) );
				} );

				$hidden.val( selected.join( ',' ) );
				$error.toggle( 0 === selected.length ).text(
					0 === selected.length
						? ( i18n.selectCarrierProduct || 'Select at least one carrier service offered by your contract.' )
						: ''
				);
			};

			window.ShipBGRestClient.get( 'carriers/' + encodeURIComponent( accountId ) + '/discovery' ).then( function( response ) {
				var payload = response || {};
				if ( payload.data && typeof payload.data === 'object' ) {
					payload = payload.data;
				}
				if ( payload.data && typeof payload.data === 'object' ) {
					payload = payload.data;
				}
				var rows = Array.isArray( payload.products ) ? payload.products : [];

				$list.empty();

				if ( ! rows.length ) {
					$list.html( '<em>' + ( i18n.noServicesFound || 'No services found.' ) + '</em>' );
					return;
				}

				var enabledIds = savedProducts ? savedProducts.split( ',' ).map( function( id ) {
					return String( id ).trim().toUpperCase();
				} ) : [];
				var defaultAll = enabledIds.length === 0;

				$.each( rows, function( index, product ) {
					var code = String( product.code || '' );
					if ( ! code ) {
						return;
					}
					var label = product.name ? code + ' - ' + product.name : code;
					var checked = defaultAll || $.inArray( code, enabledIds ) !== -1;
					var $label = $( '<label>' ).css( { display: 'inline-block', margin: '0 16px 4px 0' } );
					var $checkbox = $( '<input>' ).attr( {
						type: 'checkbox',
						class: 'shipbg-postone-product-checkbox',
						value: code,
					} ).prop( 'checked', checked );

					$label.append( $checkbox ).append( ' ' + label );
					$list.append( $label );
				} );

				$list.off( 'change.shipbgPostOneProducts' ).on( 'change.shipbgPostOneProducts', '.shipbg-postone-product-checkbox', syncHidden );
				syncHidden();
			} ).catch( function() {
				$list.empty();
				$error.text( i18n.failedLoadPostOneProducts || 'Failed to load PostOne services.' ).show();
			} );
		} );
	}

	function initDirexProducts() {
		$( '.shipbg-direx-product-selector' ).each( function() {
			var $panel = $( this );
			var $list = $panel.find( '.shipbg-direx-products-list' );
			var $hidden = $panel.find( 'input.shipbg-credential-field[data-field="enabled_products"]' );
			var $error = $panel.find( '.shipbg-direx-products-error' );
			var $form = $panel.closest( '.shipbg-carrier-config-form' );
			var accountId = $form.data( 'account-id' ) || '';
			var savedProducts = String( $hidden.val() || '' );

			if ( ! $list.length || ! $hidden.length || ! accountId ) {
				return;
			}

			var syncHidden = function() {
				var $boxes = $list.find( '.shipbg-direx-product-checkbox' );
				var $checked = $boxes.filter( ':checked' );

				var selected = [];
				$checked.each( function() {
					selected.push( String( $( this ).val() ) );
				} );

				$hidden.val( selected.join( ',' ) );
				$error.toggle( 0 === selected.length ).text(
					0 === selected.length
						? ( i18n.selectCarrierProduct || 'Select at least one carrier service offered by your contract.' )
						: ''
				);
			};

			window.ShipBGRestClient.get( 'carriers/' + encodeURIComponent( accountId ) + '/discovery' ).then( function( response ) {
				var payload = response || {};
				if ( payload.data && typeof payload.data === 'object' ) {
					payload = payload.data;
				}
				if ( payload.data && typeof payload.data === 'object' ) {
					payload = payload.data;
				}
				var rows = Array.isArray( payload.products ) ? payload.products : [];

				$list.empty();

				if ( ! rows.length ) {
					$list.html( '<em>' + ( i18n.noServicesFound || 'No services found.' ) + '</em>' );
					return;
				}

				var enabledIds = savedProducts ? savedProducts.split( ',' ).map( function( id ) {
					return String( id ).trim().toUpperCase();
				} ) : [];
				var defaultAll = enabledIds.length === 0;

				$.each( rows, function( index, product ) {
					var code = String( product.code || '' );
					if ( ! code ) {
						return;
					}
					var label = product.name ? code + ' - ' + product.name : code;
					var checked = defaultAll || $.inArray( code, enabledIds ) !== -1;
					var $label = $( '<label>' ).css( { display: 'inline-block', margin: '0 16px 4px 0' } );
					var $checkbox = $( '<input>' ).attr( {
						type: 'checkbox',
						class: 'shipbg-direx-product-checkbox',
						value: code,
					} ).prop( 'checked', checked );

					$label.append( $checkbox ).append( ' ' + label );
					$list.append( $label );
				} );

				$list.off( 'change.shipbgDirexProducts' ).on( 'change.shipbgDirexProducts', '.shipbg-direx-product-checkbox', syncHidden );
				syncHidden();
			} ).catch( function() {
				$list.empty();
				$error.text( i18n.failedLoadDirexProducts || 'Failed to load Direx services.' ).show();
			} );
		} );
	}
	function initPostOneHsSelect() {
		$( '.shipbg-postone-hs-tariff-code' ).each( function() {
			var $select = $( this );

			if ( ! selectEnhance( $select, {
				placeholder: i18n.searchHsCode || '— Search HS code —',
				allowClear: true,
				tags: true,
				minimumInputLength: 2,
				ajax: {
					url: restBase + 'carriers/lookup/hs-codes',
					type: 'GET',
					dataType: 'json',
					delay: 300,
					data: function( params ) {
						return {
							_wpnonce: restNonce,
							query: params.term || '',
							limit: 20,
						};
					},
					processResults: function( response ) {
						if ( ! response.success ) {
							return { results: [] };
						}

						const items = Array.isArray( response.data && response.data.results )
							? response.data.results
							: [];
						return { results: items };
					},
					cache: true,
				},
			} ) ) {
				return;
			}
		} );
	}

	function initPostOneInsurance() {
		$( '.shipbg-postone-insurance' ).each( function() {
			loadDynamicSelect( $( this ), 'insurances', '— No insurance —' );
		} );
	}

	function initDirexHsSelect() {
		$( '.shipbg-direx-hs-tariff-code' ).each( function() {
			var $select = $( this );

			if ( ! selectEnhance( $select, {
				placeholder: i18n.searchHsCode || '— Search HS code —',
				allowClear: true,
				tags: true,
				minimumInputLength: 2,
				ajax: {
					url: restBase + 'carriers/lookup/hs-codes',
					type: 'GET',
					dataType: 'json',
					delay: 300,
					data: function( params ) {
						return {
							_wpnonce: restNonce,
							query: params.term || '',
							limit: 20,
						};
					},
					processResults: function( response ) {
						if ( ! response.success ) {
							return { results: [] };
						}

						const items = Array.isArray( response.data && response.data.results )
							? response.data.results
							: [];
						return { results: items };
					},
					cache: true,
				},
			} ) ) {
				return;
			}
		} );
	}

	function initDirexInsurance() {
		$( '.shipbg-direx-insurance' ).each( function() {
			loadDynamicSelect( $( this ), 'insurances', '— No insurance —' );
		} );
	}

	function initDirexCodMethods() {
		$( '.shipbg-direx-cod-method' ).each( function() {
			loadDynamicSelect( $( this ), 'cod_methods', '— No COD method —' );
		} );
	}

	function initDynamicCredentialSelects() {
		$( '.shipbg-dynamic-select' ).each( function() {
			var $select = $( this );
			var source = $select.data( 'shipbg-dynamic-source' );
			if ( ! source ) {
				return;
			}
			loadDynamicSelect( $select, String( source ), '— Select —' );
		} );
	}

	function initEnhancedSelects() {
		$( 'select.shipbg-enhanced-select' ).each( function() {
			selectEnhance( $( this ), {
				width: 'resolve',
			} );
		} );
	}

	function loadDynamicSelect( $select, source, emptyLabel ) {
		var $form = $select.closest( '.shipbg-carrier-config-form' );
		var accountId = $form.data( 'account-id' ) || '';
		if ( ! accountId ) {
			return;
		}
		var storedValue = String( $select.data( 'shipbg-saved-value' ) || $select.val() || '' );

		window.ShipBGRestClient.get( 'carriers/' + encodeURIComponent( accountId ) + '/discovery' ).then( function( response ) {
			var payload = response || {};
			if ( payload.data && typeof payload.data === 'object' ) {
				payload = payload.data;
			}
			if ( payload.data && typeof payload.data === 'object' ) {
				payload = payload.data;
			}
			var rows = Array.isArray( payload[ source ] ) ? payload[ source ] : [];

			$select.empty();
			$select.append( $( '<option>' ).val( '' ).text( emptyLabel ) );

			$.each( rows, function( index, item ) {
				var value;
				var label;
				if ( source === 'senders' ) {
					value = String( item.id );
					label = ( item.name || item.identifier || item.id ) + ' (' + ( item.identifier || item.id ) + ')';
				} else if ( source === 'insurances' ) {
					value = String( item.value );
					label = item.name || item.value;
				} else if ( source === 'cod_methods' ) {
					value = String( item.value );
					label = item.name || item.value;
				} else if ( source === 'products' ) {
					value = String( item.code );
					label = item.name || item.code;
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

			if ( storedValue ) {
				$select.val( storedValue );
			}
			$select.trigger( 'change' );
			selectEnhance( $select, {
				width: 'resolve',
			} );
		} );
	}

	function initSpeedyContracts() {
		$( '.shipbg-speedy-sender-contract' ).each( function() {
			var $select = $( this );
			var $form = $select.closest( '.shipbg-carrier-config-form' );
			var $error = $form.find( '.shipbg-speedy-contracts-error' );
			var accountId = $form.data( 'account-id' ) || '';
			var storedClientId = String( $select.data( 'shipbg-saved-value' ) || '' );

			window.ShipBGRestClient.get( 'carriers/lookup/speedy-contracts', { account_id: accountId } ).then( function( response ) {
				$select.empty();
				$select.append( $( '<option>' ).val( '' ).text( i18n.selectSpeedySenderContract || '— Select sender contract —' ) );

				if ( response.success && response.data.contracts && response.data.contracts.length ) {
					$.each( response.data.contracts, function( index, contract ) {
						var label = contract.clientName + ' (' + contract.clientId + ')';
						$select.append( $( '<option>' ).val( String( contract.clientId ) ).text( label ) );
					} );
				}

				$select.append( $( '<option>' ).val( 'private_person' ).text( i18n.sendAsPrivatePerson || 'Send as private person' ) );

				if ( storedClientId ) {
					$select.val( storedClientId );
				}

				$select.trigger( 'change' );
			} ).catch( function() {
				$error.text( i18n.failedLoadSpeedyContracts || 'Failed to load Speedy contracts.' ).show();
			} );
		} );
	}

	function initSpeedyServices() {
		$( 'div[id$="speedy-services-list"]' ).each( function() {
			var $list = $( this );
			var $form = $list.closest( '.shipbg-carrier-config-form' );
			var $hidden = $form.find( 'input[id$="speedy-enabled-services"]' );
			var $error = $form.find( '.shipbg-speedy-services-error' );
			var accountId = $form.data( 'account-id' ) || '';
			var savedServices = String( $hidden.val() || '' );

			var syncHidden = function() {
				var selected = [];

				$list.find( '.shipbg-speedy-service-checkbox:checked' ).each( function() {
					selected.push( String( $( this ).val() ) );
				} );

				if ( selected.length === 0 ) {
					var $first = $list.find( '.shipbg-speedy-service-checkbox' ).first();
					$first.prop( 'checked', true );
					selected.push( String( $first.val() ) );
				}

				$hidden.val( selected.join( ',' ) );
			};

			window.ShipBGRestClient.get( 'carriers/lookup/speedy-services', { account_id: accountId } ).then( function( response ) {
				$list.empty();

				if ( ! response.success || ! response.data.services || ! response.data.services.length ) {
					$list.html( '<em>' + ( i18n.noServicesFound || 'No services found.' ) + '</em>' );
					return;
				}

				var enabledIds = savedServices ? savedServices.split( ',' ) : [];
				enabledIds = enabledIds.map( function( id ) {
					return String( id ).trim();
				} );
				var defaultAll = enabledIds.length === 0;

				$.each( response.data.services, function( index, service ) {
					var id = String( service.service_id );
					var label = service.name_en || service.name || id;
					var checked = defaultAll || $.inArray( id, enabledIds ) !== -1;
					var $label = $( '<label>' ).css( { display: 'inline-block', margin: '0 16px 4px 0' } );
					var $checkbox = $( '<input>' ).attr( {
						type: 'checkbox',
						class: 'shipbg-speedy-service-checkbox',
						value: id,
					} ).prop( 'checked', checked );

					$label.append( $checkbox ).append( ' ' + label + ' (' + id + ')' );
					$list.append( $label );
				} );

				$list.off( 'change.shipbgSpeedyServices' ).on( 'change.shipbgSpeedyServices', '.shipbg-speedy-service-checkbox', syncHidden );
				syncHidden();
			} ).catch( function() {
				$list.empty();
				$error.text( i18n.failedLoadSpeedyServices || 'Failed to load services.' ).show();
			} );
		} );
	}

	function officeLabel( office ) {
		return office.name + ( office.address ? ' — ' + office.address : '' ) + ' (' + office.id + ')';
	}

	function unifiedToOffice( item ) {
		var fullAddress = ( item.city ? item.city + ', ' : '' ) + ( item.address || '' );
		return {
			// Prefer the carrier-native office code (Econt validates offices by
			// code, e.g. 9048 — NOT by internal carrier_point_id, e.g. 34673).
			// Carriers without a native code (Speedy) fall back to the id.
			id: String( item.code || item.carrier_point_id || item.id || '' ),
			name: String( item.name || '' ),
			address: fullAddress.trim().replace( /^,\s*/, '' ),
		};
	}

	function unifiedItems( response ) {
		if ( ! response || ! response.success || ! response.data ) {
			return [];
		}
		return Array.isArray( response.data.items ) ? response.data.items : [];
	}

	function initSpeedyDefaults() {
		$( '.shipbg-speedy-default-office' ).each( function() {
			var $officeSelect = $( this );
			var $form = $officeSelect.closest( '.shipbg-carrier-config-form' );
			var $error = $form.find( '.shipbg-speedy-default-office-error' );
			var $sendFrom = $form.find( '.shipbg-speedy-send-from' );
			var officeRowId = String( $officeSelect.attr( 'id' ) || '' ).replace( 'speedy-default-office', 'speedy-office-row' );
			var $officeRow = $( '#' + officeRowId );
			var accountId = $form.data( 'account-id' ) || '';
			var storedDefault = String( $officeSelect.data( 'selected-office' ) || '' );

			var toggleOfficeRow = function() {
				if ( String( $sendFrom.val() || '' ) === 'office' ) {
					$officeRow.show();
					return;
				}

				$officeRow.hide();
				$officeSelect.val( null ).trigger( 'change' );
			};

			$sendFrom.on( 'change', toggleOfficeRow );
			toggleOfficeRow();

			if ( ! selectEnhance( $officeSelect, {
				placeholder: i18n.searchSpeedyOffice || 'Search for a Speedy office...',
				allowClear: true,
				minimumInputLength: 2,
				ajax: {
					url: restBase + 'pickup-points',
					type: 'GET',
					dataType: 'json',
					delay: 300,
					data: function( params ) {
						return {
							_wpnonce: restNonce,
							carrier: 'speedy',
							account_id: accountId,
							type: 'office',
							query: params.term || '',
						};
					},
					processResults: function( response ) {
						return {
							results: $.map( unifiedItems( response ), function( item ) {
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

			if ( ! storedDefault ) {
				return;
			}

			window.ShipBGRestClient.get( 'pickup-points', {
				carrier: 'speedy',
				account_id: accountId,
				type: 'office',
				carrier_point_id: storedDefault,
			} ).then( function( response ) {
				var items = unifiedItems( response );
				if ( ! items.length ) {
					return;
				}

				var office = unifiedToOffice( items[ 0 ] );
				var option = new window.Option( officeLabel( office ), office.id, true, true );
				$officeSelect.append( option ).trigger( 'change' );
			} ).catch( function() {
				$error.text( i18n.failedLoadOffice || 'Failed to load office.' ).show();
			} );
		} );
	}

	function initEcontOffices() {
		$( '.shipbg-econt-sender-office' ).each( function() {
			var $select = $( this );
			var $form = $select.closest( '.shipbg-carrier-config-form' );
			var $officeCode = $form.find( 'input[id$="econt-sender-office-code"]' );
			var $sendFrom = $form.find( 'select.shipbg-econt-send-from' );
			var rowId = String( $select.attr( 'id' ) || '' ).replace( 'econt-sender-office', 'econt-office-row' );
			var $officeRow = $( '#' + rowId );
			var $error = $form.find( '.shipbg-econt-offices-error' );
			var accountId = $form.data( 'account-id' ) || '';
			var storedOfficeCode = String( $officeCode.val() || '' );

			var toggleOfficeRow = function() {
				if ( String( $sendFrom.val() || '' ) === 'office' ) {
					$officeRow.show();
					return;
				}

				$officeRow.hide();
				$select.val( null ).trigger( 'change' );
				$officeCode.val( '' );
			};

			$sendFrom.on( 'change', toggleOfficeRow );
			toggleOfficeRow();

			if ( ! selectEnhance( $select, {
				placeholder: i18n.noSenderOffice || 'Select an office…',
				allowClear: true,
				minimumInputLength: 2,
				ajax: {
					url: restBase + 'pickup-points',
					type: 'GET',
					dataType: 'json',
					delay: 300,
					data: function( params ) {
						return {
							_wpnonce: restNonce,
							carrier: 'econt',
							account_id: accountId,
							type: 'office',
							query: params.term || '',
						};
					},
					processResults: function( response ) {
						var results = $.map( unifiedItems( response ), function( item ) {
							var office = unifiedToOffice( item );
							return { id: office.id, text: officeLabel( office ) };
						} );

						results.unshift( { id: '', text: i18n.noSenderOffice || 'Select an office…' } );

						return { results: results };
					},
					cache: true,
				},
			} ) ) {
				$error.text( i18n.select2Unavailable || 'Select2 is unavailable. Please reload the page.' ).show();
				return;
			}

			if ( storedOfficeCode ) {
				window.ShipBGRestClient.get( 'pickup-points', {
					carrier: 'econt',
					account_id: accountId,
					type: 'office',
					carrier_point_id: storedOfficeCode,
				} ).then( function( response ) {
					var items = unifiedItems( response );
					if ( ! items.length ) {
						return;
					}

					var office = unifiedToOffice( items[ 0 ] );
					var option = new window.Option( officeLabel( office ), office.id, true, true );
					$select.append( option ).trigger( 'change' );
					$officeCode.val( office.id );
				} ).catch( function() {
					$error.text( i18n.failedLoadEcontOffices || 'Failed to load Econt offices.' ).show();
				} );
			}

			$select.on( 'change', function() {
				$officeCode.val( $( this ).val() || '' );
			} );
		} );
	}

	// Build the option label shown in the select. `num` alone is undecidable
	// when a profile has several agreements, and Econt requires the sender name
	// to match the holder — so surface num + holder + payout method.
	function agreementLabel( agreement ) {
		var parts = [ agreement.num ];
		if ( agreement.name ) {
			parts.push( agreement.name );
		}
		if ( agreement.method ) {
			parts.push( agreement.method );
		}
		return parts.join( ' — ' );
	}

	// Full payout detail for the currently-selected agreement, rendered below
	// the field. Values come straight from Econt (not translated), built with
	// jQuery text nodes so the carrier data can never inject markup.
	function renderAgreementDetail( $detail, agreement ) {
		$detail.empty();
		if ( ! agreement ) {
			return;
		}
		if ( agreement.name ) {
			$detail.append( $( '<div>' ).append( $( '<strong>' ).text( agreement.name ) ) );
		}
		var payout = '';
		if ( 'bank' === agreement.method && agreement.iban ) {
			payout = 'bank: ' + agreement.iban + ( agreement.currency ? ' (' + agreement.currency + ')' : '' );
		} else if ( 'office' === agreement.method && agreement.office_code ) {
			payout = 'office: #' + agreement.office_code;
		} else if ( agreement.method ) {
			payout = agreement.method;
		}
		if ( payout ) {
			$detail.append( $( '<div>' ).text( payout ) );
		}
	}

	function initEcontAgreements() {
		$( '.shipbg-econt-cod-agreement' ).each( function() {
			var $select = $( this );
			var $form = $select.closest( '.shipbg-carrier-config-form' );
			var $hidden = $form.find( 'input[id$="econt-cod-agreement-num"]' );
			var $error = $form.find( '.shipbg-econt-agreements-error' );
			var accountId = $form.data( 'account-id' ) || '';
			var saved = String( $hidden.val() || '' );
			var byNum = {};

			var $detail = $select.siblings( '.shipbg-econt-agreement-detail' );
			if ( ! $detail.length ) {
				$detail = $( '<div>' ).addClass( 'shipbg-econt-agreement-detail' ).css( { marginTop: '6px', fontSize: '12px', color: '#646970', lineHeight: '1.5' } );
				$select.after( $detail );
			}

			window.ShipBGRestClient.get( 'carriers/lookup/econt-agreements', { account_id: accountId } ).then( function( response ) {
				$select.empty();
				$select.append( $( '<option>' ).val( '' ).text( i18n.none || 'None' ) );

				if ( response.success && response.data.agreements && response.data.agreements.length ) {
					$.each( response.data.agreements, function( index, agreement ) {
						byNum[ agreement.num ] = agreement;
						$select.append( $( '<option>' ).val( agreement.num ).text( agreementLabel( agreement ) ) );
					} );
				}

				if ( saved ) {
					$select.val( saved );
				}

				if ( ! $select.val() ) {
					$select.prop( 'selectedIndex', 0 );
				}

				$select.trigger( 'change' );
			} ).catch( function() {
				$select.empty();
				$select.append( $( '<option>' ).val( '' ).text( i18n.none || 'None' ) );
				$error.text( i18n.failedLoadEcontAgreements || 'Failed to load Econt agreements.' ).show();
			} );

			$select.on( 'change', function() {
				var num = $( this ).val() || '';
				$hidden.val( num );
				renderAgreementDetail( $detail, byNum[ num ] );
			} );
		} );
	}



	// Generic manifest-driven conditional visibility: rows rendered with a
	// data-shipbg-applies-when JSON attribute ({"dep_key": "expected", ...})
	// show only while every dependency field in the same env form holds the
	// expected value. The dedicated office-row toggles above additionally clear
	// the office value on hide; this handler only covers show/hide for any
	// other applies_when the manifest ships.
	function initAppliesWhen() {
		// applies_when dep keys are manifest wire keys, and controlling inputs
		// render data-setting = wire key, so a dep key is looked up directly.
		$( '.shipbg-carrier-config-form' ).each( function() {
			var $form = $( this );
			var $conditional = $form.find( '[data-shipbg-applies-when]' );

			if ( ! $conditional.length ) {
				return;
			}

			var evaluate = function() {
				$conditional.each( function() {
					var $el = $( this );
					var rules = $el.data( 'shipbg-applies-when' );

					if ( ! rules || typeof rules !== 'object' || $.isEmptyObject( rules ) ) {
						return;
					}

					var visible = true;
					$.each( rules, function( dep, expected ) {
						var $dep = $form.find( '.shipbg-setting-field[data-setting="' + dep + '"]' );
						if ( ! $dep.length || String( $dep.val() || '' ) !== String( expected ) ) {
							visible = false;
							return false;
						}
					} );

					$el.toggle( visible );
				} );
			};

			$form.on( 'change', '.shipbg-setting-field', evaluate );
			evaluate();
		} );
	}

	function restoreLastSavedExpansion() {
		var raw;
		try {
			raw = window.sessionStorage.getItem( 'shipbg_just_saved' );
			window.sessionStorage.removeItem( 'shipbg_just_saved' );
		} catch ( e ) {
			return;
		}
		if ( ! raw ) {
			return;
		}
		var data;
		try {
			data = JSON.parse( raw );
		} catch ( e ) {
			return;
		}
		if ( ! data || ! data.carrier ) {
			return;
		}
		var carrier = data.carrier;
		var env = data.env || 'sandbox';
		$( '.shipbg-carrier-config[data-carrier="' + carrier + '"]' ).show();
		var $tab = $( '.shipbg-carrier-config-tabs[data-carrier="' + carrier + '"] .shipbg-env-tab[data-env="' + env + '"]' );
		if ( $tab.length ) {
			$tab.trigger( 'click' );
		}
		var $form = $( '.shipbg-carrier-config-form[data-carrier="' + carrier + '"][data-env="' + env + '"]' );
		if ( $form.length && $form[ 0 ].scrollIntoView ) {
			$form[ 0 ].scrollIntoView( { behavior: 'smooth', block: 'center' } );
		}
	}

	$( function() {
		if ( ! $( '#shipbg-carrier-settings' ).length ) {
			return;
		}

		bindCarrierActions();
		initDeliveryMethods();
		initPostOneProducts();
		initDirexProducts();
		initPostOneHsSelect();
		initDirexHsSelect();
		initPostOneInsurance();
		initDirexInsurance();
		initDirexCodMethods();
		initDynamicCredentialSelects();
		initEnhancedSelects();
		initSpeedyContracts();
		initSpeedyServices();
		initSpeedyDefaults();
		initEcontOffices();
		initEcontAgreements();
		initAppliesWhen();
		restoreLastSavedExpansion();
	} );
}( jQuery ) );
