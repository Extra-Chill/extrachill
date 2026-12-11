<?php
/**
 * Events typo-tolerant search wiring tests (extrachill#2101).
 *
 * Drives the callbacks for the data-machine-events search filters and the
 * events-calendar ability fallback with the real shared matcher
 * (ExtraChill\Search\TermMatcher) over production-shaped term rows.
 *
 * @package ExtraChillEvents\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Stubs/wp-stubs.php';

$extrachill_search_root = dirname( __DIR__, 4 ) . '/extrachill-search';
require_once $extrachill_search_root . '/inc/core/search-correction.php';

if ( ! function_exists( 'extrachill_search_term_suggestions' ) ) {
	/**
	 * Test double for the shared matcher's DB lookup: ranks fixture rows
	 * with the real TermMatcher.
	 *
	 * @param string $query Query.
	 * @param array  $args  Args.
	 * @return array
	 */
	function extrachill_search_term_suggestions( $query, $args = array() ) {
		$rows = require dirname( __DIR__, 4 ) . '/extrachill-search/tests/fixtures/term-suggestion-rows.php';

		return \ExtraChill\Search\TermMatcher::score( (string) $query, $rows, (int) ( $args['limit'] ?? 5 ) );
	}
}

require_once dirname( __DIR__, 3 ) . '/inc/core/search-suggestions.php';

/**
 * Verifies the events calendar uses the shared matcher for fallback and suggestions.
 */
final class SearchSuggestionsTest extends TestCase {

	public function test_corrected_query_is_the_confident_close_match(): void {
		$this->assertSame( 'Kikagaku Moyo', extrachill_events_search_corrected_query( '', 'kikagaku moya', array() ) );
		$this->assertSame( 'Khruangbin', extrachill_events_search_corrected_query( '', 'kruangbin', array() ) );
	}

	public function test_corrected_query_is_empty_for_exact_names_and_nonsense(): void {
		foreach ( array( 'Lotus', 'Kikagaku Moyo', 'kikagaku moyo', 'zzzzqqq', '' ) as $search ) {
			$this->assertSame( '', extrachill_events_search_corrected_query( '', $search, array() ), $search );
		}
	}

	public function test_corrected_query_keeps_an_earlier_correction(): void {
		$this->assertSame( 'Someone Else', extrachill_events_search_corrected_query( 'Someone Else', 'kikagaku moya', array() ) );
	}

	public function test_term_id_fallback_is_secondary_to_corrected_full_search(): void {
		// Not offered for a search the corrected-query filter never saw (older data-machine-events).
		$this->assertSame( array(), extrachill_events_search_fallback_term_ids( array( 90009 ), 'pour hoose never corrected' ) );

		extrachill_events_search_corrected_query( '', 'Pour Hose', array() );
		$tt_ids = extrachill_events_search_fallback_term_ids( array(), 'Pour Hose', array() );
		$this->assertCount( 1, $tt_ids );
		$this->assertSame( (int) extrachill_events_search_correction( 'Pour Hose' )['term_taxonomy_id'], $tt_ids[0] );

		extrachill_events_search_corrected_query( '', 'Lotus', array() );
		$this->assertSame( array(), extrachill_events_search_fallback_term_ids( array(), 'Lotus', array() ) );
	}

	public function test_notice_names_the_corrected_query(): void {
		$this->assertSame(
			'No exact matches, showing close results for "Kikagaku Moyo".',
			extrachill_events_search_notice( 'No exact matches, showing close results.', 'kikagaku moya', array( 'fallback' => true, 'corrected_query' => 'Kikagaku Moyo' ) )
		);
		$this->assertSame(
			'No exact matches, showing close results for "Kikagaku Moyo".',
			extrachill_events_search_notice( 'No exact matches, showing close results.', 'kikagaku moya', array( 'fallback' => true, 'corrected_query' => '' ) )
		);
		$this->assertSame( 'Default.', extrachill_events_search_notice( 'Default.', 'zzzzqqq', array( 'fallback' => true ) ) );
	}

