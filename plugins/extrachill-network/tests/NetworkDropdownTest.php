<?php
/**
 * Tests for the breadcrumb network dropdown, and its tracking.
 *
 * @package ExtraChillNetwork
 */

declare( strict_types=1 );


require_once __DIR__ . '/support/NetworkSiteFixtures.php';

/**
 * Renders through the real theme dropdown piece.
 *
 * @group network-dropdown
 */
class NetworkDropdownTest extends WP_UnitTestCase {
	use NetworkSiteFixtures {
		set_up as private set_up_network_sites;
	}

	/**
	 * Script module registry in place before the test.
	 *
	 * @var WP_Script_Modules
	 */
	private $original_modules;

	protected static function network_site_keys(): array {
		return array( 'community' );
	}

	public function set_up() {
		$this->set_up_network_sites();
		$theme = WP_PLUGIN_DIR . '/extrachill';
		add_filter( 'template_directory', static fn() => $theme );
		require_once $theme . '/inc/components/ui.php';
		require_once $theme . '/inc/core/icons.php';
		require_once WP_PLUGIN_DIR . '/extrachill-users/inc/team-members.php';

		$this->original_modules = wp_script_modules();
		$this->reset_script_modules();
		extrachill_network_dropdown_pending( '' );
	}

	public function tear_down() {
		$GLOBALS['wp_script_modules'] = $this->original_modules;
		extrachill_network_dropdown_pending( '' );
		parent::tear_down();
	}

	/**
	 * @dataProvider viewers
	 *
	 * @param bool $is_team_member Whether the viewer is on the team.
	 * @param int  $expected_links Other sites listed.
	 */
	public function test_dropdown_declares_tracking( bool $is_team_member, int $expected_links ): void {
		if ( $is_team_member ) {
			ec_users_register_team_role();
			wp_set_current_user( self::factory()->user->create( array( 'role' => EC_USERS_TEAM_ROLE ) ) );
		}
		$this->assertSame( $is_team_member, ec_is_team_member() );

		$html = extrachill_network_dropdown( 'Blog' );

		$this->assertMatchesRegularExpression( '/<span\b[^>]*class="ec-mini-dropdown"[^>]*data-ec-track-placement="network-dropdown"[^>]*>/', $html );
		$this->assertMatchesRegularExpression( '/<button\b[^>]*class="ec-mini-dropdown-toggle network-dropdown-toggle"[^>]*data-ec-track="network-dropdown-open"[^>]*>/', $html );
		$this->assertMatchesRegularExpression( '/<span\b[^>]*class="ec-mini-dropdown"[^>]*aria-expanded="false"[^>]*data-wp-interactive="extrachill\/ui"[^>]*>/', $html );
		$this->assertStringContainsString( 'data-wp-on--click="actions.toggleDropdown"', $html );
		$this->assertStringContainsString( 'extrachill/ui/dropdown', $this->printed_script_modules() );
		$this->assertSame( $expected_links, preg_match_all( '/<a\b[^>]*>/', $html ) );
		$this->assertSame( $expected_links, preg_match_all( '/<a\b[^>]*data-ec-track="network-dropdown-link"[^>]*>/', $html ) );
	}

	/**
	 * @return array<string, array{bool, int}>
	 */
	public static function viewers(): array {
		return array(
			'visitor'     => array( false, 7 ),
			'team member' => array( true, 8 ),
		);
	}

	public function test_fallback_links_to_the_site_home_only_when_given(): void {
		add_filter( 'extrachill_network_dropdown_sites', '__return_empty_array' );

		$this->assertSame(
			'<a href="https://community.extrachill.com/?a=1&#038;b=2">Community &amp; Friends</a>',
			extrachill_network_dropdown( 'Community & Friends', 'https://community.extrachill.com/?a=1&b=2' )
		);
		$this->assertSame( '<span>Community &amp; Friends</span>', extrachill_network_dropdown( 'Community & Friends' ) );
	}

