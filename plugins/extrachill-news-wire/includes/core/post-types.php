<?php
/**
 * News Wire post type helpers.
 *
 * The News Wire is moving from the festival-only `festival_wire` post type to
 * the general `news_wire` post type, organized by the `wire_topic` taxonomy.
 * During the transition both types are live, so every in-plugin post type
 * check goes through ec_news_wire_post_types() instead of naming one type.
 *
 * Plugins that cannot call into News Wire (it is a per-site plugin) keep an
 * inline array( 'festival_wire', 'news_wire' ) instead.
 *
 * @package ExtraChillNewsWire
 * @since 0.9.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'EC_NEWS_WIRE_POST_TYPE' ) ) {
	/** The general News Wire post type. */
	define( 'EC_NEWS_WIRE_POST_TYPE', 'news_wire' );
}

if ( ! defined( 'EC_NEWS_WIRE_LEGACY_POST_TYPE' ) ) {
	/** The festival-only post type being migrated into news_wire. */
	define( 'EC_NEWS_WIRE_LEGACY_POST_TYPE', 'festival_wire' );
}

if ( ! function_exists( 'ec_news_wire_post_types' ) ) {
	/**
	 * Post types that make up the News Wire during the transition.
	 *
	 * @return string[] Post type slugs, legacy first.
	 */
	function ec_news_wire_post_types() {
		return array( EC_NEWS_WIRE_LEGACY_POST_TYPE, EC_NEWS_WIRE_POST_TYPE );
	}
}

if ( ! function_exists( 'ec_news_wire_is_wire_post_type' ) ) {
	/**
	 * Whether a post type belongs to the News Wire.
	 *
	 * @param mixed $post_type Post type slug.
	 * @return bool
	 */
	function ec_news_wire_is_wire_post_type( $post_type ) {
		return is_string( $post_type ) && in_array( $post_type, ec_news_wire_post_types(), true );
	}
}
