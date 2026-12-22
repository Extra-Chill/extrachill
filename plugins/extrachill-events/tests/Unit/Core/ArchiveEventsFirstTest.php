<?php
// phpcs:disable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- This test reads local source fixtures only.
/**
 * Events-first archive layout contract (#847).
 *
 * The location archive must show its events first: the calendar block renders
 * immediately after the archive header, and every secondary furniture piece
 * (map and merged scene prompt) registers on the
 * below-calendar hook instead of stacking above the listings. Source-level
 * assertions keep the ordering structural, not incidental.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';

/**
 * Verifies the events-first archive ordering and the archive map attribute contract.
 */
final class ArchiveEventsFirstTest extends WP_UnitTestCase {
	use EventsSiteFixtures;

	/** The below-calendar hook fires after the calendar block, before venue booking inquiry. */
	public function test_below_calendar_hook_fires_after_calendar_block(): void {
		$source = file_get_contents( dirname( __DIR__, 3 ) . '/inc/templates/archive.php' );

		$calendar = strpos( $source, 'wp:data-machine-events/calendar' );
		$hook     = strpos( $source, "do_action( 'extrachill_archive_below_calendar' )" );
		$booking  = strpos( $source, "do_action( 'extrachill_events_venue_archive_after_calendar'" );

		$this->assertNotFalse( $calendar );
		$this->assertNotFalse( $hook );
		$this->assertGreaterThan( $calendar, $hook );
		if ( false !== $booking ) {
			$this->assertGreaterThan( $hook, $booking );
		}

		// The legacy hook stays in place above the calendar for header consumers.
		$this->assertStringContainsString( "do_action( 'extrachill_archive_below_description' )", $source );
	}

	/** The theme only pads buttons that carry a size variant. */
	public function test_archive_buttons_carry_a_theme_size_variant(): void {
		$source = file_get_contents( dirname( __DIR__, 3 ) . '/inc/templates/archive.php' )
			. file_get_contents( __DIR__ . '/../../../../extrachill-booking/inc/Core/booking-ui.php' );

		$this->assertIsString( $source );
		preg_match_all( '/class="(button-(?:primary|secondary|tertiary|danger)\b[^"]*)"/', $source, $matches );
		$this->assertNotEmpty( $matches[1] );
		foreach ( $matches[1] as $classes ) {
			$this->assertMatchesRegularExpression( '/\bbutton-(small|medium|large)\b/', $classes, "Button classes \"{$classes}\" need a size variant." );
		}
	}

	/** Archive furniture registers below the calendar except for the venue claim CTA. */
	public function test_archive_furniture_registers_below_calendar(): void {
		$base = dirname( __DIR__, 3 ) . '/inc/core/';

		$furniture = array(
			'extrachill_events_render_location_map'      => 20,
			'extrachill_events_render_venue_map'         => 20,
			'extrachill_events_render_artist_map'        => 20,
			'extrachill_events_render_archive_scene_cta' => 10,
		);
		foreach ( $furniture as $callback => $priority ) {
			$this->assertSame( $priority, has_action( 'extrachill_archive_below_calendar', $callback ), $callback );
			$this->assertFalse( has_action( 'extrachill_archive_below_description', $callback ), $callback );
		}

		// Deliberate exception: the venue claim CTA stays above the calendar.
		// VenueBookingInquiryRenderTest checks the rendered order, and
		// VenueClaimBoxDesignSystemTest covers the box and button styles.
		$workspace = file_get_contents( dirname( __DIR__, 4 ) . '/extrachill-booking/inc/Core/booking-console.php' );
		$this->assertStringContainsString( "add_action( 'extrachill_archive_below_description', 'ec_events_render_venue_archive_workspace_action', 8 )", $workspace );
		$this->assertStringNotContainsString( 'extrachill_archive_below_calendar', $workspace );

		// The standalone digest opt-in no longer renders as its own panel.
		$digest = file_get_contents( $base . 'local-scene-digest.php' );
		$this->assertStringNotContainsString( 'extrachill_archive_below_description', $digest );
		$this->assertStringNotContainsString( 'extrachill_archive_below_calendar', $digest );
		$this->assertStringNotContainsString( 'extrachill_events_render_local_scene_digest_opt_in', $digest );
	}

