<?php
/**
 * Contract test for the theme chrome pieces of the `extrachill/ui` store:
 * extrachill_ui_dropdown(), extrachill_ui_header_search() and
 * extrachill_ui_back_to_top().
 *
 * @package ExtraChill
 */

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.Security.EscapeOutput.OutputNotEscaped -- Standalone test doubles and failure reporting.

require __DIR__ . '/support/ui-doubles.php';

/** Search form double. */
function extrachill_search_form() {
	echo '<form class="searchform" data-wp-text="state.untouched"><input type="search" name="s"></form>';
}

require dirname( __DIR__ ) . '/inc/components/ui-dropdown.php';
require dirname( __DIR__ ) . '/inc/components/ui-nav.php';
require dirname( __DIR__ ) . '/inc/components/ui-back-to-top.php';

$theme = dirname( __DIR__ );

// Piece registration: one module per piece, served from assets/js/ui/.
foreach ( array( 'dropdown', 'share', 'nav', 'back-to-top' ) as $piece ) {
	ui_test_require( file_exists( "$theme/assets/js/ui/$piece.js" ), "The $piece piece module exists." );
	$source = (string) file_get_contents( "$theme/assets/js/ui/$piece.js" );
	ui_test_require( str_contains( $source, "store( 'extrachill/ui'" ), "The $piece piece merges into the extrachill/ui store." );
}
ui_test_require( '' === extrachill_ui_enqueue_piece( 'missing' ) && array() === $GLOBALS['ui_test_enqueued'], 'Unknown pieces enqueue nothing.' );

// Dropdown.
ui_test_require( '' === extrachill_ui_dropdown( array( 'toggle' => 'Menu' ) ) && '' === extrachill_ui_dropdown( array( 'items' => array( '<a href="#">x</a>' ) ) ), 'A dropdown needs a toggle and items.' );
ui_test_require( array() === $GLOBALS['ui_test_enqueued'], 'An empty dropdown enqueues nothing.' );

$html = extrachill_ui_dropdown(
	array(
		'tag'               => 'span',
		'toggle'            => 'Blog <svg></svg>',
		'items'             => array( '<a href="https://community.example.com">Community</a>', '', '<a href="https://shop.example.com">Shop</a>' ),
		'toggle_class'      => 'network-dropdown-toggle',
		'context'           => array(
			'open'  => true,
			'extra' => 'kept',
		),
		'attributes'        => array(
			'data-ec-track-placement' => 'network-dropdown',
			'onclick"bad'             => 'x',
		),
		'toggle_attributes' => array( 'data-ec-track' => 'a"b' ),
	)
);

ui_test_require( array( 'extrachill/ui/dropdown' ) === $GLOBALS['ui_test_enqueued'], 'Rendering a dropdown enqueues only the dropdown piece.' );
ui_test_require(
	array( 'https://example.org/theme/assets/js/ui/dropdown.js', array( array( 'id' => '@wordpress/interactivity' ) ) ) === $GLOBALS['ui_test_modules']['extrachill/ui/dropdown'],
	'The dropdown module is registered from assets/js/ui/dropdown.js and depends on @wordpress/interactivity.'
);
ui_test_require( $html === end( $GLOBALS['ui_test_processed'] ), 'Dropdown markup passes through directive processing.' );

$wrapper = ui_test_tag( $html, 'class="ec-mini-dropdown"' );
ui_test_require( str_starts_with( $html, '<span class="ec-mini-dropdown"' ) && str_ends_with( $html, '</ul></span>' ), 'The wrapper tag is configurable.' );
ui_test_require( str_contains( $wrapper, 'aria-expanded="false"' ) && str_contains( $wrapper, 'data-wp-bind--aria-expanded="context.open"' ), 'The wrapper renders closed and binds aria-expanded (the open-state style hook).' );
ui_test_require( str_contains( $wrapper, 'data-wp-interactive="extrachill/ui"' ) && str_contains( $wrapper, 'data-ec-track-placement="network-dropdown"' ) && ! str_contains( $wrapper, 'bad' ), 'The wrapper joins the store and keeps valid extra attributes only.' );
ui_test_require(
	array(
		'open'  => false,
		'extra' => 'kept',
	) === ui_test_context( $wrapper ),
	'The context always starts closed and carries caller context.'
);

