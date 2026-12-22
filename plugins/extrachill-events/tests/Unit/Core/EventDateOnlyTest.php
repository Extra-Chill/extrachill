<?php
/**
 * Date-only event display tests (Extra-Chill/extrachill#2313).
 *
 * Date-only events (start date known, no start time) must render the date
 * with no time; a real midnight show (explicit 00:00, flag not set) keeps
 * 12:00 AM.
 *
 * @package ExtraChillEvents\Tests
 */

declare( strict_types=1 );

use DataMachineEvents\Core\EventDateOnly;
use ExtraChillEvents\Abilities\EventRoundupAbilities;
use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';

/** Verifies every surface reads the canonical date-only signal. */
final class EventDateOnlyTest extends WP_UnitTestCase {
	use EventsSiteFixtures;

	/** Create an event stored without a start time. */
	private function date_only_event(): int {
		$event_id = $this->create_event();
		EventDateOnly::mark( $event_id );
		return $event_id;
	}

	public function test_parsed_date_only_flag_suppresses_time(): void {
		$this->assertTrue( extrachill_events_is_date_only( array( 'dateOnly' => true ) ) );
		$date_only = array(
			'startDate' => '2026-10-03',
			'dateOnly'  => true,
		);
		$this->assertSame( '', extrachill_events_format_start_time( $date_only ) );

		$date_only['startTime'] = '00:00:00';
		$this->assertSame( '', extrachill_events_format_start_time( $date_only ), 'The flag wins over a stored midnight.' );
	}

	public function test_canonical_post_meta_signal_suppresses_time(): void {
		$event_id = $this->date_only_event();

		$this->assertTrue( extrachill_events_is_date_only( array( 'startTime' => '00:00:00' ), $event_id ) );
		$this->assertSame( '', extrachill_events_format_start_time( array( 'startTime' => '00:00:00' ), $event_id ) );
	}

	public function test_real_midnight_show_keeps_twelve_am(): void {
		$event_id = $this->create_event();
		$this->assertFalse( extrachill_events_is_date_only( array( 'startTime' => '00:00:00' ), $event_id ) );
		$this->assertSame( '12:00 AM', extrachill_events_format_start_time( array( 'startTime' => '00:00:00' ), $event_id ) );
		$this->assertSame( '12:00 AM', extrachill_events_format_start_time( array( 'startTime' => '00:00' ) ) );
		$this->assertSame( '7:30 PM', extrachill_events_format_start_time( array( 'startTime' => '19:30:00' ) ) );
	}

	public function test_missing_or_invalid_time_prints_nothing(): void {
		$this->assertSame( '', extrachill_events_format_start_time( array() ) );
		$this->assertSame( '', extrachill_events_format_start_time( array( 'startTime' => 'not-a-time' ) ) );
	}

	public function test_roundup_summary_omits_time_for_date_only_events(): void {
		$event_id = $this->date_only_event();

		$day_groups = array(
			'2026-10-03' => array(
				'date_obj' => new DateTime( '2026-10-03' ),
				'events'   => array(
					array(
						'post'       => (object) array(
							'ID'         => $event_id,
							'post_title' => 'Nicky Jam',
						),
						'event_data' => array(
							'venue'     => 'SeaWorld Orlando',
							'startTime' => '00:00:00',
						),
					),
					array(
						'post'       => (object) array(
							'ID'         => 2,
							'post_title' => 'Late Set',
						),
						'event_data' => array(
							'venue'     => 'Pour House',
							'startTime' => '00:00:00',
						),
					),
					array(
						'post'       => (object) array(
							'ID'         => 3,
							'post_title' => 'Flagged',
						),
						'event_data' => array(
							'venue'    => 'Hall',
							'dateOnly' => true,
						),
					),
				),
			),
		);

		$abilities = ( new ReflectionClass( EventRoundupAbilities::class ) )->newInstanceWithoutConstructor();
		$method    = new ReflectionMethod( EventRoundupAbilities::class, 'buildEventSummary' );
		$summary   = (string) $method->invoke( $abilities, $day_groups );

		$this->assertStringContainsString( "- Nicky Jam @ SeaWorld Orlando\n", $summary );
		$this->assertStringContainsString( "- Late Set @ Pour House (12:00 AM)\n", $summary );
		$this->assertStringContainsString( "- Flagged @ Hall\n", $summary );
	}

	public function test_location_ability_formats_through_date_only_helper(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source fixture.
		$source = (string) file_get_contents( dirname( __DIR__, 3 ) . '/inc/Abilities/LocationEventAbilities.php' );

		$this->assertStringContainsString( 'extrachill_events_format_start_time( $event_data, (int) $post->ID )', $source );
		$this->assertStringNotContainsString( "format( 'g:i A' )", $source, 'Location events must not format startTime directly.' );
	}
}
