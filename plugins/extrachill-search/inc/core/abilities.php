<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'wp_abilities_api_categories_init', 'extrachill_search_register_category' );
add_action( 'wp_abilities_api_init', 'extrachill_register_abilities' );
add_action( 'wp_abilities_api_init', 'extrachill_register_term_suggestions_ability' );

/**
 * Register search ability category.
 */
function extrachill_search_register_category() {
	if ( ! function_exists( 'wp_register_ability_category' ) ) {
		return;
	}

	if ( function_exists( 'wp_has_ability_category' ) && wp_has_ability_category( 'extrachill-search' ) ) {
		return;
	}

	wp_register_ability_category(
		'extrachill-search',
		array(
			'label'       => __( 'Extra Chill Search', 'extrachill-search' ),
			'description' => __( 'Multisite search capabilities', 'extrachill-search' ),
		)
	);
}

function extrachill_register_abilities() {
	$result_schema = array(
		'type'       => 'object',
		'properties' => array(
			'ID'            => array(
				'type'        => 'integer',
				'description' => 'Post ID',
			),
			'post_title'    => array(
				'type'        => 'string',
				'description' => 'Post title',
			),
			'post_content'  => array(
				'type'        => 'string',
				'description' => 'Full post content; only present when include_content is true.',
			),
			'post_excerpt'  => array(
				'type'        => 'string',
				'description' => 'Post excerpt',
			),
			'post_date'     => array(
				'type'        => 'string',
				'description' => 'Post publication date',
			),
			'post_modified' => array(
				'type'        => 'string',
				'description' => 'Post last modified date',
			),
			'post_type'     => array(
				'type'        => 'string',
				'description' => 'Post type',
			),
			'post_name'     => array(
				'type'        => 'string',
				'description' => 'Post slug',
			),
			'post_author'   => array(
				'type'        => 'integer',
				'description' => 'Author ID',
			),
			'site_id'       => array(
				'type'        => 'integer',
				'description' => 'Source blog ID',
			),
			'site_name'     => array(
				'type'        => 'string',
				'description' => 'Source site name',
			),
			'site_url'      => array(
				'type'        => 'string',
				'description' => 'Source site URL (host only)',
			),
			'permalink'     => array(
				'type'        => 'string',
				'description' => 'Full post URL',
			),
			'taxonomies'    => array(
				'type'        => 'object',
				'description' => 'Taxonomy terms organized by taxonomy name',
			),
			'thumbnail'     => array(
				'type'        => 'object',
				'description' => 'Featured image data',
				'properties'  => array(
					'thumbnail_id'     => array( 'type' => 'integer' ),
					'thumbnail_url'    => array( 'type' => array( 'string', 'boolean' ) ),
					'thumbnail_srcset' => array( 'type' => array( 'string', 'boolean' ) ),
					'thumbnail_sizes'  => array( 'type' => array( 'string', 'boolean' ) ),
					'thumbnail_alt'    => array( 'type' => 'string' ),
				),
			),
			'_search_score' => array(
				'type'        => 'number',
				'description' => 'Relevance score (when searching)',
			),
		),
	);

	wp_register_ability(
		'extrachill/multisite-search',
		array(
			'label'               => __( 'Multisite Search', 'extrachill-search' ),
			'description'         => __( 'Search across all network sites in the WordPress multisite installation with relevance scoring.', 'extrachill-search' ),
			'category'            => 'extrachill-search',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'search_term'     => array(
						'type'        => 'string',
						'description' => __( 'The search query to find matching content across network sites.', 'extrachill-search' ),
					),
					'site_urls'       => array(
						'type'        => 'array',
						'items'       => array( 'type' => 'string' ),
						'description' => __( 'Optional array of specific site URLs/domains to search. If empty, searches all network sites.', 'extrachill-search' ),
					),
					'limit'           => array(
						'type'        => 'integer',
						'description' => __( 'Maximum number of results to return.', 'extrachill-search' ),
						'default'     => 10,
					),
					'offset'          => array(
						'type'        => 'integer',
						'description' => __( 'Number of results to skip for pagination.', 'extrachill-search' ),
						'default'     => 0,
					),
					'post_status'     => array(
						'type'        => 'array',
						'items'       => array(
							'type' => 'string',
							'enum' => array( 'publish' ),
						),
						'description' => __( 'Post statuses to include. Only published content is searchable through this ability.', 'extrachill-search' ),
						'default'     => array( 'publish' ),
					),
					'orderby'         => array(
						'type'        => 'string',
						'description' => __( 'Field to sort results by.', 'extrachill-search' ),
						'default'     => 'date',
					),
					'order'           => array(
						'type'        => 'string',
						'description' => __( 'Sort direction (ASC or DESC).', 'extrachill-search' ),
						'default'     => 'DESC',
					),
					'return_count'    => array(
						'type'        => 'boolean',
						'description' => __( 'If true, returns array with results and total count keys. If false, returns results array only.', 'extrachill-search' ),
						'default'     => false,
					),
					'include_content' => array(
						'type'        => 'boolean',
						'description' => __( 'Include full post content in each result. By default, results include excerpts without full content.', 'extrachill-search' ),
						'default'     => false,
					),
					'correct'         => array(
						'type'        => 'boolean',
						'description' => __( 'With return_count, re-run a zero-result query with a confident artist, venue or city name match and report it in corrected_from / corrected_to.', 'extrachill-search' ),
						'default'     => true,
					),
				),
				'required'   => array( 'search_term' ),
			),
			'output_schema'       => array(
				'anyOf' => array(
					array(
						'type'        => 'array',
						'description' => __( 'Array of search result objects when return_count is false.', 'extrachill-search' ),
						'items'       => $result_schema,
					),
					array(
						'type'        => 'object',
						'description' => __( 'Paginated results with total count when return_count is true.', 'extrachill-search' ),
						'required'    => array( 'results', 'total' ),
						'properties'  => array(
							'results'        => array(
								'type'        => 'array',
								'description' => 'Array of search results',
								'items'       => $result_schema,
							),
							'total'          => array(
								'type'        => 'integer',
								'description' => 'Total number of matching results',
							),
							'corrected_from' => array(
								'type'        => array( 'string', 'null' ),
								'description' => 'The query as typed when results come from a corrected query, else null',
							),
							'corrected_to'   => array(
								'type'        => array( 'string', 'null' ),
								'description' => 'The corrected query the results come from, else null',
							),
						),
					),
				),
			),
			'execute_callback'    => 'extrachill_ability_multisite_search',
			'permission_callback' => function () {
				return current_user_can( 'read' );
			},
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'     => true,
					'idempotent'   => true,
					'destructive'  => false,
					'instructions' => __( 'Search across all network sites using the provided search term. Returns paginated results sorted by relevance score and date. Use include_content only if you need full post content rather than excerpts alone.', 'extrachill-search' ),
				),
			),
		)
	);
}

