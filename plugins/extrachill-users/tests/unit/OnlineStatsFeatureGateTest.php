<?php
/**
 * The footer online-stats card is gated by the `online_stats` feature (#2719).
 *
 * @package ExtraChill\Users
 */

require_once dirname( __DIR__ ) . '/support/fixtures.php';

if ( ! function_exists( 'ec_icon' ) ) {
	/**
	 * Stand in for the theme icon helper in the plugin-only test runtime.
	 *
	 * @param string $icon_id Icon identifier.
	 * @param string $css_class Optional CSS class.
	 * @return string Icon markup.
	 */
	function ec_icon( $icon_id, $css_class = '' ): string {
		return '<svg></svg>';
	}
}

/**
 * Verify the footer card and its stylesheet follow the `online_stats` rollout tier.
 */
class Test_Online_Stats_Feature_Gate extends WP_UnitTestCase {
	// phpcs:disable Squiz.Commenting.FunctionComment.Missing

	public static function wpSetUpBeforeClass(): void {
		ec_users_tests_ensure_site( (int) ec_get_blog_id( 'community' ) );
	}

	protected function setUp(): void {
		parent::setUp();
		require_once dirname( __DIR__, 2 ) . '/inc/footer/online-users-stats.php';
		require_once dirname( __DIR__, 2 ) . '/inc/assets.php';
		delete_site_option( 'ec_feature_tier_online_stats' );
	}

	protected function tearDown(): void {
		delete_site_option( 'ec_feature_tier_online_stats' );
		wp_dequeue_style( 'extrachill-users-online-users' );
		wp_deregister_style( 'extrachill-users-online-users' );
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	private function render_footer_hook(): string {
		ob_start();
		do_action( 'extrachill_before_footer' );
		return (string) ob_get_clean();
	}

	private function online_css_enqueued(): bool {
		wp_dequeue_style( 'extrachill-users-online-users' );
		wp_deregister_style( 'extrachill-users-online-users' );
		extrachill_users_enqueue_avatar_menu_assets();
		return wp_style_is( 'extrachill-users-online-users', 'enqueued' );
	}

	public function test_feature_registers_public_ceiling_and_admin_start(): void {
		$state = ec_feature_rollout_state( 'online_stats' );

		$this->assertTrue( ec_feature_is_registered( 'online_stats' ) );
		$this->assertSame( 'public', $state['ceiling'] );
		$this->assertSame( 'admin', $state['default_tier'] );
		$this->assertNull( $state['stored_tier'] );
		$this->assertSame( 'admin', $state['effective_tier'] );
	}

	public function test_footer_hook_uses_gated_renderer(): void {
		$this->assertFalse( has_action( 'extrachill_before_footer', 'extrachill_users_display_online_stats' ) );
		$this->assertNotFalse( has_action( 'extrachill_before_footer', 'extrachill_users_maybe_display_online_stats' ) );
	}

	public function test_hidden_for_logged_out_visitors(): void {
		wp_set_current_user( 0 );

		$this->assertFalse( extrachill_users_online_stats_enabled() );
		$this->assertStringNotContainsString( 'online-stats-card', $this->render_footer_hook() );
		$this->assertFalse( $this->online_css_enqueued() );
	}

	public function test_hidden_for_non_admin_users(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$this->assertFalse( extrachill_users_online_stats_enabled() );
		$this->assertStringNotContainsString( 'online-stats-card', $this->render_footer_hook() );
		$this->assertFalse( $this->online_css_enqueued() );
	}

	public function test_shown_for_admins(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertTrue( extrachill_users_online_stats_enabled() );
		$this->assertStringContainsString( 'online-stats-card', $this->render_footer_hook() );
		$this->assertTrue( $this->online_css_enqueued() );
	}

	public function test_shown_for_everyone_once_tier_is_public(): void {
		$this->assertTrue( ec_feature_set_tier( 'online_stats', 'public' ) );
		$this->assertSame( 'public', ec_feature_tier( 'online_stats' ) );

		wp_set_current_user( 0 );
		$this->assertStringContainsString( 'online-stats-card', $this->render_footer_hook() );
		$this->assertTrue( $this->online_css_enqueued() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertStringContainsString( 'online-stats-card', $this->render_footer_hook() );
		$this->assertTrue( $this->online_css_enqueued() );
	}
}
