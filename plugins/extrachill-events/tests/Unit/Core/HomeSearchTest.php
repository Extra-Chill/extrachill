<?php
/**
 * Events homepage "Find shows" routing tests.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Tests\Support\EventsSiteFixtures;
use ExtraChillEvents\Tests\Support\RenderedPageFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';
require_once dirname( __DIR__, 2 ) . '/Support/RenderedPageFixtures.php';

/** Follows the redirect one homepage search box sends a visitor to, over real cities, venues and artists. */
final class HomeSearchTest extends WP_UnitTestCase {
	use RenderedPageFixtures;
	use EventsSiteFixtures {
		set_up as private enter_events_site;
		tear_down as private leave_events_site;
	}

	public function set_up(): void {
		$this->enter_events_site();
		$this->start_page_request();
		extrachill_events_init_music_ingestion();
	}

	public function tear_down(): void {
		$this->end_page_request();
		$this->leave_events_site();
	}

	/** Create a city with an upcoming show. */
	private function city( string $name, string $state ): int {
		$city = $this->create_city( $name, $state );
		$this->create_event( array(), '+3 days', array( 'location' => $city ) );
		return $city;
	}

	/** The three cities most cases search among: Charleston twice and Austin once. */
	private function cities(): array {
		return array(
			'sc'     => $this->city( 'Charleston', 'South Carolina' ),
			'wv'     => $this->city( 'Charleston', 'West Virginia' ),
			'austin' => $this->city( 'Austin', 'Texas' ),
		);
	}

	/** Create a venue or artist with an upcoming show and return its page URL. */
	private function page( string $taxonomy, string $name ): string {
		$term_id = $this->create_term( $taxonomy, $name );
		$this->create_event( array(), '+3 days', array( $taxonomy => $term_id ) );
		return get_term_link( $term_id, $taxonomy );
	}

	/** Submit the search and return where it redirects. */
	private function search( string $query ): string {
		$this->assertSame( 5, has_action( 'template_redirect', 'extrachill_events_home_search_redirect' ) );
		$_GET = array( EXTRACHILL_EVENTS_HOME_SEARCH_PARAM => wp_slash( $query ) );
		$stop = static function ( $location ): void {
			throw new RuntimeException( $location );
		};
		add_filter( 'wp_redirect', $stop, 99 );
		try {
			extrachill_events_home_search_redirect();
		} catch ( RuntimeException $redirect ) {
			return $redirect->getMessage();
		} finally {
			remove_filter( 'wp_redirect', $stop, 99 );
			$_GET = array();
		}
		$this->fail( 'The search did not redirect.' );
	}

	/** The city directory filtered by a search. */
	private function directory( string $query ): string {
		return add_query_arg( 'search', rawurlencode( $query ), home_url( '/location' ) );
	}

	/** The full calendar filtered by a search. */
	private function calendar( string $query ): string {
		return add_query_arg( 'event_search', rawurlencode( $query ), home_url( '/all' ) );
	}

	public function test_empty_search_goes_home(): void {
		$this->cities();
		$this->assertSame( home_url( '/' ), $this->search( '  - ' ) );
	}

	public function test_unique_city_goes_to_its_calendar(): void {
		$cities = $this->cities();
		$this->assertSame( get_term_link( $cities['austin'], 'location' ), $this->search( 'austin' ) );
		$this->assertSame( get_term_link( $cities['sc'], 'location' ), $this->search( 'Charleston, South Carolina' ) );
	}

	public function test_city_shared_by_several_states_goes_to_the_directory(): void {
		$this->cities();
		$this->page( 'venue', 'Charleston Pour House' );

		$this->assertSame( $this->directory( 'charleston' ), $this->search( 'charleston' ) );
	}

	public function test_exact_venue_wins_over_same_named_artist(): void {
		$this->cities();
		$this->page( 'artist', 'LO-Fi Brewing' );
		$venue = $this->page( 'venue', 'Lo-Fi Brewing' );
		$this->page( 'artist', 'Lofidels' );

		$this->assertSame( $venue, $this->search( 'lofi brewing' ) );
	}

	public function test_only_matching_venue_or_artist_is_the_destination(): void {
		$this->cities();
		$artist = $this->page( 'artist', 'Little Stranger' );
		$venue  = $this->page( 'venue', 'The Royal American' );

		$this->assertSame( $artist, $this->search( 'little stranger' ) );
		$this->assertSame( $venue, $this->search( 'royal american' ) );
	}

