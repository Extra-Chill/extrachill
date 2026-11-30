/**
 * `extrachill/ui` back-to-top piece (`extrachill_ui_back_to_top()`).
 *
 * The button appears once the page is scrolled past max(600px, one
 * viewport); while hidden it is aria-hidden and out of the tab order.
 * Clicking scrolls to the top (instantly under prefers-reduced-motion) and
 * moves focus to the masthead without scrolling again.
 *
 * Back-to-top context: { backToTopVisible }.
 */
/**
 * WordPress dependencies
 */
// eslint-disable-next-line import/no-unresolved -- Core serves @wordpress/interactivity as a script module; nothing is bundled.
import { store, getContext } from '@wordpress/interactivity';

const MIN_OFFSET = 600;

export const { state, actions, callbacks } = store( 'extrachill/ui', {
	state: {
		get isBackToTopHidden() {
			return ! getContext().backToTopVisible;
		},
		get backToTopTabIndex() {
			return getContext().backToTopVisible ? '0' : '-1';
		},
	},
	actions: {
		/** Scroll to the top and hand focus to the masthead. */
		scrollToTop() {
			const reduceMotion = typeof window.matchMedia === 'function' && window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches;
			window.scrollTo( { top: 0, behavior: reduceMotion ? 'auto' : 'smooth' } );

			const target = document.getElementById( 'masthead' );
			if ( ! target ) {
				return;
			}

			target.tabIndex = -1;
			target.focus( { preventScroll: true } );
			target.addEventListener( 'blur', () => target.removeAttribute( 'tabindex' ), { once: true } );
		},
	},
	callbacks: {
		/** Show the button past the first screen (on hydration and scroll). */
		updateBackToTop() {
			const context = getContext();
			context.backToTopVisible = window.scrollY > Math.max( MIN_OFFSET, window.innerHeight );
		},
	},
} );
