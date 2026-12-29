<?php
/**
 * Published article lookup by exact, destination-local taxonomy slug.
 *
 * @package ExtraChillNetwork
 */

defined( 'ABSPATH' ) || exit;

/**
 * Read the Wire owner's published article registry. A switched request does
 * not inherit its registered post types or their rewrite rules.
 *
 * @return array<string,string> Post type => rewrite prefix (empty for plain links).
 */
function extrachill_network_wire_article_types() {
	$blog_id  = (int) ec_get_blog_id( 'wire' );
	$contract = $blog_id && get_site( $blog_id ) ? get_blog_option( $blog_id, 'extrachill_news_wire_article_contract', array() ) : array();
	if ( ! is_array( $contract ) || 1 !== ( $contract['version'] ?? null ) || ! is_array( $contract['post_types'] ?? null ) ) {
		return array();
	}

	foreach ( $contract['post_types'] as $type => $prefix ) {
		if ( ! is_string( $type ) || ! preg_match( '/^[a-z0-9_-]{1,20}$/D', $type )
			|| ! is_string( $prefix ) || ( '' !== $prefix && ! preg_match( '~^[a-z0-9_-]+(?:/[a-z0-9_-]+)*$~D', $prefix ) ) ) {
			return array();
		}
	}
	return $contract['post_types'];
}

/**
 * Look up a bounded set of articles, in destination priority and recency order.
 *
 * The primary taxonomy labels a story whenever it matches. Secondary labels
 * use only matching terms named in the headline, or fall back to all matching
 * terms if none is named and the story has at most three terms in that taxonomy.
 * Pass the primary taxonomy even when the source does not have any such terms.
 *
 * @param array $terms_by_taxonomy Ordered taxonomy => source terms. Earlier taxonomies label first.
 * @param array $sources          Ordered site key => post type / rewrite prefix map; null uses core permalinks.
 * @param int   $limit            Maximum articles (at most five).
 * @return array Labeled articles with destination, title and normalized permalink.
 */
function extrachill_network_related_articles( array $terms_by_taxonomy, array $sources, int $limit = 5 ): array {
	$terms = array();
	foreach ( $terms_by_taxonomy as $taxonomy => $items ) {
		$terms[ $taxonomy ] = array();
		foreach ( $items as $term ) {
			if ( $term instanceof WP_Term ) {
				$terms[ $taxonomy ][ $term->slug ] = $term->name;
			}
		}
	}
	$limit = min( 5, $limit );
	if ( ! array_filter( $terms ) || $limit < 1 ) {
		return array();
	}

	$candidates = array();
	foreach ( $sources as $site_key => $types ) {
		$blog_id = (int) ec_get_blog_id( $site_key );
		if ( ! $blog_id || ! $types || get_current_blog_id() === $blog_id ) {
			continue;
		}

		$site_candidates = ec_owner_projection_on_blog(
			$site_key,
			static function () use ( $terms, $types, $blog_id ) {
				return extrachill_network_related_article_candidates( $terms, $types, $blog_id );
			},
			array()
		);

		foreach ( $site_candidates as $candidate ) {
			$candidates[] = array( 'site_key' => $site_key ) + $candidate;
		}
	}

	$selected    = array();
	$used_labels = array();
	// Spread picks across all sites before filling any slots with repeat labels.
	foreach ( array( true, false ) as $spread ) {
		foreach ( $candidates as $index => $candidate ) {
			if ( count( $selected ) >= $limit ) {
				break 2;
			}
			if ( isset( $selected[ $index ] ) ) {
				continue;
			}
			$labels = $spread ? array_diff_key( $candidate['labels'], $used_labels ) : $candidate['labels'];
			if ( ! $labels ) {
				continue;
			}
			$used_labels[ array_key_first( $labels ) ] = true;
			$selected[ $index ]                        = array(
				'site_key' => $candidate['site_key'],
				'url'      => $candidate['url'],
				'title'    => $candidate['title'],
				'label'    => reset( $labels ),
			);
		}
	}
	// Display in destination and recency order, regardless of selection pass.
	ksort( $selected );
	return array_values( $selected );
}

