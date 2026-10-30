( function ( $ ) {
	'use strict';

	var config = window.shipbgWizard || {};

	var currentStep = 1;
	var totalSteps = 6;
	var hubCarriers = [];
	var hubCarriersLoaded = false;
	var carrierLoop = null;
	var hubLoading = false;
	var flowScope = window.location.pathname + window.location.search;
	var flowRestoring = false;
	var flowPending = null;
	var flowLoops = new Map();

	function flowEntry( state ) {
		return state && state.shipbgScreen && state.shipbgScreen.scope === flowScope ? state.shipbgScreen : null;
	}

	function flowLocationEntry() {
		var params = new URLSearchParams( window.location.hash.slice( 1 ) );
		if ( ! params.has( 'shipbg' ) ) { return null; }
		return { scope: flowScope, index: Number( params.get( 'depth' ) ), route: {
			page: params.has( 'page' ) ? Number( params.get( 'page' ) ) : null,
			carrier: params.get( 'carrier' ), screen: params.get( 'shipbg' ),
			group: params.get( 'group' ), environment: params.get( 'environment' )
		} };
	}

	function writeFlowEntry( entry, push ) {
		var url = new URL( window.location.href );
		var params = new URLSearchParams( { shipbg: entry.route.screen, depth: entry.index } );
		[ 'page', 'carrier', 'group', 'environment' ].forEach( function ( key ) {
			if ( entry.route[ key ] !== null ) { params.set( key, entry.route[ key ] ); }
		} );
		url.hash = params.toString();
		window.history[ push ? 'pushState' : 'replaceState' ]( Object.assign( {}, window.history.state, { shipbgScreen: entry } ), '', url );
	}

	function flowRoute() {
		var route = { page: currentStep, carrier: null, screen: 'wizard', group: null, environment: null };
		if ( carrierLoop && $( '#shipbg-carrier-loop' ).is( ':visible' ) ) {
			route.carrier = carrierLoop.carrier;
			route.screen = $( '#shipbg-carrier-loop > .shipbg-screen-layer' ).last().attr( 'data-step' );
			route.environment = carrierLoop.doc.environment;
			flowLoops.set( route.carrier, carrierLoop );
		}
		return route;
	}

	function rememberFlowScreen() {
		var route = flowRoute();
		if ( flowRestoring || flowPending ) { return; }
		var previous = flowEntry( window.history.state );
		if ( previous && JSON.stringify( previous.route ) === JSON.stringify( route ) ) { return; }
		// History contains routing only; credentials and form values stay out of browser storage.
		var entry = { scope: flowScope, index: previous ? previous.index + 1 : 0, route: route };
		writeFlowEntry( entry, !! previous );
	}

	function queueFlowNavigation() {
		if ( flowPending ) { window.setTimeout( restoreFlowNavigation, 0 ); }
	}

	function backInFlow() {
		if ( flowRestoring || flowPending ) { return true; }
		var entry = flowEntry( window.history.state );
		if ( ! entry || entry.index === 0 ) { return false; }
		window.history.back();
		return true;
	}

	async function restoreFlowNavigation() {
		if ( ! flowPending || flowRestoring || hubLoading || ( carrierLoop && ( carrierLoop.busy || carrierLoop.settingsWrites ) ) ) { return; }
		var entry = flowPending;
		flowPending = null;
		flowRestoring = true;
		var finish = wizardFeedback( $( '#shipbg-carrier-loop' ) );
		try {
			var route = entry.route;
			if ( config.carriersOnly ) { route.page = 2; }
			if ( config.isConnected && route.page === 1 ) { route.page = 2; }
			if ( ! route.carrier ) {
				if ( route.page !== 2 ) {
					carrierLoop = null;
					$( '#shipbg-wizard' ).removeClass( 'is-in-carrier-loop' );
					$( '.shipbg-wizard-nav' ).show();
				}
				await showStep( route.page );
				return;
			}
			currentStep = route.page;
			$( '.shipbg-wizard-step' ).hide();
			$( '#shipbg-step-' + currentStep ).show();
			var loop = flowLoops.get( route.carrier ) || { carrier: route.carrier, doc: null, busy: false, screen: 0, current: null };
			carrierLoop = loop;
			// The server decides what each screen contains; history only restores which one, and never saves.
			var doc = await loadCarrierDocument( route.carrier, route.environment || undefined );
			if ( route.screen === 'summary' ) { await renderCarrierRecap( doc ); }
			else { await v1ShowQuestion( doc, route.screen ); }
		} catch ( error ) {
			var $error = $( '#shipbg-loop-error' );
			if ( ! $error.length ) { $error = $( '<div>', { class: 'shipbg-request-error', role: 'alert' } ).appendTo( '#shipbg-carrier-hub' ); }
			showProblem( $error, error, { retry: function () { flowPending = entry; restoreFlowNavigation(); } } );
		} finally {
			finish();
			if ( ! flowPending ) { writeFlowEntry( entry, false ); }
			flowRestoring = false;
			queueFlowNavigation();
		}
	}

	function init() {
		if ( ! $( '#shipbg-wizard' ).length ) { return; }
		var resume = flowEntry( window.history.state ) || flowLocationEntry();
		// A successful Connect reload starts at carriers, even with the old connection screen in history.
		if ( resume && config.isConnected && resume.route.page === 1 ) { resume = null; }
		var navigation = window.performance.getEntriesByType( 'navigation' )[0];
		if ( resume && navigation && navigation.type === 'navigate' ) { resume.index = 0; }
		flowRestoring = !! resume;
		if ( resume ) { config.setupCarrier = ''; }
		window.addEventListener( 'popstate', function ( event ) {
			var entry = flowEntry( event.state ) || flowLocationEntry();
			if ( entry ) { flowPending = entry; restoreFlowNavigation(); }
		} );
		function ready() {
			flowRestoring = false;
			if ( resume ) { flowPending = resume; restoreFlowNavigation(); }
			else { rememberFlowScreen(); }
			document.getElementById( 'shipbg-wizard' ).dataset.screenReady = 'true';
			window.dispatchEvent( new Event( 'shipbg:screen-ready' ) );
		}
		currentStep = Number( $( '#shipbg-wizard' ).data( 'step' ) );

		bindNav();
		updateStepIndicator( currentStep );
		updateNav();
		Promise.resolve( renderStep( currentStep ) ).then( ready );
	}

	function bindNav() {
		$( '#shipbg-wizard-next' ).on( 'click', handleNext );
		$( '#shipbg-wizard-back' ).on( 'click', handleBack );
	}

	function showStep( step ) {
		$( '.shipbg-wizard-step' ).hide();
		$( '#shipbg-step-' + step ).show();
		// The stylesheet widens the progress row with the wider step 5 card.
		$( '#shipbg-wizard' ).attr( 'data-step', step );
		updateStepIndicator( step );
		currentStep = step;
		updateNav();
		var rendering = renderStep( step );
		enterWizardScreen( $( '#shipbg-step-' + step ) );
		if ( step !== 2 ) { rememberFlowScreen(); }
		return rendering;
	}

	function updateStepIndicator( step ) {
		var steps = $( '#shipbg-wizard' ).data( 'progress-steps' );
		var keys = Object.keys( steps );
		setWizardProgress( { label: steps[ step ], current: keys.indexOf( String( step ) ) + 1, total: keys.length } );
	}

	function setWizardProgress( progress ) {
		if ( config.carriersOnly ) { return; }
		$( '#shipbg-progress-context' ).text( progress.label + ' · ' + progress.current + '/' + progress.total );
		$( '#shipbg-progress-bar' ).attr( {
			max: progress.total, value: progress.current,
			'aria-valuemin': 0, 'aria-valuemax': progress.total, 'aria-valuenow': progress.current,
			'aria-valuetext': config.i18n.hubScreenProgress.replace( '%1$s', function () { return progress.label; } ).replace( '%2$d', progress.current ).replace( '%3$d', progress.total )
		} );
	}

	function updateNav() {
		if ( config.carriersOnly ) {
			$( '.shipbg-wizard-progress' ).prop( 'hidden', ! carrierLoop );
			$( '#shipbg-wizard-back' ).prop( 'disabled', ! carrierLoop );
			return;
		}
		var firstStep = Number( Object.keys( $( '#shipbg-wizard' ).data( 'progress-steps' ) )[0] );
		var atStart = ! carrierLoop && currentStep === firstStep;
		$( '#shipbg-wizard-back' ).css( 'visibility', atStart ? 'hidden' : '' ).prop( 'disabled', atStart );
		$( '#shipbg-wizard-next' ).toggle( currentStep < totalSteps );
		refreshNextButton();
	}

	function refreshNextButton() {
		var $next = $( '#shipbg-wizard-next' );
		$next.prop( 'hidden', currentStep === 1 && ! config.isConnected ).toggle( currentStep < totalSteps && !( currentStep === 1 && ! config.isConnected ) );
		if ( currentStep === 2 ) {
			$next.text( config.i18n.hubContinue ).prop( 'disabled', hubLoading || ! hubCarriers.some( hubConfigured ) ).attr( 'title', config.i18n.hubRequired );
			return;
		}
		$next.prop( 'disabled', false ).removeAttr( 'title' );
	}

	function handleNext() {
		if ( currentStep === 2 ) {
			if ( hubLoading || carrierLoop || ! hubCarriers.some( hubConfigured ) ) {
				return;
			}
			showStep( 5 );
			return;
		}
		if ( currentStep === 1 && ! config.isConnected ) {
			return;
		}
		if ( currentStep < totalSteps ) {
			showStep( currentStep + 1 );
		}
	}

	function handleBack() {
		if ( hubLoading || ( carrierLoop && carrierLoop.busy ) ) { return; }
		if ( backInFlow() ) { return; }
		if ( carrierLoop ) { v1GoBack(); return; }
		var steps = Object.keys( $( '#shipbg-wizard' ).data( 'progress-steps' ) );
		var index = steps.indexOf( String( currentStep ) );
		if ( index > 0 ) { showStep( Number( steps[ index - 1 ] ) ); }
	}

	function renderStep( step ) {
		switch ( step ) {
			case 2:
				return renderCarrierHub();
			case 5:
				renderStep5();
				break;
			case 6:
				renderStep6();
				break;
		}
	}

	// Hub rows are onboarding.carrier.v1 list items: { carrier, readiness, resume }.
	function hubConfigured( item ) {
		return [ 'live', 'test' ].indexOf( item.readiness.status ) !== -1;
	}

	function carrierStatusLabel( item ) {
		return item.readiness.label;
	}

	async function onboardingRequest( method, path, payload, query ) {
		var route = 'onboarding/' + path;
		var data = payload;
		if ( method === 'GET' ) {
			data = {};
			Object.keys( query || {} ).forEach( function ( key ) {
				if ( query[ key ] !== '' && query[ key ] != null ) { data[ key ] = query[ key ]; }
			} );
		}
		if ( data && ! Object.keys( data ).length && method === 'GET' ) { data = undefined; }
		var client = window.ShipBGRestClient;
		var request = { GET: client.get, POST: client.post, PUT: client.put, PATCH: client.patch }[ method ];
		// The connection check changes nothing, so the carrier list stays as it was.
		if ( method !== 'GET' && ! /\/check$/.test( route ) ) {
			hubCarriersLoaded = false;
		}
		return ( await request( route, data ) ).data;
	}

	function hubButton( text, callback, primary ) {
		return $( '<button>', { type: 'button', class: primary ? 'button button-primary button-large' : 'button', text: text } ).on( 'click', callback );
	}

	async function loadHubCarriers() {
		if ( ! hubCarriersLoaded ) {
			hubCarriers = await onboardingRequest( 'GET', 'v1/carriers' );
			hubCarriersLoaded = true;
		}
		return hubCarriers;
	}

	var wizardTrigger = null;
	var feedbackSelector = '#shipbg-carrier-hub button, #shipbg-carrier-loop button, #shipbg-step-5 button, #shipbg-wizard-back';
	document.addEventListener( 'pointerdown', function ( event ) {
		var button = event.target.closest( feedbackSelector );
		if ( button && ! button.disabled ) {
			wizardTrigger = button;
			button.classList.add( 'is-pressed' );
		}
	}, true );
	[ 'pointerup', 'pointercancel' ].forEach( function ( type ) {
		document.addEventListener( type, function () {
			$( feedbackSelector ).removeClass( 'is-pressed' );
		}, true );
	} );
	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( feedbackSelector );
		if ( button && ! button.disabled ) {
			wizardTrigger = button;
		}
	}, true );

	function wizardFeedback( $scope, $trigger ) {
		if ( ! $trigger ) {
			$trigger = wizardTrigger && ( $scope[0].contains( wizardTrigger ) || wizardTrigger.id === 'shipbg-wizard-back' ) ? $( wizardTrigger ) : $scope.find( 'button[type="submit"]' ).first();
		}
		return carrierFeedback( $scope, $trigger );
	}

	function nativeCarrierActions( $root ) {
		$root.find( 'button[type="submit"], button.shipbg-loop-choice, button.shipbg-check-connection' ).each( function () {
			if ( $( this ).parent().hasClass( 'shipbg-action-control' ) ) { return; }
			$( this ).wrap( '<span class="shipbg-action-control"></span>' ).after( $( '<span>', { class: 'spinner shipbg-save-spinner', 'aria-hidden': 'true' } ) );
		} );
	}

	function carrierFeedback( $scope, $trigger ) {
		var $controls = $scope.find( 'button:enabled, input:enabled, select:enabled, textarea:enabled' ).add( '#shipbg-wizard-back:enabled' ).prop( 'disabled', true );
		var $spinner = $trigger.next( '.shipbg-save-spinner' );
		var temporary = ! $spinner.length;
		if ( temporary ) { $spinner = $( '<span>', { class: 'spinner shipbg-save-spinner', 'aria-hidden': 'true' } ).insertAfter( $trigger ); }
		$scope.attr( 'aria-busy', 'true' );
		$trigger.addClass( 'shipbg-control-saving' ).attr( 'aria-busy', 'true' );
		$spinner.addClass( 'is-active' );
		return function () {
			$spinner.removeClass( 'is-active' );
			if ( temporary ) { $spinner.remove(); }
			$trigger.removeClass( 'shipbg-control-saving is-pressed' ).removeAttr( 'aria-busy' );
			$controls.prop( 'disabled', false );
			$scope.removeAttr( 'aria-busy' );
			queueFlowNavigation();
		};
	}

	function enterWizardScreen( $root ) {
		wizardTrigger = null;
		var heading = $root.find( 'h2' )[0];
		if ( heading ) {
			heading.setAttribute( 'tabindex', '-1' );
			heading.focus( { preventScroll: true } );
		}
	}

	async function commitCarrierScreen( $next ) {
		nativeCarrierActions( $next );
		var $host = $( '#shipbg-carrier-loop' );
		var $previous = $host.children( '.shipbg-screen-layer' );
		var previousHeight = $host.outerHeight();
		var previousScroll = window.scrollY;
		$( '#shipbg-wizard' ).addClass( 'is-in-carrier-loop' );
		$( '#shipbg-carrier-hub, .shipbg-wizard-nav' ).hide();
		$host.prop( 'hidden', false );
		$previous.attr( { 'aria-hidden': 'true', inert: '' } ).find( '[id]' ).removeAttr( 'id' );
		$next.attr( 'inert', '' );
		if ( $previous.length ) {
			$host.css( { height: previousHeight, minHeight: 0, overflow: 'hidden' } );
		}
		$host.append( $next );
		setWizardProgress( $next.data( 'progress' ) );
		updateNav();
		if ( $previous.length && ! window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches ) {
			var targetHeight = $next.outerHeight( true );
			var targetScroll = Math.min( previousScroll, Math.max( 0, document.documentElement.scrollHeight - previousHeight + targetHeight - window.innerHeight ), Math.max( 0, $next.find( 'h2' ).offset().top - 64 ) );
			var timing = { duration: 180, easing: 'ease-in-out', fill: 'forwards' };
			var animations = [
				$previous[0].animate( [ { opacity: 1 }, { opacity: 0 } ], timing ),
				$next[0].animate( [ { opacity: 0 }, { opacity: 1 } ], timing ),
				$host[0].animate( [ { height: previousHeight + 'px' }, { height: targetHeight + 'px' } ], timing )
			];
			var scrollFrame;
			var followHeight = function () {
				var progress = animations[2].effect.getComputedTiming().progress;
				window.scrollTo( 0, previousScroll + ( targetScroll - previousScroll ) * progress );
				scrollFrame = window.requestAnimationFrame( followHeight );
			};
			if ( targetScroll !== previousScroll ) { followHeight(); }
			await Promise.all( animations.map( function ( animation ) { return animation.finished; } ) );
			window.cancelAnimationFrame( scrollFrame );
			$previous.remove();
			$host.css( { height: '', minHeight: '', overflow: '' } );
			animations.forEach( function ( animation ) { animation.cancel(); } );
			if ( targetScroll !== previousScroll ) { window.scrollTo( 0, targetScroll ); }
		} else {
			$previous.remove();
			$host.css( { height: '', minHeight: '', overflow: '' } );
		}
		$next.removeAttr( 'inert' );
		enterWizardScreen( $next );
		rememberFlowScreen();
		queueFlowNavigation();
	}

	async function renderCarrierHub() {
		if ( hubLoading ) {
			return;
		}
		hubLoading = true;
		var finish = wizardFeedback( $( '#shipbg-wizard' ) );
		var $list = $( '#shipbg-carrier-selection' ).attr( 'aria-busy', 'true' );
		try {
			await loadHubCarriers();
			$( '#shipbg-carrier-hub .shipbg-request-error' ).remove();
			carrierLoop = null;
			$( '#shipbg-wizard' ).removeClass( 'is-in-carrier-loop' );
			$( '#shipbg-carrier-loop' ).prop( 'hidden', true ).empty().css( { height: '', minHeight: '', overflow: '' } );
			$( '#shipbg-carrier-hub, .shipbg-wizard-nav' ).show();
			updateStepIndicator( currentStep );
			updateNav();
			$list.empty();
			hubCarriers.forEach( function ( item ) {
				var id = item.carrier.id;
				var comingSoon = item.carrier.coming_soon;
				var $row = $( '<button>', { class: 'shipbg-hub-row', type: 'button', disabled: comingSoon } );
				$row.append( $( '<img>', { src: config.carrierImagesUrl + encodeURIComponent( id ) + '.png', alt: '', class: 'shipbg-hub-logo', 'data-carrier': id } ) );
				$row.append( $( '<strong>', { text: item.carrier.name, class: 'shipbg-hub-name' } ) );
				$row.append( $( '<span>', { class: 'shipbg-hub-status', text: comingSoon ? config.i18n.hubSoon : carrierStatusLabel( item ) } ) );
				if ( ! comingSoon ) {
					$row.append( $( '<span>', { class: 'shipbg-hub-chevron', text: '›', 'aria-hidden': 'true' } ) );
					$row.on( 'click', function () { openCarrierLoop( item ); } );
				}
				$list.append( $row );
			} );
			$( '#shipbg-carrier-selection-error' ).text( config.i18n.hubRequired ).toggle( ! hubCarriers.some( hubConfigured ) );
			enterWizardScreen( $( '#shipbg-carrier-hub' ) );
			rememberFlowScreen();
		} catch ( error ) {
			var $errorRoot = carrierLoop ? $( '#shipbg-carrier-loop' ) : $list;
			$list.children( 'p, .shipbg-onboarding-skeleton' ).remove();
			$errorRoot.find( '.shipbg-request-error' ).remove();
			var $hubError = $( '<div>', { class: 'shipbg-request-error', role: 'alert' } ).appendTo( $errorRoot );
			showProblem( $hubError, error, { retry: renderCarrierHub } );
		} finally {
			finish();
			hubLoading = false;
			$list.attr( 'aria-busy', 'false' );
			updateNav();
		}
		if ( config.setupCarrier ) {
			var requested = config.setupCarrier;
			config.setupCarrier = '';
			var item = hubCarriers.find( function ( candidate ) { return candidate.carrier.id === requested && ! candidate.carrier.coming_soon; } );
			if ( item ) { await openCarrierLoop( item ); }
		}
	}

	async function openCarrierLoop( item ) {
		if ( hubLoading ) {
			return;
		}
		hubLoading = true;
		var finish = wizardFeedback( $( '#shipbg-wizard' ) );
		var loop = { carrier: item.carrier.id, doc: null, busy: true, screen: 0, current: null };
		try {
			var doc = await loadCarrierDocument( loop.carrier );
			carrierLoop = loop;
			$( '#shipbg-carrier-hub .shipbg-request-error' ).remove();
			// The backend names where to resume; a complete carrier opens on its recap.
			if ( doc.flow.resume ) { await v1ShowQuestion( doc, doc.flow.resume ); }
			else { await renderCarrierRecap( doc ); }
		} catch ( error ) {
			carrierLoop = null;
			$( '#shipbg-wizard' ).removeClass( 'is-in-carrier-loop' );
			$( '#shipbg-carrier-loop' ).prop( 'hidden', true );
			$( '#shipbg-carrier-hub, .shipbg-wizard-nav' ).show();
			updateStepIndicator( currentStep );
			updateNav();
			$( '#shipbg-carrier-hub .shipbg-request-error' ).remove();
			var $openError = $( '<div>', { class: 'shipbg-request-error', role: 'alert' } ).appendTo( '#shipbg-carrier-hub' );
			showProblem( $openError, error, { retry: function () { openCarrierLoop( item ); } } );
		} finally {
			loop.busy = false;
			finish();
			hubLoading = false;
			updateNav();
		}
	}

	function loopCountryName( country ) {
		return new Intl.DisplayNames( [ config.locale.replace( '_', '-' ) ], { type: 'region' } ).of( country );
	}

	var choiceDescriptionId = 0;

	function describeCarrierChoice( $control ) {
		var $title = $control.find( '.shipbg-disabled-title' );
		if ( $title.length ) {
			var labels = [ $title.attr( 'id' ) ];
			var $badge = $control.find( '.shipbg-choice-badge' );
			if ( $badge.length ) { labels.push( $badge.attr( 'id' ) ); }
			$control.add( $control.find( 'input' ) ).attr( { 'aria-labelledby': labels.join( ' ' ), 'aria-describedby': $control.find( '.shipbg-choice-reason' ).attr( 'id' ) } );
		}
		return $control;
	}

	// ---- onboarding.carrier.v1: the document drives groups, rows, questions and operations.

	function v1GoBack() {
		var loop = carrierLoop;
		if ( loop.busy ) { return; }
		var doc = loop.doc;
		if ( loop.current === 'summary' ) {
			var last = doc.flow.wizard[ doc.flow.wizard.length - 1 ];
			if ( ! last ) { renderCarrierHub(); } else { v1Open( doc, last.question ); }
			return;
		}
		v1Back( doc, v1Question( doc, loop.current ) )();
	}

	function loadCarrierDocument( carrier, environment ) {
		return onboardingRequest( 'GET', 'v1/carriers/' + encodeURIComponent( carrier ), undefined, environment ? { environment: environment } : undefined );
	}

	// The backend names the environment to disconnect; its account is read from that environment, never guessed.
	function recapAccountId( doc ) {
		var disconnect = doc.carrier.disconnect;
		if ( ! disconnect || disconnect.op !== 'disconnect_environment' ) { return null; }
		var environment = doc.carrier.environments[ disconnect.environment ];
		return environment && environment.connected && environment.account_id ? environment.account_id : null;
	}

	function recapOperation( op, doc, $actions, code ) {
		if ( op.op === 'open_question' ) {
			$actions.append( hubButton( op.label, function () { v1Open( doc, op.question ); } ) );
		} else if ( op.op === 'connect_environment' ) {
			$actions.append( hubButton( op.label, function () { v1Connect( doc, op.environment ); } ) );
		} else if ( op.op === 'refresh_question' ) {
			var $refresh = hubButton( op.label, function () { v1Refresh( doc, op.question ); } ).addClass( 'shipbg-profile-refresh' );
			$refresh.removeClass( 'button' ).addClass( 'button-link' );
			$actions.append( $refresh );
		} else if ( op.op === 'contact_support' ) {
			$actions.append( hubButton( op.label, function () { loopSupport( $actions, code ); } ) );
		} else if ( op.op === 'set_answer' ) {
			$actions.append( hubButton( op.label, function () { v1SetAnswer( doc, op ); } ) );
		} else if ( op.op === 'open_url' && 'string' === typeof op.url && 0 === op.url.indexOf( 'https://' ) ) {
			$actions.append( $( '<a>', { class: 'button-link', text: op.label, href: op.url, target: '_blank', rel: 'noopener noreferrer' } ) );
		} else if ( op.op === 'call' ) {
			$actions.append( $( '<a>', { class: 'button-link', text: op.label, href: 'tel:' + op.phone } ) );
		} else if ( op.op === 'compose_email' ) {
			$actions.append( $( '<a>', { class: 'button-link', text: op.label, href: 'mailto:' + encodeURIComponent( op.email.to ) + '?subject=' + encodeURIComponent( op.email.subject ) + '&body=' + encodeURIComponent( op.email.body ) } ) );
		}
	}

	// The connection in use is checked once when the recap opens: quietly, without disabling the page.
	async function checkRecapConnection( doc, $row, $error, environment ) {
		var $name = $row.find( '.shipbg-conn-name' );
		var $status = $row.find( '.shipbg-check-status' ).text( doc.copy.checking );
		$error.empty().prop( 'hidden', true );
		try {
			await onboardingRequest( 'POST', 'carriers/' + encodeURIComponent( doc.carrier.id ) + '/check', environment ? { environment: environment } : undefined );
			$status.empty();
		} catch ( error ) {
			if ( ! $.contains( document.documentElement, $row[0] ) ) { return; }
			$status.empty();
			$name.text( $name.text().replace( /✓$/, '✗' ) );
			showProblem( $error, error, { doc: doc, retry: function () { checkRecapConnection( doc, $row, $error, environment ); } } );
		}
	}

	function recapEditRow( doc, row ) {
		var edit = hubButton( doc.copy.edit, function () { if ( row.environment ) { v1OpenEnvironment( carrierLoop.doc, row.environment, row.question ); } else { v1Open( carrierLoop.doc, row.question ); } } ).addClass( 'shipbg-summary-edit' ).attr( 'aria-label', doc.copy.edit + ': ' + row.label );
		return edit.removeClass( 'button' ).addClass( 'button-link' );
	}

	// Radio and choice controls render inline as one native select; an option that opens a question opens it.
	async function recapInlineSelect( doc, question, control, $cell ) {
		var options = control.remote ? ( await v1RemoteOptions( doc, question, control, '', {}, {} ) ).options : control.options;
		if ( ! options.length ) { return null; }
		var $input = $( '<select>', { id: 'shipbg-question-' + control.key, name: control.key, required: control.required } ).appendTo( $cell );
		$input.append( $( '<option>', { value: '', disabled: ! control.empty_label, text: control.empty_label || doc.copy.choose } ) );
		options.forEach( function ( option, index ) {
			$input.append( $( '<option>', { value: String( index ), disabled: option.disabled, text: option.label + ( option.disabled && option.disabled_reason ? ' (' + option.disabled_reason + ')' : '' ) } ) );
		} );
		var indexOf = function ( value ) { return options.findIndex( function ( option ) { return value != null && String( option.value ) === String( value ); } ); };
		var restore = function ( value ) { var index = indexOf( value ); $input.prop( 'selectedIndex', index < 0 ? 0 : index + 1 ); };
		restore( control.value );
		// The placeholder is index 0; a disabled selected placeholder reads as null through .val(), so go by index.
		var current = function () { return options[ $input.prop( 'selectedIndex' ) - 1 ]; };
		var saved = control.value;
		$input.on( 'change', function () {
			var option = current();
			if ( option && option.opens ) { restore( saved ); v1Open( carrierLoop.doc, option.opens ); return; }
			saved = option ? option.value : null;
			$cell.trigger( 'shipbg:v1change', [ control.key ] );
		} );
		return v1Restorable( function () { var option = current(); return option ? option.value : null; }, function ( value ) { saved = value; restore( value ); } );
	}

	var recapChecks = [];

	function recapRowOperations( doc, row, $row, empty ) {
		var operations = ( row.operations || [] ).filter( function ( op ) { return row.edit !== 'inline' || op.op === 'refresh_question' || empty || ( op.op === 'open_url' && row.help ); } );
		if ( ! operations.length ) { return $(); }
		var $actions = $( '<span>', { class: 'shipbg-summary-row-actions' } );
		operations.forEach( function ( op ) {
			if ( op.op === 'check_connection' ) {
				var $check = $( '<div>', { class: 'shipbg-loop-error', role: 'alert', tabindex: -1, hidden: true } );
				$actions.append( $check );
				recapChecks.push( function () { checkRecapConnection( doc, $row, $check, op.environment ); } );
			} else if ( op.op === 'refresh_question' ) {
				$actions.append( hubButton( op.label, function () { recapInlineRefresh( doc, op.question, $( this ) ); } ).addClass( 'shipbg-row-refresh' ) );
			} else {
				recapOperation( op, doc, $actions );
			}
		} );
		if ( row.edit === 'inline' ) { $actions.children( 'button' ).removeClass( 'button' ).addClass( 'button-link shipbg-row-link' ); }
		if ( row.environment ) { $actions.children( 'button' ).removeClass( 'button' ).addClass( 'button-link' ); }
		$actions.children( 'a' ).addClass( 'shipbg-row-link' );
		$row.addClass( 'has-row-actions' );
		return $actions;
	}

	function recapInlineActions( $value, $ops ) {
		if ( ! $value.find( 'select' ).length ) { return; }
		$ops.children( '.shipbg-row-refresh' ).each( function () {
			var $refresh = $( this );
			$refresh.attr( { 'aria-label': $refresh.text(), title: $refresh.text() } )
				.removeClass( 'button-link shipbg-row-link' ).addClass( 'button button-small shipbg-inline-refresh' )
				.empty().append( $( '<span>', { class: 'dashicons dashicons-update', 'aria-hidden': 'true' } ) );
			$value.find( 'select' ).after( $refresh );
		} );
	}

	async function recapInlineRefresh( doc, questionId, $trigger ) {
		var loop = carrierLoop;
		if ( loop.busy ) { return; }
		loop.busy = true;
		var finish = carrierFeedback( $( '#shipbg-carrier-loop' ), $trigger );
		var next;
		try { next = await v1Json( 'POST', encodeURIComponent( doc.carrier.id ) + '/questions/' + encodeURIComponent( questionId ) + '/refresh' ); }
		catch ( error ) { v1Failure( doc, error, null, $trigger.closest( '.shipbg-summary-row' ).children( '.shipbg-loop-error' ).last() ); }
		finally { loop.busy = false; finish(); }
		if ( next ) { await renderCarrierRecap( next ); }
	}

	// A save that changed other rows (the shipments mode switches which connection the settings show) redraws the recap.
	function recapChangedElsewhere( before, after, questionId ) {
		var shape = function ( doc ) {
			return JSON.stringify( [ doc.settings_note, doc.groups.map( function ( group ) {
				return group.rows.filter( function ( row ) { return row.question !== questionId; } );
			} ) ] );
		};
		return shape( before ) !== shape( after );
	}

	// edit "inline": the question's single control sits in the value column and saves itself on change.
	async function recapInlineControl( doc, row, $label, $error ) {
		var question = v1Question( doc, row.question );
		var control = question.controls[0];
		var $cell = $( '<span>', { class: 'shipbg-summary-inline shipbg-loop-field', 'data-field-key': control.key } );
		var read;
		try {
			read = [ 'radio', 'choice' ].indexOf( control.type ) !== -1
				? await recapInlineSelect( doc, question, control, $cell )
				: await v1Control( control, $cell, { doc: doc, question: question, readers: {}, $form: $cell, remotes: [], storeInputs: {}, storeAnswers: {}, onPick: function () {} } );
		} catch ( error ) {
			v1Failure( doc, error, null, $error );
			return $( '<span>', { class: 'shipbg-summary-value', text: row.lines[0] } );
		}
		var $input = $cell.removeClass( 'shipbg-settings-checkbox' ).find( '[name]' ).first();
		if ( ! read || ( $input.is( 'select' ) && $input.prop( 'disabled' ) && ! $input.find( 'option:enabled' ).length ) ) {
			var empty = row.empty_state || ( question.empty_state ? question.empty_state.text : doc.copy.no_options );
			return $( '<span>', { class: 'shipbg-summary-value shipbg-summary-empty', text: empty } );
		}
		$input.after( $( '<span>', { class: 'spinner shipbg-save-spinner', 'aria-hidden': 'true' } ) );
		$label.attr( 'for', $input.attr( 'id' ) );
		var saved = read();
		$cell.on( 'shipbg:v1change', async function () {
			var loop = carrierLoop;
			var value = read();
			if ( JSON.stringify( value ) === JSON.stringify( saved ) ) { return; }
			if ( loop.busy || ! $input[0].checkValidity() ) { read.restore( saved ); if ( ! loop.busy ) { $input[0].reportValidity(); } return; }
			loop.busy = true;
			$error.empty().prop( 'hidden', true );
			$cell.find( '.shipbg-field-error' ).remove();
			$input.removeAttr( 'aria-invalid' );
			var finish = carrierFeedback( $cell, $input );
			var redraw = false;
			try {
				var next = await v1Json( 'PUT', encodeURIComponent( doc.carrier.id ) + '/questions/' + encodeURIComponent( question.id ), { values: { [ control.key ]: value } } );
				saved = value;
				redraw = recapChangedElsewhere( loop.doc, next, question.id );
				if ( redraw ) { await renderCarrierRecap( next ); }
				else { loop.doc = next; }
			} catch ( error ) {
				read.restore( saved );
				v1Failure( doc, error, null, $error );
			} finally {
				loop.busy = false;
				finish();
			}
			if ( redraw ) {
				$( '#shipbg-question-' + control.key ).trigger( 'focus' );
				return;
			}
			$input.trigger( 'focus' );
		} );
		return $cell;
	}

	async function renderCarrierRecap( doc ) {
		carrierLoop.doc = doc;
		carrierLoop.current = 'summary';
		carrierLoop.environment = null;
		var $root = $( '<div>', { class: 'shipbg-screen-layer', 'data-step': 'summary' } );
		var total = doc.flow.wizard.length;
		$root.data( 'progress', { label: doc.carrier.name, current: total, total: total } );
		recapChecks = [];
		var $head = $( '<div>', { class: 'shipbg-recap-head' } ).append( $( '<h2>', { tabindex: -1, text: doc.carrier.name } ) ).appendTo( $root );
		if ( doc.toggle ) { $head.append( recapToggle( doc ) ); }
		$root.append( $( '<div>', { id: 'shipbg-loop-error', class: 'shipbg-loop-error', role: 'alert', tabindex: -1, hidden: true } ) );
		var $list = $( '<div>', { class: 'shipbg-loop-summary' } );
		for ( var group of doc.groups ) {
			if ( group.id !== 'connection' && doc.settings_note && ! $list.find( '.shipbg-settings-note' ).length ) {
				$list.append( $( '<p>', { class: 'shipbg-settings-note', text: doc.settings_note } ) );
			}
			var headingId = 'shipbg-summary-group-' + group.id;
			var $group = $( '<section>', { class: 'shipbg-summary-group', 'aria-labelledby': headingId } ).append( $( '<h3>', { id: headingId, text: group.title } ) ).appendTo( $list );
			for ( var row of group.rows ) {
				var inline = row.edit === 'inline';
				var $edit = row.edit === 'open' ? recapEditRow( doc, row ) : $();
				var $row = $( '<div>', { class: 'shipbg-summary-row' } );
				var $label = $( inline ? '<label>' : '<span>', { class: 'shipbg-summary-label', text: row.label } );
				var $value = $( '<span>', { class: 'shipbg-summary-value', text: row.environment ? '' : row.lines[0] } );
				if ( row.environment ) {
					$value.append( $( '<span>', { class: 'shipbg-conn-name', text: row.lines[0] } ) );
					if ( row.badge ) { $value.append( ' ', $( '<span>', { class: 'shipbg-conn-badge', text: '● ' + row.badge } ) ); }
					$value.append( ' ', $( '<span>', { class: 'description shipbg-check-status', role: 'status' } ) );
				}
				var $error = $( '<div>', { class: 'shipbg-loop-error', role: 'alert', tabindex: -1, hidden: true } );
				if ( inline ) {
					$value = await recapInlineControl( doc, row, $label, $error );
					$row.addClass( 'shipbg-summary-row--inline' );
				}
				var $copy = $( '<span>', { class: 'shipbg-summary-copy' } ).append( $label, $value );
				row.lines.slice( 1 ).forEach( function ( line ) { $copy.append( $( '<span>', { class: 'description shipbg-summary-detail', text: line } ) ); } );
				if ( inline && row.help && ! $value.hasClass( 'shipbg-summary-empty' ) ) {
					var helpId = 'shipbg-summary-help-' + row.question;
					$copy.append( $( '<span>', { id: helpId, class: 'description shipbg-summary-help', text: row.help } ) );
					$value.find( '[name]' ).attr( 'aria-describedby', helpId );
				}
				var $ops = recapRowOperations( doc, row, $row, $value.hasClass( 'shipbg-summary-empty' ) );
				if ( inline ) {
					recapInlineActions( $value, $ops );
					if ( $ops.children().length ) { $copy.append( $ops ); }
					$ops = $();
				}
				$group.append( $row.append( $copy, $( '<span>', { class: 'shipbg-summary-buttons' } ).append( $ops, $edit ), $ops.find( '.shipbg-check-result, .shipbg-loop-error' ), $error ) );
			}
		}
		$root.append( $list );
		$root.append( hubButton( config.i18n.hubToCarriers, renderCarrierHub, true ) );
		var account = recapAccountId( doc );
		if ( account ) {
			$root.append( $( '<div>', { class: 'shipbg-settings-disconnect' } ).append( hubButton( config.i18n.settingsDisconnect, function () { showCarrierDisconnect( account ); } ).removeClass( 'button' ).addClass( 'button-link-delete' ) ) );
		}
		await commitCarrierScreen( $root );
		recapChecks.splice( 0 ).forEach( function ( run ) { run(); } );
	}

	// The enabled switch of the carrier header; the backend names its label, state, note and what flipping it does.
	function recapToggle( doc ) {
		var toggle = doc.toggle;
		// A native checkbox with role="switch" keeps keyboard and screen-reader
		// behaviour; WooCommerce's own toggle (woocommerce_admin_styles, as on
		// its payment and shipping-zone lists) draws it.
		var $input = $( '<input>', { type: 'checkbox', role: 'switch', class: 'screen-reader-text', checked: toggle.on } );
		var $track = $( '<span>', { class: 'woocommerce-input-toggle', 'aria-hidden': 'true' } );
		function paint() {
			var on = $input.prop( 'checked' );
			$track.toggleClass( 'woocommerce-input-toggle--enabled', on ).toggleClass( 'woocommerce-input-toggle--disabled', ! on );
		}
		paint();
		$input.on( 'change', async function () {
			paint();
			$track.addClass( 'woocommerce-input-toggle--loading' );
			try {
				await v1SetAnswer( doc, toggle.operation );
			} finally {
				$track.removeClass( 'woocommerce-input-toggle--loading' );
				if ( carrierLoop.doc === doc ) { $input.prop( 'checked', toggle.on ); paint(); }
			}
		} );
		var $wrap = $( '<div>', { class: 'shipbg-recap-toggle' } ).append( $( '<label>' ).append( $input, $track, $( '<span>', { text: toggle.label } ) ) );
		if ( toggle.note ) { $wrap.append( $( '<p>', { class: 'description', text: toggle.note } ) ); }
		return $wrap;
	}

	// set_answer writes one value to the only control of its question and follows the save like any other answer.
	function v1SetAnswer( doc, op ) {
		var question = v1Question( doc, op.question );
		return v1Save( doc, question, { [ question.controls[0].key ]: op.value } );
	}

	// ---- onboarding.carrier.v1 question renderer.

	function v1Fact( name ) { return config.prefillValues[ 'store_' + name ]; }

	function v1Json( method, path, body, query ) { return onboardingRequest( method, 'v1/carriers/' + path, body, query ); }

	function v1Question( doc, id ) {
		var question = doc.questions.find( function ( candidate ) { return candidate.id === id; } );
		if ( ! question ) { throw new Error( 'Unusable onboarding document' ); }
		return question;
	}

	function v1ChoiceContent( option ) {
		var $copy = $( '<span>', { class: 'shipbg-choice-copy' } );
		if ( option.disabled ) {
			var id = 'shipbg-disabled-choice-' + ( ++choiceDescriptionId );
			var $heading = $( '<span>', { class: 'shipbg-choice-heading' } ).append( $( '<span>', { class: 'shipbg-disabled-title', id: id + '-title', text: option.label } ) );
			if ( option.badge ) { $heading.append( $( '<span>', { class: 'shipbg-choice-badge', id: id + '-badge', text: option.badge } ) ); }
			$copy.addClass( 'is-disabled' ).append( $heading );
			option.details.forEach( function ( detail ) { $copy.append( $( '<span>', { class: 'shipbg-choice-line', text: detail } ) ); } );
			if ( option.disabled_reason ) {
				$copy.append( $( '<span>', { class: 'shipbg-choice-reason', id: id + '-reason' } ).append( $( '<span>', { class: 'dashicons dashicons-info-outline', 'aria-hidden': 'true' } ), $( '<span>', { text: option.disabled_reason } ) ) );
			}
			return $copy;
		}
		if ( option.details.length ) {
			$copy.append( $( '<strong>', { text: option.label } ) );
			option.details.forEach( function ( detail ) { $copy.append( $( '<span>', { class: 'shipbg-choice-line', text: detail } ) ); } );
		} else { $copy.text( option.label ); }
		return $copy;
	}

	// An option's own text input (a service's checkout name): shown under the option while it is ticked, with the
	// backend's placeholder as the hint, saved under its key only for a ticked option. An empty one is sent empty so the
	// backend clears the saved text; an unticked one is not sent (the backend keeps its value).
	function v1OptionInput( input, typed, ctx, ticked ) {
		if ( ! ( input.key in typed ) ) {
			typed[ input.key ] = typeof input.value === 'string' ? input.value : '';
		}
		var $field = $( '<input>', {
			type: 'text',
			class: 'regular-text',
			name: input.key,
			maxlength: input.max_length,
			placeholder: typeof input.placeholder === 'string' ? input.placeholder : '',
			'aria-label': input.label,
		} ).val( typed[ input.key ] );
		$field.on( 'input change', function () {
			typed[ input.key ] = this.value;
		} );
		ctx.storeAnswers[ input.key ] = function () {
			return ticked() ? typed[ input.key ] : undefined;
		};
		ctx.storeAnswers[ input.key ].sendsEmpty = true;
		return $( '<span>', { class: 'shipbg-choice-line' } ).append(
			$( '<span>', { text: input.label + ' ', 'aria-hidden': 'true' } ),
			$field
		);
	}

	// Remote options (R5): control-sourced params use the unsaved value of the named control; store-sourced use the store fact.
	async function v1RemoteOptions( doc, question, control, search, readers, storeInputs ) {
		var query = {};
		if ( control.remote.search ) { query.q = search; }
		var missing = false;
		control.remote.params.forEach( function ( param ) {
			var value = param.source === 'control' ? readers[ param.key ]() : ( storeInputs[ param.name ] ? storeInputs[ param.name ].val() : v1Fact( param.key ) );
			if ( value == null || value === '' ) { missing = true; }
			query[ param.name ] = value;
		} );
		if ( missing ) { return { options: [], truncated: false, missing: true }; }
		return v1Json( 'GET', encodeURIComponent( doc.carrier.id ) + '/questions/' + encodeURIComponent( question.id ) + '/controls/' + encodeURIComponent( control.key ) + '/options', undefined, query );
	}

	function v1Password( $input ) {
		$input.wrap( $( '<div>', { class: 'shipbg-loop-password' } ) );
		var $toggle = $( '<button>', { type: 'button', class: 'shipbg-password-toggle', 'aria-label': config.i18n.hubShowPassword, 'aria-pressed': 'false' } ).append( $( '<span>', { class: 'dashicons dashicons-visibility', 'aria-hidden': 'true' } ) );
		$toggle.on( 'click', function () {
			var reveal = $input.attr( 'type' ) === 'password';
			$input.attr( 'type', reveal ? 'text' : 'password' );
			$toggle.attr( 'aria-pressed', reveal ? 'true' : 'false' ).attr( 'aria-label', reveal ? config.i18n.hubHidePassword : config.i18n.hubShowPassword );
		} );
		$input.parent().append( $toggle );
	}

	// Store-sourced remote params: a compact "label: value" line; editable ones get the existing Change toggle.
	function v1StoreContext( control, $group, ctx ) {
		if ( ! control.remote ) { return; }
		var $context = $();
		control.remote.params.filter( function ( param ) { return param.source === 'store'; } ).forEach( function ( param ) {
			var current = param.value != null ? param.value : ( v1Fact( param.key ) || '' );
			var shown = function () { return param.key === 'country' && current ? loopCountryName( current ) : current; };
			var $value = $( '<span>', { class: 'shipbg-context-value shipbg-summary-value', text: shown() } );
			var $location = $( '<div>', { class: 'shipbg-office-location' } ).append( $( '<span>' ).append( param.label ? $( '<strong>', { class: 'shipbg-context-label shipbg-summary-label', text: param.label } ) : $(), document.createTextNode( ' ' ), $value ) );
			ctx.storeInputs[ param.name ] = { val: function () { return current; } };
			if ( param.answer_key ) { ctx.storeAnswers[ param.answer_key ] = function () { return current; }; }
			$context = $context.add( $location );
			if ( param.editable ) {
				var $editor = $( '<div>', { class: 'shipbg-location-editor', hidden: true } );
				var $city = $( '<input>', { type: 'text', class: 'shipbg-loop-city', 'aria-label': param.label } );
				var close = function () { $editor.prop( 'hidden', true ); $location.prop( 'hidden', false ); $change.trigger( 'focus' ); };
				var $done = hubButton( config.i18n.hubLocationDone, function () {
					var next = String( $city.val() ).trim();
					if ( ! next ) { return; }
					var changed = next !== current;
					current = next;
					$value.text( shown() );
					close();
					if ( changed ) { ctx.$form.trigger( 'shipbg:v1store', [ param.name ] ); }
				} ).removeClass( 'button' ).addClass( 'button-link shipbg-city-action' );
				var $cancel = hubButton( config.i18n.cancel, close ).removeClass( 'button' ).addClass( 'button-link shipbg-city-action' );
				var $change = hubButton( ctx.doc.copy.change, function () {
					$location.prop( 'hidden', true );
					$editor.prop( 'hidden', false );
					$city.val( current ).trigger( 'focus' );
				} ).removeClass( 'button' ).addClass( 'button-link shipbg-city-change' );
				$city.on( 'keydown', function ( event ) {
					if ( event.key === 'Enter' && ! ( event.originalEvent && event.originalEvent.isComposing ) ) { event.preventDefault(); $done.trigger( 'click' ); }
					if ( event.key === 'Escape' ) { event.preventDefault(); close(); }
				} );
				$location.append( $change );
				$editor.append( $city, $done, $cancel );
				$context = $context.add( $editor );
			}
		} );
		$group.append( $context );
	}

	// Renders one control; returns a reader of the wire value. ctx: { doc, question, readers, $form, onPick }.
	async function v1Control( control, $group, ctx ) {
		var doc = ctx.doc;
		var id = 'shipbg-question-' + control.key;
		var type = control.type;
		var $input;
		var prefill = control.prefill && control.value == null ? v1Fact( control.prefill.from ) : undefined;
		var changed = function () { ctx.$form.trigger( 'shipbg:v1change', [ control.key ] ); };
		if ( type === 'text' || type === 'secret' ) {
			var inputType = type === 'secret' ? 'password' : ( { email: 'email', phone: 'tel' }[ control.input ] || 'text' );
			$input = $( '<input>', { id: id, name: control.key, type: inputType, required: control.required } ).attr( 'autocomplete', type === 'secret' ? 'new-password' : ( { 'postal-code': 'postal-code', email: 'email', phone: 'tel' }[ control.input ] || 'off' ) );
			if ( type === 'secret' && control.has_value ) { $input.prop( 'required', false ).attr( 'placeholder', doc.copy.secret_kept ); }
			if ( type !== 'secret' ) { $input.val( control.value != null ? control.value : ( prefill == null ? '' : prefill ) ); }
			$group.append( $input );
			if ( type === 'secret' ) { v1Password( $input ); }
			$input.on( 'change', changed );
			return v1Restorable( function () {
				var value = $input.val();
				if ( type === 'secret' ) { return value === '' ? undefined : value; }
				if ( value === '' ) { return null; }
				return value;
			}, function ( value ) { $input.val( value == null ? '' : value ); } );
		}
		if ( type === 'money' ) {
			var currencies = control.currencies;
			var current = control.value || { amount: null, currency: currencies[0] };
			var Money = window.ShipBGMoney;
			var asDisplay = function ( cents ) { return Money.toDisplay( Money.format( cents ), config.decimalSeparator ); };
			$input = $( '<input>', { id: id, name: control.key, type: 'text', inputmode: 'decimal', autocomplete: 'off', required: control.required } );
			var validateAmount = function () {
				var parsed = Money.parse( $input.val() );
				var outOfRange = ! parsed.absent && ! parsed.error && ( ( control.min != null && parsed.cents < control.min ) || ( control.max != null && parsed.cents > control.max ) );
				$input[0].setCustomValidity( parsed.error || outOfRange ? config.i18n.invalidAmount : '' );
			};
			if ( current.amount != null ) { $input.val( asDisplay( current.amount ) ); }
			validateAmount();
			$input.on( 'input', validateAmount );
			var $currency = currencies.length > 1
				? $( '<select>', { 'aria-label': control.label } ).append( currencies.map( function ( code ) { return $( '<option>', { value: code, text: code } ); } ) ).val( current.currency )
				: $( '<span>', { class: 'shipbg-money-currency', text: currencies[0] } );
			$group.append( $input, $currency );
			$group.find( 'input, select' ).on( 'change', changed );
			return v1Restorable( function () {
				var parsed = Money.parse( $input.val() );
				if ( parsed.absent || parsed.error ) { return null; }
				return { amount: parsed.cents, currency: currencies.length > 1 ? $currency.val() : currencies[0] };
			}, function ( value ) {
				$input.val( value == null ? '' : asDisplay( value.amount ) );
				validateAmount();
				if ( value != null && currencies.length > 1 ) { $currency.val( value.currency ); }
			} );
		}
		if ( type === 'checkbox' ) {
			$input = $( '<input>', { id: id, name: control.key, type: 'checkbox', checked: control.value === true } );
			$group.addClass( 'shipbg-settings-checkbox' ).prepend( $input );
			$input.on( 'change', changed );
			return v1Restorable( function () { return $input.prop( 'checked' ); }, function ( value ) { $input.prop( 'checked', value === true ); } );
		}
		if ( type === 'select' || type === 'country' ) {
			$input = $( '<select>', { id: id, name: control.key, required: control.required } );
			var $empty = $( '<div>', { class: 'shipbg-loop-empty', role: 'status' } );
			var fill = function ( options, selected ) {
				// Only the schema's empty_label makes "no value" a pickable (clearing) option; the generic placeholder is disabled.
				$input.empty().append( $( '<option>', { value: '', disabled: ! control.empty_label, text: control.empty_label || ( options.length ? doc.copy.choose : doc.copy.no_options ) } ) );
				options.forEach( function ( option ) { $input.append( $( '<option>', { value: option.value, disabled: option.disabled, text: option.label + ( option.disabled && option.disabled_reason ? ' — ' + option.disabled_reason : '' ) } ) ); } );
				// A disabled placeholder is skipped by default selection, so select the saved option or the placeholder explicitly.
				$input.prop( 'selectedIndex', 0 );
				if ( selected != null ) { $input.val( String( selected ) ); }
				$input.prop( 'disabled', ! options.length );
				$empty.empty().toggle( ! options.length );
				if ( ! options.length ) { v1EmptyState( ctx, $empty ); }
			};
			$group.append( $input, $empty );
			$input.on( 'change', changed );
			var initialLoad = true;
			var reload = async function () {
				var page = await v1RemoteOptions( doc, ctx.question, control, '', ctx.readers, ctx.storeInputs );
				// The first load keeps the saved choice; later reloads happen because a source changed and clear it.
				fill( page.options, initialLoad ? control.value : null );
				initialLoad = false;
			};
			if ( control.remote ) { ctx.remotes.push( { control: control, reload: reload } ); await reload(); } else { fill( control.options, control.value ); }
			return v1Restorable( function () { return $input.val() === '' ? null : $input.val(); }, function ( value ) { $input.val( value == null ? '' : String( value ) ); } );
		}
		if ( type === 'radio' ) {
			var $fieldset = $( '<fieldset>', { 'aria-label': control.label } ).appendTo( $group );
			control.options.forEach( function ( option ) {
				$fieldset.append( $( '<label>', { class: 'shipbg-default-checkbox' } ).append( $( '<input>', { type: 'radio', name: control.key, value: option.value, disabled: option.disabled, required: control.required, checked: control.value === option.value } ), $( '<span>', { text: option.label } ) ) );
			} );
			$fieldset.on( 'change', changed );
			return v1Restorable( function () { var value = $fieldset.find( ':checked' ).val(); return value === undefined ? null : value; }, function ( value ) {
				$fieldset.find( 'input' ).each( function () { this.checked = this.value === value; } );
			} );
		}
		if ( type === 'choice' || type === 'multi_choice' ) { return v1Choices( control, $group, ctx, changed ); }
		if ( type === 'search_select' ) { return v1Search( control, $group, ctx, changed ); }
		// controls@1 is guaranteed by the backend: an unknown type is a contract violation, surfaced by the generic error flow.
		throw new Error( 'Unusable onboarding document' );
	}

	// A reader plus the means to put a control back to a previous wire value (rollback of a failed autosave).
	function v1Restorable( reader, restore ) {
		reader.restore = restore;
		return reader;
	}

	async function v1Choices( control, $group, ctx, changed ) {
		var doc = ctx.doc;
		var multiple = control.type === 'multi_choice';
		var selected = new Set( multiple ? ( control.value || [] ) : [] );
		var picked = multiple ? null : control.value;
		var $search = $( '<input>', { type: 'search', class: 'shipbg-loop-search', 'aria-label': doc.copy.search, placeholder: doc.copy.search } );
		var $searchFrame = $( '<div>', { class: 'shipbg-office-search' } ).append( $search ).prop( 'hidden', ! ( control.remote && control.remote.search ) );
		var $choices = $( '<div>', { class: 'shipbg-loop-choices', role: 'group', 'aria-label': control.label, 'aria-live': 'polite' } );
		var $empty = $( '<div>', { class: 'shipbg-loop-empty', role: 'status' } ).hide();
		$group.append( $searchFrame, $choices, $empty );
		var lastOptions = [];
		// Option inputs (the checkout name of a service) keep what was typed across repaints.
		var typed = {};
		var paint = function ( options ) {
			lastOptions = options;
			$choices.empty();
			$empty.empty().hide();
			options.forEach( function ( option, index ) {
				if ( multiple ) {
					var cid = 'shipbg-question-' + control.key + '-' + index;
					var $check = $( '<input>', { type: 'checkbox', name: control.key, id: cid, value: option.value, disabled: option.disabled } ).prop( 'checked', selected.has( option.value ) );
					var $content = v1ChoiceContent( option );
					var $row = $( '<label>', { class: 'shipbg-loop-choice shipbg-option-check', for: cid } ).append( $check, $content ).toggleClass( 'is-selected', selected.has( option.value ) );
					var $optionInput =
						option.input && ! option.disabled
							? v1OptionInput(
									option.input,
									typed,
									ctx,
									function () {
										return selected.has( option.value );
									}
							  )
							: $();
					$content.append( $optionInput );
					$optionInput.prop(
						'hidden',
						! selected.has( option.value )
					);
					$check.on( 'change', function () { if ( this.checked ) { selected.add( option.value ); } else { selected.delete( option.value ); } $row.toggleClass( 'is-selected', this.checked ); $optionInput.prop( 'hidden', ! this.checked ); changed(); } );
					$choices.append( describeCarrierChoice( $row ) );
					return;
				}
				var $button = hubButton( '', function () {
					if ( option.disabled ) { return; }
					if ( option.opens ) { v1Open( doc, option.opens ); return; }
					picked = option.value;
					if ( ctx.question.save_trigger === 'on_choice' ) { ctx.onPick(); } else { $choices.find( 'button' ).attr( 'aria-pressed', 'false' ); $button.attr( 'aria-pressed', 'true' ); changed(); }
				} ).removeClass( 'button' ).addClass( 'shipbg-loop-choice' ).prop( 'disabled', option.disabled ).attr( { 'aria-disabled': String( option.disabled ), 'aria-pressed': picked === option.value ? 'true' : 'false' } ).append( v1ChoiceContent( option ) );
				if ( ! option.disabled ) { $button.append( $( '<span>', { text: '›', 'aria-hidden': 'true' } ) ); }
				$choices.append( describeCarrierChoice( $button ) );
			} );
			nativeCarrierActions( $choices );
			if ( ! options.length ) { $empty.show(); v1EmptyState( ctx, $empty ); }
		};
		var load = async function () {
			var page = control.remote ? await v1RemoteOptions( doc, ctx.question, control, String( $search.val() ).trim(), ctx.readers, ctx.storeInputs ) : { options: control.options };
			paint( page.options );
		};
		if ( control.remote ) {
			var timer;
			$search.on( 'input', function () { clearTimeout( timer ); timer = setTimeout( function () { load().catch( function ( error ) { v1Failure( doc, ctx.question, error ); } ); }, 250 ); } );
			ctx.remotes.push( { control: control, reload: function () { picked = null; selected.clear(); return load(); } } );
		}
		await load();
		return v1Restorable( function () { return multiple ? Array.from( selected ) : picked; }, function ( value ) {
			if ( multiple ) { selected = new Set( value || [] ); } else { picked = value; }
			paint( lastOptions );
		} );
	}

	function v1Search( control, $group, ctx, changed ) {
		var doc = ctx.doc;
		var id = 'shipbg-question-' + control.key;
		var selected = control.value;
		var label = control.value_label;
		var labels = {};
		if ( selected != null ) { labels[ selected ] = label; }
		var options = [];
		var sequence = 0;
		var timer;
		var $frame = $( '<div>', { class: 'shipbg-search-select' } );
		var $input = $( '<input>', { id: id, name: control.key, type: 'text', role: 'combobox', required: control.required, 'aria-autocomplete': 'list', 'aria-expanded': 'false', 'aria-controls': id + '-options' } ).attr( 'autocomplete', 'off' ).val( selected != null ? label : '' );
		var $spinner = $( '<span>', { class: 'spinner', 'aria-hidden': 'true' } );
		var $list = $( '<div>', { id: id + '-options', role: 'listbox', 'aria-label': control.label, hidden: true } );
		var $status = $( '<div>', { class: 'shipbg-search-status', role: 'status' } );
		var $popup = $( '<div>', { class: 'shipbg-search-popup', hidden: true } ).append( $list, $status );
		$group.append( $frame.append( $input, $spinner, $popup ) );
		var validity = function () { $input[0].setCustomValidity( control.required && selected == null ? doc.copy.choose : '' ); };
		var active = -1;
		var enabled = function () { return options.map( function ( option, index ) { return option.disabled ? -1 : index; } ).filter( function ( index ) { return index !== -1; } ); };
		// Arrow keys move through the enabled options; the input keeps focus and names the active one.
		var activate = function ( index ) {
			active = index;
			$list.children().attr( 'aria-selected', 'false' );
			if ( index === -1 ) { $input.removeAttr( 'aria-activedescendant' ); return; }
			var $option = $list.children().eq( index ).attr( 'aria-selected', 'true' );
			$input.attr( 'aria-activedescendant', $option.attr( 'id' ) );
			$option[0].scrollIntoView( { block: 'nearest' } );
		};
		var close = function () { activate( -1 ); $popup.prop( 'hidden', true ); $input.attr( 'aria-expanded', 'false' ); };
		var choose = function ( option ) {
			if ( option.disabled ) { return; }
			selected = option.value; labels[ option.value ] = option.label; $input.val( option.label ); validity(); close(); changed();
		};
		var search = async function () {
			var request = ++sequence;
			var query = String( $input.val() ).trim();
			if ( query.length < control.remote.min_query_length ) { options = []; $list.empty().prop( 'hidden', true ); close(); return; }
			$spinner.addClass( 'is-active' );
			try {
				var page = await v1RemoteOptions( doc, ctx.question, control, query, ctx.readers, ctx.storeInputs );
				if ( request !== sequence ) { return; }
				options = page.options;
				active = -1;
				$input.removeAttr( 'aria-activedescendant' );
				$list.empty().prop( 'hidden', ! options.length );
				options.forEach( function ( option, index ) {
					$list.append( $( '<div>', { class: 'shipbg-search-option', role: 'option', id: id + '-option-' + index, 'aria-selected': 'false', 'aria-disabled': String( option.disabled ), text: option.label } ).on( 'mousedown', function ( event ) { event.preventDefault(); choose( option ); } ) );
				} );
				$status.text( options.length ? '' : doc.copy.no_results );
				$popup.prop( 'hidden', false );
				$input.attr( 'aria-expanded', 'true' );
			} catch ( error ) { if ( request === sequence ) { close(); v1Failure( doc, ctx.question, error ); } }
			finally { if ( request === sequence ) { $spinner.removeClass( 'is-active' ); } }
		};
		$input.on( 'input', function () { selected = null; validity(); clearTimeout( timer ); timer = setTimeout( search, 250 ); } );
		$input.on( 'keydown', function ( event ) {
			var open = $popup.prop( 'hidden' ) === false;
			var usable = enabled();
			if ( event.key === 'Escape' ) { close(); }
			if ( ( event.key === 'ArrowDown' || event.key === 'ArrowUp' ) && usable.length ) {
				event.preventDefault();
				if ( ! open ) { $popup.prop( 'hidden', false ); $input.attr( 'aria-expanded', 'true' ); }
				var at = usable.indexOf( active );
				var step = event.key === 'ArrowDown' ? 1 : -1;
				activate( usable[ ( at === -1 ? ( step === 1 ? 0 : usable.length - 1 ) : at + step + usable.length ) % usable.length ] );
			}
			if ( event.key === 'Enter' && open && active !== -1 ) { event.preventDefault(); choose( options[ active ] ); }
		} );
		$input.on( 'blur', close );
		validity();
		ctx.remotes.push( { control: control, reload: function () { selected = null; $input.val( '' ); validity(); return Promise.resolve(); } } );
		return v1Restorable( function () { return selected == null ? null : selected; }, function ( value ) {
			selected = value;
			$input.val( value == null ? '' : labels[ value ] );
			validity();
		} );
	}

	function v1EmptyState( ctx, $target ) {
		$target.append( $( '<p>', { text: ctx.question.empty_state ? ctx.question.empty_state.text : ctx.doc.copy.no_options } ) );
		if ( ctx.question.empty_state ) { v1Actions( ctx.question.empty_state.operations, ctx.doc, $target ); }
	}

	function v1Actions( operations, doc, $target ) {
		if ( ! operations || ! operations.length ) { return; }
		var $actions = $( '<div>', { class: 'shipbg-loop-actions' } ).appendTo( $target );
		operations.forEach( function ( op ) { recapOperation( op, doc, $actions ); } );
		nativeCarrierActions( $actions );
	}

	// The one place a failure reaches the screen: ShipBGProblem prints what the backend sent, its actions render as native links.
	function showProblem( $target, error, options ) {
		var opts = options || {};
		var doc = opts.doc || ( carrierLoop && carrierLoop.doc );
		var code = error && error.code;
		window.ShipBGProblem.render( $target[0], error, {
			fields: opts.fields && opts.fields.length ? opts.fields[0] : undefined,
			retry: opts.retry,
			renderAction: function ( op, actions ) {
				var $actions = $( actions );
				recapOperation( op, doc, $actions, code );
				$actions.children( 'button' ).removeClass( 'button' ).addClass( 'button-link' );
				nativeCarrierActions( $actions );
			}
		} );
		$target.trigger( 'focus' );
	}

	function v1Failure( doc, error, retry, $target ) {
		var $error = $target || $( '#shipbg-loop-error' );
		var $row = $error.closest( '.shipbg-summary-row' );
		showProblem( $error, error, { doc: doc, retry: retry, fields: $row.length ? $row : $( '#shipbg-carrier-loop' ) } );
	}

	// Saves one question (R3, or R6 when the question's save operation is connect_environment) and follows flow.after_save.
	async function v1Save( doc, question, values ) {
		var loop = carrierLoop;
		if ( loop.busy ) { return; }
		loop.busy = true;
		var finish = wizardFeedback( $( '#shipbg-carrier-loop' ) );
		$( '#shipbg-loop-error' ).prop( 'hidden', true );
		$( '#shipbg-carrier-loop .shipbg-field-error' ).remove();
		var next;
		try {
			var base = encodeURIComponent( doc.carrier.id );
			next = question.save.op === 'connect_environment'
				? await v1Json( 'POST', base + '/connections', { environment: question.save.environment, values: values } )
				: await v1Json( 'PUT', base + '/questions/' + encodeURIComponent( question.id ), loop.environment ? { environment: loop.environment, values: values } : { values: values } );
		} catch ( error ) {
			loop.busy = false;
			finish();
			v1Failure( doc, error, error && error.type === 'shipbg_unreachable' ? function () { v1Save( doc, question, values ); } : undefined );
			return;
		}
		try {
			var target = next.flow.after_save.wizard;
			if ( target === 'recap' ) { await renderCarrierRecap( next ); } else { await v1ShowQuestion( next, target ); }
		} catch ( error ) { v1Failure( next, error ); }
		finally { loop.busy = false; finish(); }
	}

	// Open a question by id (open_question operations, options that open a sub-question, recap edits).
	async function v1Open( doc, id ) {
		var loop = carrierLoop;
		if ( loop.busy ) { return; }
		loop.busy = true;
		var finish = wizardFeedback( $( '#shipbg-carrier-loop' ) );
		try { await v1ShowQuestion( doc, id ); }
		catch ( error ) { v1Failure( doc, error, function () { v1Open( doc, id ); } ); }
		finally { loop.busy = false; finish(); }
	}

	// connect_environment carries only the environment: fetch that document and open the question that connects it.
	async function v1Connect( doc, environment ) {
		var loop = carrierLoop;
		if ( loop.busy ) { return; }
		loop.busy = true;
		var finish = wizardFeedback( $( '#shipbg-carrier-loop' ) );
		try {
			var scoped = await loadCarrierDocument( doc.carrier.id, environment );
			var question = scoped.questions.find( function ( candidate ) { return candidate.save.op === 'connect_environment' && candidate.save.environment === environment; } );
			if ( ! question ) { throw new Error( 'Unusable onboarding document' ); }
			await v1ShowQuestion( scoped, question.id );
		} catch ( error ) { v1Failure( doc, error, function () { v1Connect( doc, environment ); } ); }
		finally { loop.busy = false; finish(); }
	}

	// A connected environment's row edits its question from that environment's own document and saves it with that environment; the recap clears it.
	async function v1OpenEnvironment( doc, environment, id ) {
		var loop = carrierLoop;
		if ( loop.busy ) { return; }
		loop.busy = true;
		var finish = wizardFeedback( $( '#shipbg-carrier-loop' ) );
		try {
			var scoped = await loadCarrierDocument( doc.carrier.id, environment );
			loop.environment = environment;
			await v1ShowQuestion( scoped, id );
		} catch ( error ) {
			loop.environment = null;
			v1Failure( doc, error, function () { v1OpenEnvironment( doc, environment, id ); } );
		}
		finally { loop.busy = false; finish(); }
	}

	async function v1Refresh( doc, questionId ) {
		var loop = carrierLoop;
		if ( loop.busy ) { return; }
		loop.busy = true;
		var finish = wizardFeedback( $( '#shipbg-carrier-loop' ) );
		try {
			var next = await v1Json( 'POST', encodeURIComponent( doc.carrier.id ) + '/questions/' + encodeURIComponent( questionId ) + '/refresh' );
			await v1ShowQuestion( next, questionId );
		} catch ( error ) { v1Failure( doc, error ); }
		finally { loop.busy = false; finish(); }
	}

	// Back: sub-question to its parent, otherwise the previous wizard entry (hub at 0).
	function v1Back( doc, question ) {
		if ( question.parent ) { return function () { v1Open( doc, question.parent ); }; }
		var index = doc.flow.wizard.findIndex( function ( entry ) { return entry.question === question.id; } );
		return index > 0 ? function () { v1Open( doc, doc.flow.wizard[ index - 1 ].question ); } : renderCarrierHub;
	}

	async function v1ShowQuestion( doc, id ) {
		var question = v1Question( doc, id );
		carrierLoop.doc = doc;
		carrierLoop.current = id;
		var $root = $( '<div>', { class: 'shipbg-screen-layer', 'data-step': question.id } );
		var position = doc.flow.wizard.findIndex( function ( entry ) { return entry.question === ( question.parent || question.id ); } );
		$root.data( 'progress', { label: doc.carrier.name, current: position < 0 ? doc.flow.wizard.length : position + 1, total: doc.flow.wizard.length } );
		$root.append( $( '<h2>', { tabindex: -1, text: question.title } ) );
		if ( question.help ) { $root.append( $( '<p>', { class: 'shipbg-step-desc', text: question.help } ) ); }
		$root.append( $( '<div>', { id: 'shipbg-loop-error', class: 'shipbg-loop-error', role: 'alert', tabindex: -1, hidden: true } ) );
		var $form = $( '<form>', { class: 'shipbg-loop-form' } ).attr( 'autocomplete', 'off' ).appendTo( $root );
		var trigger = question.save_trigger;
		if ( [ 'explicit', 'on_change', 'on_choice' ].indexOf( trigger ) === -1 ) { throw new Error( 'Unusable onboarding document' ); }
		var single = trigger === 'on_choice';
		var readers = {};
		var ctx = { doc: doc, question: question, readers: readers, $form: $form, remotes: [], storeInputs: {}, storeAnswers: {}, onPick: function () { submit( true ); } };
		for ( var control of question.controls ) {
			var $group = $( '<div>', { class: 'shipbg-loop-field', 'data-field-key': control.key } ).appendTo( $form );
			var grouped = [ 'choice', 'multi_choice', 'radio' ].indexOf( control.type ) !== -1;
			if ( ! single && control.type !== 'checkbox' ) {
				var $label = $( grouped ? '<span>' : '<label>', { class: 'shipbg-field-label', text: control.label } );
				if ( ! grouped ) { $label.attr( 'for', 'shipbg-question-' + control.key ); }
				if ( ! control.required && question.layout !== 'form' ) { $label.append( $( '<span>', { class: 'description', text: ' (' + doc.copy.optional + ')' } ) ); }
				$group.append( $label );
			}
			v1StoreContext( control, $group, ctx );
			readers[ control.key ] = await v1Control( control, $group, ctx );
			if ( control.type === 'checkbox' ) {
				$group.append( $( '<label>', { for: 'shipbg-question-' + control.key, text: control.label } ) );
				// A lone checkbox named like its question: the page styles may show the label only to assistive tech.
				$group.toggleClass( 'shipbg-label-is-title', question.controls.length === 1 && control.label.trim() === question.title.trim() );
			}
			if ( control.help ) { $group.append( $( '<p>', { class: 'description', text: control.help } ) ); }
		}
		var $select = $form.find( 'select[name]' ).first();
		var operations = question.operations;
		if ( $select.length ) {
			$select.wrap( '<span class="shipbg-select-actions"></span>' );
			var $selectActions = $select.parent();
			operations = operations.filter( function ( op ) {
				if ( op.op !== 'refresh_question' ) { return true; }
				$selectActions.append( hubButton( op.label, function () { v1Refresh( doc, op.question ); } ).addClass( 'shipbg-row-refresh' ) );
				return false;
			} );
			recapInlineActions( $selectActions, $selectActions );
		}
		var $operations = $( '<div>' );
		v1Actions( operations, doc, $operations );
		// Carrier links sit under the instructions, above the error box and the form.
		$root.children( '#shipbg-loop-error' ).before( $operations.children() );
		// Changing a source clears and reloads every control that depends on it.
		$form.on( 'shipbg:v1change shipbg:v1store', function ( event, key ) {
			ctx.remotes.forEach( function ( remote ) {
				if ( remote.control.remote.params.some( function ( param ) { return param.source === 'control' && param.key === key; } ) ) {
					remote.reload().catch( function ( error ) { v1Failure( doc, error ); } );
				}
			} );
		} );
		$form.on( 'shipbg:v1store', function ( event, name ) {
			ctx.remotes.forEach( function ( remote ) {
				if ( remote.control.remote.params.some( function ( param ) { return param.name === name; } ) ) { remote.reload().catch( function ( error ) { v1Failure( doc, error ); } ); }
			} );
		} );
		var saved = {};
		question.controls.forEach( function ( control ) { saved[ control.key ] = readers[ control.key ](); } );
		var withStoreAnswers = function ( values ) {
			Object.keys( ctx.storeAnswers ).forEach( function ( answerKey ) {
				var read = ctx.storeAnswers[ answerKey ];
				var answer = read();
				if ( answer != null && ( answer !== '' || read.sendsEmpty ) ) { values[ answerKey ] = answer; }
			} );
			return values;
		};
		var submit = function ( picked ) {
			var values = {};
			question.controls.forEach( function ( control ) {
				var value = readers[ control.key ]();
				// A multi-setting form sends only what changed; unchanged settings are never rewritten.
				if ( question.layout === 'form' && JSON.stringify( value ) === JSON.stringify( saved[ control.key ] ) ) { return; }
				if ( value !== undefined ) { values[ control.key ] = value; }
			} );
			if ( ! picked && ! $form[0].reportValidity() ) { return; }
			v1Save( doc, question, withStoreAnswers( values ) );
		};
		// on_change: the changed control alone is written; a failure puts it back to the last saved value.
		var autosave = async function ( control ) {
			var loop = carrierLoop;
			var value = readers[ control.key ]();
			if ( loop.busy || JSON.stringify( value ) === JSON.stringify( saved[ control.key ] ) ) { return; }
			var $control = $form.find( '.shipbg-loop-field' ).filter( function () { return this.getAttribute( 'data-field-key' ) === control.key; } ).find( '[name], button' ).first();
			if ( ! $control[0].checkValidity() ) { $control[0].reportValidity(); return; }
			loop.busy = true;
			var finish = carrierFeedback( $( '#shipbg-carrier-loop' ), $control );
			$( '#shipbg-loop-error' ).prop( 'hidden', true );
			$form.find( '.shipbg-field-error' ).remove();
			$form.find( '[aria-invalid]' ).removeAttr( 'aria-invalid' );
			try {
				var next = await v1Json( 'PUT', encodeURIComponent( doc.carrier.id ) + '/questions/' + encodeURIComponent( question.id ), { values: control.remote ? withStoreAnswers( { [ control.key ]: value } ) : { [ control.key ]: value } } );
				loop.doc = next;
				saved[ control.key ] = control.type === 'secret' ? undefined : value;
				if ( control.type === 'secret' ) { readers[ control.key ].restore( undefined ); }
			} catch ( error ) {
				readers[ control.key ].restore( saved[ control.key ] );
				v1Failure( doc, error );
			} finally {
				loop.busy = false;
				finish();
				$control.trigger( 'focus' );
			}
		};
		$form.on( 'shipbg:v1change', function ( event, key ) {
			var control = question.controls.find( function ( candidate ) { return candidate.key === key; } );
			if ( trigger === 'on_change' ) { autosave( control ); }
		} );
		if ( trigger === 'explicit' ) {
			var $continue = $( '<button>', { class: 'button button-primary button-large', type: 'submit', text: doc.copy.continue } );
			$form.append( $continue );
			// An optional single-control question has a "continue without choosing" action, so Continue waits for a choice.
			if ( question.optional && question.controls.length === 1 ) {
				var onlyKey = question.controls[0].key;
				var syncContinue = function () {
					var value = readers[ onlyKey ]();
					$continue.prop( 'disabled', value == null || value === '' || ( Array.isArray( value ) && ! value.length ) );
				};
				syncContinue();
				$form.on( 'change input shipbg:v1change shipbg:v1store', function () { setTimeout( syncContinue, 0 ); } );
			}
		}
		if ( question.optional ) {
			var $optional = $( '<div>', { class: 'shipbg-loop-secondary' } );
			if ( question.optional.note ) { $optional.append( $( '<p>', { class: 'description', text: question.optional.note } ) ); }
			$optional.append( hubButton( question.optional.label, function () {
				v1Save( doc, question, {} );
			} ) );
			$form.append( $optional );
		}
		$form.on( 'submit', function ( event ) { event.preventDefault(); if ( trigger === 'explicit' ) { submit( false ); } } );
		await commitCarrierScreen( $root );
	}

	function showCarrierDisconnect( accountId ) {
		var trigger = document.activeElement;
		var $dialog = $( '<dialog>', { class: 'shipbg-account-dialog', 'aria-labelledby': 'shipbg-disconnect-title', 'aria-describedby': 'shipbg-disconnect-help' } );
		$dialog.append( $( '<h2>', { id: 'shipbg-disconnect-title', text: config.i18n.settingsConfirm } ), $( '<p>', { id: 'shipbg-disconnect-help', text: config.i18n.settingsDisconnectHelp } ) );
		var $error = $( '<div>', { role: 'alert', hidden: true } ).appendTo( $dialog );
		var busy = false;
		var $cancel = hubButton( config.i18n.cancel, function () { $dialog[0].close(); } );
		var $remove = hubButton( config.i18n.settingsDisconnect, async function () {
			if ( busy ) { return; }
			busy = true;
			$dialog.find( 'button' ).prop( 'disabled', true );
			$remove.text( config.i18n.hubLoading );
			try {
				await window.ShipBGRestClient.del( 'carriers/' + encodeURIComponent( accountId ) );
				$dialog[0].close();
				window.location.assign( config.wizardUrl );
			} catch ( error ) { showProblem( $error, error ); }
			finally { busy = false; $dialog.find( 'button' ).prop( 'disabled', false ); $remove.text( config.i18n.settingsDisconnect ); }
		} ).addClass( 'shipbg-account-dialog__confirm' );
		$dialog.append( $( '<div>', { class: 'shipbg-account-dialog__actions' } ).append( $cancel, $remove ) );
		$dialog.on( 'cancel', function ( event ) { if ( busy ) { event.preventDefault(); } } );
		$dialog.on( 'close', function () { $dialog.remove(); if ( trigger && trigger.isConnected ) { trigger.focus(); } } );
		$( 'body' ).append( $dialog );
		$dialog[0].showModal();
		$cancel.trigger( 'focus' );
	}

	async function loopSupport( $target, code ) {
		var sent = await window.ShipBGConcierge.open( { carrier: carrierLoop.carrier, errorCode: code || '' } );
		if ( sent ) {
			$target.replaceWith( $( '<div>', { class: 'notice notice-success inline', role: 'status' } ).append( $( '<p>', { text: config.i18n.hubSupportSent } ) ) );
		}
	}

	function renderStep5() {
		var $error = $( '#shipbg-preflight-error' );
		var $list = $( '#shipbg-preflight-list' );
		var busy = false;
		var ready = false;
		var appearanceReady = false;
		var appearanceBusy = false;

		function updateNext() {
			$( '#shipbg-wizard-next' ).prop( 'disabled', busy || appearanceBusy || ! ready || ! appearanceReady );
		}
		window.ShipBGCheckoutExperience.mount( document.getElementById( 'shipbg-checkout-experience' ), function ( state ) {
			appearanceReady = state.ready;
			appearanceBusy = state.busy;
			updateNext();
		} );

		function showError( error, retry ) {
			showProblem( $error, error, { retry: retry } );
		}
		async function loadChecks() {
			var res = await window.ShipBGRestClient.get( 'wizard/preflight', { _locale: 'user' } );
			if ( ! res.success || ! res.data ) { throw new Error( 'Preflight response has no data' ); }
			$list.empty();
			Object.keys( res.data ).forEach( function ( id ) {
				var check = res.data[ id ];
				var $row = $( '<div>', { class: 'shipbg-store-check', 'data-check': id } ).toggleClass( 'is-ok', check.ok );
				$row.append( $( '<span>', { class: 'shipbg-store-check-icon', text: check.ok ? '✓' : '!', 'aria-hidden': 'true' } ), $( '<span>', { class: 'shipbg-store-check-copy', text: check.label } ) );
				if ( ! check.ok ) {
					var endpoints = { fix_phone: 'wizard/fix-phone', setup_zones: 'wizard/zone', set_default_location: 'wizard/default-location' };
					if ( check.fixable && endpoints[ check.fixAction ] ) {
						var $fix = hubButton( config.i18n.checkoutFix, function () {
							perform( async function () { await window.ShipBGRestClient.post( endpoints[ check.fixAction ] + '?_locale=user' ); await loadChecks(); }, $fix );
						} );
						$row.append( $fix );
					} else if ( check.fixUrl ) {
						$row.append( $( '<a>', { class: 'button', href: check.fixUrl, text: check.fixLabel ? check.fixLabel : config.i18n.checkoutFix } ) );
					}
				}
				$list.append( $row );
			} );
		}
		async function perform( operation, $trigger ) {
			if ( busy ) { return; }
			busy = true;
			$error.prop( 'hidden', true );
			updateNext();
			var finish = carrierFeedback( $list, $trigger || $() );
			try { await operation(); }
			catch ( error ) { showError( error, function () { perform( operation, $trigger ); } ); }
			finally { busy = false; finish(); updateNext(); }
		}
		perform( async function () {
			await loadChecks();
			ready = true;
		} );
	}

	function renderStep6() {
		$( '#shipbg-wizard-next' ).hide();
		$( '.shipbg-wizard-finish-target' ).off( 'click' ).on( 'click', function () {
			var targetUrl = $( this ).data( 'target-url' ) || '';
			$( '.shipbg-wizard-finish-target' ).prop( 'disabled', true );
			$( '#shipbg-finish-error' ).prop( 'hidden', true );
			window.ShipBGRestClient.post( 'wizard/finish' ).then( function ( res ) {
				if ( res.success && res.data && res.data.redirect ) {
					window.location = targetUrl || res.data.redirect;
				}
			} ).catch( function ( error ) {
				$( '.shipbg-wizard-finish-target' ).prop( 'disabled', false );
				showProblem( $( '#shipbg-finish-error' ), error, { retry: function () { $( '.shipbg-wizard-finish-target' ).first().trigger( 'click' ); } } );
			} );
		} );
	}

	if ( document.getElementById( 'shipbg-wizard' ) ) { init(); }
	else { $( init ); }
} )( jQuery );
