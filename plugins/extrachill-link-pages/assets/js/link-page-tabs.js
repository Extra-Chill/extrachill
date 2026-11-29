/** Progressively enhance the server-rendered Link Page tab links. */
( function () {
	'use strict';

	const nav = document.querySelector( '.extrch-link-page-tabs' );
	const content = document.querySelector( '.extrch-link-page-tab-content' );
	const pageId = document.body.dataset.extrchLinkPageId;
	if (
		! nav || ! content || ! pageId || ! window.fetch ||
		! window.AbortController || ! content.replaceChildren
	) {
		return;
	}

	const tabLinks = Array.from( nav.querySelectorAll( 'a[href]' ) );
	const canonical = document.querySelector( 'link[rel="canonical"]' );
	const share = document.querySelector( '.extrch-share-page-trigger' );
	const pageLocation = () => window.location.pathname + window.location.search;
	let renderedLocation = pageLocation();
	let pending;

	async function showTab( url, push ) {
		pending?.abort();
		const request = new AbortController();
		pending = request;
		content.setAttribute( 'aria-busy', 'true' );
		try {
			const response = await fetch( url, {
				mode: 'same-origin',
				redirect: 'error',
				signal: request.signal,
			} );
			if ( ! response.ok ) {
				throw new Error( 'Tab request failed' );
			}
			const html = await response.text();
			if ( request.signal.aborted ) {
				return;
			}
			const next = new window.DOMParser().parseFromString( html, 'text/html' );
			const nextContent = next.querySelector( '.extrch-link-page-tab-content' );
			const nextActive = next.querySelector( '.extrch-link-page-tabs a[aria-current="page"]' );
			const active = tabLinks.find( ( link ) => link.getAttribute( 'href' ) === nextActive?.getAttribute( 'href' ) );
			if ( next.body.dataset.extrchLinkPageId !== pageId || ! nextContent || ! active || ! next.querySelector( 'title' ) ) {
				throw new Error( 'Not a tab document for this Link Page' );
			}

			if ( push ) {
				window.history.pushState( null, '', url );
			}
			const restoreFocus = content.contains( content.ownerDocument.activeElement );
			content.replaceChildren( ...nextContent.childNodes );
			for ( const link of tabLinks ) {
				if ( link === active ) {
					link.setAttribute( 'aria-current', 'page' );
				} else {
					link.removeAttribute( 'aria-current' );
				}
			}
			document.title = next.title;
			const nextCanonical = next.querySelector( 'link[rel="canonical"]' );
			if ( canonical && nextCanonical ) {
				canonical.href = nextCanonical.getAttribute( 'href' );
			}
			const nextShare = next.querySelector( '.extrch-share-page-trigger' );
			if ( share && nextShare ) {
				share.dataset.shareUrl = nextShare.dataset.shareUrl;
			}
			renderedLocation = pageLocation();
			if ( restoreFocus ) {
				active.focus( { preventScroll: true } );
			}
		} catch {
			if ( ! request.signal.aborted ) {
				if ( push ) {
					window.location.assign( url );
				} else {
					window.location.reload();
				}
			}
		} finally {
			if ( pending === request ) {
				pending = null;
				content.removeAttribute( 'aria-busy' );
			}
		}
	}

	nav.addEventListener( 'click', ( event ) => {
		const link = event.target.closest( 'a[href]' );
		if (
			! link || event.defaultPrevented || event.button !== 0 ||
			event.metaKey || event.ctrlKey || event.shiftKey || event.altKey ||
			link.hasAttribute( 'download' ) ||
			( link.target && link.target !== '_self' ) ||
			link.origin !== window.location.origin
		) {
			return;
		}
		event.preventDefault();
		if ( link.href === window.location.href && renderedLocation === pageLocation() ) {
			pending?.abort();
			return;
		}
		showTab( link.href, true );
	} );

	window.addEventListener( 'popstate', () => {
		if ( renderedLocation === pageLocation() ) {
			pending?.abort();
			return;
		}
		showTab( window.location.href, false );
	} );
} )();
