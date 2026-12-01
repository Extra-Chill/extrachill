/**
 * Link Page share and subscribe behavior (`extrachill-link-pages` store).
 *
 * The dialogs themselves are theme `extrachill/ui` modals: opening, closing,
 * Escape, the focus trap and focus return live in the theme's modal piece.
 * This module only owns what is specific to Link Pages:
 * - Share: reads the trigger payload from `state.modals[ 'extrch-share-modal' ]`
 *   of `extrachill/ui`, builds the share links, copies the link, runs the
 *   native share sheet and records share clicks.
 * - Subscribe: posts `{ email }` to the endpoint on the form (or the body's
 *   `data-extrch-subscribe-api-url`), reports the result, closes a containing
 *   dialog after success and resets the modal form when its dialog closes.
 * - Tabs: tab links navigate through core's `@wordpress/interactivity-router`.
 *   The tabs block is a router region, so swapped tab content is hydrated and
 *   the share triggers in it work like the first paint. Each tab document
 *   carries its own `pageShareUrl` and `canonicalUrl` state; the nav's watch
 *   copies them in after every swap (clicks and history) and restores focus.
 * - Tab views: a document whose URL is a tab route carries `tabView` server
 *   state. The same watch records one `link_page_tab_view` per tab shown, on
 *   the first paint of a tab URL and after each router swap, so tab
 *   navigation is counted as a tab view rather than a link click.
 */
/**
 * WordPress dependencies
 */
// eslint-disable-next-line import/no-unresolved -- Core serves @wordpress/interactivity as a script module; nothing is bundled.
import { store, getElement, getServerState, withSyncEvent } from '@wordpress/interactivity';

export const SHARE_MODAL = 'extrch-share-modal';
export const NAMESPACE = 'extrachill-link-pages';

const syncEvent = typeof withSyncEvent === 'function' ? withSyncEvent : ( callback ) => callback;

// Same-namespace stores merge, so this resolves to the theme's store whenever
// its modal piece is loaded (and to an empty store otherwise).
const ui = store( 'extrachill/ui' );

let copyTimer;
const closeTimers = new WeakMap();
const openedForms = new WeakSet();

// Tab navigation: the latest request wins, and focus moves to the active tab
// after a swap when it was inside the tabs region before.
let tabNavigation = 0;
let focusTabAfterSwap = false;
// Tab ID of the last recorded tab view. The watch can run more than once for
// one document (hydration, re-mount after a swap); a repeat of the tab already
// on screen is not a new view.
let lastTabView = null;

/**
 * Modal state from the theme store.
 *
 * @param {string} modalId Dialog id.
 * @return {Object|undefined} `{ open, payload }`.
 */
function modalState( modalId ) {
	return ui.state?.modals?.[ modalId ];
}

function canNativeShare() {
	return typeof navigator !== 'undefined' && typeof navigator.share === 'function';
}

/**
 * Record a share click on the host's tracking endpoint.
 *
 * @param {string} destination Share destination.
 * @param {string} url         Shared URL.
 */
function trackShare( destination, url ) {
	const { extrchTrackingClickUrl: endpoint, extrchLinkPageId } = document.body?.dataset || {};
	if ( ! endpoint ) {
		return;
	}
	const body = JSON.stringify( {
		click_type: 'share',
		link_page_id: extrchLinkPageId,
		share_destination: destination,
		source_url: window.location.href,
		destination_url: url,
	} );
	if ( typeof navigator !== 'undefined' && navigator.sendBeacon ) {
		navigator.sendBeacon( endpoint, new Blob( [ body ], { type: 'application/json' } ) );
		return;
	}
	fetch( endpoint, {
		method: 'POST',
		body,
		headers: { 'Content-Type': 'application/json' },
		keepalive: true,
	} ).catch( () => {} );
}

/**
 * Record a tab view on the host's tracking endpoint.
 *
 * @param {string} tabId Stable tab ID.
 */
function trackTabView( tabId ) {
	const { extrchTrackingClickUrl: endpoint, extrchLinkPageId } = document.body?.dataset || {};
	if ( ! endpoint || ! extrchLinkPageId ) {
		return;
	}
	const body = JSON.stringify( {
		click_type: 'link_page_tab_view',
		link_page_id: extrchLinkPageId,
		tab_id: tabId,
		source_url: window.location.href,
	} );
	if ( typeof navigator !== 'undefined' && navigator.sendBeacon ) {
		navigator.sendBeacon( endpoint, new Blob( [ body ], { type: 'application/json' } ) );
		return;
	}
	fetch( endpoint, {
		method: 'POST',
		body,
		headers: { 'Content-Type': 'application/json' },
		keepalive: true,
	} ).catch( () => {} );
}

/**
 * Show a subscribe status message.
 *
 * @param {Element|null} message Message element.
 * @param {string}       text    Text.
 * @param {string}       color   Inline color, or ''.
 */
function setMessage( message, text, color ) {
	if ( message ) {
		message.textContent = text;
		message.style.color = color;
	}
}

