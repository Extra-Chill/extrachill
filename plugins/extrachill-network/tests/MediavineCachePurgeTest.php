<?php
/**
 * Tests for Mediavine-triggered page-cache purges of the current site.
 *
 * @package ExtraChillNetwork
 */

declare( strict_types=1 );


require_once __DIR__ . '/support/NetworkSiteFixtures.php';

/**
 * Drives purges through real option writes and plugin status changes.
 *
 * @group ads
 */
class MediavineCachePurgeTest extends WP_UnitTestCase {
	use NetworkSiteFixtures {
		set_up as private set_up_network_sites;
	}

	private const PLUGIN = 'mediavine-control-panel/mediavine-control-panel.php';

	/**
	 * Blogs whose cache was flushed, in order.
	 *
	 * @var int[]
	 */
	private array $purged = array();

	protected static function network_site_keys(): array {
		return array( 'events', 'wire' );
	}

	public function set_up() {
		$this->set_up_network_sites();
		remove_all_actions( 'extrachill_cache_flush' );
		add_action(
			'extrachill_cache_flush',
			function (): void {
				$this->purged[] = get_current_blog_id();
			}
		);
	}

	public function test_only_verified_frontend_options_register_hooks(): void {
		$expected = array(
			'mcp_include_script_wrapper',
			'mcp_site_id',
			'mcp_launch_mode',
			'mcp_offering_domain',
			'mcp_offering_code',
			'mcp_enable_gpt_snippet',
			'mcp_mcm_code',
			'mcp_mcm_approval',
			'mcp_google',
			'mcp_enable_web_story_ads',
			'mcp_adunit_name',
		);
		$this->assertSame( $expected, array_keys( extrachill_mediavine_frontend_option_defaults() ) );
		foreach ( $expected as $option ) {
			$this->assertNotFalse( has_action( "update_option_{$option}", 'extrachill_mediavine_purge_on_frontend_option_update' ), $option );
			$this->assertNotFalse( has_action( "add_option_{$option}", 'extrachill_mediavine_purge_on_frontend_option_add' ), $option );
		}
		$this->assertFalse( has_action( 'update_option_mcp_version' ) );
		$this->assertFalse( has_action( 'update_option_mcp_txt_redirections_check_in_progress' ) );
	}

	public function test_semantically_unchanged_values_do_not_purge(): void {
		add_option( 'mcp_offering_domain', 'mediavine.com' );
		add_option( 'mcp_include_script_wrapper', '1' );
		add_option( 'mcp_launch_mode', 1 );
		update_option( 'mcp_include_script_wrapper', true );
		update_option( 'mcp_launch_mode', 'yes' );

		$this->assertSame( 'yes', get_option( 'mcp_launch_mode' ) );
		$this->assertSame( array(), $this->purged );
	}

	public function test_changes_purge_only_the_current_site(): void {
		foreach ( array( 'main', 'events', 'wire' ) as $key ) {
			$this->on_site(
				$key,
				static function () use ( $key ): void {
					add_option( 'mcp_site_id', '' );
					update_option( 'mcp_site_id', "site-{$key}" );
				}
			);
		}
		$this->assertSame( array( 1, 7, 11 ), $this->purged );

		add_option( 'mcp_offering_code', 'journey' );
		$this->assertSame( array( 1, 7, 11, 1 ), $this->purged, 'Adding a non-default value purges.' );
	}

	public function test_unrelated_options_do_not_purge(): void {
		add_option( 'mcp_version', '2.10.8' );
		update_option( 'mcp_version', '2.10.9' );
		$this->assertSame( array(), $this->purged );
	}

	public function test_only_per_site_plugin_status_changes_purge(): void {
		$this->on_site(
			'events',
			function (): void {
				// activate_plugin() needs the vendor files; core fires this action.
				do_action( 'activated_plugin', self::PLUGIN, false );
				$this->assertSame( array( 7 ), $this->purged );

				update_option( 'active_plugins', array( self::PLUGIN, 'other-plugin/other-plugin.php' ) );
				deactivate_plugins( 'other-plugin/other-plugin.php' );
				$this->assertSame( array( 7 ), $this->purged, 'Another plugin does not purge.' );
				deactivate_plugins( self::PLUGIN );
				$this->assertSame( array( 7, 7 ), $this->purged );
			}
		);

		do_action( 'activated_plugin', self::PLUGIN, true );
		$this->assertSame( array( 7, 7 ), $this->purged, 'Network activation is outside the site-scoped adapter.' );
	}

	public function test_inactive_cache_integration_is_a_safe_no_op(): void {
		remove_all_actions( 'extrachill_cache_flush' );
		$before = did_action( 'extrachill_cache_flush' );
		add_option( 'mcp_offering_domain', 'journeymv.com' );

		$this->assertSame( 'journeymv.com', get_option( 'mcp_offering_domain' ) );
		$this->assertSame( $before, did_action( 'extrachill_cache_flush' ) );
		$this->assertSame( array(), $this->purged );
	}
}
