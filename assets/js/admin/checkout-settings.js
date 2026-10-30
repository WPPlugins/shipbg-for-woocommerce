( function ( $ ) {
	'use strict';

	var copy = window.shipbgCheckoutExperience;

	function mount( element, onStateChange ) {
		window.ShipBGCheckoutRecording.mount( element );
		var $root = $( element );
		var $choices = $root.find( '#shipbg-checkout-choices' );
		var $status = $root.find( '#shipbg-checkout-status' );
		var $error = $root.find( '#shipbg-checkout-error' );
		var state;
		var busy = false;
		var ready = false;

		function showAppearance( appearance ) {
			state = appearance;
			$choices.prop( 'hidden', false );
			$root.toggleClass( 'is-blocks-store', state.blocks ).toggleClass( 'is-classic-store', ! state.blocks );
			$choices.find( '.shipbg-checkout-choice' ).each( function () {
				$( this ).prop( { checked: ! state.blocks && $( this ).data( 'mode' ) === state.mode, disabled: state.blocks } );
			} );
			$( '#shipbg_address_delivery_label, #shipbg_pickup_point_label' ).closest( 'tr' ).toggle( ! state.blocks && state.mode !== 'optimized' );
		}

		async function perform( operation, $trigger ) {
			if ( busy ) { return; }
			busy = true;
			$error.empty().prop( 'hidden', true );
			$root.attr( 'aria-busy', 'true' );
			$choices.find( 'input' ).prop( 'disabled', true );
			var $spinner = $trigger ? $trigger.next( '.shipbg-save-spinner' ).addClass( 'is-active' ) : $();
			if ( onStateChange ) { onStateChange( { busy: busy, ready: ready } ); }
			try {
				var res = await operation();
				if ( ! res.success || ! res.data ) { throw new Error( 'Checkout appearance response has no data' ); }
				showAppearance( res.data );
				ready = true;
			} catch ( error ) {
				if ( state ) { showAppearance( state ); }
				window.ShipBGProblem.render( $error[0], error, { retry: function () { perform( operation, $trigger ); } } );
			} finally {
				busy = false;
				$status.text( '' );
				$spinner.removeClass( 'is-active' );
				$root.removeAttr( 'aria-busy' );
				$choices.find( 'input' ).prop( 'disabled', Boolean( state && state.blocks ) );
				if ( onStateChange ) { onStateChange( { busy: busy, ready: ready } ); }
			}
		}

		$choices.off( '.shipbgappearance' ).on( 'input.shipbgappearance', '.shipbg-checkout-choice', function ( event ) {
			event.stopPropagation();
		} ).on( 'click.shipbgappearance', '.shipbg-checkout-card', function ( event ) {
			// The whole card selects its view; the radio's own label, the player and the Office/Address switch keep their own clicks.
			if ( $( event.target ).closest( 'label, button, a, input, video[controls]' ).length ) { return; }
			var radio = this.querySelector( '.shipbg-checkout-choice' );
			if ( radio && ! radio.disabled && ! radio.checked ) { radio.click(); }
		} ).on( 'change.shipbgappearance', '.shipbg-checkout-choice', function ( event ) {
			event.stopPropagation();
			var $choice = $( this );
			if ( ! state || state.blocks || state.mode === $choice.data( 'mode' ) ) { return; }
			var hadFocus = document.activeElement === this;
			perform( function () {
				return window.ShipBGRestClient.post( 'wizard/checkout-mode?_locale=user', { mode: $choice.data( 'mode' ) } );
			}, $choice ).then( function () {
				if ( hadFocus && document.activeElement === document.body ) { $choice.trigger( 'focus' ); }
			} );
		} );
		$status.text( copy.loading );
		perform( function () { return window.ShipBGRestClient.get( 'wizard/checkout-mode', { _locale: 'user' } ); } );
	}

	window.ShipBGCheckoutExperience = { mount: mount };
	$( function () {
		$( '[data-shipbg-checkout-auto] .shipbg-checkout-experience' ).each( function () { mount( this ); } );
	} );
} )( window.jQuery );
