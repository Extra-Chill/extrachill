/**
 * Public Link Page Click Tracking
 *
 * Tracks owner-projected Link Page clicks via REST API.
 * URL normalization is handled server-side. Tab navigation links are skipped:
 * tab views are recorded by the `extrachill-link-pages` store.
 */

( function () {
	'use strict';

	// Feed thumbnails come from remote feeds: drop any that fail to load so
	// the card lays out like one without an image. `error` does not bubble,
	// so listen in the capture phase; this also covers swapped tab content.
	const FEED_IMAGE = 'img.extrch-link-page-feed-image';
	document.addEventListener(
		'error',
		( event ) => {
			const target = event.target;
			if ( target && target.matches && target.matches( FEED_IMAGE ) ) {
				target.remove();
			}
		},
		true
	);
	document.querySelectorAll( FEED_IMAGE ).forEach( ( image ) => {
		if ( image.complete && 0 === image.naturalWidth ) {
			image.remove();
		}
	} );

	const body = document.body;
	const dataset = body && body.dataset ? body.dataset : null;

	const clickRestUrl = dataset ? dataset.extrchTrackingClickUrl : '';
	const linkPageId = dataset ? dataset.extrchLinkPageId : '';

	if ( ! clickRestUrl || ! linkPageId ) {
		return;
	}

	function sendBeacon( url, data ) {
		const jsonData = JSON.stringify( data );
		if ( navigator.sendBeacon ) {
			navigator.sendBeacon(
				url,
				new Blob( [ jsonData ], { type: 'application/json' } )
			);
		} else {
			fetch( url, {
				method: 'POST',
				headers: { 'Content-Type': 'application/json' },
				body: jsonData,
				keepalive: true,
			} ).catch( () => {} );
		}
	}

	// Track link clicks
	const linkContainer = document.querySelector(
		'.extrch-link-page-content-wrapper'
	);
	if ( linkContainer ) {
		linkContainer.addEventListener( 'click', ( event ) => {
			const linkElement = event.target.closest( 'a' );
			// Tab navigation is recorded as a tab view by the
			// `extrachill-link-pages` store, never as a link click.
			if (
				linkElement &&
				linkElement.href &&
				! linkElement.classList.contains( 'extrch-link-page-edit-btn' ) &&
				! linkElement.closest( '.extrch-link-page-tabs' )
			) {
				const linkTextEl = linkElement.querySelector(
					'.extrch-link-page-link-text'
				);
				const linkText = linkTextEl
					? linkTextEl.textContent.trim()
					: '';

				sendBeacon( clickRestUrl, {
					click_type: 'link_page_link',
					link_page_id: linkPageId,
					source_url: window.location.href,
					destination_url: linkElement.href,
					element_text: linkText,
				} );
			}
		} );
	}
} )();
