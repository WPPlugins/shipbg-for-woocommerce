( function () {
	'use strict';

	const config = window.shipbgConcierge || {};
	const i18n = config.i18n || {};

	/**
	 * Open the contact dialog for one carrier problem.
	 *
	 * @param {Object} request            Request identity.
	 * @param {string} request.carrier    Carrier slug.
	 * @param {string} request.errorCode  Problem code the merchant hit.
	 * @return {Promise<boolean>} Resolves true once the request was sent, false when the dialog was closed.
	 */
	function open( { carrier, errorCode } ) {
		const dialog = document.getElementById( 'shipbg-concierge-dialog' );
		const form = dialog.querySelector( 'form' );
		const error = dialog.querySelector( '.notice' );
		const send = form.querySelector( '[type="submit"]' );
		const sendLabel = send.textContent;
		const trigger = document.activeElement;
		let sent = false;

		function fail( failure ) {
			window.ShipBGProblem.render( error, failure );
			send.disabled = false;
			send.textContent = sendLabel;
		}

		form.onsubmit = function ( event ) {
			// Keep the dialog open until the request has an answer; the form's native dialog submit would close it at once.
			event.preventDefault();
			const email = form.elements.contact_email.value.trim();
			const phone = form.elements.contact_phone.value.trim();
			if ( ! email || ! phone ) {
				error.querySelector( 'p' ).textContent = i18n.contactRequired;
				error.hidden = false;
				return;
			}
			error.hidden = true;
			send.disabled = true;
			send.textContent = i18n.sending;
			window.ShipBGRestClient.post( 'concierge', {
				source: 'wizard',
				selected_carriers: [ carrier ],
				message: 'carrier: ' + carrier + '; error: ' + errorCode,
				contact_email: email,
				contact_phone: phone,
			} )
				.then( function ( response ) {
					const data = response && response.data ? response.data : response;
					if ( ! data || ! data.pending ) {
						fail( null );
						return;
					}
					sent = true;
					dialog.close();
				} )
				.catch( fail );
		};
		form.querySelector( '[data-shipbg-concierge-cancel]' ).onclick = function () {
			dialog.close();
		};
		error.hidden = true;

		return new Promise( function ( resolve ) {
			dialog.addEventListener(
				'close',
				function () {
					if ( trigger && trigger.isConnected ) {
						trigger.focus();
					}
					resolve( sent );
				},
				{ once: true }
			);
			dialog.showModal();
		} );
	}

	window.ShipBGConcierge = { open };
} )();