/**
 * Restore a subscribe form's controls after a request.
 *
 * @param {HTMLFormElement} form   Form.
 * @param {Element|null}    button Submit button.
 */
function settle( form, button ) {
	form.removeAttribute( 'aria-busy' );
	if ( button ) {
		button.disabled = false;
		button.textContent = 'Subscribe';
	}
}

/**
 * Post a subscribe form to its endpoint.
 *
 * @param {HTMLFormElement} form Subscribe form.
 * @return {Promise<void>} Settles when the request finishes.
 */
export async function subscribe( form ) {
	const message = form.querySelector( '.extrch-form-message, [data-subscribe-message]' );
	const email = form.querySelector( 'input[type="email"]' );

	if ( ! email || ! email.value ) {
		setMessage( message, 'Please enter your email address.', 'red' );
		return;
	}

	const button = form.querySelector( 'button[type="submit"]' );

	if ( button ) {
		button.disabled = true;
		button.textContent = 'Subscribing...';
	}
	form.setAttribute( 'aria-busy', 'true' );
	setMessage( message, '', '' );

	const endpoint = form.dataset.subscribeApiUrl || document.body?.dataset?.extrchSubscribeApiUrl || '';
	if ( ! endpoint ) {
		setMessage( message, 'Subscribing is temporarily unavailable.', 'red' );
		settle( form, button );
		return;
	}

	try {
		const response = await fetch( endpoint, {
			method: 'POST',
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify( { email: email.value } ),
		} );
		const data = await response.json();
		if ( ! response.ok ) {
			throw new Error( data?.message || '' );
		}
		setMessage( message, data.message || 'Success!', 'green' );
		form.reset();

		const dialogId = form.closest( '[role="dialog"]' )?.id;
		if ( dialogId && modalState( dialogId )?.open ) {
			clearTimeout( closeTimers.get( form ) );
			closeTimers.set( form, setTimeout( () => ui.actions?.closeModalById?.( dialogId ), 2000 ) );
		}
	} catch ( error ) {
		setMessage( message, error?.message || 'An unexpected error occurred.', 'red' );
	} finally {
		settle( form, button );
	}
}

/**
 * Whether a click on a tab link should stay a plain browser navigation.
 *
 * @param {MouseEvent}        event Click event.
 * @param {HTMLAnchorElement} link  Tab link.
 * @return {boolean} True for modified, non-primary or cross-origin clicks.
 */
function isPlainNavigation( event, link ) {
	return (
		! link ||
		event.defaultPrevented ||
		( event.button ?? 0 ) !== 0 ||
		event.metaKey ||
		event.ctrlKey ||
		event.shiftKey ||
		event.altKey ||
		link.hasAttribute( 'download' ) ||
		( !! link.target && link.target !== '_self' ) ||
		link.origin !== window.location.origin
	);
}

/**
 * Whether focus is inside the tabs router region around an element.
 *
 * @param {Element|null} element Element inside the region.
 * @return {boolean} True when the region contains the focused element.
 */
function focusInTabs( element ) {
	const region = element?.closest?.( '[data-wp-router-region]' );
	return !! region && region.contains( region.ownerDocument.activeElement );
}

