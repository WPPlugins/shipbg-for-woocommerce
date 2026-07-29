( function ( $ ) {
	'use strict';

	$( document ).on(
		'click',
		'.shipbg-deactivate-trigger',
		function ( event ) {
			event.preventDefault();

			if ( ! $( document.body ).WCBackboneModal ) {
				return;
			}

			$( document.body ).WCBackboneModal( {
				template: 'shipbg-deactivation-modal',
			} );
		}
	);
} )( window.jQuery );
