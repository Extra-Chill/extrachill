<?php
/**
 * Tests for the shared feature-rollout write path and its abilities.
 *
 * @package ExtraChill\Users
 */

require_once dirname( __DIR__ ) . '/support/fixtures.php';

/**
 * Covers ec_feature_set_tier(), the list/set abilities, and the admin save path.
 */
class Test_Feature_Rollout_Abilities extends WP_UnitTestCase {

	/**
	 * Network admin used by permission-gated ability calls.
	 *
	 * @var int
	 */
	private $admin_id;

	/**
	 * Register a controlled feature registry and a network admin.
	 */
	protected function setUp(): void {
		parent::setUp();

		add_filter(
			'ec_feature_ceilings',
			static fn() => array(
				'rollout_public' => 'public',
				'rollout_team'   => 'team',
				'rollout_admin'  => 'admin',
			)
		);
		add_filter( 'ec_feature_default_tiers', static fn() => array( 'rollout_public' => 'team' ) );

		// The WordPress PHPUnit bootstrap unhooks core's ability categories,
		// which always exist in production. Register the core `site` category
		// with only core's registrar attached (hooks are restored per test).
		if ( ! wp_has_ability_category( 'site' ) ) {
			remove_all_actions( 'wp_abilities_api_categories_init' );
			add_action( 'wp_abilities_api_categories_init', 'wp_register_core_ability_categories' );
			do_action( 'wp_abilities_api_categories_init' );
		}
		foreach ( array( 'extrachill/list-feature-rollouts', 'extrachill/set-feature-rollout' ) as $name ) {
			if ( wp_has_ability( $name ) ) {
				wp_unregister_ability( $name );
			}
		}
		ec_users_tests_register_abilities( 'extrachill_users_register_feature_rollout_abilities' );

		$this->admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $this->admin_id );
		}
	}

	/**
	 * Clean stored tiers and filters.
	 */
	public function tear_down(): void {
		foreach ( array( 'rollout_public', 'rollout_team', 'rollout_admin', 'not_registered' ) as $feature ) {
			delete_site_option( "ec_feature_tier_{$feature}" );
		}
		foreach ( array( 'extrachill/list-feature-rollouts', 'extrachill/set-feature-rollout' ) as $name ) {
			if ( wp_has_ability( $name ) ) {
				wp_unregister_ability( $name );
			}
		}
		remove_all_filters( 'ec_feature_ceilings' );
		remove_all_filters( 'ec_feature_default_tiers' );
		if ( is_multisite() ) {
			revoke_super_admin( $this->admin_id );
		}
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * A valid tier at or below the ceiling persists.
	 */
	public function test_set_tier_persists_valid_tier(): void {
		$this->assertTrue( ec_feature_set_tier( 'rollout_team', 'team' ) );
		$this->assertSame( 'team', get_site_option( 'ec_feature_tier_rollout_team' ) );

		$this->assertTrue( ec_feature_set_tier( 'rollout_team', 'admin' ) );
		$this->assertSame( 'admin', ec_feature_tier( 'rollout_team' ) );

		// Re-setting the same tier is a no-op success.
		$this->assertTrue( ec_feature_set_tier( 'rollout_team', 'admin' ) );
	}

	/**
	 * A tier above the ceiling is refused, names the ceiling, and writes nothing.
	 */
	public function test_set_tier_above_ceiling_is_rejected_without_write(): void {
		$result = ec_feature_set_tier( 'rollout_team', 'public' );

		$this->assertWPError( $result );
		$this->assertSame( 'ec_feature_tier_above_ceiling', $result->get_error_code() );
		$this->assertStringContainsString( 'ceiling: team', $result->get_error_message() );
		$this->assertFalse( get_site_option( 'ec_feature_tier_rollout_team', false ) );
	}

	/**
	 * Unknown features are refused and never written.
	 */
	public function test_set_tier_rejects_unknown_feature(): void {
		$result = ec_feature_set_tier( 'not_registered', 'admin' );

		$this->assertWPError( $result );
		$this->assertSame( 'ec_feature_unknown', $result->get_error_code() );
		$this->assertFalse( get_site_option( 'ec_feature_tier_not_registered', false ) );
	}

	/**
	 * Invalid tiers are refused and never written.
	 */
	public function test_set_tier_rejects_invalid_tier(): void {
		foreach ( array( 'everyone', '', null, array( 'public' ) ) as $tier ) {
			$result = ec_feature_set_tier( 'rollout_public', $tier );
			$this->assertWPError( $result );
			$this->assertSame( 'ec_feature_invalid_tier', $result->get_error_code() );
		}
		$this->assertFalse( get_site_option( 'ec_feature_tier_rollout_public', false ) );
	}

	/**
	 * The list ability returns one fully-shaped row per registered feature.
	 */
	public function test_list_ability_output_shape(): void {
		update_site_option( 'ec_feature_tier_rollout_team', 'admin' );
		wp_set_current_user( $this->admin_id );

		$result = wp_get_ability( 'extrachill/list-feature-rollouts' )->execute();

		$this->assertNotWPError( $result );
		$this->assertSame(
			array(
				array(
					'feature'        => 'rollout_public',
					'ceiling'        => 'public',
					'default_tier'   => 'team',
					'stored_tier'    => null,
					'effective_tier' => 'team',
				),
				array(
					'feature'        => 'rollout_team',
					'ceiling'        => 'team',
					'default_tier'   => 'team',
					'stored_tier'    => 'admin',
					'effective_tier' => 'admin',
				),
				array(
					'feature'        => 'rollout_admin',
					'ceiling'        => 'admin',
					'default_tier'   => 'admin',
					'stored_tier'    => null,
					'effective_tier' => 'admin',
				),
			),
			$result['features']
		);
	}

	/**
	 * The set ability persists and returns the updated row.
	 */
	public function test_set_ability_persists_and_returns_row(): void {
		wp_set_current_user( $this->admin_id );

		$result = wp_get_ability( 'extrachill/set-feature-rollout' )->execute(
			array(
				'feature' => 'rollout_public',
				'tier'    => 'public',
			)
		);

		$this->assertNotWPError( $result );
		$this->assertSame( 'public', $result['stored_tier'] );
		$this->assertSame( 'public', $result['effective_tier'] );
		$this->assertSame( 'public', get_site_option( 'ec_feature_tier_rollout_public' ) );
	}

	/**
	 * The set ability surfaces the shared refusals without writing.
	 */
	public function test_set_ability_rejects_above_ceiling_unknown_and_invalid(): void {
		wp_set_current_user( $this->admin_id );
		$ability = wp_get_ability( 'extrachill/set-feature-rollout' );

		$above = $ability->execute(
			array(
				'feature' => 'rollout_admin',
				'tier'    => 'team',
			)
		);
		$this->assertWPError( $above );
		$this->assertStringContainsString( 'ceiling: admin', $above->get_error_message() );

		$unknown = $ability->execute(
			array(
				'feature' => 'not_registered',
				'tier'    => 'admin',
			)
		);
		$this->assertWPError( $unknown );

		$invalid = $ability->execute(
			array(
				'feature' => 'rollout_public',
				'tier'    => 'everyone',
			)
		);
		$this->assertWPError( $invalid );

		$this->assertFalse( get_site_option( 'ec_feature_tier_rollout_admin', false ) );
		$this->assertFalse( get_site_option( 'ec_feature_tier_not_registered', false ) );
		$this->assertFalse( get_site_option( 'ec_feature_tier_rollout_public', false ) );
	}

	/**
	 * Both abilities require manage_network_options.
	 */
	public function test_abilities_require_manage_network_options(): void {
		$subscriber = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $subscriber );

		$this->assertNotTrue( wp_get_ability( 'extrachill/list-feature-rollouts' )->check_permissions() );
		$this->assertNotTrue(
			wp_get_ability( 'extrachill/set-feature-rollout' )->check_permissions(
				array(
					'feature' => 'rollout_public',
					'tier'    => 'public',
				)
			)
		);
		$this->assertWPError(
			wp_get_ability( 'extrachill/set-feature-rollout' )->execute(
				array(
					'feature' => 'rollout_public',
					'tier'    => 'public',
				)
			)
		);
		$this->assertFalse( get_site_option( 'ec_feature_tier_rollout_public', false ) );

		wp_set_current_user( $this->admin_id );
		$this->assertTrue( wp_get_ability( 'extrachill/list-feature-rollouts' )->check_permissions() );
	}

	/**
	 * The admin save path writes valid tiers through the shared function.
	 */
	public function test_admin_save_uses_shared_write_path(): void {
		$results = ec_feature_rollout_save_submitted(
			array(
				'rollout_public' => 'public',
				'rollout_team'   => 'public',
				'rollout_admin'  => 'bogus',
				'not_registered' => 'admin',
			)
		);

		$this->assertTrue( $results['rollout_public'] );
		$this->assertWPError( $results['rollout_team'] );
		$this->assertSame( 'ec_feature_tier_above_ceiling', $results['rollout_team']->get_error_code() );
		$this->assertWPError( $results['rollout_admin'] );
		$this->assertArrayNotHasKey( 'not_registered', $results );

		$this->assertSame( 'public', get_site_option( 'ec_feature_tier_rollout_public' ) );
		$this->assertFalse( get_site_option( 'ec_feature_tier_rollout_team', false ) );
		$this->assertFalse( get_site_option( 'ec_feature_tier_rollout_admin', false ) );
		$this->assertFalse( get_site_option( 'ec_feature_tier_not_registered', false ) );
	}
}
