<?php
/**
 * Source-level tests for the guest attendance reminder copy.
 *
 * @package ExtraChill\Users
 */

use PHPUnit\Framework\TestCase;

/** Ensure guest attendance copy does not imply a reservation. */
final class GuestAttendanceCopyTest extends TestCase {

	/** The email form promises a reminder before the show. */
	public function test_guest_form_offers_a_show_reminder(): void {
		$source = $this->read_source( 'blocks/concert-attendance/src/GuestAttendanceForm.js' );

		$this->assertStringContainsString( "'Enter your email and we will remind you before the show.'", $source );
		$this->assertStringContainsString( "'Remind me'", $source );
		$this->assertStringContainsString( "'Check your inbox and tap Confirm, and we will remind you before the show.'", $source );
		$this->assertDoesNotMatchRegularExpression( '/\b(?:your|my) spot\b/i', $source );
	}

	/** The email subject and confirmation page ask guests to confirm attendance. */
	public function test_confirmation_copy_asks_if_the_guest_is_going(): void {
		$source = $this->read_source( 'inc/concert-tracking/guest-attendance.php' );

		$this->assertStringContainsString( "'Confirm you\\'re going to %s'", $source );
		$this->assertStringContainsString( "'Confirm you\\'re going to %s?'", $source );
		$this->assertDoesNotMatchRegularExpression( '/\b(?:your|my) spot\b/i', $source );
	}

	/**
	 * Read a file relative to the plugin root.
	 *
	 * @param string $path Relative source path.
	 * @return string File contents.
	 */
	private function read_source( string $path ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read a local source file for assertions.
		$source = file_get_contents( dirname( __DIR__, 2 ) . '/' . $path );
		$this->assertIsString( $source, $path );

		return $source;
	}
}
