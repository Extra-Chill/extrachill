<?php
/**
 * Real-registry input validation for extrachill/events-calendar (extrachill#2097).
 *
 * Unknown keys used to be ignored, so `{search: "Lotus", foo: 1}` returned a
 * plausible calendar. These tests run the registered schema through the same
 * core validator WP_Ability::validate_input() uses, and execute the ability
 * through the registry for input that must fail before any query runs.
 *
 * @package ExtraChillEvents\Tests
 */

/** Covers schema-level rejection of input the calendar does not honor. */
final class EventsCalendarInputSchemaManagedTest extends WP_UnitTestCase {

	/** Known parameters, including the new date range, validate. */
	public function test_known_parameters_validate(): void {
		$this->assertTrue(
			$this->validate(
				array(
					'search'     => 'Lotus',
					'month'      => '2026-07',
					'date_start' => '2026-07-04',
					'date_end'   => '2026-07-06',
				)
			)
		);
	}

	/** An unknown key fails schema validation. */
	public function test_unknown_key_is_rejected_by_schema(): void {
		$this->assertWPError( $this->validate( array( 'search' => 'Lotus', 'foo' => 1 ) ) );
	}

	/** Executing with an unknown key returns a WP_Error, never a calendar. */
	public function test_unknown_key_is_rejected_by_execute(): void {
		$this->assertWPError( $this->ability()->execute( array( 'search' => 'Lotus', 'foo' => 1 ) ) );
	}

	/** Date range values must be YYYY-MM-DD. */
	public function test_malformed_dates_are_rejected_by_schema(): void {
		$this->assertWPError( $this->validate( array( 'date_start' => '7/4/2026' ) ) );
		$this->assertWPError( $this->validate( array( 'date_end' => '2026-07' ) ) );
	}

	/** The single-day filter validates as YYYY-MM-DD (extrachill#2189). */
	public function test_single_date_validates(): void {
		$this->assertTrue( $this->validate( array( 'date' => '2026-12-04' ) ) );
		$this->assertWPError( $this->validate( array( 'date' => '12/4/2026' ) ) );
	}

	/** A non-manager may filter the public listing by venue_id (extrachill#2189). */
	public function test_venue_id_is_permitted_for_non_manager(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertTrue( $this->ability()->check_permissions( array( 'venue_id' => 2 ) ) );
	}

	/** date combined with date_start errors instead of guessing a range. */
	public function test_single_date_with_range_returns_error(): void {
		$result = $this->ability()->execute(
			array(
				'date'       => '2026-12-04',
				'date_start' => '2026-12-01',
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'invalid_date_combination', $result->get_error_code() );
	}

	/** An unresolvable venue slug errors instead of returning the whole calendar. */
	public function test_unknown_venue_slug_returns_error(): void {
		$result = $this->ability()->execute( array( 'venue' => 'no-such-venue-2097' ) );

		$this->assertWPError( $result );
		$this->assertSame( 'invalid_venue', $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
	}

	/**
	 * Validate input the way WP_Ability::validate_input() does.
	 *
	 * @param array $input Ability input.
	 * @return true|WP_Error
	 */
	private function validate( array $input ) {
		return rest_validate_value_from_schema( $input, $this->ability()->get_input_schema(), 'input' );
	}

	/** Resolve the ability through the real registry. */
	private function ability(): WP_Ability {
		$ability = wp_get_ability( 'extrachill/events-calendar' );
		$this->assertInstanceOf( WP_Ability::class, $ability, 'extrachill/events-calendar must be registered.' );

		return $ability;
	}
}
