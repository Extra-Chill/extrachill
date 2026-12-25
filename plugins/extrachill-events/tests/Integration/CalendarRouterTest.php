<?php
/**
 * Calendar router regions, discovery scope tabs and the Near Me location step,
 * all `extrachill/events` store pieces (extrachill#2029).
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Tests\Support\EventsSiteFixtures;
use ExtraChillEvents\Tests\Support\RenderedPageFixtures;

require_once dirname( __DIR__ ) . '/Support/EventsSiteFixtures.php';
require_once dirname( __DIR__ ) . '/Support/RenderedPageFixtures.php';

/**
 * Renders the real Data Machine Events calendar and the real discovery page.
 *
 * @covers ::extrachill_events_calendar_router_region
 * @covers ::extrachill_events_calendar_router_render_block
 * @covers ::extrachill_events_discovery_header_region
 * @covers ::extrachill_events_render_scope_nav
 * @covers ::extrachill_events_near_me_content
 */
final class CalendarRouterTest extends WP_UnitTestCase {
	use RenderedPageFixtures;
	use EventsSiteFixtures {
		set_up as private enter_events_site;
		tear_down as private leave_events_site;
	}

	private const CALENDAR = '<!-- wp:data-machine-events/calendar /-->';

	/** @var string|null Request URI before this test. */
	private ?string $request_uri = null;

