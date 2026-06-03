/* global shipbgConnectData */
(function () {
	'use strict';

	if ( window.opener && ! window.opener.closed ) {
		if ( shipbgConnectData.success ) {
			window.opener.shipbgConnectSuccess = true;
		} else if ( shipbgConnectData.errorMessage ) {
			window.opener.shipbgConnectError = shipbgConnectData.errorMessage;
		}
	}

	if ( shipbgConnectData.success ) {
		window.close();
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		var btn = document.querySelector( '.close-button' );
		if ( btn ) {
			btn.addEventListener( 'click', function () {
				window.close();
			} );
		}
	} );
}());
