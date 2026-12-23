<?php
/**
 * Search Algorithm for ExtraChill Search Plugin
 *
 * Contains the multisite search execution, FULLTEXT search integration,
 * and relevance scoring routines that operate on the helper utilities
 * from search-functions.php.
 *
 * Uses FULLTEXT for indexed words and a site-scoped REGEXP path for
 * two-character words that production InnoDB does not index.
 *
 * @package ExtraChill\Search
 * @since 0.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/TermMatcher.php';

/**
 * Words that appear in the block markup of nearly every post on this site.
 *
 * Block delimiter comments (`<!-- wp:namespace/name {"attr":...} -->`) are
 * stored in post_content, so their words are indexed by the FULLTEXT index.
 * When one block wraps every post (the events site's event-details block),
 * words like "data", "machine", "events" or "startdate" match every row and
 * any query containing them makes MariaDB rank the whole table (13s+ on
 * 329k rows). These words carry no search meaning on that site.
 *
 * Samples the newest block posts on the current blog and returns words found
 * inside block delimiters in at least 90% of them. Cached per blog.
 *
 * @return string[] Lowercase noise words.
 */
function extrachill_get_markup_noise_words() {
	$blog_id   = get_current_blog_id();
	$cache_key = 'markup_noise_words_' . $blog_id;
	$cached    = wp_cache_get( $cache_key, 'extrachill-search' );

	if ( ! is_array( $cached ) ) {
		$cached = get_transient( 'extrachill_search_markup_noise_words' );
	}

	if ( ! is_array( $cached ) ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Small bounded sample, cached below.
		$samples = $wpdb->get_col( "SELECT post_content FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_content LIKE '<!-- wp:%' ORDER BY ID DESC LIMIT 50" );
		$cached  = extrachill_compute_markup_noise_words( (array) $samples );
		set_transient( 'extrachill_search_markup_noise_words', $cached, 12 * HOUR_IN_SECONDS );
	}

	wp_cache_set( $cache_key, $cached, 'extrachill-search', HOUR_IN_SECONDS );

	/*
	 * Filter extrachill_search_noise_words: the words dropped from FULLTEXT
	 * queries on the current blog. Receives the lowercase words and blog ID.
	 */
	return array_values( array_map( 'strtolower', (array) apply_filters( 'extrachill_search_noise_words', $cached, $blog_id ) ) );
}

/**
 * Compute markup noise words from sampled post_content values.
 *
 * Tokenizes the way InnoDB FULLTEXT does (letters, digits and underscore;
 * minimum three characters) and keeps words present in block delimiters of
 * at least 90% of samples. Needs at least 10 samples to say anything.
 *
 * @param string[] $samples Post content samples.
 * @return string[] Lowercase noise words.
 */
function extrachill_compute_markup_noise_words( array $samples ) {
	$samples = array_values( array_filter( $samples, 'is_string' ) );
	if ( count( $samples ) < 10 ) {
		return array();
	}

	$document_frequency = array();
	foreach ( $samples as $content ) {
		preg_match_all( '/<!--\s+\/?wp:(.*?)\s*\/?-->/s', $content, $matches );
		$words = array();
		foreach ( $matches[1] as $delimiter ) {
			foreach ( extrachill_fulltext_tokenize( $delimiter ) as $word ) {
				$words[ $word ] = true;
			}
		}
		foreach ( array_keys( $words ) as $word ) {
			$document_frequency[ $word ] = ( $document_frequency[ $word ] ?? 0 ) + 1;
		}
	}

	$threshold = (int) ceil( count( $samples ) * 0.9 );
	$noise     = array();
	foreach ( $document_frequency as $word => $count ) {
		if ( $count >= $threshold ) {
			$noise[] = (string) $word;
		}
	}
	sort( $noise );

	return $noise;
}

/**
 * Split text into lowercase tokens using InnoDB's word characters.
 *
 * @param string $text       Text.
 * @param int    $min_length Minimum character count (production InnoDB defaults to 3).
 * @return string[] Tokens.
 */
function extrachill_fulltext_tokenize( $text, $min_length = 3 ) {
	$tokens = preg_split( '/[^\p{L}\p{N}_]+/u', strtolower( (string) $text ), -1, PREG_SPLIT_NO_EMPTY );
	$words  = array();
	foreach ( is_array( $tokens ) ? $tokens : array() as $token ) {
		if ( preg_match( '/^.{' . (int) $min_length . ',}/u', $token ) ) {
			$words[] = (string) $token;
		}
	}
	return $words;
}

/**
 * Normalize a query and split it into indexed words and two-character words.
 *
 * @param string $search_term Raw query.
 * @return array{indexed:string[],short:string[]} Unique search tokens by path.
 */
function extrachill_split_search_tokens( $search_term ) {
	$tokens = array(
		'indexed' => array(),
		'short'   => array(),
	);
	foreach ( array_unique( extrachill_fulltext_tokenize( extrachill_normalize_search_term( $search_term ), 2 ) ) as $word ) {
		$key              = preg_match( '/^..$/u', $word ) ? 'short' : 'indexed';
		$tokens[ $key ][] = $word;
	}
	return $tokens;
}

/**
 * Limit unindexed searches to the main blog and community forums.
 *
 * In particular, never scan the events site's ~329k data_machine_events rows.
 *
 * @return string[] Allowed post types on the current site.
 */
function extrachill_short_search_post_types() {
	if ( ! function_exists( 'ec_get_blog_id' ) ) {
		return array();
	}

	$blog_id = get_current_blog_id();
	if ( ec_get_blog_id( 'main' ) === $blog_id ) {
		return array( 'post' );
	}
	if ( ec_get_blog_id( 'community' ) === $blog_id ) {
		return array( 'topic', 'reply' );
	}
	return array();
}

/**
 * Remove markup noise words from a search term's words.
 *
 * Each word is compared by its FULLTEXT tokens, so "Wu-Tang" is kept unless
 * every token in it is noise. Returns an empty array when nothing searchable
 * is left; callers then skip the site instead of scanning every row.
 *
 * @param string[] $words Search words.
 * @param string[] $noise Lowercase noise words.
 * @return string[] Remaining words.
 */
