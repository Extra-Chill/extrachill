<?php
/**
 * Typo-tolerant term suggestions: candidate retrieval, caching and invalidation.
 *
 * The one shared primitive behind "Did you mean", close-match fallbacks and
 * exact-name entity rows on network search and the events calendar. Scoring
 * lives in ExtraChill\Search\TermMatcher (pure); this file fetches a bounded
 * candidate set from the target blog and caches ranked results.
 *
 * Candidate retrieval never runs edit distance over the full term table
 * (~118k artists on the events blog):
 *
 * 1. One scan of the terms table on the binary slug column for a word that
 *    starts with a query word's first three letters or ends with its last
 *    three (slugs are lowercase and hyphen separated, so word edges are
 *    LIKE-able; BINARY avoids the slow unicode collation). No join.
 * 2. TermMatcher matches those names in PHP; edit distance only runs on
 *    names whose length is within the edit budget.
 * 3. The best matches are joined to term_taxonomy by term_id (indexed) for
 *    taxonomy, count and term_taxonomy_id; empty terms are dropped.
 *
 * Results are cached per (blog, taxonomies, normalized query, limit) and a
 * per-blog version is bumped whenever a matched taxonomy's terms change.
 *
 * @package ExtraChill\Search
 */

use ExtraChill\Search\TermMatcher;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/TermMatcher.php';

/** Object cache group for suggestions. */
const EXTRACHILL_SEARCH_SUGGESTIONS_CACHE_GROUP = 'extrachill-search';

/** Most slug candidates read per query. */
const EXTRACHILL_SEARCH_SUGGESTIONS_MAX_CANDIDATES = 20000;

/** Most matched names hydrated with taxonomy data per query. */
const EXTRACHILL_SEARCH_SUGGESTIONS_MAX_HYDRATE = 500;

/**
 * Default taxonomies searched for suggestions.
 *
 * @return string[]
 */
function extrachill_search_suggestion_default_taxonomies() {
	/**
	 * Filter the taxonomies term suggestions search by default.
	 *
	 * @param string[] $taxonomies Taxonomy names.
	 */
	return array_values( array_filter( array_map( 'sanitize_key', (array) apply_filters( 'extrachill_search_suggestion_taxonomies', array( 'artist', 'venue', 'location' ) ) ) ) );
}

/**
 * Default blog for suggestions: the events site, where artist/venue/location pages live.
 *
 * @return int
 */
function extrachill_search_suggestion_default_blog_id() {
	if ( function_exists( 'ec_get_blog_id' ) ) {
		$events = (int) ec_get_blog_id( 'events' );
		if ( $events > 0 ) {
			return $events;
		}
	}

	return get_current_blog_id();
}

/**
 * Ranked term suggestions for a query.
 *
 * @param string $query Raw query.
 * @param array  $args {
 *     Optional.
 *
 *     @type string[] $taxonomies Taxonomies to search. Default artist, venue, location.
 *     @type int      $blog_id    Blog whose terms are searched. Default the events blog.
 *     @type int      $limit      Maximum suggestions. Default 5, max 25.
 * }
 * @return array<int, array{term_id:int, term_taxonomy_id:int, name:string, taxonomy:string, url:string, count:int, match:string, distance:int}>
 */
