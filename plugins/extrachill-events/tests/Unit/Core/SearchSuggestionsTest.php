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
require_once $extrachill_search_root . '/inc/core/TermMatcher.php';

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

	public function test_emancipater_falls_back_to_emancipator_term(): void {
		$this->assertSame( array( 32089 ), extrachill_events_search_fallback_term_ids( array(), 'Emancipater', array() ) );
	}

	public function test_pour_hose_falls_back_to_charleston_pour_house_venue(): void {
		$this->assertSame( array( 1536 ), extrachill_events_search_fallback_term_ids( array(), 'Pour Hose', array() ) );
	}

	public function test_exact_name_and_nonsense_do_not_fall_back(): void {
		$this->assertSame( array(), extrachill_events_search_fallback_term_ids( array(), 'Lotus', array() ) );
		$this->assertSame( array(), extrachill_events_search_fallback_term_ids( array(), 'zzzzqqq', array() ) );
		$this->assertSame( array(), extrachill_events_search_fallback_term_ids( array(), 'ab', array() ) );
	}

	public function test_earlier_fallback_choice_is_kept(): void {
		$this->assertSame( array( 7 ), extrachill_events_search_fallback_term_ids( array( 7 ), 'Emancipater', array() ) );
	}

	public function test_fallback_notice_names_the_close_match(): void {
		$this->assertSame( 'No exact matches, showing close results for "Emancipator".', extrachill_events_search_fallback_notice_text( 'No exact matches, showing close results.', 'Emancipater', array() ) );
		$this->assertSame( 'generic', extrachill_events_search_fallback_notice_text( 'generic', 'zzzzqqq', array() ) );
	}

	public function test_prelude_links_the_fallback_term_without_repeating_the_notice(): void {
		$html = extrachill_events_search_prelude( '', 'Emancipater', array( 'total' => 12, 'fallback' => true ) );

		$this->assertStringContainsString( '<strong>Artist:</strong> <a href="https://events.example/artist/emancipator">Emancipator</a>', $html );
		$this->assertStringNotContainsString( 'No exact matches', $html );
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
			. extrachill_events_search_prelude( '', 'Emancipater', array( 'total' => 5, 'fallback' => true ) )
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

	public function test_calendar_ability_describes_upstream_fallback(): void {
		$response = extrachill_events_calendar_describe_search_fallback( array( 'dates' => array(), 'total' => 12 ), 'Emancipater' );

		$this->assertTrue( $response['fallback'] );
		$this->assertSame( 'Emancipator', $response['fallback_term']['name'] );
		$this->assertSame( 12, $response['total'] );
	}
}
