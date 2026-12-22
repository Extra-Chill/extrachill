<?php
/**
 * Format-aware archive titles (#1816).
 *
 * Covers title resolution for a non-music format (comedy), a music format
 * (concert), and a location archive filtered by `?event_type=`.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';

/** Verifies event_type archive and filtered-location title resolution. */
final class EventTypeTitlesTest extends WP_UnitTestCase {
	use EventsSiteFixtures;

	/** Create an event_type term, or reuse the seeded vocabulary term. */
	private function format_term( string $name, string $slug, string $schema_type = '' ): WP_Term {
		$term = get_term_by( 'slug', $slug, 'event_type' );
		if ( ! $term instanceof WP_Term ) {
			$term = self::factory()->term->create_and_get(
				array(
					'taxonomy' => 'event_type',
					'name'     => $name,
					'slug'     => $slug,
				)
			);
		}
		if ( '' === $schema_type ) {
			delete_term_meta( $term->term_id, '_schema_type' );
		} else {
			update_term_meta( $term->term_id, '_schema_type', $schema_type );
		}
		return $term;
	}

	public function test_comedy_archive_is_titled_comedy_shows(): void {
		$profile = extrachill_events_event_type_term_title_profile( $this->format_term( 'Comedy', 'comedy', 'ComedyEvent' ) );

		$this->assertFalse( $profile['music'] );
		$this->assertSame( 'Comedy Shows', $profile['archive_title'] );
		$this->assertStringNotContainsString( 'Live Music', $profile['archive_title'] );
	}

	public function test_concert_archive_keeps_live_music_wording(): void {
		$profile = extrachill_events_event_type_term_title_profile( $this->format_term( 'Concert', 'concert', 'MusicEvent' ) );

		$this->assertTrue( $profile['music'] );
		$this->assertSame( 'Concert Live Music Calendar', $profile['archive_title'] );
	}

	public function test_schema_type_prefers_term_meta_over_vocabulary(): void {
		$term = $this->format_term( 'Karaoke', 'karaoke', 'ComedyEvent' );

		$this->assertSame( 'ComedyEvent', extrachill_events_event_type_schema_type( $term->term_id, 'karaoke' ) );
	}

	public function test_schema_type_falls_back_to_vocabulary_when_meta_missing(): void {
		$this->assertSame( 'MusicEvent', extrachill_events_event_type_schema_type( 0, 'dj-set' ) );
		$this->assertSame( 'Event', extrachill_events_event_type_schema_type( 0, 'karaoke' ) );

		$karaoke = extrachill_events_event_type_term_title_profile( $this->format_term( 'Karaoke', 'karaoke' ) );
		$this->assertSame( 'Karaoke Events', $karaoke['archive_title'] );
	}

	public function test_non_music_formats_never_say_live_music(): void {
		foreach ( extrachill_events_event_type_vocabulary( array() ) as $entry ) {
			$profile = extrachill_events_event_type_title_profile( $entry['name'], $entry['slug'], $entry['schema_type'] );
			if ( in_array( $entry['slug'], array( 'concert', 'dj-set', 'dance-party' ), true ) ) {
				$this->assertTrue( $profile['music'], $entry['slug'] );
				continue;
			}
			$this->assertFalse( $profile['music'], $entry['slug'] );
			$this->assertStringNotContainsString( 'Live Music', $profile['archive_title'], $entry['slug'] );
			$this->assertStringNotContainsString( 'Live Music', $profile['location_noun'], $entry['slug'] );
		}
	}

	public function test_location_filtered_to_comedy_is_titled_comedy_in_city(): void {
		$this->assertSame( 'Comedy in Charleston', extrachill_events_location_archive_title( 'Charleston', $this->format_term( 'Comedy', 'comedy', 'ComedyEvent' ) ) );
	}

	public function test_unfiltered_and_music_filtered_location_keep_live_music(): void {
		$this->assertSame( 'Live Music in Charleston', extrachill_events_location_archive_title( 'Charleston', null ) );
		$this->assertSame( 'Live Music in Charleston', extrachill_events_location_archive_title( 'Charleston', $this->format_term( 'Concert', 'concert', 'MusicEvent' ) ) );
	}

	public function test_single_format_filter_parses_to_one_slug(): void {
		$this->assertSame( 'comedy', extrachill_events_parse_single_event_type_slug( 'comedy' ) );
		$this->assertSame( 'comedy', extrachill_events_parse_single_event_type_slug( array( 'comedy' ) ) );
	}

	public function test_multi_format_or_empty_filter_is_not_a_single_format(): void {
		$this->assertNull( extrachill_events_parse_single_event_type_slug( 'comedy,karaoke' ) );
		$this->assertNull( extrachill_events_parse_single_event_type_slug( 'comedy+karaoke' ) );
		$this->assertNull( extrachill_events_parse_single_event_type_slug( array( 'comedy', 'karaoke' ) ) );
		$this->assertNull( extrachill_events_parse_single_event_type_slug( '' ) );
		$this->assertNull( extrachill_events_parse_single_event_type_slug( null ) );
	}
}
