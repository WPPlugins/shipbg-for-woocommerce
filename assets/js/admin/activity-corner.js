/* global jQuery */
( function ( $, window ) {
	'use strict';
	function link( action, className ) {
		return $( '<a>' ).addClass( className ).text( action.label ).attr( {
			href: action.href,
			target: action.newTab ? '_blank' : null,
			rel: action.newTab ? 'noopener' : null,
		} );
	}

	function icon( name ) {
		return $( '<span aria-hidden="true">' ).addClass( 'dashicons dashicons-' + name );
	}

	function row( item ) {
		var symbols = { pending: '·', processing: '', ready: '✓', needs_fix: '!', failed: '!', skipped: '✓' };
		var $row = $( '<li class="shipbg-activity__row">' ).attr( { 'data-state': item.state, 'data-order-id': item.id } );
		var $title = $( '<div class="shipbg-activity__row-title">' ).append( link( { label: item.label, href: item.orderLink }, '' ) );
		if ( item.customer ) { $title.append( $( '<span>' ).text( item.customer ) ); }
		var $body = $( '<div class="shipbg-activity__row-body">' ).append( $title );
		if ( item.instruction ) { $body.append( $( '<p class="shipbg-activity__instruction">' ).text( item.instruction ) ); }
		$body.append( $( '<div class="shipbg-activity__message">' ).text( item.message ) );
		if ( item.action ) {
			$body.append( $( '<button type="button" class="button shipbg-activity__retry">' ).text( item.action.label ).on( 'click', function () {
				var $button = $( this ).prop( 'disabled', true );
				item.action.run().always( () => $button.prop( 'disabled', false ) );
			} ) );
		} else if ( item.link && ( item.secondary || item.problem ) ) {
			$body.append( link( item.link, 'shipbg-activity__row-link' ) );
		}
		return $row.append( $( '<span class="shipbg-activity__state">' ).attr( 'aria-label', item.stateLabel ).text( symbols[ item.state ] ), $body );
	}

	function rows( items ) {
		return $( '<ul class="shipbg-activity__rows">' ).append( items.map( row ) );
	}

	function disclosure( className, title, items, open ) {
		return $( '<details>' ).addClass( className ).prop( 'open', open ).append(
			$( '<summary>' ).append( $( '<span>' ).text( title ), icon( 'arrow-down-alt2' ) ), rows( items )
		);
	}

	function renderJob( $root, job ) {
		var signature = JSON.stringify( job );
		if ( $root.data( 'signature' ) === signature ) { return; }
		var readyOpen = $root.find( '.shipbg-activity__completed' ).prop( 'open' ) === true;
		var skippedOpen = $root.find( '.shipbg-activity__secondary' ).prop( 'open' ) === true;
		$root.data( 'signature', signature ).empty();
		$root.append( $( '<h3 class="shipbg-activity__title">' ).text( job.title ) );
		$root.append( $( '<p class="shipbg-activity__summary" role="status">' ).text( job.summary ) );
		if ( job.running ) {
			$root.append( $( '<progress class="shipbg-activity__progress">' ).attr( { max: job.progress.total, value: job.progress.done, 'aria-label': job.summary } ) );
		}
		if ( job.actions.length ) {
			$root.append( $( '<div class="shipbg-activity__actions">' ).append( job.actions.map( action => link( action, 'button button-primary shipbg-activity__primary' ) ) ) );
		}
		if ( job.links.length ) {
			$root.append( $( '<div class="shipbg-activity__links">' ).append( job.links.map( action => link( action, '' ) ) ) );
		}
		var problems = job.rows.filter( item => item.problem );
		if ( problems.length ) {
			$root.append( $( '<section class="shipbg-activity__problems">' ).append( $( '<h4>' ).text( job.problemTitle ), rows( problems ) ) );
		}
		var live = job.rows.filter( item => ! item.problem && ! item.secondary && ! item.collapsed );
		if ( live.length ) {
			$root.append( $( '<section class="shipbg-activity__live">' ).append( $( '<h4>' ).text( job.liveTitle ), rows( live ) ) );
		}
		var completed = job.rows.filter( item => item.collapsed );
		if ( completed.length ) { $root.append( disclosure( 'shipbg-activity__completed', job.completedTitle, completed, readyOpen ) ); }
		var secondary = job.rows.filter( item => item.secondary );
		if ( secondary.length ) { $root.append( disclosure( 'shipbg-activity__secondary', job.secondaryTitle, secondary, skippedOpen ) ); }
	}

	function Activity( options ) {
		var $root = $( '<aside class="shipbg-activity" hidden>' ).attr( 'aria-label', 'ShipBG' ).appendTo( 'body' );
		var $pill = $( '<button type="button" class="shipbg-activity__pill" aria-expanded="false" aria-controls="shipbg-activity-panel">' ).attr( 'title', options.text.cornerLabel );
		var $dismiss = $( '<button type="button" class="shipbg-activity__pill-dismiss">' ).attr( { 'aria-label': options.text.dismiss, title: options.text.dismiss } ).append( icon( 'no-alt' ) );
		var $launcher = $( '<div class="shipbg-activity__launcher">' );
		var $logo = $( '<img class="shipbg-activity__logo" alt="" width="28" height="28">' ).attr( 'src', options.logoUrl );
		var $ring = $( '<span class="shipbg-activity__ring" aria-hidden="true">' );
		var $count = $( '<span class="shipbg-activity__pill-label">' );
		var $panel = $( '<section class="shipbg-activity__panel" id="shipbg-activity-panel" hidden>' );
		var $close = $( '<button type="button" class="shipbg-activity__close">' ).attr( { 'aria-label': options.text.dismiss, title: options.text.dismiss } ).append( icon( 'no-alt' ) );
		var $minimise = $( '<button type="button" class="shipbg-activity__minimise">' ).attr( { 'aria-label': options.text.collapse, title: options.text.collapse } ).append( icon( 'minus' ) );
		var $header = $( '<header class="shipbg-activity__header">' ).append( $logo.clone(), $( '<div class="shipbg-activity__heading">' ).append( $( '<span>' ).text( 'ShipBG' ), $( '<h2>' ).text( options.text.shipments ) ), $minimise, $close );
		var $job = $( '<section class="shipbg-activity__job">' );
		var $body = $( '<div class="shipbg-activity__body">' ).append( $job );
		var $error = $( '<p class="shipbg-activity__error" role="alert" hidden>' );
		$panel.append( $header, $error, $body, link( { label: options.text.history, href: options.historyUrl }, 'shipbg-activity__history' ) );
		$root.append( $panel, $launcher.append( $pill.append( $logo, $( '<strong>' ).text( 'ShipBG' ), $count, $ring ), $dismiss ) );
		var $snackbar = $( '<div class="shipbg-activity-snackbar" hidden>' ).appendTo( 'body' );
		var $announcement = $( '<span role="status" aria-live="polite" aria-atomic="true">' );
		var $undo = $( '<button type="button" class="button-link">' ).text( options.text.undo );
		$snackbar.append( $announcement, $undo );
		var undoState = null;
		var undoTimer = null;
		var remaining = 0;
		var started = 0;
		var hovered = false;
		var expanded = false;
		function toggle( value ) {
			expanded = value;
			$panel.prop( 'hidden', ! value );
			$pill.attr( 'aria-expanded', String( value ) );
			$root.toggleClass( 'is-open', value );
		}
		function collapse() {
			toggle( false );
			$pill.trigger( 'focus' );
		}
		function hideSnackbar() {
			window.clearTimeout( undoTimer );
			undoTimer = null;
			$snackbar.prop( 'hidden', true );
			$announcement.empty();
		}
		function restore( state ) {
			hideSnackbar();
			$root.prop( 'hidden', false );
			toggle( state.expanded );
			options.onUndo();
			if ( state.focus && state.focus.isConnected ) { state.focus.focus(); }
		}
		function confirmDismissal( leaving ) {
			if ( ! undoState ) { return; }
			var state = undoState;
			undoState = null;
			hideSnackbar();
			options.onConfirmDismissal( state.data, leaving ).catch( error => {
				restore( state );
				options.onDismissError( error );
			} );
		}
		function pauseUndo() {
			if ( undoTimer === null ) { return; }
			window.clearTimeout( undoTimer );
			undoTimer = null;
			remaining -= window.performance.now() - started;
		}
		function resumeUndo() {
			if ( ! undoState || undoTimer !== null || hovered || $snackbar[ 0 ].contains( document.activeElement ) ) { return; }
			started = window.performance.now();
			undoTimer = window.setTimeout( () => confirmDismissal( false ), Math.max( 0, remaining ) );
		}
		$pill.on( 'click', () => { if ( expanded ) { collapse(); } else { toggle( true ); } } );
		$close.add( $dismiss ).on( 'click', event => {
			undoState = { expanded, focus: document.activeElement, data: options.onDismiss() };
			$root.prop( 'hidden', true );
			$snackbar.prop( 'hidden', false );
			window.requestAnimationFrame( () => { if ( undoState ) { $announcement.text( options.text.dismissed ); } } );
			remaining = 8000;
			hovered = $snackbar.is( ':hover' );
			if ( event.detail === 0 ) { $undo.trigger( 'focus' ); }
			resumeUndo();
		} );
		$undo.on( 'click', () => {
			if ( ! undoState ) { return; }
			var state = undoState;
			undoState = null;
			restore( state );
		} );
		$snackbar.on( 'mouseenter', () => { hovered = true; pauseUndo(); } ).on( 'mouseleave', () => { hovered = false; resumeUndo(); } );
		$snackbar.on( 'focusin', pauseUndo ).on( 'focusout', () => window.setTimeout( resumeUndo, 0 ) );
		$( window ).on( 'pagehide.shipbg-activity', () => confirmDismissal( true ) );
		$minimise.on( 'click', collapse );
		$root.on( 'keydown', event => { if ( event.key === 'Escape' ) { collapse(); } } );
		$( document ).on( 'pointerdown.shipbg-activity', event => { if ( expanded && ! $root[ 0 ].contains( event.target ) ) { toggle( false ); } } );
		this.open = () => toggle( true );
		this.error = message => { $root.prop( 'hidden', false ); $error.text( message ).prop( 'hidden', false ); $count.text( options.text.loadError ); };
		this.update = job => {
			$error.prop( 'hidden', true );
			$root.prop( 'hidden', ! job );
			if ( ! job ) { return; }
			var running = job.running;
			var done = job.progress.done;
			var total = job.progress.total;
			var problems = job.problems;
			var progress = options.text.progress.replace( '%1$d', done ).replace( '%2$d', total );
			var problemText = problems === 1 ? options.text.oneProblem : options.text.problems.replace( '%d', problems );
			$count.text( running ? options.text.shipments + ' · ' + progress : problems ? problemText : options.text.shipments + ' · ' + options.text.done );
			$pill.attr( 'aria-label', options.text.cornerLabel + '. ' + $count.text() );
			$ring.toggleClass( 'is-complete', ! running ).toggleClass( 'has-problems', ! running && problems > 0 ).text( running ? '' : problems ? '!' : '✓' );
			$ring.css( 'background', running ? 'conic-gradient(currentColor ' + ( total ? done / total * 360 : 0 ) + 'deg, #dcdcde 0)' : '' );
			if ( $job.attr( 'data-job' ) !== job.id ) { $job.empty().removeData( 'signature' ).attr( 'data-job', job.id ); }
			renderJob( $job, job );
		};
	}
	Activity.renderJob = renderJob;
	window.ShipBGActivity = Activity;
} )( jQuery, window );