	public function set_up(): void {
		$this->enter_events_site();
		$this->start_page_request();
		$this->request_uri = $_SERVER['REQUEST_URI'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Put back unchanged.
		$this->assertTrue( WP_Block_Type_Registry::get_instance()->is_registered( 'data-machine-events/calendar' ), 'The real calendar block is registered.' );
	}

	public function tear_down(): void {
		$_SERVER['REQUEST_URI'] = $this->request_uri;
		$this->end_page_request();
		$this->leave_events_site();
	}

	/** Path and query of a URL, as the server receives it. */
	private function uri( string $url ): string {
		$query = wp_parse_url( $url, PHP_URL_QUERY );
		return wp_parse_url( $url, PHP_URL_PATH ) . ( $query ? '?' . $query : '' );
	}

	/** The first tag with a class. */
	private function tag( string $html, string $css_class ): WP_HTML_Tag_Processor {
		$tags = new WP_HTML_Tag_Processor( $html );
		$this->assertTrue( $tags->next_tag( array( 'class_name' => $css_class ) ), "The page prints .{$css_class}." );
		return $tags;
	}

	/** Assert the page queues none of this plugin's own classic calendar, scope or Near Me scripts. */
	private function assert_no_classic_scripts(): void {
		foreach ( wp_scripts()->queue as $handle ) {
			$this->assertDoesNotMatchRegularExpression( '#extrachill-events/.*(scope|discovery|calendar-router|near-me|geolocation)#', (string) ( wp_scripts()->registered[ $handle ]->src ?? '' ), $handle );
		}
	}

	/** Assert the calendar-router piece prints and loads core's router only when it navigates. */
	private function assert_router_piece( ?string $page = null ): void {
		$this->assert_piece_printed( 'calendar-router', $page );
		$printed = $this->printed_modules( $page );
		$this->assertArrayHasKey( '@wordpress/interactivity-router', $printed['imports'] );
		foreach ( $printed['preloads'] as $url ) {
			$this->assertStringNotContainsString( 'interactivity-router', $url, 'The router is imported dynamically, not preloaded.' );
		}
	}

	public function test_region_ids_and_keys(): void {
		$this->assertSame( 'extrachill-events/calendar', EXTRACHILL_EVENTS_CALENDAR_REGION );
		$this->assertSame( 'extrachill-events/discovery-header', EXTRACHILL_EVENTS_DISCOVERY_HEADER_REGION );
		$this->assertSame( extrachill_events_calendar_router_key( '/a/' ), extrachill_events_calendar_router_key( '/a/' ), 'The key is stable per URL.' );
		$this->assertNotSame( extrachill_events_calendar_router_key( '/a/' ), extrachill_events_calendar_router_key( '/b/' ), 'The key differs per URL.' );
	}

	public function test_calendar_becomes_a_router_region_with_results_keyed_per_url(): void {
		// Enough days for a second page, and a past show for the past link.
		for ( $day = 1; $day <= 12; $day++ ) {
			$this->create_event( array( 'post_title' => "Show {$day}" ), "+{$day} days" );
			$this->create_event( array( 'post_title' => "Late show {$day}" ), "+{$day} days" );
		}
		$this->create_event( array( 'post_title' => 'Old show' ), '-3 days' );
		$url = home_url( '/' );
		$this->go_to( $url );
		$calendar = do_blocks( self::CALENDAR );
		$this->assertStringNotContainsString( 'data-wp-router-region', $calendar, 'A calendar outside discovery and Near Me is not routed.' );
		$this->assertSame( array(), $this->enqueued_modules() );

		// The browser owns this getter. Setting it here shows core processed the region's directives.
		wp_interactivity_state( EXTRACHILL_EVENTS_STORE, array( 'calendarBusy' => true ) );
		$region = extrachill_events_calendar_router_region( $calendar );
		$key    = extrachill_events_calendar_router_key( $this->uri( $url ) );

		$this->assertStringStartsWith( '<div class="extrachill-events-calendar-region" data-wp-interactive="extrachill/events" data-wp-router-region="extrachill-events/calendar" data-wp-watch="callbacks.syncCalendarRegion">', $region );
		$root = $this->tag( $region, 'data-machine-events-calendar' );
		$this->assertSame( 'state.calendarBusy', $root->get_attribute( 'data-wp-bind--aria-busy' ) );
		$this->assertSame( 'true', $root->get_attribute( 'aria-busy' ), 'Core processes the region markup.' );
		$this->assertNull( $root->get_attribute( 'data-wp-key' ), 'The calendar root is patched in place.' );
		foreach ( array( 'content', 'results-counter', 'pagination', 'past-navigation' ) as $part ) {
			$this->assertSame( "{$key}:data-machine-events-{$part}", $this->tag( $region, 'data-machine-events-' . $part )->get_attribute( 'data-wp-key' ), $part );
		}
		$content = $this->tag( $region, 'data-machine-events-content' );
		$this->assertSame( 'state.calendarLoading', $content->get_attribute( 'data-wp-class--loading' ) );
		$this->assertFalse( $content->has_class( 'loading' ), 'Results are not loading on the first paint.' );

		$this->assertSame( array( 'extrachill-events/calendar-router' ), $this->enqueued_modules() );
		$this->assert_router_piece();
		$state = $this->events_state();
		$this->assertFalse( $state['calendarLoading'] );
		$this->assertSame( $key, $state['calendarKey'] );
	}

	public function test_markup_without_a_calendar_is_untouched(): void {
		$this->assertSame( '<p>No calendar</p>', extrachill_events_calendar_router_region( '<p>No calendar</p>' ) );
		$this->assertSame( array(), $this->enqueued_modules() );
	}

	public function test_discovery_header_region(): void {
		$header = extrachill_events_discovery_header_region( '<h1 class="page-title" data-wp-text="state.calendarKey"></h1>' );

		$this->assertStringStartsWith( '<div class="extrachill-events-discovery-header" data-wp-interactive="extrachill/events" data-wp-router-region="extrachill-events/discovery-header">', $header );
		$this->assertStringContainsString( '>' . $this->events_state()['calendarKey'] . '</h1>', $header, 'Core processes the header markup.' );
		$this->assertSame( array( 'extrachill-events/calendar-router' ), $this->enqueued_modules() );
	}

	/** The render_block filter routes one calendar per process, so its cases share the one page that uses it. */
	public function test_discovery_page_routes_its_header_tabs_and_first_calendar(): void {
		global $wp_rewrite;
		$wp_rewrite->set_permalink_structure( '/%postname%/' );
		get_taxonomy( 'location' )->add_rewrite_rules();
		extrachill_events_discovery_rewrite_rules();
		flush_rewrite_rules( false );
		$this->use_theme_chrome();
		$austin = $this->create_city( 'Austin', 'Texas' );
		$this->create_event( array( 'post_title' => 'Jazz night' ), 'today', array( 'location' => $austin ) );
		$city = trailingslashit( get_term_link( $austin, 'location' ) );
		$url  = $city . 'tonight/?event_search=jazz';
		$this->go_to( $url );
		$this->assertTrue( extrachill_events_is_discovery_page() );
		$this->assertSame( $austin, get_queried_object_id() );

		$this->assertSame( 10, has_filter( 'render_block', 'extrachill_events_calendar_router_render_block' ) );
		$other = '<div class="data-machine-events-calendar"></div>';
		$this->assertSame( $other, extrachill_events_calendar_router_render_block( $other, array( 'blockName' => 'core/paragraph' ) ), 'Other blocks are untouched.' );

		$page = $this->render_page( 'extrachill_template_archive' );

		$start = strpos( $page, '<div class="extrachill-events-discovery-header" data-wp-interactive="extrachill/events" data-wp-router-region="extrachill-events/discovery-header">' );
		$end   = strpos( $page, '<div class="extrachill-events-calendar-region" data-wp-interactive="extrachill/events" data-wp-router-region="extrachill-events/calendar"' );
		$this->assertIsInt( $start, 'The header is a router region.' );
		$this->assertIsInt( $end, 'The calendar is a router region.' );
		$this->assertGreaterThan( $start, $end );
		$header = substr( $page, $start, $end - $start );
		$this->assertStringContainsString( '<h1 class="page-title">Live Music in Austin Tonight</h1>', $header );
		$this->assertStringContainsString( '<li class="active"><a href="' . $city . 'tonight/?event_search=jazz" data-scope="tonight" aria-current="page" data-wp-on--click="actions.navigateScope">Tonight</a></li>', $header, 'The active tab is a routed link that keeps the filters.' );
		$this->assertStringContainsString( '<a href="' . $city . 'this-weekend/?event_search=jazz" data-scope="this-weekend" data-wp-on--click="actions.navigateScope">', $header );
		$this->assertStringContainsString( '<a href="' . $city . '?event_search=jazz" data-scope="">All Shows</a>', $header, 'All Shows stays a full page load.' );

		$key = extrachill_events_calendar_router_key( $this->uri( $url ) );
		$this->assertSame( $key . ':data-machine-events-content', $this->tag( $page, 'data-machine-events-content' )->get_attribute( 'data-wp-key' ) );
		$this->assertSame( $key, $this->events_state()['calendarKey'] );
		$this->assert_router_piece( $page );
		$this->assert_no_classic_scripts();

		$second = do_blocks( self::CALENDAR );
		$this->tag( $second, 'data-machine-events-calendar' );
		$this->assertStringNotContainsString( 'data-wp-router-region', $second, 'Only the first calendar on a page becomes the region.' );
	}

	public function test_near_me_locates_the_visitor_on_hydration(): void {
		$page_id = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_name'    => 'near-me',
				'post_title'   => 'Near Me',
				'post_content' => '',
			)
		);
		$city    = $this->create_city( 'Austin', 'Texas' );
		update_term_meta( $city, '_location_coordinates', '30.2672,-97.7431' );
		$this->create_event( array(), '+2 days', array( 'location' => $city ) );
		$this->go_to( home_url( '/?page_id=' . $page_id ) );
		$this->assertTrue( extrachill_events_is_near_me_page() );
		$this->capture( static fn() => do_action( 'wp_enqueue_scripts' ) );
		$html = apply_filters( 'the_content', get_the_content( null, false, $page_id ) );

