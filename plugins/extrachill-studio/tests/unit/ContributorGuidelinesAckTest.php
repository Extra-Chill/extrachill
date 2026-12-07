<?php
/**
 * Contributor guidelines acknowledgement tests.
 *
 * @package ExtraChillStudio
 */

/**
 * Verify the acknowledgement ability, user meta storage, and versioning.
 */
class Test_Contributor_Guidelines_Ack extends WP_UnitTestCase {
	// phpcs:disable Squiz.Commenting.FunctionComment.Missing

	protected function tearDown(): void {
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	public function test_ability_is_registered_with_rest_exposure(): void {
		$this->assertNotFalse( has_action( 'wp_abilities_api_init', 'ec_studio_register_guidelines_ability' ) );
		if ( ! function_exists( 'wp_get_ability' ) ) {
			$this->markTestSkipped( 'Abilities API unavailable.' );
		}
		$ability = wp_get_ability( 'extrachill/acknowledge-contributor-guidelines' );
		$this->assertNotNull( $ability );
		$this->assertTrue( (bool) $ability->get_meta_item( 'show_in_rest' ) );
	}

	public function test_logged_out_user_cannot_acknowledge(): void {
		wp_set_current_user( 0 );
		$this->assertFalse( ec_studio_can_acknowledge_guidelines() );
		$result = ec_studio_acknowledge_guidelines();
		$this->assertWPError( $result );
		$this->assertSame( 'guidelines_forbidden', $result->get_error_code() );
	}

	public function test_user_without_studio_access_cannot_acknowledge(): void {
		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $user_id );
		$this->assertWPError( ec_studio_acknowledge_guidelines() );
		$this->assertSame( '', get_user_meta( $user_id, EC_STUDIO_CONTRIBUTOR_GUIDELINES_META, true ) );
	}

	public function test_acknowledgement_stores_timestamp_and_version_once(): void {
		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user_id );

		$this->assertFalse( ec_studio_has_acknowledged_guidelines( $user_id ) );

		$before = time();
		$result = ec_studio_acknowledge_guidelines();
		$this->assertIsArray( $result );
		$this->assertTrue( $result['acknowledged'] );
		$this->assertSame( EC_STUDIO_CONTRIBUTOR_GUIDELINES_VERSION, $result['version'] );
		$this->assertGreaterThanOrEqual( $before, $result['acknowledged_at'] );

		$stored = get_user_meta( $user_id, 'ec_contributor_guidelines_ack', true );
		$this->assertSame( EC_STUDIO_CONTRIBUTOR_GUIDELINES_VERSION, $stored['version'] );
		$this->assertTrue( ec_studio_has_acknowledged_guidelines( $user_id ) );

		// Idempotent: the original timestamp is preserved.
		update_user_meta(
			$user_id,
			EC_STUDIO_CONTRIBUTOR_GUIDELINES_META,
			array(
				'acknowledged_at' => 1000,
				'version'         => EC_STUDIO_CONTRIBUTOR_GUIDELINES_VERSION,
			)
		);
		$again = ec_studio_acknowledge_guidelines();
		$this->assertSame( 1000, $again['acknowledged_at'] );
	}

	public function test_acknowledgement_is_network_wide(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user_id );
		ec_studio_acknowledge_guidelines();

		$blog_id = self::factory()->blog->create();
		switch_to_blog( $blog_id );
		try {
			$this->assertTrue( ec_studio_has_acknowledged_guidelines( $user_id ) );
		} finally {
			restore_current_blog();
		}
	}

	public function test_older_guidelines_version_requires_reacknowledgement(): void {
		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		update_user_meta(
			$user_id,
			EC_STUDIO_CONTRIBUTOR_GUIDELINES_META,
			array(
				'acknowledged_at' => 1000,
				'version'         => 'older-version',
			)
		);
		$this->assertFalse( ec_studio_has_acknowledged_guidelines( $user_id ) );

		wp_set_current_user( $user_id );
		$result = ec_studio_acknowledge_guidelines();
		$this->assertNotSame( 1000, $result['acknowledged_at'] );
		$this->assertTrue( ec_studio_has_acknowledged_guidelines( $user_id ) );
	}

	public function test_malformed_meta_is_not_an_acknowledgement(): void {
		$user_id = self::factory()->user->create();
		update_user_meta( $user_id, EC_STUDIO_CONTRIBUTOR_GUIDELINES_META, 'yes' );
		$this->assertNull( ec_studio_get_guidelines_ack( $user_id ) );
		$this->assertFalse( ec_studio_has_acknowledged_guidelines( $user_id ) );
		$this->assertFalse( ec_studio_has_acknowledged_guidelines( 0 ) );
	}
}