/** Query/cache candidates in the destination blog context. */
function extrachill_network_related_article_candidates( array $terms, array $types, int $blog_id ): array {
	$revision  = get_option( 'extrachill_article_revision', '' );
	$signature = md5( (string) wp_json_encode( array( $types, array_keys( $terms ) ) ) );
	$index_key = 'ec_article_index_' . $signature;
	$index     = get_transient( $index_key );
	if ( ! is_array( $index ) || $revision !== $index['revision'] ) {
		$index = array(
			'revision' => $revision,
			'terms'    => extrachill_network_published_article_terms( array_keys( $terms ), array_keys( $types ) ),
		);
		set_transient( $index_key, $index, 5 * MINUTE_IN_SECONDS );
	}

	$matches = array();
	foreach ( $terms as $taxonomy => $slugs ) {
		$ids      = array_intersect_key( $index['terms'][ $taxonomy ] ?? array(), $slugs );
		$matches += array_flip( $ids );
	}
	if ( ! $matches ) {
		return array();
	}

	// Cache data, not rendered markup; names are included because the source
	// site supplies the reader-facing label and can rename it independently.
	$key    = 'ec_articles_v2_' . md5( (string) wp_json_encode( array( $signature, $terms, array_keys( $matches ) ) ) );
	$cached = get_transient( $key );
	if ( is_array( $cached ) && $revision === $cached['revision'] ) {
		return $cached['articles'];
	}

	$query = new WP_Query();
	// Core can split a small query into ID and post-row reads. Keep this
	// lookup to one article SELECT even on a cold object cache.
	$keep_rows = static fn ( $split, $current ) => $current === $query ? false : $split;
	add_filter( 'split_the_query', $keep_rows, 10, 2 );
	try {
		$query->query(
			array(
				'post_type'              => array_keys( $types ),
				'post_status'            => 'publish',
				'has_password'           => false,
				'posts_per_page'         => 25,
				'orderby'                => array(
					'date' => 'DESC',
					'ID'   => 'DESC',
				),
				'ignore_sticky_posts'    => true,
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				// Prime categories in one batch if the blog permalink uses %category%.
				'update_post_term_cache' => array_key_exists( 'post', $types ) && str_contains( (string) get_option( 'permalink_structure' ), '%category%' ),
				'suppress_filters'       => true,
				'tax_query'              => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- One indexed query for the whole lineup.
					array(
						'field'            => 'term_taxonomy_id',
						'terms'            => array_keys( $matches ),
						'include_children' => false,
					),
				),
			)
		);
	} finally {
		remove_filter( 'split_the_query', $keep_rows, 10 );
	}
	$articles = array();
	$posts    = array_filter( $query->posts, static fn ( $post ) => $post instanceof WP_Post );
	if ( $posts ) {
		$relationships = wp_get_object_terms(
			wp_list_pluck( $posts, 'ID' ),
			array_keys( $terms ),
			array(
				'fields'                 => 'all_with_object_id',
				'update_term_meta_cache' => false,
			)
		);
		$by_post       = array();
		foreach ( is_wp_error( $relationships ) ? array() : $relationships as $term ) {
			// Core attaches object_id for all_with_object_id term queries.
			if ( isset( $term->object_id ) ) {
				$by_post[ $term->object_id ][ $term->taxonomy ][ $term->slug ] = true;
			}
		}
		$preferred = array_key_first( $terms );
		foreach ( $posts as $post ) {
			$labels = array();
			foreach ( $terms as $taxonomy => $slugs ) {
				$assigned = $by_post[ $post->ID ][ $taxonomy ] ?? array();
				$shared   = array_intersect_key( $slugs, $assigned );
				if ( ! $shared ) {
					continue;
				}
				if ( $taxonomy !== $preferred ) {
					$named = extrachill_network_headline_terms( $post->post_title, $shared );
					if ( $named ) {
						$shared = $named;
					} elseif ( count( $assigned ) > 3 ) {
						break;
					}
				}
				foreach ( $shared as $slug => $name ) {
					$labels[ $taxonomy . ':' . $slug ] = $name;
				}
				break;
			}
			if ( ! $labels || '' === trim( $post->post_title ) ) {
				continue;
			}
			$url = extrachill_network_article_permalink( $post, $types[ $post->post_type ], $blog_id );
			if ( '' !== $url ) {
				$articles[] = array(
					'labels' => $labels,
					'url'    => $url,
					'title'  => $post->post_title,
				);
			}
		}
	}
	set_transient(
		$key,
		array(
			'revision' => $revision,
			'articles' => $articles,
		),
		5 * MINUTE_IN_SECONDS
	);
	return $articles;
}