function extrachill_strip_search_noise_words( array $words, array $noise ) {
	if ( empty( $noise ) ) {
		return $words;
	}

	$noise_lookup = array_flip( $noise );
	$kept         = array();
	foreach ( $words as $word ) {
		$tokens = extrachill_fulltext_tokenize( $word );
		$useful = array_filter(
			$tokens,
			static function ( $token ) use ( $noise_lookup ) {
				return ! isset( $noise_lookup[ $token ] );
			}
		);
		if ( ! empty( $useful ) ) {
			$kept[] = $word;
		}
	}

	return $kept;
}

/**
 * Build a BOOLEAN MODE expression from indexed tokens, excluding markup noise.
 *
 * @param string[] $tokens Indexed tokens (letters, digits and underscores only).
 * @return string Empty if there is nothing to match.
 */
function extrachill_build_indexed_search_match( array $tokens ) {
	global $wpdb;

	if ( empty( $tokens ) ) {
		return '';
	}

	$words = array_diff( $tokens, extrachill_get_markup_noise_words() );
	if ( empty( $words ) ) {
		return '';
	}

	// Tokenization removes BOOLEAN MODE operators before prefixing required words.
	return $wpdb->prepare(
		"MATCH({$wpdb->posts}.post_title, {$wpdb->posts}.post_excerpt, {$wpdb->posts}.post_content) AGAINST(%s IN BOOLEAN MODE)",
		'+' . implode( ' +', $words )
	);
}

/**
 * Build a word-boundary pattern for a two-character search token.
 *
 * ASCII initialisms also match their dotted spellings in stored text; query
 * normalization alone would miss titles such as "A.I. in Music".
 *
 * @param string $token Two-character token from the tokenizer.
 * @return string Regex body, without boundaries.
 */
function extrachill_short_search_pattern( $token ) {
	if ( preg_match( '/^[a-z]{2}$/', $token ) ) {
		return '(' . $token . '|' . $token[0] . '[.]' . $token[1] . ')';
	}
	return $token;
}

/**
 * Require every searchable word using FULLTEXT and/or bounded-site REGEXP.
 *
 * @param string $search_term Raw search term.
 * @return string|false SQL condition, or false for a blank query.
 */
