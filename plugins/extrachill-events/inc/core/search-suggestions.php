<?php
/**
 * Typo-tolerant search on the events site.
 *
 * Wires the shared term matcher owned by extrachill-search
 * (extrachill_search_term_suggestions() / ability
 * extrachill/search-term-suggestions, ranking and plan in
 * ExtraChill\Search\TermMatcher) into the events calendar:
 *
 * - data_machine_events_search_fallback_term_ids: on zero results, the
 *   calendar retries with the confident close match's term.
 * - data_machine_events_search_prelude: renders the exact-name entity link,
 *   the close-results notice and "Did you mean" above calendar results.
 *
 * Both filters come from data-machine-events (Extra-Chill/data-machine#4190).
 * Until that ships the callbacks are registered but never called. When
 * extrachill-search is not active every helper returns nothing.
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
 * Calendar fallback: the confident close match's term on zero results.
 *
 * @hook data_machine_events_search_fallback_term_ids
 * @param array  $tt_ids  term_taxonomy_ids chosen so far.
 * @param string $search  Search as typed.
 * @param array  $context Calendar context.
 * @return int[]
 */
function extrachill_events_search_fallback_term_ids( $tt_ids, $search, $context = array() ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Filter signature.
	$tt_ids = array_values( array_filter( array_map( 'intval', (array) $tt_ids ) ) );
	if ( ! empty( $tt_ids ) || '' === trim( (string) $search ) ) {
		return $tt_ids;
	}

	$plan = extrachill_events_search_plan( (string) $search, 0 );
	if ( null === $plan['fallback'] || empty( $plan['fallback']['term_taxonomy_id'] ) ) {
		return $tt_ids;
	}

	return array( (int) $plan['fallback']['term_taxonomy_id'] );
}
add_filter( 'data_machine_events_search_fallback_term_ids', 'extrachill_events_search_fallback_term_ids', 10, 3 );

/**
 * Calendar prelude: entity link, close-results notice and "Did you mean".
 *
 * @hook data_machine_events_search_prelude
 * @param string $html    Prelude HTML so far.
 * @param string $search  Search as typed.
 * @param array  $context Calendar context: total (int), fallback (bool).
 * @return string
 */
function extrachill_events_search_prelude( $html, $search, $context = array() ): string {
	$html   = (string) $html;
	$search = trim( (string) $search );
	if ( '' === $search ) {
		return $html;
	}

	$total    = (int) ( $context['total'] ?? 0 );
	$fallback = ! empty( $context['fallback'] );
	$plan     = extrachill_events_search_plan( $search, $fallback ? 0 : $total );

	// The calendar states the fallback itself (data_machine_events_search_fallback_notice
	// below); the prelude links the matched name as the entity row instead.
	// When the calendar could not use the close match (other filters left
	// nothing), offer it as a suggestion instead.
	if ( null !== $plan['fallback'] ) {
		if ( $fallback && null === $plan['entity'] ) {
			$plan['entity'] = $plan['fallback'];
		} elseif ( ! $fallback ) {
			array_unshift( $plan['did_you_mean'], $plan['fallback'] );
			$plan['did_you_mean'] = array_slice( $plan['did_you_mean'], 0, \ExtraChill\Search\TermMatcher::DID_YOU_MEAN_LIMIT );
		}
	}
	$plan['fallback'] = null;

	return $html . extrachill_events_render_search_prelude( $plan );
}
add_filter( 'data_machine_events_search_prelude', 'extrachill_events_search_prelude', 10, 3 );

/**
 * Calendar fallback notice: name the close match the results came from.
 *
 * @hook data_machine_events_search_fallback_notice
 * @param string $notice  Notice text so far.
 * @param string $search  Search as typed.
 * @param array  $context Calendar context.
 * @return string
 */
