<?php
/**
 * extrachill/events-calendar honors or rejects every input (extrachill#2097).
 *
 * Pure-PHP: the delegate get-calendar-page ability is a recording double, so
 * these tests pin exactly what the adapter forwards. Real-registry schema
 * validation lives in EventsCalendarInputSchemaManagedTest.
 *
 * @package ExtraChillEvents\Tests
 */

// phpcs:disable -- Isolated WordPress test doubles.

namespace DataMachineEvents\Api\Controllers {
	if ( ! class_exists( Calendar::class ) ) {
		/** Serializer double; the delegate double returns no events. */
		class Calendar {
			public function serialize_contract_occurrence( array $event ): array {
				return $event;
			}
		}
	}
}

namespace {

use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'absint' ) ) {
	function absint( $value ) {
		return abs( (int) $value );
	}
}
if ( ! function_exists( 'wp_register_ability' ) ) {
	function wp_register_ability( $name, $args ) {
		$GLOBALS['ec_calendar_test']['registered'][ $name ] = $args;
		return true;
	}
}
if ( ! function_exists( 'get_term_by' ) ) {
	function get_term_by( $field, $value, $taxonomy ) {
		$term_id = $GLOBALS['ec_calendar_test']['terms'][ $taxonomy ][ $value ] ?? null;
		if ( 'slug' !== $field || null === $term_id ) {
			return false;
		}
		return (object) array(
			'term_id'  => $term_id,
			'slug'     => $value,
			'taxonomy' => $taxonomy,
		);
	}
}

require_once dirname( __DIR__, 3 ) . '/inc/Abilities/events-calendar.php';

/** Recording double for data-machine-events/get-calendar-page. */
final class EventsCalendarDelegateDouble {
	/** @var array[] */
	public array $calls = array();

	public function execute( array $input ): array {
		$this->calls[] = $input;
		return array(
			'paged_date_groups' => array(),
			'total_event_count' => 0,
			'current_page'      => 1,
			'max_pages'         => 1,
		);
	}
}

final class EventsCalendarAbilityTest extends TestCase {

	private EventsCalendarDelegateDouble $delegate;

	protected function setUp(): void {
		parent::setUp();
		$this->delegate                    = new EventsCalendarDelegateDouble();
		$delegate                          = $this->delegate;
		$GLOBALS['ec_calendar_test']       = array(
			'registered' => array(),
			'terms'      => array(
				'venue'      => array( 'lo-fi-brewing' => 101 ),
				'promoter'   => array( 'holy-city-shows' => 202 ),
				'location'   => array( 'charleston' => 303 ),
				'event_type' => array( 'live-music' => 404 ),
			),
		);
		$GLOBALS['ec_test_ability_resolver'] = static function ( $name ) use ( $delegate ) {
			return 'data-machine-events/get-calendar-page' === $name ? $delegate : null;
		};
	}

	protected function tearDown(): void {
		unset( $GLOBALS['ec_calendar_test'], $GLOBALS['ec_test_ability_resolver'] );
		parent::tearDown();
	}

	public function test_input_schema_rejects_unknown_keys(): void {
		$schema = $this->input_schema();

		$this->assertFalse( $schema['additionalProperties'] );
		$this->assertArrayNotHasKey( 'foo', $schema['properties'] );
	}

	public function test_input_schema_declares_pattern_validated_date_range(): void {
		$properties = $this->input_schema()['properties'];

		foreach ( array( 'date_start', 'date_end' ) as $key ) {
			$this->assertArrayHasKey( $key, $properties );
			$this->assertSame( 'string', $properties[ $key ]['type'] );
			$pattern = '/' . $properties[ $key ]['pattern'] . '/';
			$this->assertSame( 1, preg_match( $pattern, '2026-07-04' ) );
			$this->assertSame( 0, preg_match( $pattern, '2026-7-4' ) );
			$this->assertSame( 0, preg_match( $pattern, '2026-13-01' ) );
			$this->assertSame( 0, preg_match( $pattern, 'next week' ) );
		}
	}

	public function test_date_range_is_passed_through_to_delegate(): void {
		$result = extrachill_events_ability_calendar(
			array(
				'month'      => '2026-07',
				'date_start' => '2026-07-04',
				'date_end'   => '2026-07-06',
			)
		);

		$this->assertIsArray( $result );
		$this->assertCount( 1, $this->delegate->calls );
		$call = $this->delegate->calls[0];
		$this->assertSame( '2026-07-04', $call['date_start'] );
		$this->assertSame( '2026-07-06', $call['date_end'] );
		$this->assertSame( '2026-07', $call['month'] );
	}

	public function test_absent_date_range_is_not_forwarded(): void {
		extrachill_events_ability_calendar( array( 'search' => 'Lotus' ) );

		$this->assertArrayNotHasKey( 'date_start', $this->delegate->calls[0] );
		$this->assertArrayNotHasKey( 'date_end', $this->delegate->calls[0] );
		$this->assertSame( 'Lotus', $this->delegate->calls[0]['event_search'] );
	}