/** Keep only terms whose names occur as whole words in the headline. */
function extrachill_network_headline_terms( string $headline, array $terms ): array {
	$normalize = static fn ( string $text ): string => str_replace( array( '‘', '’' ), "'", html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	$headline  = $normalize( $headline );
	return array_filter(
		$terms,
		static function ( string $name ) use ( $headline, $normalize ): bool {
			$name = preg_quote( $normalize( $name ), '/' );
			return '' !== $name && 1 === preg_match( '/(?<![\p{L}\p{M}\p{N}_])' . $name . '(?![\p{L}\p{M}\p{N}_])/iu', $headline );
		}
	);
}

/** Build a permalink without needing destination-owned CPT registration. */
function extrachill_network_article_permalink( WP_Post $post, ?string $prefix, int $blog_id ): string {
	if ( null === $prefix ) {
		$url = get_permalink( $post );
	} elseif ( $prefix && get_option( 'permalink_structure' ) && $post->post_name ) {
		$url = home_url( '/' . $prefix . '/' . $post->post_name );
	} else {
		$url = add_query_arg(
			array(
				'post_type' => $post->post_type,
				'p'         => $post->ID,
			),
			home_url( '/' )
		);
	}
	return extrachill_normalize_url_for_blog( $url, $blog_id );
}

/** Fetch the exact published taxonomy/slug index without archive URL work. */
function extrachill_network_published_article_terms( array $taxonomies, array $types ): array {
	global $wpdb;

	$tax_placeholders  = implode( ',', array_fill( 0, count( $taxonomies ), '%s' ) );
	$type_placeholders = implode( ',', array_fill( 0, count( $types ), '%s' ) );
	// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Cached by caller; interpolated lists contain only placeholders.
	$rows = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT DISTINCT tt.taxonomy, t.slug, tt.term_taxonomy_id
			FROM {$wpdb->posts} p
			INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id = p.ID
			INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
			INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id
			WHERE p.post_status = 'publish' AND p.post_password = ''
			AND p.post_type IN ($type_placeholders) AND tt.taxonomy IN ($tax_placeholders)",
			array_merge( $types, $taxonomies )
		)
	);
	// phpcs:enable
	$index = array();
	foreach ( (array) $rows as $row ) {
		$index[ $row->taxonomy ][ $row->slug ] = (int) $row->term_taxonomy_id;
	}
	return $index;
}

/** Retire only this article destination's cache, independently of bridge cards. */
function extrachill_network_invalidate_related_articles( $post_id, $post = null ) {
	$blog_id = get_current_blog_id();
	if ( (int) ec_get_blog_id( 'main' ) === $blog_id ) {
		$types = array( 'post' );
	} elseif ( (int) ec_get_blog_id( 'wire' ) === $blog_id ) {
		$types = array_keys( extrachill_network_wire_article_types() );
	} else {
		return;
	}
	$post = $post instanceof WP_Post ? $post : get_post( $post_id );
	if ( $post && 'publish' === $post->post_status && in_array( $post->post_type, $types, true ) ) {
		update_option( 'extrachill_article_revision', wp_generate_uuid4(), true );
	}
}
// The post passed to clean_post_cache can still have the previous status.
add_action( 'wp_after_insert_post', 'extrachill_network_invalidate_related_articles', 10, 2 );
add_action( 'deleted_post', 'extrachill_network_invalidate_related_articles', 10, 2 );

/** Invalidate when a previously published article leaves the public index. */
function extrachill_network_related_article_unpublished( $new_status, $old_status, WP_Post $post ) {
	if ( 'publish' === $old_status && 'publish' !== $new_status ) {
		$previous              = clone $post;
		$previous->post_status = $old_status;
		extrachill_network_invalidate_related_articles( $post->ID, $previous );
	}
}
add_action( 'transition_post_status', 'extrachill_network_related_article_unpublished', 10, 3 );

/** Retire results when the published article's taxonomy assignments change. */
function extrachill_network_related_article_terms_changed( $post_id ) {
	$post = get_post( $post_id );
	if ( $post && 'publish' === $post->post_status ) {
		extrachill_network_invalidate_related_articles( $post_id, $post );
	}
}
add_action( 'set_object_terms', 'extrachill_network_related_article_terms_changed' );
add_action( 'deleted_term_relationships', 'extrachill_network_related_article_terms_changed' );
