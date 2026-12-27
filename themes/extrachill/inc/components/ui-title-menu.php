<?php
/**
 * Site title menu for the `extrachill/ui` store (`title-menu` piece).
 *
 * When a plugin supplies items through `extrachill_title_menu_items`, a plain
 * click on the site title opens a panel of buttons under the masthead. The
 * title stays a link home: it works without JavaScript, and modified clicks
 * (open in a new tab) keep their browser behavior. Without items the title is
 * the plain link.
 *
 * The title and the panel are separate interactive roots sharing the global
 * `state.titleMenuOpen`.
 *
 * @package ExtraChill
 */

defined( 'ABSPATH' ) || exit;

/**
 * Items for the title menu on the current page.
 *
 * @return array[] Items with 'label' and 'url', plus optional 'color' (a
 *                 `title-menu-<color>` modifier in title-menu.css) and 'current'.
 */
function extrachill_title_menu_items() {
	/**
	 * Filter the site title menu. An empty list keeps the title a plain link.
	 *
	 * @param array[] $items Menu items.
	 */
	$items = (array) apply_filters( 'extrachill_title_menu_items', array() );

	return array_values(
		array_filter(
			$items,
			static function ( $item ) {
				return ! empty( $item['label'] ) && ! empty( $item['url'] );
			}
		)
	);
}

/**
 * Render the site title link.
 *
 * @param array[] $items Items from extrachill_title_menu_items().
 * @return string Link HTML.
 */
function extrachill_ui_site_title( array $items = array() ) {
	$title = esc_html( extrachill_get_site_title() );
	$home  = esc_url( home_url( '/' ) );
	if ( empty( $items ) ) {
		return sprintf( '<a href="%1$s" rel="home">%2$s</a>', $home, $title );
	}

	extrachill_ui_enqueue_piece( 'title-menu' );
	wp_interactivity_state( EXTRACHILL_UI_STORE, array( 'titleMenuOpen' => false ) );

	return wp_interactivity_process_directives(
		sprintf(
			'<a href="%1$s" rel="home" class="title-menu-toggle" aria-expanded="false" aria-controls="title-menu" data-ec-track="title-menu-open" data-ec-track-placement="title-menu" data-wp-interactive="%2$s" data-wp-bind--aria-expanded="state.titleMenuOpen" data-wp-on--click="actions.toggleTitleMenu" data-wp-on-document--click="actions.closeTitleMenuOnOutsideClick" data-wp-on-document--keydown="actions.closeTitleMenuOnEscape">%3$s%4$s</a>',
			$home,
			esc_attr( EXTRACHILL_UI_STORE ),
			$title,
			ec_icon( 'chevron-down' )
		)
	);
}

/**
 * Render the title menu panel.
 *
 * @param array[] $items Items from extrachill_title_menu_items().
 * @return string Panel HTML, or '' without items.
 */
function extrachill_ui_title_menu( array $items ) {
	if ( empty( $items ) ) {
		return '';
	}

	$links = '';
	foreach ( $items as $item ) {
		$links .= sprintf(
			'<a href="%1$s" class="%2$s" data-ec-track="title-menu-link"%3$s>%4$s</a>',
			esc_url( $item['url'] ),
			esc_attr( trim( 'title-menu-link ' . ( empty( $item['color'] ) ? '' : 'title-menu-' . sanitize_html_class( $item['color'] ) ) ) ),
			empty( $item['current'] ) ? '' : ' aria-current="true"',
			esc_html( $item['label'] )
		);
	}

	return wp_interactivity_process_directives(
		sprintf(
			'<nav id="title-menu" class="title-menu" aria-label="%1$s" data-ec-track-placement="title-menu" hidden data-wp-interactive="%2$s" data-wp-bind--hidden="!state.titleMenuOpen"><div class="title-menu-grid">%3$s</div></nav>',
			esc_attr__( 'Extra Chill network', 'extrachill' ),
			esc_attr( EXTRACHILL_UI_STORE ),
			$links
		)
	);
}
