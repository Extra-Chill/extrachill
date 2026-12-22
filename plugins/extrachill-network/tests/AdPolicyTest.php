<?php
/**
 * Tests for the canonical ad policy and its ability contract.
 *
 * @package ExtraChillNetwork
 */

declare( strict_types=1 );


require_once __DIR__ . '/support/NetworkSiteFixtures.php';

/**
 * Resolves the policy from real site options, requests and memberships.
 *
 * @group ads
 */
class AdPolicyTest extends WP_UnitTestCase {
	use NetworkSiteFixtures;

	protected static function network_site_keys(): array {
		return array( 'community', 'shop', 'artist', 'events', 'newsletter', 'docs', 'wire', 'studio' );
	}

	public function test_migration_defaults_enable_only_main_events_and_wire(): void {
		$this->assertSame( array( 1, 7, 11 ), extrachill_get_ad_enabled_site_ids() );
		foreach ( array( 1, 2, 3, 4, 7, 9, 10, 11, 12 ) as $blog_id ) {
			$this->assertSame(
				in_array( $blog_id, array( 1, 7, 11 ), true ),
				extrachill_get_ad_policy( array( 'blog_id' => $blog_id ) )['site_enabled'],
				"Default eligibility for blog {$blog_id}."
			);
		}
	}

	public function test_saved_site_list_overrides_the_defaults(): void {
		update_site_option( 'extrachill_ad_enabled_site_ids', array( 2 ) );
		$this->activate_delivery();

		$this->assertSame( 'enabled', extrachill_get_ad_policy( array( 'blog_id' => 2 ) )['reason'] );
		$this->assertSame( 'site_disabled', extrachill_get_ad_policy( array( 'blog_id' => 1 ) )['reason'] );
	}

	public function test_route_exclusion_blocks_ads(): void {
		$this->activate_delivery();
		add_filter( 'extrachill_should_block_ads', static fn( $blocked, $context ) => ! empty( $context['is_search'] ), 10, 2 );

		$this->go_to( home_url( '/' ) );
		$this->assertSame( 'enabled', extrachill_get_ad_policy()['reason'] );

		$this->go_to( home_url( '/?s=tour' ) );
		$this->assertTrue( is_search() );
		$policy = extrachill_get_ad_policy();
		$this->assertSame( 'route_blocked', $policy['reason'] );
		$this->assertFalse( $policy['serve_ads'] );

		$explicit = extrachill_get_ad_policy(
			array(
				'blog_id'   => 7,
				'is_search' => true,
			)
		);
		$this->assertSame( 'route_blocked', $explicit['reason'], 'Explicit context works for another site.' );
	}

	public function test_lifetime_member_is_excluded_with_a_stable_reason(): void {
		require_once WP_PLUGIN_DIR . '/extrachill-users/inc/lifetime-membership.php';
		$this->activate_delivery();
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );
		$this->assertSame( 'enabled', extrachill_get_ad_policy()['reason'] );

		update_user_meta( $user_id, 'extrachill_lifetime_membership', array( 'order_id' => 1 ) );
		$policy = extrachill_get_ad_policy();
		$this->assertSame( 'member_benefit', $policy['reason'] );
		$this->assertFalse( $policy['serve_ads'] );
	}

	public function test_post_id_reaches_route_exclusions(): void {
		$this->activate_delivery();
		$post_id = self::factory()->post->create();
		add_filter( 'extrachill_should_block_ads', static fn( $blocked, $context ) => $post_id !== $context['post_id'], 10, 2 );

		$this->go_to( home_url( '/' ) );
		$this->assertSame( 'route_blocked', extrachill_get_ad_policy()['reason'], 'Non-singular requests carry post_id 0.' );
		$this->assertSame( 'enabled', extrachill_get_ad_policy( array( 'post_id' => $post_id ) )['reason'] );

		$this->go_to( get_permalink( $post_id ) );
		$this->assertSame( 'enabled', extrachill_get_ad_policy()['reason'], 'A singular request supplies its own post_id.' );
	}

	public function test_enabled_site_without_delivery_reports_drift(): void {
		$policy = extrachill_get_ad_policy( array( 'blog_id' => 1 ) );
		$this->assertSame( 'integration_unavailable', $policy['reason'] );
		$this->assertSame( 'enabled_without_delivery', $policy['drift'] );
	}

	public function test_disabled_site_with_delivery_reports_drift(): void {
		$this->activate_delivery();
		$policy = extrachill_get_ad_policy( array( 'blog_id' => 2 ) );
		$this->assertSame( 'site_disabled', $policy['reason'] );
		$this->assertSame( 'disabled_with_delivery', $policy['drift'] );
	}

	public function test_ability_returns_the_canonical_policy(): void {
		$this->activate_delivery();
		$ability = wp_get_ability( 'extrachill/get-ad-policy' );
		$output  = $ability->execute( array( 'blog_id' => 7 ) );

		$this->assertSame( extrachill_get_ad_policy( array( 'blog_id' => 7 ) ), $output );
		$this->assertTrue( $output['serve_ads'] );
		$this->assertSame( 'enabled', $output['reason'] );
		$this->assertSame(
			array( 'enabled', 'site_disabled', 'route_blocked', 'member_benefit', 'integration_unavailable' ),
			$ability->get_output_schema()['properties']['reason']['enum']
		);
	}

	/**
	 * Activate the delivery plugin network-wide, as the health adapter reads it.
	 */
	private function activate_delivery(): void {
		$plugins = (array) get_site_option( 'active_sitewide_plugins', array() );
		$plugins['mediavine-control-panel/mediavine-control-panel.php'] = time();
		update_site_option( 'active_sitewide_plugins', $plugins );
	}
}
