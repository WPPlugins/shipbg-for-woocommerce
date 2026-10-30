/* global shipbgOrderBatches, ShipBGActivity */
( function ( $ ) {
	'use strict';
	var config = shipbgOrderBatches;
	var text = config.i18n;
	var currentBatch = null;
	var acknowledged = false;
	var dismissed = false;
	var pollTimer;
	var corner;
	var history = $( '.shipbg-batch' );
	var refreshedShipments = new Map();
	var refreshingCells = false;

	function format( template, ...args ) {
		var index = 0;
		return template.replace( /%(\d+)\$[sd]|%[sd]/g, ( match, position ) => String( args[ position ? position - 1 : index++ ] ) );
	}

	function request( method, path, data ) {
		return $.ajax( {
			url: config.restUrl + path,
			method,
			contentType: 'application/json',
			data: data ? JSON.stringify( data ) : undefined,
			headers: { 'X-WP-Nonce': config.nonce },
		} ).then( response => response.data );
	}

	function documentUrl( id, document ) {
		return config.restUrl + '/' + encodeURIComponent( id ) + '/documents/' + document + '?_wpnonce=' + encodeURIComponent( config.nonce );
	}

	function isRunning( batch ) {
		return batch.status === 'running' || batch.documents_status !== 'ready';
	}

	function acknowledge( batch ) {
		if ( isRunning( batch ) || acknowledged ) { return; }
		request( 'POST', '/' + batch.id + '/seen' ).done( () => {
			if ( currentBatch && currentBatch.id === batch.id ) { acknowledged = true; }
		} ).fail( showError );
	}

	function showError( xhr ) {
		if ( dismissed ) { return; }
		var message = xhr.responseJSON ? xhr.responseJSON.message : xhr instanceof Error ? xhr.message : xhr.statusText;
		corner.error( text.loadError + ' ' + message );
	}

	function job( batch ) {
		var running = isRunning( batch );
		var problems = batch.counts.needs_fix + batch.counts.failed;
		var created = new Date( batch.created_at );
		var date = created.toDateString() === new Date().toDateString() ? text.today : new Intl.DateTimeFormat( config.locale, { day: 'numeric', month: 'short' } ).format( created );
		var time = new Intl.DateTimeFormat( config.locale, { hour: '2-digit', minute: '2-digit', hour12: false } ).format( created );
		var actions = [];
		var links = [];
		if ( batch.documents_status === 'ready' ) {
			batch.documents.packs.forEach( pack => {
				actions.push( {
					label: batch.documents.packs.length === 1 ? format( text.print, pack.pages ) : format( text.printSize, pack.pages, pack.paper ),
					href: documentUrl( batch.id, 'labels/' + encodeURIComponent( pack.key ) ),
					newTab: true,
				} );
			} );
			if ( batch.documents.packing_list ) {
				links.push( { label: text.packingList, href: documentUrl( batch.id, 'packing-list' ), newTab: true } );
			}
		}
		return {
			id: batch.id,
			title: date + ' ' + time + ' · ' + format( text.orderCount, batch.total ),
			running,
			progress: { done: batch.finished, total: batch.total },
			problems,
			summary: running ? ( batch.documents_status === 'building' ? text.documentsWait : text.creating + '… ' + format( text.progress, batch.finished, batch.total ) ) : format( text.readySummary, batch.counts.ready, batch.total ),
			actions,
			links,
			secondaryTitle: format( text.skippedGroup, batch.counts.skipped ),
			completedTitle: format( text.readyGroup, batch.counts.ready ),
			problemTitle: format( text.attention, problems ),
			liveTitle: text.liveOrders,
			rows: batch.items.filter( item => item.status !== 'resolved' ).map( item => {
				var problem = item.status === 'needs_fix' || item.status === 'failed';
				var unknown = item.reason && item.reason.code === 'create_outcome_unknown';
				var orderUrl = config.orderUrl.replace( '%d', encodeURIComponent( item.external_order_id ) );
				var details = [];
				if ( item.shipment ) {
					details.push( config.carriers[ item.shipment.carrier ] );
					if ( item.shipment.tracking_code ) { details.push( item.shipment.tracking_code ); }
				} else if ( ! problem ) {
					details.push( text.statuses[ item.status ] );
				}
				if ( problem && item.reason ) { details.push( item.reason.message ); }
				return {
					id: item.external_order_id,
					state: item.status,
					stateLabel: text.statuses[ item.status ],
					label: '#' + item.order_ref,
					customer: item.customer_name,
					orderLink: orderUrl,
					problem,
					instruction: problem ? ( unknown ? text.unknownOutcome : item.retryable ? text.tryAgain : text.checkOrder ) : '',
					message: details.join( ' · ' ),
					secondary: item.status === 'skipped',
					collapsed: ! running && item.status === 'ready',
					link: { label: unknown ? text.checkCarrier : problem ? text.fix : text.open, href: orderUrl },
					action: item.status === 'failed' && item.retryable === true ? {
						label: text.retry,
						run: () => request( 'POST', '/' + batch.id + '/retry', { order_ids: [ Number( item.external_order_id ) ] } ).done( updated => {
						if ( currentBatch && currentBatch.id === updated.id ) {
							acknowledged = false;
							currentBatch = updated;
							render();
						}
						if ( history.length && history.data( 'batchId' ) === updated.id ) { ShipBGActivity.renderJob( history, job( updated ) ); }
						} ).fail( showError ),
					} : null,
				};
			} ),
		};
	}

	function render() {
		corner.update( currentBatch && ! dismissed ? job( currentBatch ) : null );
		refreshShipmentCells();
		if ( currentBatch && history.length && history.data( 'batchId' ) === currentBatch.id ) {
			ShipBGActivity.renderJob( history, job( currentBatch ) );
		}
	}

	function refreshShipmentCells() {
		if ( refreshingCells || ! currentBatch ) { return; }
		var cells = new Map();
		currentBatch.items.forEach( item => {
			if ( ! item.linkable || ! item.shipment || refreshedShipments.get( item.external_order_id ) === item.shipment.id ) { return; }
			var id = Number( item.external_order_id );
			var $cell = $( '#order-' + id + ' .column-shipbg_shipment, #post-' + id + ' .column-shipbg_shipment' );
			if ( ! $cell.length ) { return; }
			$cell.attr( 'aria-busy', 'true' ).find( '[data-shipbg-action="create"]' ).prop( 'disabled', true );
			cells.set( item.external_order_id, { $cell, shipment: item.shipment.id } );
		} );
		if ( ! cells.size ) { return; }
		refreshingCells = true;
		$.ajax( { url: window.location.href, dataType: 'html', cache: false } ).done( html => {
			var page = new DOMParser().parseFromString( html, 'text/html' );
			cells.forEach( ( cell, id ) => {
				var fresh = page.querySelector( '#order-' + Number( id ) + ' .column-shipbg_shipment, #post-' + Number( id ) + ' .column-shipbg_shipment' );
				if ( ! fresh || fresh.querySelector( '[data-shipbg-action="create"]' ) ) {
					if ( ! dismissed ) { corner.error( text.loadError ); }
					return;
				}
				cell.$cell.replaceWith( fresh );
				refreshedShipments.set( id, cell.shipment );
			} );
		} ).fail( showError ).always( () => { refreshingCells = false; } );
	}

	function load() {
		if ( dismissed ) { return; }
		request( 'GET', '/activity' ).done( batch => {
			if ( dismissed ) { return; }
			var previous = currentBatch;
			if ( ! batch || ! previous || previous.id !== batch.id ) {
				acknowledged = false;
				dismissed = false;
			}
			currentBatch = batch;
			render();
			if ( ! batch ) { return; }
			if ( ! isRunning( batch ) && ! acknowledged && ( ! batch.seen || ( previous && previous.id === batch.id && isRunning( previous ) ) ) ) {
				corner.open();
				acknowledge( batch );
			}
			if ( isRunning( batch ) || batch.counts.needs_fix + batch.counts.failed > 0 ) {
				pollTimer = window.setTimeout( () => { if ( ! document.hidden ) { load(); } else { schedule(); } }, config.pollInterval );
			} else if ( previous && previous.id === batch.id && previous.counts.needs_fix + previous.counts.failed > 0 && acknowledged ) {
				dismissed = true;
				render();
			}
		} ).fail( xhr => { showError( xhr ); schedule(); } );
	}

	function schedule() {
		if ( ! dismissed ) { pollTimer = window.setTimeout( load, config.pollInterval * 3 ); }
	}

	$( function () {
		corner = new ShipBGActivity( {
			text,
			logoUrl: config.logoUrl,
			historyUrl: config.pageUrl,
			onDismiss: () => {
				var id = currentBatch ? currentBatch.id : config.activity ? config.activity.id : null;
				dismissed = true;
				window.clearTimeout( pollTimer );
				return id;
			},
			onUndo: () => {
				dismissed = false;
				if ( ! currentBatch || isRunning( currentBatch ) || currentBatch.counts.needs_fix + currentBatch.counts.failed > 0 ) {
					pollTimer = window.setTimeout( load, config.pollInterval );
				}
			},
			onConfirmDismissal: ( id, leaving ) => {
				if ( ! id ) { return Promise.resolve(); }
				if ( ! leaving ) { return request( 'POST', '/' + id + '/dismiss' ); }
				return window.fetch( config.restUrl + '/' + id + '/dismiss', {
					method: 'POST',
					headers: { 'X-WP-Nonce': config.nonce },
					credentials: 'same-origin',
					keepalive: true,
				} ).then( async response => {
					if ( ! response.ok ) { throw { responseJSON: await response.json(), statusText: response.statusText }; }
				} );
			},
			onDismissError: xhr => {
				showError( xhr );
				corner.open();
			},
		} );
		if ( config.activity ) { load(); }
		if ( history.length && ( ! config.activity || config.activity.id !== history.data( 'batchId' ) ) ) {
			request( 'GET', '/' + history.data( 'batchId' ) ).done( batch => ShipBGActivity.renderJob( history, job( batch ) ) ).fail( showError );
		}
	} );
} )( jQuery );
