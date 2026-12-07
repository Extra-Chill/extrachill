/**
 * "Manage your profile" for an artist's managers on Events artist pages
 * (extrachill#2336).
 *
 * The page carries the same hidden link for every visitor (it is page-cached
 * for logged-out visitors). Only a logged-in browser asks whether it manages
 * the bound profile: a REST nonce is fetched at runtime, then the existing
 * artist permissions route answers. A manager sees the link to the artist
 * manager instead of the public "Where should you play next?" link.
 */
( function () {
	'use strict';

	function fetchNonce( url ) {
		return fetch( url, { credentials: 'same-origin' } )
			.then( function ( response ) {
				return response.ok ? response.text() : '';
			} )
			.then( function ( nonce ) {
				nonce = String( nonce || '' ).trim();
				return /^[a-f0-9]{10}$/.test( nonce ) ? nonce : '';
			} );
	}

	function reveal( root ) {
		root.hidden = false;
		// The public lookup link on the same archive header.
		const publicLink = document.querySelector(
			'a[data-ec-track="where_to_play_link"][data-ec-track-placement="events_artist_archive"]'
		);
		if ( publicLink && publicLink.parentNode ) {
			publicLink.parentNode.hidden = true;
		}
	}

	function init() {
		const root = document.querySelector( '[data-artist-manage]' );
		if ( ! root || ! document.body.classList.contains( 'logged-in' ) ) {
			return;
		}
		fetchNonce( root.getAttribute( 'data-nonce-url' ) )
			.then( function ( nonce ) {
				if ( ! nonce ) {
					return null;
				}
				return fetch( root.getAttribute( 'data-permissions-url' ), {
					credentials: 'same-origin',
					headers: { 'X-WP-Nonce': nonce },
				} ).then( function ( response ) {
					return response.ok ? response.json() : null;
				} );
			} )
			.then( function ( body ) {
				if ( body && true === body.can_edit ) {
					reveal( root );
				}
			} )
			.catch( function () {
				// Non-managers and failures keep the public link.
			} );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
