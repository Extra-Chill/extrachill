<?php
/**
 * Calendar-style pass card (extrachill#1127): badges, title and time when an event has neither pass art nor a poster.
 *
 * @package ExtraChillEvents\Tests
 */

use DataMachineEvents\Core\EventDatesTable;
use ExtraChillEvents\Tests\Support\GuestListFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';
require_once dirname( __DIR__, 2 ) . '/Support/GuestListFixtures.php';

final class RsvpPassCardTest extends WP_UnitTestCase {
	use GuestListFixtures {
		set_up as set_up_events_site;
	}

	private int $event;

	public function set_up(): void {
		$this->set_up_events_site();
		update_option( 'time_format', 'g:i A' );
		$this->event = $this->create_event( array( 'post_title' => 'Extra Chill Meetup' ) );
		$this->ends( '2026-06-03 23:00:00' );
	}

	/** Store the event's dates: 8 PM on June 3, ending when given. */
	private function ends( string $end ): void {
		EventDatesTable::upsert( $this->event, '2026-06-03 20:00:00', $end );
	}

	public function test_card_without_terms_is_title_and_time(): void {
		$html = extrachill_events_render_pass_card( $this->event );

		$this->assertStringContainsString( 'class="data-machine-event-item ec-rsvp-pass__card"', $html );
		$this->assertStringContainsString( '<h4 class="data-machine-event-title">', $html );
		$this->assertStringContainsString( 'Extra Chill Meetup</a>', $html );
		$this->assertStringContainsString( 'Wed, Jun 3 · 8:00 - 11:00 PM', $html );
		$this->assertStringNotContainsString( 'data-machine-taxonomy-badge ', $html );
	}

	public function test_card_renders_calendar_badges_title_and_time(): void {
		foreach ( array( 'location' => 'Charleston', 'venue' => 'Burgundy Lounge', 'promoter' => 'Extra Chill' ) as $taxonomy => $name ) {
			wp_set_object_terms( $this->event, $this->create_term( $taxonomy, $name ), $taxonomy );
		}

		$html = extrachill_events_render_pass_card( $this->event );

		$badges_at = strpos( $html, 'data-machine-taxonomy-badges' );
		$title_at  = strpos( $html, 'data-machine-event-title' );
		$time_at   = strpos( $html, 'data-machine-event-time' );

		$this->assertNotFalse( $badges_at );
		$this->assertStringContainsString( 'Burgundy Lounge', $html );
		$this->assertStringContainsString( 'data-machine-taxonomy-promoter', $html );
		$this->assertStringContainsString( 'href="' . esc_url( get_permalink( $this->event ) ) . '"', $html );
		$this->assertLessThan( $title_at, $badges_at, 'Badges sit above the title, like the calendar item.' );
		$this->assertLessThan( $time_at, $title_at, 'The time sits below the title.' );
		$this->assertStringContainsString( 'Wed, Jun 3 · 8:00 - 11:00 PM', $html );
	}

	public function test_card_enqueues_the_calendar_stylesheet_when_registered(): void {
		$handle = 'wp-block-data-machine-events-calendar';
		wp_deregister_style( $handle );
		extrachill_events_render_pass_card( $this->event );
		$this->assertFalse( wp_style_is( $handle ) );

		wp_register_style( $handle, 'https://events.example.test/calendar.css', array(), '1' );
		extrachill_events_render_pass_card( $this->event );
		$this->assertTrue( wp_style_is( $handle ) );
		wp_dequeue_style( $handle );
	}

	public function test_card_is_empty_for_a_missing_event(): void {
		$this->assertSame( '', extrachill_events_render_pass_card( PHP_INT_MAX ) );
	}

	public function test_card_omits_the_time_row_without_event_dates(): void {
		EventDatesTable::delete( $this->event );

		$html = extrachill_events_render_pass_card( $this->event );

		$this->assertStringContainsString( 'Extra Chill Meetup</a>', $html );
		$this->assertStringNotContainsString( 'data-machine-event-time', $html );
	}

	public function test_time_is_start_only_for_the_sentinel_or_multi_day_end(): void {
		$this->ends( '2026-06-03 23:59:59' );
		$this->assertSame( 'Wed, Jun 3 · 8:00 PM', extrachill_events_get_pass_card_time( $this->event ) );

		$this->ends( '2026-06-06 22:00:00' );
		$this->assertSame( 'Wed, Jun 3 · 8:00 PM', extrachill_events_get_pass_card_time( $this->event ) );
	}

	public function test_time_shows_a_same_night_range_with_both_meridiems(): void {
		$this->ends( '2026-06-04 02:00:00' );
		$this->assertSame( 'Wed, Jun 3 · 8:00 PM - 2:00 AM', extrachill_events_get_pass_card_time( $this->event ) );
	}

	public function test_pass_source_order_is_custom_then_poster_then_card(): void {
		$this->assertSame( 'card', extrachill_events_get_pass_image_source( $this->event ) );
		$this->assertSame( 0, extrachill_events_get_pass_image_id( $this->event ) );
		$this->assertSame( '', extrachill_events_get_pass_image_url( $this->event ) );

		set_post_thumbnail( $this->event, $this->create_image( 'poster.png' ) );
		$this->assertSame( 'poster', extrachill_events_get_pass_image_source( $this->event ) );

		extrachill_events_set_perk_image_id( $this->event, $this->create_image() );
		$this->assertSame( 'custom', extrachill_events_get_pass_image_source( $this->event ) );
	}
}
