<?php
/**
 * Header scroll behavior for the `extrachill/ui` store (`header` piece).
 *
 * On phones the masthead stays pinned while the secondary header slides away
 * on scroll down and returns on scroll up. The piece (assets/js/ui/header.js) toggles `is-scrolled-away` on
 * `.site-header-sticky`; style.css owns the motion and the breakpoint.
 *
 * @package ExtraChill
 */

defined( 'ABSPATH' ) || exit;

/**
 * Render the header scroll marker inside `.site-header-sticky`.
 *
 * @return string Marker HTML, or an empty string when the header is not sticky.
 */
function extrachill_ui_header_scroll() {
	/** This filter is documented by extrachill_add_sticky_header_class(). */
	if ( ! apply_filters( 'extrachill_enable_sticky_header', true ) ) {
		return '';
	}

	extrachill_ui_enqueue_piece( 'header' );

	return sprintf(
		'<span hidden data-wp-interactive="%s" data-wp-init="callbacks.updateHeader" data-wp-on-async-window--scroll="callbacks.updateHeader"></span>',
		esc_attr( EXTRACHILL_UI_STORE )
	);
}
