<?php
/**
 * Unit tests for Extra Chill's music-specific Data Machine Events filters.
 *
 * @package ExtraChillEvents\Tests
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/inc/core/data-machine-events/init.php';

/** Exercise the registered callbacks through the filter interface. */
final class MusicEventPolicyTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['ec_test_filters'] = array();
		$GLOBALS['music_policy']    = array();
		extrachill_events_init_data_machine_integration();
	}

	public function test_artist_is_performer_taxonomy(): void {
		$this->assertSame( 'artist', apply_filters( 'data_machine_events_performer_taxonomy', '' ) );
	}

	/** @return array<string,array{string,string[]}> */
	public static function lineup_cases(): array {
		return array(
			'with'      => array( 'A w/ B', array( 'A', 'B' ) ),
			'slash'     => array( 'A / B', array( 'A', 'B' ) ),
			'pipe'      => array( 'A | B, C', array( 'A', 'B', 'C' ) ),
			'featured'  => array( 'A (feat. B) ft. C featuring D + E', array( 'A', 'B', 'C', 'D', 'E' ) ),
			'keep name' => array( 'Florence + The Machine | Fitz and the Tantrums | AC/DC | A &amp; B', array( 'Florence + The Machine', 'Fitz and the Tantrums', 'AC/DC', 'A & B' ) ),
			'dedupe'    => array( ' A , | a / B, b ', array( 'A', 'B' ) ),
			'empty'     => array( ' , | ', array() ),
		);
	}

	/** @dataProvider lineup_cases */
	public function test_billed_lineup( string $raw, array $expected ): void {
		$this->assertSame( $expected, apply_filters( 'data_machine_events_split_performers', array( $raw ), $raw ) );
	}

	public function test_billing_suffix_requires_an_exact_artist_term(): void {
		$hook = 'data_machine_events_normalize_performer_name';
		$name = 'Nina &amp; Friends';
		$this->assertSame( $name, apply_filters( $hook, $name, 'artist' ) );
		$GLOBALS['music_policy']['lookup']['name']['artist']['nina'] = new WP_Term( 1, 'Nina' );
		$this->assertSame( 'Nina', apply_filters( $hook, $name, 'artist' ) );
		$this->assertSame( 'Nina', apply_filters( $hook, 'Nina and her band', 'artist' ) );
		$this->assertSame( 'NINA & Friends', apply_filters( $hook, 'NINA & Friends', 'artist' ) );
		$this->assertSame( $name, apply_filters( $hook, $name, 'performer' ) );
	}

	public function test_schema_guidance_preserves_other_field_metadata(): void {
		$hook                            = 'data_machine_events_schema_fields';
		$fields                          = array_fill_keys( array( 'startTime', 'endTime', 'endDate', 'performerType', 'title' ), array(
			'type'        => 'string',
			'description' => 'Generic guidance.',
		) );
		$fields['performerType']['enum'] = array( 'Person', 'PerformingGroup' );
		$filtered                        = apply_filters( $hook, $fields );

		$this->assertStringContainsString( '"doors at 7" → "19:00"', $filtered['startTime']['description'] );
		$this->assertStringContainsString( 'the show time is the start', $filtered['startTime']['description'] );
		$this->assertStringContainsString( 'endTime stays empty unless the source gives an explicit end time', $filtered['endTime']['description'] );
		$this->assertStringContainsString( 'multi-day festival', $filtered['endDate']['description'] );
		$this->assertStringContainsString( 'weekly residency, tour with many dates', $filtered['endDate']['description'] );
		$this->assertStringContainsString( 'Person for solo artists, PerformingGroup for bands', $filtered['performerType']['description'] );
		$this->assertSame( $fields['performerType']['enum'], $filtered['performerType']['enum'] );
		$this->assertSame( $fields['title'], $filtered['title'] );
		$this->assertSame( array(), apply_filters( $hook, array() ) );
	}

	public function test_prose_appends_tour_then_local_history_after_venue(): void {
		$GLOBALS['music_policy'] = array(
			'terms'  => array(
				10 => array( 'artist' => array( new WP_Term( 41, 'A & B' ) ) ),
				12 => array( 'venue' => array( new WP_Term( 51, 'Away Venue' ) ) ),
				13 => array( 'venue' => array( new WP_Term( 52, 'Local Venue' ) ) ),
			),
			'venues' => array(
				51 => array(
					'city' => 'Asheville',
					'name' => 'Away Venue',
				),
				52 => array(
					'city' => 'charleston',
					'name' => 'Local Venue',
				),
			),
			'events' => array(
				'upcoming' => array( 11 ),
				'past'     => array( 12, 13 ),
			),
			'posts'  => array(
				11 => new WP_Post( 11, 'Upcoming <Show>' ),
				12 => new WP_Post( 12, 'Not Local' ),
				13 => new WP_Post( 13, 'Past Local Show' ),
			),
			'dates'  => array(
				11 => (object) array( 'start_datetime' => '2027-01-01 18:00:00' ),
				13 => (object) array( 'start_datetime' => '2026-09-01 18:00:00' ),
			),
		);

		$hook     = 'data_machine_events_prose_sections';
		$venue    = array( 'venue' => '<section>Venue</section>' );
		$context  = array( 'venue_data' => array( 'city' => 'Charleston' ) );
		$sections = apply_filters( $hook, $venue, 10, $context );

		$this->assertSame( array( 'venue', 'tour', 'artist_history' ), array_keys( $sections ) );
		$this->assertSame( $venue['venue'], $sections['venue'] );
		$this->assertStringContainsString( 'event-prose--tour', $sections['tour'] );
		$this->assertStringContainsString( 'Upcoming &lt;Show&gt;</a> (2027-01-01)', $sections['tour'] );
		$this->assertStringContainsString( 'A &amp; B', $sections['tour'] );
		$this->assertStringContainsString( 'event-prose--artist-city', $sections['artist_history'] );
		$this->assertStringContainsString( 'Past Local Show</a>', $sections['artist_history'] );
		$this->assertStringNotContainsString( 'Not Local', $sections['artist_history'] );
		$this->assertSame( array( 'upcoming', 'past' ), array_column( $GLOBALS['music_policy']['queries'], 'scope' ) );
		$this->assertSame( array( 10 ), $GLOBALS['music_policy']['queries'][0]['exclude'] );
		$this->assertSame( array( 'artist' => array( 41 ) ), $GLOBALS['music_policy']['queries'][0]['tax_filters'] );
		$this->assertSame( $sections, apply_filters( $hook, $venue, 10, $context ) );
		$this->assertCount( 2, $GLOBALS['music_policy']['queries'] );
		$GLOBALS['music_policy']['generation'] = 'changed';
		apply_filters( $hook, $venue, 10, $context );
		$this->assertCount( 4, $GLOBALS['music_policy']['queries'] );
	}

	public function test_prose_emits_zero_bytes_when_no_events_match(): void {
		$GLOBALS['music_policy']['terms'][10]['artist'] = array( new WP_Term( 41, 'Artist' ) );
		$hook    = 'data_machine_events_prose_sections';
		$context = array( 'venue_data' => array( 'city' => 'Charleston' ) );
		$this->assertSame( '', implode( '', apply_filters( $hook, array(), 10, $context ) ) );
		$venue = array( 'venue' => '<section>Venue</section>' );
		$this->assertSame( $venue, apply_filters( $hook, $venue, 10, $context ) );
	}
}
