<?php
/**
 * Location venue directory template tests.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__ ) . '/Support/EventsSiteFixtures.php';

/** Proves the directory remains in markup but starts collapsed. */
final class LocationVenueBadgesTemplateTest extends WP_UnitTestCase {
	use EventsSiteFixtures;

	/** Venues with enough upcoming shows are listed, busiest first and then by name. */
	public function test_large_directory_uses_native_collapsed_disclosure(): void {
		$chicago = $this->create_city( 'Chicago', 'Illinois' );
		$detroit = $this->create_city( 'Detroit', 'Michigan' );
		foreach ( array(
			array( 'Zulu Hall', 4, $chicago ),
			array( 'Alpha Room', 8, $chicago ),
			array( 'Beta Club', 4, $chicago ),
			array( 'Quiet Corner', 1, $chicago ),
			array( 'Motor Lounge', 5, $detroit ),
		) as list( $name, $shows, $city ) ) {
			$venue = $this->create_term( 'venue', $name );
			for ( $day = 1; $day <= $shows; $day++ ) {
				$this->create_event(
					array(),
					"+$day days",
					array(
						'venue'    => $venue,
						'location' => $city,
					)
				);
			}
		}
		$this->visit_term( 'location', $chicago );

		$output = $this->render_template( 'inc/templates/location-venue-badges.php' );

		$this->assertStringContainsString( '<details class="location-archive-venue-directory">', $output );
		$this->assertStringNotContainsString( '<details class="location-archive-venue-directory" open', $output );
		$this->assertStringContainsString( 'Browse 3 venues', $output );
		$this->assertSame( 3, substr_count( $output, 'class="taxonomy-badge venue-badge' ) );
		preg_match_all( '/(Zulu Hall|Alpha Room|Beta Club|Quiet Corner|Motor Lounge) \((\d+)\)/', $output, $badges );
		$this->assertSame( array( 'Alpha Room (8)', 'Beta Club (4)', 'Zulu Hall (4)' ), $badges[0] );
	}
}
