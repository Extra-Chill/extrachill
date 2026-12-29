<?php
/**
 * Unit tests for Extra Chill's music-specific Data Machine Events filters.
 *
 * @package ExtraChillEvents\Tests
 */

use DataMachineEvents\Blocks\Calendar\Cache\CalendarCache;
use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__ ) . '/Support/EventsSiteFixtures.php';

/** Exercise the registered callbacks through the filter interface. */
final class MusicEventPolicyTest extends WP_UnitTestCase {
	use EventsSiteFixtures {
		set_up as private enter_events_site;
	}

	/** Register the music policy even when the sandbox loads this plugin before Data Machine Events. */
	public function set_up(): void {
		$this->enter_events_site();
		extrachill_events_init_data_machine_integration();
	}

	public function test_artist_is_performer_taxonomy(): void {
		$this->assertSame( 'artist', apply_filters( 'data_machine_events_performer_taxonomy', '' ) );
	}

	/** @return array<string,array{string,string[]}> */
	public static function lineup_cases(): array {
		return array(
			'with'               => array( 'A w/ B', array( 'A', 'B' ) ),
			'slash'              => array( 'A / B', array( 'A', 'B' ) ),
			'pipe'               => array( 'A | B, C', array( 'A', 'B', 'C' ) ),
			'featured'           => array( 'A (feat. B) ft. C featuring D + E', array( 'A', 'B', 'C', 'D', 'E' ) ),
			'parenthesized ft'   => array( 'A (ft. B), C', array( 'A', 'B', 'C' ) ),
			'parenthesized list' => array( 'A (featuring B, C), D', array( 'A', 'B', 'C', 'D' ) ),
			'instruments'        => array( 'David Snow (guitar, vocals), Gary Wicks (bass)', array( 'David Snow (guitar, vocals)', 'Gary Wicks (bass)' ) ),
			'nested annotation'  => array( 'A (guitar / vocals (lead | backing), piano + synth), B', array( 'A (guitar / vocals (lead | backing), piano + synth)', 'B' ) ),
			'unbalanced'         => array( 'A (guitar, vocals, B', array( 'A (guitar', 'vocals', 'B' ) ),
			'mixed parentheses'  => array( 'A (guitar, vocals, B (bass, drums)', array( 'A (guitar', 'vocals', 'B (bass, drums)' ) ),
			'keep name'          => array( 'Florence + The Machine | Fitz and the Tantrums | AC/DC | A &amp; B', array( 'Florence + The Machine', 'Fitz and the Tantrums', 'AC/DC', 'A & B' ) ),
			'dedupe'             => array( ' A , | a / B, b ', array( 'A', 'B' ) ),
			'empty'              => array( ' , | ', array() ),
		);
	}

	/** @dataProvider lineup_cases */
	public function test_billed_lineup( string $raw, array $expected ): void {
		$this->assertSame( $expected, extrachill_events_split_performers( array( $raw ), $raw ) );
		$this->assertSame( $expected, apply_filters( 'data_machine_events_split_performers', array( $raw ), $raw ) );
	}

	public function test_billing_suffix_requires_an_exact_artist_term(): void {
		$hook = 'data_machine_events_normalize_performer_name';
		$name = 'Nina &amp; Friends';
		$this->assertSame( $name, apply_filters( $hook, $name, 'artist' ) );
		$this->create_term( 'artist', 'Nina' );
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

	/** Create a venue in a city. */
	private function create_venue( string $name, string $city ): int {
		$venue_id = $this->create_term( 'venue', $name );
		update_term_meta( $venue_id, '_venue_city', $city );
		return $venue_id;
	}

	public function test_prose_puts_tour_before_venue_and_history_after(): void {
		update_option( 'date_format', 'Y-m-d' );
		// Editors with unfiltered_html can store markup in titles; output must escape it.
		kses_remove_filters();

		$artist  = $this->create_term( 'artist', 'A & B' );
		$other   = $this->create_term( 'artist', 'Someone Else' );
		$away    = $this->create_venue( 'Away Venue', 'Asheville' );
		$local   = $this->create_venue( 'Local Venue', 'charleston' );
		$current = $this->create_event( array( 'post_title' => 'Current Show' ), '+5 days', array( 'artist' => $artist ) );
		$next    = $this->create_event( array( 'post_title' => 'Upcoming <Show>' ), '+30 days', array( 'artist' => $artist ) );
		$this->create_event( array( 'post_title' => 'Unrelated Show' ), '+20 days', array( 'artist' => $other ) );
		$this->create_event(
			array( 'post_title' => 'Not Local' ),
			'-10 days',
			array(
				'artist' => $artist,
				'venue'  => $away,
			)
		);
		$this->create_event(
			array( 'post_title' => 'Past Local Show' ),
			'-20 days',
			array(
				'artist' => $artist,
				'venue'  => $local,
			)
		);

		$hook     = 'data_machine_events_prose_sections';
		$venue    = array( 'venue' => '<section>Venue</section>' );
		$context  = array( 'venue_data' => array( 'city' => 'Charleston' ) );
		$sections = apply_filters( $hook, $venue, $current, $context );
		$date     = substr( $this->event_start( '+30 days' ), 0, 10 );

		$this->assertSame( array( 'tour', 'venue', 'artist_history' ), array_keys( $sections ) );
		$this->assertSame( $venue['venue'], $sections['venue'] );
		$this->assertStringContainsString( 'event-prose--tour', $sections['tour'] );
		$this->assertStringContainsString( 'Upcoming &lt;Show&gt;</a> (' . $date . ')', $sections['tour'] );
		$this->assertStringContainsString( 'A &amp; B', $sections['tour'] );
		$this->assertStringNotContainsString( 'Current Show', $sections['tour'], 'The current event is excluded.' );
		$this->assertStringNotContainsString( 'Unrelated Show', $sections['tour'], 'Only the same artist is queried.' );
		$this->assertStringContainsString( 'event-prose--artist-city', $sections['artist_history'] );
		$this->assertStringContainsString( 'Past Local Show</a>', $sections['artist_history'] );
		$this->assertStringNotContainsString( 'Not Local', $sections['artist_history'] );

		// Rename the event behind the calendar's back: the cached prose stays until its generation changes.
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_title' => 'Renamed Show' ), array( 'ID' => $next ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Bypasses invalidation hooks on purpose.
		wp_cache_delete( $next, 'posts' );
		$this->assertSame( $sections, apply_filters( $hook, $venue, $current, $context ) );
		CalendarCache::invalidate();
		$this->assertStringContainsString( 'Renamed Show</a>', apply_filters( $hook, $venue, $current, $context )['tour'] );
	}

	public function test_prose_emits_zero_bytes_when_no_events_match(): void {
		$current = $this->create_event( array(), '+5 days', array( 'artist' => $this->create_term( 'artist', 'Artist' ) ) );
		$hook    = 'data_machine_events_prose_sections';
		$context = array( 'venue_data' => array( 'city' => 'Charleston' ) );
		$this->assertSame( '', implode( '', apply_filters( $hook, array(), $current, $context ) ) );
		$venue = array( 'venue' => '<section>Venue</section>' );
		$this->assertSame( $venue, apply_filters( $hook, $venue, $current, $context ) );
	}
}
