/* global ShipBGCarrierRouting, wp, jQuery */
/**
 * ShipBG Carrier Routing Admin JS
 *
 * Handles the carrier routing admin page:
 * - Load current routing configuration from the REST API
 * - Render sortable carrier lists per delivery type
 * - Enable/disable toggles per carrier per delivery type
 * - Drag-to-reorder via jQuery UI Sortable
 * - Save updated configuration to the REST API
 *
 * @since 1.0.0
 */
( function ( $ ) {
	'use strict';

	var config        = ShipBGCarrierRouting;
	var nonce         = config.nonce;
	var i18n          = config.i18n;
	var deliveryTypes = config.deliveryTypes; // [ { key, label } ]
	var carriers      = config.carriers;      // [ { slug, name, delivery_methods: [] } ]
	var discoveryError = config.discoveryError || '';

	var currentConfig = { address: [], office: [], locker: [] };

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
		$( '#shipbg-routing-notices' ).html(
			'<div class="notice notice-' + type + ' is-dismissible"><p>' +
			$( '<span>' ).text( message ).html() +
			'</p><button type="button" class="notice-dismiss"><span class="screen-reader-text">Dismiss this notice.</span></button></div>'
		);

		$( '#shipbg-routing-notices .notice-dismiss' ).on( 'click', function () {
			$( this ).closest( '.notice' ).remove();
		} );
	}

	/**
	 * Return carriers that support a given delivery type key.
	 *
	 * @param {string} deliveryTypeKey
	 * @return {Array}
	 */
	function carriersForType( deliveryTypeKey ) {
		return carriers.filter( function ( c ) {
			return c.delivery_methods.indexOf( deliveryTypeKey ) !== -1;
		} );
	}

	/** -----------------------------------------------------------------
	 * Render
	 * ---------------------------------------------------------------- */

	function renderApp( responseData ) {
		currentConfig = responseData || { address: [], office: [], locker: [] };

		var $app = $( '#shipbg-carrier-routing-app' ).empty();

		$.each( deliveryTypes, function ( i, dt ) {
			var key            = dt.key;
			var label          = dt.label;
			var savedEntries   = currentConfig[ key ] || [];
			var allForType     = carriersForType( key );

			var $section = $( '<div class="shipbg-routing-section" data-type="' + key + '"></div>' );
			$section.append( '<h2>' + $( '<span>' ).text( label ).html() + '</h2>' );

			var $list = $( '<ul class="shipbg-routing-list" id="routing-list-' + key + '"></ul>' );

			// Build ordered list: saved order first, then any new carriers not yet in config.
			var orderedSlugs = savedEntries.map( function ( e ) {
				return e.carrier;
			} );
			var allSlugs = allForType.map( function ( c ) {
				return c.slug;
			} );
			var merged = orderedSlugs.concat(
				allSlugs.filter( function ( s ) {
					return orderedSlugs.indexOf( s ) === -1;
				} )
			);

			$.each( merged, function ( idx, slug ) {
				var carrierObj = carriers.find( function ( c ) {
					return c.slug === slug;
				} );
				if ( ! carrierObj ) {
					return;
				}

				var savedEntry = savedEntries.find( function ( e ) {
					return e.carrier === slug;
				} );
				var isEnabled = savedEntry ? !! savedEntry.enabled : true;

				var $row = $( '<li class="shipbg-routing-row" data-carrier="' + slug + '"></li>' );

				$row.append( '<span class="shipbg-routing-handle dashicons dashicons-menu" title="' + ShipBGCarrierRouting.i18n.dragToReorder + '"></span>' );
				$row.append( '<span class="shipbg-routing-carrier-name">' + $( '<span>' ).text( carrierObj.name ).html() + '</span>' );

				var toggleLabel = isEnabled ? i18n.enabled : i18n.disabled;
				var $toggle     = $(
					'<label class="shipbg-routing-toggle">' +
					'<input type="checkbox" class="routing-carrier-toggle"' + ( isEnabled ? ' checked' : '' ) + ' />' +
					'<span class="shipbg-routing-toggle-label">' + $( '<span>' ).text( toggleLabel ).html() + '</span>' +
					'</label>'
				);
				$row.append( $toggle );
				$list.append( $row );
			} );

			$section.append( $list );
			$app.append( $section );

			// Init sortable.
			$list.sortable( {
				handle: '.shipbg-routing-handle',
				axis:   'y',
				update: $.noop,
			} );
		} );
	}

	/** -----------------------------------------------------------------
	 * Collect payload
	 * ---------------------------------------------------------------- */

	function collectPayload() {
		var rules = [];

		$.each( deliveryTypes, function ( i, dt ) {
			var key = dt.key;

			$( '#routing-list-' + key + ' .shipbg-routing-row' ).each( function ( idx ) {
				rules.push( {
					delivery_type: key,
					carrier:       $( this ).data( 'carrier' ),
					priority:      idx,
					enabled:       $( this ).find( '.routing-carrier-toggle' ).is( ':checked' ),
				} );
			} );
		} );

		return { rules: rules };
	}

	/** -----------------------------------------------------------------
	 * Events
	 * ---------------------------------------------------------------- */

	// Toggle change — update label text.
	$( document ).on( 'change', '.routing-carrier-toggle', function () {
		var isChecked = $( this ).is( ':checked' );
		$( this ).siblings( '.shipbg-routing-toggle-label' ).text(
			isChecked ? i18n.enabled : i18n.disabled
		);
	} );

	// Save button.
	$( document ).on( 'click', '#shipbg-routing-save', function () {
		if ( discoveryError ) {
			showNotice( discoveryError, 'error' );
			return;
		}

		var $btn    = $( this );
		var $status = $( '#shipbg-routing-status' );

		$btn.prop( 'disabled', true );
		$status.text( i18n.saving );

		apiFetch( {
			path:   'shipbg/v1/carrier-routing',
			method: 'PUT',
			data:   collectPayload(),
		} ).then( function ( response ) {
			var data    = response.data || response;
			currentConfig = data;

			$btn.prop( 'disabled', false );
			$status.text( i18n.saved );
			showNotice( i18n.saved, 'success' );

			setTimeout( function () {
				$status.text( '' );
			}, 3000 );
		} ).catch( function ( err ) {
			$btn.prop( 'disabled', false );
			$status.text( '' );
			showNotice( err.message || i18n.errorSaving, 'error' );
		} );
	} );

	/** -----------------------------------------------------------------
	 * Init — load current config
	 * ---------------------------------------------------------------- */

	$( function () {
		var $saveButton = $( '#shipbg-routing-save' ).prop( 'disabled', true );

		if ( discoveryError ) {
			$( '#shipbg-carrier-routing-app' ).empty();
			showNotice( discoveryError, 'error' );
			return;
		}

		apiFetch( {
			path:   'shipbg/v1/carrier-routing',
			method: 'GET',
		} ).then( function ( response ) {
			var data = response.data || response;
			renderApp( data );
			$saveButton.prop( 'disabled', false );
		} ).catch( function ( err ) {
			$( '#shipbg-carrier-routing-app' ).empty();
			showNotice( err.message || i18n.errorLoading, 'error' );
		} );
	} );

}( jQuery ) );