$toggle = ui_test_tag( $html, 'class="ec-mini-dropdown-toggle network-dropdown-toggle"' );
ui_test_require( str_contains( $toggle, 'type="button"' ) && str_contains( $toggle, 'aria-haspopup="true"' ) && str_contains( $toggle, 'aria-expanded="false"' ) && str_contains( $toggle, 'data-wp-bind--aria-expanded="context.open"' ), 'The toggle is a closed popup button with bound aria-expanded.' );
ui_test_require( str_contains( $toggle, 'data-wp-on--click="actions.toggleDropdown"' ) && str_contains( $toggle, 'data-wp-on-document--click="actions.closeDropdownOnOutsideClick"' ) && str_contains( $toggle, 'data-wp-on-document--keydown="actions.closeDropdownOnEscape"' ), 'The toggle wires toggle, outside-click and Escape actions.' );
ui_test_require( str_contains( $toggle, 'data-ec-track="a&quot;b"' ), 'Toggle attributes are escaped.' );
ui_test_require( str_contains( $html, '<ul class="ec-mini-dropdown-menu" role="menu"><li role="menuitem"><a href="https://community.example.com">Community</a></li><li role="menuitem"><a href="https://shop.example.com">Shop</a></li></ul>' ), 'Items render as menu items, skipping empty ones.' );
ui_test_require( str_starts_with( extrachill_ui_dropdown( array( 'toggle' => 'x', 'items' => array( 'y' ), 'tag' => 'section' ) ), '<div class="ec-mini-dropdown"' ), 'Unknown wrapper tags fall back to div.' );
ui_test_require( array() === ui_test_unknown_classes( $html, array( 'ec-mini-dropdown-toggle', 'network-dropdown-toggle' ) ), 'Dropdown classes come from style.css or the pinned hooks.' );

// Header search (nav piece).
$GLOBALS['ui_test_enqueued']  = array();
$GLOBALS['ui_test_processed'] = array();
$html                         = extrachill_ui_header_search();
ui_test_require( array( 'extrachill/ui/nav' ) === $GLOBALS['ui_test_enqueued'], 'The header search enqueues the nav piece.' );
ui_test_require( false === $GLOBALS['ui_test_state']['extrachill/ui']['searchOpen'], 'The overlay is seeded closed in server state.' );

$search_toggle = ui_test_tag( $html, 'class="search-icon header-right-icon"' );
ui_test_require( str_contains( $search_toggle, 'aria-haspopup="dialog"' ) && str_contains( $search_toggle, 'aria-controls="header-search-panel"' ) && str_contains( $search_toggle, 'aria-expanded="false"' ), 'The toggle announces the dialog it controls.' );
ui_test_require( str_contains( $search_toggle, 'data-ec-track="header-search"' ), 'Search opens are tracked as a header-search cta_click.' );
ui_test_require( str_contains( $search_toggle, 'data-wp-interactive="extrachill/ui"' ) && str_contains( $search_toggle, 'data-wp-on--click="actions.openSearch"' ) && str_contains( $search_toggle, 'data-wp-bind--aria-expanded="state.searchOpen"' ), 'The toggle opens the overlay and binds aria-expanded.' );
ui_test_require( str_contains( $html, '<span class="screen-reader-text">Open site search</span>' ), 'The toggle has an accessible name.' );

$panel = ui_test_tag( $html, 'id="header-search-panel"' );
ui_test_require( str_contains( $panel, 'class="header-search-panel"' ) && str_contains( $panel, 'role="dialog"' ) && str_contains( $panel, 'aria-modal="true"' ) && str_contains( $panel, 'aria-label="Site Search"' ), 'The panel is a labelled modal dialog, hidden on first paint.' );
ui_test_require( str_contains( $panel, 'data-wp-interactive="extrachill/ui"' ) && str_contains( $panel, 'data-wp-class--is-visible="state.searchOpen"' ) && str_contains( $panel, 'data-wp-watch="callbacks.syncSearchPanel"' ), 'The panel shows from state and syncs focus and scroll lock.' );
ui_test_require( str_contains( $panel, 'data-wp-on--click="actions.closeSearchOnBackdrop"' ) && str_contains( $panel, 'data-wp-on-document--keydown="actions.closeSearchOnEscape"' ), 'Backdrop clicks and Escape close the panel.' );
ui_test_require( str_contains( ui_test_tag( $html, 'class="search-close-button"' ), 'data-wp-on--click="actions.closeSearch"' ) && str_contains( $html, '<span class="screen-reader-text">Close site search</span>' ), 'The close button closes the overlay and has an accessible name.' );
ui_test_require( str_contains( $html, '<input type="search" name="s">' ) && ! str_contains( $GLOBALS['ui_test_processed'][0], 'state.untouched' ), 'The search form renders but is kept out of directive processing.' );
ui_test_require( str_contains( extrachill_ui_header_search( '<p>custom</p>' ), '<p>custom</p></div></div>' ), 'A caller can pass the form HTML.' );
ui_test_require( array() === ui_test_unknown_classes( $html, array( 'ec-icon', 'searchform', 'screen-reader-text' ) ), 'Header search classes come from style.css.' );
ui_test_require( str_contains( (string) file_get_contents( "$theme/inc/header/header-search.php" ), 'extrachill_ui_header_search()' ), 'The header hook renders through extrachill_ui_header_search().' );

