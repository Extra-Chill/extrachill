<?php
/**
 * Zero-result query correction ("Showing results for X").
 *
 * When a search finds nothing and the term matcher has a name that is the
 * query after normalization ("hedhi" for "Hed Hi") or one confident close
 * match ("headhi" for "Hed Hi Studio"), the search runs again with that name.
 * The payload names both queries (corrected_from / corrected_to) so result
 * pages and ability callers can say what happened, and the performed action
 * fires once with the query as typed plus the correction context.
 *
 * @package ExtraChill\Search
 */

use ExtraChill\Search\TermMatcher;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/TermMatcher.php';

/** Query var that turns the correction off ("Search instead for ..."). */
const EXTRACHILL_SEARCH_EXACT_QUERY_VAR = 'exact_search';

/**
 * Whether the current request asked for the query as typed, without correction.
 *
 * @return bool
 */
function extrachill_search_exact_requested() {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public read-only search.
	return ! empty( $_GET[ EXTRACHILL_SEARCH_EXACT_QUERY_VAR ] );
}

/**
 * Run a search, correcting the query once when it finds nothing.
 *
 * Pure orchestration: retrieval and suggestions are injected so the rules can
 * be tested without a multisite network.
 *
 * @param string   $search_term Query as typed.
 * @param callable $search      fn( string $term ): array{results: array, total: int}.
 * @param callable $suggest     fn( string $term ): array Ranked term suggestions.
 * @param bool     $correct     Whether a zero-result query may be corrected.
 * @return array{results: array, total: int, original_total: int, corrected_from: string|null, corrected_to: string|null, correction: array|null, entity: array|null, fallback: array|null, did_you_mean: array}
 */
function extrachill_search_with_correction( $search_term, callable $search, callable $suggest, $correct = true ) {
	$search_term = (string) $search_term;
	$data        = (array) $search( $search_term );
	$results     = isset( $data['results'] ) ? (array) $data['results'] : array();
	$total       = isset( $data['total'] ) ? (int) $data['total'] : count( $results );

	$payload = array(
		'results'        => $results,
		'total'          => $total,
		'original_total' => $total,
		'corrected_from' => null,
		'corrected_to'   => null,
		'correction'     => null,
		'entity'         => null,
		'fallback'       => null,
		'did_you_mean'   => array(),
	);

	$suggestions = (array) $suggest( $search_term );
	if ( empty( $suggestions ) ) {
		return $payload;
	}

	$assist = TermMatcher::plan( $suggestions, $total );

	// A corrected retry must not replace required short words in the query,
	// and "Search instead for" asks for the query as typed.
	$tokens = function_exists( 'extrachill_split_search_tokens' ) ? extrachill_split_search_tokens( $search_term ) : array( 'short' => array() );
	if ( null !== $assist['fallback'] && ( ! $correct || ! empty( $tokens['short'] ) ) ) {
		$assist = extrachill_search_demote_fallback( $assist );
	}

	if ( null !== $assist['fallback'] ) {
		$name  = (string) $assist['fallback']['name'];
		$retry = (array) $search( $name );
		$found = isset( $retry['results'] ) ? (array) $retry['results'] : array();
		$count = isset( $retry['total'] ) ? (int) $retry['total'] : count( $found );

		if ( $count > 0 && ! empty( $found ) ) {
			$payload['results']        = $found;
			$payload['total']          = $count;
			$payload['corrected_from'] = $search_term;
			$payload['corrected_to']   = $name;
			$payload['correction']     = $assist['fallback'];
		} else {
			// Nothing under the corrected name either: offer it as a suggestion.
			$assist = extrachill_search_demote_fallback( $assist );
		}
	}

	$payload['entity']       = $assist['entity'];
	$payload['fallback']     = $assist['fallback'];
	$payload['did_you_mean'] = $assist['did_you_mean'];

	return $payload;
}

/**
 * Move a plan's fallback to the front of its "Did you mean" list.
 *
 * @param array $assist Output of TermMatcher::plan().
 * @return array
 */
function extrachill_search_demote_fallback( array $assist ) {
	if ( null === $assist['fallback'] ) {
		return $assist;
	}

	if ( ! TermMatcher::is_exact( $assist['fallback'] ) || null === $assist['entity'] ) {
		array_unshift( $assist['did_you_mean'], $assist['fallback'] );
		$assist['did_you_mean'] = array_slice( $assist['did_you_mean'], 0, TermMatcher::DID_YOU_MEAN_LIMIT );
	}
	$assist['fallback'] = null;

	return $assist;
}

/**
 * Network search with zero-result correction.
 *
 * Accepts extrachill_network_search() arguments plus `correct` (bool,
 * default true). Always returns the paginated shape with corrected_from /
 * corrected_to. Fires extrachill_search_performed once, for the query as
 * typed, with a fourth context argument describing any correction.
 *
 * @param string $search_term Query as typed.
 * @param array  $site_urls   Optional site URL/domain list.
 * @param array  $args        Search arguments.
 * @return array
 */
function extrachill_network_search_corrected( $search_term, $site_urls = array(), $args = array() ) {
	$correct     = ! isset( $args['correct'] ) || (bool) $args['correct'];
	$fire_action = ! isset( $args['fire_action'] ) || (bool) $args['fire_action'];
	unset( $args['correct'] );

	$search_args = array_merge(
		$args,
		array(
			'return_count' => true,
			'fire_action'  => false,
		)
	);

	$search = static function ( $term ) use ( $site_urls, $search_args ) {
		$data = extrachill_network_search( $term, $site_urls, $search_args );

		return array(
			'results' => isset( $data['results'] ) ? (array) $data['results'] : array(),
			'total'   => isset( $data['total'] ) ? (int) $data['total'] : 0,
		);
	};

	$suggest = static function ( $term ) {
		if ( ! function_exists( 'extrachill_search_term_suggestions' ) ) {
			return array();
		}

		return extrachill_search_term_suggestions( (string) $term, array( 'limit' => 6 ) );
	};

	$payload = extrachill_search_with_correction( (string) $search_term, $search, $suggest, $correct );

	if ( $fire_action ) {
		/** This action is documented in inc/core/search-algorithm.php */
		do_action(
			'extrachill_search_performed',
			(string) $search_term,
			(int) $payload['original_total'],
			extrachill_search_source_url(),
			array(
				'corrected'      => null !== $payload['corrected_to'],
				'corrected_to'   => $payload['corrected_to'],
				'corrected_from' => $payload['corrected_from'],
				'total'          => (int) $payload['total'],
			)
		);
	}

	return $payload;
}

/**
 * Analytics `search` event data: the query as typed plus any correction.
 *
 * @param string $search_term   Query as typed.
 * @param int    $total_results Results for the query as typed.
 * @param array  $context       Correction context from extrachill_network_search_corrected().
 * @return array
 */
function extrachill_search_analytics_event_data( $search_term, $total_results, $context = array() ) {
	$data = array(
		'search_term'  => (string) $search_term,
		'result_count' => (int) $total_results,
	);

	if ( ! empty( $context['corrected'] ) ) {
		$data['corrected']              = true;
		$data['corrected_to']           = (string) ( $context['corrected_to'] ?? '' );
		$data['corrected_result_count'] = (int) ( $context['total'] ?? 0 );
	}

	return $data;
}