export const { state, actions, callbacks } = store( 'extrachill-link-pages', {
	state: {
		copyFeedback: '',
		tabLoading: false,
		/** `aria-busy` of the tab content while a tab document loads. */
		get tabBusy() {
			return state.tabLoading ? 'true' : null;
		},
		get shareUrl() {
			return modalState( SHARE_MODAL )?.payload?.url || state.pageShareUrl || window.location.href;
		},
		get shareTitle() {
			return modalState( SHARE_MODAL )?.payload?.title || document.title;
		},
		get shareDisplayUrl() {
			return state.shareUrl.replace( /^https?:\/\//, '' );
		},
		get shareImage() {
			const src = document.querySelector( '.extrch-link-page-profile-img img' )?.src || '';
			return /\/default\.(png|jpg|jpeg|gif)$/i.test( src ) ? '' : src;
		},
		get shareImageHidden() {
			return ! state.shareImage;
		},
		get nativeShareHidden() {
			return ! canNativeShare();
		},
		get fallbackShareHidden() {
			return canNativeShare();
		},
		get facebookUrl() {
			return `https://www.facebook.com/sharer/sharer.php?u=${ encodeURIComponent( state.shareUrl ) }`;
		},
		get twitterUrl() {
			return `https://twitter.com/intent/tweet?url=${ encodeURIComponent( state.shareUrl ) }&text=${ encodeURIComponent( state.shareTitle ) }`;
		},
		get linkedinUrl() {
			return `https://www.linkedin.com/shareArticle?mini=true&url=${ encodeURIComponent( state.shareUrl ) }&title=${ encodeURIComponent( state.shareTitle ) }`;
		},
		get emailUrl() {
			return `mailto:?subject=${ encodeURIComponent( state.shareTitle ) }&body=${ encodeURIComponent( state.shareUrl ) }`;
		},
		get copyText() {
			return state.copyFeedback || state.copyLabel || 'Copy Link';
		},
	},
	actions: {
		/** Copy the shared URL and show feedback for two seconds. */
		async copyLink() {
			const url = state.shareUrl;
			trackShare( 'copy_link', url );
			try {
				await navigator.clipboard.writeText( url );
				state.copyFeedback = state.copiedLabel || 'Copied!';
			} catch {
				state.copyFeedback = state.copyErrorLabel || 'Error';
			}
			clearTimeout( copyTimer );
			copyTimer = setTimeout( () => {
				state.copyFeedback = '';
			}, 2000 );
		},

		/** Open the native share sheet; close the dialog once it succeeds. */
		async nativeShare() {
			const data = { title: state.shareTitle, url: state.shareUrl };
			try {
				trackShare( 'native', data.url );
				await navigator.share( data );
				ui.actions?.closeModalById?.( SHARE_MODAL );
			} catch {
				// Leave the dialog open when native share is dismissed or fails.
			}
		},

		/** Record a click on a fallback share link. */
		trackShareOption() {
			const { ref } = getElement();
			trackShare( ref?.dataset?.shareOption || '', state.shareUrl );
		},

		/**
		 * Subscribe form submit.
		 *
		 * @param {SubmitEvent} event Submit event.
		 * @return {Promise<void>} Request promise.
		 */
		submitSubscribe: syncEvent( ( event ) => {
			event.preventDefault();
			const form = getElement().ref || event.target;
			return subscribe( form );
		} ),

		/**
		 * Tab link click: navigate with the Interactivity router, which swaps
		 * and hydrates the tabs region, updates the title and pushes history.
		 * A newer click supersedes this one (the router renders only the
		 * latest target); a failed load falls back to a full page load.
		 *
		 * @param {MouseEvent} event Click event.
		 */
		navigateTab: syncEvent( function* ( event ) {
			const link = getElement().ref?.closest?.( 'a[href]' );
			if ( isPlainNavigation( event, link ) ) {
				return;
			}
			event.preventDefault();
			const token = ++tabNavigation;
			const { href } = link;
			focusTabAfterSwap = focusInTabs( link );
			state.tabLoading = true;
			try {
				// eslint-disable-next-line import/no-unresolved -- Core script module, loaded on first navigation.
				const router = yield import( '@wordpress/interactivity-router' );
				// The router reloads the page itself when the document is not
				// a usable HTML response.
				yield router.actions.navigate( href, { loadingAnimation: false } );
			} catch {
				if ( token === tabNavigation ) {
					window.location.assign( href );
				}
			} finally {
				if ( token === tabNavigation ) {
					state.tabLoading = false;
				}
			}
		} ),

		/** History navigation: remember whether focus was inside the tabs. */
		rememberTabFocus() {
			focusTabAfterSwap = focusInTabs( getElement().ref );
		},
	},
	callbacks: {
		/**
		 * Tabs nav watch. Runs on hydration and after every router swap (the
		 * server state changes with each document): records the tab view,
		 * copies the tab's share URL and canonical URL into place and
		 * restores focus to the active tab when the swap took it from the
		 * tabs region.
		 */
		syncTabPage() {
			const server = getServerState( NAMESPACE ) || {};
			const tabId = typeof server.tabView?.id === 'string' ? server.tabView.id : null;
			if ( tabId !== lastTabView ) {
				lastTabView = tabId;
				if ( tabId ) {
					trackTabView( tabId );
				}
			}
			if ( typeof server.pageShareUrl === 'string' ) {
				state.pageShareUrl = server.pageShareUrl;
			}
			if ( typeof server.canonicalUrl === 'string' && server.canonicalUrl ) {
				state.canonicalUrl = server.canonicalUrl;
				document.querySelector( 'link[rel="canonical"]' )?.setAttribute( 'href', server.canonicalUrl );
			}
			if ( focusTabAfterSwap ) {
				focusTabAfterSwap = false;
				getElement().ref?.querySelector?.( 'a[aria-current="page"]' )?.focus( { preventScroll: true } );
			}
		},

		/** Clear copy feedback whenever the share dialog closes. */
		resetShare() {
			if ( ! modalState( SHARE_MODAL )?.open ) {
				state.copyFeedback = '';
			}
		},

		/** Reset a subscribe form inside a dialog when that dialog closes. */
		resetSubscribeOnClose() {
			const { ref: form } = getElement();
			const dialogId = form?.closest?.( '[role="dialog"]' )?.id;
			if ( ! dialogId ) {
				return;
			}
			if ( modalState( dialogId )?.open ) {
				openedForms.add( form );
				return;
			}
			if ( ! openedForms.has( form ) ) {
				return;
			}
			openedForms.delete( form );
			clearTimeout( closeTimers.get( form ) );
			form.reset();
			setMessage( form.querySelector( '[data-subscribe-message]' ), '', '' );
		},
	},
} );
