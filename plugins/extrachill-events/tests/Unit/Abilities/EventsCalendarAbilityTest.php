<?php
/**
 * extrachill/events-calendar honors or rejects every input (extrachill#2097).
 *
 * Runs the registered ability against real events through Data Machine Events'
 * get-calendar-page. Schema-level input rejection lives in
 * EventsCalendarInputSchemaManagedTest.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';

/** Calendar filters over events on real dates and terms. */
final class EventsCalendarAbilityTest extends WP_UnitTestCase {
	use EventsSiteFixtures {
		set_up as private enter_events_site;
	}

	/** @var array<string,int> Matching term IDs by taxonomy. */
	private array $terms = array();

	/** Month two months out, as YYYY-MM. */
	private string $month;

	/** One tagged show on the 4th, and untagged shows on the 6th and 20th. */
	public function set_up(): void {
		$this->enter_events_site();
		$this->month = current_datetime()->modify( 'first day of +2 months' )->format( 'Y-m' );
		$this->terms = array(
			'venue'      => $this->create_term( 'venue', 'Lo-Fi Brewing' ),
			'promoter'   => $this->create_term( 'promoter', 'Holy City Shows' ),
			'location'   => $this->create_city( 'Charleston' ),
			'event_type' => $this->create_term( 'event_type', 'Live Music' ),
		);
		$this->create_event( array( 'post_title' => 'Lotus Early' ), $this->month . '-04', $this->terms );
		$this->create_event( array( 'post_title' => 'Susto' ), $this->month . '-06' );
		$this->create_event( array( 'post_title' => 'Lotus Late' ), $this->month . '-20' );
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

	public function test_date_range_limits_the_month(): void {
		$range = array(
			'month'      => $this->month,
			'date_start' => $this->month . '-04',
			'date_end'   => $this->month . '-06',
		);

		$this->assertEqualsCanonicalizing( array( 'Lotus Early', 'Susto' ), $this->titles( $range ) );
		$this->assertEqualsCanonicalizing( array( 'Lotus Early', 'Susto', 'Lotus Late' ), $this->titles( array( 'month' => $this->month ) ) );
	}

	public function test_search_without_a_date_range_covers_every_date(): void {
		$this->assertSame( array( 'Lotus Early', 'Lotus Late' ), $this->titles( array( 'search' => 'Lotus' ) ) );
	}

	public function test_impossible_date_is_rejected(): void {
		$this->assert_rejected( 'invalid_date_start', array( 'date_start' => '2026-02-31' ) );
	}

	public function test_inverted_date_range_is_rejected(): void {
		$this->assert_rejected(
			'invalid_date_range',
			array(
				'date_start' => '2026-07-10',
				'date_end'   => '2026-07-01',
			)
		);
	}

	public function test_input_schema_declares_single_date_filter(): void {
		$property = $this->input_schema()['properties']['date'];

		$this->assertSame( 'string', $property['type'] );
		$pattern = '/' . $property['pattern'] . '/';
		$this->assertSame( 1, preg_match( $pattern, '2026-12-04' ) );
		$this->assertSame( 0, preg_match( $pattern, '2026-12' ) );
	}

	public function test_single_date_returns_only_that_day(): void {
		$this->create_event( array( 'post_title' => 'Elsewhere' ), $this->month . '-04' );

		$this->assertEqualsCanonicalizing( array( 'Lotus Early', 'Elsewhere' ), $this->titles( array( 'date' => $this->month . '-04' ) ) );
		$this->assertSame(
			array( 'Lotus Early' ),
			$this->titles(
				array(
					'date'     => $this->month . '-04',
					'location' => 'charleston',
				)
			)
		);
	}

	public function test_invalid_single_date_is_rejected(): void {
		$this->assert_rejected( 'invalid_date', array( 'date' => '2026-02-30' ) );
	}

	/**
	 * @dataProvider range_keys
	 */
	public function test_single_date_combined_with_range_is_rejected( string $range_key ): void {
		$this->assert_rejected(
			'invalid_date_combination',
			array(
				'date'     => '2026-12-04',
				$range_key => '2026-12-04',
			)
		);
	}

	public function range_keys(): array {
		return array(
			'date_start' => array( 'date_start' ),
			'date_end'   => array( 'date_end' ),
		);
	}

	/** Public read: a signed-out visitor may narrow the listing to one venue (extrachill#2189). */
	public function test_venue_id_needs_no_venue_manager_authorization(): void {
		$other = $this->create_term( 'venue', 'The Royal American' );
		$this->create_event( array( 'post_title' => 'Susto at the Royal' ), $this->month . '-08', array( 'venue' => $other ) );

		$this->assertSame( 0, get_current_user_id() );
		$this->assertSame(
			array( 'Susto at the Royal' ),
			$this->titles(
				array(
					'search'   => 'Susto',
					'venue_id' => $other,
				)
			)
		);
	}

	/**
	 * @dataProvider slug_params
	 */
	public function test_unknown_slug_returns_error_instead_of_whole_calendar( string $param ): void {
		$result = $this->assert_rejected( 'invalid_' . $param, array( $param => 'no-such-slug' ) );

		$this->assertStringContainsString( 'no-such-slug', $result->get_error_message() );
		$this->assertSame( 'no-such-slug', $result->get_error_data()['slug'] );
	}

	/**
	 * @dataProvider slug_params
	 */
	public function test_known_slug_still_filters( string $param, string $slug ): void {
		$this->assertSame( array( 'Lotus Early' ), $this->titles( array( $param => $slug ) ) );
	}

	public function test_known_and_unknown_slug_together_still_errors(): void {
		$this->assert_rejected(
			'invalid_promoter',
			array(
				'venue'    => 'lo-fi-brewing',
				'promoter' => 'nobody',
			)
		);
	}

	public function slug_params(): array {
		return array(
			'venue'      => array( 'venue', 'lo-fi-brewing' ),
			'promoter'   => array( 'promoter', 'holy-city-shows' ),
			'location'   => array( 'location', 'charleston' ),
			'event_type' => array( 'event_type', 'live-music' ),
		);
	}

	/** Titles the ability returns, in calendar order. */
	private function titles( array $input ): array {
		$result = wp_get_ability( 'extrachill/events-calendar' )->execute( $input );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$titles = array();
		foreach ( $result['dates'] as $day ) {
			$titles = array_merge( $titles, array_column( $day['events'], 'title' ) );
		}
		$this->assertSame( count( $titles ), $result['total'] );
		return $titles;
	}

	/** Assert the ability refuses the input with a 400 and returns no calendar. */
	private function assert_rejected( string $code, array $input ): WP_Error {
		$result = wp_get_ability( 'extrachill/events-calendar' )->execute( $input );
		$this->assertWPError( $result );
		$this->assertSame( $code, $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
		return $result;
	}

	/** Input schema of the registered ability. */
	private function input_schema(): array {
		return wp_get_ability( 'extrachill/events-calendar' )->get_input_schema();
	}
}
