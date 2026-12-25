<?php
/**
 * `wp extrachill features` over the real rollout registry of extrachill-users.
 *
 * @package ExtraChill\CLI
 */

namespace ExtraChill\CLI\Tests\Managed;

use ExtraChill\CLI\CommandRegistry;
use ExtraChill\CLI\Commands\Platform\FeaturesCommand;
use ExtraChill\CLI\Tests\Support\AnalyticsEvents;
use ExtraChill\CLI\Tests\Support\CommandTestCase;
use ExtraChill\CLI\Tests\Support\TestAbilities;

require_once dirname( __DIR__ ) . '/support/CommandTestCase.php';
require_once dirname( __DIR__ ) . '/support/AnalyticsEvents.php';
require_once dirname( __DIR__ ) . '/support/TestAbilities.php';

final class FeaturesCommandTest extends CommandTestCase {
	use AnalyticsEvents;
	use TestAbilities;

	private const LIST_ABILITY = 'extrachill/list-feature-rollouts';
	private const SET_ABILITY  = 'extrachill/set-feature-rollout';

	protected static function network_site_keys(): array {
		return array();
	}

	public function set_up(): void {
		parent::set_up();
		$this->become_administrator();
	}

	private function list_features( array $assoc_args = array() ): void {
		$this->run_cli( static fn() => ( new FeaturesCommand() )->list_( array(), $assoc_args ) );
	}

	private function set_error( string $feature, string $tier ): string {
		return $this->command_error( static fn() => ( new FeaturesCommand() )->set( array( $feature, $tier ), array() ) );
	}

	/** Rows as text, the way tables and CSV carry them. */
	private function as_text( array $rows ): array {
		return array_map( static fn( $row ) => array_map( 'strval', $row ), $rows );
	}

	public function test_the_command_is_registered(): void {
		$this->assertSame( FeaturesCommand::class, CommandRegistry::map()['extrachill features'] ?? null );
	}

	public function test_list_shows_every_rollout_as_a_table(): void {
		$this->assertTrue( ec_feature_set_tier( 'shop', 'team' ) );

		$this->list_features();

		$results = $this->ability_results( self::LIST_ABILITY );
		$this->assertCount( 1, $results );
		$this->assertSame( array_keys( ec_feature_ceilings() ), array_column( $results[0]['features'], 'feature' ) );
		$this->assertSame( array( $this->as_text( $results[0]['features'] ) ), $this->cli->tables() );

		$rows = array_column( $this->cli->tables()[0], null, 'feature' );
		$this->assertSame(
			array(
				'feature'        => 'shop',
				'ceiling'        => 'public',
				'default_tier'   => 'public',
				'stored_tier'    => 'team',
				'effective_tier' => 'team',
			),
			$rows['shop']
		);
		$this->assertSame(
			array(
				'feature'        => 'brand_socials',
				'ceiling'        => 'admin',
				'default_tier'   => 'admin',
				'stored_tier'    => '',
				'effective_tier' => 'admin',
			),
			$rows['brand_socials']
		);
	}

	public function test_list_prints_json_csv_and_yaml(): void {
		$this->list_features( array( 'format' => 'json' ) );
		$features = $this->ability_results( self::LIST_ABILITY )[0]['features'];
		$this->assertSame( $features, $this->cli->json() );

		$this->list_features( array( 'format' => 'csv' ) );
		$this->assertSame( $this->as_text( $features ), $this->cli->csv() );

		$this->list_features( array( 'format' => 'yaml' ) );
		$yaml = implode( "\n", $this->cli->output );
		$this->assertStringStartsWith( '---', $yaml );
		$this->assertStringContainsString( 'feature: brand_socials', $yaml );
	}

	public function test_list_refuses_a_user_who_does_not_run_the_network(): void {
		wp_set_current_user( self::factory()->user->create() );

		$this->assertStringContainsString(
			'does not have necessary permission',
			$this->command_error( static fn() => ( new FeaturesCommand() )->list_( array(), array() ) )
		);
	}

	public function test_set_stores_the_tier_and_reports_the_rollout(): void {
		$this->run_cli( static fn() => ( new FeaturesCommand() )->set( array( 'shop', 'team' ), array() ) );

		$this->assertSame(
			array(
				array(
					'feature' => 'shop',
					'tier'    => 'team',
				),
			),
			$this->ability_inputs( self::SET_ABILITY )
		);
		$this->assertSame( array( 'Success: Feature shop set to team (effective: team, ceiling: public).' ), $this->cli->output );
		$this->assertSame( 'team', ec_feature_rollout_state( 'shop' )['stored_tier'] );
	}

	public function test_set_refuses_a_tier_above_the_ceiling(): void {
		$this->assertSame(
			'Tier "public" exceeds the code ceiling for "brand_socials" (ceiling: admin). Raise the ceiling in code before promoting.',
			$this->set_error( 'brand_socials', 'public' )
		);
		$this->assertSame( array(), $this->cli->output );
		$this->assertNull( ec_feature_rollout_state( 'brand_socials' )['stored_tier'] );
	}

	public function test_set_refuses_an_unknown_feature(): void {
		$this->assertSame(
			'Unknown feature "nope". It is not registered in the feature ceiling registry.',
			$this->set_error( 'nope', 'team' )
		);
		$this->assertSame( array(), $this->cli->output );
	}

	public function test_set_refuses_an_unknown_tier(): void {
		$message = $this->set_error( 'shop', 'everyone' );

		$this->assertStringContainsString( 'tier', $message );
		$this->assertStringContainsString( 'admin, team, and public', $message );
		$this->assertSame( array(), $this->cli->output );
		$this->assertNull( ec_feature_rollout_state( 'shop' )['stored_tier'] );
	}

	public function test_set_names_the_missing_ability(): void {
		$this->remove_ability( self::SET_ABILITY );
		$this->setExpectedIncorrectUsage( 'WP_Abilities_Registry::get_registered' );

		$this->assertSame(
			'Ability ' . self::SET_ABILITY . ' is not available. Is extrachill-users active?',
			$this->set_error( 'shop', 'team' )
		);
	}
}
