/**
 * `extrachill/ui` header piece (`extrachill_ui_header_scroll()`).
 *
 * Marks the pinned header hidden while the reader scrolls down and shows it
 * again on a small scroll up. style.css decides where that hides anything
 * (phones only). The header always shows near the top of the page, while the
 * search overlay is open and while one of its menus is expanded.
 *
 * The directives sit on an empty marker inside `.site-header-sticky`, so the
 * header's own markup is not hydrated as one region.
 */
/**
 * WordPress dependencies
 */
// eslint-disable-next-line import/no-unresolved -- Core serves @wordpress/interactivity as a script module; nothing is bundled.
import { store, getElement } from '@wordpress/interactivity';

// Travel in one direction before the header reacts; ignores finger jitter.
const THRESHOLD = 8;

let anchor = null;

export const { callbacks } = store( 'extrachill/ui', {
	callbacks: {
		/** Hide or show the pinned header (on hydration and scroll). */
		updateHeader() {
			const { ref } = getElement();
			const header = ref?.parentElement;
			if ( ! header ) {
				return;
			}

			// Clamp the rubber-band overscroll at both ends of the page.
			const limit = Math.max( 0, document.documentElement.scrollHeight - window.innerHeight );
			const y = Math.min( Math.max( window.scrollY, 0 ), limit );

			if ( anchor === null ) {
				anchor = y;
			}

			const keepShown = y <= header.offsetHeight || document.body.classList.contains( 'search-overlay-open' ) || !! header.querySelector( '[aria-expanded="true"]' );
			if ( keepShown ) {
				anchor = y;
				header.classList.remove( 'is-scrolled-away' );
				return;
			}

			// Travel accumulates across events, so slow scrolling counts too.
			const hidden = header.classList.contains( 'is-scrolled-away' );
			const travel = y - anchor;
			if ( hidden ? travel > 0 : travel < 0 ) {
				anchor = y;
			} else if ( Math.abs( travel ) >= THRESHOLD ) {
				header.classList.toggle( 'is-scrolled-away', travel > 0 );
				anchor = y;
			}
		},
	},
} );