		$region = $this->tag( $html, 'near-me-location' );
		$this->assertSame( 'extrachill/events', $region->get_attribute( 'data-wp-interactive' ) );
		$this->assertSame( 'extrachill-events/near-me', $region->get_attribute( 'data-wp-router-region' ) );
		$this->assertSame( 'callbacks.initNearMe', $region->get_attribute( 'data-wp-init' ) );
		$this->assertStringContainsString( 'display:flex', (string) $this->tag( $html, 'near-me-loading' )->get_attribute( 'style' ), 'The first paint shows the location step.' );
		$this->assertTrue( $this->events_state()['nearMe']['pending'] );
		$this->assertContains( 'extrachill-events/near-me-location', $this->enqueued_modules() );
		$this->assertContains( 'extrachill-events/calendar-router', $this->enqueued_modules() );
		$this->assert_piece_printed( 'near-me-location' );
		$this->assertTrue( wp_style_is( 'extrachill-events-near-me' ) );
		$this->assert_no_classic_scripts();

		$this->go_to( home_url( '/?page_id=' . $page_id . '&lat=30.26&lng=-97.74' ) );
		$html = apply_filters( 'the_content', get_the_content( null, false, $page_id ) );
		$this->assertSame( 'extrachill-events/near-me', $this->tag( $html, 'near-me-location' )->get_attribute( 'data-wp-router-region' ) );
		$this->assertStringContainsString( 'display:none', (string) $this->tag( $html, 'near-me-detect' )->get_attribute( 'style' ), 'A located URL hides the location step.' );
	}
}