/**
 * Register extrachill/search-term-suggestions.
 *
 * The shared typo-tolerant artist/venue/location matcher behind "Did you
 * mean", close-match fallbacks and exact-name entity rows. Term names, counts
 * and archive URLs are public data and the frontend consumers run for
 * anonymous visitors, so the ability is public read. It stays off REST: the
 * consumers are PHP callers on the network.
 *
 * @return void
 */
function extrachill_register_term_suggestions_ability() {
	wp_register_ability(
		'extrachill/search-term-suggestions',
		array(
			'label'               => __( 'Search Term Suggestions', 'extrachill-search' ),
			'description'         => __( 'Typo-tolerant artist, venue and location name matching: exact, normalized, prefix and close (edit-distance) matches ranked by event count.', 'extrachill-search' ),
			'category'            => 'extrachill-search',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'query'      => array(
						'type'        => 'string',
						'description' => __( 'Name as typed, possibly misspelled.', 'extrachill-search' ),
					),
					'taxonomies' => array(
						'type'        => 'array',
						'items'       => array( 'type' => 'string' ),
						'description' => __( 'Taxonomies to match. Defaults to artist, venue and location.', 'extrachill-search' ),
						'default'     => array( 'artist', 'venue', 'location' ),
					),
					'blog_id'    => array(
						'type'        => 'integer',
						'description' => __( 'Site whose terms are matched. Defaults to the events site.', 'extrachill-search' ),
						'minimum'     => 1,
					),
					'limit'      => array(
						'type'        => 'integer',
						'description' => __( 'Maximum suggestions.', 'extrachill-search' ),
						'default'     => 5,
						'minimum'     => 1,
						'maximum'     => 25,
					),
				),
				'required'   => array( 'query' ),
			),
			'output_schema'       => array(
				'type'  => 'array',
				'items' => array(
					'type'       => 'object',
					'properties' => array(
						'term_id'          => array( 'type' => 'integer' ),
						'term_taxonomy_id' => array( 'type' => 'integer' ),
						'name'             => array( 'type' => 'string' ),
						'taxonomy'         => array( 'type' => 'string' ),
						'url'              => array( 'type' => 'string' ),
						'count'            => array( 'type' => 'integer' ),
						'match'            => array(
							'type' => 'string',
							'enum' => array( 'exact', 'normalized', 'prefix', 'fuzzy' ),
						),
						'distance'         => array( 'type' => 'integer' ),
					),
				),
			),
			'execute_callback'    => 'extrachill_ability_search_term_suggestions',
			'permission_callback' => '__return_true',
			'meta'                => array(
				'show_in_rest' => false,
				'annotations'  => array(
					'readonly'     => true,
					'idempotent'   => true,
					'destructive'  => false,
					'instructions' => __( 'Resolve a possibly misspelled artist, venue or city name to real terms. Exact names come first, then word matches, then close spellings. Terms without tagged events are eligible.', 'extrachill-search' ),
				),
			),
		)
	);
}

