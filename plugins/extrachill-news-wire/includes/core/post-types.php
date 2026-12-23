<?php
/**
 * News Wire post type helpers.
 *
 * News Wire stories use one post type, organized by the `wire_topic` taxonomy.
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

if ( ! function_exists( 'ec_news_wire_post_types' ) ) {
	/**
	 * Post types that make up the News Wire.
	 *
	 * @return string[] Post type slugs.
	 */
	function ec_news_wire_post_types() {
		return array( EC_NEWS_WIRE_POST_TYPE );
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