	public function test_inside_page_swaps_its_site_crumb_for_the_dropdown(): void {
		switch_to_blog( (int) ec_get_blog_id( 'community' ) );
		$prefix = '<a href="https://extrachill.com">Extra Chill</a>';

		$this->assertSame( $prefix, $this->render_root( $prefix . ' › <a href="' . esc_url( home_url() ) . '">Community</a>' ) );
		$html = $this->render_after_root();

		$this->assertStringStartsWith( ' › <span', $html );
		$this->assertMatchesRegularExpression( '/<button[^>]*data-ec-track="network-dropdown-open"[^>]*>\s*Community/', $html );
		preg_match_all( '/<a\b[^>]*href="([^"]*)"[^>]*>([^<]*)<\/a>/', $html, $links );
		$this->assertSame( 'Community', $links[2][0], 'The site home stays reachable, listed first.' );
		$this->assertSame( esc_url( home_url() ), $links[1][0] );
		$this->assertSame( 1, count( array_keys( $links[2], 'Community', true ) ) );
		$this->assertContains( 'Blog', $links[2] );
		$this->assertSame( '', $this->render_after_root(), 'The dropdown is printed once.' );
	}

	public function test_blog_crumb_becomes_the_dropdown_on_the_main_site(): void {
		add_filter( 'extrachill_network_dropdown_sites', static fn( $sites ) => array_merge( array( array( 'label' => 'Blog', 'url' => home_url( '/blog' ) ) ), array_slice( $sites, 1 ) ) );
		$prefix = '<a href="' . esc_url( home_url() ) . '">Extra Chill</a>';

		$this->assertSame( $prefix, $this->render_root( $prefix . ' › <a href="' . esc_url( home_url( '/blog' ) ) . '">Blog</a>' ) );
		preg_match_all( '/<a\b[^>]*href="([^"]*)"[^>]*>([^<]*)<\/a>/', $this->render_after_root(), $links );
		$this->assertSame( 'Blog', $links[2][0] );
		$this->assertSame( esc_url( home_url( '/blog' ) ), $links[1][0] );
		$this->assertSame( 1, count( array_keys( $links[2], 'Blog', true ) ) );
	}

	public function test_roots_without_a_site_crumb_are_unchanged(): void {
		$root = '<a href="' . esc_url( home_url() ) . '">Extra Chill</a>';
		$this->assertSame( $root, $this->render_root( $root ) );
		$this->assertSame( '', $this->render_after_root() );
	}

	public function test_split_root_finds_only_the_current_site_crumb(): void {
		switch_to_blog( (int) ec_get_blog_id( 'community' ) );
		$prefix = '<a href="https://extrachill.com">Extra Chill</a>';
		$crumb  = ' › <a href="https://community.extrachill.com">Community</a>';
		$entity = ' &rsaquo; <a href="https://community.extrachill.com/">Community</a>';
		$lone   = '<a href="https://community.extrachill.com">Community</a>';

		$this->assertSame( array( $prefix, $crumb, 'https://community.extrachill.com' ), extrachill_network_dropdown_split_root( $prefix . $crumb ) );
		$this->assertSame( array( $prefix, $entity, 'https://community.extrachill.com' ), extrachill_network_dropdown_split_root( $prefix . $entity ) );
		$this->assertSame( array( $lone, '', '' ), extrachill_network_dropdown_split_root( $lone ) );
	}

	/**
	 * Filter a root crumb the way the theme does.
	 *
	 * @param string $root Root crumb HTML.
	 */
	private function render_root( string $root ): string {
		return (string) apply_filters( 'extrachill_breadcrumbs_root', $root );
	}

	/**
	 * Output of the theme's hook after the root crumb.
	 */
	private function render_after_root(): string {
		ob_start();
		do_action( 'extrachill_breadcrumbs_after_root' );
		return (string) ob_get_clean();
	}

	/**
	 * Start from core's default script modules with nothing enqueued.
	 */
	private function reset_script_modules(): void {
		$GLOBALS['wp_script_modules'] = new WP_Script_Modules();
		wp_default_script_modules();
	}

	/**
	 * Script module tags core prints for the current page.
	 */
	private function printed_script_modules(): string {
		ob_start();
		wp_script_modules()->print_enqueued_script_modules();
		return (string) ob_get_clean();
	}
}
