<?php
/**
 * Scheduled rechecks of flows that qualification paused.
 *
 * Action Scheduler runs a stored recheck with nobody logged in. The registered
 * qualification ability inspects the source, and Data Machine stores the
 * result on the flow. Only the source's responses are simulated, at
 * pre_http_request and the scraper ability.
 *
 * @package ExtraChillEvents\Tests\Unit\Core
 */

namespace ExtraChillEvents\Tests\Unit\Core;

use DataMachine\Core\Database\Flows\Flows;
use ExtraChillEvents\Core\QualifyRecheckHandler;
use ExtraChillEvents\Core\QualifyVerdict;
use ExtraChillEvents\Tests\Support\EventsSiteFixtures;
use ExtraChillEvents\Tests\Support\QualifyFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';
require_once dirname( __DIR__, 2 ) . '/Support/QualifyFixtures.php';

class QualifyRecheckHandlerTest extends \WP_UnitTestCase {

	use EventsSiteFixtures {
		set_up as private enter_events_site;
	}
	use QualifyFixtures;

	private const URL = 'https://example.com/events';

	/** Page with an Event the scraper cannot extract. */
	private const GAP_PAGE = '<html><body><script type="application/ld+json">{"@context":"https://schema.org","@type":"Event","name":"Show","startDate":"2030-01-01"}</script></body></html>';

	private const RESERVATION_PAGE = '<html><body><script src="https://cdn.opentable.com/widget.js"></script></body></html>';

	/** @var int Requests made to the source. */
	private int $requests = 0;

	public function set_up(): void {
		$this->enter_events_site();
		$this->requests = 0;
		$this->bind_workflow_abilities( array( 'datamachine/get-flows', 'datamachine/update-flow', 'datamachine/run-flow' ) );
	}

