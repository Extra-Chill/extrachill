<?php
/**
 * Tests for the breadcrumb network dropdown, its tracking and its experiment.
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

	private const EXPERIMENT = 'network-dropdown-everywhere';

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
		extrachill_network_register_dropdown_experiment_script();
		extrachill_network_dropdown_experiment_pending( '' );
	}

	public function tear_down() {
		$GLOBALS['wp_script_modules'] = $this->original_modules;
		$GLOBALS['current_screen']    = null;
		extrachill_network_dropdown_experiment_pending( '' );
		wp_dequeue_script( 'extrachill-network-dropdown-experiment' );
		wp_deregister_script( 'extrachill-network-dropdown-experiment' );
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

	public function test_experiment_ships_inactive(): void {
		$definition = extrachill_normalize_experiment_definition( extrachill_network_register_dropdown_experiment( array() )[ self::EXPERIMENT ], self::EXPERIMENT );
		$this->assertIsArray( $definition );
		$this->assertSame( 3, $definition['definition_version'] );
		$this->assertSame(
			array(
				'control'   => 50,
				'treatment' => 50,
			),
			$definition['variants']
		);

		$listed = array_column( extrachill_list_experiments()['items'], 'state', 'key' );
		$this->assertSame( 'inactive', $listed[ self::EXPERIMENT ] );
		$this->assertSame( 'ROOT', $this->render_root( 'ROOT' ) );
		$this->assertSame( '', extrachill_network_dropdown_experiment_pending() );
	}

	public function test_main_site_wraps_the_root_and_prepares_a_blog_dropdown(): void {
		$this->activate_experiment();
		$root      = '<a href="https://extrachill.com">Extra Chill</a>';
		$html      = $this->render_root( $root );
		$treatment = extrachill_network_dropdown_experiment_pending();

		$this->assertStringStartsWith( '<span class="ec-network-dropdown-experiment" data-ec-experiment-key', $html );
		$this->assertStringEndsWith( '>' . $root . '</span>', $html );
		$this->assertStringNotContainsString( 'ec-network-dropdown-experiment-control', $html );
		$this->assertStringNotContainsString( 'hidden', $html, 'The measured wrapper is visible for both arms.' );
		$this->assertStringNotContainsString( 'inert', $html );
		$this->assertStringContainsString( 'data-ec-experiment-key="' . self::EXPERIMENT . '"', $html );
		$this->assertStringContainsString( 'data-ec-experiment-variant="control"', $html );

		$this->assertStringStartsWith( '<span class="ec-network-dropdown-experiment-treatment" hidden inert aria-hidden="true"> › ', $treatment );
		$this->assertStringNotContainsString( 'data-ec-experiment', $treatment );
		$this->assertStringContainsString( 'data-ec-track="network-dropdown-open"', $treatment );
		$this->assertStringContainsString( 'data-ec-track="network-dropdown-link"', $treatment );
		$this->assertStringContainsString( '>Community</a>', $treatment );
		$this->assertMatchesRegularExpression( '/<button[^>]*>\s*Blog/', $treatment );
		$this->assertSame( 'Blog', extrachill_network_dropdown_current_label() );

		$this->assertSame( $treatment, $this->render_after_root() );
		$this->assertSame( '', $this->render_after_root(), 'The treatment is emitted once.' );
	}

	public function test_subsite_swaps_its_crumb_instead_of_repeating_it(): void {
		$this->activate_experiment();
		switch_to_blog( (int) ec_get_blog_id( 'community' ) );
		$root      = '<a href="https://extrachill.com">Extra Chill</a> › <a href="https://community.extrachill.com">Community</a>';
		$html      = $this->render_root( $root );
		$treatment = extrachill_network_dropdown_experiment_pending();

		$this->assertSame( 'Community', extrachill_network_dropdown_current_label() );
		$this->assertStringStartsWith( '<span class="ec-network-dropdown-experiment" ', $html );
		$this->assertStringContainsString( '><a href="https://extrachill.com">Extra Chill</a></span>', $html );
		$this->assertStringEndsWith( '<span class="ec-network-dropdown-experiment-control"> › <a href="https://community.extrachill.com">Community</a></span>', $html );
		$this->assertSame( wp_strip_all_tags( $root ), wp_strip_all_tags( $html ) );
		$this->assertMatchesRegularExpression( '/<button[^>]*>\s*Community/', $treatment );
		$this->assertStringNotContainsString( '>Community</a>', $treatment );
		$text = wp_strip_all_tags( '<a>Extra Chill</a>' . preg_replace( '/<ul.*<\/ul>/s', '', $treatment ) );
		$this->assertSame( 'Extra Chill › Community', preg_replace( '/\s+/', ' ', $text ) );

		$other = $this->render_root( '<a href="https://extrachill.com">Extra Chill</a> › <a href="https://elsewhere.example.com">Elsewhere</a>' );
		$this->assertStringContainsString( 'ec-network-dropdown-experiment', $other );
		$this->assertStringNotContainsString( 'ec-network-dropdown-experiment-control', $other );
	}

	public function test_split_root_finds_only_the_current_site_crumb(): void {
		switch_to_blog( (int) ec_get_blog_id( 'community' ) );
		$prefix = '<a href="https://extrachill.com">Extra Chill</a>';
		$crumb  = ' › <a href="https://community.extrachill.com">Community</a>';
		$entity = ' &rsaquo; <a href="https://community.extrachill.com/">Community</a>';
		$lone   = '<a href="https://community.extrachill.com">Community</a>';

		$this->assertSame( array( $prefix, $crumb ), extrachill_network_dropdown_split_root( $prefix . $crumb ) );
		$this->assertSame( array( $prefix, $entity ), extrachill_network_dropdown_split_root( $prefix . $entity ) );
		$this->assertSame( array( $lone, '' ), extrachill_network_dropdown_split_root( $lone ) );
	}

	public function test_existing_dropdown_and_admin_requests_are_excluded(): void {
		$this->activate_experiment();
		$this->assertNotSame( 'ROOT', $this->render_root( 'ROOT' ) );

		$existing = static fn() => '<span class="network-dropdown-target">Community</span>';
		add_filter( 'extrachill_breadcrumbs_override_trail', $existing );
		$this->assertSame( 'ROOT', $this->render_root( 'ROOT' ) );
		$this->assertSame( '', extrachill_network_dropdown_experiment_pending() );
		remove_filter( 'extrachill_breadcrumbs_override_trail', $existing );

		set_current_screen( 'dashboard' );
		$this->assertSame( 'ROOT', $this->render_root( 'ROOT' ) );
		$GLOBALS['current_screen'] = null;

		$context = array(
			'blog_id'           => 1,
			'existing_dropdown' => '0',
		);
		$this->assertTrue( extrachill_network_dropdown_experiment_eligible( $context, 'breadcrumb-network-dropdown' ) );
		$context['existing_dropdown'] = '1';
		$this->assertFalse( extrachill_network_dropdown_experiment_eligible( $context, 'breadcrumb-network-dropdown' ) );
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
	 * Default the code-owned definition to active.
	 */
	private function activate_experiment(): void {
		add_filter(
			'extrachill_experiment_definitions',
			static function ( $definitions ) {
				$definitions[ self::EXPERIMENT ]['default_state'] = 'active';
				return $definitions;
			}
		);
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
