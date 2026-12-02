<?php
/**
 * Template Functions for ExtraChill Search Plugin
 *
 * @package ExtraChill\Search
 */

/**
 * Fetch one page of frontend result cards and the associated search suggestions.
 *
 * @return array Search results, total and suggestions.
 */
function extrachill_get_search_results() {
	$search_term    = get_search_query( false );
	$search_results = array();
	$total_results  = 0;
	$current_page   = max( 1, get_query_var( 'paged' ) );
	$posts_per_page = get_option( 'posts_per_page', 10 );
	$offset         = ( $current_page - 1 ) * $posts_per_page;
	$assist         = array();
	$tokens         = extrachill_split_search_tokens( $search_term );
	$too_short      = '' !== trim( $search_term ) && empty( $tokens['indexed'] ) && empty( $tokens['short'] );

	if ( '' !== trim( $search_term ) && ! $too_short && function_exists( 'extrachill_network_search' ) ) {
		$site_urls = function_exists( 'extrachill_search_scope_site_urls' )
			? extrachill_search_scope_site_urls()
			: array();

		$sort = function_exists( 'extrachill_resolve_search_sort' )
			? extrachill_resolve_search_sort()
			: 'relevance';

		$search_data = extrachill_network_search(
			$search_term,
			$site_urls,
			array(
				'limit'         => $posts_per_page,
				'offset'        => $offset,
				'sort'          => $sort,
				'return_count'  => true,
				'group_threads' => true,
			)
		);

		if ( ! empty( $search_data ) ) {
			$search_results = isset( $search_data['results'] ) ? $search_data['results'] : array();
			$total_results  = isset( $search_data['total'] ) ? $search_data['total'] : 0;
		}

		$suggestions = extrachill_search_get_term_suggestions_for_query( $search_term );
		$assist      = \ExtraChill\Search\TermMatcher::plan( $suggestions, (int) $total_results );

		// A close-match retry must not replace required short words in the query.
		if ( ! empty( $tokens['short'] ) && null !== $assist['fallback'] ) {
			array_unshift( $assist['did_you_mean'], $assist['fallback'] );
			$assist['did_you_mean'] = array_slice( $assist['did_you_mean'], 0, \ExtraChill\Search\TermMatcher::DID_YOU_MEAN_LIMIT );
			$assist['fallback']     = null;
		}

		if ( null !== $assist['fallback'] ) {
			$fallback_data = extrachill_network_search(
				$assist['fallback']['name'],
				$site_urls,
				array(
					'limit'         => $posts_per_page,
					'offset'        => $offset,
					'sort'          => $sort,
					'return_count'  => true,
					'group_threads' => true,
					'fire_action'   => false,
				)
			);

			if ( ! empty( $fallback_data['results'] ) ) {
				$search_results = $fallback_data['results'];
				$total_results  = isset( $fallback_data['total'] ) ? (int) $fallback_data['total'] : ( is_array( $search_results ) ? count( $search_results ) : 0 );
			} else {
				// Nothing under the close match either: offer it as a suggestion.
				array_unshift( $assist['did_you_mean'], $assist['fallback'] );
				$assist['did_you_mean'] = array_slice( $assist['did_you_mean'], 0, \ExtraChill\Search\TermMatcher::DID_YOU_MEAN_LIMIT );
				$assist['fallback']     = null;
			}
		}
	}

	return array(
		'results'      => $search_results,
		'total'        => $total_results,
		'too_short'    => $too_short,
		'entity'       => $assist['entity'] ?? null,
		'fallback'     => $assist['fallback'] ?? null,
		'did_you_mean' => $assist['did_you_mean'] ?? array(),
	);
}

/**
 * Create a matched excerpt from stored content without rendering blocks or shortcodes.
 *
 * @param string $content Stored post content.
 * @param string $term    Effective search query (including a close-match retry).
 * @return string Escaped text with optional mark elements.
 */
