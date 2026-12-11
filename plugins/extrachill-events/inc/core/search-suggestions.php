<?php
/**
 * Typo-tolerant search on the events site.
 *
 * Wires the shared term matcher owned by extrachill-search
 * (extrachill_search_term_suggestions() / ability
 * extrachill/search-term-suggestions, ranking and plan in
 * ExtraChill\Search\TermMatcher) into the events calendar:
 *
 * The browser calendar's term-ID fallback cannot rerun a text search. Disable
 * it when the shared matcher is loaded and offer a corrected full-search link
 * in the prelude instead. The events-calendar ability can rerun automatically.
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
 * Disable upstream term-only retries when shared correction is available.
 *
 * @param int[] $tt_ids Upstream fallback term_taxonomy_ids.
 * @return int[]
 */
function extrachill_events_disable_term_only_fallback( array $tt_ids ): array {
	return function_exists( 'extrachill_search_with_correction' ) ? array() : $tt_ids;
}
add_filter( 'data_machine_events_search_fallback_term_ids', 'extrachill_events_disable_term_only_fallback', PHP_INT_MAX );

/**
 * Calendar prelude: entity link and "Did you mean".
 *
 * @hook data_machine_events_search_prelude
 * @param string $html    Prelude HTML so far.
 * @param string $search  Search as typed.
 * @param array  $context Calendar context, including total (int).
 * @return string
 */
function extrachill_events_search_prelude( $html, $search, $context = array() ): string {
	$html   = (string) $html;
	$search = trim( (string) $search );
	if ( '' === $search ) {
		return $html;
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
	if ( '' === $search || ! function_exists( 'extrachill_search_with_correction' ) ) {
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
