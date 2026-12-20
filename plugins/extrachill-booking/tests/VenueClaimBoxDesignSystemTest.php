<?php
/**
 * Source contracts for the venue archive claim box, without a WordPress runtime.
 *
 * @package ExtraChillBooking\Tests
 */

use PHPUnit\Framework\TestCase;

final class VenueClaimBoxDesignSystemTest extends TestCase {
	/** Class vocabulary verified in themes/extrachill/style.css. */
	private const ALLOWED_CLASSES = array( 'notice', 'notice-info', 'button-1', 'button-large', 'button-block' );

	private function template_source(): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading a local source contract.
		$source = file_get_contents( dirname( __DIR__ ) . '/inc/Core/booking-console.php' );
		$this->assertIsString( $source );
		$this->assertSame( 1, preg_match( '/^function ec_events_render_venue_archive_workspace_action\(.*?^\}/ms', $source, $matches ) );

		return $matches[0];
	}

	public function test_box_uses_only_theme_classes(): void {
		preg_match_all( '/\sclass\s*=\s*(["\'])(.*?)\1/s', $this->template_source(), $matches );
		$this->assertNotEmpty( $matches[2] );

		foreach ( $matches[2] as $attribute ) {
			$unknown = array_diff( preg_split( '/\s+/', trim( $attribute ) ), self::ALLOWED_CLASSES );
			$this->assertSame( array(), array_values( $unknown ), 'Unexpected venue claim box classes: ' . implode( ', ', $unknown ) );
		}
	}

	public function test_box_is_always_open_with_a_primary_block_button(): void {
		$source = $this->template_source();
		$this->assertDoesNotMatchRegularExpression( '/<(?:details|summary)\b/i', $source );
		$this->assertStringContainsString( 'data-venue-workspace-action', $source );
		$this->assertSame( 1, preg_match( '/<a\s+class="([^"]+)"/', $source, $matches ) );
		$button_classes = preg_split( '/\s+/', trim( $matches[1] ) );
		$this->assertContains( 'button-1', $button_classes );
		$this->assertContains( 'button-large', $button_classes );
		$this->assertContains( 'button-block', $button_classes );
	}

	public function test_box_explains_who_should_claim_a_venue(): void {
		$this->assertStringContainsString(
			'For venue owners and staff. Playing here? Claim your artist page instead.',
			$this->template_source()
		);
	}
}
