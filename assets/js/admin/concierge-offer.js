( function () {
	'use strict';

	const config = window.shipbgConcierge || {};
	const i18n = config.i18n || {};
	const $ = window.jQuery;

	function selectedCarriers( offer ) {
		try {
			const parsed = JSON.parse(
				offer.getAttribute( 'data-selected-carriers' ) || '[]'
			);
			return Array.isArray( parsed ) ? parsed : [];
		} catch ( error ) {
			return [];
		}
	}

	function setPending( offer ) {
		const content = offer.querySelector(
			'[data-shipbg-concierge-content]'
		);
		const actions = offer.querySelector(
			'.shipbg-concierge-offer__actions'
		);
		const message = offer.querySelector(
			'[data-shipbg-concierge-message]'
		);

		offer.classList.add( 'is-pending' );

		if ( content ) {
			content.innerHTML =
				'<strong>' +
				escapeHtml( i18n.sentTitle || "Thanks - we'll be in touch" ) +
				'</strong><p>' +
				escapeHtml(
					i18n.sentBody || 'Your request was sent to the ShipBG team.'
				) +
				'</p>';
		}

		if ( actions ) {
			actions.remove();
		}

		if ( message ) {
			message.hidden = true;
			message.textContent = '';
		}

		window.setTimeout( function () {
			hideOffer( offer );
		}, 1800 );
	}

	function hideOffer( offer ) {
		offer.hidden = true;
		offer.style.display = 'none';
		offer.setAttribute( 'aria-hidden', 'true' );
	}

	function showError( offer, messageText ) {
		const message = offer.querySelector(
			'[data-shipbg-concierge-message]'
		);

		if ( ! message ) {
			return;
		}

		message.hidden = false;
		message.textContent =
			messageText ||
			i18n.error ||
			"Couldn't send the request. Try again.";
		message.classList.add( 'is-error' );
	}

	function showModalError( container, messageText ) {
		const message = container
			? container.querySelector( '[data-shipbg-concierge-modal-message]' )
			: null;

		if ( ! message ) {
			return;
		}

		message.hidden = false;
		message.textContent =
			messageText ||
			i18n.error ||
			"Couldn't send the request. Try again.";
		message.classList.add( 'is-error' );
	}

	function setLoading( button, loading ) {
		if ( ! button ) {
			return;
		}

		button.disabled = loading;
		if ( loading ) {
			button.setAttribute( 'data-original-text', button.textContent );
			button.textContent = i18n.sending || 'Sending...';
		} else if ( button.getAttribute( 'data-original-text' ) ) {
			button.textContent = button.getAttribute( 'data-original-text' );
			button.removeAttribute( 'data-original-text' );
		}
	}

	function openModal( offer ) {
		const modalId = offer.getAttribute( 'data-modal-id' );

		if ( ! modalId || ! $ || ! $( document.body ).WCBackboneModal ) {
			showError( offer, null );
			return;
		}

		$( document.body ).WCBackboneModal( {
			template: modalId,
			variable: {
				field_prefix: modalId,
				contact_email: offer.getAttribute( 'data-prefill-email' ) || '',
				contact_phone: offer.getAttribute( 'data-prefill-phone' ) || '',
			},
		} );
	}

	function closeModal() {
		if ( $ ) {
			$( '.shipbg-concierge-modal .modal-close' )
				.first()
				.trigger( 'click' );
		}
	}

	function modalValues( postedData ) {
		return {
			contact_email: postedData.contact_email
				? String( postedData.contact_email ).trim()
				: '',
			contact_phone: postedData.contact_phone
				? String( postedData.contact_phone ).trim()
				: '',
		};
	}

	function submitRequest( offer, postedData ) {
		const container = document.querySelector( '.shipbg-concierge-modal' );
		const button = container ? container.querySelector( '#btn-ok' ) : null;
		const values = modalValues( postedData );

		if ( ! values.contact_email || ! values.contact_phone ) {
			showModalError(
				container,
				i18n.contactRequired ||
					'Add both email and phone before sending the request.'
			);
			return false;
		}

		setLoading( button, true );

		window.ShipBGRestClient.post( 'concierge', {
			source: offer.getAttribute( 'data-source' ) || 'wizard',
			selected_carriers: selectedCarriers( offer ),
			...values,
		} )
			.then( function ( response ) {
				const data =
					response && response.data ? response.data : response;
				if ( data && data.pending ) {
					closeModal();
					setPending( offer );
					return;
				}

				showModalError( container, null );
				setLoading( button, false );
			} )
			.catch( function ( error ) {
				showModalError(
					container,
					error && error.message ? error.message : null
				);
				setLoading( button, false );
			} );

		return true;
	}

	function refreshStatus( offer ) {
		if (
			! window.ShipBGRestClient ||
			'1' !== offer.getAttribute( 'data-can-submit' )
		) {
			return;
		}

		window.ShipBGRestClient.get( 'concierge' )
			.then( function ( response ) {
				const data =
					response && response.data ? response.data : response;
				if ( data && data.pending ) {
					hideOffer( offer );
				}
			} )
			.catch( function () {} );
	}

	function bindOffer( offer ) {
		const button = offer.querySelector( '[data-shipbg-concierge-submit]' );

		refreshStatus( offer );

		if ( ! button ) {
			return;
		}

		button.addEventListener( 'click', function () {
			if ( '1' !== offer.getAttribute( 'data-can-submit' ) ) {
				showError( offer, null );
				return;
			}

			const modalId = offer.getAttribute( 'data-modal-id' );

			$( document.body )
				.off( 'wc_backbone_modal_response.shipbgConcierge' )
				.on(
					'wc_backbone_modal_response.shipbgConcierge',
					function ( e, target, postedData ) {
						if ( target !== modalId ) {
							return;
						}

						if ( submitRequest( offer, postedData || {} ) ) {
							$( document.body ).off(
								'wc_backbone_modal_response.shipbgConcierge'
							);
						}
					}
				);

			openModal( offer );
		} );
	}

	function escapeHtml( value ) {
		return String( value )
			.replace( /&/g, '&amp;' )
			.replace( /</g, '&lt;' )
			.replace( />/g, '&gt;' )
			.replace( /"/g, '&quot;' )
			.replace( /'/g, '&#039;' );
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		document
			.querySelectorAll( '[data-shipbg-concierge-offer]' )
			.forEach( bindOffer );
	} );
} )();
