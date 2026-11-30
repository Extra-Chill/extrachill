/**
 * `extrachill/ui` share piece (`extrachill_share_button()`).
 *
 * The share button is a dropdown (see ./dropdown.js) whose toggle tries the
 * native share sheet first and falls back to the server-rendered menu of
 * share links. Share URLs are built in PHP; this module only handles native
 * share, copy actions and funnel tracking.
 *
 * Share context (on top of the dropdown's { open }):
 * { shareTitle, shareUrl, copyUrl, postId, blogId, sharePending,
 *   copyLinkText, copyMarkdownText, labels: { copyLink, copyMarkdown, copied, loading } }.
 *
 * Tracking: `toggle` counts opening attempts only (not closing clicks), menu
 * picks and `native` count as picks, `native_cancelled` is a dismissed sheet.
 */
/**
 * WordPress dependencies
 */
// eslint-disable-next-line import/no-unresolved -- Core serves @wordpress/interactivity as a script module; nothing is bundled.
import * as interactivity from '@wordpress/interactivity';

const { store, getContext, getElement } = interactivity;

// Actions that call preventDefault() need the event synchronously (WP 6.8+).
const withSyncEvent = interactivity.withSyncEvent || ( ( callback ) => callback );

const ANALYTICS_ENDPOINT = '/wp-json/extrachill/v1/analytics/click';
const MARKDOWN_ENDPOINT = '/wp-json/extrachill/v1/tools/markdown-export';
const COPIED_MS = 2000;

/**
 * Record a share click via the analytics endpoint.
 *
 * @param {string} destination Share destination or funnel marker.
 * @param {string} [shareUrl]  URL being shared.
 */
function trackShare( destination, shareUrl ) {
	const data = JSON.stringify( {
		click_type: 'share',
		share_destination: destination,
		source_url: window.location.href,
		destination_url: shareUrl || window.location.href,
	} );

	const { navigator } = window;
	if ( navigator?.sendBeacon && navigator.sendBeacon( ANALYTICS_ENDPOINT, new Blob( [ data ], { type: 'application/json' } ) ) ) {
		return;
	}

	if ( typeof window.fetch === 'function' ) {
		window.fetch( ANALYTICS_ENDPOINT, {
			method: 'POST',
			body: data,
			headers: { 'Content-Type': 'application/json' },
			keepalive: true,
		} ).catch( () => {} );
	}
}

/**
 * Whether the browser can open a native share sheet for this data.
 *
 * @param {Object} shareData Native share data.
 * @return {boolean} Native sharing is available.
 */
function canNativeShare( shareData ) {
	const { navigator } = window;
	if ( ! shareData.url || typeof navigator?.share !== 'function' ) {
		return false;
	}

	return typeof navigator.canShare !== 'function' || navigator.canShare( shareData );
}

/**
 * Copy text to the clipboard.
 *
 * @param {string} text Text to copy.
 * @return {Promise<boolean>} Whether the copy succeeded.
 */
function copyText( text ) {
	const clipboard = window.navigator?.clipboard;
	if ( ! clipboard || typeof clipboard.writeText !== 'function' ) {
		return Promise.resolve( false );
	}

	return clipboard.writeText( text ).then( () => true, () => false );
}

/**
 * Fetch a post's Markdown export.
 *
 * @param {string} postId Post id.
 * @param {string} blogId Blog id.
 * @return {Promise<string>} Markdown.
 */
function fetchMarkdown( postId, blogId ) {
	let url = `${ MARKDOWN_ENDPOINT }?post_id=${ encodeURIComponent( postId ) }`;
	if ( blogId ) {
		url += `&blog_id=${ encodeURIComponent( blogId ) }`;
	}

	return window.fetch( url, { credentials: 'same-origin' } )
		.then( ( response ) => {
			if ( ! response.ok ) {
				throw new Error( 'Request failed' );
			}
			return response.json();
		} )
		.then( ( json ) => {
			if ( ! json || ! json.markdown ) {
				throw new Error( 'Invalid response' );
			}
			return json.markdown;
		} );
}

/**
 * Resolve after the "Copied!" label has been shown.
 *
 * @return {Promise<void>} Timer promise.
 */
function copiedDelay() {
	return new Promise( ( resolve ) => setTimeout( resolve, COPIED_MS ) );
}

export const { actions } = store( 'extrachill/ui', {
	actions: {
		/**
		 * Share toggle: close an open menu; otherwise count the opening
		 * attempt and try the native sheet, falling back to the menu.
		 *
		 * The native sheet must start while the click still grants transient
		 * user activation, so it is invoked before the first yield.
		 *
		 * @param {MouseEvent} event Click event.
		 */
		toggleShare: withSyncEvent( function* ( event ) {
			const context = getContext();
			if ( context.open ) {
				context.open = false;
				return;
			}
			if ( context.sharePending ) {
				event.preventDefault();
				return;
			}

			trackShare( 'toggle' );
			const shareData = { title: context.shareTitle, url: context.shareUrl };
			if ( ! canNativeShare( shareData ) ) {
				context.open = true;
				return;
			}

			let result;
			try {
				result = window.navigator.share( shareData );
			} catch {
				// A synchronous failure falls back to the menu.
				context.open = true;
				return;
			}

			event.preventDefault();
			context.sharePending = true;
			try {
				yield result;
			} catch ( error ) {
				if ( error && 'AbortError' === error.name ) {
					trackShare( 'native_cancelled' );
				} else {
					context.open = true;
				}
				return;
			} finally {
				context.sharePending = false;
			}

			trackShare( 'native', shareData.url );
		} ),

		/** Social menu link: count the pick and let the link navigate. */
		trackShareDestination() {
			const { ref } = getElement();
			const destination = ref?.dataset?.shareDestination;
			if ( destination ) {
				trackShare( destination );
			}
		},

		/**
		 * Copy Link: copy the attributed URL and confirm in the label.
		 *
		 * @param {MouseEvent} event Click event.
		 */
		copyShareLink: withSyncEvent( function* ( event ) {
			event.preventDefault();
			const context = getContext();
			if ( ! context.copyUrl ) {
				return;
			}

			trackShare( 'copy_link', context.copyUrl );
			const copied = yield copyText( context.copyUrl );
			if ( ! copied ) {
				return;
			}

			context.copyLinkText = context.labels.copied;
			yield copiedDelay();
			context.copyLinkText = context.labels.copyLink;
		} ),

		/**
		 * Copy Markdown: fetch the post's Markdown export and copy it.
		 *
		 * @param {MouseEvent} event Click event.
		 */
		copyShareMarkdown: withSyncEvent( function* ( event ) {
			event.preventDefault();
			const context = getContext();
			if ( ! context.postId ) {
				return;
			}

			context.copyMarkdownText = context.labels.loading;
			trackShare( 'copy_markdown', window.location.href );

			let copied = false;
			try {
				const markdown = yield fetchMarkdown( context.postId, context.blogId );
				copied = yield copyText( markdown );
			} catch {
				// Silent failure: the label resets below.
			}

			if ( copied ) {
				context.copyMarkdownText = context.labels.copied;
				yield copiedDelay();
			}
			context.copyMarkdownText = context.labels.copyMarkdown;
		} ),
	},
} );
