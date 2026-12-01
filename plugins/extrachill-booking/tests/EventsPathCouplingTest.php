<?php
/**
 * Booking must not require Events-internal files by path (#2064).
 *
 * Events and booking ship as separate releases. A booking release that
 * requires an Events file by path fatals when Events renames that file.
 *
 * @package ExtraChillBooking
 */

use PHPUnit\Framework\TestCase;

/** Source-level guard against path coupling to the Events plugin. */
final class EventsPathCouplingTest extends TestCase {

	/** Collect every booking PHP file outside vendor, node_modules and tests. */
	private function booking_php_files(): array {
		$root  = dirname( __DIR__ );
		$files = array();
		$it    = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $file ) {
			$relative = substr( $file->getPathname(), strlen( $root ) + 1 );
			if ( 'php' !== $file->getExtension() || preg_match( '#^(vendor|node_modules|tests|build)/#', $relative ) ) {
				continue;
			}
			$files[ $relative ] = $file->getPathname();
		}
		ksort( $files );
		return $files;
	}

	public function test_no_booking_file_requires_events_plugin_dir_path(): void {
		$files = $this->booking_php_files();
		$this->assertArrayHasKey( 'extrachill-booking.php', $files );
		$this->assertArrayHasKey( 'inc/Core/BookingNotificationService.php', $files );

		$offenders = array();
		foreach ( $files as $relative => $path ) {
			$source = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Source-level read of a local plugin file.
			if ( preg_match_all( '/\b(?:require|require_once|include|include_once)\b[^;]*EXTRACHILL_EVENTS_PLUGIN_DIR/', $source, $matches ) ) {
				foreach ( $matches[0] as $match ) {
					$offenders[] = $relative . ': ' . $match;
				}
			}
			if ( preg_match_all( "/EXTRACHILL_EVENTS_PLUGIN_DIR\\s*\\.\\s*'[^']*\\.php'/", $source, $matches ) ) {
				foreach ( $matches[0] as $match ) {
					$offenders[] = $relative . ': ' . $match;
				}
			}
		}

		$this->assertSame( array(), array_values( array_unique( $offenders ) ), 'Booking must use Events classes, not Events file paths.' );
	}

	public function test_recurring_schedule_gate_calls_are_class_exists_guarded(): void {
		foreach ( array( 'inc/Core/BookingNotificationService.php', 'inc/Core/BookingCorrespondenceAutomationService.php' ) as $relative ) {
			$source = (string) file_get_contents( dirname( __DIR__ ) . '/' . $relative ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Source-level read of a local plugin file.
			$guard  = strpos( $source, 'class_exists( RecurringScheduleGate::class )' );
			$call   = strpos( $source, 'RecurringScheduleGate::ensure(' );
			$this->assertNotFalse( $guard, $relative . ' must guard RecurringScheduleGate with class_exists.' );
			$this->assertNotFalse( $call, $relative );
			$this->assertLessThan( $call, $guard, $relative . ' must check class_exists before calling ensure().' );
		}
	}
}
