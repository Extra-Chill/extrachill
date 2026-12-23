<?php
/**
 * Data Machine capability bridge tests.
 *
 * @package ExtraChill\Users
 */

/**
 * Verify team members get the foreign Data Machine caps, and nobody else does.
 */
class Test_Data_Machine_Permissions extends WP_UnitTestCase {
	// phpcs:disable Squiz.Commenting.FunctionComment.Missing

	public function set_up(): void {
		parent::set_up();
		ec_users_register_team_role();
	}

	public function tear_down(): void {
		remove_role( EC_USERS_TEAM_ROLE );
		parent::tear_down();
	}

	private function create_editor( bool $is_team ): WP_User {
		$user = self::factory()->user->create_and_get( array( 'role' => 'editor' ) );
		if ( $is_team ) {
			$user->add_role( EC_USERS_TEAM_ROLE );
		}
		return $user;
	}

	/** Capabilities the bridge changes for the user, by resolving a check with and without it. */
	private function caps_changed_by_bridge( WP_User $user ): array {
		$resolve = static fn(): array => apply_filters( 'user_has_cap', $user->allcaps, array( EC_DATAMACHINE_SEND_SITE_EMAIL_CAP ), array( EC_DATAMACHINE_SEND_SITE_EMAIL_CAP, $user->ID ), $user );
		$with    = $resolve();
		$this->assertTrue( remove_filter( 'user_has_cap', 'ec_grant_datamachine_team_caps', 10 ) );
		$without = $resolve();
		add_filter( 'user_has_cap', 'ec_grant_datamachine_team_caps', 10, 4 );
		$this->assertSame( array(), array_diff_key( $without, $with ), 'The bridge never removes a capability.' );
		return array_diff_assoc( $with, $without );
	}

	public function test_team_editor_gains_only_site_email_and_analytics(): void {
		$user = $this->create_editor( true );

		$this->assertTrue( user_can( $user, EC_DATAMACHINE_SEND_SITE_EMAIL_CAP ) );
		$this->assertTrue( user_can( $user, EC_DATAMACHINE_VIEW_ANALYTICS_CAP ) );
		$this->assertTrue( user_can( $user, 'edit_posts' ) );
		$this->assertFalse( user_can( $user, 'manage_options' ) );
		$this->assertSame(
			array(
				EC_DATAMACHINE_VIEW_ANALYTICS_CAP  => true,
				EC_DATAMACHINE_SEND_SITE_EMAIL_CAP => true,
			),
			$this->caps_changed_by_bridge( $user )
		);
	}

	public function test_existing_analytics_grant_does_not_block_site_email(): void {
		$user = $this->create_editor( true );
		$user->add_cap( EC_DATAMACHINE_VIEW_ANALYTICS_CAP );
		$user->add_cap( EC_DATAMACHINE_SEND_SITE_EMAIL_CAP, false );

		$this->assertTrue( user_can( $user, EC_DATAMACHINE_SEND_SITE_EMAIL_CAP ) );
		$this->assertTrue( user_can( $user, EC_DATAMACHINE_VIEW_ANALYTICS_CAP ) );
	}

	public function test_editor_without_the_team_role_gains_nothing(): void {
		$user = $this->create_editor( false );

		$this->assertFalse( user_can( $user, EC_DATAMACHINE_SEND_SITE_EMAIL_CAP ) );
		$this->assertFalse( user_can( $user, EC_DATAMACHINE_VIEW_ANALYTICS_CAP ) );
		$this->assertSame( array(), $this->caps_changed_by_bridge( $user ) );
	}

	public function test_existing_site_email_grants_are_preserved(): void {
		foreach ( array( true, false ) as $is_team ) {
			$user = $this->create_editor( $is_team );
			$user->add_cap( EC_DATAMACHINE_SEND_SITE_EMAIL_CAP );
			$user->add_cap( EC_DATAMACHINE_VIEW_ANALYTICS_CAP, $is_team );

			$this->assertTrue( user_can( $user, EC_DATAMACHINE_SEND_SITE_EMAIL_CAP ) );
			$this->assertSame( $is_team, user_can( $user, EC_DATAMACHINE_VIEW_ANALYTICS_CAP ) );
			$this->assertSame( array(), $this->caps_changed_by_bridge( $user ) );
		}
	}
}
