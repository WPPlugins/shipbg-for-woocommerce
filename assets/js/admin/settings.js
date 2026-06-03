/**
 * ShipBG Admin Settings
 *
 * Handles API connect/disconnect via WP REST endpoints.
 *
 * @package ShipBG\WooCommerce
 */

( function () {
	'use strict';

	/**
	 * @type {{restUrl: string, nonce: string, isConnected: boolean, i18n: Object}}
	 */
	var config = window.shipbgSettings || {};

	/**
	 * Show an inline notice inside the connection panel.
	 *
	 * @param {string} message Notice text.
	 * @param {string} type    'success', 'error', or 'info'.
	 */
	function showNotice( message, type ) {
		var el = document.getElementById( 'shipbg-connection-notice' );
		if ( ! el ) {
			return;
		}

		el.className = 'notice inline notice-' + type;
		el.innerHTML = '<p>' + message + '</p>';
		el.style.display = '';
	}

	/**
	 * Hide the inline notice.
	 */
	function hideNotice() {
		var el = document.getElementById( 'shipbg-connection-notice' );
		if ( el ) {
			el.style.display = 'none';
		}
	}

	/**
	 * Set the loading state of a button.
	 *
	 * @param {HTMLButtonElement} button  The button element.
	 * @param {boolean}          loading Whether to show loading state.
	 * @param {string}           text    Text to display while loading.
	 */
	function setLoading( button, loading, text ) {
		if ( ! button ) {
			return;
		}

		button.disabled = loading;

		if ( loading ) {
			button.dataset.originalText = button.textContent;
			button.textContent = text;
		} else if ( button.dataset.originalText ) {
			button.textContent = button.dataset.originalText;
		}
	}

	/**
	 * Handle the Connect button click — opens a popup OAuth-like flow.
	 */
	function handleConnect() {
		var button = document.getElementById( 'shipbg-connect' );
		if ( ! button ) {
			return;
		}

		setLoading( button, true, config.i18n.connecting );
		hideNotice();

		fetch( config.connectStartUrl, {
			method: 'POST',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': config.nonce,
			},
			credentials: 'same-origin',
		} )
			.then( function ( r ) {
				return r.json().then( function ( d ) {
					return { ok: r.ok, data: d };
				} );
			} )
			.then( function ( result ) {
				if ( ! result.ok || ! result.data.success ) {
					setLoading( button, false );
					showNotice( ( result.data && result.data.message ) || config.i18n.error, 'error' );
					return;
				}

				var authorizeUrl = result.data.data.authorize_url;
				var popup = window.open( authorizeUrl, 'shipbg_connect', 'width=520,height=620,scrollbars=yes' );

				if ( ! popup || popup.closed ) {
					setLoading( button, false );
					showNotice( config.i18n.popupBlocked.replace( '%s', authorizeUrl ), 'error' );
					return;
				}

				showNotice( config.i18n.openingPopup, 'info' );

				var poll = setInterval( function () {
					if ( window.shipbgConnectSuccess ) {
						clearInterval( poll );
						window.shipbgConnectSuccess = false;
						setLoading( button, false );
						showNotice( config.i18n.connected, 'success' );
						setTimeout( function () {
							window.location.reload();
						}, 800 );
						return;
					}

					if ( window.shipbgConnectError ) {
						clearInterval( poll );
						var err = window.shipbgConnectError;
						window.shipbgConnectError = null;
						setLoading( button, false );
						showNotice( err || config.i18n.error, 'error' );
						return;
					}

					if ( popup.closed ) {
						clearInterval( poll );
						setLoading( button, false );
						if ( ! window.shipbgConnectSuccess ) {
							showNotice( config.i18n.cancelled, 'info' );
						}
					}
				}, 400 );
			} )
			.catch( function () {
				setLoading( button, false );
				showNotice( config.i18n.error, 'error' );
			} );
	}

	/**
	 * Handle the Disconnect button click.
	 */
	function handleDisconnect() {
		var button = document.getElementById( 'shipbg-disconnect' );

		if ( ! button ) {
			return;
		}

		hideNotice();
		setLoading( button, true, config.i18n.disconnecting );

		fetch( config.restUrl + 'disconnect', {
			method: 'POST',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': config.nonce,
			},
			credentials: 'same-origin',
		} )
			.then( function ( response ) {
				return response.json().then( function ( data ) {
					return { ok: response.ok, data: data };
				} );
			} )
			.then( function ( result ) {
				setLoading( button, false );

				if ( result.ok && result.data.success ) {
					showNotice( result.data.data.message || config.i18n.disconnected, 'success' );
					setTimeout( function () {
						window.location.reload();
					}, 800 );
				} else {
					var msg = ( result.data && result.data.message ) ? result.data.message : config.i18n.error;
					showNotice( msg, 'error' );
				}
			} )
			.catch( function () {
				setLoading( button, false );
				showNotice( config.i18n.error, 'error' );
			} );
	}

	/**
	 * Handle the Test Connection button click.
	 */
	function handleTestConnection() {
		var button = document.getElementById( 'shipbg-test-connection' );
		var statusEl = document.getElementById( 'shipbg-test-status' );
		var apiUrlInput = document.getElementById( 'shipbg_api_url' );

		if ( ! button || ! apiUrlInput ) {
			return;
		}

		var apiUrl = apiUrlInput.value.trim();
		if ( ! apiUrl ) {
			if ( statusEl ) {
				statusEl.textContent = 'Please enter an API URL first.';
				statusEl.className = 'shipbg-test-status shipbg-test-status--error';
			}
			return;
		}

		button.disabled = true;
		if ( statusEl ) {
			statusEl.textContent = 'Testing...';
			statusEl.className = 'shipbg-test-status shipbg-test-status--testing';
		}

		fetch( config.restUrl + 'health?api_url=' + encodeURIComponent( apiUrl ), {
			method: 'GET',
			headers: {
				'X-WP-Nonce': config.nonce,
			},
			credentials: 'same-origin',
		} )
			.then( function ( response ) {
				return response.json().then( function ( data ) {
					return { ok: response.ok, data: data };
				} );
			} )
			.then( function ( result ) {
				button.disabled = false;

				if ( result.ok && result.data.success && result.data.data.reachable ) {
					if ( statusEl ) {
						statusEl.textContent = 'Connection successful!';
						statusEl.className = 'shipbg-test-status shipbg-test-status--success';
					}
				} else {
					var msg = ( result.data && result.data.message ) ? result.data.message : 'Could not reach API.';
					if ( statusEl ) {
						statusEl.textContent = msg;
						statusEl.className = 'shipbg-test-status shipbg-test-status--error';
					}
				}
			} )
			.catch( function () {
				button.disabled = false;
				if ( statusEl ) {
					statusEl.textContent = 'Connection failed.';
					statusEl.className = 'shipbg-test-status shipbg-test-status--error';
				}
			} );
	}

	/**
	 * Initialize event listeners.
	 */
	function init() {
		var connectBtn = document.getElementById( 'shipbg-connect' );
		var disconnectBtn = document.getElementById( 'shipbg-disconnect' );
		var testBtn = document.getElementById( 'shipbg-test-connection' );

		if ( connectBtn ) {
			connectBtn.addEventListener( 'click', handleConnect );
		}

		if ( disconnectBtn ) {
			disconnectBtn.addEventListener( 'click', handleDisconnect );
		}

		if ( testBtn ) {
			testBtn.addEventListener( 'click', handleTestConnection );
		}


	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
