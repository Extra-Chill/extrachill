<?php
/**
 * Typo-tolerant search on the events site.
 *
 * Wires the shared term matcher owned by extrachill-search
 * (extrachill_search_term_suggestions() / ability
 * extrachill/search-term-suggestions, ranking and plan in
 * ExtraChill\Search\TermMatcher) into the events calendar:
 *
 * - data_machine_events_search_corrected_query: on zero results, the calendar
 *   re-runs the full search (titles, content, terms) with the confident
 *   correction's name.
 * - data_machine_events_search_fallback_term_ids: secondary path, the
 *   correction's term when the corrected full search also found nothing.
 * - data_machine_events_search_fallback_notice / _prelude: name the close
 *   match and offer other close names, without linking the correction again.
 *
 * The events-calendar ability describes upstream corrections and retries on
 * its own when data-machine-events did not.
 *
 * Markup uses only extrachill theme classes (.notice, .notice-info).
 *
 * @package ExtraChillEvents
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Ranked term suggestions for a query on the current (events) blog.
 *
 * Calls the shared matcher directly when extrachill-search is loaded in this
 * request, else through its ability.
 *
 * @param string $query Raw query.
 * @param int    $limit Maximum suggestions.
 * @return array Ranked suggestions.
 */
function extrachill_events_term_suggestions( string $query, int $limit = 6 ): array {
	$query = trim( $query );
	if ( '' === $query ) {
		return array();
	}

	$args = array(
		'blog_id' => get_current_blog_id(),
		'limit'   => $limit,
	);

	if ( function_exists( 'extrachill_search_term_suggestions' ) ) {
		return (array) extrachill_search_term_suggestions( $query, $args );
	}

	$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( 'extrachill/search-term-suggestions' ) : null;
	if ( ! $ability ) {
		return array();
	}

	$result = $ability->execute( array_merge( $args, array( 'query' => $query ) ) );

	return is_array( $result ) ? $result : array();
}

/**
 * Entity, fallback and "Did you mean" for a query (see TermMatcher::plan()).
 *
 * @param string $query       Raw query.
 * @param int    $exact_total Results for the query as typed.
 * @return array{entity: array|null, fallback: array|null, did_you_mean: array}
 */
function extrachill_events_search_plan( string $query, int $exact_total ): array {
	$empty = array(
		'entity'       => null,
		'fallback'     => null,
		'did_you_mean' => array(),
	);

	if ( ! class_exists( '\ExtraChill\Search\TermMatcher' ) ) {
		return $empty;
	}

	$suggestions = extrachill_events_term_suggestions( $query );
	if ( empty( $suggestions ) ) {
		return $empty;
	}

	return \ExtraChill\Search\TermMatcher::plan( $suggestions, $exact_total );
}

/**
 * The plain-language notice shown when results come from a close match.
 *
 * @param string $name Corrected name.
 * @return string
 */
function extrachill_events_search_fallback_notice( string $name ): string {
	/* translators: %s: corrected artist, venue or city name. */
	return sprintf( __( 'No exact matches, showing close results for "%s".', 'extrachill-events' ), $name );
}

/**
 * The confident correction for a zero-result search, or null.
 *
 * Same rule as extrachill_search_with_correction(): TermMatcher's fallback
 * for zero results (a normalized-equal name or one confident close match),
 * never when the query is already an exact name, and never when it would
 * drop required short words.
 *
 * @param string $search Search as typed.
 * @return array|null Suggestion row.
 */
function extrachill_events_search_correction( string $search ): ?array {
	$search = trim( $search );
	if ( '' === $search ) {
		return null;
	}

	$fallback = extrachill_events_search_plan( $search, 0 )['fallback'];
	if ( null === $fallback || '' === trim( (string) ( $fallback['name'] ?? '' ) ) ) {
		return null;
	}

	if ( function_exists( 'extrachill_split_search_tokens' ) ) {
		$tokens = extrachill_split_search_tokens( $search );
		if ( ! empty( $tokens['short'] ) ) {
			return null;
		}
	}

	return $fallback;
}

/**
 * Remember which searches data-machine-events offered for correction.
 *
 * Seeing the corrected-query filter for a search proves data-machine-events
 * re-runs full searches, so the term-ID fallback can only be the secondary
 * path for it.
 *
 * @param string|null $search Search to record, or null to only read.
 * @return array<string, true> Searches seen in this request.
 */
function extrachill_events_corrected_query_searches( ?string $search = null ): array {
	static $seen = array();
	if ( null !== $search ) {
		$seen[ trim( $search ) ] = true;
	}

	return $seen;
}

/**
 * Calendar correction: re-run a zero-result search for the confident close match.
 *
 * @hook data_machine_events_search_corrected_query
 * @param string $corrected Correction chosen so far.
 * @param string $search    Search as typed.
 * @param array  $context   Calendar context.
 * @return string Corrected name, or '' for no correction.
 */
