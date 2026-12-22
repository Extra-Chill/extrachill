<?php
/**
 * Explicit wp-admin access, per-person grants and front-end team navigation.
 *
 * Runs against real sites, roles and user capabilities. Requests are made from
 * Community, a subsite, because grants live on the main site.
 *
 * @package ExtraChill\Users
 */

require_once dirname( __DIR__ ) . '/support/fixtures.php';

/**
 * Verify who may enter wp-admin and where everyone else is sent.
 */
class Test_Wp_Admin_Access extends WP_UnitTestCase {
	// phpcs:disable Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.VariableComment.Missing

	private const SOCIALS_ROLE = 'ec_test_socials_editor';

	private int $main;
	private int $community;
	private int $studio;
	private array $globals = array();

	public static function wpSetUpBeforeClass(): void {
		foreach ( array( 'main', 'community', 'studio' ) as $site ) {
			ec_users_tests_ensure_site( (int) ec_get_blog_id( $site ) );
		}
		require_once ABSPATH . WPINC . '/class-wp-admin-bar.php';
	}

	protected function setUp(): void {
		parent::setUp();
		$this->main      = (int) ec_get_blog_id( 'main' );
		$this->community = (int) ec_get_blog_id( 'community' );
		$this->studio    = (int) ec_get_blog_id( 'studio' );
		foreach ( array( 'pagenow', 'show_admin_bar', 'current_screen' ) as $name ) {
			$this->globals[ $name ] = $GLOBALS[ $name ] ?? null;
		}
		add_filter(
			'wp_redirect',
			static function ( $location ) {
				throw new RuntimeException( (string) $location ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test-only redirect capture.
			}
		);
		switch_to_blog( $this->community );
	}

	protected function tearDown(): void {
		$_POST = array();
		wp_set_current_user( 0 );
		remove_role( self::SOCIALS_ROLE );
		while ( ms_is_switched() ) {
			restore_current_blog();
		}
		foreach ( $this->globals as $name => $value ) {
			$GLOBALS[ $name ] = $value;
		}
		parent::tearDown();
	}

	/** Every site on the test network, as the grant writers report them. */
	private function sites( array $except = array() ): array {
		$sites = array_map(
			'intval',
			get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			)
		);
		return array_values( array_diff( $sites, $except ) );
	}

	/** Create a user who is an administrator, granted, a team member, or none of these. */
	private function person( string $kind ): int {
		$user_id = (int) self::factory()->user->create();
		if ( 'administrator' === $kind ) {
			add_user_to_blog( $this->community, $user_id, 'administrator' );
		} elseif ( 'granted' === $kind ) {
			ec_grant_wp_admin( $user_id );
		} elseif ( 'team' === $kind ) {
			ec_users_grant_team_role( $user_id, false );
		}
		return $user_id;
	}

	/** Run the wp-admin gate and return where it redirects, or null. */
	private function backend_redirect(): ?string {
		set_current_screen( 'dashboard' );
		try {
			extrachill_redirect_admin();
			return null;
		} catch ( RuntimeException $redirect ) {
			return $redirect->getMessage();
		} finally {
			set_current_screen( 'front' );
		}
	}

	private function admin_bar(): WP_Admin_Bar {
		$bar = new WP_Admin_Bar();
		foreach ( array( 'dashboard', 'edit', 'new-content', 'updates', 'comments', 'site-name', 'my-account', 'user-info', 'edit-profile', 'plugin-node' ) as $id ) {
			$bar->add_node(
				array(
					'id'    => $id,
					'title' => $id,
					'href'  => admin_url( 'profile.php' ),
				)
			);
		}
		$bar->add_node(
			array(
				'id'    => 'logout',
				'title' => 'Log Out',
				'href'  => wp_login_url() . '?action=logout',
			)
		);
		return $bar;
	}

