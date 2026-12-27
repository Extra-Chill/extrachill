<?php
/**
 * Blog Breadcrumb Integration
 *
 * Names the blog in breadcrumbs on extrachill.com: the /blog archive itself,
 * and the articles and archives inside it. Enables the network dropdown for
 * cross-site navigation consistency.
 *
 * @package ExtraChillBlog
 * @since 0.2.2
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Whether the current page sits inside the blog: an article or an article archive.
 *
 * Standalone pages (About, Contact) belong to Extra Chill as a whole, and /blog
 * names itself in its own trail.
 *
 * @return bool
 */
function extrachill_blog_is_inside_blog() {
	return get_current_blog_id() === ec_get_blog_id( 'main' )
		&& ! get_query_var( 'extrachill_blog_archive' )
		&& ( is_singular( 'post' ) || is_archive() );
}

/**
 * Add the "Blog" crumb after "Extra Chill" on pages inside the blog.
 *
 * @param string $root_link Default root breadcrumb link HTML.
 * @return string Root breadcrumb HTML.
 */
function extrachill_blog_breadcrumb_root( $root_link ) {
	if ( ! extrachill_blog_is_inside_blog() ) {
		return $root_link;
	}
	return $root_link . ' › <a href="' . esc_url( home_url( '/blog' ) ) . '">Blog</a>';
}
add_filter( 'extrachill_breadcrumbs_root', 'extrachill_blog_breadcrumb_root' );

/**
 * Override breadcrumb trail for blog archive
 *
 * Displays "Blog" on the blog archive page to enable network dropdown.
 * Only applies on Blog ID 1 (extrachill.com) blog archive.
 *
 * @param string $custom_trail Existing custom trail from other plugins.
 *
 * @return string Breadcrumb trail HTML
 */
function extrachill_blog_breadcrumb_trail( $custom_trail ) {
	$main_blog_id = ec_get_blog_id( 'main' );
	if ( ! $main_blog_id || get_current_blog_id() !== $main_blog_id ) {
		return $custom_trail;
	}

	if ( get_query_var( 'extrachill_blog_archive' ) ) {
		return '<span class="network-dropdown-target">Blog</span>';
	}

	return $custom_trail;
}
add_filter( 'extrachill_breadcrumbs_override_trail', 'extrachill_blog_breadcrumb_trail', 5 );

/**
 * Schema breadcrumb items for the blog archive and pages inside the blog
 *
 * Aligns SEO JSON-LD breadcrumbs with visual breadcrumbs.
 * Only applies on Blog ID 1 (extrachill.com) blog archive.
 *
 * @param array $items Default breadcrumb items from SEO plugin.
 *
 * @return array Modified breadcrumb items
 */
function extrachill_blog_schema_breadcrumb_items( $items ) {
	$main_blog_id = ec_get_blog_id( 'main' );
	if ( ! $main_blog_id || get_current_blog_id() !== $main_blog_id ) {
		return $items;
	}

	if ( get_query_var( 'extrachill_blog_archive' ) ) {
		return array(
			array(
				'name' => 'Extra Chill',
				'url'  => home_url( '/' ),
			),
			array(
				'name' => 'Blog',
				'url'  => '',
			),
		);
	}

	// A lone root item means the trail has no entry for the current page to place Blog above.
	if ( count( $items ) > 1 && extrachill_blog_is_inside_blog() ) {
		array_splice(
			$items,
			1,
			0,
			array(
				array(
					'name' => 'Blog',
					'url'  => home_url( '/blog' ),
				),
			)
		);
	}

	return $items;
}
add_filter( 'extrachill_seo_breadcrumb_items', 'extrachill_blog_schema_breadcrumb_items' );
