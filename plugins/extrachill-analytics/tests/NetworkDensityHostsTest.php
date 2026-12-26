<?php
/**
 * Tests for the Data Machine Business network-density host scope (#242).
 *
 * @package ExtraChill\Analytics
 */

require_once __DIR__ . '/class-extrachill-analytics-test-case.php';

/**
 * Verify the consumer-owned network scope passed to Data Machine Business.
 */
final class NetworkDensityHostsTest extends Extrachill_Analytics_TestCase {
	/**
	 * The DMB extension point is registered at plugin load.
	 */
	public function test_network_density_filter_is_registered(): void {
		$this->assertSame( 10, has_filter( 'datamachine_network_density_hosts', 'extrachill_analytics_network_density_hosts' ) );
	}

	/**
	 * Canonical discovery replaces earlier values with normalized active hosts.
	 */
	public function test_real_filter_composition_uses_canonical_active_multisite_hosts(): void {
		add_filter(
			'datamachine_network_density_hosts',
			static function () {
				return array( 'earlier.example' );
			},
			5
		);

		$community = $this->create_blog( 'community.example.org' );
		$events    = $this->create_blog( 'events.example.org' );
		$studio    = $this->create_blog( 'studio.example.org' );
		update_blog_status( $studio, 'archived', 1 );

		$hosts = apply_filters( 'datamachine_network_density_hosts', array() );
		foreach ( array( 1, $community, $events ) as $blog_id ) {
			$this->assertContains( wp_parse_url( get_home_url( $blog_id ), PHP_URL_HOST ), $hosts );
		}
		$this->assertContains( 'community.example.org', $hosts );
		$this->assertNotContains( 'studio.example.org', $hosts, 'Archived sites are not active hosts.' );
		$this->assertNotContains( 'earlier.example', $hosts );
	}

	/**
	 * A missing canonical result preserves earlier valid filter contributions.
	 */
	public function test_real_filter_composition_falls_back_to_earlier_hosts(): void {
		add_filter( 'sites_pre_query', '__return_empty_array' );
		add_filter(
			'datamachine_network_density_hosts',
			static function () {
				return array( 'fallback.example' );
			},
			5
		);

		$this->assertSame(
			array( 'fallback.example' ),
			apply_filters( 'datamachine_network_density_hosts', array() )
		);
	}
}
