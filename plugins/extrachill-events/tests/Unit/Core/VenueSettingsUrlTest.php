<?php
/**
 * Canonical venue workspace URLs, shared by Events and the booking console.
 *
 * @package ExtraChillEvents\Tests
 */

/** Verifies the workspace, booking console and claim review URLs stay byte-identical. */
final class VenueSettingsUrlTest extends WP_UnitTestCase {

	/** Sites that link to the workspace, with each venue and booking context. */
	public static function contexts(): array {
		$contexts = array();
		foreach ( array( 'events', 'main' ) as $site ) {
			$contexts[ "$site, no venue" ]          = array( $site, 0, 0, '/venue-settings' );
			$contexts[ "$site, venue" ]             = array( $site, 44, 0, '/venue-settings?venue_id=44' );
			$contexts[ "$site, venue and booking" ] = array( $site, 44, 91, '/venue-settings?venue_id=44&booking_id=91' );
		}
		return $contexts;
	}

	/** @dataProvider contexts */
	#[PHPUnit\Framework\Attributes\DataProvider( 'contexts' )]
	public function test_urls_are_the_same_from_every_site( string $site, int $venue_id, int $booking_id, string $path ): void {
		$home = untrailingslashit( get_home_url( (int) ec_get_blog_id( 'events' ) ) );
		switch_to_blog( (int) ec_get_blog_id( $site ) );
		try {
			$this->assertSame( $home . $path . '#tab-calendar', ec_events_get_booking_console_url( $venue_id, $booking_id ) );
			if ( ! $booking_id ) {
				$this->assertSame( $home . $path . '#tab-calendar', ec_events_get_venue_settings_url( $venue_id, 'calendar' ) );
				$this->assertSame( $home . $path . '#tab-claims', ec_events_get_venue_claim_review_url( $venue_id ) );
			}
		} finally {
			restore_current_blog();
		}
	}
}
