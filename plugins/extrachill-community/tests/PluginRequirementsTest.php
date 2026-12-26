<?php
/**
 * The plugin header: WordPress must accept network-active siblings as Community's requirements.
 *
 * @package ExtraChillCommunity
 */

final class PluginRequirementsTest extends WP_UnitTestCase {
	private const NETWORK_PLUGINS = array( 'extrachill-network/extrachill-network.php', 'extrachill-users/extrachill-users.php' );

	/** Community's requirements with bbPress active on this site and these plugins active network-wide. */
	private function requirements( array $network_plugins ) {
		update_option( 'active_plugins', array( 'bbpress/bbpress.php' ) );
		update_site_option( 'active_sitewide_plugins', array_fill_keys( $network_plugins, time() ) );
		WP_Plugin_Dependencies::initialize();
		return validate_plugin_requirements( plugin_basename( EXTRACHILL_COMMUNITY_PLUGIN_FILE ) );
	}

	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}

	public function test_network_active_plugins_satisfy_the_header(): void {
		$this->assertTrue( $this->requirements( self::NETWORK_PLUGINS ) );
	}

	public function test_a_missing_network_plugin_blocks_activation(): void {
		foreach ( self::NETWORK_PLUGINS as $missing ) {
			$result = $this->requirements( array_diff( self::NETWORK_PLUGINS, array( $missing ) ) );
			$this->assertWPError( $result, $missing );
			$this->assertSame( 'plugin_missing_dependencies', $result->get_error_code() );
		}
	}
}
