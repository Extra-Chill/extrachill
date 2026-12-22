<?php
/**
 * Events typo-tolerant search wiring tests (extrachill#2101).
 *
 * Drives the data-machine-events search callbacks and the events-calendar
 * ability fallback through the real extrachill-search matcher over
 * production-shaped terms stored on the Events site.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';

/**
 * Verifies the events calendar uses the shared matcher for fallback and suggestions.
 */
final class SearchSuggestionsTest extends WP_UnitTestCase {
	use EventsSiteFixtures {
		set_up as private enter_events_site;
	}

	/** @var array<string,int> Term IDs keyed by "taxonomy:name". */
	private array $term_ids = array();

	/** Store the matcher's production-shaped rows as real terms. */
	public function set_up(): void {
		global $wpdb;
		$this->enter_events_site();
		foreach ( require WP_PLUGIN_DIR . '/extrachill-search/tests/fixtures/term-suggestion-rows.php' as $row ) {
			$name    = html_entity_decode( $row['name'], ENT_QUOTES, 'UTF-8' );
			$term_id = $this->create_term( $row['taxonomy'], $name );
			$wpdb->update( $wpdb->term_taxonomy, array( 'count' => $row['count'] ), array( 'term_id' => $term_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Popularity without hundreds of event fixtures.
			$this->term_ids[ $row['taxonomy'] . ':' . $name ] = $term_id;
		}
	}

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
			$this->assertStringContainsString( 'href="' . esc_url( home_url( '/all?event_search=Kikagaku%20Moyo' ) ) . '">Kikagaku Moyo</a>', $html );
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

		$this->assertStringContainsString( '<strong>Artist:</strong> <a href="' . esc_url( get_term_link( $this->term_ids['artist:Lotus'], 'artist' ) ) . '">Lotus</a>', $html );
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
		$this->assertSame( $this->term_ids['venue:Charleston Pour House'], $response['fallback_term']['term_id'] );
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
