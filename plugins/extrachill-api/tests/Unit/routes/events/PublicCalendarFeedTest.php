<?php
/**
 * Tests for the public calendar feed over real events.
 *
 * @package ExtraChill\API\Tests
 */

use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once WP_PLUGIN_DIR . '/extrachill-events/tests/Support/EventsSiteFixtures.php';

/** Requests /extrachill/v1/events/calendar on the Events site through Data Machine Events. */
class PublicCalendarFeedTest extends WP_UnitTestCase {

	use EventsSiteFixtures {
		set_up as private enter_events_site;
		tear_down as private leave_events_site;
	}

	private const ROUTE     = '/extrachill/v1/events/calendar';
	private const DELEGATE  = 'data-machine-events/get-calendar-page';
	private const LISTING   = 'https://venue.example/calendar/jam/';
	private const TICKETS   = 'https://venue.example/box-office/jam/';
	private const AFFILIATE = 'https://ticketmaster.evyy.net/c/1191134/264167/4272?u=https%3A%2F%2Fwww.ticketmaster.com%2Fevent%2FZ7r9jZ1A7JFo-';

	/** Inputs Data Machine Events' calendar ability received. */
	private array $delegate_inputs = array();

	/** Request counts by limiter key, without the window start. */
	private array $admissions = array();

	/** Limiter store calls. */
	private int $limiter_calls = 0;

	/** Seconds left in the window at the last limiter call. */
	private int $window_ttl = 0;

	private array $original_server;
	private int $event_type;
	private int $city;

	/** Watch the delegated ability and count admissions in memory; the default store needs an object cache. */
	public function set_up(): void {
		$this->enter_events_site();
		$this->original_server  = $_SERVER;
		$_SERVER['REMOTE_ADDR'] = '192.0.2.1';
		$this->event_type       = $this->create_term( 'event_type', 'Open Mic' );
		$this->city             = $this->create_city( 'Charleston' );

		add_action(
			'wp_before_execute_ability',
			function ( $name, $input ) {
				if ( self::DELEGATE === $name ) {
					$this->delegate_inputs[] = $input;
				}
			},
			10,
			2
		);
		add_filter(
			'extrachill_rate_limit_store',
			fn() => function ( string $key, int $ttl ): int {
				// Drop the window start, so a test that crosses a minute keeps one window.
				list( $id, $window ) = explode( ':', $key );
				$this->assertSame( '60', $window, 'The limiter window must be one minute.' );
				++$this->limiter_calls;
				$this->window_ttl        = $ttl;
				$this->admissions[ $id ] = 1 + ( $this->admissions[ $id ] ?? 0 );
				return $this->admissions[ $id ];
			}
		);
	}

	public function tear_down(): void {
		$_SERVER = $this->original_server;
		$this->leave_events_site();
	}

	/** The route and the ability both declare the optional filters. */
	public function test_route_and_ability_declare_the_filters(): void {
		$args   = rest_get_server()->get_routes()[ self::ROUTE ][0]['args'];
		$schema = wp_get_ability( 'extrachill/events-calendar' )->get_input_schema();

		$this->assertSame( 'string', $args['event_type']['type'] );
		$this->assertFalse( $args['event_type']['required'] );
		$this->assertSame( 'string', $schema['properties']['event_type']['type'] );
		$this->assertSame( 'string', $args['date_start']['type'] );
		$this->assertSame( 'string', $args['date_end']['type'] );
	}

	/** Slugs reach Data Machine Events as term IDs, and only matching events come back. */
	public function test_slugs_filter_the_calendar_by_term(): void {
		$listed = $this->create_listing( 'Open Jam' );
		$this->create_event( array( 'post_title' => 'Untagged' ), '+3 days' );

		$response = $this->get(
			array(
				'event_type' => 'open-mic',
				'location'   => 'charleston',
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'Cache-Control' => 'public, max-age=300' ), $response->get_headers() );
		$this->assertSame(
			array(
				'location'   => array( $this->city ),
				'event_type' => array( $this->event_type ),
			),
			$this->delegate_inputs[0]['tax_filter']
		);
		$this->assertSame( array( $listed ), array_keys( $this->events( $response ) ) );
	}

	/** The original listing is attributed, or null when there is none, and never replaces the ticket URL. */
	public function test_events_carry_their_original_listing(): void {
		$listed   = $this->create_listing( 'Open Jam' );
		$unlisted = $this->create_listing( 'Unattributed Jam', self::TICKETS, '' );

		$events = $this->events( $this->get() );

		$this->assertSame(
			array(
				'url'  => self::LISTING,
				'name' => 'Example Venue',
			),
			$events[ $listed ]['source']
		);
		$this->assertSame( self::TICKETS, $events[ $listed ]['ticket_url'] );
		$this->assertArrayHasKey( 'source', $events[ $unlisted ] );
		$this->assertNull( $events[ $unlisted ]['source'] );
	}

	/** An omitted slug adds no filter. */
	public function test_omitted_slug_adds_no_filter(): void {
		$this->get();

		$this->assertCount( 1, $this->delegate_inputs );
		$this->assertArrayNotHasKey( 'tax_filter', $this->delegate_inputs[0] );
	}

