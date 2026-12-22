<?php
/**
 * Persisted-flow qualification integration coverage.
 *
 * Flows, jobs and processed items are real Data Machine rows. The scraper and
 * raw handler abilities are replaced so each test controls the inventory a
 * source reports; requests to the source stop at pre_http_request.
 *
 * @package ExtraChillEvents\Tests\Integration
 */

namespace ExtraChillEvents\Tests\Integration;

use DataMachine\Core\Database\Flows\Flows;
use DataMachine\Core\Database\Jobs\Jobs;
use DataMachine\Core\Database\ProcessedItems\ProcessedItems;
use DataMachineEvents\Utilities\EventIdentifierGenerator;
use ExtraChillEvents\Abilities\VenueQualificationAbilities;
use ExtraChillEvents\Core\QualifyVerdict;
use ExtraChillEvents\Core\QualifyVerdictsTable;
use ExtraChillEvents\Core\VenueRequalifier;
use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__ ) . '/Support/EventsSiteFixtures.php';

final class PersistedQualificationContextTest extends \WP_UnitTestCase {

	use EventsSiteFixtures {
		set_up as private enter_events_site;
	}

	private int $flow_id = 0;

	/** @var array<int,array> Inputs the scraper ability received. */
	private array $scraper_inputs = array();

	public function set_up(): void {
		$this->enter_events_site();
		( new ProcessedItems() )->create_table();
		QualifyVerdictsTable::create_table();
		wp_set_current_user( $this->create_user( 'administrator' ) );
		$this->bind_workflow_abilities( array( 'datamachine/get-flows', 'datamachine/update-flow-step' ) );
		add_filter(
			'pre_http_request',
			static fn(): array => array(
				'headers'  => array(),
				'body'     => '<html><body>Events</body></html>',
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
				'filename' => null,
			)
		);
	}

