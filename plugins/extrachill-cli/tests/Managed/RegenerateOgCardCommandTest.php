<?php
/**
 * `wp extrachill network regenerate-og-card` over real share cards (extrachill-network#250).
 *
 * @package ExtraChill\CLI
 */

namespace ExtraChill\CLI\Tests\Managed;

use ExtraChill\CLI\Commands\Network\RegenerateOgCardCommand;
use ExtraChill\CLI\Tests\Support\CommandTestCase;
use ExtraChill\CLI\Tests\Support\TestAbilities;
use ExtraChillNetwork\OgCards\OgCardGenerationTask;
use ExtraChillNetwork\Tests\Support\OgCardFixtures;

require_once dirname( __DIR__ ) . '/support/CommandTestCase.php';
require_once dirname( __DIR__ ) . '/support/TestAbilities.php';
require_once WP_PLUGIN_DIR . '/extrachill-network/tests/support/OgCardFixtures.php';

final class RegenerateOgCardCommandTest extends CommandTestCase {
	use TestAbilities;
	use OgCardFixtures {
		set_up as private set_up_cards;
	}

	private const ABILITY = 'extrachill/regenerate-og-card';

	public function set_up() {
		$this->set_up_cards();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	private function command( array $flags ): callable {
		return static fn() => ( new RegenerateOgCardCommand() )( array(), $flags );
	}

	/** Assert the input the ability ran with, types included, in any key order. */
	private function assert_input( array $expected ): void {
		$inputs = $this->ability_inputs( self::ABILITY );
		$this->assertCount( 1, $inputs );
		ksort( $expected );
		ksort( $inputs[0] );
		$this->assertSame( $expected, $inputs[0] );
	}

	/** Create a post that already has a card on disk, named so that cards sort by prefix. */
	private function carded_post( string $prefix, string $post_type ): int {
		$post = $this->card_post( "Card {$prefix}", $post_type );
		update_post_meta( $post->ID, OgCardGenerationTask::META_URL, "https://example.test/old-{$prefix}.png" );
		$this->put_card_file( "b1-{$prefix}-{$post->ID}-aaaaaaaa.png", 'old card' );
		return $post->ID;
	}

	public function test_forced_single_post_is_rendered_again(): void {
		$post_id = $this->carded_post( 'a', 'og_card_test' );

		$this->run_cli(
			$this->command(
				array(
					'post-id' => (string) $post_id,
					'force'   => true,
				)
			)
		);

		$this->assert_input(
			array(
				'post_id' => $post_id,
				'force'   => true,
				'dry_run' => false,
				'limit'   => 25,
				'offset'  => 0,
			)
		);
		$this->assertSame( 1, $this->renders );
		$this->assertSame( 'regenerated', $this->cli->tables()[0][0]['status'] );
	}

	public function test_bulk_selectors_are_forwarded_with_their_types(): void {
		$events = (int) ec_get_blog_id( 'events' );

		$this->run_cli(
			$this->command(
				array(
					'post-type' => 'data_machine_events',
					'blog-id'   => (string) $events,
					'dry-run'   => true,
					'limit'     => '10',
					'offset'    => '5',
				)
			)
		);

		$this->assert_input(
			array(
				'force'     => false,
				'dry_run'   => true,
				'limit'     => 10,
				'offset'    => 5,
				'post_type' => 'data_machine_events',
				'blog_id'   => $events,
			)
		);
		$this->assertSame( "DRY RUN — nothing was written (mode: post_type, blog: {$events}, force: no)", $this->cli->output[0] );
	}

	public function test_on_disk_is_forwarded(): void {
		$this->run_cli( $this->command( array( 'on-disk' => true ) ) );

		$this->assert_input(
			array(
				'force'   => false,
				'dry_run' => false,
				'limit'   => 25,
				'offset'  => 0,
				'on_disk' => true,
			)
		);
	}

	public function test_ability_errors_are_printed_unchanged(): void {
		$this->assertSame( 'Specify post_id, post_type, on_disk, or blog_id.', $this->command_error( $this->command( array() ) ) );
	}

	public function test_missing_ability_is_named(): void {
		$this->remove_ability( self::ABILITY );
		$this->setExpectedIncorrectUsage( 'WP_Abilities_Registry::get_registered' );

		$this->assertStringContainsString( self::ABILITY, $this->command_error( $this->command( array( 'post-id' => '1' ) ) ) );
	}

	public function test_table_reports_each_card_errors_and_where_to_resume(): void {
		$regenerated = $this->carded_post( 'a', 'og_card_test' );
		$ineligible  = $this->carded_post( 'b', 'page' );
		$deleted     = $this->carded_post( 'c', 'og_card_test' );
		$this->carded_post( 'd', 'og_card_test' );
		wp_delete_post( $deleted, true );
		$this->put_card_file( "b1-c-{$deleted}-aaaaaaaa.png", 'orphaned card' );

		$this->run_cli(
			$this->command(
				array(
					'on-disk' => true,
					'force'   => true,
					'limit'   => '3',
				)
			)
		);

		$tables = $this->cli->tables();
		$this->assertCount( 1, $tables );
		$this->assertCount( 2, $tables[0] );
		$this->assertSame( array( 'post_id', 'type', 'status', 'old_url', 'new_url' ), array_keys( $tables[0][0] ) );
		$this->assertSame( array( (string) $regenerated, 'og_card_test', 'regenerated', 'https://example.test/old-a.png' ), array_slice( array_values( $tables[0][0] ), 0, 4 ) );
		$this->assertSame( get_post_meta( $regenerated, OgCardGenerationTask::META_URL, true ), $tables[0][0]['new_url'] );
		$this->assertSame( array( (string) $ineligible, 'page', 'skipped (ineligible_post_type)', 'https://example.test/old-b.png', '' ), array_values( $tables[0][1] ) );

		$this->assertSame( array( 'Warning: 1 error(s):' ), array_values( preg_grep( '/^Warning: /', $this->cli->output ) ) );
		$this->assertContains( "  - post #{$deleted}: Post not found (orphaned card reference).", $this->cli->output );
		$this->assertContains( 'Requested: 3  Regenerated: 1  Reused: 0  Skipped (ineligible): 1  Errors: 1', $this->cli->output );
		$this->assertContains( 'More candidates remain — resume with --offset=3', $this->cli->output );
	}

	public function test_json_prints_only_the_cards(): void {
		$post_id = $this->carded_post( 'a', 'og_card_test' );

		$this->run_cli(
			$this->command(
				array(
					'post-id' => (string) $post_id,
					'force'   => true,
					'dry-run' => true,
					'format'  => 'json',
				)
			)
		);

		$cards = $this->cli->json();
		$this->assertCount( 1, $cards );
		$this->assertSame( $post_id, $cards[0]['post_id'] );
		$this->assertSame( 'regenerated', $cards[0]['status'] );
		$this->assertSame( 0, $this->renders );
	}
}