function extrachill_events_search_corrected_query( $corrected, $search, $context = array() ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Filter signature.
	$search = trim( (string) $search );
	extrachill_events_corrected_query_searches( $search );

	$corrected = trim( (string) $corrected );
	if ( '' !== $corrected ) {
		return $corrected;
	}

	$correction = extrachill_events_search_correction( $search );
	$name       = null === $correction ? '' : trim( (string) $correction['name'] );

	return $name === $search ? '' : $name;
}
add_filter( 'data_machine_events_search_corrected_query', 'extrachill_events_search_corrected_query', 10, 3 );

/**
 * Calendar term-ID fallback: the confident correction's term, secondary path.
 *
 * Runs only after data-machine-events tried the corrected full search
 * (data_machine_events_search_corrected_query) and it found nothing. Older
 * data-machine-events without that filter get no term-only retry, which
 * would hide untagged mentions of the corrected name.
 *
 * @hook data_machine_events_search_fallback_term_ids
 * @param int[]  $tt_ids  Upstream fallback term_taxonomy_ids.
 * @param string $search  Search as typed.
 * @param array  $context Calendar context.
 * @return int[]
 */
function extrachill_events_search_fallback_term_ids( $tt_ids, $search = '', $context = array() ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Filter signature.
	$search = trim( (string) $search );
	if ( '' === $search || ! isset( extrachill_events_corrected_query_searches()[ $search ] ) ) {
		return array();
	}

	$tt_ids = array_values( array_filter( array_map( 'intval', (array) $tt_ids ) ) );
	if ( ! empty( $tt_ids ) ) {
		return $tt_ids;
	}

	$correction = extrachill_events_search_correction( $search );
	if ( null === $correction || empty( $correction['term_taxonomy_id'] ) ) {
		return array();
	}

	return array( (int) $correction['term_taxonomy_id'] );
}
add_filter( 'data_machine_events_search_fallback_term_ids', 'extrachill_events_search_fallback_term_ids', PHP_INT_MAX, 3 );

/**
 * Calendar notice for fallback results: name the close match.
 *
 * @hook data_machine_events_search_fallback_notice
 * @param string $notice  Notice so far.
 * @param string $search  Search as typed.
 * @param array  $context Calendar context: total, fallback, corrected_query.
 * @return string
 */
function extrachill_events_search_notice( $notice, $search, $context = array() ): string {
	$corrected = trim( (string) ( $context['corrected_query'] ?? '' ) );
	if ( '' !== $corrected ) {
		return extrachill_events_search_fallback_notice( $corrected );
	}

	$correction = empty( $context['fallback'] ) ? null : extrachill_events_search_correction( (string) $search );

	return null === $correction ? (string) $notice : extrachill_events_search_fallback_notice( (string) $correction['name'] );
}
add_filter( 'data_machine_events_search_fallback_notice', 'extrachill_events_search_notice', 10, 3 );

/**
 * A plan for results already answered by a correction.
 *
 * The corrected name becomes the entity row (when none matched the typed
 * query) and is never offered again as a "Did you mean" link.
 *
 * @param string $search    Search as typed.
 * @param string $corrected Name whose results are shown.
 * @return array Plan.
 */
function extrachill_events_corrected_search_plan( string $search, string $corrected ): array {
	$plan = extrachill_events_search_plan( $search, 0 );
	$key  = strtolower( trim( $corrected ) );

	if ( null !== $plan['fallback'] && strtolower( trim( (string) $plan['fallback']['name'] ) ) === $key ) {
		if ( null === $plan['entity'] && ! empty( $plan['fallback']['url'] ) ) {
			$plan['entity'] = $plan['fallback'];
		}
		$plan['fallback'] = null;
	}

	$plan['did_you_mean'] = array_values(
		array_filter(
			$plan['did_you_mean'],
			static fn( array $row ): bool => strtolower( trim( (string) ( $row['name'] ?? '' ) ) ) !== $key
		)
	);

	if ( function_exists( 'extrachill_search_demote_fallback' ) ) {
		$plan = extrachill_search_demote_fallback( $plan );
	}

	return $plan;
}

/**
 * Calendar prelude: entity link and "Did you mean".
 *
 * When data-machine-events already re-ran the search with the correction
 * (context corrected_query), the notice names it and the prelude does not
 * link to it again.
 *
 * @hook data_machine_events_search_prelude
 * @param string $html    Prelude HTML so far.
 * @param string $search  Search as typed.
 * @param array  $context Calendar context: total (int), fallback (bool), corrected_query (string).
 * @return string
 */
function extrachill_events_search_prelude( $html, $search, $context = array() ): string {
	$html   = (string) $html;
	$search = trim( (string) $search );
	if ( '' === $search ) {
		return $html;
	}

	$corrected = trim( (string) ( $context['corrected_query'] ?? '' ) );
	if ( '' === $corrected && ! empty( $context['fallback'] ) ) {
		// Term-ID fallback: the results are for the correction's term.
		$correction = extrachill_events_search_correction( $search );
		$corrected  = null === $correction ? '' : (string) $correction['name'];
	}

	if ( '' !== $corrected ) {
		return $html . extrachill_events_render_search_prelude( extrachill_events_corrected_search_plan( $search, $corrected ) );
	}

	$plan = extrachill_events_search_plan( $search, (int) ( $context['total'] ?? 0 ) );
	if ( function_exists( 'extrachill_search_demote_fallback' ) ) {
		$plan = extrachill_search_demote_fallback( $plan );
	}

	return $html . extrachill_events_render_search_prelude( $plan );
}
add_filter( 'data_machine_events_search_prelude', 'extrachill_events_search_prelude', 10, 3 );

