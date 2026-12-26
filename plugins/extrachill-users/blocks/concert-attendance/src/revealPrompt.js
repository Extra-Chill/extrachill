/**
 * revealPrompt — bring the offer opened by a ticket click into view.
 *
 * Scrolls only when the element is not fully visible, never moves focus, and
 * honours prefers-reduced-motion. Ticket links usually open a new tab, which
 * can freeze a smooth scroll half way, so a page hidden right after the click
 * finishes the scroll at once and is in place when the visitor comes back.
 *
 * @package
 */

/** How long after opening a hidden page may still finish the scroll. */
const SETTLE_MS = 1000;

/**
 * @param {Element|null} element Offer container.
 * @return {() => void} Stops waiting for the page to be hidden.
 */
const revealPrompt = ( element ) => {
	const scroll = ( behavior ) => {
		const { top, bottom, height } = element.getBoundingClientRect();
		// The theme's pinned header covers the top of the page.
		const header = document
			.querySelector( 'body.sticky-header .site-header-sticky' )
			?.getBoundingClientRect();
		const safeTop = Math.max( 0, header?.bottom || 0 );
		if ( top >= safeTop && bottom <= window.innerHeight ) {
			return false;
		}
		// Centre the offer, or start from its message when it does not fit.
		const spare = Math.max( 0, window.innerHeight - safeTop - height );
		window.scrollBy( { top: top - safeTop - spare / 2, behavior } );
		return true;
	};

	const reduceMotion = window.matchMedia?.(
		'(prefers-reduced-motion: reduce)'
	)?.matches;
	const instant = reduceMotion || document.visibilityState === 'hidden';
	if ( ! element || ! scroll( instant ? 'instant' : 'smooth' ) || instant ) {
		return () => {};
	}

	const onVisibilityChange = () => {
		if ( document.visibilityState === 'hidden' ) {
			scroll( 'instant' );
		}
	};
	document.addEventListener( 'visibilitychange', onVisibilityChange );
	const stop = () =>
		document.removeEventListener( 'visibilitychange', onVisibilityChange );
	const timer = setTimeout( stop, SETTLE_MS );
	return () => {
		clearTimeout( timer );
		stop();
	};
};

export default revealPrompt;
