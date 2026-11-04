/**
 * Pickup-locality tracker shared by the classic and optimized-classic checkout.
 *
 * An office or locker belongs to the delivery locality it was chosen in. The
 * browser form is posted whole on every review and on submit, so the check
 * lives here and the server keeps no history of its own.
 *
 * Loaded as a classic script (handle `shipbg-pickup-locality`, depends on
 * `jquery`) and imported for its side effect by the bundle.
 */
( function ( root ) {
	'use strict';

	if ( root.ShipBGPickupLocality ) {
		return;
	}

	/**
	 * @param {Object}   adapters
	 * @param {Function} adapters.readLocality Returns `{ city, postcode }` of the address the order ships to.
	 * @param {Function} adapters.readPoint    Returns the selected office or locker id, '' when none.
	 * @param {Function} adapters.clear        Drops the pickup selection from the form.
	 */
	function create( { readLocality, readPoint, clear } ) {
		const $ = root.jQuery;

		// The office or locker in the form and the locality it was bound to when
		// it became the selected point (a customer pick, a rendered fragment or
		// page load). `requestLocality` is the locality the most recent
		// update_order_review request was serialized with, read when it is sent:
		// the fragment answering it was rendered for that locality, not for what
		// the customer may have typed since. null until a request was sent.
		let bound = { point: '', locality: '' };
		let requestLocality = null;

		// City: trimmed, whitespace collapsed, case-folded. Postcode: no
		// whitespace, uppercase.
		function locality() {
			const raw = readLocality();
			const city = String( raw.city || '' )
				.trim()
				.replace( /\s+/g, ' ' )
				.toLocaleLowerCase();
			const postcode = String( raw.postcode || '' )
				.replace( /\s+/g, '' )
				.toLocaleUpperCase();

			return city + '|' + postcode;
		}

		// The review URL as WooCommerce's checkout.js builds it, so a rewritten
		// endpoint matches too. Without wc_checkout_params that checkout does not
		// run and nothing is hooked. Requests sent with `global: false` fire no
		// ajaxSend and are out of scope.
		if ( root.wc_checkout_params ) {
			const reviewUrl = root.wc_checkout_params.wc_ajax_url
				.toString()
				.replace( '%%endpoint%%', 'update_order_review' );
			$( root.document ).on(
				'ajaxSend',
				function ( event, xhr, settings ) {
					if ( settings && settings.url === reviewUrl ) {
						requestLocality = locality();
					}
				}
			);
		}

		function bind() {
			const point = String( readPoint() || '' );
			bound = { point, locality: point ? locality() : '' };
		}

		function forget() {
			bound = { point: '', locality: '' };
		}

		return {
			bind,

			// Drop the pickup selection and forget its binding.
			clear() {
				clear();
				forget();
			},

			// A fragment is stale when the form's delivery locality moved on after
			// the request that produced it was sent.
			isStale() {
				return (
					requestLocality !== null && requestLocality !== locality()
				);
			},

			// A fragment rendered a selection (a server-preselected
			// recommendation, or the value kept from before): bind a point that is
			// not bound yet to the locality of the request that produced it.
			bindRendered() {
				const point = String( readPoint() || '' );
				if ( point !== bound.point ) {
					const rendered =
						requestLocality !== null ? requestLocality : locality();
					bound = { point, locality: point ? rendered : '' };
				}
			},

			// Runs right before a review request is serialized and right before
			// the submit: an office or locker whose bound locality differs from
			// the current delivery locality is dropped.
			drop() {
				const point = String( readPoint() || '' );
				if ( point === '' ) {
					forget();
					return;
				}
				if ( bound.point !== point ) {
					bind();
					return;
				}
				if ( bound.locality === locality() ) {
					return;
				}
				clear();
				forget();
			},
		};
	}

	root.ShipBGPickupLocality = Object.freeze( { create } );
} )( window );
