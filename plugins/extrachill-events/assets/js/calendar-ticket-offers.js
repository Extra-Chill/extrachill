/* global ecCalendarTicketOffers */
( function () {
	'use strict';

	const selector =
		'.data-machine-events-wrapper .data-machine-event-title a[href]';
	const batchSize = Number( ecCalendarTicketOffers.batchSize );
	const seen = new WeakSet();
	const pending = new Set();
	let loading = false;

	function eventKey( url ) {
		return url.origin + url.pathname.replace( /\/$/, '' ) + url.search;
	}

	// Mark calendars busy while their ticket offers load, so assistive tech
	// (and anything reading the listing) knows the cards are still changing.
	function setBusy( busy ) {
		for ( const wrapper of document.querySelectorAll(
			'.data-machine-events-wrapper'
		) ) {
			if ( busy ) {
				wrapper.setAttribute( 'aria-busy', 'true' );
			} else {
				wrapper.removeAttribute( 'aria-busy' );
			}
		}
	}

	async function updateCards() {
		if ( loading ) {
			return;
		}
		loading = true;
		setBusy( true );
		while ( pending.size ) {
			const references = new Set();
			const links = [];
			for ( const link of pending ) {
				pending.delete( link );
				if ( ! link.isConnected ) {
					continue;
				}
				const url = new URL( link.href );
				if ( url.origin !== window.location.origin || url.hash ) {
					continue;
				}
				const reference =
					url.searchParams.get( 'p' ) ||
					url.searchParams.get( 'data_machine_events' ) ||
					url.pathname.split( '/' ).filter( Boolean ).pop();
				if ( ! reference ) {
					continue;
				}
				references.add( reference );
				links.push( link );
				if ( references.size >= batchSize ) {
					break;
				}
			}
			if ( ! links.length ) {
				continue;
			}

			const endpoint = new URL( ecCalendarTicketOffers.url );
			for ( const reference of references ) {
				endpoint.searchParams.append( 'input[events][]', reference );
			}

			try {
				const response = await fetch( endpoint, {
					method: ecCalendarTicketOffers.method,
					cache: 'no-store',
				} );
				if ( ! response.ok ) {
					continue;
				}
				const { offers } = await response.json();
				const byUrl = new Map(
					offers.map( ( offer ) => [
						eventKey( new URL( offer.url ) ),
						offer,
					] )
				);
				for ( const link of links ) {
					const offer = byUrl.get( eventKey( new URL( link.href ) ) );
					if ( ! offer || ! link.isConnected ) {
						continue;
					}
					const target = link
						.closest( '.data-machine-event-item' )
						?.querySelector( '.data-machine-more-info-button' );
					if ( ! target ) {
						continue;
					}
					const action = document.createElement(
						offer.state === 'open' ? 'a' : 'span'
					);
					action.textContent = offer.label;
					if ( offer.state === 'open' ) {
						const checkout = new URL( link.href );
						checkout.hash = 'buy-tickets';
						action.href = checkout.href;
						action.className = 'button-1 button-small';
					} else {
						action.className = 'notice notice-info';
					}
					target.before( action );
				}
			} catch {
				// Keep the ordinary event and More Info links if offers are unavailable.
			}
		}
		loading = false;
		setBusy( false );
	}

	function scanCards() {
		for ( const link of document.querySelectorAll( selector ) ) {
			if ( ! seen.has( link ) ) {
				seen.add( link );
				pending.add( link );
			}
		}
		updateCards();
	}

	// The same calendar replaces cards after filtering and inserts lazy cards on scroll.
	new window.MutationObserver( ( records ) => {
		if (
			records.some( ( record ) =>
				Array.from( record.addedNodes ).some(
					( node ) =>
						node.nodeType === 1 &&
						( node.matches( selector ) ||
							node.querySelector( selector ) )
				)
			)
		) {
			scanCards();
		}
	} ).observe( document.body, { childList: true, subtree: true } );
	scanCards();
} )();
