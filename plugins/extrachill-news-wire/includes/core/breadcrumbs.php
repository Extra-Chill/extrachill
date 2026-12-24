<?php
/**
 * Wire Breadcrumbs
 *
 * Handles breadcrumb overrides for wire.extrachill.com.
 *
 * @package ExtraChillNewsWire
 * @since 0.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/post-types.php';

/**
 * Customize breadcrumb root for wire site
 *
 * Produces "Extra Chill" root on the homepage and the News Wire archive, whose
 * trail is already "News Wire", and "Extra Chill → News Wire" on other pages.
 * Only applies on blog ID 11 (wire.extrachill.com).
 *
 * @hook extrachill_breadcrumbs_root
 * @param string $root_link Default root breadcrumb link HTML from theme
 * @return string Modified root link with wire context
 * @since 0.1.0
 */
function ec_wire_breadcrumb_root( $root_link ) {
	if ( get_current_blog_id() !== EC_BLOG_ID_WIRE ) {
		return $root_link;
	}

	if ( is_front_page() || is_post_type_archive( ec_news_wire_post_types() ) ) {
		$main_site_url = ec_get_site_url( 'main' );
		return '<a href="' . esc_url( $main_site_url ) . '">Extra Chill</a>';
	}

	$main_site_url = ec_get_site_url( 'main' );
	return '<a href="' . esc_url( $main_site_url ) . '">Extra Chill</a> › <a href="' . esc_url( home_url() ) . '">News Wire</a>';
}
add_filter( 'extrachill_breadcrumbs_root', 'ec_wire_breadcrumb_root' );

/**
 * Override breadcrumb trail for homepage
 *
 * Produces "News Wire" trail on homepage. Root function provides "Extra Chill" link.
 * Only applies on blog ID 11 (wire.extrachill.com) homepage.
 *
 * @hook extrachill_breadcrumbs_override_trail
 * @param string|false $custom_trail Existing custom trail from other filters
 * @return string|false Custom trail for homepage, unchanged otherwise
 * @since 0.1.0
 */
function ec_wire_breadcrumb_trail_homepage( $custom_trail ) {
	if ( get_current_blog_id() !== EC_BLOG_ID_WIRE || ! is_front_page() ) {
		return $custom_trail;
	}

	return '<span class="network-dropdown-target">News Wire</span>';
}
add_filter( 'extrachill_breadcrumbs_override_trail', 'ec_wire_breadcrumb_trail_homepage' );

/**
 * Override breadcrumb trail for archive pages
 *
 * Produces taxonomy-specific or post type archive trails after the root above.
 * Only applies on blog ID 11 (wire.extrachill.com).
 *
 * Output patterns:
 * - Taxonomy: "Extra Chill → News Wire → [Term Name]"
 * - Post type: "Extra Chill → News Wire"
 *
 * @hook extrachill_breadcrumbs_override_trail
 * @param string|false $custom_trail Custom breadcrumb trail from other filters
 * @return string|false Custom trail for archives, unchanged otherwise
 * @since 0.1.0
 */
function ec_wire_breadcrumb_trail_archives( $custom_trail ) {
	if ( get_current_blog_id() !== EC_BLOG_ID_WIRE ) {
		return $custom_trail;
	}

	// First, because ?festival= and ?location= also make the archive a taxonomy query.
	if ( is_post_type_archive( ec_news_wire_post_types() ) ) {
		return '<span>News Wire</span>';
	}

	if ( is_tax() ) {
		$term = get_queried_object();
		if ( $term && isset( $term->name ) ) {
			return '<span>' . esc_html( $term->name ) . '</span>';
		}
	}

	return $custom_trail;
}
add_filter( 'extrachill_breadcrumbs_override_trail', 'ec_wire_breadcrumb_trail_archives' );

/**
 * Override breadcrumb trail for single festival wire posts
 *
 * Produces post title trail. Root function provides "Extra Chill → News Wire" prefix.
 * Only applies on blog ID 11 (wire.extrachill.com).
 *
 * Output pattern: "Extra Chill → News Wire → [Post Title]"
 *
 * @hook extrachill_breadcrumbs_override_trail
 * @param string|false $custom_trail Custom breadcrumb trail from other filters
 * @return string|false Custom trail for single posts, unchanged otherwise
 * @since 0.1.0
 */