// Back to top.
$GLOBALS['ui_test_enqueued'] = array();
extrachill_enqueue_back_to_top();
ui_test_require( array( 'extrachill/ui/back-to-top' ) === $GLOBALS['ui_test_enqueued'], 'Eligible views enqueue the back-to-top piece.' );
$GLOBALS['ui_test_enqueued']                                  = array();
$GLOBALS['ui_test_filters']['extrachill_show_back_to_top'] = false;
extrachill_enqueue_back_to_top();
ob_start();
extrachill_render_back_to_top();
ui_test_require( array() === $GLOBALS['ui_test_enqueued'] && '' === ob_get_clean(), 'Ineligible views get neither the module nor the button.' );
unset( $GLOBALS['ui_test_filters']['extrachill_show_back_to_top'] );
ui_test_require( in_array( 'extrachill_render_back_to_top', $GLOBALS['ui_test_actions']['wp_footer'], true ), 'The button prints in the footer.' );

ob_start();
extrachill_render_back_to_top();
$html   = (string) ob_get_clean();
$button = ui_test_tag( $html, 'class="back-to-top"' );
ui_test_require( str_starts_with( $html, '<button class="back-to-top" type="button"' ) && str_contains( $button, 'aria-label="Back to top"' ), 'The button renders with an accessible name.' );
ui_test_require( str_contains( $button, 'aria-hidden="true"' ) && str_contains( $button, 'tabindex="-1"' ), 'The button is hidden and out of the tab order on first paint.' );
ui_test_require( array( 'backToTopVisible' => false ) === ui_test_context( $button ), 'The context starts hidden.' );
ui_test_require( str_contains( $button, 'data-wp-init="callbacks.updateBackToTop"' ) && str_contains( $button, 'data-wp-on-async-window--scroll="callbacks.updateBackToTop"' ), 'Visibility follows scroll from hydration on.' );
ui_test_require( str_contains( $button, 'data-wp-class--is-visible="context.backToTopVisible"' ) && str_contains( $button, 'data-wp-bind--aria-hidden="state.isBackToTopHidden"' ) && str_contains( $button, 'data-wp-bind--tabindex="state.backToTopTabIndex"' ) && str_contains( $button, 'data-wp-on--click="actions.scrollToTop"' ), 'The button binds visibility, ARIA and tabindex and scrolls on click.' );

ui_test_require( str_contains( $button, 'data-ec-track="back-to-top"' ) && str_contains( $button, 'data-ec-track-placement="floating"' ), 'Clicks are tracked as a back-to-top cta_click.' );

$state                      = $GLOBALS['ui_test_state']['extrachill/ui'];
$GLOBALS['ui_test_context'] = array( 'backToTopVisible' => false );
ui_test_require( true === $state['isBackToTopHidden']() && '-1' === $state['backToTopTabIndex'](), 'Derived state hides the button until scrolled.' );
$GLOBALS['ui_test_context'] = array( 'backToTopVisible' => true );
ui_test_require( false === $state['isBackToTopHidden']() && '0' === $state['backToTopTabIndex'](), 'Derived state reveals the button once scrolled.' );
ui_test_require( array() === ui_test_unknown_classes( $html, array( 'ec-icon' ) ), 'Back-to-top classes come from style.css.' );

echo "Dropdown, header search and back-to-top render accessible, server-rendered markup wired to the extrachill/ui store.\n";
