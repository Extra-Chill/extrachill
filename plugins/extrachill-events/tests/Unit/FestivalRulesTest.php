<?php
/**
 * Festival names, venue splitting and import matching with Data Machine Events active.
 *
 * @package ExtraChillEvents\Tests
 */

use DataMachineEvents\Abilities\UpcomingCountAbilities;
use DataMachineEvents\Core\EventDatesTable;
use DataMachineEvents\Core\EventTermContributions;
use DataMachineEvents\Core\Venue_Taxonomy;
use ExtraChillEvents\Tests\Support\FestivalRulesFixtures;
use const DataMachineEvents\Core\EVENT_TICKET_URL_META_KEY;

require_once dirname( __DIR__ ) . '/Support/FestivalRulesFixtures.php';

/** Ported from Data Machine Events (data-machine#4556), against the strategy and filters of this plugin. */
final class FestivalRulesTest extends WP_UnitTestCase {
	use FestivalRulesFixtures {
		set_up as private enter_festival_site;
	}

	private const LOCATION = array(
		'city'  => 'Charleston',
		'state' => 'SC',
	);

	private int $venue;
	private int $festival;

	/** A festival event known only by its title. */
	public function set_up(): void {
		$this->enter_festival_site();
		$this->venue    = $this->make_venue( 'The Royal American' );
		$this->festival = $this->make_event( '6th Annual Boogieman Halloween Festival', $this->venue, '', '10-30 13:00:00' );
	}

	/** Ask the festival strategy alone. */
	private function check( string $title, array $context ): ?array {
		return ExtraChill_Events_Festival_Duplicate_Strategy::check(
			array(
				'title'   => $title,
				'context' => $context + array( 'startDate' => $this->year . '-10-30 19:00:00' ),
			)
		);
	}

	/** Split a venue name through the public filter. */
	private function split( string $name, array $location = self::LOCATION ): array {
		$parsed = EventTermContributions::parseVenueName( $name, $location );
		return array( $parsed['venue'], $parsed['terms']['festival'] ?? array() );
	}