function extrachill_search_term_suggestions( $query, $args = array() ) {
	$query = trim( (string) $query );
	$args  = wp_parse_args(
		$args,
		array(
			'taxonomies' => array(),
			'blog_id'    => 0,
			'limit'      => 5,
		)
	);

	$normalized = TermMatcher::normalize( $query );
	if ( strlen( $normalized ) < TermMatcher::MIN_QUERY_LENGTH ) {
		return array();
	}

	$taxonomies = array_values( array_unique( array_filter( array_map( 'sanitize_key', (array) $args['taxonomies'] ) ) ) );
	if ( empty( $taxonomies ) ) {
		$taxonomies = extrachill_search_suggestion_default_taxonomies();
	}
	sort( $taxonomies );

	$blog_id = (int) $args['blog_id'] > 0 ? (int) $args['blog_id'] : extrachill_search_suggestion_default_blog_id();
	$limit   = max( 1, min( 25, (int) $args['limit'] ) );

	$switched = is_multisite() && get_current_blog_id() !== $blog_id;
	if ( $switched ) {
		if ( ! get_blog_details( $blog_id ) ) {
			return array();
		}
		switch_to_blog( $blog_id );
	}

	try {
		// Public read: only taxonomies with public archives are matchable.
		$taxonomies = array_values( array_filter( $taxonomies, static fn( $taxonomy ) => taxonomy_exists( $taxonomy ) && is_taxonomy_viewable( $taxonomy ) ) );
		if ( empty( $taxonomies ) ) {
			return array();
		}

		$version   = (int) wp_cache_get( 'term_suggestions_version', EXTRACHILL_SEARCH_SUGGESTIONS_CACHE_GROUP );
		$cache_key = 'term_suggestions_' . md5( (string) wp_json_encode( array( $blog_id, $taxonomies, $normalized, TermMatcher::fold( $query ), $limit, $version ) ) );
		$cached    = wp_cache_get( $cache_key, EXTRACHILL_SEARCH_SUGGESTIONS_CACHE_GROUP );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$suggestions = extrachill_search_compute_term_suggestions( $query, $taxonomies, $limit );
		wp_cache_set( $cache_key, $suggestions, EXTRACHILL_SEARCH_SUGGESTIONS_CACHE_GROUP, HOUR_IN_SECONDS );

		return $suggestions;
	} finally {
		if ( $switched ) {
			restore_current_blog();
		}
	}
}

/**
 * Uncached suggestion lookup on the current blog.
 *
 * @param string   $query      Raw query.
 * @param string[] $taxonomies Taxonomies to search.
 * @param int      $limit      Maximum suggestions.
 * @return array Ranked suggestions.
 */
