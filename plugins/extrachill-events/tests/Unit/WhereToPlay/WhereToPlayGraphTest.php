<?php
/**
 * Every graph read for the lookup is bounded (#2251): date window from
 * datamachine_event_dates, explicit ID scopes, and LIMIT on open scans.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Core\WhereToPlay\WhereToPlayGraph;
use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';

/** Graph reads over real events, plus the shape of the SQL they run. */
final class WhereToPlayGraphTest extends WP_UnitTestCase {
	use EventsSiteFixtures;

	/** Window start used by every read. */
	private function since(): string {
		return $this->event_start( '-365 days' );
	}

	/** Window end used by every read. */
	private function until(): string {
		return $this->event_start( '+90 days' );
	}

	/**
	 * Run a callback and return the SQL it sent.
	 *
	 * @return string[]
	 */
	private function queries( callable $run ): array {
		$queries = array();
		$record  = static function ( $query ) use ( &$queries ) {
			$queries[] = (string) preg_replace( '/\s+/', ' ', $query );
			return $query;
		};
		add_filter( 'query', $record );
		$run();
		remove_filter( 'query', $record );
		return $queries;
	}

	public function test_reference_events_are_scoped_to_one_artist_window_and_limit(): void {
		$artist = $this->create_term( 'artist', 'Susto' );
		$oldest = $this->create_event( array(), '-20 days', array( 'artist' => $artist ) );
		$middle = $this->create_event( array(), '-10 days', array( 'artist' => $artist ) );
		$newest = $this->create_event( array(), '+10 days', array( 'artist' => $artist ) );
		$this->create_event( array(), '-10 days', array( 'artist' => $this->create_term( 'artist', 'Someone Else' ) ) );
		$this->create_event( array(), '-400 days', array( 'artist' => $artist ) );
		$this->create_event( array(), '+100 days', array( 'artist' => $artist ) );
		$graph = new WhereToPlayGraph();

		$this->assertSame( array( $newest, $middle, $oldest ), $graph->reference_events( $artist, $this->since(), $this->until(), 200 ) );
		$this->assertSame( array( $newest, $middle ), $graph->reference_events( $artist, $this->since(), $this->until(), 2 ) );
	}

	public function test_city_events_are_scoped_to_city_window_terms_and_limit(): void {
		$city        = $this->create_city( 'Austin', 'Texas' );
		$dallas      = $this->create_city( 'Dallas', 'Texas' );
		$artist      = $this->create_term( 'artist', 'Susto' );
		$genre       = $this->create_term( 'genre', 'Indie' );
		$by_artist   = array(
			'location' => $city,
			'artist'   => $artist,
		);
		$match       = $this->create_event( array( 'post_title' => 'Rock &amp; Roll Night' ), '-5 days', $by_artist + array( 'genre' => $genre ) );
		$genre_match = $this->create_event(
			array(),
			'-6 days',
			array(
				'location' => $city,
				'genre'    => $genre,
			)
		);
		$this->create_event( array(), '-5 days', array( 'location' => $city ) );
		$this->create_event( array(), '-5 days', array( 'location' => $dallas ) + $by_artist );
		$this->create_event( array(), '-400 days', $by_artist );
		$graph = new WhereToPlayGraph();

		$events = $graph->city_events( array( $city ), $this->since(), $this->until(), array( $artist ), array( $genre ), 1500 );

		$this->assertSame( array( $match, $genre_match ), array_keys( $events ) );
		$this->assertSame(
			array(
				'event_id' => $match,
				'title'    => 'Rock & Roll Night',
				'start'    => $this->event_start( '-5 days' ),
				'url'      => get_permalink( $match ),
			),
			$events[ $match ]
		);
		$this->assertCount( 1, $graph->city_events( array( $city ), $this->since(), $this->until(), array( $artist ), array( $genre ), 1 ) );
	}

	public function test_grouped_reads_stay_inside_their_venues_and_window(): void {
		$venues = array( $this->create_term( 'venue', 'Room One' ), $this->create_term( 'venue', 'Room Two' ) );
		$other  = $this->create_term( 'venue', 'Elsewhere' );
		$skip   = $this->create_term( 'artist', 'Reference' );
		$one    = $this->create_term( 'artist', 'One Room' );
		$both   = $this->create_term( 'artist', 'Both Rooms' );
		$far    = $this->create_term( 'artist', 'Far Away' );
		foreach ( array(
			array( '-5 days', $venues[0], array( $skip, $one, $both ) ),
			array( '-6 days', $venues[1], array( $both ) ),
			array( '-400 days', $venues[1], array( $one ) ),
			array( '-5 days', $other, array( $far ) ),
		) as list( $start, $venue, $artists ) ) {
			$this->create_event(
				array(),
				$start,
				array(
					'venue'  => $venue,
					'artist' => $artists,
				)
			);
		}
		$graph = new WhereToPlayGraph();

		$this->assertSame( array( $both, $one ), $graph->shared_venue_artists( $venues, $this->since(), $this->until(), array( $skip ), 60 ) );
		$this->assertSame( array( $both ), $graph->shared_venue_artists( $venues, $this->since(), $this->until(), array( $skip ), 1 ) );
		$this->assertEquals( array_fill_keys( $venues, 1 ), $graph->venue_show_counts( $venues, $this->since(), $this->until() ) );
	}

	public function test_empty_scopes_never_query(): void {
		$graph = new WhereToPlayGraph();

		$queries = $this->queries(
			function () use ( $graph ): void {
				$this->assertSame( array(), $graph->city_events( array(), 'a', 'b', array( 1 ), array(), 10 ) );
				$this->assertSame( array(), $graph->city_events( array( 1 ), 'a', 'b', array(), array(), 10 ) );
				$this->assertSame( array(), $graph->shared_venue_artists( array(), 'a', 'b', array(), 10 ) );
				$this->assertSame( array(), $graph->venue_show_counts( array(), 'a', 'b' ) );
				$this->assertSame( array(), $graph->event_terms( array(), 'artist' ) );
			}
		);

		$this->assertSame( array(), $queries );
	}

	/** An unbounded GROUP BY over the whole calendar would be slow only in production, so check the SQL. */
	public function test_every_query_is_bounded(): void {
		$graph   = new WhereToPlayGraph();
		$since   = $this->since();
		$until   = $this->until();
		$queries = $this->queries(
			static function () use ( $graph, $since, $until ): void {
				$graph->reference_events( 1, $since, $until, 10 );
				$graph->event_terms( array( 1, 2 ), 'artist' );
				$graph->shared_venue_artists( array( 1 ), $since, $until, array(), 10 );
				$graph->city_events( array( 1 ), $since, $until, array( 1 ), array(), 10 );
				$graph->venue_show_counts( array( 1 ), $since, $until );
			}
		);

		$this->assertCount( 5, $queries );
		foreach ( $queries as $sql ) {
			$this->assertMatchesRegularExpression( '/LIMIT \d+|IN \((\d+,?)+\)/', $sql );
			if ( str_contains( $sql, 'GROUP BY' ) ) {
				$this->assertMatchesRegularExpression( '/term_id IN \((\d+,?)+\)/', $sql, 'GROUP BY needs an explicit term scope.' );
				$this->assertStringContainsString( "start_datetime >= '", $sql, 'GROUP BY needs the date window.' );
			}
		}
	}
}