/**
 * Execute extrachill/search-term-suggestions.
 *
 * @param array $input Ability input.
 * @return array|WP_Error Ranked suggestions.
 */
function extrachill_ability_search_term_suggestions( $input = array() ) {
	$query = isset( $input['query'] ) ? trim( (string) $input['query'] ) : '';
	if ( '' === $query ) {
		return new WP_Error(
			'missing_query',
			__( 'A query is required.', 'extrachill-search' ),
			array( 'status' => 400 )
		);
	}

	return extrachill_search_term_suggestions(
		$query,
		array(
			'taxonomies' => isset( $input['taxonomies'] ) ? (array) $input['taxonomies'] : array(),
			'blog_id'    => isset( $input['blog_id'] ) ? (int) $input['blog_id'] : 0,
			'limit'      => isset( $input['limit'] ) ? (int) $input['limit'] : 5,
		)
	);
}

function extrachill_ability_multisite_search( $input = array() ) {
	if ( empty( $input['search_term'] ) ) {
		return new WP_Error(
			'missing_search_term',
			__( 'Search term is required.', 'extrachill-search' ),
			array( 'status' => 400 )
		);
	}

	$search_term     = $input['search_term'];
	$site_urls       = isset( $input['site_urls'] ) ? $input['site_urls'] : array();
	$args            = extrachill_multisite_search_ability_args( $input );
	$include_content = rest_sanitize_boolean( is_scalar( $input['include_content'] ?? null ) ? (string) $input['include_content'] : '' );

	if ( ! function_exists( 'extrachill_network_search' ) ) {
		return new WP_Error(
			'search_function_unavailable',
			__( 'Multisite search function is not available.', 'extrachill-search' ),
			array( 'status' => 500 )
		);
	}

	if ( empty( $args['return_count'] ) ) {
		return extrachill_multisite_search_ability_results( extrachill_network_search( $search_term, $site_urls, $args ), $include_content );
	}

	if ( function_exists( 'extrachill_network_search_corrected' ) ) {
		$args['correct'] = ! isset( $input['correct'] ) || (bool) $input['correct'];
		$payload         = extrachill_network_search_corrected( $search_term, $site_urls, $args );
	} else {
		$payload = extrachill_network_search( $search_term, $site_urls, $args );
	}

	return extrachill_multisite_search_ability_output( $payload, $include_content );
}

/**
 * Shape the result list for the ability without changing network search data.
 *
 * @param array $results         Hydrated search results.
 * @param bool  $include_content Whether to keep full post content.
 * @return array Search results for the ability response.
 */
function extrachill_multisite_search_ability_results( array $results, $include_content = false ) {
	if ( ! $include_content ) {
		foreach ( $results as $index => $result ) {
			unset( $results[ $index ]['post_content'] );
		}
	}

	return $results;
}

/**
 * Paginated multisite-search ability output from a network search payload.
 *
 * @param array $payload         Network search payload, optionally with correction fields.
 * @param bool  $include_content Whether to keep full post content.
 * @return array{results: array, total: int, corrected_from: string|null, corrected_to: string|null}
 */
function extrachill_multisite_search_ability_output( array $payload, $include_content = false ) {
	return array(
		'results'        => extrachill_multisite_search_ability_results( (array) ( $payload['results'] ?? array() ), $include_content ),
		'total'          => isset( $payload['total'] ) ? (int) $payload['total'] : 0,
		'corrected_from' => $payload['corrected_from'] ?? null,
		'corrected_to'   => $payload['corrected_to'] ?? null,
	);
}

/**
 * Build extrachill_network_search() arguments from ability input.
 *
 * The ability is REST-visible and only requires the `read` capability, which
 * every logged-in network user has. It therefore always searches published
 * content: a caller-supplied `post_status` is never forwarded, so drafts,
 * private, pending and scheduled posts cannot leak across the network.
 *
 * @param array $input Ability input.
 * @return array Search arguments.
 */
function extrachill_multisite_search_ability_args( $input = array() ) {
	return array(
		'limit'        => isset( $input['limit'] ) ? (int) $input['limit'] : 10,
		'offset'       => isset( $input['offset'] ) ? (int) $input['offset'] : 0,
		'post_status'  => array( 'publish' ),
		'orderby'      => isset( $input['orderby'] ) ? $input['orderby'] : 'date',
		'order'        => isset( $input['order'] ) ? $input['order'] : 'DESC',
		'return_count' => isset( $input['return_count'] ) ? (bool) $input['return_count'] : false,
	);
}
