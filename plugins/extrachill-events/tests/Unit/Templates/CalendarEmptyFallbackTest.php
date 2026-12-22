<?php
/**
 * Empty archive calendar fallbacks (extrachill#2296).
 *
 * Runs on real WordPress: events, terms, coordinates and counts are stored on
 * the Events site and read back through Data Machine Events.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';

/** Verifies the fallback each empty taxonomy archive shows. */
final class CalendarEmptyFallbackTest extends WP_UnitTestCase {
	use EventsSiteFixtures;

	private const EMPTY_FALLBACK = array(
		'html'  => '',
		'count' => 0,
	);

	/** Ask the calendar hook for a fallback. */
	private function fallback( string $taxonomy, int $term_id, array $fallback = self::EMPTY_FALLBACK, array $query_args = array() ): array {
		return apply_filters(
			'data_machine_events_calendar_empty_fallback',
			$fallback,
			array(
				'archive_context' => array(
					'taxonomy'  => $taxonomy,
					'term_id'   => $term_id,
					'term_name' => 'x',
				),
				'query_args'      => $query_args,
				'scope'           => 'upcoming',
			)
		);
	}

	/** Publish a titled event. */
	private function event( string $title, string $start, array $terms ): int {
		return $this->create_event( array( 'post_title' => $title ), $start, $terms );
	}

	/** Create a city with map coordinates. */
	private function create_mapped_city( string $name, string $coordinates ): int {
		$city = $this->create_city( $name );
		update_term_meta( $city, '_location_coordinates', $coordinates );
		return $city;
	}

	public function test_hook_is_registered(): void {
		$this->assertSame( 10, has_filter( 'data_machine_events_calendar_empty_fallback', 'extrachill_events_calendar_empty_fallback' ) );
	}

	public function test_venue_fallback_uses_geo_nearby_past_shows_and_updates_link(): void {
		$venue  = $this->create_term( 'venue', 'Elbo Room' );
		$nearby = $this->create_term( 'venue', 'Bar Harmony' );
		$remote = $this->create_term( 'venue', 'Faraway Hall' );
		update_term_meta( $venue, '_venue_coordinates', '37.75,-122.42' );
		update_term_meta( $nearby, '_venue_coordinates', '37.77,-122.43' );
		update_term_meta( $remote, '_venue_coordinates', '40.71,-74.01' );
		$this->event( 'Nearby Show', '+3 days', array( 'venue' => $nearby ) );
		$this->event( 'Faraway Show', '+3 days', array( 'venue' => $remote ) );
		$this->event( 'Old Show A', '-3 days', array( 'venue' => $venue ) );
		$this->event( 'Old Show B', '-4 days', array( 'venue' => $venue ) );

		$calls = array();
		add_action(
			'wp_before_execute_ability',
			static function ( $name, $input ) use ( &$calls ): void {
				if ( 'data-machine-events/events-by-term' === $name ) {
					$calls[] = $input;
				}
			},
			10,
			2
		);

		$result = $this->fallback( 'venue', $venue );

		$this->assertSame( 3, $result['count'] );
		$this->assertStringContainsString( 'No upcoming shows at Elbo Room.', $result['html'] );
		$this->assertStringContainsString( 'Upcoming shows nearby', $result['html'] );
		$this->assertStringContainsString( 'Nearby Show', $result['html'] );
		$this->assertStringNotContainsString( 'Faraway Show', $result['html'] );
		$this->assertStringContainsString( 'Past shows at Elbo Room', $result['html'] );
		$this->assertStringContainsString( 'Old Show B', $result['html'] );
		$this->assertStringContainsString( 'href="#ec-venue-show-updates"', $result['html'] );
		$this->assertStringContainsString( 'data-calendar-empty-fallback="venue"', $result['html'] );
		// The venue itself is excluded from the nearby lookup.
		$venue_calls = array_filter( $calls, static fn( $c ) => 'venue' === $c['taxonomy'] && 'upcoming' === $c['scope'] );
		$this->assertSame( array( $nearby ), array_values( array_column( $venue_calls, 'term_id' ) ) );
	}

	public function test_venue_fallback_without_coordinates_uses_location_term(): void {
		$venue = $this->create_term( 'venue', 'Elbo Room' );
		$city  = $this->create_city( 'Portland' );
		$this->event(
			'Old Show',
			'-3 days',
			array(
				'venue'    => $venue,
				'location' => $city,
			)
		);
		$this->event( 'City Show', '+3 days', array( 'location' => $city ) );
		$this->event( 'City Show 2', '+4 days', array( 'location' => $city ) );

		$result = $this->fallback( 'venue', $venue );

		$this->assertSame( 3, $result['count'] );
		$this->assertStringContainsString( 'Upcoming shows in Portland', $result['html'] );
		$this->assertStringContainsString( 'City Show 2', $result['html'] );
		$this->assertStringNotContainsString( 'Upcoming shows nearby', $result['html'] );
	}

