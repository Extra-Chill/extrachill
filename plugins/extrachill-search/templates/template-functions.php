<?php
/**
 * Template Functions for ExtraChill Search Plugin
 *
 * @package ExtraChill\Search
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
				'limit'        => $posts_per_page,
				'offset'       => $offset,
				'sort'         => $sort,
				'return_count' => true,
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
					'limit'        => $posts_per_page,
					'offset'       => $offset,
					'sort'         => $sort,
					'return_count' => true,
					'fire_action'  => false,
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

function extrachill_create_search_query_object( $total_results, $posts_per_page ) {
	$current_page = max( 1, get_query_var( 'paged' ) );

	$query                               = new WP_Query();
	$query->found_posts                  = $total_results;
	$query->max_num_pages                = (int) ceil( $total_results / $posts_per_page );
	$query->query_vars['posts_per_page'] = $posts_per_page;
	$query->query_vars['paged']          = $current_page;

	return $query;
}
