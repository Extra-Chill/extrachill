<?php
/** Venue expansion planning and reporting tests. */

namespace ExtraChillEvents\Tests\Unit\Core;

use ExtraChillEvents\Abilities\VenueExpansionAbilities;
use ExtraChillEvents\Core\VenueExpansionRunner;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 3 ) . '/inc/core/VenueExpansionRunner.php';
require_once dirname( __DIR__, 3 ) . '/inc/Abilities/VenueExpansionAbilities.php';
require_once __DIR__ . '/Stubs/system-task-base-stub.php';

class VenueExpansionPlanTest extends TestCase {
	public function test_plan_enforces_city_venue_and_rate_bounds(): void {
		$plan = VenueExpansionAbilities::buildPlan(
			array(
				'cities'               => array( 'A', 'B', 'C', 'D' ),
				'max_cities'           => 3,
				'discovery_budget'     => 2,
				'max_venues_per_city'  => 99,
				'qualification_budget' => 25,
			)
		);
		$this->assertCount( 2, $plan['cities'] );
		$this->assertSame( 20, $plan['bounds']['max_venues_per_city'] );
		$this->assertSame( 25, $plan['rate_budget']['qualification_operations'] );
		$this->assertSame( 20, $plan['items'][0]['qualification_budget'] );
		$this->assertSame( 5, $plan['items'][1]['qualification_budget'] );
		$this->assertSame( 60, $plan['rate_budget']['city_start_interval'] );
		$this->assertNotSame( $plan['items'][0]['scheduled_at'], $plan['items'][1]['scheduled_at'] );
		$this->assertSame( VenueExpansionRunner::DEFAULT_TIME_BUDGET_SECONDS, $plan['items'][0]['time_budget_seconds'] );
		$custom = VenueExpansionAbilities::buildPlan(
			array(
				'city'                     => 'A',
				'city_time_budget_seconds' => 45,
			)
		);
		$this->assertSame( 45, $custom['items'][0]['time_budget_seconds'] );
		$this->assertSame( 45, $custom['bounds']['city_time_budget_seconds'] );
	}

	public function test_default_plan_runs_one_discovery_query_per_city(): void {
		$plan = VenueExpansionAbilities::buildPlan( array( 'cities' => array( 'Austin, TX' ) ) );

		$this->assertSame( array( 'music venues in Austin, TX' ), $plan['cities'][0]['discovery_queries'] );
		$this->assertSame( 3, $plan['cities'][0]['discovery_requests'] );
		$this->assertSame( '', $plan['items'][0]['query'] );
		$this->assertSame( '', $plan['items'][0]['preset'] );
		$this->assertSame( 3, $plan['items'][0]['max_discovery_requests'] );
	}

	public function test_small_room_preset_budgets_every_query_per_city(): void {
		$plan = VenueExpansionAbilities::buildPlan(
			array(
				'cities'           => array( 'Austin, TX', 'Denver, CO', 'Boise, ID' ),
				'discovery_budget' => 2,
				'preset'           => 'small-room',
			)
		);

		$this->assertCount( 2, $plan['cities'], 'discovery_budget still caps cities.' );
		$this->assertSame(
			array(
				'music venues in Austin, TX',
				'live music bar in Austin, TX',
				'dive bar live music in Austin, TX',
				'small concert venue in Austin, TX',
				'listening room in Austin, TX',
			),
			$plan['cities'][0]['discovery_queries']
		);
		$this->assertSame( 15, $plan['cities'][0]['discovery_requests'] );
		$this->assertSame( 2, $plan['rate_budget']['discovery_operations'] );
		$this->assertSame( 30, $plan['rate_budget']['discovery_requests'] );
		$this->assertSame( 'small-room', $plan['items'][1]['preset'] );
		$this->assertSame( 15, $plan['items'][1]['max_discovery_requests'] );
	}

	public function test_small_town_preset_budgets_web_search_separately(): void {
		$plan = VenueExpansionAbilities::buildPlan(
			array(
				'cities'               => array( 'Florence, SC', 'Sumter, SC', 'Beaufort, SC' ),
				'discovery_budget'     => 2,
				'qualification_budget' => 1,
				'preset'               => 'small-town',
			)
		);

		$this->assertSame( array( 'music venues in Florence, SC' ), $plan['cities'][0]['discovery_queries'] );
		$this->assertSame( 3, $plan['cities'][0]['web_search_requests'] );
		$this->assertSame( 'small-town', $plan['items'][1]['preset'] );
		$this->assertSame( 12, $plan['items'][1]['max_discovery_requests'] );
		$this->assertSame( 24, $plan['rate_budget']['discovery_requests'] );
		$this->assertSame( 6, $plan['rate_budget']['web_search_requests'] );
		$this->assertSame( 1, $plan['rate_budget']['qualification_operations'] );
	}

