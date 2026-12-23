<?php
/**
 * Data Machine Events ability capability bridge tests.
 *
 * @package ExtraChillEvents\Tests
 */

use DataMachineEvents\Abilities\AbilityPermissions;
use ExtraChillEvents\Core\TeamAuthorization;
use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';

/** Team members must pass the DME ability gates; subscribers must not. */
final class DataMachineEventsAbilityCapabilitiesTest extends WP_UnitTestCase {
	use EventsSiteFixtures;

	/**
	 * Run a real DME permission gate as a web request.
	 *
	 * The gates always pass under WP-CLI, which the sandbox runs on, when argv is set.
	 */
	private function passes( \Closure $gate ): bool {
		$argv = $_SERVER['argv'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Saved and restored unchanged.
		unset( $_SERVER['argv'] );
		try {
			return $gate();
		} finally {
			if ( null !== $argv ) {
				$_SERVER['argv'] = $argv;
			}
		}
	}

	public function test_dme_capability_filters_resolve_to_events_team_capability(): void {
		$this->assertSame( 'access_events_admin', TeamAuthorization::ACCESS_CAPABILITY );
		$this->assertSame( TeamAuthorization::ACCESS_CAPABILITY, apply_filters( 'datamachine_events_write_capability', 'edit_others_posts' ) );
		$this->assertSame( TeamAuthorization::ACCESS_CAPABILITY, apply_filters( 'datamachine_events_read_capability', 'edit_posts' ) );
	}

	public function test_team_member_passes_dme_ability_gates(): void {
		wp_set_current_user( $this->create_user( 'extra_chill_team' ) );

		$this->assertFalse( current_user_can( 'edit_others_posts' ) );
		$this->assertTrue( $this->passes( AbilityPermissions::canWrite() ) );
		$this->assertTrue( $this->passes( AbilityPermissions::canRead() ) );
	}

	public function test_subscriber_fails_dme_ability_gates(): void {
		wp_set_current_user( $this->create_user() );

		$this->assertFalse( $this->passes( AbilityPermissions::canWrite() ) );
		$this->assertFalse( $this->passes( AbilityPermissions::canRead() ) );
	}
}