function extrachill_events_search_fallback_notice_text( $notice, $search, $context = array() ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Filter signature.
	$plan = extrachill_events_search_plan( trim( (string) $search ), 0 );
	if ( null === $plan['fallback'] ) {
		return (string) $notice;
	}

	return extrachill_events_search_fallback_notice( (string) $plan['fallback']['name'] );
}
add_filter( 'data_machine_events_search_fallback_notice', 'extrachill_events_search_fallback_notice_text', 10, 3 );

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

	if ( ! empty( $plan['fallback'] ) ) {
		$out .= '<div class="notice notice-info" role="status"><p>'
			. esc_html( extrachill_events_search_fallback_notice( (string) $plan['fallback']['name'] ) )
			. ' <a href="' . esc_url( (string) $plan['fallback']['url'] ) . '">'
			/* translators: %s: corrected name. */
			. esc_html( sprintf( __( 'Go to %s', 'extrachill-events' ), (string) $plan['fallback']['name'] ) )
			. '</a></p></div>';
	}

	if ( ! empty( $plan['entity'] ) ) {
		$out .= '<div class="notice notice-info"><p><strong>' . esc_html( $label( $plan['entity'] ) ) . ':</strong> '
			. '<a href="' . esc_url( (string) $plan['entity']['url'] ) . '">' . esc_html( (string) $plan['entity']['name'] ) . '</a></p></div>';
	}

	if ( ! empty( $plan['did_you_mean'] ) ) {
		$out .= '<div class="notice notice-info"><p><strong>' . esc_html__( 'Did you mean:', 'extrachill-events' ) . '</strong></p><ul>';
		foreach ( $plan['did_you_mean'] as $suggestion ) {
			$out .= '<li><a href="' . esc_url( (string) $suggestion['url'] ) . '">' . esc_html( (string) $suggestion['name'] ) . '</a> ('
				. esc_html( $label( $suggestion ) ) . ') '
				. '&middot; <a href="' . esc_url( add_query_arg( 'event_search', rawurlencode( (string) $suggestion['name'] ), home_url( '/all' ) ) ) . '">'
				. esc_html__( 'search this name', 'extrachill-events' )
				. '</a></li>';
		}
		$out .= '</ul></div>';
	}

	return $out;
}

/**
 * Close-match fields for an events-calendar ability response.
 *
 * Runs only when the search found nothing. $rerun executes the calendar
 * again with a corrected search and returns its transformed response.
 *
 * @param array    $response Transformed calendar response for the search as typed.
 * @param string   $search   Search as typed.
 * @param callable $rerun    fn( string $search ): array|WP_Error.
 * @return array Response with suggestions, fallback, fallback_term and notice.
 */
function extrachill_events_calendar_apply_search_fallback( array $response, string $search, callable $rerun ): array {
	$response['suggestions']   = array();
	$response['fallback']      = false;
	$response['fallback_term'] = null;
	$response['notice']        = '';

	$search = trim( $search );
	if ( '' === $search || (int) ( $response['total'] ?? 0 ) > 0 ) {
		return $response;
	}

	$plan                    = extrachill_events_search_plan( $search, 0 );
	$response['suggestions'] = $plan['did_you_mean'];
	if ( null === $plan['fallback'] ) {
		return $response;
	}

	$retry = $rerun( (string) $plan['fallback']['name'] );
	if ( ! is_array( $retry ) || (int) ( $retry['total'] ?? 0 ) < 1 ) {
		// Still offer the close match by name.
		array_unshift( $response['suggestions'], $plan['fallback'] );
		return $response;
	}

	return array_merge(
		$retry,
		array(
			'suggestions'   => $plan['did_you_mean'],
			'fallback'      => true,
			'fallback_term' => $plan['fallback'],
			'notice'        => extrachill_events_search_fallback_notice( (string) $plan['fallback']['name'] ),
		)
	);
}

/**
 * Close-match fields for a response data-machine-events already answered
 * with its zero-result fallback (data_machine_events_search_fallback_term_ids).
 *
 * @param array  $response Transformed calendar response (fallback results).
 * @param string $search   Search as typed.
 * @return array Response with suggestions, fallback, fallback_term and notice.
 */
function extrachill_events_calendar_describe_search_fallback( array $response, string $search ): array {
	$plan = extrachill_events_search_plan( trim( $search ), 0 );

	return array_merge(
		$response,
		array(
			'suggestions'   => $plan['did_you_mean'],
			'fallback'      => true,
			'fallback_term' => $plan['fallback'],
			'notice'        => null === $plan['fallback']
				? __( 'No exact matches, showing close results.', 'extrachill-events' )
				: extrachill_events_search_fallback_notice( (string) $plan['fallback']['name'] ),
		)
	);
}