	public function test_ambiguous_names_search_the_calendar(): void {
		$this->cities();
		$this->page( 'venue', 'Charleston Pour House' );
		$this->page( 'venue', 'The Pour House Music Hall' );
		$this->assertSame( $this->calendar( 'pour house' ), $this->search( 'pour house' ) );

		$this->page( 'artist', 'Pour House Pickers' );
		$this->assertSame( $this->calendar( 'pour house' ), $this->search( 'pour house' ), 'An artist is not guessed over several venues.' );
	}

	public function test_only_matching_venue_beats_an_exactly_named_act(): void {
		$this->cities();
		$this->page( 'artist', 'Blind Tiger' );
		$pub = $this->page( 'venue', 'Blind Tiger Pub 36-38 Broad St' );
		$this->page( 'artist', 'Lofidels' );
		$brewery = $this->page( 'venue', 'Lo-Fi Brewing' );

		$this->assertSame( $pub, $this->search( 'blind tiger' ) );
		$this->assertSame( $brewery, $this->search( 'lofi' ) );
	}

	public function test_partial_city_goes_to_the_directory(): void {
		$this->cities();
		$this->assertSame( $this->directory( 'aus' ), $this->search( 'aus' ) );
	}

	public function test_partial_city_wins_over_a_same_named_act(): void {
		$act = $this->page( 'artist', 'Aus' );
		$this->assertSame( $act, $this->search( 'aus' ), 'The act is the answer until a city starts the same way.' );

		$this->cities();
		$this->assertSame( $this->directory( 'aus' ), $this->search( 'aus' ) );
	}

	public function test_anything_else_searches_the_calendar(): void {
		$this->cities();
		$this->assertSame( $this->calendar( 'halloween' ), $this->search( 'halloween' ) );
	}

	public function test_misspelled_venue_goes_to_the_close_match(): void {
		$this->cities();
		$venue = $this->page( 'venue', 'Charleston Pour House' );

		$this->assertSame( array(), extrachill_events_home_search_term_candidates( 'Pour Hose' ), 'Nothing matches as typed.' );
		$this->assertSame( $venue, $this->search( 'Pour Hose' ) );
	}

	public function test_misspelled_artist_goes_to_the_close_match(): void {
		$this->cities();
		$artist = $this->page( 'artist', 'Emancipator' );

		$this->assertSame( array(), extrachill_events_home_search_term_candidates( 'Emancipater' ), 'Nothing matches as typed.' );
		$this->assertSame( $artist, $this->search( 'Emancipater' ) );
	}

	public function test_close_match_never_overrides_real_matches(): void {
		$close_city  = $this->page( 'artist', 'Charlestown' );
		$close_venue = $this->page( 'artist', 'The Royel American' );
		$this->assertSame( $close_city, $this->search( 'charleston' ), 'The close act is the answer while nothing else matches.' );
		$this->assertSame( $close_venue, $this->search( 'The Royal American' ), 'The close act is the answer while nothing else matches.' );

		$this->cities();
		$venue = $this->page( 'venue', 'The Royal American' );
		$this->assertSame( $this->directory( 'charleston' ), $this->search( 'charleston' ) );
		$this->assertSame( $venue, $this->search( 'The Royal American' ) );
	}

	public function test_close_match_outside_page_taxonomies_is_ignored(): void {
		$this->create_city( 'Spokane', 'Washington' );

		$this->assertSame( 'location', extrachill_events_search_plan( 'Spokan', 0 )['fallback']['taxonomy'] );
		$this->assertSame( $this->calendar( 'Spokan' ), $this->search( 'Spokan' ) );
	}

	public function test_without_a_city_directory_cities_fall_back_to_calendar_search(): void {
		$this->cities();
		add_filter( 'extrachill_events_enable_location_directory', '__return_false' );

		$this->assertSame( $this->calendar( 'aus' ), $this->search( 'aus' ) );
		$this->assertSame( $this->calendar( 'charleston' ), $this->search( 'charleston' ) );
	}

	public function test_homepage_form_submits_to_the_unified_search(): void {
		$this->go_to( home_url( '/' ) );
		$html = $this->capture( static fn() => extrachill_events_render_home_market_router( array() ) );

		$this->assertStringContainsString( 'method="get" action="' . esc_url( home_url( '/' ) ) . '"', $html );
		$this->assertStringContainsString( 'name="find"', $html );
		$this->assertStringContainsString( 'placeholder="City, venue, artist, or show"', $html );
		$this->assertStringNotContainsString( 'City or state', $html );
	}
}