	public function test_prelude_drops_search_link_when_corrected_query_is_set(): void {
		$html = extrachill_events_search_prelude(
			'',
			'kikagaku moya',
			array( 'total' => 4, 'fallback' => true, 'corrected_query' => 'Kikagaku Moyo' )
		);

		$this->assertStringNotContainsString( 'event_search=Kikagaku', $html );
		$this->assertStringNotContainsString( 'Did you mean', $html );
		$this->assertStringNotContainsString( 'No exact matches', $html );
	}

	public function test_calendar_ability_describes_upstream_correction_without_retrying(): void {
		$response = extrachill_events_calendar_apply_search_fallback(
			array( 'dates' => array( array( 'date' => '2027-01-02' ) ), 'total' => 4 ),
			'kikagaku moya',
			static function () {
				throw new RuntimeException( 'must not retry' );
			},
			array( 'fallback' => true, 'corrected_query' => 'Kikagaku Moyo' )
		);

		$this->assertTrue( $response['fallback'] );
		$this->assertSame( 4, $response['total'] );
		$this->assertSame( 'Kikagaku Moyo', $response['fallback_term']['name'] );
		$this->assertSame( 'No exact matches, showing close results for "Kikagaku Moyo".', $response['notice'] );
		$this->assertNotContains( 'Kikagaku Moyo', array_column( $response['suggestions'], 'name' ) );
	}

	public function test_prelude_offers_full_corrected_search_alongside_sparse_results(): void {
		foreach ( array( 0, 1, 2 ) as $total ) {
			$html = extrachill_events_search_prelude( '', 'kikagaku moya', array( 'total' => $total ) );

			$this->assertStringContainsString( 'Did you mean:', $html );
			$this->assertStringContainsString( 'href="https://events.example/all?event_search=Kikagaku%20Moyo">Kikagaku Moyo</a>', $html );
			$this->assertStringNotContainsString( 'No exact matches', $html );
		}

		$this->assertSame( '', extrachill_events_search_prelude( '', 'kikagaku moya', array( 'total' => 3 ) ) );
	}

	public function test_prelude_does_not_claim_fallback_the_calendar_did_not_use(): void {
		$html = extrachill_events_search_prelude( '', 'Emancipater', array( 'total' => 0, 'fallback' => false ) );

		$this->assertStringNotContainsString( 'No exact matches', $html );
		$this->assertStringContainsString( 'Did you mean:', $html );
		$this->assertStringContainsString( '>Emancipator</a>', $html );
	}

	public function test_prelude_shows_exact_artist_lotus_first(): void {
		$html = extrachill_events_search_prelude( '', 'Lotus', array( 'total' => 28, 'fallback' => false ) );

		$this->assertStringContainsString( '<strong>Artist:</strong> <a href="https://events.example/artist/lotus">Lotus</a>', $html );
		$this->assertStringNotContainsString( 'Did you mean', $html );
	}

	public function test_prelude_is_empty_for_nonsense(): void {
		$this->assertSame( '', extrachill_events_search_prelude( '', 'zzzzqqq', array( 'total' => 0, 'fallback' => false ) ) );
	}

	public function test_prelude_markup_uses_theme_classes_only(): void {
		$html = extrachill_events_search_prelude( '', 'Pour Hose', array( 'total' => 0, 'fallback' => false ) )
			. extrachill_events_search_prelude( '', 'Lotus', array( 'total' => 5, 'fallback' => false ) );

		preg_match_all( '/class="([^"]*)"/', $html, $matches );
		$classes = array_unique( preg_split( '/\s+/', implode( ' ', $matches[1] ) ) );
		$this->assertNotEmpty( $classes );
		$this->assertSame( array(), array_values( array_diff( $classes, array( 'notice', 'notice-info' ) ) ) );
	}