	/** The archive and common bootstrap do not import booking UI. */
	public function test_booking_ui_is_owned_by_the_booking_provider(): void {
		$base    = dirname( __DIR__, 3 );
		$archive = file_get_contents( $base . '/inc/templates/archive.php' );
		$this->assertStringContainsString( "do_action( 'extrachill_events_venue_archive_actions', \$queried_term )", $archive );
		$this->assertStringNotContainsString( 'VenueBooking', $archive );
		$this->assertStringNotContainsString( 'venue-booking-inquiry', $archive );
		$this->assertStringNotContainsString( 'venue-booking-inquiry', file_get_contents( $base . '/inc/core/bootstrap.php' ) );
		// Booking UI now ships in the extrachill-booking plugin's provider.
		$this->assertStringContainsString( 'inc/Core/booking-ui.php', file_get_contents( dirname( __DIR__, 4 ) . '/extrachill-booking/inc/Providers/BookingProvider.php' ) );
	}

	/** Archive maps ship collapsed by default with the taller expanded height. */
	public function test_archive_map_attributes_collapse_and_expand(): void {
		$attributes = extrachill_events_archive_map_block_attributes();

		$this->assertTrue( $attributes['collapsible'] );
		$this->assertTrue( $attributes['defaultCollapsed'] );
		$this->assertSame( 560, $attributes['height'] );

		// Caller-specific attributes merge over the common defaults.
		$venue = extrachill_events_archive_map_block_attributes( array( 'zoom' => 14 ) );
		$this->assertSame( 14, $venue['zoom'] );
		$this->assertTrue( $venue['defaultCollapsed'] );
		$this->assertSame( 560, $venue['height'] );
	}

	/** The rendered block string carries the collapse contract. */
	public function test_archive_map_render_contains_collapse_contract(): void {
		$rendered = array();
		add_filter(
			'render_block_data',
			static function ( array $block ) use ( &$rendered ): array {
				$rendered[] = $block;
				return $block;
			}
		);

		$output = extrachill_events_render_archive_map( array( 'chronologicalRouteMode' => true ) );

		$this->assertCount( 1, $rendered );
		$this->assertSame( 'data-machine-events/events-map', $rendered[0]['blockName'] );
		$this->assertTrue( $rendered[0]['attrs']['defaultCollapsed'] );
		$this->assertTrue( $rendered[0]['attrs']['collapsible'] );
		$this->assertTrue( $rendered[0]['attrs']['chronologicalRouteMode'] );
		$this->assertStringContainsString( 'data-default-collapsed="1"', $output );
		$this->assertStringContainsString( 'data-collapsible="1"', $output );
		$this->assertStringContainsString( 'data-chronological-route-mode="1"', $output );
		$this->assertStringContainsString( 'data-height="560"', $output );
	}

	/** The persistence script is enqueued on taxonomy archives only. */
	public function test_archive_map_persistence_script_enqueues_on_map_archives(): void {
		$this->go_to( home_url( '/' ) );
		extrachill_events_enqueue_archive_map_assets();
		$this->assertFalse( wp_script_is( 'extrachill-events-archive-map' ) );

		$this->visit_term( 'location', $this->create_term( 'location', 'Archive City' ) );
		try {
			extrachill_events_enqueue_archive_map_assets();
			$this->assertTrue( wp_script_is( 'extrachill-events-archive-map' ) );
			$this->assertStringContainsString( 'assets/js/archive-map.js', (string) wp_scripts()->registered['extrachill-events-archive-map']->src );
		} finally {
			wp_deregister_script( 'extrachill-events-archive-map' );
			wp_dequeue_script( 'extrachill-events-archive-map' );
		}
	}
}