	public function test_wp_admin_grant_is_network_wide_and_idempotent(): void {
		$user_id = $this->person( 'none' );

		$this->assertFalse( ec_user_has_wp_admin_grant( $user_id ) );
		$this->assertSame( $this->sites(), ec_grant_wp_admin( $user_id ) );
		$this->assertContains( $this->studio, $this->sites() );
		$this->assertSame( array(), ec_grant_wp_admin( $user_id ) );
		$this->assertTrue( ec_user_has_wp_admin_grant( $user_id ), 'The grant is readable from a subsite.' );
		$this->assertTrue( ec_users_can_access_wp_admin( new WP_User( $user_id ) ) );

		$this->assertSame( $this->sites(), ec_revoke_wp_admin( $user_id ) );
		$this->assertSame( array(), ec_revoke_wp_admin( $user_id ) );
		$this->assertFalse( ec_users_can_access_wp_admin( new WP_User( $user_id ) ) );
		$this->assertSame( $this->community, get_current_blog_id(), 'Capability writes restore the original site.' );
	}

	public function test_wp_admin_revocation_clears_explicit_denials(): void {
		$user_id = $this->person( 'none' );
		switch_to_blog( $this->studio );
		( new WP_User( $user_id ) )->add_cap( EC_WP_ADMIN_CAP, false );
		restore_current_blog();

		$this->assertSame( array( $this->studio ), ec_revoke_wp_admin( $user_id ) );

		switch_to_blog( $this->studio );
		$caps = ( new WP_User( $user_id ) )->caps;
		restore_current_blog();
		$this->assertArrayNotHasKey( EC_WP_ADMIN_CAP, $caps );
	}

	public function test_review_grant_is_read_from_the_main_site(): void {
		$user_id = $this->person( 'none' );
		( new WP_User( $user_id ) )->add_cap( 'review_submissions' );
		wp_set_current_user( $user_id );

		$this->assertFalse( ec_can_review_submissions(), 'A grant on a subsite alone is not enough.' );
		$this->assertSame( $this->sites( array( $this->community ) ), ec_grant_review_submissions( $user_id ), 'Only missing sites are written.' );
		$this->assertTrue( ec_can_review_submissions() );
		$this->assertSame( $this->community, get_current_blog_id() );
		$this->assertSame( $this->sites(), ec_revoke_review_submissions( $user_id ) );
		$this->assertFalse( ec_can_review_submissions() );
	}

	public function test_brand_socials_grant_respects_role_access(): void {
		$user_id = $this->person( 'none' );
		add_role( self::SOCIALS_ROLE, 'Socials', array( EC_BRAND_SOCIALS_CAP => true ) );
		add_user_to_blog( $this->community, $user_id, self::SOCIALS_ROLE );

		$this->assertSame( $this->sites( array( $this->community ) ), ec_grant_brand_socials( $user_id ), 'A site where a role already gives access is skipped.' );
		$this->assertSame( array(), ec_grant_brand_socials( $user_id ) );
		$this->assertSame( $this->sites(), ec_revoke_brand_socials( $user_id ) );
		$this->assertTrue( ( new WP_User( $user_id ) )->has_cap( EC_BRAND_SOCIALS_CAP ), 'Revoking keeps role-derived access.' );
	}

	/**
	 * @dataProvider people
	 */
	public function test_wp_admin_policy( string $kind, bool $allowed, bool $sees_bar ): void {
		$user_id = $this->person( $kind );
		wp_set_current_user( $user_id );
		$user        = new WP_User( $user_id );
		$destination = 'team' === $kind ? get_home_url( $this->studio, '/' ) : home_url( '/' );

		$this->assertSame( $allowed, ec_users_can_access_wp_admin() );

		set_current_screen( 'front' );
		$GLOBALS['show_admin_bar'] = true; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored in tearDown().
		extrachill_hide_admin_bar_for_non_admins();
		$this->assertSame( $sees_bar, is_admin_bar_showing() );

		$GLOBALS['pagenow'] = 'index.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored in tearDown().
		$this->assertSame( $allowed ? null : $destination, $this->backend_redirect() );
		$this->assertSame( $allowed ? '/wp-admin/' : $destination, extrachill_prevent_admin_auth_redirect( '/wp-admin/', '', $user ) );
		$this->assertSame( '/events/', extrachill_prevent_admin_auth_redirect( '/events/', '/events/', $user ), 'Front-end continuations are kept.' );
	}

	/** Who is signing in, whether wp-admin is open to them, and whether they see the bar. */
	public static function people(): array {
		return array(
			'administrator'   => array( 'administrator', true, true ),
			'explicit grant'  => array( 'granted', true, true ),
			'team member'     => array( 'team', false, true ),
			'ordinary member' => array( 'none', false, false ),
		);
	}

