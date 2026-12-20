<?php
/**
 * Artist membership authorization tests.
 *
 * @package ExtraChill\Users
 */

// Shared fixture helpers (abilities registered on wp_abilities_api_init, mapped sites).
require_once dirname( __DIR__ ) . '/support/fixtures.php';

/**
 * Verify artist authorization uses the reciprocal membership contract.
 */
class Test_Artist_Membership_Authorization extends WP_UnitTestCase {
	// phpcs:disable Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.VariableComment.Missing

	private int $artist_blog_id;

	public static function wpSetUpBeforeClass(): void {
		// Looping the factory until the ID appears never terminates once
		// AUTO_INCREMENT has passed it; insert the exact mapped ID instead.
		ec_users_tests_ensure_site( (int) ec_get_blog_id( 'artist' ) );
	}

	protected function setUp(): void {
		parent::setUp();
		$this->artist_blog_id = (int) ec_get_blog_id( 'artist' );
		$this->assertNotFalse( get_blog_details( $this->artist_blog_id ), 'The mapped artist site must exist.' );

		switch_to_blog( $this->artist_blog_id );
		register_post_type( 'artist_profile', array( 'public' => true ) );
		restore_current_blog();
	}

	private function create_artist( int $author, string $status = 'publish', string $type = 'artist_profile' ): int {
		switch_to_blog( $this->artist_blog_id );
		$artist_id = self::factory()->post->create(
			array(
				'post_author' => $author,
				'post_status' => $status,
				'post_type'   => $type,
			)
		);
		restore_current_blog();

		return $artist_id;
	}

	private function set_artist_members( int $artist_id, array $user_ids ): void {
		ec_users_tests_set_artist_members( $artist_id, $user_ids );
	}

	/**
	 * Revoke one artist membership row through the users-owned repository.
	 *
	 * Mirrors the revocation write that artist-platform's
	 * ec_remove_artist_membership() performs, without depending on that
	 * plugin: authorization only reads the shared team membership table.
	 */
	private function revoke_artist_member( int $user_id, int $artist_id ): bool {
		$repository = new \ExtraChill\Users\Teams\TeamMembershipRepository();
		$row        = $repository->get( 'artist', $artist_id, $user_id );
		if ( ! is_array( $row ) ) {
			return false;
		}
		if ( 1 !== $repository->mutate( 'artist', $artist_id, $user_id, (int) $row['version'], null, true, 0 ) ) {
			return false;
		}
		$revoked = $repository->get( 'artist', $artist_id, $user_id );

		return is_array( $revoked ) && \ExtraChill\Users\Teams\TeamMembershipRepository::STATUS_REVOKED === $revoked['status'];
	}

	public function test_admin_override_lists_only_published_artist_profiles_without_artist_bootstrap(): void {
		$admin     = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$published = $this->create_artist( $admin );
		$draft     = $this->create_artist( $admin, 'draft' );
		$other     = $this->create_artist( $admin, 'publish', 'post' );
		$origin    = get_current_blog_id();

		$this->assertFalse( defined( 'EXTRACHILL_ARTIST_PLATFORM_VERSION' ) );
		$profiles = ec_get_artists_for_user( $admin, true );
		$this->assertContains( $published, $profiles );
		$this->assertNotContains( $draft, $profiles );
		$this->assertNotContains( $other, $profiles );
		$this->assertSame( $origin, get_current_blog_id() );
	}

	public function test_cross_site_artist_search_excludes_active_roster_members(): void {
		$user_id   = self::factory()->user->create( array( 'display_name' => 'Contract Roster Picker' ) );
		$artist_id = $this->create_artist( $user_id );
		update_user_meta( $user_id, 'user_is_artist', '1' );
		$input = array( 'term' => 'Contract Roster Picker', 'exclude_artist_id' => $artist_id );

		$this->assertContains( $user_id, array_map( 'intval', array_column( extrachill_users_ability_search_artist_capable( $input ), 'id' ) ) );
		$this->set_artist_members( $artist_id, array( $user_id ) );
		$this->assertNotContains( $user_id, array_map( 'intval', array_column( extrachill_users_ability_search_artist_capable( $input ), 'id' ) ) );
	}

	public function test_active_membership_can_manage_artist(): void {
		$user_id   = self::factory()->user->create();
		$artist_id = $this->create_artist( self::factory()->user->create() );
		$this->set_artist_members( $artist_id, array( $user_id ) );

		$this->assertTrue( ec_can_manage_artist( $user_id, $artist_id ) );
	}

	public function test_revoked_and_foreign_memberships_cannot_manage_artist(): void {
		$user_side_id   = self::factory()->user->create();
		$artist_side_id = self::factory()->user->create();
		$artist_id      = $this->create_artist( self::factory()->user->create() );
		$this->set_artist_members( $artist_id, array( $user_side_id ) );
		$this->assertTrue( $this->revoke_artist_member( $user_side_id, $artist_id ) );
		$other_artist_id = $this->create_artist( self::factory()->user->create() );
		$this->set_artist_members( $other_artist_id, array( $artist_side_id ) );

		$this->assertFalse( ec_can_manage_artist( $user_side_id, $artist_id ) );
		$this->assertFalse( ec_can_manage_artist( $artist_side_id, $artist_id ) );
	}

	public function test_invalid_targets_cannot_be_managed(): void {
		$user_id    = self::factory()->user->create();
		$private_id = $this->create_artist( $user_id, 'private' );
		$wrong_id   = $this->create_artist( $user_id, 'publish', 'post' );
		$deleted_id = $this->create_artist( $user_id );
		$target_ids = array( $private_id, $wrong_id, $deleted_id );
		foreach ( $target_ids as $target_id ) {
			$this->set_artist_members( $target_id, array( $user_id ) );
		}
		switch_to_blog( $this->artist_blog_id );
		wp_delete_post( $deleted_id, true );
		restore_current_blog();

		foreach ( $target_ids as $target_id ) {
			$this->assertFalse( ec_can_manage_artist( $user_id, $target_id ) );
		}
	}

	public function test_former_post_author_cannot_manage_without_membership(): void {
		$user_id   = self::factory()->user->create();
		$artist_id = $this->create_artist( $user_id );

		$this->assertFalse( ec_can_manage_artist( $user_id, $artist_id ) );

		$this->set_artist_members( $artist_id, array( $user_id ) );
		$this->assertTrue( ec_can_manage_artist( $user_id, $artist_id ) );

		$this->set_artist_members( $artist_id, array() );
		$this->assertFalse( ec_can_manage_artist( $user_id, $artist_id ) );
	}
}