	/** Store a scraper flow with one finished run that found nothing new. */
	private function seed_flow( array $handler_config ): void {
		global $wpdb;
		$pipeline_id   = $this->create_pipeline( 'Test Venue' );
		$this->flow_id = $this->create_flow( $pipeline_id, array() );
		$step_id       = 'p3-import_' . $this->flow_id;
		$this->assertTrue(
			( new Flows() )->update_flow(
				$this->flow_id,
				array(
					'flow_config' => array(
						$step_id => array(
							'flow_step_id'     => $step_id,
							'pipeline_step_id' => 'p3-import',
							'pipeline_id'      => $pipeline_id,
							'flow_id'          => $this->flow_id,
							'step_type'        => 'event_import',
							'handler_slugs'    => array( 'universal_web_scraper' ),
							'handler_configs'  => array( 'universal_web_scraper' => $handler_config ),
						),
					),
				)
			)
		);
		$job_id = ( new Jobs() )->create_job(
			array(
				'pipeline_id' => $pipeline_id,
				'flow_id'     => $this->flow_id,
			)
		);
		$this->assertIsInt( $job_id );
		$wpdb->update( $wpdb->prefix . 'datamachine_jobs', array( 'status' => 'completed_no_items' ), array( 'job_id' => $job_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A past run.
	}

	/** Mark source items as already imported by the flow. */
	private function seed_processed_items( array $identifiers ): void {
		$items = new ProcessedItems();
		foreach ( $identifiers as $identifier ) {
			$this->assertTrue( $items->add_processed_item( 'p3-import_' . $this->flow_id, 'universal_web_scraper', $identifier, 9001 ) );
		}
	}

	/** Make the scraper report an inventory per URL. */
	private function answer_scraper( callable $items_for_url, array $extraction = array(), array $args = array() ): void {
		$this->replace_ability(
			'data-machine-events/test-event-scraper',
			function ( $input ) use ( $items_for_url, $extraction ): array {
				$this->scraper_inputs[] = $input;
				$items                  = $items_for_url( $input['target_url'] );
				return array(
					'success'         => true,
					'extraction_info' => $extraction + array(
						'extraction_method'         => 'jsonld',
						'source_type'               => 'universal_web_scraper',
						'payload_type'              => 'event',
						'extracted_packet_count'    => count( $items ),
						'unique_source_event_count' => count( $items ),
					),
					'event_data'      => array( 'items' => $items ),
				);
			},
			$args
		);
	}

	/** Make the raw handler return packets with these identifiers. */
	private function answer_handler( array $identifiers, bool $truncated = false ): void {
		$this->replace_ability(
			'datamachine/test-handler',
			static fn(): array => array(
				'success'    => true,
				'packets'    => array_map(
					static fn( string $identifier ): array => array(
						'data'     => array( 'body' => '{"event":{}}' ),
						'metadata' => array( 'item_identifier' => $identifier ),
					),
					$identifiers
				),
				'truncation' => array( 'truncated' => $truncated ),
			)
		);
	}

	private function qualify( array $input ): array {
		$result = ( new VenueQualificationAbilities() )->executeQualifyVenue( $input + array( 'persist_verdict' => false ) );
		$this->assertIsArray( $result );
		return $result;
	}

	public function test_persisted_config_reaches_the_scraper_and_all_processed_items_are_classified(): void {
		// The venue ID resolves to no term and there is no venue_name fallback, so
		// identifiers come from the raw packets instead of the scraped inventory.
		$this->seed_flow(
			array(
				'source_url'        => 'https://venue.example/events',
				'exclude_keywords'  => 'comedy',
				'venue'             => 999999,
				'max_items'         => 1,
				'venue_coordinates' => '32,-79',
			)
		);
		$this->seed_processed_items( array( 'event-one', 'event-two' ) );
		$this->answer_handler( array( 'event-one', 'event-two' ) );
		$this->answer_scraper(
			static fn(): array => array( array( 'title' => 'One' ), array( 'title' => 'Two' ) ),
			array(
				'extraction_method'    => 'squarespace',
				'production_max_items' => 1,
			),
			array(
				'input_schema' => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => array(
						'target_url'     => array( 'type' => 'string' ),
						'handler_config' => array(
							'type'                 => 'object',
							'additionalProperties' => false,
							'properties'           => array(
								'source_url'       => array( 'type' => 'string' ),
								'exclude_keywords' => array( 'type' => 'string' ),
								'venue'            => array( 'type' => 'integer' ),
								'max_items'        => array( 'type' => 'integer' ),
							),
						),
					),
				),
			)
		);

		$result = $this->qualify( array( 'flow_id' => $this->flow_id ) );

		$this->assertSame( QualifyVerdict::QUALIFIED_STRUCTURED, $result['verdict'] );
		$this->assertSame( 2, $result['production_context']['raw_extracted'] );
		$this->assertSame( 2, $result['production_context']['processed'] );
		$this->assertSame( 0, $result['production_context']['production_eligible'] );
		$this->assertTrue( $result['production_context']['complete'] );
		$this->assertSame( 'comedy', $this->scraper_inputs[0]['handler_config']['exclude_keywords'] );
		$this->assertSame( 999999, $this->scraper_inputs[0]['handler_config']['venue'] );
		$this->assertArrayNotHasKey( 'venue_coordinates', $this->scraper_inputs[0]['handler_config'] );
	}

	public function test_ad_hoc_mode_reports_missing_production_context(): void {
		$this->answer_scraper( static fn(): array => array( array( 'title' => 'One' ), array( 'title' => 'Two' ) ) );

		$result = $this->qualify( array( 'url' => 'https://venue.example/events' ) );

		$this->assertFalse( $result['production_context']['context_supplied'] );
		$this->assertStringContainsString( 'no persisted production flow context', $result['production_context']['reason'] );
	}

	/** @dataProvider large_inventory_provider */
	public function test_large_all_processed_inventory_is_complete_with_one_bulk_classification( int $count ): void {
		$this->install_inventory( $count );

		$result = $this->qualify( array( 'flow_id' => $this->flow_id ) );

		$this->assertTrue( $result['production_context']['complete'] );
		$this->assertSame( $count, $result['production_context']['processed'] );
		$this->assertSame( 0, $result['production_context']['production_eligible'] );
		$this->assertSame( 'verified_event_inventory', $result['production_context']['identifier_source'] );
	}

	public static function large_inventory_provider(): array {
		return array(
			'dinghy-sized'       => array( 115 ),
			'knuckleheads-sized' => array( 206 ),
		);
	}

	public function test_inventory_above_safety_ceiling_is_explicitly_incomplete(): void {
		$this->install_inventory( 501 );

		$result = $this->qualify( array( 'flow_id' => $this->flow_id ) );

		$this->assertFalse( $result['production_context']['complete'] );
		$this->assertNull( $result['production_context']['processed'] );
		$this->assertNull( $result['production_context']['production_eligible'] );
		$this->assertStringContainsString( 'observed 100 of 501', $result['production_context']['error'] );
	}

	public function test_audit_forwards_persisted_context_and_reports_truthful_counts(): void {
		$this->install_inventory( 115 );
		$calls = array();
		add_action(
			'wp_before_execute_ability',
			static function ( $name, $input ) use ( &$calls ): void {
				if ( 'extrachill/qualify-venue' === $name ) {
					$calls[] = $input;
				}
			},
			10,
			2
		);

		$row = $this->audit( array( 'dry_run' => true ) );

		$this->assertCount( 1, $calls );
		$this->assertSame( $this->flow_id, $calls[0]['flow_id'] );
		$this->assertFalse( $calls[0]['persist_verdict'] );
		$this->assertSame( 115, $row['raw_extracted'] );
		$this->assertSame( 115, $row['unique_source'] );
		$this->assertSame( 115, $row['processed'] );
		$this->assertSame( 0, $row['production_eligible'] );
		$this->assertTrue( $row['complete'] );
		$this->assertSame( 'verified_event_inventory', $row['identifier_source'] );
		$this->assertSame( 'expected_zero', $row['action'], 'A source whose events are all imported is healthy.' );
	}

	public function test_audit_reports_incomplete_lifecycle_counts_as_non_authoritative(): void {
		$this->install_inventory( 501 );

		$row = $this->audit( array( 'dry_run' => true ) );

		$this->assertFalse( $row['complete'] );
		$this->assertNull( $row['processed'] );
		$this->assertNull( $row['production_eligible'] );
		$this->assertStringContainsString( 'observed 100 of 501', $row['diagnostic_error'] );
		$this->assertSame( 'unexpected_pass', $row['action'] );
	}

	public function test_stale_source_is_proposed_in_dry_run_then_repaired_only_when_confirmed(): void {
		$this->seed_flow(
			array(
				'source_url' => 'https://venue.example/stale',
				'venue_name' => 'Test Venue',
			)
		);
		$this->answer_handler( array() );
		$this->answer_scraper(
			static fn( string $url ): array => 'https://venue.example/events' === $url
				? array(
					array(
						'title'     => 'One',
						'startDate' => '2026-08-01',
					),
					array(
						'title'     => 'Two',
						'startDate' => '2026-08-02',
					),
				)
				: array()
		);

		$result = $this->qualify( array( 'flow_id' => $this->flow_id ) );
		$this->assertSame( 0, $result['production_context']['production_eligible'] );
		$this->assertSame( 'https://venue.example/events', $result['repair_proposal']['proposed'] );

		$this->assertSame( 'repair_proposed', $this->audit( array( 'dry_run' => true ) )['action'] );
		$this->assertSame( 'https://venue.example/stale', $this->stored_source_url() );

		$this->assertSame( 'repaired', $this->audit( array( 'apply_repair' => true ) )['action'] );
		$this->assertSame( 'https://venue.example/events', $this->stored_source_url() );
	}

	public function test_apply_repair_requires_explicit_confirmation(): void {
		$this->assertTrue( VenueRequalifier::validate_audit_options( true, false, true ) );
		$this->assertTrue( VenueRequalifier::validate_audit_options( false, true, false ) );
		foreach ( array( array( true, false, false ), array( true, true, true ) ) as $options ) {
			$error = VenueRequalifier::validate_audit_options( ...$options );
			$this->assertWPError( $error );
			$this->assertStringContainsString( '--apply-repair requires --yes', $error->get_error_message() );
		}
	}

	private function stored_source_url(): string {
		return $this->flow_steps( $this->flow_id )['event_import']['handler_configs']['universal_web_scraper']['source_url'];
	}

	/** Store a flow whose source reports this many events, all imported before. */
	private function install_inventory( int $count ): void {
		$this->seed_flow(
			array(
				'source_url'        => 'https://venue.example/events',
				'venue_name'        => 'Test Venue',
				'venue_coordinates' => '32,-79',
			)
		);
		$items       = array();
		$identifiers = array();
		foreach ( range( 1, $count ) as $index ) {
			$item          = array(
				'title'     => 'Event ' . $index,
				'startDate' => sprintf( '2026-08-%02d', ( ( $index - 1 ) % 28 ) + 1 ),
			);
			$items[]       = $item;
			$identifiers[] = EventIdentifierGenerator::generate( $item['title'], $item['startDate'], 'Test Venue' );
		}
		// Above the ceiling nothing is classified, so there is nothing to seed.
		if ( $count <= 500 ) {
			$this->seed_processed_items( $identifiers );
		}
		$this->answer_scraper( static fn(): array => $items );
		// The raw handler never returns more than 100 packets.
		$this->answer_handler( array_slice( $identifiers, 0, 100 ), $count > 100 );
	}

	/** Audit the stored flow's zero-yield runs and return its row. */
	private function audit( array $options ): array {
		$requalifier = new VenueRequalifier();
		$candidates  = $requalifier->zero_yield_candidates( 1, false, 200 );
		$this->assertSame( array( $this->flow_id ), array_column( (array) $candidates, 'flow_id' ) );

		$rows = $requalifier->audit_zero_yield( $candidates, $options );
		$this->assertIsArray( $rows );
		$this->assertCount( 1, $rows );
		return $rows[0];
	}
}
