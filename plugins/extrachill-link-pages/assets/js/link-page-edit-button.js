/**
 * Keep the public HTML cacheable; discover edit access via the local session.
 *
 * Only visitors with an editor signal ask the same-origin session endpoint for
 * a short-lived bearer token, then check permissions on the owner's API.
 */
( function () {
	'use strict';

	const ATTEMPT = 'ecLinkEditHandoffAttempted';
	const KNOWN_EDITOR = 'ecLinkEditKnownEditor';

	function cameFromNetwork( networkUrl ) {
		if ( ! networkUrl || ! document.referrer ) {
			return false;
		}
		try {
			const network = new URL( networkUrl ).hostname;
			const from = new URL( document.referrer ).hostname;
			return from === network || from.endsWith( '.' + network );
		} catch {
			return false;
		}
	}

	function hasCookie( name, value ) {
		return Boolean( name ) && document.cookie.split( ';' ).some( ( cookie ) => {
			const entry = cookie.trim();
			return value === undefined ? entry.startsWith( name + '=' ) : entry === name + '=' + value;
		} );
	}

	/**
	 * Whether there is any signal this visitor may edit. Anonymous visitors
	 * without one make no session request at all, so public page views stay
	 * free of uncached PHP work.
	 *
	 * @param {DOMStringMap} data Edit-button settings from the host.
	 * @return {boolean} True when an editor signal is present.
	 */
	function likelyEditor( data ) {
		try {
			if ( window.localStorage.getItem( KNOWN_EDITOR ) === '1' ) {
				return true;
			}
		} catch {}
		return hasCookie( data.extrchEditorCookie, '1' ) || cameFromNetwork( data.extrchNetworkUrl );
	}

	function maybeSignIn( data ) {
		if ( ! data.extrchSessionHandoffUrl || hasCookie( data.extrchSignedOutCookie ) ) {
			return;
		}
		try {
			if ( window.sessionStorage.getItem( ATTEMPT ) ) {
				window.localStorage.removeItem( KNOWN_EDITOR );
				if ( data.extrchEditorCookie ) {
					document.cookie = data.extrchEditorCookie + '=; Max-Age=0; Path=/; SameSite=Lax';
				}
				return;
			}
			if ( ! likelyEditor( data ) ) {
				return;
			}
			window.sessionStorage.setItem( ATTEMPT, '1' );
			const url = new URL( data.extrchSessionHandoffUrl );
			url.searchParams.set( 'return', window.location.origin + window.location.pathname );
			window.location.assign( url.href );
		} catch {
			// Without a working loop guard, don't attempt automatic sign-in.
		}
	}

	async function init() {
		const data = document.body.dataset;
		if ( ! data.extrchSessionUrl || ! data.extrchPermissionsApiUrl ) {
			return;
		}
		if ( hasCookie( data.extrchSignedOutCookie ) || ! likelyEditor( data ) ) {
			return;
		}
		try {
			const sessionUrl = new URL( data.extrchSessionUrl );
			if ( sessionUrl.origin !== window.location.origin ) {
				return;
			}
			const session = await fetch( sessionUrl.href, {
				credentials: 'same-origin',
				cache: 'no-store',
				headers: { 'X-EC-Link-Session': '1' },
			} );
			if ( session.status === 401 ) {
				maybeSignIn( data );
				return;
			}
			if ( ! session.ok ) {
				return;
			}
			const { token } = await session.json();
			if ( ! token ) {
				return;
			}
			const response = await fetch( data.extrchPermissionsApiUrl, {
				credentials: 'omit',
				cache: 'no-store',
				headers: { Authorization: 'Bearer ' + token },
			} );
			if ( ! response.ok ) {
				return;
			}
			const permission = await response.json();
			if ( permission.can_edit !== true || ! permission.manage_url ) {
				return;
			}
			const editUrl = new URL( permission.manage_url );
			if ( editUrl.origin !== window.location.origin ) {
				return;
			}
			const button = document.createElement( 'a' );
			button.href = editUrl.href;
			button.className = 'extrch-link-page-edit-btn';
			button.setAttribute( 'aria-label', 'Edit link page' );
			button.innerHTML = '<i class="fas fa-pencil-alt"></i>';
			document.body.appendChild( button );
			window.sessionStorage.removeItem( ATTEMPT );
			window.localStorage.setItem( KNOWN_EDITOR, '1' );
		} catch {
			// Public Link Pages work even if editor discovery is unavailable.
		}
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