	public function test_impossible_date_is_rejected(): void {
		$result = extrachill_events_ability_calendar( array( 'date_start' => '2026-02-31' ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'invalid_date_start', $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
		$this->assertSame( array(), $this->delegate->calls );
	}

	public function test_inverted_date_range_is_rejected(): void {
		$result = extrachill_events_ability_calendar(
			array(
				'date_start' => '2026-07-10',
				'date_end'   => '2026-07-01',
			)
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'invalid_date_range', $result->get_error_code() );
		$this->assertSame( array(), $this->delegate->calls );
	}

	public function test_input_schema_declares_single_date_filter(): void {
		$property = $this->input_schema()['properties']['date'];

		$this->assertSame( 'string', $property['type'] );
		$pattern = '/' . $property['pattern'] . '/';
		$this->assertSame( 1, preg_match( $pattern, '2026-12-04' ) );
		$this->assertSame( 0, preg_match( $pattern, '2026-12' ) );
	}

	public function test_single_date_maps_to_one_day_range(): void {
		$result = extrachill_events_ability_calendar(
			array(
				'date'     => '2026-12-04',
				'location' => 'charleston',
			)
		);

		$this->assertIsArray( $result );
		$call = $this->delegate->calls[0];
		$this->assertSame( '2026-12-04', $call['date_start'] );
		$this->assertSame( '2026-12-04', $call['date_end'] );
		$this->assertArrayNotHasKey( 'date', $call );
		$this->assertSame( array( 'location' => array( 303 ) ), $call['tax_filter'] );
	}

	public function test_invalid_single_date_is_rejected(): void {
		$result = extrachill_events_ability_calendar( array( 'date' => '2026-02-30' ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'invalid_date', $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
		$this->assertSame( array(), $this->delegate->calls );
	}

	/**
	 * @dataProvider range_keys
	 */
	public function test_single_date_combined_with_range_is_rejected( string $range_key ): void {
		$result = extrachill_events_ability_calendar(
			array(
				'date'     => '2026-12-04',
				$range_key => '2026-12-04',
			)
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'invalid_date_combination', $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
		$this->assertSame( array(), $this->delegate->calls );
	}

	public function range_keys(): array {
		return array(
			'date_start' => array( 'date_start' ),
			'date_end'   => array( 'date_end' ),
		);
	}

	public function test_venue_id_needs_no_venue_manager_authorization(): void {
		extrachill_events_register_calendar_ability();
		$definition = $GLOBALS['ec_calendar_test']['registered']['extrachill/events-calendar'];

		// Public read: the permission callback must not consult venue access (extrachill#2189).
		$this->assertSame( '__return_true', $definition['permission_callback'] );
		$this->assertFalse( function_exists( 'extrachill_events_can_run_calendar' ) );

		$result = extrachill_events_ability_calendar(
			array(
				'search'   => 'Susto',
				'venue_id' => 2,
			)
		);

		$this->assertIsArray( $result );
		$this->assertSame( array( 'venue' => array( 2 ) ), $this->delegate->calls[0]['tax_filter'] );
	}

	/**
	 * @dataProvider slug_params
	 */
	public function test_unknown_slug_returns_error_instead_of_whole_calendar( string $param ): void {
		$result = extrachill_events_ability_calendar( array( $param => 'no-such-slug' ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'invalid_' . $param, $result->get_error_code() );
		$this->assertStringContainsString( 'no-such-slug', $result->get_error_message() );
		$data = $result->get_error_data();
		$this->assertSame( 400, $data['status'] );
		$this->assertSame( 'no-such-slug', $data['slug'] );
		$this->assertSame( array(), $this->delegate->calls, 'The delegate must not run an unfiltered query.' );
	}

	/**
	 * @dataProvider slug_params
	 */
	public function test_known_slug_still_filters( string $param, string $slug, int $term_id ): void {
		$result = extrachill_events_ability_calendar( array( $param => $slug ) );

		$this->assertIsArray( $result );
		$this->assertSame( array( $param => array( $term_id ) ), $this->delegate->calls[0]['tax_filter'] );
	}

	public function test_known_and_unknown_slug_together_still_errors(): void {
		$result = extrachill_events_ability_calendar(
			array(
				'venue'    => 'lo-fi-brewing',
				'promoter' => 'nobody',
			)
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'invalid_promoter', $result->get_error_code() );
		$this->assertSame( array(), $this->delegate->calls );
	}

	public function slug_params(): array {
		return array(
			'venue'      => array( 'venue', 'lo-fi-brewing', 101 ),
			'promoter'   => array( 'promoter', 'holy-city-shows', 202 ),
			'location'   => array( 'location', 'charleston', 303 ),
			'event_type' => array( 'event_type', 'live-music', 404 ),
		);
	}

	private function input_schema(): array {
		extrachill_events_register_calendar_ability();
		return $GLOBALS['ec_calendar_test']['registered']['extrachill/events-calendar']['input_schema'];
	}
}
}