function ec_wire_breadcrumb_trail_single( $custom_trail ) {
	if ( get_current_blog_id() !== EC_BLOG_ID_WIRE || ! is_singular( ec_news_wire_post_types() ) ) {
		return $custom_trail;
	}

	return '<span class="breadcrumb-title">' . get_the_title() . '</span>';
}
add_filter( 'extrachill_breadcrumbs_override_trail', 'ec_wire_breadcrumb_trail_single' );

/**
 * Override back-to-home link label for wire pages
 *
 * Produces "Back to News Wire" on stories and term archives. The homepage keeps
 * the theme's label, and the News Wire archive links to the main site.
 * Only applies on blog ID 11 (wire.extrachill.com).
 *
 * @hook extrachill_back_to_home_label
 * @param string $label Default back-to-home link label from theme
 * @return string Modified label for wire pages, unchanged for homepage
 * @since 0.1.0
 */
function ec_wire_back_to_home_label( $label ) {
	if ( get_current_blog_id() !== EC_BLOG_ID_WIRE || is_front_page() ) {
		return $label;
	}

	if ( is_post_type_archive( ec_news_wire_post_types() ) ) {
		return '← Back to Extra Chill';
	}

	return '← Back to News Wire';
}
add_filter( 'extrachill_back_to_home_label', 'ec_wire_back_to_home_label', 10, 1 );

/**
 * Send the News Wire archive's back link to the main site
 *
 * The default is the wire homepage, which is the News Wire again.
 *
 * @hook extrachill_back_to_home_url
 * @param string $url Default back-to-home URL from theme
 * @return string Main site URL on the archive, unchanged elsewhere
 */
function ec_wire_back_to_home_url( $url ) {
	if ( get_current_blog_id() !== EC_BLOG_ID_WIRE || ! is_post_type_archive( ec_news_wire_post_types() ) ) {
		return $url;
	}

	return ec_get_site_url( 'main' );
}
add_filter( 'extrachill_back_to_home_url', 'ec_wire_back_to_home_url' );

/**
 * Override schema breadcrumb items for news wire site
 *
 * Aligns schema breadcrumbs with visual breadcrumbs for wire.extrachill.com.
 * Only applies on blog ID 11 (wire.extrachill.com).
 *
 * Output patterns:
 * - Homepage: [Extra Chill, News Wire]
 * - Single post: [Extra Chill, News Wire, Post Title]
 * - Taxonomy archive: [Extra Chill, News Wire, Term Name]
 * - Post type archive: [Extra Chill, News Wire]
 *
 * @hook extrachill_seo_breadcrumb_items
 * @param array $items Default breadcrumb items from SEO plugin
 * @return array Modified breadcrumb items for news wire context
 * @since 0.2.0
 */
function ec_wire_schema_breadcrumb_items( $items ) {
	if ( get_current_blog_id() !== EC_BLOG_ID_WIRE ) {
		return $items;
	}

	$main_site_url = ec_get_site_url( 'main' );

	// Homepage: Extra Chill → News Wire
	if ( is_front_page() ) {
		return array(
			array(
				'name' => 'Extra Chill',
				'url'  => $main_site_url,
			),
			array(
				'name' => 'News Wire',
				'url'  => '',
			),
		);
	}

	// Single festival wire post: Extra Chill → News Wire → Post Title
	if ( is_singular( ec_news_wire_post_types() ) ) {
		return array(
			array(
				'name' => 'Extra Chill',
				'url'  => $main_site_url,
			),
			array(
				'name' => 'News Wire',
				'url'  => home_url( '/' ),
			),
			array(
				'name' => get_the_title(),
				'url'  => '',
			),
		);
	}

	// Post type archive: Extra Chill → News Wire, filtered or not
	if ( is_post_type_archive( ec_news_wire_post_types() ) ) {
		return array(
			array(
				'name' => 'Extra Chill',
				'url'  => $main_site_url,
			),
			array(
				'name' => 'News Wire',
				'url'  => '',
			),
		);
	}

	// Taxonomy archive: Extra Chill → News Wire → Term Name
	if ( is_tax() ) {
		$term = get_queried_object();
		if ( $term && isset( $term->name ) ) {
			return array(
				array(
					'name' => 'Extra Chill',
					'url'  => $main_site_url,
				),
				array(
					'name' => 'News Wire',
					'url'  => home_url( '/' ),
				),
				array(
					'name' => $term->name,
					'url'  => '',
				),
			);
		}
	}

	return $items;
}
add_filter( 'extrachill_seo_breadcrumb_items', 'ec_wire_schema_breadcrumb_items' );