	/** An unknown slug fails instead of returning the whole calendar (extrachill#2097). */
	public function test_unknown_slug_is_a_client_error(): void {
		$response = $this->get( array( 'event_type' => 'not-a-term' ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'invalid_event_type', $response->get_data()['code'] );
		$this->assertSame( array(), $this->delegate_inputs );
	}

	/** The date range reaches Data Machine Events and limits the events. */
	public function test_date_range_is_forwarded(): void {
		$inside = $this->create_event( array( 'post_title' => 'Inside' ), '+5 days' );
		$this->create_event( array( 'post_title' => 'Outside' ), '+20 days' );
		$range = array(
			'date_start' => current_datetime()->modify( '+4 days' )->format( 'Y-m-d' ),
			'date_end'   => current_datetime()->modify( '+8 days' )->format( 'Y-m-d' ),
		);

		$response = $this->get( $range );

		$this->assertSame( $range, array_intersect_key( $this->delegate_inputs[0], $range ) );
		$this->assertSame( array( $inside ), array_keys( $this->events( $response ) ) );
	}

	/** An affiliate ticket URL is withheld behind a reference; attribution stays. */
	public function test_affiliate_tickets_are_gated(): void {
		$affiliate = $this->create_listing( 'Affiliate Jam', self::AFFILIATE );
		$direct    = $this->create_listing( 'Direct Jam' );

		$response = $this->get( array( 'event_type' => 'open-mic' ) );
		$events   = $this->events( $response );

		$this->assertSame( self::LISTING, $events[ $affiliate ]['source']['url'] );
		$this->assertArrayHasKey( 'ticket_url', $events[ $affiliate ] );
		$this->assertNull( $events[ $affiliate ]['ticket_url'] );
		$this->assertSame( $affiliate, $events[ $affiliate ]['ticket_ref'] );
		$this->assertStringNotContainsString( 'evyy.net', (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( self::TICKETS, $events[ $direct ]['ticket_url'] );
	}

	/** Anonymous reads share a per-IP limit across pages and methods; members and other IPs are unaffected. */
	public function test_anonymous_reads_are_limited_per_ip(): void {
		$head = $this->get( array(), 'HEAD' );
		$this->assertSame( 200, $head->get_status() );
		$this->assertSame( array(), $head->get_headers(), 'HEAD must not receive the public cache header.' );

		for ( $i = 1; $i < 120; ++$i ) {
			$this->assertSame( 200, $this->get()->get_status(), 'The first 120 anonymous requests must succeed.' );
		}

		$this->delegate_inputs = array();
		$limited               = $this->get( array( 'page' => 2 ) );
		$this->assertSame( 429, $limited->get_status(), 'Changing the page must not bypass the limit.' );
		$this->assertSame( 'public_read_rate_limited', $limited->get_data()['code'] );
		$this->assertEquals(
			array(
				'Retry-After'   => (string) $this->window_ttl,
				'Cache-Control' => 'no-store',
			),
			$limited->get_headers()
		);
		$this->assertSame( array(), $this->delegate_inputs, 'A blocked request must not run the calendar.' );
		$this->assertSame( 429, $this->get( array(), 'HEAD' )->get_status(), 'HEAD must not bypass the limit.' );

		$calls = $this->limiter_calls;
		$block = rest_do_request( new WP_REST_Request( 'GET', '/datamachine/v1/events/calendar' ) );
		$this->assertSame( 200, $block->get_status(), 'The calendar block endpoint is not limited by this feed.' );

		wp_set_current_user( $this->create_user() );
		$member = $this->get();
		$this->assertSame( 200, $member->get_status() );
		$this->assertSame( array(), $member->get_headers() );
		$this->assertSame( $calls, $this->limiter_calls, 'Members must not consult the limiter.' );

		wp_set_current_user( 0 );
		$_SERVER['REMOTE_ADDR'] = '192.0.2.2';
		$this->assertSame( 200, $this->get()->get_status(), 'Another IP has its own quota.' );
	}

	/** Request the feed. */
	private function get( array $query = array(), string $method = 'GET' ): WP_REST_Response {
		$request = new WP_REST_Request( $method, self::ROUTE );
		$request->set_query_params( $query );
		return rest_do_request( $request );
	}

	/** Events in a response, by ID. */
	private function events( WP_REST_Response $response ): array {
		return array_column( array_merge( array(), ...array_column( $response->get_data()['dates'], 'events' ) ), null, 'id' );
	}

	/** Create an open mic in Charleston imported from a venue's own listing. */
	private function create_listing( string $title, string $ticket_url = self::TICKETS, string $source_url = self::LISTING ): int {
		$block = serialize_block(
			array(
				'blockName'    => 'data-machine-events/event-details',
				'attrs'        => array(
					'startDate' => current_datetime()->modify( '+3 days' )->format( 'Y-m-d' ),
					'startTime' => '19:00:00',
					'organizer' => 'Example Venue',
					'ticketUrl' => $ticket_url,
				),
				'innerContent' => array(),
			)
		);
		return $this->create_event(
			array(
				'post_title'   => $title,
				'post_content' => wp_slash( $block ),
				'meta_input'   => array( '_datamachine_event_source_url' => $source_url ),
			),
			'',
			array(
				'event_type' => $this->event_type,
				'location'   => $this->city,
			)
		);
	}
}