	/** Serve one page for every request to the source and let the scraper find these events. */
	private function serve_source( string $body, array $events = array(), int $status = 200 ): void {
		add_filter(
			'pre_http_request',
			function () use ( $body, $status ): array {
				++$this->requests;
				return array(
					'headers'  => array(),
					'body'     => $body,
					'response' => array(
						'code'    => $status,
						'message' => '',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			}
		);
		// Keep the installed ability's admin-only gate.
		$this->replace_ability(
			'data-machine-events/test-event-scraper',
			static fn(): array => array(
				'success'         => array() !== $events,
				'extraction_info' => array(
					'extraction_method'         => 'jsonld',
					'source_type'               => 'universal_web_scraper',
					'payload_type'              => 'event',
					'extracted_packet_count'    => count( $events ),
					'unique_source_event_count' => count( $events ),
				),
				'event_data'      => array( 'items' => $events ),
			),
			array( 'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ) )
		);
	}

	private function add_paused_flow(): int {
		return $this->add_flow(
			'Paused venue',
			array(
				'interval'      => 'manual',
				'paused_reason' => QualifyVerdict::EXTRACTION_GAP,
			),
			self::URL
		);
	}

	/** Queue a recheck and let Action Scheduler run it. */
	private function run_recheck( int $flow_id, string $verdict, int $consecutive_failures ): void {
		$this->assertSame( 0, get_current_user_id() );
		$action_id = as_schedule_single_action(
			time(),
			QualifyRecheckHandler::HOOK,
			array(
				array(
					'flow_id'              => $flow_id,
					'url'                  => self::URL,
					'verdict'              => $verdict,
					'consecutive_failures' => $consecutive_failures,
				),
			),
			QualifyRecheckHandler::GROUP
		);
		\ActionScheduler::runner()->process_action( $action_id );
		$this->assertSame( \ActionScheduler_Store::STATUS_COMPLETE, \ActionScheduler::store()->get_status( (string) $action_id ) );
	}

	/** @return \ActionScheduler_Action[] Rechecks waiting to run. */
	private function pending_rechecks(): array {
		return array_values(
			as_get_scheduled_actions(
				array(
					'hook'     => 'dme/qualify_recheck',
					'group'    => 'dme_qualify',
					'status'   => \ActionScheduler_Store::STATUS_PENDING,
					'per_page' => -1,
				)
			)
		);
	}

	private function scheduling( int $flow_id ): array {
		return ( new Flows() )->get_flow( $flow_id )['scheduling_config'];
	}

	private function run_count( int $flow_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE flow_id = %s', $wpdb->prefix . 'datamachine_jobs', (string) $flow_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Reads stored jobs.
	}

	/** Assert a recheck changes no flow. */
	private function assert_no_flow_writes( callable $recheck ): void {
		$queries = $this->record_queries( 'datamachine_flows' );
		$recheck();
		$writes = array_filter( $queries->getArrayCopy(), static fn( string $query ): bool => 1 === preg_match( '/^\s*(INSERT|UPDATE|REPLACE|DELETE)/i', $query ) );
		$this->assertSame( array(), $writes );
	}

	public function test_qualified_structured_triggers_resume(): void {
		$flow_id = $this->add_paused_flow();
		$this->serve_source(
			self::GAP_PAGE,
			array_map(
				static fn( int $day ): array => array(
					'title'     => "Show $day",
					'startDate' => "2030-01-0$day",
				),
				range( 1, 8 )
			)
		);

		$this->run_recheck( $flow_id, QualifyVerdict::EXTRACTION_GAP, 0 );

		$scheduling = $this->scheduling( $flow_id );
		$this->assertSame( 'daily', $scheduling['interval'] );
		$this->assertArrayNotHasKey( 'paused_reason', $scheduling );
		$this->assertTrue( $scheduling['resumed_by_qualify'] );
		$this->assertSame( 1, $this->run_count( $flow_id ), 'Resume starts a run through Data Machine' );
		$this->assertSame( array(), $this->pending_rechecks(), 'No reschedule on resume' );
	}

	public function test_still_failing_reschedules_with_incremented_failures(): void {
		$flow_id = $this->add_paused_flow();
		$this->serve_source( self::GAP_PAGE );

		$this->run_recheck( $flow_id, QualifyVerdict::EXTRACTION_GAP, 2 );

		$pending = $this->pending_rechecks();
		$this->assertCount( 1, $pending );
		$this->assertSame(
			array(
				'flow_id'              => $flow_id,
				'url'                  => self::URL,
				'verdict'              => QualifyVerdict::EXTRACTION_GAP,
				'consecutive_failures' => 3,
			),
			$pending[0]->get_args()[0]
		);
		$this->assertSame( 0, $this->run_count( $flow_id ) );
	}

	/** The verdict comes from this inspection, not from the one that paused the flow. */
	public function test_different_verdict_updates_reason_and_reschedules(): void {
		$flow_id = $this->add_paused_flow();
		$this->serve_source( 'Forbidden', array(), 403 );

		$this->run_recheck( $flow_id, QualifyVerdict::EXTRACTION_GAP, 0 );

		$this->assertSame( QualifyVerdict::BOT_BLOCKED, $this->scheduling( $flow_id )['paused_reason'] );
		$pending = $this->pending_rechecks();
		$this->assertCount( 1, $pending );
		$this->assertSame( QualifyVerdict::BOT_BLOCKED, $pending[0]->get_args()[0]['verdict'] );
	}

	public function test_permanent_verdict_stops_rescheduling(): void {
		$flow_id = $this->add_paused_flow();
		$this->serve_source( self::RESERVATION_PAGE );

		$this->run_recheck( $flow_id, QualifyVerdict::UNREACHABLE, 0 );

		$this->assertSame( array(), $this->pending_rechecks() );
		$this->assertSame( QualifyVerdict::RESERVATION_ONLY, $this->scheduling( $flow_id )['paused_reason'] );
	}

	public function test_unpaused_flow_is_noop(): void {
		$flow_id = $this->add_flow( 'Already unpaused', array( 'interval' => 'daily' ), self::URL );
		$this->serve_source( self::GAP_PAGE );

		$this->assert_no_flow_writes( fn() => $this->run_recheck( $flow_id, QualifyVerdict::EXTRACTION_GAP, 0 ) );

		$this->assertSame( array(), $this->pending_rechecks() );
		$this->assertSame( 0, $this->requests );
	}

	public function test_consecutive_failures_threshold_flags_stale(): void {
		$flow_id = $this->add_paused_flow();
		$this->serve_source( self::GAP_PAGE );

		// Five earlier failures plus this run reach the threshold of 6.
		$this->run_recheck( $flow_id, QualifyVerdict::EXTRACTION_GAP, 5 );

		$this->assertSame( 6, $this->scheduling( $flow_id )['stale_flag']['consecutive_failures'] );
		$this->assertSame( array(), $this->pending_rechecks(), 'No reschedule after stale flag' );
	}

	public function test_missing_flow_is_noop(): void {
		$this->serve_source( self::GAP_PAGE );

		$this->assert_no_flow_writes( fn() => $this->run_recheck( 999999, QualifyVerdict::EXTRACTION_GAP, 0 ) );

		$this->assertSame( array(), $this->pending_rechecks() );
		$this->assertSame( 0, $this->requests );
	}

	public function test_invalid_payload_is_noop(): void {
		$this->assert_no_flow_writes(
			static function (): void {
				QualifyRecheckHandler::handle( array() );
				QualifyRecheckHandler::handle( 'not-an-array' );
			}
		);
		$this->assertSame( array(), $this->pending_rechecks() );
	}
}