	/** Callbacks of a hook as names. */
	private function callbacks( string $hook ): array {
		$names = array();
		foreach ( $GLOBALS['wp_filter'][ $hook ]->callbacks as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( is_array( $callback['function'] ) ) {
					$names[] = ( is_object( $callback['function'][0] ) ? get_class( $callback['function'][0] ) : $callback['function'][0] ) . '::' . $callback['function'][1];
				}
			}
		}
		return $names;
	}

	/** The defaults are gone and each replacement is registered once, however often the takeover runs. */
	public function test_this_plugin_owns_the_festival_callbacks(): void {
		ExtraChill_Events_Festivals::take_over();
		$owned = array(
			'datamachine_duplicate_strategies'            => 'ExtraChill_Events_Festival_Duplicate_Strategy::add_strategy',
			'data_machine_events_parse_venue_name'        => 'ExtraChill_Events_Festivals::parse_venue_name',
			'data_machine_events_multi_valued_taxonomies' => 'ExtraChill_Events_Festivals::multi_valued_taxonomies',
			'data_machine_events_term_checks'             => 'ExtraChill_Events_Festivals::term_checks',
		);
		foreach ( $owned as $hook => $callback ) {
			$callbacks = $this->callbacks( $hook );
			$this->assertCount( 1, array_keys( $callbacks, $callback, true ), $hook );
			$this->assertSame( array(), preg_grep( '/FestivalTermDefaults/', $callbacks ), $hook );
		}
		$this->assertSame( array( 'artist', 'festival' ), EventTermContributions::multiValuedTaxonomies() );
		$this->assertContains( 'festival', UpcomingCountAbilities::countableTaxonomies() );
		$checks = apply_filters( 'data_machine_events_term_checks', array() );
		$this->assertCount( 1, $checks );
		$this->assertInstanceOf( ExtraChill_Events_Festival_Term_Check::class, $checks[0] );
		$this->assertNotFalse( has_action( 'plugins_loaded', array( ExtraChill_Events_Festivals::class, 'take_over' ) ) );
	}

	/** Malformed values from other callbacks pass through for Data Machine Events to reject. */
	public function test_malformed_filter_values_pass_through(): void {
		foreach ( array( null, 'festival', array( 'venue' => 'Hall' ), array( 'venue' => 5, 'terms' => array() ) ) as $value ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Compact cases.
			$this->assertSame( $value, ExtraChill_Events_Festivals::parse_venue_name( $value, 'Hall', array() ) );
		}
		foreach ( array( null, 'festival' ) as $value ) {
			$this->assertSame( $value, ExtraChill_Events_Festivals::multi_valued_taxonomies( $value ) );
			$this->assertSame( $value, ExtraChill_Events_Festivals::term_checks( $value ) );
			$this->assertSame( $value, ExtraChill_Events_Festival_Duplicate_Strategy::add_strategy( $value ) );
		}
	}

	public function test_festival_venue_variants_resolve_without_creating_junk(): void {
		foreach ( array( ' @ ', ' at ', ' - ', ' — ' ) as $separator ) {
			$name = 'Boogieman Halloween Festival' . $separator . 'The Royal American';
			$this->assertSame( array( 'The Royal American', array( 'Boogieman Halloween Festival' ) ), $this->split( $name ) );
			$this->assertSame( $this->venue, (int) Venue_Taxonomy::find_or_create_venue( $name, self::LOCATION )['term_id'] );
			$this->assertEmpty( term_exists( $name, 'venue' ) );
		}
		$this->assertSame( array( 'Festival @ Unknown Venue', array() ), $this->split( 'Festival @ Unknown Venue' ) );
	}

	public function test_venue_names_containing_separators_keep_their_full_name(): void {
		$this->make_venue( 'Spa Beach Park at St. Pete Pier', '', 'Saint Petersburg', 'FL' );
		$location = array(
			'city'  => 'Saint Petersburg',
			'state' => 'FL',
		);
		foreach ( array( ' @ ', ' at ' ) as $separator ) {
			$this->assertSame(
				array( 'Spa Beach Park at St. Pete Pier', array( 'Florida Fin Fest' ) ),
				$this->split( 'Florida Fin Fest' . $separator . 'Spa Beach Park at St. Pete Pier', $location )
			);
		}
	}

	public function test_jazz_at_lincoln_center_stays_a_venue(): void {
		$this->create_term( 'festival', 'Jazz' );
		$location = array(
			'city'  => 'New York',
			'state' => 'NY',
		);
		$this->make_venue( 'Lincoln Center', '1 Lincoln Center Plaza', 'New York', 'NY' );
		// "at" is not a separator after an ordinary word, even for an unknown venue.
		$this->assertSame( array( 'Jazz At Lincoln Center', array() ), $this->split( 'Jazz At Lincoln Center', $location ) );

		$venue = $this->make_venue( 'Jazz At Lincoln Center', '10 Columbus Circle', 'New York', 'NY' );
		foreach ( array( 'Jazz At Lincoln Center', 'jazz at lincoln center', 'Jazz @ Lincoln Center' ) as $name ) {
			$this->assertSame( array( $name, array() ), $this->split( $name, $location ) );
		}
		$this->assertSame( $venue, (int) Venue_Taxonomy::resolve_venue_identity( 'Jazz At Lincoln Center', $location )['term_id'] );

		// The rule holds for distinctive prefixes too.
		$this->make_venue( 'Winter Jazz Fest at Lincoln Center', '2 Lincoln Center Plaza', 'New York', 'NY' );
		$this->assertSame( array( 'Winter Jazz Fest at Lincoln Center', array() ), $this->split( 'Winter Jazz Fest at Lincoln Center', $location ) );
	}

	/** A set sold through the festival's ticket link must not overwrite the festival event. */
	public function test_set_sharing_the_festival_ticket_url_adds_only_terms(): void {
		$ticket = 'https://tickets.example.com/boogieman';
		update_post_meta( $this->festival, EVENT_TICKET_URL_META_KEY, $ticket );
		wp_set_object_terms( $this->festival, 'Original Artist', 'artist' );
		$post  = get_post( $this->festival )->to_array();
		$dates = EventDatesTable::get( $this->festival );

		$result = $this->import(
			array(
				'title'       => 'The Saint Cecilia at Boogieman Halloween Festival — The Royal American, Charleston',
				'startDate'   => $this->year . '-10-30',
				'startTime'   => '19:00',
				'venue'       => 'Boogieman Halloween Festival @ The Royal American',
				'performer'   => 'The Saint Cecilia',
				'description' => 'Artist set description',
				'ticketUrl'   => $ticket,
			)
		);

		$this->assertSame( $this->festival, $result['data']['post_id'] ?? 0, (string) wp_json_encode( $result ) );
		$this->assertSame( $post, get_post( $this->festival )->to_array() );
		$this->assertEquals( $dates, EventDatesTable::get( $this->festival ) );
		$this->assertSame( $ticket, get_post_meta( $this->festival, EVENT_TICKET_URL_META_KEY, true ) );
		$this->assertSame( array( 'The Royal American' ), $this->names( $this->festival, 'venue' ) );
		$this->assertEqualsCanonicalizing( array( 'Original Artist', 'The Saint Cecilia' ), $this->names( $this->festival, 'artist' ) );
		$this->assertSame( array( 'Boogieman Halloween Festival' ), $this->names( $this->festival, 'festival' ) );
	}

	/** The strategy answers before the built-in one, which would match the ticket link. */
	public function test_strategy_runs_before_ticket_matching(): void {
		$strategies = apply_filters( 'datamachine_duplicate_strategies', array(), 'data_machine_events' );
		$ours       = array_values( array_filter( $strategies, static fn( array $strategy ): bool => ExtraChill_Events_Festival_Duplicate_Strategy::ID === $strategy['id'] ) );
		$this->assertCount( 1, $ours );
		$this->assertLessThan( 5, $ours[0]['priority'] );
		$this->assertSame( 'data_machine_events', $ours[0]['post_type'] );

		$result = wp_get_ability( 'datamachine/check-duplicate' )->execute(
			array(
				'title'     => 'The Saint Cecilia at Boogieman Halloween Festival',
				'post_type' => 'data_machine_events',
				'context'   => array(
					'venue_term_id' => $this->venue,
					'startDate'     => $this->year . '-10-30 19:00:00',
				),
			)
		);
		$this->assertSame( ExtraChill_Events_Festival_Duplicate_Strategy::ID, $result['strategy'] ?? '', (string) wp_json_encode( $result ) );
		$this->assertStringContainsString( 'festival_lineup', $result['reason'] );
	}

	public function test_venue_string_alone_supplies_festival_context(): void {
		$result = $this->check( 'The Saint Cecilia', array( 'venue' => 'Boogieman Halloween Festival @ The Royal American' ) );
		$this->assertSame( $this->festival, $result['match']['post_id'] ?? 0 );
		$this->assertSame( 'append_terms', $result['match']['merge_mode'] );
	}

	public function test_taxonomy_only_festival_context_matches(): void {
		$event  = $this->make_event( 'Winter Celebration', $this->venue, 'Snowman Winter Festival', '12-05 13:00:00' );
		$result = $this->check(
			'The Saint Cecilia',
			array(
				'festival'      => 'Snowman Winter Festival',
				'venue_term_id' => $this->venue,
				'startDate'     => $this->year . '-12-05 19:00:00',
			)
		);
		$this->assertSame( $event, $result['match']['post_id'] ?? 0 );
		$this->assertSame( array( 'festival' => array( 'Snowman Winter Festival' ) ), $result['match']['append_terms'] );
	}

	public function test_same_location_venue_matches_festival(): void {
		update_term_meta( $this->venue, '_venue_address', '970 Morrison Drive' );
		$alias  = $this->make_venue( 'Royal American Outdoor Stage', '970 Morrison Drive' );
		$result = $this->check( 'The Saint Cecilia at Boogieman Halloween Festival', array( 'venue_term_id' => $alias ) );
		$this->assertSame( $this->festival, $result['match']['post_id'] ?? 0 );
	}

	/** Sets and listings match only on the festival's date and in its city. */
	public function test_another_date_or_city_does_not_match(): void {
		$other = $this->make_venue( 'Another Venue', '', 'Seattle', 'WA' );
		foreach ( array( 'The Saint Cecilia at Boogieman Halloween Festival', 'Boogieman Halloween Festival 2027' ) as $title ) {
			$this->assertNotNull( $this->check( $title, array( 'venue_term_id' => $this->venue ) ) );
			$this->assertNull( $this->check( $title, array( 'venue_term_id' => $other ) ) );
			$this->assertNull(
				$this->check(
					$title,
					array(
						'venue_term_id' => $this->venue,
						'startDate'     => $this->year . '-10-31 19:00:00',
					)
				)
			);
		}
		$this->assertNull( $this->check( 'An Unrelated Band', array( 'venue_term_id' => $this->venue ) ) );
	}

	/** An unsettled venue, or two matching events, is left to the later strategies. */
	public function test_ambiguity_is_not_a_match(): void {
		$title = 'The Saint Cecilia at Boogieman Halloween Festival';
		$venue = array( 'venue' => 'The Royal American' );
		$this->assertNotNull( $this->check( $title, $venue + self::LOCATION ) );
		$conflict = array(
			'city'  => 'Seattle',
			'state' => 'WA',
		);
		$this->assertNull( $this->check( $title, $venue + $conflict ) );
		$this->make_event( 'Boogieman Halloween Festival: Late Night', $this->venue, '', '10-30 22:00:00' );
		$this->assertNull( $this->check( $title, $venue + self::LOCATION ) );
		$this->assertNull( $this->check( '', $venue ) );
		$this->assertNull( $this->check( $title, $venue + array( 'startDate' => '' ) ) );
	}

	/** A listing of the festival itself is an ordinary update, whatever its year, ordinal or time. */
	public function test_festival_listing_is_an_ordinary_update(): void {
		foreach ( array( '6th Annual Boogieman Halloween Festival', 'BOOGIEMAN Halloween Festival 2027' ) as $title ) {
			$result = $this->check( $title, array( 'venue_term_id' => $this->venue ) );
			$this->assertSame( $this->festival, $result['match']['post_id'] ?? 0, $title );
			$this->assertArrayNotHasKey( 'merge_mode', $result['match'], $title );
			$this->assertStringContainsString( 'festival_listing', $result['reason'] );
		}

		$result = $this->import(
			array(
				'title'       => 'Boogieman Halloween Festival 2027',
				'startDate'   => $this->year . '-10-30',
				'startTime'   => '19:00',
				'venue'       => 'The Royal American',
				'description' => 'Festival listing from an artist feed',
			)
		);
		$this->assertSame( $this->festival, $result['data']['post_id'] ?? 0, (string) wp_json_encode( $result ) );
		$this->assertSame( $this->year . '-10-30 19:00:00', EventDatesTable::get( $this->festival )->start_datetime );
	}

	public function test_festival_listing_matches_by_term_when_the_title_differs(): void {
		$event  = $this->make_event( 'Winter Celebration', $this->venue, 'Snowman Winter Festival', '12-05 13:00:00' );
		$result = $this->check(
			'Snowman Winter Festival 2027',
			array(
				'venue_term_id' => $this->venue,
				'startDate'     => $this->year . '-12-05 19:00:00',
			)
		);
		$this->assertSame( $event, $result['match']['post_id'] ?? 0 );
		$this->assertArrayNotHasKey( 'merge_mode', $result['match'] );
	}

	/** "Jazz" in a venue name or title says nothing about a festival called "Jazz". */
	public function test_generic_festival_word_creates_a_separate_event(): void {
		$lincoln  = $this->make_venue( 'Jazz At Lincoln Center', '10 Columbus Circle', 'New York', 'NY' );
		$existing = $this->make_event( 'Dan Nimmer Trio', $lincoln, 'Jazz', '12-10 19:00:00' );
		wp_set_object_terms( $existing, array( 'Dan Nimmer', 'Ruben Fox' ), 'artist' );
		$this->make_venue( 'Blue Note Jazz Club', '131 W. 3rd St', 'New York', 'NY' );

		$result = $this->import(
			array(
				'title'        => 'Chris Botti',
				'startDate'    => $this->year . '-12-10',
				'venue'        => 'Blue Note Jazz Club',
				'venueAddress' => '131 W. 3rd St',
				'venueCity'    => 'New York',
				'venueState'   => 'NY',
				'performer'    => 'Chris Botti',
			)
		);
		$this->assertSame( 'created', $result['data']['action'] ?? '', (string) wp_json_encode( $result ) );
		$this->assertNotSame( $existing, $result['data']['post_id'] );
		$this->assertSame( array( 'Blue Note Jazz Club' ), $this->names( $result['data']['post_id'], 'venue' ) );
		$this->assertEqualsCanonicalizing( array( 'Dan Nimmer', 'Ruben Fox' ), $this->names( $existing, 'artist' ) );
	}

	public function test_one_word_festival_merges_only_when_named_as_the_festival(): void {
		foreach ( array( 'SXSW', 'ADE', 'Ozzfest' ) as $index => $festival ) {
			$date    = '03-1' . $index;
			$event   = $this->make_event( 'Official Showcase', $this->venue, $festival, $date . ' 13:00:00' );
			$context = array( 'startDate' => $this->year . '-' . $date . ' 21:00:00' ) + self::LOCATION;
			$cases   = array(
				$context + array(
					'venue_term_id' => $this->venue,
					'festival'      => $festival,
				),
				$context + array( 'venue' => $festival . ' @ The Royal American' ),
				$context + array( 'venue' => $festival . ' at The Royal American' ),
			);
			foreach ( $cases as $case ) {
				$result = $this->check( 'The Saint Cecilia', $case );
				$this->assertSame( $event, $result['match']['post_id'] ?? 0, (string) wp_json_encode( $case ) );
				$this->assertSame( 'append_terms', $result['match']['merge_mode'] );
				$this->assertSame( array( 'festival' => array( $festival ) ), $result['match']['append_terms'] );
			}
		}
	}

	public function test_named_generic_festival_ignores_the_word_in_a_candidate_title(): void {
		$context = array(
			'venue_term_id' => $this->venue,
			'festival'      => 'Jazz',
			'startDate'     => $this->year . '-03-20 21:00:00',
		);
		$this->make_event( 'Early Jazz Quartet', $this->venue, '', '03-20 13:00:00' );
		$this->assertNull( $this->check( 'The Saint Cecilia', $context ) );
		// An untagged event titled as the festival itself still matches.
		$festival = $this->make_event( 'Jazz Festival 2027', $this->venue, '', '03-20 12:00:00' );
		$this->assertSame( $festival, $this->check( 'The Saint Cecilia', $context )['match']['post_id'] ?? 0 );
	}

	/** A festival read from the venue name is assigned; a configured one wins over it. */
	public function test_import_assigns_the_festival(): void {
		foreach ( array( '' => 'Example Festival', 'Configured Festival' => 'Configured Festival' ) as $configured => $expected ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Compact cases.
			$result = $this->import(
				array(
					'title'     => '' === $configured ? 'Example Concert' : 'Different Evening',
					'startDate' => $this->year . ( '' === $configured ? '-06-12' : '-07-14' ),
					'venue'     => 'Example Festival at The Royal American',
					'performer' => 'Example Performer',
				),
				array_filter(
					array(
						'explicit_terms'              => '' === $configured ? array() : array( 'festival' => array( $configured ) ),
						'taxonomy_festival_selection' => 'ai_decides',
					)
				)
			);
			$this->assertTrue( $result['success'] ?? false, (string) wp_json_encode( $result ) );
			$this->assertSame( array( $expected ), $this->names( $result['data']['post_id'], 'festival' ) );
			$this->assertSame( array( 'The Royal American' ), $this->names( $result['data']['post_id'], 'venue' ) );
		}
	}
}
