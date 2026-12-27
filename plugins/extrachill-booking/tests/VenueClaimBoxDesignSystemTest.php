<?php
/**
 * Source contracts for the venue archive claim box, without a WordPress runtime.
 *
 * @package ExtraChillBooking\Tests
 */

use PHPUnit\Framework\TestCase;

final class VenueClaimBoxDesignSystemTest extends TestCase {
	private function template_source(): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading a local source contract.
		$source = file_get_contents( dirname( __DIR__ ) . '/inc/Core/booking-console.php' );
		$this->assertIsString( $source );
		$this->assertSame( 1, preg_match( '/^function ec_events_render_venue_archive_workspace_action\(.*?^\}/ms', $source, $matches ) );

		return $matches[0];
	}

	public function test_prompt_is_one_unboxed_line(): void {
		$source = $this->template_source();
		$this->assertSame( 1, substr_count( $source, 'data-venue-workspace-action' ) );
		$this->assertDoesNotMatchRegularExpression( '/<(?:details|summary|h[1-6])\b/i', $source );
		// Only the archive's padded column; no box or button classes.
		preg_match_all( '/\sclass="([^"]*)"/', $source, $matches );
		$this->assertSame( array( 'page-content' ), $matches[1] );
	}

	public function test_prompt_names_who_should_claim_a_venue(): void {
		$this->assertStringContainsString( 'Own or manage this venue?', $this->template_source() );
	}
}