function extrachill_build_fulltext_clause( $search_term ) {
	global $wpdb;

	if ( '' === trim( $search_term ) ) {
		return false;
	}

	$tokens     = extrachill_split_search_tokens( $search_term );
	$post_types = array();
	if ( ! empty( $tokens['short'] ) ) {
		$post_types = extrachill_short_search_post_types();
		if ( empty( $post_types ) ) {
			return '1=0';
		}
	}

	$conditions = array();
	$match      = extrachill_build_indexed_search_match( $tokens['indexed'] );
	if ( '' !== $match ) {
		$conditions[] = $match;
	}

	if ( ! empty( $post_types ) ) {
		$placeholders = implode( ', ', array_fill( 0, count( $post_types ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only the trusted table name and generated %s placeholders are interpolated.
		$conditions[] = $wpdb->prepare( "{$wpdb->posts}.post_type IN ($placeholders)", $post_types );
		foreach ( $tokens['short'] as $token ) {
			// MariaDB 10.x PCRE supports \b. prepare() escapes it for the SQL literal.
			$pattern      = '(?i)\b' . extrachill_short_search_pattern( $token ) . '\b';
			$conditions[] = $wpdb->prepare(
				"({$wpdb->posts}.post_title REGEXP %s OR {$wpdb->posts}.post_content REGEXP %s)",
				$pattern,
				$pattern
			);
		}
	}

	return empty( $conditions ) ? '1=0' : implode( ' AND ', $conditions );
}

/**
 * Filter: Replace WordPress LIKE search with FULLTEXT MATCH AGAINST.
 *
 * Hooked to 'posts_search' to replace the WHERE clause WordPress generates
 * for the 's' parameter. Only active when FULLTEXT index exists.
 *
 * @param string   $search SQL search clause.
 * @param WP_Query $query  WP_Query instance.
 * @return string Modified SQL search clause.
 */
function extrachill_fulltext_posts_search( $search, $query ) {
	if ( '' === (string) $query->get( 'extrachill_fulltext_term' ) ) {
		return $search;
	}

	$clause = extrachill_build_fulltext_clause( $query->get( 'extrachill_fulltext_term' ) );
	if ( ! $clause ) {
		return $search;
	}

	$search = ' AND ' . $clause;
	if ( ! is_user_logged_in() ) {
		global $wpdb;
		$search .= " AND ({$wpdb->posts}.post_password = '') ";
	}

	return $search;
}

/**
 * Filter: Add FULLTEXT relevance to ORDER BY.
 *
 * Hooked to 'posts_orderby' to sort by MySQL's FULLTEXT relevance score
 * instead of WordPress's default date ordering for marked queries.
 *
 * @param string   $orderby SQL orderby clause for search.
 * @param WP_Query $query   WP_Query instance.
 * @return string Modified ORDER BY clause.
 */
function extrachill_fulltext_posts_orderby( $orderby, $query ) {
	if ( '' === (string) $query->get( 'extrachill_fulltext_term' ) ) {
		return $orderby;
	}

	$tokens = extrachill_split_search_tokens( $query->get( 'extrachill_fulltext_term' ) );
	if ( ! empty( $tokens['short'] ) && empty( extrachill_short_search_post_types() ) ) {
		return $orderby;
	}

	$match = extrachill_build_indexed_search_match( $tokens['indexed'] );
	return '' === $match ? $orderby : $match . ' DESC';
}

/**
 * Mark the public frontend main search query as template-owned.
 *
 * WordPress must retain the parsed search state for template selection and
 * request globals, but the plugin template owns the canonical network query.
 *
 * @param WP_Query $query Main query candidate.
 * @return void
 */
function extrachill_route_frontend_search( $query ) {
	if ( is_admin() || ! $query->is_main_query() || ! $query->is_search() ) {
		return;
	}

	$search_term = $query->get( 's' );
	if ( '' === trim( (string) $search_term ) ) {
		return;
	}

	$query->set( 'extrachill_template_owned_search', true );
}

/**
 * Skip database execution for the template-owned frontend main query.
 *
 * Returning an empty posts array through WordPress's native short-circuit
 * keeps the main WP_Query and its search conditionals intact while ensuring
 * the network query rendered by the search template is the only content
 * search executed.
 *
 * @param WP_Post[]|int[]|null $posts Posts from an earlier short-circuit, or null.
 * @param WP_Query             $query Query instance.
 * @return WP_Post[]|int[]|null Empty posts for the marked main query, otherwise unchanged.
 */
function extrachill_short_circuit_frontend_search( $posts, $query ) {
	if ( null !== $posts || ! $query->get( 'extrachill_template_owned_search' ) ) {
		return $posts;
	}

	$query->found_posts   = 0;
	$query->max_num_pages = 0;

	return array();
}

/**
 * Run a WP_Query with FULLTEXT search enabled.
 *
 * Queries with indexed tokens fail closed if the FULLTEXT index is not ready.
 * Short-only searches do not need a FULLTEXT index.
 *
 * @param array  $query_args  WP_Query arguments (without 's' param).
 * @param string $search_term Search term.
 * @return WP_Query Query result.
 */
function extrachill_fulltext_query( $query_args, $search_term ) {
	if ( '' !== trim( $search_term ) ) {
		extrachill_require_search_index( extrachill_split_search_tokens( $search_term )['indexed'] );
		$query_args['extrachill_fulltext_term'] = $search_term;
	}

	return new WP_Query( $query_args );
}

/**
 * Fail closed when indexed words need an unavailable FULLTEXT index.
 *
 * @param string[] $indexed_tokens Indexed words in the query.
 * @return void
 */
function extrachill_require_search_index( array $indexed_tokens ) {
	if ( empty( $indexed_tokens ) ) {
		return;
	}

	$status = extrachill_get_fulltext_index_status();
	if ( ! $status['ready'] ) {
		extrachill_report_fulltext_index_failure( $status );
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		throw new RuntimeException( sprintf( 'Search index is not ready for blog %d: %s', $status['blog_id'], $status['reason'] ) );
	}
}

/**
 * Build the private cache identity for an eligible broad candidate query.
 *
 * A fixed physical bucket is derived from this identity, while the complete
 * digest is stored with the value to make bucket collisions safe.
 *
 * @param array  $query_args  Candidate WP_Query arguments.
 * @param string $search_term Search term.
 * @return array{digest:string,key:string,lock_key:string}|false Cache identity, or false when ineligible.
 */
function extrachill_get_candidate_cache_identity( $query_args, $search_term ) {
	$normalized = preg_replace( '/\s+/', ' ', extrachill_normalize_search_term( $search_term ) );
	if ( ! is_string( $normalized ) ) {
		return false;
	}

	$normalized = strtolower( trim( $normalized ) );
	$words      = preg_split( '/\s+/', $normalized, -1, PREG_SPLIT_NO_EMPTY );

	if (
		false === $words
		|| 1 !== count( $words )
		|| 'ids' !== ( $query_args['fields'] ?? '' )
		|| 200 !== (int) ( $query_args['posts_per_page'] ?? 0 )
		|| empty( $query_args['no_found_rows'] )
		|| ! empty( $query_args['meta_query'] )
		|| ! empty( $query_args['tax_query'] )
	) {
		return false;
	}

	$post_types    = array_values( (array) ( $query_args['post_type'] ?? array( 'post' ) ) );
	$post_statuses = array_values( (array) ( $query_args['post_status'] ?? array( 'publish' ) ) );
	sort( $post_types );
	sort( $post_statuses );

	$scope         = array(
		'schema'          => 1,
		'blog_id'         => get_current_blog_id(),
		'term_hash'       => hash( 'sha256', $normalized ),
		'post_types'      => $post_types,
		'post_statuses'   => $post_statuses,
		'password_scope'  => is_user_logged_in() ? 'authenticated' : 'public',
		'orderby'         => (string) ( $query_args['orderby'] ?? 'date' ),
		'order'           => strtoupper( (string) ( $query_args['order'] ?? 'DESC' ) ),
		'relevance'       => 'fulltext_with_scoped_short_tokens',
		'candidate_limit' => (int) $query_args['posts_per_page'],
		'generation'      => wp_cache_get_last_changed( 'posts' ),
	);
	$encoded_scope = wp_json_encode( $scope );
	if ( false === $encoded_scope ) {
		return false;
	}

	$digest = hash( 'sha256', $encoded_scope );
	$bucket = hexdec( substr( $digest, 0, 8 ) ) % 64;
	$key    = sprintf( 'candidate-v1-b%d-s%d', get_current_blog_id(), $bucket );

	return array(
		'digest'   => $digest,
		'key'      => $key,
		'lock_key' => $key . '-lock',
	);
}

/**
 * Get one site's bounded FULLTEXT candidate IDs, using fixed object-cache slots.
 *
 * @param array  $query_args  Candidate WP_Query arguments.
 * @param string $search_term Search term.
 * @return int[] Candidate post IDs in database relevance order.
 */
function extrachill_get_fulltext_candidate_ids( $query_args, $search_term ) {
	$tokens = extrachill_split_search_tokens( $search_term );
	if ( ! empty( $tokens['short'] ) ) {
		$query_args['post_type'] = array_values( array_intersect( (array) ( $query_args['post_type'] ?? 'post' ), extrachill_short_search_post_types() ) );
		if ( empty( $query_args['post_type'] ) ) {
			return array();
		}
	}

	$identity = extrachill_get_candidate_cache_identity( $query_args, $search_term );
	if ( false === $identity ) {
		$query = extrachill_fulltext_query( $query_args, $search_term );
		return array_map(
			static function ( $post ) {
				return $post instanceof WP_Post ? (int) $post->ID : (int) $post;
			},
			$query->posts
		);
	}

	// Validate the index even when serving candidates from the cache.
	extrachill_require_search_index( $tokens['indexed'] );

	$group  = 'extrachill-search-candidates';
	$cached = wp_cache_get( $identity['key'], $group );
	if ( is_array( $cached ) && hash_equals( $identity['digest'], $cached['digest'] ?? '' ) ) {
		return array_map( 'intval', (array) ( $cached['ids'] ?? array() ) );
	}

	$lock_token = uniqid( '', true );
	$has_lock   = wp_cache_add( $identity['lock_key'], $lock_token, $group, 10 );
	if ( ! $has_lock ) {
		for ( $attempt = 0; $attempt < 40; ++$attempt ) {
			usleep( 50000 );
			$cached = wp_cache_get( $identity['key'], $group );
			if ( is_array( $cached ) && hash_equals( $identity['digest'], $cached['digest'] ?? '' ) ) {
				return array_map( 'intval', (array) ( $cached['ids'] ?? array() ) );
			}
		}
	}

	try {
		$query_args['cache_results'] = false;
		$query                       = extrachill_fulltext_query( $query_args, $search_term );
		$post_ids                    = array_map(
			static function ( $post ) {
				return $post instanceof WP_Post ? (int) $post->ID : (int) $post;
			},
			$query->posts
		);

		if ( $has_lock ) {
			wp_cache_set(
				$identity['key'],
				array(
					'digest' => $identity['digest'],
					'ids'    => $post_ids,
				),
				$group,
				5 * MINUTE_IN_SECONDS
			);
		}
	} finally {
		if ( $has_lock && wp_cache_get( $identity['lock_key'], $group ) === $lock_token ) {
			wp_cache_delete( $identity['lock_key'], $group );
		}
	}

	return $post_ids;
}

/**
 * Word-level search fallback when primary search returns zero results.
 *
 * Uses FULLTEXT NATURAL LANGUAGE MODE (more forgiving than BOOLEAN MODE)
 * to find partial matches. Sites without a ready index fail closed.
 *
 * @param string $search_term Search query.
 * @param array  $blog_ids    Blog IDs to inspect.
 * @param array  $args        Query arguments.
 * @return array Matching search results.
 */
function extrachill_word_level_search_fallback( $search_term, $blog_ids, $args ) {
	$all_results     = array();
	$site_post_types = extrachill_get_site_post_types();
	$render_site_id  = ! empty( $args['group_threads'] ) ? (int) get_current_blog_id() : 0;

	foreach ( $blog_ids as $blog_id ) {
		$blog_details = get_blog_details( $blog_id );
		if ( ! $blog_details ) {
			continue;
		}

		switch_to_blog( $blog_id );

		try {
			$post_types = isset( $site_post_types[ $blog_id ] )
				? $site_post_types[ $blog_id ]
				: array( 'post', 'page' );

			$post_types = apply_filters( 'extrachill_search_site_post_types', $post_types, $blog_id );

			if ( empty( $post_types ) ) {
				continue;
			}

			$query_args = array(
				'post_type'      => array_values( $post_types ),
				'post_status'    => $args['post_status'],
				'posts_per_page' => 200, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- Bounded relevance candidate window.
				'fields'         => 'ids',
				'orderby'        => $args['orderby'],
				'order'          => $args['order'],
				'no_found_rows'  => true,
			);

			if ( ! empty( $args['meta_query'] ) ) {
				$query_args['meta_query'] = $args['meta_query'];
			}

			if ( ! empty( $args['tax_query'] ) ) {
				$query_args['tax_query'] = $args['tax_query'];
			}

			// Try FULLTEXT natural language mode (forgiving — returns partial matches).
			if ( extrachill_has_fulltext_index() ) {
				global $wpdb;
				$raw_words     = preg_split( '/\s+/', extrachill_normalize_search_term( $search_term ), -1, PREG_SPLIT_NO_EMPTY );
				$natural_words = extrachill_strip_search_noise_words(
					is_array( $raw_words ) ? $raw_words : array(),
					extrachill_get_markup_noise_words()
				);
				if ( empty( $natural_words ) ) {
					continue;
				}
				$escaped = $wpdb->_real_escape( implode( ' ', $natural_words ) );

				$natural_clause = sprintf(
					"MATCH(%s.post_title, %s.post_excerpt, %s.post_content) AGAINST('%s' IN NATURAL LANGUAGE MODE)",
					$wpdb->posts,
					$wpdb->posts,
					$wpdb->posts,
					$escaped
				);

				$query_args['extrachill_fulltext_natural'] = $natural_clause;

				$posts_search_filter = function ( $search ) use ( $natural_clause ) {
					$search = ' AND ' . $natural_clause;
					if ( ! is_user_logged_in() ) {
						global $wpdb;
						$search .= " AND ({$wpdb->posts}.post_password = '') ";
					}
					return $search;
				};

				add_filter( 'posts_search', $posts_search_filter, 10, 1 );

				try {
					$query = new WP_Query( $query_args );
				} finally {
					remove_filter( 'posts_search', $posts_search_filter, 10 );
				}
			} else {
				extrachill_report_fulltext_index_failure( extrachill_get_fulltext_index_status() );
				continue;
			}

			if ( $query->have_posts() ) {
				while ( $query->have_posts() ) {
					$query->the_post();
					global $post;

					$all_results[] = extrachill_hydrate_search_result( $post, $blog_id, $blog_details, ! empty( $args['group_threads'] ), $render_site_id );
				}
				wp_reset_postdata();
			}
		} catch ( Exception $e ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Search failures need server-side diagnostics.
			error_log( sprintf( 'Word-level fallback search error on blog %d: %s', $blog_id, $e->getMessage() ) );
		} finally {
			restore_current_blog();
		}
	}

	return $all_results;
}

/**
 * Build a reply URL when bbPress is not loaded on the requesting site.
 *
 * Call in the reply's blog context. Switching blogs changes the options and
 * posts tables, but does not load the destination's plugin or rewrite state.
 *
 * @param WP_Post $reply Reply post.
 * @param WP_Post $topic Parent topic.
 * @return string Reply URL.
 */
function extrachill_get_search_reply_url_fallback( $reply, $topic ) {
	global $wpdb;

	$page = 1;

	// Community forces a flat reply loop even if the bbPress option is on.
	// Elsewhere, bbPress renders threaded replies without pagination.
	$threaded = (int) ec_get_blog_id( 'community' ) !== get_current_blog_id()
		&& get_option( '_bbp_allow_threaded_replies', false )
		&& (int) get_option( '_bbp_thread_replies_depth', 2 ) >= 2;

	if ( ! $threaded ) {
		$position = (int) $reply->menu_order;
		if ( $position < 1 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Only legacy replies without a stored position need this count.
			$position = 1 + (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'reply' AND post_status = 'publish' AND post_date < %s",
					$topic->ID,
					$reply->post_date
				)
			);
		}

		// A separate lead topic is not part of the paginated reply loop.
		if ( ! get_option( '_bbp_show_lead_topic', false ) ) {
			++$position;
		}
		$per_page = (int) get_option( '_bbp_replies_per_page', 15 );
		$page     = (int) ceil( $position / ( $per_page > 0 ? $per_page : 15 ) );
	}

	return extrachill_get_search_topic_url_fallback( $topic, $page ) . '#post-' . $reply->ID;
}

/**
 * Build a topic URL when bbPress is not loaded on the requesting site.
 *
 * Call in the topic's blog context.
 *
 * @param WP_Post $topic Topic post.
 * @param int     $page  Reply page to link to.
 * @return string Topic URL.
 */
function extrachill_get_search_topic_url_fallback( $topic, $page = 1 ) {
	global $wp_rewrite;

	$structure = (string) get_option( 'permalink_structure' );
	$has_slug  = '' !== $topic->post_name && in_array( $topic->post_status, array( 'publish', 'closed' ), true );
	if ( '' === $structure || ! $has_slug ) {
		$url = home_url( $has_slug ? '?topic=' . $topic->post_name : '?post_type=topic&p=' . $topic->ID );
		return $page > 1 ? add_query_arg( 'paged', $page, $url ) : $url;
	}

	// Without the topic CPT, get_permalink() cannot build the pretty URL.
	$base = trim( (string) get_option( '_bbp_topic_slug', 't' ), '/' );
	if ( get_option( '_bbp_include_root', false ) ) {
		$base = trim( (string) get_option( '_bbp_root_slug', 'forums' ), '/' ) . '/' . $base;
	}
	if ( str_starts_with( $structure, '/index.php/' ) ) {
		$base = 'index.php/' . $base;
	}
	$path = $base . '/' . $topic->post_name;
	if ( $page > 1 ) {
		$path .= '/' . $wp_rewrite->pagination_base . '/' . $page;
	}

	// user_trailingslashit() normally uses the unswitched WP_Rewrite object.
	$url = home_url( $path . ( str_ends_with( $structure, '/' ) ? '/' : '' ) );
	return apply_filters( 'user_trailingslashit', $url, '' );
}

/**
 * Hydrate a search result array from a WP_Post object.
 *
 * Extracts post data, taxonomies, and thumbnail information into the
 * standardized search result format.
 *
 * @param WP_Post $post         Post object.
 * @param int     $blog_id      Blog ID.
 * @param WP_Site $blog_details Blog details object.
 * @param bool    $full_content Whether to use content past teasers and page breaks for snippets.
 * @param int     $render_site_id Site rendering badges, or zero for non-card consumers.
 * @return array Hydrated search result.
 */
function extrachill_hydrate_search_result( $post, $blog_id, $blog_details, $full_content = false, $render_site_id = 0 ) {
	// Pass the post explicitly: callers only run setup_postdata(), which does
	// not set the global $post these template tags fall back to.
	$post_title = get_the_title( $post );
	$permalink  = get_permalink( $post );
	$content    = $full_content
		? ( post_password_required( $post ) ? '' : $post->post_content )
		: get_the_content( null, false, $post );

	if ( 'reply' === $post->post_type && ! empty( $post->post_parent ) ) {
		$topic = get_post( $post->post_parent );
		if ( $topic ) {
			$topic_title = get_the_title( $topic );
			if ( ! empty( $topic_title ) ) {
				$post_title = 'Re: ' . $topic_title;
			}
			$permalink = function_exists( 'bbp_get_reply_url' )
				? bbp_get_reply_url( $post->ID )
				: extrachill_get_search_reply_url_fallback( $post, $topic );
		}
	} elseif ( 'topic' === $post->post_type && ! function_exists( 'bbp_get_topic_permalink' ) ) {
		$permalink = extrachill_get_search_topic_url_fallback( $post );
	}

	$taxonomies        = array();
	$public_taxonomies = get_taxonomies( array( 'public' => true ), 'objects' );
	foreach ( $public_taxonomies as $taxonomy ) {
		$terms = get_the_terms( $post->ID, $taxonomy->name );
		if ( $terms && ! is_wp_error( $terms ) ) {
			$taxonomies[ $taxonomy->name ] = wp_list_pluck( $terms, 'term_id', 'name' );
		}
	}

	$thumbnail_id   = get_post_thumbnail_id( $post->ID );
	$thumbnail_data = array();
	if ( $thumbnail_id ) {
		$thumbnail_metadata = wp_get_attachment_metadata( $thumbnail_id );
		$thumbnail_data     = array(
			'thumbnail_id'     => $thumbnail_id,
			'thumbnail_url'    => wp_get_attachment_image_url( $thumbnail_id, 'medium_large' ),
			'thumbnail_srcset' => wp_get_attachment_image_srcset( $thumbnail_id, 'medium_large' ),
			'thumbnail_sizes'  => wp_get_attachment_image_sizes( $thumbnail_id, 'medium_large' ),
			'thumbnail_alt'    => get_post_meta( $thumbnail_id, '_wp_attachment_image_alt', true ),
			'thumbnail_width'  => isset( $thumbnail_metadata['sizes']['medium_large']['width'] ) ? $thumbnail_metadata['sizes']['medium_large']['width'] : null,
			'thumbnail_height' => isset( $thumbnail_metadata['sizes']['medium_large']['height'] ) ? $thumbnail_metadata['sizes']['medium_large']['height'] : null,
		);
	}

	$result = array(
		'ID'            => $post->ID,
		'post_title'    => $post_title,
		'post_content'  => $content,
		'post_excerpt'  => has_excerpt( $post ) ? get_the_excerpt( $post ) : wp_trim_words( $content, 30 ),
		'post_date'     => $post->post_date,
		'post_modified' => $post->post_modified,
		'post_type'     => $post->post_type,
		'post_parent'   => $post->post_parent,
		'post_name'     => $post->post_name,
		'post_author'   => $post->post_author,
		'site_id'       => $blog_id,
		'site_name'     => $blog_details->blogname,
		'site_url'      => wp_parse_url( $blog_details->siteurl, PHP_URL_HOST ),
		'permalink'     => $permalink,
		'taxonomies'    => $taxonomies,
		'thumbnail'     => $thumbnail_data,
	);

	if ( $render_site_id && function_exists( 'extrachill_collect_taxonomy_badges' ) ) {
		$result['taxonomy_badges'] = extrachill_collect_taxonomy_badges( (int) $post->ID, $taxonomies, (int) $blog_id !== $render_site_id ? (int) $blog_id : 0 );
	}

	return $result;
}

/**
 * The page the visitor searched from.
 *
 * Prefers the JS-injected source_page field over unreliable wp_get_referer().
 *
 * @return string
 */
function extrachill_search_source_url() {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public read-only search.
	$source = ! empty( $_GET['source_page'] ) ? esc_url_raw( wp_unslash( $_GET['source_page'] ) ) : wp_get_referer();

	return false === $source ? '' : (string) $source;
}

/**
 * Search across multisite network with relevance scoring.
 *
 * Uses FULLTEXT indexes (MATCH AGAINST) when available for sub-second
 * searches across all network sites. Sites without an exact matching index
 * fail closed and emit diagnostics rather than scanning with LIKE.
 *
 * @param string $search_term Search query.
 * @param array  $site_urls   Optional site URL/domain list to restrict search.
 * @param array  $args        Optional overrides (limit, offset, filters, and
 *                            sort: 'relevance' (default), 'recent' or 'oldest';
 *                            group_threads: collapse forum hits for result cards).
 * @return array<int, array<string, mixed>>|array{results: array<int, array<string, mixed>>, total: int} Either results array or paginated data.
 */
function extrachill_network_search( $search_term, $site_urls = array(), $args = array() ) {
	if ( ! is_multisite() ) {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Invalid runtime state needs server-side diagnostics.
		error_log( 'Multisite search error: WordPress multisite not detected' );
		return array();
	}

	$defaults = array(
		'post_status'  => array( 'publish' ),
		'limit'        => 10,
		'offset'       => 0,
		'meta_query'   => null,
		'orderby'      => 'date',
		'order'        => 'DESC',
		'sort'         => 'relevance',
		'return_count' => false,
		'tax_query'    => null,
		// A close-match retry (see extrachill_get_search_results()) is the
		// same visitor search, so it must not fire a second performed event.
		'fire_action'  => true,
	);

	$args = wp_parse_args( $args, $defaults );
	$args = apply_filters( 'extrachill_search_args', $args, $search_term, $site_urls );

	$tokens = extrachill_split_search_tokens( $search_term );
	if ( '' !== trim( $search_term ) && empty( $tokens['indexed'] ) && empty( $tokens['short'] ) ) {
		return $args['return_count'] ? array(
			'results' => array(),
			'total'   => 0,
		) : array();
	}

	if ( empty( $site_urls ) ) {
		$network_sites = extrachill_get_network_sites();
		$blog_ids      = wp_list_pluck( $network_sites, 'id' );
	} else {
		$blog_ids = extrachill_resolve_site_urls( $site_urls );
	}

	if ( empty( $blog_ids ) ) {
		return array();
	}

	$all_results     = array();
	$site_post_types = extrachill_get_site_post_types();
	$render_site_id  = ! empty( $args['group_threads'] ) ? (int) get_current_blog_id() : 0;

	foreach ( $blog_ids as $blog_id ) {
		$blog_details = get_blog_details( $blog_id );
		if ( ! $blog_details ) {
			continue;
		}

		switch_to_blog( $blog_id );

		try {
			$post_types = isset( $site_post_types[ $blog_id ] )
				? $site_post_types[ $blog_id ]
				: array( 'post', 'page' );

			$post_types = apply_filters( 'extrachill_search_site_post_types', $post_types, $blog_id );

			if ( empty( $post_types ) ) {
				continue;
			}

			$query_args = array(
				'post_type'      => array_values( $post_types ),
				'post_status'    => $args['post_status'],
				'posts_per_page' => 200, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- Bounded relevance candidate window.
				'fields'         => 'ids',
				'orderby'        => $args['orderby'],
				'order'          => $args['order'],
				'no_found_rows'  => true,
			);

			if ( ! empty( $args['meta_query'] ) ) {
				$query_args['meta_query'] = $args['meta_query'];
			}

			if ( ! empty( $args['tax_query'] ) ) {
				$query_args['tax_query'] = $args['tax_query'];
			}

			$post_ids = extrachill_get_fulltext_candidate_ids( $query_args, $search_term );

			if ( ! empty( $post_ids ) ) {
				_prime_post_caches( $post_ids, true, true );
				foreach ( $post_ids as $post_id ) {
					$post = get_post( $post_id );
					if ( ! $post ) {
						continue;
					}

					setup_postdata( $post );
					$all_results[] = extrachill_hydrate_search_result( $post, $blog_id, $blog_details, ! empty( $args['group_threads'] ), $render_site_id );
				}
				wp_reset_postdata();
			}
		} catch ( Exception $e ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Per-site failures need server-side diagnostics.
			error_log( sprintf( 'Multisite search error on blog %d: %s', $blog_id, $e->getMessage() ) );
		} finally {
			restore_current_blog();
		}
	}

	// The forgiving fallback must not silently discard required short words.
	if ( empty( $all_results ) && empty( $tokens['short'] ) && ! empty( $tokens['indexed'] ) ) {
		$all_results = extrachill_word_level_search_fallback( $search_term, $blog_ids, $args );
	}

	$all_results = extrachill_order_search_results( $all_results, (string) $search_term, $args );
	if ( ! empty( $args['group_threads'] ) ) {
		$all_results = extrachill_group_search_threads( $all_results, (string) $search_term );
	}

	$total_results = count( $all_results );
	$all_results   = array_slice( $all_results, $args['offset'], $args['limit'] );

	$search_source_url = extrachill_search_source_url();

	/**
	 * Fires after a search is performed.
	 *
	 * Analytics tracking is intentionally NOT done here. This retrieval
	 * primitive is called by programmatic callers (the multisite-search
	 * ability, the events pipeline's artist-matching lookups, REST/CLI/agent
	 * searches) as well as the genuine frontend search-results render. Writing
	 * a `search` analytics event from inside this function logs a phantom
	 * human-search for every programmatic caller. The frontend-only listener
	 * that hooks this action (see extrachill-search.php) is responsible for
	 * writing the analytics event, gated on real-request context.
	 *
	 * @param string $search_term      The search query.
	 * @param int    $total_results    Total number of results found.
	 * @param string $search_source_url The page user was on before searching.
	 * @param array  $context           Correction context when fired by
	 *                                  extrachill_network_search_corrected():
	 *                                  corrected (bool), corrected_to,
	 *                                  corrected_from, total (results shown).
	 */
	if ( ! empty( $args['fire_action'] ) ) {
		do_action( 'extrachill_search_performed', $search_term, $total_results, $search_source_url );
	}

	if ( $args['return_count'] ) {
		return array(
			'results' => $all_results,
			'total'   => $total_results,
		);
	}

	return $all_results;
}

/**
 * Collapse ordered forum hits before counting or slicing the page.
 *
 * A thread keeps the position of its highest-ranked hit, but a matching
 * topic is always its representative. The destination is selected by
 * relevance even when the user sorts the cards by date.
 *
 * @param array<int, array<string, mixed>> $results Ordered search hits.
 * @param string                           $term    Search query.
 * @return array<int, array<string, mixed>> Grouped results.
 */
function extrachill_group_search_threads( array $results, $term ) {
	$cards   = array();
	$threads = array();

	foreach ( $results as $result ) {
		$is_reply = 'reply' === $result['post_type'];
		$topic_id = $is_reply ? (int) ( $result['post_parent'] ?? 0 ) : (int) $result['ID'];
		if ( ! $topic_id || ( ! $is_reply && 'topic' !== $result['post_type'] ) ) {
			$cards[] = $result;
			continue;
		}

		$key = $result['site_id'] . ':' . $topic_id;
		if ( ! isset( $threads[ $key ] ) ) {
			$threads[ $key ] = array(
				'index' => count( $cards ),
				'count' => 0,
			);
			$cards[]         = $result;
		}

		$index = $threads[ $key ]['index'];
		if ( ! $is_reply ) {
			$cards[ $index ] = $result;
			continue;
		}

		++$threads[ $key ]['count'];
		$score = $result['_search_score'] ?? extrachill_calculate_search_score( $result, $term );
		if ( ! isset( $threads[ $key ]['score'] ) || $score > $threads[ $key ]['score'] ) {
			$threads[ $key ]['score'] = $score;
			$threads[ $key ]['reply'] = $result;
			if ( 'reply' === $cards[ $index ]['post_type'] ) {
				$cards[ $index ] = $result;
			}
		}
	}

	foreach ( $threads as $thread ) {
		if ( $thread['count'] < 1 || ! isset( $thread['reply'] ) ) {
			continue;
		}
		$index    = $thread['index'];
		$is_topic = 'topic' === $cards[ $index ]['post_type'];
		// A lone reply card is already the match; only label real groups.
		if ( ! $is_topic && $thread['count'] < 2 ) {
			continue;
		}
		// Topic cards link to the topic; reply cards to the best reply.
		$cards[ $index ]['matching_replies']  = $thread['count'];
		$cards[ $index ]['matching_reply_id'] = (int) $thread['reply']['ID'];
		if ( $is_topic ) {
			$cards[ $index ]['matching_reply_content'] = $thread['reply']['post_content'];
		}
	}

	return $cards;
}

/**
 * Order merged search results.
 *
 * - 'recent' / 'oldest' order by post date.
 * - 'relevance' (default) orders by weighted score when a term is present,
 *   newest first on ties. Without a term, the legacy `orderby`/`order`
 *   date arguments apply.
 *
 * @param array<int, array<string, mixed>> $results     Hydrated search results.
 * @param string                           $search_term Search term.
 * @param array<string, mixed>             $args        Search arguments (sort, orderby, order).
 * @return array<int, array<string, mixed>> Ordered results.
 */
function extrachill_order_search_results( array $results, $search_term, array $args ) {
	$sort = isset( $args['sort'] ) ? (string) $args['sort'] : 'relevance';

	if ( 'recent' === $sort || 'oldest' === $sort ) {
		$direction = 'oldest' === $sort ? 1 : -1;
		usort(
			$results,
			static function ( $a, $b ) use ( $direction ) {
				$comparison = strtotime( (string) $a['post_date'] ) <=> strtotime( (string) $b['post_date'] );
				return $direction * $comparison;
			}
		);
		return $results;
	}

	if ( '' !== (string) $search_term ) {
		foreach ( $results as $index => $result ) {
			$results[ $index ]['_search_score'] = extrachill_calculate_search_score( $result, $search_term );
		}

		usort(
			$results,
			static function ( $a, $b ) {
				$score_diff = $b['_search_score'] <=> $a['_search_score'];
				if ( 0 !== $score_diff ) {
					return $score_diff;
				}
				return strtotime( (string) $b['post_date'] ) <=> strtotime( (string) $a['post_date'] );
			}
		);
		return $results;
	}

	if ( isset( $args['orderby'] ) && 'date' === $args['orderby'] ) {
		$ascending = isset( $args['order'] ) && 'ASC' === $args['order'];
		usort(
			$results,
			static function ( $a, $b ) use ( $ascending ) {
				$comparison = strtotime( (string) $b['post_date'] ) <=> strtotime( (string) $a['post_date'] );
				return $ascending ? -$comparison : $comparison;
			}
		);
	}

	return $results;
}

/**
 * Calculate weighted relevance score prioritizing exact matches.
 *
 * Scoring weights: exact title (1000), exact artist/venue tag (800), title
 * phrase (500), all words (400), content matches (max 200), recency (max 100).
 *
 * The exact tag weight makes "Lotus" rank posts tagged with the artist Lotus
 * above posts that only contain the word (Flying Lotus, Lotus Juice). Tags
 * are compared by normalized name, so it works on every site's own terms.
 *
 * @param array  $result      Search result data.
 * @param string $search_term Search query.
 * @return int Relevance score.
 */
function extrachill_calculate_search_score( $result, $search_term ) {
	$score       = 0;
	$term_lower  = strtolower( extrachill_normalize_search_term( $search_term ) );
	$title_lower = strtolower( extrachill_normalize_search_term( $result['post_title'] ) );
	if ( '' === trim( $term_lower ) ) {
		return 0;
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Preserve the established relevance input exactly.
	$content_lower = strtolower( extrachill_normalize_search_term( strip_tags( $result['post_content'] ) ) );

	$weights = apply_filters(
		'extrachill_search_scoring_weights',
		array(
			'exact_title_match'  => 1000,
			'exact_term_tag'     => 800,
			'title_phrase_match' => 500,
			'title_start_bonus'  => 200,
			'all_words_in_title' => 400,
			'topic_title_bonus'  => 1500,
			'per_word_in_title'  => 25,
			'content_per_match'  => 50,
			'content_max'        => 200,
			'recency_max'        => 100,
			'recency_days'       => 365,
		)
	);

	$tokens = extrachill_split_search_tokens( $search_term );
	if ( ! empty( $tokens['short'] ) ) {
		$title_tokens  = extrachill_fulltext_tokenize( $title_lower, 2 );
		$short_hits    = array_intersect( $tokens['short'], $title_tokens );
		$content_count = count( array_intersect( extrachill_fulltext_tokenize( $content_lower, 2 ), $tokens['short'] ) );

		if ( $term_lower === $title_lower ) {
			$score += $weights['exact_title_match'];
		} elseif ( ! empty( $short_hits ) ) {
			$score += $weights['title_phrase_match'];
			if ( ! array_diff( array_merge( $tokens['indexed'], $tokens['short'] ), $title_tokens ) ) {
				$score += $weights['all_words_in_title'];
			}
		}
	} elseif ( $term_lower === $title_lower ) {
		$score += $weights['exact_title_match'];
	} elseif ( false !== strpos( $title_lower, $term_lower ) ) {
		$score += $weights['title_phrase_match'];
		if ( 0 === strpos( $title_lower, $term_lower ) ) {
			$score += $weights['title_start_bonus'];
		}
	} else {
		$search_words = preg_split( '/\s+/', $term_lower, -1, PREG_SPLIT_NO_EMPTY );
		$words_found  = 0;
		if ( false === $search_words ) {
			$search_words = array();
		}

		foreach ( $search_words as $word ) {
			if ( false !== strpos( $title_lower, $word ) ) {
				++$words_found;
			}
		}

		if ( count( $search_words ) === $words_found && 1 < count( $search_words ) ) {
			$score += $weights['all_words_in_title'];
			$score += $words_found * $weights['per_word_in_title'];
		}
	}

	if ( 'topic' === ( $result['post_type'] ?? '' ) ) {
		// Fold dotted initialisms, e.g. "A.I. in Music" for "AI music".
		$folded_title = (string) preg_replace( '/(?<=\p{L})\.(?=\p{L})/u', '', mb_strtolower( $title_lower, 'UTF-8' ) );
		$title_words  = preg_split( '/[^\p{L}\p{N}]+/u', $folded_title, -1, PREG_SPLIT_NO_EMPTY );
		$query_words  = preg_split( '/[^\p{L}\p{N}]+/u', mb_strtolower( $term_lower, 'UTF-8' ), -1, PREG_SPLIT_NO_EMPTY );
		if ( $query_words && false !== $title_words && ! array_diff( $query_words, $title_words ) ) {
			$score += $weights['topic_title_bonus'] ?? 1500;
		}
	}

	if ( extrachill_search_result_has_exact_term_tag( $result, $search_term ) ) {
		$score += $weights['exact_term_tag'];
	}

	$content_count = $content_count ?? substr_count( $content_lower, $term_lower );
	$score        += min( $content_count * $weights['content_per_match'], $weights['content_max'] );

	$days_old      = ( time() - strtotime( $result['post_date'] ) ) / DAY_IN_SECONDS;
	$recency_score = max( 0, $weights['recency_max'] - ( $days_old / ( $weights['recency_days'] / 100 ) ) );
	$score        += $recency_score;

	return $score;
}

/**
 * Taxonomies whose exact-name tags boost a search result.
 *
 * @return string[]
 */
function extrachill_search_exact_tag_taxonomies() {
	/**
	 * Filter the taxonomies whose exact-name tags boost search relevance.
	 *
	 * @param string[] $taxonomies Taxonomy names.
	 */
	return (array) apply_filters( 'extrachill_search_exact_tag_taxonomies', array( 'artist', 'venue' ) );
}

/**
 * Whether a result is tagged with an artist/venue whose name is the query.
 *
 * @param array  $result      Hydrated search result (taxonomies: name => term_id per taxonomy).
 * @param string $search_term Search query.
 * @return bool
 */
function extrachill_search_result_has_exact_term_tag( $result, $search_term ) {
	if ( empty( $result['taxonomies'] ) || ! is_array( $result['taxonomies'] ) ) {
		return false;
	}

	$query = \ExtraChill\Search\TermMatcher::normalize( (string) $search_term );
	if ( strlen( $query ) < \ExtraChill\Search\TermMatcher::MIN_QUERY_LENGTH ) {
		return false;
	}

	foreach ( extrachill_search_exact_tag_taxonomies() as $taxonomy ) {
		foreach ( array_keys( (array) ( $result['taxonomies'][ $taxonomy ] ?? array() ) ) as $name ) {
			if ( \ExtraChill\Search\TermMatcher::normalize( (string) $name ) === $query ) {
				return true;
			}
		}
	}

	return false;
}
