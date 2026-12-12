<?php
/**
 * Venue claim disclosure copy (extrachill#2497).
 *
 * A performer who found her own show filed a venue claim because the venue
 * disclosure was the only claim entry point she could reach. The disclosure
 * must say it is for venue operators and point artists to their artist page.
 *
 * Source-level contract; runs on the host with no WordPress loaded.
 *
 * @package ExtraChillBooking\Tests
 */

use PHPUnit\Framework\TestCase;

/** @coversNothing */
final class VenueClaimDisclosureCopyTest extends TestCase {

	/** The archive disclosure markup from booking-console.php. */
	private function disclosure(): string {
		$source = (string) file_get_contents( dirname( __DIR__ ) . '/inc/Core/booking-console.php' );
		$start  = strpos( $source, '<details class="venue-workspace-disclosure"' );
		$this->assertNotFalse( $start, 'The venue archive disclosure exists.' );
		$end = strpos( $source, '</details>', (int) $start );
		$this->assertNotFalse( $end );
		return substr( $source, (int) $start, (int) $end - (int) $start );
	}

	public function test_disclosure_is_operator_only_and_points_artists_to_their_page(): void {
		$disclosure = $this->disclosure();

		$this->assertStringContainsString( "esc_html_e( 'Own or manage this venue?', 'extrachill-booking' )", $disclosure );
		$this->assertStringContainsString(
			"<p><?php esc_html_e( 'For venue owners and staff. Playing here? Claim your artist page instead.', 'extrachill-booking' ); ?></p>",
			$disclosure
		);
	}

	public function test_operator_only_line_leads_the_operator_tools(): void {
		$disclosure = $this->disclosure();
		$operator   = strpos( $disclosure, 'For venue owners and staff.' );
		$tools      = strpos( $disclosure, 'Venue operators can manage' );

		$this->assertNotFalse( $operator );
		$this->assertNotFalse( $tools );
		$this->assertLessThan( $tools, $operator, 'Artists read the redirect before the operator tools and the claim button.' );
		$this->assertLessThan( strpos( $disclosure, 'button-tertiary' ), $operator );
	}
}