	public function test_calendar_ability_retries_with_close_match(): void {
		$searched = array();
		$response = extrachill_events_calendar_apply_search_fallback(
			array( 'dates' => array(), 'total' => 0, 'page' => 1, 'has_more' => false ),
			'Pour Hose',
			static function ( string $corrected ) use ( &$searched ) {
				$searched[] = $corrected;
				return array( 'dates' => array( array( 'date' => '2027-01-02' ) ), 'total' => 3, 'page' => 1, 'has_more' => false );
			}
		);

		$this->assertSame( array( 'Charleston Pour House' ), $searched );
		$this->assertTrue( $response['fallback'] );
		$this->assertSame( 3, $response['total'] );
		$this->assertSame( 1536, $response['fallback_term']['term_id'] );
		$this->assertSame( 'No exact matches, showing close results for "Charleston Pour House".', $response['notice'] );
	}

	public function test_calendar_ability_leaves_real_results_alone(): void {
		$response = extrachill_events_calendar_apply_search_fallback(
			array( 'dates' => array(), 'total' => 4, 'page' => 1, 'has_more' => false ),
			'Lotus',
			static function () {
				throw new RuntimeException( 'must not retry' );
			}
		);

		$this->assertFalse( $response['fallback'] );
		$this->assertSame( array(), $response['suggestions'] );
	}

	public function test_calendar_retries_full_search_for_both_reported_artist_typos(): void {
		foreach ( array( 'kruangbin' => 'Khruangbin', 'kikagaku moya' => 'Kikagaku Moyo' ) as $typo => $name ) {
			// Fixture: four matches including untagged mentions, not just tagged events.
			$events = array(
				array( 'id' => 1, 'title' => $name . ' live' ),
				array( 'id' => 2, 'description' => 'Featuring ' . $name ),
				array( 'id' => 3, 'description' => 'Opening for ' . $name ),
				array( 'id' => 4, 'description' => 'With ' . $name, 'artist' => 'Kikagaku Moyo' === $name ? $name : null ),
			);
			$searched = array();
			$response = extrachill_events_calendar_apply_search_fallback(
				array( 'dates' => array(), 'total' => 0 ),
				$typo,
				static function ( string $query ) use ( $events, &$searched ): array {
					$searched[] = $query;
					$matches    = array_filter( $events, static fn( $event ) => str_contains( implode( ' ', $event ), $query ) );

					return array( 'dates' => array( array( 'events' => $matches ) ), 'total' => count( $matches ), 'page' => 1, 'has_more' => false );
				}
			);

			$this->assertSame( array( $name ), $searched );
			$this->assertTrue( $response['fallback'] );
			$this->assertSame( $name, $response['fallback_term']['name'] );
			$this->assertSame( 4, $response['total'] );
			$this->assertSame( $events, $response['dates'][0]['events'] );
		}
	}

	public function test_calendar_offers_the_name_when_the_corrected_search_is_also_empty(): void {
		$response = extrachill_events_calendar_apply_search_fallback(
			array( 'dates' => array(), 'total' => 0 ),
			'kruangbin',
			static fn() => array( 'dates' => array(), 'total' => 0 )
		);

		$this->assertFalse( $response['fallback'] );
		$this->assertSame( '', $response['notice'] );
		$this->assertSame( array( 'Khruangbin' ), array_column( $response['suggestions'], 'name' ) );
	}

	public function test_calendar_ability_suggests_without_replacing_sparse_results(): void {
		$dates    = array( array( 'events' => array( array( 'id' => 22 ) ) ) );
		$response = extrachill_events_calendar_apply_search_fallback(
			array( 'dates' => $dates, 'total' => 1 ),
			'kruangbin',
			static function () {
				throw new RuntimeException( 'must not retry' );
			}
		);

		$this->assertSame( $dates, $response['dates'] );
		$this->assertFalse( $response['fallback'] );
		$this->assertSame( array( 'Khruangbin' ), array_column( $response['suggestions'], 'name' ) );
	}
}
