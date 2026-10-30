( function () {
	'use strict';

	const copy = window.shipbgCheckoutRecording;
	const mounted = new WeakSet();

	function mount( root ) {
		root.querySelectorAll( '[data-shipbg-recording]' ).forEach( function ( player ) {
			if ( mounted.has( player ) ) { return; }
			mounted.add( player );
			const video = player.querySelector( 'video' );
			const play = player.querySelector( '.shipbg-recording-play' );
			const action = play.querySelector( '[data-recording-action]' );
			const status = player.querySelector( '.shipbg-recording-status' );

			function message( text ) {
				status.textContent = text;
				status.hidden = ! text;
			}

			function showPlay( label ) {
				play.hidden = false;
				play.disabled = false;
				action.textContent = label;
				play.setAttribute( 'aria-label', label + ': ' + video.getAttribute( 'aria-label' ) );
			}

			function failed() {
				if ( ! video.getAttribute( 'src' ) ) { return; }
				message( copy.error );
				showPlay( copy.play );
			}

			play.addEventListener( 'click', async function () {
				const src = video.dataset.recordingSrc;
				play.disabled = true;
				message( copy.loading );
				if ( ! video.getAttribute( 'src' ) ) { video.src = src; }
				if ( video.error ) { video.load(); }
				if ( video.ended ) { video.currentTime = 0; }
				video.muted = true;
				video.controls = true;
				try {
					await video.play();
					video.tabIndex = 0;
					video.focus( { preventScroll: true } );
				} catch ( error ) {
					if ( video.getAttribute( 'src' ) === src ) { failed(); }
				}
			} );
			video.addEventListener( 'playing', function () {
				player.classList.add( 'is-started' );
				play.hidden = true;
				message( '' );
			} );
			video.addEventListener( 'ended', function () { showPlay( copy.replay ); } );
			video.addEventListener( 'error', failed );
			player.querySelectorAll( '[data-recording-poster]' ).forEach( function ( choice ) {
				choice.addEventListener( 'click', function () {
					if ( choice.getAttribute( 'aria-pressed' ) === 'true' ) { return; }
					video.pause();
					video.removeAttribute( 'src' );
					video.load();
					video.dataset.recordingSrc = choice.dataset.recordingSrc;
					video.poster = choice.dataset.recordingPoster;
					video.setAttribute( 'aria-label', choice.dataset.recordingName );
					video.tabIndex = -1;
					video.controls = false;
					player.classList.remove( 'is-started' );
					player.querySelectorAll( '[data-recording-poster]' ).forEach( function ( button ) {
						button.setAttribute( 'aria-pressed', String( button === choice ) );
					} );
					message( '' );
					showPlay( copy.play );
				} );
			} );
		} );
	}

	window.matchMedia( '(prefers-reduced-motion: reduce)' ).addEventListener( 'change', function ( event ) {
		if ( event.matches ) {
			document.querySelectorAll( '[data-shipbg-recording] video' ).forEach( function ( video ) { video.pause(); } );
		}
	} );
	window.ShipBGCheckoutRecording = { mount: mount };
} )();
