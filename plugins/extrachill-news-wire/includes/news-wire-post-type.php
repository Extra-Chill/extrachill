<?php
/**
 * News Wire post type and wire_topic taxonomy.
 *
 * `news_wire` is the general News Wire post type (archive at /news/). It sits
 * beside `festival_wire`, which stays registered at /festival-wire/ until the
 * gated `news-wire.post-type` migration has moved every post across.
 *
 * `wire_topic` is a hierarchical, wire-site-local taxonomy (it is not part of
 * the network term policy) with archives at /news/topic/<term>/.
 *
 * @package ExtraChillNewsWire
 * @since 0.9.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/core/post-types.php';

/** Taxonomy organizing News Wire posts by topic. */
const EC_NEWS_WIRE_TOPIC_TAXONOMY = 'wire_topic';

/** Option recording which version of the seeded topic terms exists. */
const EC_NEWS_WIRE_TOPIC_SEED_OPTION = 'ec_news_wire_topic_terms_seeded';

/** Bump when the seeded topic list changes. */
const EC_NEWS_WIRE_TOPIC_SEED_VERSION = '2';

/**
 * Seeded wire_topic terms, slug => name.
 *
 * @return array<string,string>
 */
function ec_news_wire_seed_topics() {
	return array(
		'festivals' => __( 'Festivals', 'extrachill' ),
		'releases'  => __( 'Releases', 'extrachill' ),
		'tours'     => __( 'Tours', 'extrachill' ),
		'industry'  => __( 'Industry', 'extrachill' ),
		'scene'     => __( 'Scene', 'extrachill' ),
		'pulse'     => __( 'Pulse', 'extrachill' ),
	);
}

/**
 * Register the wire_topic taxonomy.
 *
 * Registered before the news_wire post type so its /news/topic/ rewrite rules
 * are matched ahead of the post type's /news/<slug>/<attachment>/ rules.
 *
 * @return void
 */
function ec_news_wire_register_topic_taxonomy() {
	$labels = array(
		'name'              => _x( 'Wire Topics', 'taxonomy general name', 'extrachill' ),
		'singular_name'     => _x( 'Wire Topic', 'taxonomy singular name', 'extrachill' ),
		'search_items'      => __( 'Search Wire Topics', 'extrachill' ),
		'all_items'         => __( 'All Wire Topics', 'extrachill' ),
		'parent_item'       => __( 'Parent Wire Topic', 'extrachill' ),
		'parent_item_colon' => __( 'Parent Wire Topic:', 'extrachill' ),
		'edit_item'         => __( 'Edit Wire Topic', 'extrachill' ),
		'update_item'       => __( 'Update Wire Topic', 'extrachill' ),
		'add_new_item'      => __( 'Add New Wire Topic', 'extrachill' ),
		'new_item_name'     => __( 'New Wire Topic Name', 'extrachill' ),
		'menu_name'         => __( 'Topics', 'extrachill' ),
	);

	register_taxonomy(
		EC_NEWS_WIRE_TOPIC_TAXONOMY,
		array( EC_NEWS_WIRE_POST_TYPE ),
		array(
			'labels'            => $labels,
			'hierarchical'      => true,
			'public'            => true,
			'show_ui'           => true,
			'show_admin_column' => true,
			'show_in_nav_menus' => true,
			'show_in_rest'      => true,
			'query_var'         => true,
			'rewrite'           => array(
				'slug'         => 'news/topic',
				'with_front'   => false,
				'hierarchical' => true,
			),
		)
	);
}
add_action( 'init', 'ec_news_wire_register_topic_taxonomy', 0 );

/**
 * Register the news_wire post type.
 *
 * Mirrors festival_wire's supports and visibility.
 *
 * @return void
 */