	public function test_artist_fallback_shows_past_and_same_genre_upcoming(): void {
		$artist = $this->create_term( 'artist', 'Tunnel Jumper' );
		$city   = $this->create_city( 'Portland' );
		$punk   = $this->create_term( 'genre', 'Fallback Punk' );
		$jazz   = $this->create_term( 'genre', 'Fallback Jazz' );
		$this->event(
			'Tunnel Jumper Live',
			'-3 days',
			array(
				'artist'   => $artist,
				'location' => $city,
				'genre'    => $punk,
			)
		);
		$this->event(
			'Punk Night',
			'+3 days',
			array(
				'location' => $city,
				'genre'    => $punk,
			)
		);
		$this->event(
			'Jazz Brunch',
			'+4 days',
			array(
				'location' => $city,
				'genre'    => $jazz,
			)
		);

		$result = $this->fallback( 'artist', $artist );

		$this->assertSame( 2, $result['count'] );
		$this->assertStringContainsString( 'Past shows by Tunnel Jumper', $result['html'] );
		$this->assertStringContainsString( 'Similar upcoming shows in Portland', $result['html'] );
		$this->assertStringContainsString( 'Punk Night', $result['html'] );
		$this->assertStringNotContainsString( 'Jazz Brunch', $result['html'] );
		$this->assertStringNotContainsString( 'notif', strtolower( $result['html'] ) );
	}

	public function test_artist_with_no_history_leaves_fallback_empty(): void {
		$this->assertSame( self::EMPTY_FALLBACK, $this->fallback( 'artist', $this->create_term( 'artist', 'Tunnel Jumper' ) ) );
	}

	public function test_location_fallback_lists_nearest_cities_and_moves_digest_prompt(): void {
		$portland = $this->create_mapped_city( 'Portland', '43.66,-70.26' );
		$cities   = array(
			'Boston'   => array( '42.36,-71.06', 1 ),
			'New York' => array( '40.71,-74.01', 2 ),
			'Chicago'  => array( '41.88,-87.63', 3 ),
		);
		$boston   = 0;
		foreach ( $cities as $name => list( $coordinates, $shows ) ) {
			$city = $this->create_mapped_city( $name, $coordinates );
			if ( 'Boston' === $name ) {
				$boston = $city;
			}
			for ( $show = 1; $show <= $shows; $show++ ) {
				$this->event( "{$name} Show {$show}", '+3 days', array( 'location' => $city ) );
			}
		}
		$this->visit_term( 'location', $portland );
		$this->assertSame( 10, has_action( 'extrachill_archive_below_calendar', 'extrachill_events_render_archive_scene_cta' ) );

		$result = $this->fallback( 'location', $portland );

		$this->assertSame( 3, $result['count'] );
		$html = $result['html'];
		$this->assertStringContainsString( 'No upcoming shows in Portland yet.', $html );
		$this->assertStringContainsString( '1 upcoming show<', $html );
		$this->assertStringContainsString( 'href="' . esc_url( get_term_link( $boston, 'location' ) ) . '"', $html );
		$this->assertLessThan( strpos( $html, 'New York' ), strpos( $html, 'Boston' ) );
		$this->assertLessThan( strpos( $html, 'Chicago' ), strpos( $html, 'New York' ) );
		$this->assertStringContainsString( 'events-market-context', $html );
		$this->assertFalse( has_action( 'extrachill_archive_below_calendar', 'extrachill_events_render_archive_scene_cta' ), 'The digest prompt is not rendered twice.' );
	}

	public function test_non_empty_and_narrowed_results_are_untouched(): void {
		$terms = array(
			'venue'    => $this->create_term( 'venue', 'Elbo Room' ),
			'artist'   => $this->create_term( 'artist', 'Tunnel Jumper' ),
			'location' => $this->create_city( 'Portland' ),
		);
		$this->event( 'Old Show', '-3 days', $terms );
		$existing = array(
			'html'  => '<p>upstream</p>',
			'count' => 2,
		);
		foreach ( $terms as $taxonomy => $term_id ) {
			$this->assertSame( $existing, $this->fallback( $taxonomy, $term_id, $existing ) );
			$this->assertSame( self::EMPTY_FALLBACK, $this->fallback( $taxonomy, $term_id, self::EMPTY_FALLBACK, array( 'event_search' => 'jazz' ) ) );
		}
		$this->assertSame( self::EMPTY_FALLBACK, $this->fallback( 'promoter', $terms['venue'] ) );
		$this->assertSame( self::EMPTY_FALLBACK, $this->fallback( 'venue', 99999999 ) );
	}
}