	/**
	 * @dataProvider backend_people
	 */
	public function test_admin_bar_is_untouched_for_wp_admin_users( string $kind ): void {
		wp_set_current_user( $this->person( $kind ) );
		$bar    = $this->admin_bar();
		$before = $bar->get_nodes();

		ec_users_trim_team_admin_bar( $bar );

		$this->assertEquals( $before, $bar->get_nodes() );
	}

	public static function backend_people(): array {
		return array(
			'administrator'  => array( 'administrator' ),
			'explicit grant' => array( 'granted' ),
		);
	}

	public function test_team_admin_bar_has_only_front_end_links(): void {
		wp_set_current_user( $this->person( 'team' ) );
		$bar = $this->admin_bar();

		ec_users_trim_team_admin_bar( $bar );

		$this->assertSame( get_home_url( $this->studio, '/' ), $bar->get_node( 'studio' )->href );
		$this->assertNotNull( $bar->get_node( 'logout' ) );
		$this->assertSame( ec_get_site_url( 'community' ) . '/settings', $bar->get_node( 'my-account' )->href );
		foreach ( $bar->get_nodes() as $node ) {
			$this->assertStringNotContainsString( '/wp-admin', (string) $node->href, $node->id );
		}
	}

	public function test_editable_main_post_links_to_studio(): void {
		restore_current_blog();
		$post_id = self::factory()->post->create( array( 'post_author' => self::factory()->user->create() ) );
		$user_id = $this->person( 'team' );
		( new WP_User( $user_id ) )->add_role( 'editor' );
		wp_set_current_user( $user_id );
		$this->go_to( get_permalink( $post_id ) );
		$bar = $this->admin_bar();

		ec_users_trim_team_admin_bar( $bar );

		$this->assertSame( $this->main, get_current_blog_id() );
		$this->assertSame( get_home_url( $this->studio, '/' ), $bar->get_node( 'edit' )->href );
	}

	public function test_ajax_and_admin_post_stay_open_to_team_members(): void {
		wp_set_current_user( $this->person( 'team' ) );

		$GLOBALS['pagenow'] = 'admin-post.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored in tearDown().
		$this->assertNull( $this->backend_redirect() );

		$GLOBALS['pagenow'] = 'index.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored in tearDown().
		$this->assertNotNull( $this->backend_redirect() );
		add_filter( 'wp_doing_ajax', '__return_true' );
		$this->assertNull( $this->backend_redirect() );
	}

	public function test_team_role_has_no_implicit_admin_caps(): void {
		$this->assertArrayNotHasKey( 'access_wp_admin', ec_users_get_team_role_caps() );
		$this->assertArrayNotHasKey( 'access_admin_bar', ec_users_get_team_role_caps() );
	}

	public function test_only_super_admins_save_the_network_grant_field(): void {
		$user_id = $this->person( 'none' );
		$editor  = $this->person( 'administrator' );
		$action  = 'ec_wp_admin_grant_' . $user_id;
		set_current_screen( 'user-edit-network' );
		$this->assertTrue( is_network_admin() );

		wp_set_current_user( $editor );
		$_POST = array(
			'ec_wp_admin_grant_nonce' => wp_create_nonce( $action ),
			'ec_wp_admin_grant'       => '1',
		);
		ec_users_save_wp_admin_profile_field( $user_id );
		$this->assertFalse( ec_user_has_wp_admin_grant( $user_id ), 'A site administrator cannot save the grant.' );

		grant_super_admin( $editor );
		wp_set_current_user( 0 );
		wp_set_current_user( $editor );
		$_POST['ec_wp_admin_grant_nonce'] = 'invalid';
		ec_users_save_wp_admin_profile_field( $user_id );
		$this->assertFalse( ec_user_has_wp_admin_grant( $user_id ), 'An invalid nonce cannot save the grant.' );

		$_POST['ec_wp_admin_grant_nonce'] = wp_create_nonce( $action );
		ec_users_save_wp_admin_profile_field( $user_id );
		$this->assertTrue( ec_user_has_wp_admin_grant( $user_id ) );

		unset( $_POST['ec_wp_admin_grant'] );
		ec_users_save_wp_admin_profile_field( $user_id );
		$this->assertFalse( ec_user_has_wp_admin_grant( $user_id ), 'An unchecked field revokes.' );
	}
}
