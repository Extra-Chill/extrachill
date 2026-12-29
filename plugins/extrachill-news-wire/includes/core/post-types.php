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

/** Publish the owner registry and simple CPT permalink prefixes for switched readers. */
function ec_news_wire_publish_article_contract() {
	$post_types = array();
	foreach ( ec_news_wire_post_types() as $type ) {
		$registered = get_post_type_object( $type );
		if ( $registered && $registered->publicly_queryable ) {
			$post_types[ $type ] = trim( (string) ( $registered->rewrite['slug'] ?? '' ), '/' );
		}
	}
	$contract = array(
		'version'    => 1,
		'post_types' => $post_types,
	);
	if ( get_option( 'extrachill_news_wire_article_contract' ) !== $contract ) {
		update_option( 'extrachill_news_wire_article_contract', $contract, false );
	}
}
add_action( 'init', 'ec_news_wire_publish_article_contract', 20 );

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