/**
 * Prelude markup for a plan.
 *
 * @param array $plan Output of TermMatcher::plan().
 * @return string
 */
function extrachill_events_render_search_prelude( array $plan ): string {
	$labels = array(
		'artist'   => __( 'Artist', 'extrachill-events' ),
		'venue'    => __( 'Venue', 'extrachill-events' ),
		'location' => __( 'City', 'extrachill-events' ),
	);
	$label  = static fn( array $row ): string => $labels[ $row['taxonomy'] ?? '' ] ?? ucfirst( (string) ( $row['taxonomy'] ?? '' ) );

	$out = '';

	if ( ! empty( $plan['entity'] ) ) {
		$out .= '<div class="notice notice-info"><p><strong>' . esc_html( $label( $plan['entity'] ) ) . ':</strong> '
			. '<a href="' . esc_url( (string) $plan['entity']['url'] ) . '">' . esc_html( (string) $plan['entity']['name'] ) . '</a></p></div>';
	}

	if ( ! empty( $plan['did_you_mean'] ) ) {
		$out .= '<div class="notice notice-info"><p><strong>' . esc_html__( 'Did you mean:', 'extrachill-events' ) . '</strong></p><ul>';
		foreach ( $plan['did_you_mean'] as $suggestion ) {
			$url  = home_url( '/all?event_search=' . rawurlencode( (string) $suggestion['name'] ) );
			$out .= '<li><a href="' . esc_url( $url ) . '">' . esc_html( (string) $suggestion['name'] ) . '</a> ('
				. esc_html( $label( $suggestion ) ) . ')</li>';
		}
		$out .= '</ul></div>';
	}

	return $out;
}

/**
 * Close-match fields for an events-calendar ability response.
 *
 * Keeps results for the typed query and attaches suggestions when they are
 * few. On zero results, $rerun executes the full calendar search with the
 * corrected name and returns its transformed response.
 *
 * When data-machine-events already answered the search with a correction
 * (raw result corrected_query or fallback), describe that instead of
 * retrying.
 *
 * @param array    $response Transformed calendar response for the search as typed.
 * @param string   $search   Search as typed.
 * @param callable $rerun    fn( string $search ): array|WP_Error.
 * @param array    $upstream Raw get-calendar-page fields: fallback (bool), corrected_query (string).
 * @return array Response with suggestions, fallback, fallback_term and notice.
 */
function extrachill_events_calendar_apply_search_fallback( array $response, string $search, callable $rerun, array $upstream = array() ): array {
	$response['suggestions']   = array();
	$response['fallback']      = false;
	$response['fallback_term'] = null;
	$response['notice']        = '';

	$search = trim( $search );
	if ( '' === $search || ! function_exists( 'extrachill_search_with_correction' ) ) {
		return $response;
	}

	$corrected  = trim( (string) ( $upstream['corrected_query'] ?? '' ) );
	$correction = null;
	if ( '' === $corrected && ! empty( $upstream['fallback'] ) ) {
		$correction = extrachill_events_search_correction( $search );
		$corrected  = null === $correction ? '' : (string) $correction['name'];
	}
	if ( '' !== $corrected ) {
		$correction = $correction ?? extrachill_events_search_correction( $search );
		$plan       = extrachill_events_corrected_search_plan( $search, $corrected );

		$response['fallback']      = true;
		$response['fallback_term'] = null !== $correction && strtolower( (string) $correction['name'] ) === strtolower( $corrected ) ? $correction : null;
		$response['notice']        = extrachill_events_search_fallback_notice( $corrected );
		$response['suggestions']   = $plan['did_you_mean'];

		return $response;
	}

	$payload = extrachill_search_with_correction(
		$search,
		static function ( string $name ) use ( $search, $response, $rerun ): array {
			$data  = $name === $search ? $response : $rerun( $name );
			$total = is_array( $data ) ? (int) ( $data['total'] ?? 0 ) : 0;

			return array(
				// Carry pagination and date groups through together, even for an empty page.
				'results' => $total > 0 ? array( $data ) : array(),
				'total'   => $total,
			);
		},
		'extrachill_events_term_suggestions'
	);

	if ( null !== $payload['corrected_to'] ) {
		$response                  = $payload['results'][0];
		$response['fallback']      = true;
		$response['fallback_term'] = $payload['correction'];
		$response['notice']        = extrachill_events_search_fallback_notice( $payload['corrected_to'] );
	}
	$response['suggestions'] = $payload['did_you_mean'];

	return $response;
}