function ec_news_wire_register_post_type() {
	$labels = array(
		'name'                  => _x( 'News Wire', 'Post Type General Name', 'extrachill' ),
		'singular_name'         => _x( 'News Wire', 'Post Type Singular Name', 'extrachill' ),
		'menu_name'             => __( 'News Wire', 'extrachill' ),
		'name_admin_bar'        => __( 'News Wire', 'extrachill' ),
		'archives'              => __( 'News Wire Archives', 'extrachill' ),
		'attributes'            => __( 'News Wire Attributes', 'extrachill' ),
		'parent_item_colon'     => __( 'Parent Item:', 'extrachill' ),
		'all_items'             => __( 'All News Wire', 'extrachill' ),
		'add_new_item'          => __( 'Add New News Wire', 'extrachill' ),
		'add_new'               => __( 'Add New', 'extrachill' ),
		'new_item'              => __( 'New News Wire', 'extrachill' ),
		'edit_item'             => __( 'Edit News Wire', 'extrachill' ),
		'update_item'           => __( 'Update News Wire', 'extrachill' ),
		'view_item'             => __( 'View News Wire', 'extrachill' ),
		'view_items'            => __( 'View News Wire', 'extrachill' ),
		'search_items'          => __( 'Search News Wire', 'extrachill' ),
		'not_found'             => __( 'Not found', 'extrachill' ),
		'not_found_in_trash'    => __( 'Not found in Trash', 'extrachill' ),
		'featured_image'        => __( 'Featured Image', 'extrachill' ),
		'set_featured_image'    => __( 'Set featured image', 'extrachill' ),
		'remove_featured_image' => __( 'Remove featured image', 'extrachill' ),
		'use_featured_image'    => __( 'Use as featured image', 'extrachill' ),
		'insert_into_item'      => __( 'Insert into item', 'extrachill' ),
		'uploaded_to_this_item' => __( 'Uploaded to this item', 'extrachill' ),
		'items_list'            => __( 'News Wire list', 'extrachill' ),
		'items_list_navigation' => __( 'News Wire list navigation', 'extrachill' ),
		'filter_items_list'     => __( 'Filter news wire list', 'extrachill' ),
	);

	register_post_type(
		EC_NEWS_WIRE_POST_TYPE,
		array(
			'label'               => __( 'News Wire', 'extrachill' ),
			'description'         => __( 'Music news across the Extra Chill network', 'extrachill' ),
			'labels'              => $labels,
			'supports'            => array( 'title', 'editor', 'excerpt', 'author', 'thumbnail', 'revisions', 'custom-fields' ),
			'taxonomies'          => array( EC_NEWS_WIRE_TOPIC_TAXONOMY ),
			'hierarchical'        => false,
			'public'              => true,
			'show_ui'             => true,
			'show_in_menu'        => true,
			'menu_position'       => 5,
			'menu_icon'           => 'dashicons-megaphone',
			'show_in_admin_bar'   => true,
			'show_in_nav_menus'   => true,
			'can_export'          => true,
			'has_archive'         => true,
			'rewrite'             => array(
				'slug'       => 'news',
				'with_front' => false,
			),
			'exclude_from_search' => false,
			'publicly_queryable'  => true,
			'capability_type'     => 'post',
			'show_in_rest'        => true,
		)
	);
}
add_action( 'init', 'ec_news_wire_register_post_type', 0 );

/**
 * Create the seeded wire_topic terms that do not exist yet.
 *
 * Idempotent. Returns slug => term ID for every seeded topic that exists.
 *
 * @return array<string,int>
 */
function ec_news_wire_ensure_topic_terms() {
	$term_ids = array();
	if ( ! taxonomy_exists( EC_NEWS_WIRE_TOPIC_TAXONOMY ) ) {
		return $term_ids;
	}

	foreach ( ec_news_wire_seed_topics() as $slug => $name ) {
		$existing = get_term_by( 'slug', $slug, EC_NEWS_WIRE_TOPIC_TAXONOMY );
		if ( $existing instanceof WP_Term ) {
			$term_ids[ $slug ] = (int) $existing->term_id;
			continue;
		}

		$created = wp_insert_term( $name, EC_NEWS_WIRE_TOPIC_TAXONOMY, array( 'slug' => $slug ) );
		if ( ! is_wp_error( $created ) ) {
			$term_ids[ $slug ] = (int) $created['term_id'];
		}
	}

	return $term_ids;
}

/**
 * Seed the wire_topic terms once per seed version.
 *
 * Cheap on every request: one autoloaded option read after the first run.
 *
 * @return void
 */
function ec_news_wire_maybe_seed_topic_terms() {
	if ( EC_NEWS_WIRE_TOPIC_SEED_VERSION === get_option( EC_NEWS_WIRE_TOPIC_SEED_OPTION ) ) {
		return;
	}

	$term_ids = ec_news_wire_ensure_topic_terms();
	if ( count( $term_ids ) === count( ec_news_wire_seed_topics() ) ) {
		update_option( EC_NEWS_WIRE_TOPIC_SEED_OPTION, EC_NEWS_WIRE_TOPIC_SEED_VERSION, true );
	}
}
add_action( 'init', 'ec_news_wire_maybe_seed_topic_terms', 30 );
