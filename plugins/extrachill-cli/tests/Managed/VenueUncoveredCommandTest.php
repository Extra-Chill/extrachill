<?php
/**
 * `wp extrachill venues uncovered` over real events, venues and import flows (extrachill#2429).
 *
 * @package ExtraChill\CLI
 */

namespace ExtraChill\CLI\Tests\Managed;

use ExtraChill\CLI\CommandRegistry;
use ExtraChill\CLI\Commands\Events\VenueUncoveredCommand;
use ExtraChill\CLI\Tests\Support\CommandTestCase;
use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__ ) . '/support/CommandTestCase.php';
require_once WP_PLUGIN_DIR . '/extrachill-events/tests/Support/EventsSiteFixtures.php';

final class VenueUncoveredCommandTest extends CommandTestCase {
	use EventsSiteFixtures {
		set_up as private enter_events_site;
	}

	private int $venue_id;

	/** @var int[] */
	private array $flow_ids = array();

	/** One Charleston venue with three hand-entered shows and two unscheduled import flows. */
	public function set_up(): void {
		$this->enter_events_site();
		wp_set_current_user( $this->create_user( 'administrator' ) );
		$charleston     = $this->create_city( 'Charleston' );
		$this->venue_id = $this->create_term( 'venue', 'Scottish Rite Auditorium' );
		update_term_meta( $this->venue_id, '_venue_city', 'Charleston' );
		update_term_meta( $this->venue_id, '_venue_state', 'SC' );
		update_term_meta( $this->venue_id, '_venue_instagram', 'scottishrite' );
		$pipeline_id    = $this->create_pipeline( 'Charleston Events' );
		$this->flow_ids = array();
		foreach ( array( 1, 2 ) as $ignored ) {
			$this->flow_ids[] = $this->create_flow(
				$pipeline_id,
				array(
					's1' => array(
						'step_type'       => 'event_import',
						'handler_configs' => array( 'universal_web_scraper' => array( 'venue' => $this->venue_id ) ),
					),
				),
				array( 'interval' => 'manual' )
			);
		}
		foreach ( array( '+1 day', '+2 days', '+3 days' ) as $start ) {
			$this->create_event(
				array(),
				$start,
				array(
					'venue'    => $this->venue_id,
					'location' => $charleston,
				)
			);
		}
	}

	private function run_command( array $assoc_args = array() ): void {
		$this->run_cli( static fn() => ( new VenueUncoveredCommand() )( array(), $assoc_args ) );
	}

	public function test_command_is_registered(): void {
		$this->assertSame( VenueUncoveredCommand::class, CommandRegistry::map()['extrachill venues uncovered'] ?? null );
	}

	public function test_defaults_search_the_whole_network(): void {
		$this->run_command();

		$this->assertSame(
			array(
				array(
					'lookback_days' => 90,
					'min_upcoming'  => 1,
					'limit'         => 50,
					'offset'        => 0,
				),
			),
			$this->ability_inputs( VenueUncoveredCommand::ABILITY )
		);
	}

	public function test_flags_map_onto_the_ability_input_and_limit_is_capped(): void {
		$this->run_command(
			array(
				'lookback-days' => '30',
				'min-upcoming'  => '2',
				'limit'         => '9999',
				'offset'        => '10',
				'location'      => 'charleston',
				'state'         => 'SC',
				'country'       => 'US',
			)
		);

		$this->assertSame(
			array(
				array(
					'lookback_days' => 30,
					'min_upcoming'  => 2,
					'limit'         => 500,
					'offset'        => 10,
					'location'      => 'charleston',
					'state'         => 'SC',
					'country'       => 'US',
				),
			),
			$this->ability_inputs( VenueUncoveredCommand::ABILITY )
		);
	}

	public function test_table_lists_the_uncovered_venue_and_totals(): void {
		$this->run_command( array( 'location' => 'charleston' ) );

		$tables = $this->cli->tables();
		$this->assertCount( 1, $tables );
		$this->assertSame(
			array(
				array(
					'term_id'         => (string) $this->venue_id,
					'name'            => 'Scottish Rite Auditorium',
					'city'            => 'Charleston',
					'state'           => 'SC',
					'upcoming'        => '3',
					'manual_upcoming' => '3',
					'status'          => 'flow_inactive',
					'flow_ids'        => implode( ',', $this->flow_ids ),
					'latest_import'   => '',
					'instagram'       => 'scottishrite',
					'website'         => '',
				),
			),
			$tables[0]
		);
		$this->assertSame( VenueUncoveredCommand::FIELDS, array_keys( $tables[0][0] ) );
		$this->assertSame( 'Success: 1 venues with upcoming events, 1 uncovered.', end( $this->cli->output ) );
	}

	public function test_json_prints_only_the_ability_result(): void {
		$this->run_command( array( 'format' => 'json' ) );

		$result = $this->cli->json();
		$this->assertSame( 0, $result['totals']['covered'] );
		$this->assertSame( $this->venue_id, $result['venues'][0]['term_id'] );
		$this->assertSame( $this->flow_ids, $result['venues'][0]['flow_ids'] );
	}

	public function test_reports_when_no_venue_is_uncovered(): void {
		$this->run_command( array( 'min-upcoming' => '4' ) );

		$this->assertSame( array( 'No uncovered venues.', 'Success: 0 venues with upcoming events, 0 uncovered.' ), $this->cli->output );
	}

	public function test_ability_errors_stop_the_command(): void {
		$this->assertSame(
			'Location "atlantis" was not found.',
			$this->command_error( static fn() => ( new VenueUncoveredCommand() )( array(), array( 'location' => 'atlantis' ) ) )
		);
	}

	public function test_requires_the_events_site(): void {
		$this->assert_requires_site( 'events', static fn() => ( new VenueUncoveredCommand() )( array(), array() ) );
	}
}
