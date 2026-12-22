<?php
/**
 * Header search overlay for the `extrachill/ui` store (`nav` piece).
 *
 * The header search is a modal overlay, not a disclosure menu, so it is its
 * own piece rather than a dropdown: the toggle opens the dialog and moves
 * focus into the search field; the close button, Escape and a backdrop click
 * close it and return focus to the toggle. While open, the body gets
 * `search-overlay-open` to lock page scroll.
 *
 * The toggle and the panel are sibling interactive roots in the header's
 * right-hand flex row (no wrapper, so layout is unchanged); they share the
 * global `state.searchOpen`.
 *
 * @package ExtraChill
 * @since 2.26.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Enqueue the piece and seed its server state.
 */
function extrachill_ui_nav_enqueue() {
	static $seeded = false;

	extrachill_ui_enqueue_piece( 'nav' );
	if ( ! $seeded ) {
		wp_interactivity_state( EXTRACHILL_UI_STORE, array( 'searchOpen' => false ) );
		$seeded = true;
	}
}

/**
 * Render the header search toggle and overlay.
 *
 * @param string $form Search form HTML, output as given. Default: the theme search form.
 * @return string Search toggle and overlay HTML.
 */
function extrachill_ui_header_search( $form = null ) {
	if ( null === $form ) {
		ob_start();
		extrachill_search_form();
		$form = (string) ob_get_clean();
	}

	extrachill_ui_nav_enqueue();

	$store       = esc_attr( EXTRACHILL_UI_STORE );
	$placeholder = '<!--extrachill-ui-search-form-->';

	$html = sprintf(
		'<button type="button" class="search-icon header-right-icon" aria-haspopup="dialog" aria-expanded="false" aria-controls="header-search-panel" data-ec-track="header-search" data-wp-interactive="%1$s" data-wp-bind--aria-expanded="state.searchOpen" data-wp-on--click="actions.openSearch"><span class="screen-reader-text">%2$s</span>%3$s</button>'
		. '<div id="header-search-panel" class="header-search-panel" role="dialog" aria-modal="true" aria-label="%4$s" data-wp-interactive="%1$s" data-wp-class--is-visible="state.searchOpen" data-wp-watch="callbacks.syncSearchPanel" data-wp-on--click="actions.closeSearchOnBackdrop" data-wp-on-document--keydown="actions.closeSearchOnEscape"><div class="header-search-panel__inner"><button type="button" class="search-close-button" data-wp-on--click="actions.closeSearch"><span class="screen-reader-text">%5$s</span>%6$s</button>%7$s</div></div>',
		$store,
		esc_html__( 'Open site search', 'extrachill' ),
		ec_icon( 'search', 'search-top' ),
		esc_attr__( 'Site Search', 'extrachill' ),
		esc_html__( 'Close site search', 'extrachill' ),
		ec_icon( 'close', 'search-close-icon' ),
		$placeholder
	);

	// The form is swapped in after processing so it is never read as directives.
	return str_replace( $placeholder, $form, wp_interactivity_process_directives( $html ) );
}