	public function test_custom_query_and_country_flow_into_the_plan(): void {
		$plan = VenueExpansionAbilities::buildPlan(
			array(
				'city'    => 'Leeds',
				'country' => 'gb',
				'query'   => 'jazz clubs',
			)
		);

		$this->assertSame( array( 'jazz clubs in Leeds, GB' ), $plan['cities'][0]['discovery_queries'] );
		$this->assertSame( 'jazz clubs', $plan['items'][0]['query'] );
	}

	public function test_unknown_preset_is_rejected_before_planning(): void {
		$ability = new VenueExpansionAbilities( static function () { return false; } );
		$result  = $ability->executeExpand( array( 'city' => 'Austin, TX', 'preset' => 'arena-only' ) );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'invalid_preset', $result->get_error_code() );
	}

	public function test_dry_run_is_default_and_never_schedules(): void {
		$calls   = 0;
		$ability = new VenueExpansionAbilities(
			static function () use ( &$calls ) {
				++$calls;
				return false;
			}
		);
		$result  = $ability->executeExpand( array( 'city' => 'Austin, TX' ) );
		$this->assertSame( 'plan', $result['mode'] );
		$this->assertTrue( $result['plan']['dry_run'] );
		$this->assertSame( 0, $calls );
	}

	public function test_apply_schedules_exactly_the_prebounded_items(): void {
		$scheduled = array();
		$ability   = new VenueExpansionAbilities(
			static function ( array $items ) use ( &$scheduled ) {
				$scheduled = $items;
				return array(
					'batch_id'     => 'test',
					'batch_job_id' => 9,
					'total'        => count( $items ),
					'scheduled'    => 0,
					'chunk_size'   => 1,
				);
			}
		);
		$result    = $ability->executeExpand(
			array(
				'cities'           => array( 'A', 'B', 'C' ),
				'max_cities'       => 2,
				'discovery_budget' => 2,
				'agent_slug'       => 'extra-chill-bot',
				'apply'            => true,
			)
		);
		$this->assertSame( 'apply', $result['mode'] );
		$this->assertCount( 2, $scheduled );
		$this->assertSame( $result['plan']['items'], $scheduled );
		$this->assertFalse( $result['plan']['dry_run'] );
	}

	public function test_apply_requires_agent_context_for_worker_permissions(): void {
		$ability = new VenueExpansionAbilities( static function () { return false; } );
		$result  = $ability->executeExpand( array( 'city' => 'Austin, TX', 'apply' => true ) );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'agent_context_required', $result->get_error_code() );
	}

	public function test_expansion_task_can_be_loaded_before_registry_hydration(): void {
		$method = new \ReflectionMethod( VenueExpansionAbilities::class, 'ensureExpansionTaskAvailable' );
		$method->setAccessible( true );

		$this->assertTrue( $method->invoke( null ) );
		$this->assertTrue( class_exists( \ExtraChillEvents\Steps\VenueExpansion\VenueExpansionSystemTask::class ) );
	}

	public function test_report_schema_preserves_per_city_and_aggregate_evidence(): void {
		$one                                     = VenueExpansionRunner::emptyReport( 'A', 3 );
		$one['status']                           = 'completed';
		$one['counts']['added']                  = 2;
		$one['counts']['rejected']               = 1;
		$one['rejection_reasons']['bot_blocked'] = 1;
		$two                                     = VenueExpansionRunner::emptyReport( 'B', 2 );
		$two['status']                           = 'completed';
		$two['counts']['skipped']                = 4;
		$two['rejection_reasons']['unsupported_source'] = 2;

		$report = VenueExpansionAbilities::aggregateReports( array( $one, $two ), 2 );
		$this->assertSame( VenueExpansionRunner::REPORT_SCHEMA, $report['schema'] );
		$this->assertSame( 'completed', $report['status'] );
		$this->assertSame( 2, $report['counts']['added'] );
		$this->assertSame( 4, $report['counts']['skipped'] );
		$this->assertSame( 1, $report['rejection_reasons']['bot_blocked'] );
		$this->assertCount( 2, $report['cities'] );
	}

	public function test_report_counts_web_search_errors_by_city_and_keeps_first_message(): void {
		$quota = array( 'code' => 'web_search_quota_exceeded', 'message' => 'Credits exhausted.' );
		$rate  = array( 'code' => 'web_search_rate_limited', 'message' => 'Try again later.' );
		$one   = array( 'status' => 'completed', 'web_search_errors' => array( $quota, $quota, $rate ) );
		$two   = array( 'status' => 'completed', 'web_search_errors' => array( array( 'code' => $quota['code'], 'message' => 'Later message.' ) ) );
		$three = array( 'status' => 'completed' );

		$result = VenueExpansionAbilities::aggregateReports( array( $one, $two, $three ), 3 );

		$this->assertSame(
			array(
				'web_search_quota_exceeded' => array( 'count' => 2, 'message' => 'Credits exhausted.' ),
				'web_search_rate_limited'   => array( 'count' => 1, 'message' => 'Try again later.' ),
			),
			$result['web_search_errors']
		);
		$this->assertSame( 'Web search failed in 2/3 cities: Credits exhausted.', $result['web_search_summary'] );
	}

	public function test_report_exposes_processing_and_failed_city_state(): void {
		$processing           = VenueExpansionRunner::emptyReport( 'A', 1 );
		$failed               = VenueExpansionRunner::emptyReport( 'B', 1 );
		$failed['status']      = 'failed';
		$report                = VenueExpansionAbilities::aggregateReports( array( $processing, $failed ), 2 );
		$this->assertSame( 'processing', $report['status'] );
		$this->assertSame( 1, $report['city_statuses']['failed'] );
		$this->assertSame( 1, $report['city_statuses']['processing'] );
		$this->assertSame( 1, $report['cities_reported'] );
	}

	/** The per-venue cap defaults, clamps, and casts like the other plan bounds. */
	public function test_plan_normalizes_per_venue_timeout(): void {
		$default = VenueExpansionAbilities::buildPlan( array( 'city' => 'A' ) );
		$low     = VenueExpansionAbilities::buildPlan(
			array(
				'city'                      => 'A',
				'per_venue_timeout_seconds' => 1,
			)
		);
		$high    = VenueExpansionAbilities::buildPlan(
			array(
				'city'                      => 'A',
				'per_venue_timeout_seconds' => 9999,
			)
		);
		$custom  = VenueExpansionAbilities::buildPlan(
			array(
				'city'                      => 'A',
				'per_venue_timeout_seconds' => '45',
			)
		);

		$this->assertSame( VenueExpansionRunner::DEFAULT_PER_VENUE_TIMEOUT_SECONDS, $default['items'][0]['per_venue_timeout_seconds'] );
		$this->assertSame( VenueExpansionRunner::MIN_PER_VENUE_TIMEOUT_SECONDS, $low['items'][0]['per_venue_timeout_seconds'] );
		// The per-venue cap is clamped to the per-run budget (default 90s).
		$this->assertSame( VenueExpansionRunner::DEFAULT_TIME_BUDGET_SECONDS, $high['items'][0]['per_venue_timeout_seconds'] );
		$this->assertSame( 45, $custom['items'][0]['per_venue_timeout_seconds'] );
	}

	/** The per-venue cap must fit inside the per-run budget; the plan reports both. */
	public function test_plan_fits_per_venue_timeout_inside_city_time_budget(): void {
		$default = VenueExpansionAbilities::buildPlan( array( 'city' => 'A' ) );
		$tight   = VenueExpansionAbilities::buildPlan(
			array(
				'city'                      => 'A',
				'city_time_budget_seconds'  => 30,
				'per_venue_timeout_seconds' => 60,
			)
		);
		$wide    = VenueExpansionAbilities::buildPlan(
			array(
				'city'                      => 'A',
				'city_time_budget_seconds'  => 180,
				'per_venue_timeout_seconds' => 9999,
			)
		);

		// Defaults: a 60s venue cap inside a 90s run budget.
		$this->assertSame( 60, $default['items'][0]['per_venue_timeout_seconds'] );
		$this->assertSame( 90, $default['items'][0]['time_budget_seconds'] );
		$this->assertSame( 60, $default['bounds']['per_venue_timeout_seconds'] );
		$this->assertLessThanOrEqual( $default['bounds']['city_time_budget_seconds'], $default['bounds']['per_venue_timeout_seconds'] );
		$this->assertSame( 30, $tight['items'][0]['per_venue_timeout_seconds'] );
		$this->assertSame( 30, $tight['bounds']['per_venue_timeout_seconds'] );
		$this->assertSame( 180, $wide['items'][0]['per_venue_timeout_seconds'] );
	}

	public function test_report_shows_orphaned_child_cause_for_failed_city(): void {
		$jobs   = new VenueExpansionFakeJobs(
			array(
				2374678 => array(
					'job_id'        => 2374678,
					'status'        => 'failed',
					'status_reason' => 'stale_processing_recovered',
					'engine_data'   => array(
						'task_params' => array(
							'city'                 => 'Philadelphia, PA',
							'qualification_budget' => 15,
						),
						'error'       => 'Job exceeded processing timeout',
					),
				),
			),
			array(
				2374678 => array(
					array(
						'job_id'      => 2374679,
						'status'      => 'processing',
						'engine_data' => array(),
					),
				),
			)
		);
		$result = ( new VenueExpansionAbilities( null, $jobs ) )->executeReport( array( 'job_ids' => array( 2374678 ) ) );
		$row    = $result['cities'][0];

		$this->assertSame( 'failed', $row['status'] );
		$this->assertSame( 'Philadelphia, PA', $row['city'] );
		$this->assertSame( 'child_orphaned', $row['error']['code'] );
		$this->assertStringContainsString( 'failed - stale_processing_recovered', $row['error']['message'] );
		$this->assertStringContainsString( 'Job exceeded processing timeout', $row['error']['message'] );
		$this->assertStringContainsString( '#2374679', $row['error']['message'] );
		$this->assertSame( 2374679, $row['error']['child']['job_id'] );
		$this->assertSame( 'processing', $row['error']['child']['status'] );
		$this->assertNotSame( 'failed', $row['error']['message'] );
	}

	public function test_failure_cause_reports_child_error_and_never_bare_failed(): void {
		$cause = VenueExpansionAbilities::failureCause(
			array(
				'job_id'      => 5,
				'status'      => 'failed',
				'engine_data' => array(),
			),
			array(
				array(
					'job_id'        => 6,
					'status'        => 'failed',
					'status_reason' => 'system_task_failed',
					'engine_data'   => array( 'error_message' => 'Rate limited.' ),
				),
			)
		);
		$this->assertSame( 'task_failed', $cause['code'] );
		$this->assertStringContainsString( 'child job #6 failed - system_task_failed', $cause['message'] );
		$this->assertStringContainsString( 'Rate limited.', $cause['message'] );

		$bare = VenueExpansionAbilities::failureCause(
			array(
				'job_id' => 7,
				'status' => 'failed',
			)
		);
		$this->assertNotSame( 'failed', $bare['message'] );
		$this->assertStringContainsString( 'no failure reason', $bare['message'] );
	}

	public function test_report_follows_continuations_to_merged_final_report(): void {
		$first                        = VenueExpansionRunner::emptyReport( 'Denver, CO', 15 );
		$first['status']              = 'continued';
		$first['counts']['added']     = 4;
		$first['continuation_job_id'] = 20;
		$final                        = VenueExpansionRunner::emptyReport( 'Denver, CO', 15 );
		$final['status']              = 'completed';
		$final['counts']['added']     = 9;
		$final['counts']['rejected']  = 6;
		$jobs                         = new VenueExpansionFakeJobs(
			array(
				10 => self::job( 10, 'completed' ),
				20 => self::job( 20, 'completed' ),
			),
			array(
				10 => array( self::child( 11, $first ) ),
				20 => array( self::child( 21, $final ) ),
			)
		);
		$result = ( new VenueExpansionAbilities( null, $jobs ) )->executeReport( array( 'job_ids' => array( 10 ) ) );

		$this->assertSame( 'completed', $result['status'] );
		$this->assertSame( 9, $result['counts']['added'] );
		$this->assertSame( 6, $result['counts']['rejected'] );
		$this->assertSame( array( 20 ), $result['cities'][0]['continuation_chain'] );
	}

	public function test_report_stays_processing_while_continuation_pending(): void {
		$first                        = VenueExpansionRunner::emptyReport( 'Denver, CO', 15 );
		$first['status']              = 'continued';
		$first['counts']['added']     = 4;
		$first['continuation_job_id'] = 20;
		$jobs                         = new VenueExpansionFakeJobs(
			array(
				10 => self::job( 10, 'completed' ),
				20 => self::job( 20, 'pending' ),
			),
			array(
				10 => array( self::child( 11, $first ) ),
			)
		);
		$result = ( new VenueExpansionAbilities( null, $jobs ) )->executeReport( array( 'job_ids' => array( 10 ) ) );

		$this->assertSame( 'processing', $result['status'] );
		$this->assertSame( 'processing', $result['cities'][0]['status'] );
		$this->assertSame( 20, $result['cities'][0]['pending_continuation_job_id'] );
		$this->assertSame( 4, $result['counts']['added'] );
	}

	private static function job( int $job_id, string $status ): array {
		return array(
			'job_id' => $job_id,
			'status' => $status,
		);
	}

	private static function child( int $job_id, array $report ): array {
		return array(
			'job_id'      => $job_id,
			'status'      => 'completed',
			'engine_data' => array( 'venue_expansion_report' => $report ),
		);
	}
}

/** In-memory Data Machine jobs repository double. */
class VenueExpansionFakeJobs {
	private array $jobs;
	private array $children;

	public function __construct( array $jobs, array $children ) {
		$this->jobs     = $jobs;
		$this->children = $children;
	}

	public function get_job( int $job_id ): ?array {
		return $this->jobs[ $job_id ] ?? null;
	}

	public function get_children( int $job_id ): array {
		return $this->children[ $job_id ] ?? array();
	}
}
