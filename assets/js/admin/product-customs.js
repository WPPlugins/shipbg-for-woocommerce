( function ( $ ) {
	'use strict';

	const config = window.shipbgProductCustoms || {};

	function initializeHsCodeFields() {
		$( '.shipbg-product-hs-code-select' ).each( function () {
			const $field = $( this );
			if ( $field.data( 'select2' ) || $field.data( 'selectWoo' ) ) {
				return;
			}

			const options = {
				placeholder: config.placeholder || '',
				allowClear: true,
				tags: true,
				minimumInputLength: 2,
				ajax: {
					url: config.lookupUrl,
					type: 'GET',
					dataType: 'json',
					delay: 300,
					data( params ) {
						return {
							_wpnonce: config.nonce,
							query: params.term || '',
							limit: 20,
						};
					},
					processResults( response ) {
						const results =
							response?.success &&
							Array.isArray( response.data?.results )
								? response.data.results
								: [];

						return { results };
					},
					cache: true,
				},
			};

			if ( $.isFunction( $field.selectWoo ) ) {
				$field.selectWoo( options );
			} else if ( $.isFunction( $field.select2 ) ) {
				$field.select2( options );
			}
		} );
	}

	$( initializeHsCodeFields );
	$( document.body ).on(
		'woocommerce_variations_loaded woocommerce_variations_added',
		initializeHsCodeFields
	);
} )( jQuery );