function extrachill_search_compute_term_suggestions( $query, array $taxonomies, $limit ) {
	global $wpdb;

	$anchors = TermMatcher::anchors( $query );
	if ( empty( $anchors['prefix'] ) && empty( $anchors['suffix'] ) ) {
		return array();
	}

	$patterns = array();
	foreach ( $anchors['prefix'] as $anchor ) {
		$like       = $wpdb->esc_like( $anchor );
		$patterns[] = $like . '%';
		$patterns[] = '%-' . $like . '%';
	}
	foreach ( $anchors['suffix'] as $anchor ) {
		$like       = $wpdb->esc_like( $anchor );
		$patterns[] = '%' . $like;
		$patterns[] = '%' . $like . '-%';
	}

	$where = implode( ' OR ', array_fill( 0, count( $patterns ), 'slug LIKE BINARY %s' ) );

	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded candidate scan; results are cached by the caller.
	$rows = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT term_id, name FROM {$wpdb->terms} WHERE {$where} LIMIT %d",
			array_merge( $patterns, array( EXTRACHILL_SEARCH_SUGGESTIONS_MAX_CANDIDATES ) )
		),
		ARRAY_A
	);
	// phpcs:enable

	$matched = TermMatcher::match_rows( $query, (array) $rows );
	if ( empty( $matched ) ) {
		return array();
	}

	// Keep the closest names before reading taxonomy data. Count is not known
	// yet, so this cut is by tier and distance only.
	usort(
		$matched,
		static function ( array $a, array $b ) {
			return TermMatcher::sort_key( $a ) <=> TermMatcher::sort_key( $b );
		}
	);
	$by_term = array();
	foreach ( $matched as $row ) {
		$by_term[ (int) $row['term_id'] ] = $by_term[ (int) $row['term_id'] ] ?? $row;
	}
	$matched = $by_term;
	$matched = array_slice( $matched, 0, EXTRACHILL_SEARCH_SUGGESTIONS_MAX_HYDRATE, true );

	$term_ids          = array_keys( $matched );
	$term_placeholders = implode( ',', array_fill( 0, count( $term_ids ), '%d' ) );
	$tax_placeholders  = implode( ',', array_fill( 0, count( $taxonomies ), '%s' ) );

	// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Indexed term_id lookup; results are cached by the caller.
	$taxonomy_rows = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT term_id, term_taxonomy_id, taxonomy, count FROM {$wpdb->term_taxonomy}
			WHERE term_id IN ({$term_placeholders}) AND taxonomy IN ({$tax_placeholders}) AND count > 0",
			array_merge( $term_ids, $taxonomies )
		),
		ARRAY_A
	);
	// phpcs:enable

	$candidates = array();
	foreach ( (array) $taxonomy_rows as $taxonomy_row ) {
		$term_id = (int) $taxonomy_row['term_id'];
		if ( ! isset( $matched[ $term_id ] ) ) {
			continue;
		}
		$candidates[] = array(
			'term_id'          => $term_id,
			'term_taxonomy_id' => (int) $taxonomy_row['term_taxonomy_id'],
			'name'             => html_entity_decode( (string) $matched[ $term_id ]['name'], ENT_QUOTES, 'UTF-8' ),
			'taxonomy'         => (string) $taxonomy_row['taxonomy'],
			'count'            => (int) $taxonomy_row['count'],
			'match'            => $matched[ $term_id ]['match'],
			'distance'         => (int) $matched[ $term_id ]['distance'],
		);
	}

	$ranked = TermMatcher::rank( $candidates, $limit );

	$suggestions = array();
	foreach ( $ranked as $row ) {
		$url = get_term_link( $row['term_id'], $row['taxonomy'] );
		if ( is_wp_error( $url ) ) {
			continue;
		}
		$suggestions[] = array(
			'term_id'          => $row['term_id'],
			'term_taxonomy_id' => $row['term_taxonomy_id'],
			'name'             => $row['name'],
			'taxonomy'         => $row['taxonomy'],
			'url'              => (string) $url,
			'count'            => $row['count'],
			'match'            => $row['match'],
			'distance'         => $row['distance'],
		);
	}

	return $suggestions;
}

/**
 * Bump the suggestions cache version when a suggested taxonomy's terms change.
 *
 * Runs in the blog whose terms changed, so the version key lands in the same
 * per-blog cache namespace extrachill_search_term_suggestions() reads after
 * switching to that blog.
 *
 * @param int    $term_id  Term ID.
 * @param int    $tt_id    Term taxonomy ID.
 * @param string $taxonomy Taxonomy.
 * @return void
 */
function extrachill_search_bump_term_suggestions_version( $term_id = 0, $tt_id = 0, $taxonomy = '' ) {
	if ( '' !== (string) $taxonomy && ! in_array( (string) $taxonomy, extrachill_search_suggestion_default_taxonomies(), true ) ) {
		return;
	}

	$version = (int) wp_cache_get( 'term_suggestions_version', EXTRACHILL_SEARCH_SUGGESTIONS_CACHE_GROUP );
	wp_cache_set( 'term_suggestions_version', $version + 1, EXTRACHILL_SEARCH_SUGGESTIONS_CACHE_GROUP );
}
add_action( 'created_term', 'extrachill_search_bump_term_suggestions_version', 10, 3 );
add_action( 'edited_term', 'extrachill_search_bump_term_suggestions_version', 10, 3 );
add_action( 'delete_term', 'extrachill_search_bump_term_suggestions_version', 10, 3 );

/**
 * Human label for a suggestion's taxonomy.
 *
 * @param string $taxonomy Taxonomy name.
 * @return string
 */
function extrachill_search_suggestion_taxonomy_label( $taxonomy ) {
	$labels = array(
		'artist'   => __( 'Artist', 'extrachill-search' ),
		'venue'    => __( 'Venue', 'extrachill-search' ),
		'location' => __( 'City', 'extrachill-search' ),
	);

	return $labels[ $taxonomy ] ?? ucfirst( (string) $taxonomy );
}
