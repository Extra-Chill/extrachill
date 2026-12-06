<?php
/**
 * Empty archive calendar fallbacks (extrachill#2296).
 *
 * Pure PHP with file-level WordPress doubles; runs in
 * phpunit-calendar-empty-fallback-unit.xml.dist on the host runtime.
 *
 * @package ExtraChillEvents\Tests
 */

// phpcs:disable -- Isolated fixture intentionally declares WordPress test doubles.

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/Core/Stubs/class-wpterm.php';
require_once dirname( __DIR__, 2 ) . '/fixtures/calendar-fallback-geo-query.php';

if ( ! function_exists( 'absint' ) ) {
	function absint( $v ) {
		return abs( (int) $v );
	}
}
if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $v ) {
		return htmlspecialchars( (string) $v, ENT_QUOTES, 'UTF-8' );
	}
}
if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $v ) {
		return htmlspecialchars( (string) $v, ENT_QUOTES, 'UTF-8' );
	}
}
if ( ! function_exists( 'esc_url' ) ) {
	function esc_url( $v ) {
		return htmlspecialchars( (string) $v, ENT_QUOTES, 'UTF-8' );
	}
}
if ( ! function_exists( 'esc_html__' ) ) {
	function esc_html__( $v ) {
		return esc_html( $v );
	}
}
if ( ! function_exists( '_n' ) ) {
	function _n( $single, $plural, $n ) {
		return 1 === (int) $n ? $single : $plural;
	}
}
if ( ! function_exists( 'get_term' ) ) {
	function get_term( $term_id, $taxonomy = '' ) {
		return $GLOBALS['calendar_fallback_test']['terms'][ (int) $term_id ] ?? null;
	}
}
if ( ! function_exists( 'get_term_link' ) ) {
	function get_term_link( $term ) {
		return 'https://events.example/location/' . $term->slug . '/';
	}
}
if ( ! function_exists( 'get_term_meta' ) ) {
	function get_term_meta( $term_id, $key = '', $single = false ) {
		return $GLOBALS['calendar_fallback_test']['term_meta'][ (int) $term_id ][ $key ] ?? '';
	}
}
if ( ! function_exists( 'register_term_meta' ) ) {
	function register_term_meta() {
		return true;
	}
}
if ( ! function_exists( 'get_the_terms' ) ) {
	function get_the_terms( $post_id, $taxonomy ) {
		return $GLOBALS['calendar_fallback_test']['post_terms'][ (int) $post_id ][ $taxonomy ] ?? false;
	}
}
if ( ! function_exists( 'extrachill_events_get_venue_coordinates' ) ) {
	function extrachill_events_get_venue_coordinates( int $term_id ): ?array {
		return $GLOBALS['calendar_fallback_test']['venue_coords'][ $term_id ] ?? null;
	}
}
if ( ! function_exists( 'extrachill_events_query_upcoming_counts' ) ) {
	function extrachill_events_query_upcoming_counts( string $taxonomy, string $location_slug = '', bool $rollup = false ) {
		return $GLOBALS['calendar_fallback_test']['upcoming_counts'][ $taxonomy ] ?? array();
	}
}
if ( ! function_exists( 'extrachill_events_render_venue_show_updates_control' ) ) {
	function extrachill_events_render_venue_show_updates_control( WP_Term $venue, string $placement ): void {
	}
}
if ( ! function_exists( 'extrachill_events_render_archive_scene_cta' ) ) {
	function extrachill_events_render_archive_scene_cta(): void {
		echo $GLOBALS['calendar_fallback_test']['scene_cta'] ?? '';
	}
}

require_once dirname( __DIR__, 3 ) . '/inc/core/location-meta.php';
require_once dirname( __DIR__, 3 ) . '/inc/core/near-me-city-grid.php';
require_once dirname( __DIR__, 3 ) . '/inc/core/calendar-empty-fallback.php';

/** Events-by-term ability double reading the fixture. */
final class Calendar_Fallback_Events_By_Term_Double {
	public function execute( array $input ) {
		$GLOBALS['calendar_fallback_test']['ability_calls'][] = $input;
		$events = $GLOBALS['calendar_fallback_test']['events'][ $input['taxonomy'] ][ $input['term_id'] ][ $input['scope'] ] ?? array();
		return array( $input['scope'] => array_slice( $events, 0, $input['limit'] ) );
	}
}

final class CalendarEmptyFallbackTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['calendar_fallback_test'] = array(
			'terms' => array(
				10 => $this->term( 10, 'Elbo Room', 'elbo-room' ),
				11 => $this->term( 11, 'Bar Harmony', 'bar-harmony' ),
				20 => $this->term( 20, 'Tunnel Jumper', 'tunnel-jumper' ),
				30 => $this->term( 30, 'Portland', 'portland-me' ),
				31 => $this->term( 31, 'Boston', 'boston' ),
				32 => $this->term( 32, 'New York', 'new-york' ),
				33 => $this->term( 33, 'Chicago', 'chicago' ),
				40 => $this->term( 40, 'Punk', 'punk' ),
				41 => $this->term( 41, 'Jazz', 'jazz' ),
			),
		);
		$GLOBALS['ec_test_ability_resolver'] = static fn( $name ) => 'data-machine-events/events-by-term' === $name ? new Calendar_Fallback_Events_By_Term_Double() : null;
		add_action( 'extrachill_archive_below_calendar', 'extrachill_events_render_archive_scene_cta', 10 );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['calendar_fallback_test'], $GLOBALS['ec_test_ability_resolver'] );
		remove_action( 'extrachill_archive_below_calendar', 'extrachill_events_render_archive_scene_cta', 10 );
	}

	private function term( int $id, string $name, string $slug ): WP_Term {
		return new WP_Term( (object) array( 'term_id' => $id, 'name' => $name, 'slug' => $slug ) );
	}

	private function event( int $id, string $title, string $date = '2026-08-01T20:00:00+00:00' ): array {
		return array(
			'event_id'     => $id,
			'title'        => $title,
			'permalink'    => 'https://events.example/events/' . $id . '/',
			'venue_name'   => 'Somewhere',
			'date_iso'     => $date,
			'date_display' => 'Aug 1',
		);
	}

	private function fallback( string $taxonomy, int $term_id, array $fallback = array( 'html' => '', 'count' => 0 ), array $query_args = array() ): array {
		return apply_filters(
			'data_machine_events_calendar_empty_fallback',
			$fallback,
			array(
				'archive_context' => array( 'taxonomy' => $taxonomy, 'term_id' => $term_id, 'term_name' => 'x' ),
				'query_args'      => $query_args,
				'scope'           => 'upcoming',
			)
		);
	}

	public function test_hook_is_registered(): void {
		$this->assertNotEmpty( $GLOBALS['ec_test_filters']['data_machine_events_calendar_empty_fallback'][10] ?? array() );
	}

	public function test_venue_fallback_uses_geo_nearby_past_shows_and_updates_link(): void {
		$GLOBALS['calendar_fallback_test']['venue_coords'][10]           = array( 'lat' => 37.75, 'lon' => -122.42 );
		$GLOBALS['calendar_fallback_test']['geo_venues']                 = array( 10, 11 );
		$GLOBALS['calendar_fallback_test']['events']['venue'][11]['upcoming'] = array( $this->event( 101, 'Nearby Show' ) );
		$GLOBALS['calendar_fallback_test']['events']['venue'][10]['past']     = array( $this->event( 90, 'Old Show A' ), $this->event( 91, 'Old Show B' ) );

		$result = $this->fallback( 'venue', 10 );

		$this->assertSame( 3, $result['count'] );
		$this->assertStringContainsString( 'No upcoming shows at Elbo Room.', $result['html'] );
		$this->assertStringContainsString( 'Upcoming shows nearby', $result['html'] );
		$this->assertStringContainsString( 'Nearby Show', $result['html'] );
		$this->assertStringContainsString( 'Past shows at Elbo Room', $result['html'] );
		$this->assertStringContainsString( 'Old Show B', $result['html'] );
		$this->assertStringContainsString( 'href="#ec-venue-show-updates"', $result['html'] );
		$this->assertStringContainsString( 'data-calendar-empty-fallback="venue"', $result['html'] );
		// The venue itself is excluded from the nearby lookup.
		$venue_calls = array_filter( $GLOBALS['calendar_fallback_test']['ability_calls'], static fn( $c ) => 'venue' === $c['taxonomy'] && 'upcoming' === $c['scope'] );
		$this->assertSame( array( 11 ), array_values( array_column( $venue_calls, 'term_id' ) ) );
	}

	public function test_venue_fallback_without_coordinates_uses_location_term(): void {
		$GLOBALS['calendar_fallback_test']['events']['venue'][10]['past']        = array( $this->event( 90, 'Old Show' ) );
		$GLOBALS['calendar_fallback_test']['post_terms'][90]['location']         = array( $GLOBALS['calendar_fallback_test']['terms'][30] );
		$GLOBALS['calendar_fallback_test']['events']['location'][30]['upcoming'] = array( $this->event( 201, 'City Show' ), $this->event( 202, 'City Show 2' ) );

		$result = $this->fallback( 'venue', 10 );

		$this->assertSame( 3, $result['count'] );
		$this->assertStringContainsString( 'Upcoming shows in Portland', $result['html'] );
		$this->assertStringContainsString( 'City Show 2', $result['html'] );
		$this->assertArrayNotHasKey( 'geo_calls', $GLOBALS['calendar_fallback_test'] );
	}

	public function test_artist_fallback_shows_past_and_same_genre_upcoming(): void {
		$GLOBALS['calendar_fallback_test']['events']['artist'][20]['past'] = array( $this->event( 90, 'Tunnel Jumper Live' ) );
		$GLOBALS['calendar_fallback_test']['post_terms'][90]               = array(
			'location' => array( $GLOBALS['calendar_fallback_test']['terms'][30] ),
			'genre'    => array( $GLOBALS['calendar_fallback_test']['terms'][40] ),
		);
		$GLOBALS['calendar_fallback_test']['events']['location'][30]['upcoming'] = array( $this->event( 301, 'Punk Night' ), $this->event( 302, 'Jazz Brunch' ) );
		$GLOBALS['calendar_fallback_test']['post_terms'][301]['genre']           = array( $GLOBALS['calendar_fallback_test']['terms'][40] );
		$GLOBALS['calendar_fallback_test']['post_terms'][302]['genre']           = array( $GLOBALS['calendar_fallback_test']['terms'][41] );

		$result = $this->fallback( 'artist', 20 );

		$this->assertSame( 2, $result['count'] );
		$this->assertStringContainsString( 'Past shows by Tunnel Jumper', $result['html'] );
		$this->assertStringContainsString( 'Similar upcoming shows in Portland', $result['html'] );
		$this->assertStringContainsString( 'Punk Night', $result['html'] );
		$this->assertStringNotContainsString( 'Jazz Brunch', $result['html'] );
		$this->assertStringNotContainsString( 'notif', strtolower( $result['html'] ) );
	}

	public function test_artist_with_no_history_leaves_fallback_empty(): void {
		$this->assertSame( array( 'html' => '', 'count' => 0 ), $this->fallback( 'artist', 20 ) );
	}

	public function test_location_fallback_lists_nearest_cities_and_moves_digest_prompt(): void {
		$meta = &$GLOBALS['calendar_fallback_test']['term_meta'];
		$meta[30]['_location_coordinates'] = '43.66,-70.26';
		$meta[31]['_location_coordinates'] = '42.36,-71.06';
		$meta[32]['_location_coordinates'] = '40.71,-74.01';
		$meta[33]['_location_coordinates'] = '41.88,-87.63';
		$GLOBALS['calendar_fallback_test']['upcoming_counts']['location'] = array(
			array( 'term_id' => 33, 'count' => 90 ),
			array( 'term_id' => 32, 'count' => 80 ),
			array( 'term_id' => 31, 'count' => 1 ),
		);
		$GLOBALS['calendar_fallback_test']['scene_cta'] = '<aside class="events-market-context">digest</aside>';

		$result = $this->fallback( 'location', 30 );

		$this->assertSame( 3, $result['count'] );
		$html = $result['html'];
		$this->assertStringContainsString( 'No upcoming shows in Portland yet.', $html );
		$this->assertStringContainsString( '1 upcoming show<', $html );
		$this->assertStringContainsString( 'https://events.example/location/boston/', $html );
		$this->assertLessThan( strpos( $html, 'New York' ), strpos( $html, 'Boston' ) );
		$this->assertLessThan( strpos( $html, 'Chicago' ), strpos( $html, 'New York' ) );
		$this->assertStringContainsString( 'events-market-context', $html );
		$this->assertEmpty( $GLOBALS['ec_test_filters']['extrachill_archive_below_calendar'][10] ?? array() );
	}

	public function test_non_empty_and_narrowed_results_are_untouched(): void {
		$GLOBALS['calendar_fallback_test']['events']['venue'][10]['past'] = array( $this->event( 90, 'Old Show' ) );
		$existing = array( 'html' => '<p>upstream</p>', 'count' => 2 );
		foreach ( array( 'venue' => 10, 'artist' => 20, 'location' => 30 ) as $taxonomy => $term_id ) {
			$this->assertSame( $existing, $this->fallback( $taxonomy, $term_id, $existing ) );
			$this->assertSame( array( 'html' => '', 'count' => 0 ), $this->fallback( $taxonomy, $term_id, array( 'html' => '', 'count' => 0 ), array( 'event_search' => 'jazz' ) ) );
		}
		$this->assertSame( array( 'html' => '', 'count' => 0 ), $this->fallback( 'promoter', 10 ) );
		$this->assertSame( array( 'html' => '', 'count' => 0 ), $this->fallback( 'venue', 999 ) );
	}
}
