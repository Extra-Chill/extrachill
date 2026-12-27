<?php
/**
 * Homepage Hook Registration
 *
 * Renders the extrachill.com (Blog ID 1) homepage: a router to every part of
 * the network. Hooks into the theme's extrachill_homepage_content action.
 *
 * @package ExtraChillBlog
 * @since 0.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tag a cross-site destination for the existing network bridge analytics.
 *
 * @param string $url      Destination URL.
 * @param string $site_key Canonical destination site key.
 * @param string $source   Analytics source placement.
 * @return string
 */
function extrachill_blog_bridge_url( $url, $site_key, $source = 'homepage' ) {
	return extrachill_network_bridge_tag_url( $url, $site_key, $source );
}

/**
 * Render the complete homepage content for extrachill.com
 */
function extrachill_blog_render_homepage() {
	require_once EXTRACHILL_BLOG_PLUGIN_DIR . 'inc/home/homepage-queries.php';

	include EXTRACHILL_BLOG_PLUGIN_DIR . 'inc/home/templates/router.php';
}
add_action( 'extrachill_homepage_content', 'extrachill_blog_render_homepage', 10 );

/**
 * Describe the homepage by what people can do here.
 *
 * @param string $description Default meta description.
 * @return string
 */
function extrachill_blog_homepage_description( $description ) {
	return is_front_page()
		? __( 'Find live music near you, talk with other fans, and get free tools for artists and venues.', 'extrachill-blog' )
		: $description;
}
add_filter( 'extrachill_seo_meta_description', 'extrachill_blog_homepage_description' );

/**
 * Enqueue homepage styles on front page
 */
function extrachill_blog_enqueue_home_styles() {
	if ( ! is_front_page() ) {
		return;
	}

	$css_path = EXTRACHILL_BLOG_PLUGIN_DIR . 'assets/css/home.css';
	if ( file_exists( $css_path ) ) {
		$css_version = filemtime( $css_path );
		wp_enqueue_style(
			'extrachill-blog-home',
			EXTRACHILL_BLOG_PLUGIN_URL . 'assets/css/home.css',
			array( 'extrachill-root' ),
			false !== $css_version ? (string) $css_version : false
		);
	}
}
add_action( 'wp_enqueue_scripts', 'extrachill_blog_enqueue_home_styles' );
