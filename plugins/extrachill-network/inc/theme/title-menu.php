<?php
/**
 * Network menu behind the site title.
 *
 * Supplies the theme's title menu with a button per network site, on every
 * site in the network.
 *
 * @package ExtraChill\Network
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_filter( 'extrachill_title_menu_items', 'extrachill_network_title_menu_items' );

/**
 * Add the network sites, with labels short enough for buttons.
 *
 * @param array[] $items Menu items.
 * @return array[] Menu items.
 */
function extrachill_network_title_menu_items( $items ) {
	$current = get_current_blog_id();
	// The main site is more than the blog: its homepage and standalone pages are not marked.
	$in_blog = get_query_var( 'extrachill_blog_archive' ) || is_singular( 'post' ) || is_archive();

	$labels  = array(
		'main'       => 'Blog',
		'events'     => 'Calendar',
		'community'  => 'Community',
		'artist'     => 'Artists',
		'shop'       => 'Shop',
		'wire'       => 'News Wire',
		'newsletter' => 'Newsletter',
		'docs'       => 'Docs',
	);
	$classes = array(
		'main'       => 'button-tertiary title-menu-blog',
		'events'     => 'button-primary',
		'community'  => 'button-secondary',
		'artist'     => 'button-tertiary title-menu-artist',
		'shop'       => 'button-tertiary title-menu-shop',
		'wire'       => 'button-tertiary title-menu-wire',
		'newsletter' => 'button-tertiary title-menu-newsletter',
		'docs'       => 'button-tertiary title-menu-docs',
	);
	foreach ( $labels as $site => $label ) {
		$items[] = array(
			'label'   => $label,
			'url'     => ec_get_site_url( $site ) . ( 'main' === $site ? '/blog' : '' ),
			'class'   => $classes[ $site ],
			'current' => (int) ec_get_blog_id( $site ) === $current && ( 'main' !== $site || $in_blog ),
		);
	}
	return $items;
}
