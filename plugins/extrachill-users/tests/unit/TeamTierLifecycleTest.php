<?php
/**
 * Team membership tier and lifecycle regressions.
 *
 * @package ExtraChill\Users
 */

/** Covers tier access, provisioning and automated transitions. */
class Test_Team_Tier_Lifecycle extends WP_UnitTestCase {
	// phpcs:disable Squiz.Commenting.FunctionComment.Missing

	protected function setUp(): void {
		parent::setUp();
		require_once dirname( __DIR__, 2 ) . '/inc/team-members.php';
		require_once dirname( __DIR__, 2 ) . '/inc/core/abilities/create-user.php';
		require_once dirname( __DIR__, 2 ) . '/inc/badges/user-badges.php';
		ec_users_register_team_role();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['coauthors_plus'] );
		unregister_taxonomy( 'author' );
		parent::tearDown();
	}

	private function install_coauthors_plus(): EC_Users_Coauthors_Plus_Double {
		require_once dirname( __DIR__ ) . '/support/coauthors-plus-double.php';
		if ( ! function_exists( 'get_coauthors' ) || isset( $GLOBALS['coauthors_plus'] ) ) {
			$this->markTestSkipped( 'Co-Authors Plus double unavailable alongside the real plugin.' );
		}
		$GLOBALS['coauthors_plus'] = new EC_Users_Coauthors_Plus_Double();
		return $GLOBALS['coauthors_plus'];
	}

	public function test_publishing_promotes_every_pending_coauthor(): void {
		$cap = $this->install_coauthors_plus();
		add_action( 'transition_post_status', 'ec_users_promote_pending_author', 10, 3 );
		add_action( 'set_object_terms', 'ec_users_promote_pending_coauthors', 10, 4 );

		$owner     = self::factory()->user->create();
		$coauthor  = self::factory()->user->create();
		$linked    = self::factory()->user->create();
		$late      = self::factory()->user->create();
		$bystander = self::factory()->user->create();
		foreach ( array( $coauthor, $linked, $late, $bystander ) as $user_id ) {
			ec_users_set_team_tier( $user_id, 'pending' );
		}
		$cap->add_guest_author( 'linked-guest', get_userdata( $linked )->user_login );

		$post_id = self::factory()->post->create(
			array(
				'post_author' => $owner,
				'post_status' => 'pending',
			)
		);
		$cap->set_coauthors( $post_id, array( get_userdata( $owner )->user_nicename, get_userdata( $coauthor )->user_nicename, 'linked-guest' ) );
		$this->assertSame( 'pending', ec_users_get_team_tier( $coauthor ) );

		wp_publish_post( $post_id );
		$this->assertSame( 'active', ec_users_get_team_tier( $coauthor ) );
		$this->assertSame( 'active', ec_users_get_team_tier( $linked ) );
		$this->assertSame( 'pending', ec_users_get_team_tier( $late ) );

		// Adding a co-author to an already published post promotes them too.
		$cap->set_coauthors( $post_id, array( get_userdata( $owner )->user_nicename, get_userdata( $late )->user_nicename ) );
		$this->assertSame( 'active', ec_users_get_team_tier( $late ) );
		$this->assertSame( 'pending', ec_users_get_team_tier( $bystander ) );
	}

	public function test_sweep_counts_coauthored_and_linked_guest_author_bylines(): void {
		$cap = $this->install_coauthors_plus();
		// Isolate the sweep from publish-time promotion.
		remove_action( 'transition_post_status', 'ec_users_promote_pending_author', 10 );
		remove_action( 'set_object_terms', 'ec_users_promote_pending_coauthors', 10 );
		$owner = self::factory()->user->create();
		$users = array();
		foreach ( array( 'pending_coauthor', 'pending_none', 'active_coauthor', 'active_linked', 'active_none' ) as $kind ) {
			$users[ $kind ] = self::factory()->user->create( array( 'user_registered' => '2020-01-01 00:00:00' ) );
			$pending        = 0 === strpos( $kind, 'pending' );
			ec_users_set_team_tier( $users[ $kind ], $pending ? 'pending' : 'active' );
			if ( $pending ) {
				update_user_meta( $users[ $kind ], 'extrachill_team_pending_since', time() - 91 * DAY_IN_SECONDS );
			}
		}
		$cap->add_guest_author( 'linked-byline', get_userdata( $users['active_linked'] )->user_login );

		$post_id = self::factory()->post->create(
			array(
				'post_author' => $owner,
				'post_status' => 'publish',
			)
		);
		$cap->set_coauthors(
			$post_id,
			array(
				get_userdata( $owner )->user_nicename,
				get_userdata( $users['pending_coauthor'] )->user_nicename,
				get_userdata( $users['active_coauthor'] )->user_nicename,
				'linked-byline',
			)
		);

		$plan = array_column( ec_users_sweep_team_tiers( true ), 'to', 'user_id' );
		$this->assertSame( 'none', $plan[ $users['pending_none'] ] );
		$this->assertSame( 'alumni', $plan[ $users['active_none'] ] );
		foreach ( array( 'pending_coauthor', 'active_coauthor', 'active_linked' ) as $kind ) {
			$this->assertArrayNotHasKey( $users[ $kind ], $plan, $kind );
		}

		// Stale co-authored work does not keep an inactive member active.
		wp_update_post(
			array(
				'ID'            => $post_id,
				'post_date'     => '2015-01-01 00:00:00',
				'post_date_gmt' => '2015-01-01 00:00:00',
			)
		);
		$plan = array_column( ec_users_sweep_team_tiers( true ), 'to', 'user_id' );
		$this->assertArrayNotHasKey( $users['pending_coauthor'], $plan );
		$this->assertSame( 'alumni', $plan[ $users['active_coauthor'] ] );
		$this->assertSame( 'alumni', $plan[ $users['active_linked'] ] );
	}

	public function test_switching_tiers_is_exclusive_across_sites_and_preserves_roles(): void {
		$user_id = self::factory()->user->create( array( 'role' => 'author' ) );
		$sites   = array( get_main_site_id() );
		if ( is_multisite() ) {
			$sites[] = self::factory()->blog->create();
		}
		foreach ( array( 'pending', 'active', 'alumni', 'none' ) as $tier ) {
			ec_users_set_team_tier( $user_id, $tier );
			$this->assertSame( 'active' === $tier, ec_is_team_member( $user_id ) );
			$this->assertSame( $tier, ec_users_get_team_tier( $user_id ) );
			foreach ( $sites as $site_id ) {
				$user = new WP_User( $user_id, '', $site_id );
				$this->assertSame(
					isset( EC_USERS_TEAM_TIER_ROLES[ $tier ] ) ? array( EC_USERS_TEAM_TIER_ROLES[ $tier ] ) : array(),
					array_values( array_intersect( $user->roles, EC_USERS_TEAM_TIER_ROLES ) )
				);
				$this->assertSame( in_array( $tier, array( 'active', 'pending' ), true ), user_can_for_site( $user_id, $site_id, 'access_studio' ) );
			}
			$this->assertContains( 'author', ( new WP_User( $user_id ) )->roles );
			$badges = array_column( ec_get_user_badges( $user_id ), 'title', 'key' );
			$this->assertSame( 'alumni' === $tier ? 'Alumni' : null, $badges['alumni'] ?? null );
			$this->assertSame( 'active' === $tier, isset( $badges['team_member'] ) );
		}
	}

	public function test_trusted_team_invite_starts_pending_but_signup_label_is_not_a_grant(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Network-admin invitation requires multisite.' );
		}
		$admin = self::factory()->user->create();
		grant_super_admin( $admin );
		wp_set_current_user( $admin );

		try {
			$input = array(
				'username'            => 'team-invite-test',
				'password'            => wp_generate_password(),
				'email'               => 'team-invite-test@example.com',
				'registration_source' => 'team_invite',
				'provisioned'         => true,
			);
			$invited = extrachill_users_ability_create_user( $input );
			$this->assertIsInt( $invited );
			$this->assertSame( 'pending', ec_users_get_team_tier( $invited ) );
		} finally {
			revoke_super_admin( $admin );
			wp_set_current_user( 0 );
		}

		$input['username'] = 'public-signup-test';
		$input['email']    = 'public-signup-test@example.com';
		$signup            = extrachill_users_ability_create_user( $input );
		$this->assertIsInt( $signup );
		$this->assertSame( 'none', ec_users_get_team_tier( $signup ) );
	}

	public function test_publishing_on_main_promotes_pending_author(): void {
		add_action( 'transition_post_status', 'ec_users_promote_pending_author', 10, 3 );
		$user_id = self::factory()->user->create();
		ec_users_set_team_tier( $user_id, 'pending' );
		$post_id = self::factory()->post->create(
			array(
				'post_author' => $user_id,
				'post_status' => 'pending',
			)
		);
		$this->assertSame( 'pending', ec_users_get_team_tier( $user_id ) );

		if ( is_multisite() ) {
			$subsite = self::factory()->blog->create();
			switch_to_blog( $subsite );
			try {
				self::factory()->post->create(
					array(
						'post_author' => $user_id,
						'post_status' => 'publish',
					)
				);
			} finally {
				restore_current_blog();
			}
			$this->assertSame( 'pending', ec_users_get_team_tier( $user_id ) );
		}

		wp_publish_post( $post_id );
		$this->assertSame( 'active', ec_users_get_team_tier( $user_id ) );
		$this->assertSame( $user_id, (int) get_post( $post_id )->post_author );
	}

	public function test_sweep_is_idempotent_and_respects_invite_age_activity_locks_and_super_admins(): void {
		$users = array();
		foreach ( array( 'expired', 'fresh', 'inactive', 'locked', 'online', 'published', 'admin' ) as $kind ) {
			$users[ $kind ] = self::factory()->user->create( array( 'user_registered' => '2020-01-01 00:00:00' ) );
			ec_users_set_team_tier( $users[ $kind ], in_array( $kind, array( 'expired', 'fresh' ), true ) ? 'pending' : 'active' );
		}
		update_user_meta( $users['expired'], 'extrachill_team_pending_since', time() - 91 * DAY_IN_SECONDS );
		update_user_meta( $users['locked'], 'extrachill_team_tier_locked', '1' );
		update_user_meta( $users['online'], 'last_active', time() );
		self::factory()->post->create(
			array(
				'post_author' => $users['published'],
				'post_status' => 'publish',
			)
		);
		if ( is_multisite() ) {
			grant_super_admin( $users['admin'] );
		} else {
			( new WP_User( $users['admin'] ) )->add_role( 'administrator' );
		}

		try {
			$plan = array_column( ec_users_sweep_team_tiers( true ), 'to', 'user_id' );
			$this->assertSame( 'none', $plan[ $users['expired'] ] );
			$this->assertSame( 'alumni', $plan[ $users['inactive'] ] );
			foreach ( array( 'fresh', 'locked', 'online', 'published', 'admin' ) as $kind ) {
				$this->assertArrayNotHasKey( $users[ $kind ], $plan );
			}
			$this->assertTrue( ec_is_team_member( $users['admin'] ) );
			$this->assertSame( 'pending', ec_users_get_team_tier( $users['expired'] ) );
			$this->assertSame( 'active', ec_users_get_team_tier( $users['inactive'] ) );
			$this->assertSame( $plan, array_column( ec_users_sweep_team_tiers(), 'to', 'user_id' ) );
			$this->assertSame( 'none', ec_users_get_team_tier( $users['expired'] ) );
			$this->assertInstanceOf( WP_User::class, get_userdata( $users['expired'] ) );
			$this->assertSame( 'alumni', ec_users_get_team_tier( $users['inactive'] ) );
			$this->assertSame( array(), ec_users_sweep_team_tiers( true ) );
		} finally {
			if ( is_multisite() ) {
				revoke_super_admin( $users['admin'] );
			}
		}
	}
}
