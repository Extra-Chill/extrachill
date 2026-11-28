/**
 * Link Page /edit shell.
 *
 * The page is only served with a local WordPress session (the theme header
 * reflects it). The owner's API lives on the owner's host, so this shell asks
 * the local session for a short-lived bearer token (same-origin `tokenUrl`),
 * fetches the editor configuration with it, routes wp.apiFetch to the owner
 * API with the token, loads the owner adapter scripts and mounts the editor.
 * The token stays in memory and is refreshed from the session before it
 * expires, so a long edit never loses unsaved changes.
 */
( function () {
	'use strict';

	const settings = window.ecLinkPageEditShell || {};
	const REFRESH_MARGIN_MS = 5 * 60 * 1000;
	let current = null;

	function statusEl() {
		return document.getElementById( 'ec-link-page-edit-status' );
	}

	function showStatus( message ) {
		const el = statusEl();
		el.hidden = false;
		el.querySelector( 'p' ).textContent = message;
		return el.querySelector( 'p' );
	}

	function sameOrigin( value ) {
		const url = new URL( value, window.location.href );
		if ( url.origin !== window.location.origin ) {
			throw new Error( 'Expected a same-origin token endpoint' );
		}
		return url;
	}

	async function fetchToken() {
		const response = await window.fetch( sameOrigin( settings.tokenUrl ).href, {
			credentials: 'same-origin',
			cache: 'no-store',
			headers: { 'X-EC-Link-Session': '1' },
		} );
		if ( 401 === response.status ) {
			const error = new Error( 'signed-out' );
			error.signedOut = true;
			throw error;
		}
		if ( ! response.ok ) {
			throw new Error( 'token' );
		}
		const { token, expires_at: expiresAt } = await response.json();
		if ( ! token ) {
			throw new Error( 'token' );
		}
		current = {
			token,
			expiresAt: expiresAt ? expiresAt * 1000 : Date.now() + 15 * 60 * 1000,
		};
		scheduleRefresh();
		return current;
	}

	function scheduleRefresh() {
		const wait = current.expiresAt - REFRESH_MARGIN_MS - Date.now();
		if ( wait > 0 && wait < 2147483647 ) {
			window.setTimeout( function () {
				fetchToken().catch( function ( error ) {
					if ( error.signedOut ) {
						showStatus( 'You were signed out. Save your work elsewhere, then reload this page.' );
					}
				} );
			}, wait );
		}
	}

	/**
	 * Route every wp.apiFetch call to the owner API with the current token.
	 *
	 * @param {string} apiRoot Owner REST API root URL.
	 */
	function configureApiFetch( apiRoot ) {
		const root = String( apiRoot || '' ).replace( /\/+$/, '' );
		window.wp.apiFetch.use( function ( options, next ) {
			const request = Object.assign( {}, options );
			if ( typeof request.path === 'string' && ! request.url ) {
				request.url = root + '/' + request.path.replace( /^\/+/, '' );
			}
			delete request.path;
			request.credentials = 'omit';
			request.headers = Object.assign( {}, request.headers, {
				Authorization: 'Bearer ' + current.token,
			} );
			return next( request );
		} );
	}

	function loadScript( script ) {
		return new Promise( function ( resolve, reject ) {
			const el = document.createElement( 'script' );
			el.src = script.src;
			el.onload = resolve;
			el.onerror = reject;
			document.body.appendChild( el );
		} );
	}

	async function start() {
		try {
			if ( ! settings.configurationUrl || ! settings.tokenUrl || ! window.wp || ! window.wp.apiFetch ) {
				showStatus( 'Link Page editing is unavailable right now.' );
				return;
			}
			await fetchToken();
			const url = new URL( settings.configurationUrl );
			const query = new URLSearchParams( window.location.search );
			url.searchParams.set( 'link_page_id', parseInt( query.get( 'link_page' ), 10 ) || 0 );
			const response = await window.fetch( url.href, {
				headers: { Authorization: 'Bearer ' + current.token },
				credentials: 'omit',
				cache: 'no-store',
			} );
			if ( ! response.ok ) {
				throw new Error( 'configuration' );
			}
			const configuration = await response.json();
			if ( ! configuration.available ) {
				const status = showStatus( 'Your account does not manage a link page yet. ' );
				const join = document.createElement( 'a' );
				join.href = settings.joinUrl;
				join.textContent = 'Get your link page';
				status.appendChild( join );
				return;
			}
			configureApiFetch( configuration.apiRoot );
			for ( const script of configuration.scripts || [] ) {
				await loadScript( script );
			}
			window.ExtraChillLinkPageEditor.mount(
				document.getElementById( 'ec-link-page-edit-root' ),
				configuration
			);
			statusEl().hidden = true;
		} catch ( error ) {
			showStatus(
				error && error.signedOut
					? 'Your session ended. Reload this page to sign in again.'
					: 'The editor could not load. Please reload the page.'
			);
		}
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
} )();
