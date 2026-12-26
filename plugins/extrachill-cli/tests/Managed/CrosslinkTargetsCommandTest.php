<?php
/**
 * `wp extrachill analytics crosslink-targets` over real journeys and the real link graph (extrachill#3190).
 *
 * @package ExtraChill\CLI
 */

namespace ExtraChill\CLI\Tests\Managed;

use ExtraChill\CLI\Commands\Analytics\CrosslinkTargetsCommand;
use ExtraChill\CLI\Tests\Support\AnalyticsEvents;
use ExtraChill\CLI\Tests\Support\CommandTestCase;

require_once dirname( __DIR__ ) . '/support/CommandTestCase.php';
require_once dirname( __DIR__ ) . '/support/AnalyticsEvents.php';

final class CrosslinkTargetsCommandTest extends CommandTestCase {
	use AnalyticsEvents;

	private const ABILITY = 'extrachill/get-crosslink-targets';

	private int $post_id;

	/** One article nothing links to, which two readers opened and came back from two days later. */
	public function set_up(): void {
		parent::set_up();
		$this->become_administrator();
		$this->set_permalink_structure( '/%postname%/' );
		$this->post_id = self::factory()->post->create(
			array(
				'post_title'    => 'Target article',
				'post_category' => array( self::factory()->category->create( array( 'name' => 'Music News' ) ) ),
			)
		);
		$entered_at    = time() - 20 * DAY_IN_SECONDS;
		for ( $reader = 0; $reader < 2; $reader++ ) {
			$visitor = wp_generate_uuid4();
			$this->record_event( 'pageview', array( 'post_id' => $this->post_id ), get_permalink( $this->post_id ), $this->visit( $visitor, $entered_at ) );
			$this->record_event( 'pageview', array(), home_url( '/' ), $this->visit( $visitor, $entered_at + 2 * DAY_IN_SECONDS ) );
		}
		// Older releases of the ability returned this field.
		$this->extend_ability_result( self::ABILITY, array( 'targets' => array( array( 'suggested_surface' => 'community' ) ) ) );
	}

	/** Stored columns of a pageview. */
	private function visit( string $visitor, int $time ): array {
		return array(
			'visitor_id' => $visitor,
			'created_at' => gmdate( 'Y-m-d H:i:s', $time ),
		);
	}

	private function run_command( array $assoc_args = array() ): void {
		$this->run_cli( static fn() => ( new CrosslinkTargetsCommand() )( array(), $assoc_args ) );
		$this->assertSame( 'community', $this->ability_results( self::ABILITY )[0]['targets'][0]['suggested_surface'] );
	}

	/** The one printed row. Its exact columns are the inbound-only contract, without `suggested_surface`. */
	private function expected_row(): array {
		return array(
			'post_id'       => (string) $this->post_id,
			'title'         => 'Target article',
			'category'      => 'Music News',
			'returned'      => '2',
			'inbound_links' => '0',
			'orphan'        => 'yes',
			'score'         => '2',
		);
	}

	public function test_json_prints_only_the_inbound_fields(): void {
		$this->run_command( array( 'format' => 'json' ) );

		$rows = $this->cli->json();
		$this->assertIsArray( $rows, 'The output must be JSON.' );
		$this->assertCount( 1, $rows );
		$this->assertSame( $this->expected_row(), array_map( 'strval', $rows[0] ) );
	}

	public function test_csv_prints_only_the_inbound_fields(): void {
		$this->run_command( array( 'format' => 'csv' ) );

		$this->assertSame( array( $this->expected_row() ), $this->cli->csv() );
	}

	public function test_table_is_the_default_and_prints_only_the_inbound_fields(): void {
		$this->run_command();

		$this->assertSame( array( array( $this->expected_row() ) ), $this->cli->tables() );
		$this->assertStringStartsWith( 'Crosslink Targets — Last 28 days', $this->cli->output[0] );
	}
}