function extrachill_search_snippet( $content, $term ) {
	$content = strip_shortcodes( $content );
	// The originating site's shortcode handlers may not be loaded on network search.
	$content = (string) preg_replace( '/\[\/?[\w-]+(?:\s[^\]]*)?\/?\]/u', '', $content );
	$content = (string) preg_replace( '~</(?:p|div|li|h[1-6]|blockquote|tr)>|<br\b[^>]*>~i', '$0 ', $content );
	$text    = html_entity_decode( wp_strip_all_tags( $content ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	$text    = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	$words   = preg_split( '/[^\p{L}\p{N}_]+/u', $term, -1, PREG_SPLIT_NO_EMPTY );
	$pattern = $words ? '/(?<![\p{L}\p{N}_])(' . implode( '|', array_map( 'preg_quote', array_unique( $words ) ) ) . ')(?![\p{L}\p{N}_])/iu' : '';

	$length = mb_strlen( $text, 'UTF-8' );
	$limit  = 160;
	$start  = 0;
	if ( $length > $limit && $pattern && preg_match( $pattern, $text, $match, PREG_OFFSET_CAPTURE ) ) {
		$position = mb_strlen( substr( $text, 0, $match[0][1] ), 'UTF-8' );
		$width    = mb_strlen( $match[0][0], 'UTF-8' );
		$start    = max( 0, min( $position, $position - (int) ( ( $limit - $width ) / 2 ), $length - $limit ) );
	}

	// Split before cropping so cutting a word doesn't create a false highlight.
	$parts = $pattern ? preg_split( $pattern, $text, -1, PREG_SPLIT_DELIM_CAPTURE ) : array( $text );
	$html  = $start > 0 ? '…' : '';
	$end   = $start + $limit;
	$pos   = 0;
	foreach ( is_array( $parts ) ? $parts : array( $text ) as $index => $part ) {
		$next = $pos + mb_strlen( $part, 'UTF-8' );
		if ( $next > $start && $pos < $end ) {
			$fragment = esc_html( mb_substr( $part, max( 0, $start - $pos ), min( $next, $end ) - max( $pos, $start ), 'UTF-8' ) );
			$html    .= $index % 2 ? '<mark>' . $fragment . '</mark>' : $fragment;
		}
		$pos = $next;
		if ( $pos >= $end ) {
			break;
		}
	}

	return $html . ( $end < $length ? '…' : '' );
}

/**
 * Term suggestions for a network search query, when the matcher is loaded.
 *
 * @param string $search_term Search query.
 * @return array Ranked suggestions.
 */
function extrachill_search_get_term_suggestions_for_query( $search_term ) {
	if ( '' === trim( (string) $search_term ) || ! function_exists( 'extrachill_search_term_suggestions' ) ) {
		return array();
	}

	return extrachill_search_term_suggestions( (string) $search_term, array( 'limit' => 6 ) );
}

/**
 * Network search URL for a corrected name, keeping the current scope.
 *
 * @param string $name Search text.
 * @return string
 */
function extrachill_search_rerun_url( $name ) {
	$args = array( 's' => rawurlencode( (string) $name ) );
	if ( function_exists( 'extrachill_search_scope_query_var' ) ) {
		$scope_var = extrachill_search_scope_query_var();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public read-only search.
		if ( isset( $_GET[ $scope_var ] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public read-only search.
			$args[ $scope_var ] = sanitize_key( wp_unslash( $_GET[ $scope_var ] ) );
		}
	}

	return add_query_arg( $args, home_url( '/' ) );
}

/**
 * Render the suggestion notices above search results.
 *
 * @param array  $search_data Output of extrachill_get_search_results().
 * @param string $search_term Search query as typed.
 * @return void
 */
function extrachill_search_render_suggestions( array $search_data, $search_term ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Read by the included template.
	$entity       = $search_data['entity'] ?? null;
	$fallback     = $search_data['fallback'] ?? null;
	$did_you_mean = $search_data['did_you_mean'] ?? array();

	if ( null === $entity && null === $fallback && empty( $did_you_mean ) ) {
		return;
	}

	include __DIR__ . '/search-suggestions.php';
}

/**
 * Build a pagination query object from grouped result counts.
 *
 * @param int $total_results  Number of result cards.
 * @param int $posts_per_page Cards per page.
 * @return WP_Query Pagination data.
 */
function extrachill_create_search_query_object( $total_results, $posts_per_page ) {
	$current_page = max( 1, get_query_var( 'paged' ) );

	$query                               = new WP_Query();
	$query->found_posts                  = $total_results;
	$query->max_num_pages                = (int) ceil( $total_results / $posts_per_page );
	$query->query_vars['posts_per_page'] = $posts_per_page;
	$query->query_vars['paged']          = $current_page;

	return $query;
}
