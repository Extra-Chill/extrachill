<?php
/** Venue expansion Data Machine task contract tests. */

namespace ExtraChillEvents\Tests\Unit\Core;

use DataMachine\Engine\Tasks\TaskScheduler;
use ExtraChillEvents\Core\VenueExpansionRunner;
use ExtraChillEvents\Steps\VenueExpansion\VenueExpansionSystemTask;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Stubs/system-task-base-stub.php';
require_once dirname( __DIR__, 3 ) . '/inc/core/VenueExpansionRunner.php';
require_once dirname( __DIR__, 3 ) . '/inc/Steps/VenueExpansion/VenueExpansionSystemTask.php';

class VenueExpansionSystemTaskTest extends TestCase {
	public function test_task_is_batch_only_and_site_scoped(): void {
		$task = new VenueExpansionSystemTask();
		$meta = $task::getTaskMeta();

		$this->assertSame( 'extrachill_venue_expansion', $task->getTaskType() );
		$this->assertTrue( $task->requiresAgentContext() );
		$this->assertFalse( $meta['supports_run'] );
		$this->assertTrue( $meta['mutates'] );
	}

	public function test_task_completes_with_machine_readable_report(): void {
		$GLOBALS['ec_test_systemtask_calls'] = array();
		$task = new class() extends VenueExpansionSystemTask {
			protected function runCity( array $params ): array {
				$report           = VenueExpansionRunner::emptyReport( 'Austin, TX', 1 );
				$report['status'] = 'completed';
				return $report;
			}

			protected function completeJob( int $jobId, array $data ): void {
				$GLOBALS['ec_test_systemtask_calls'][] = array(
					'method' => 'completeJob',
					'job_id' => $jobId,
					'data'   => $data,
				);
			}
		};
		$task->executeTask( 91, array() );

		$this->assertSame( 'completeJob', $GLOBALS['ec_test_systemtask_calls'][0]['method'] );
		$this->assertSame( VenueExpansionRunner::REPORT_SCHEMA, $GLOBALS['ec_test_systemtask_calls'][0]['data']['venue_expansion_report']['schema'] );
	}

	public function test_task_fails_for_retryable_partial_city_failure(): void {
		$GLOBALS['ec_test_systemtask_calls'] = array();
		$task = new class() extends VenueExpansionSystemTask {
			protected function runCity( array $params ): array {
				return array(
					'retryable_failure' => true,
					'error'             => array( 'message' => 'Rate limited.' ),
				);
			}

			protected function persistPartialReport( int $job_id, array $report ): void {
				$GLOBALS['ec_test_partial_report'] = $report;
			}

			protected function failJob( int $jobId, string $message ): void {
				$GLOBALS['ec_test_systemtask_calls'][] = array(
					'method'  => 'failJob',
					'job_id'  => $jobId,
					'message' => $message,
				);
			}
		};
		$task->executeTask( 92, array() );

		$this->assertSame( 'failJob', $GLOBALS['ec_test_systemtask_calls'][0]['method'] );
		$this->assertSame( 'Rate limited.', $GLOBALS['ec_test_partial_report']['error']['message'] );
	}

	public function test_partial_report_schedules_continuation_and_completes_as_continued(): void {
		$GLOBALS['ec_test_systemtask_calls'] = array();
		$GLOBALS['ec_test_continuations']    = array();
		$task = self::partialTask( 5001 );
		$task->executeTask(
			93,
			array(
				'city'                      => 'Denver, CO',
				'max_venues'                => 15,
				'time_budget_seconds'       => 90,
				'per_venue_timeout_seconds' => 60,
				'scheduled_at'              => '2026-01-01 00:00:00',
				'pipeline_job_id'           => 900,
				'pipeline_step_id'          => 'step',
				'agent_id'                  => 7,
				'agent_slug'                => 'extra-chill-bot',
				'job'                       => array( 'job_id' => 93 ),
			)
		);

		$this->assertCount( 1, $GLOBALS['ec_test_continuations'] );
		$scheduled = $GLOBALS['ec_test_continuations'][0];
		$this->assertSame( 'Denver, CO', $scheduled['params']['city'] );
		$this->assertSame( 15, $scheduled['params']['max_venues'] );
		$this->assertSame( 90, $scheduled['params']['time_budget_seconds'] );
		$this->assertSame( 60, $scheduled['params']['per_venue_timeout_seconds'] );
		$this->assertSame( 900, $scheduled['params']['continuation_of'] );
		$this->assertSame( 900, $scheduled['params']['continuation_root_job_id'] );
		$this->assertSame( 1, $scheduled['params']['continuation_attempt'] );
		$this->assertSame( 4, $scheduled['params']['resume']['next_index'] );
		$this->assertSame( 0, $scheduled['scheduled_at'] );
		$this->assertArrayNotHasKey( 'scheduled_at', $scheduled['params'] );
		$this->assertArrayNotHasKey( 'pipeline_job_id', $scheduled['params'] );
		$this->assertSame(
			array(
				'origin'     => 'extrachill_venue_expansion',
				'agent_id'   => 7,
				'agent_slug' => 'extra-chill-bot',
			),
			$scheduled['context']
		);

		$call = $GLOBALS['ec_test_systemtask_calls'][0];
		$this->assertSame( 'completeJob', $call['method'] );
		$this->assertSame( 'continued', $call['data']['venue_expansion_report']['status'] );
		$this->assertSame( 5001, $call['data']['venue_expansion_report']['continuation_job_id'] );
		$this->assertArrayNotHasKey( 'resume', $call['data']['venue_expansion_report'] );
	}

	public function test_rate_limited_continuation_is_scheduled_for_its_cooldown(): void {
		$GLOBALS['ec_test_systemtask_calls'] = array();
		require_once __DIR__ . '/Stubs/task-scheduler-stub.php';
		TaskScheduler::$calls = array();
		$task                 = new class() extends VenueExpansionSystemTask {
			protected function runCity( array $params ): array {
				$report                     = VenueExpansionRunner::emptyReport( 'Denver, CO', 15 );
				$report['status']           = 'partial';
				$report['remaining_venues'] = 11;
				if ( empty( $params['continuation_attempt'] ) ) {
					$report['continuation_scheduled_at'] = 1800002700;
				}
				return $report;
			}
		};
		$task->executeTask( 93, array( 'city' => 'Denver, CO' ) );

		$this->assertCount( 1, TaskScheduler::$calls );
		$scheduled = TaskScheduler::$calls[0];
		$this->assertSame( 1800002700, $scheduled['params']['scheduled_at'] ?? null );
		$this->assertSame( 0, $scheduled['parentJobId'] );
		$report = $GLOBALS['ec_test_systemtask_calls'][0]['data']['venue_expansion_report'];
		$this->assertSame( 'continued', $report['status'] );
		$this->assertSame( 1800002700, $report['continuation_scheduled_at'] );

		$task->executeTask( $report['continuation_job_id'], $scheduled['params'] );

		$this->assertCount( 2, TaskScheduler::$calls );
		$this->assertArrayNotHasKey( 'scheduled_at', TaskScheduler::$calls[1]['params'] );
		$this->assertSame( 0, TaskScheduler::$calls[1]['parentJobId'] );
	}

	public function test_continuation_chain_is_capped_with_explicit_failure(): void {
		$GLOBALS['ec_test_systemtask_calls'] = array();
		$GLOBALS['ec_test_continuations']    = array();
		$task = self::partialTask( 5002 );
		$task->executeTask(
			94,
			array(
				'city'                 => 'Denver, CO',
				'agent_slug'           => 'extra-chill-bot',
				'continuation_attempt' => VenueExpansionSystemTask::MAX_CONTINUATIONS,
			)
		);

		$this->assertCount( 0, $GLOBALS['ec_test_continuations'] );
		$this->assertSame( 'failJob', $GLOBALS['ec_test_systemtask_calls'][0]['method'] );
		$this->assertStringContainsString( 'exceeded 10 continuation jobs', $GLOBALS['ec_test_systemtask_calls'][0]['message'] );
		$this->assertSame( 'continuation_limit_exceeded', $GLOBALS['ec_test_partial_report']['error']['code'] );
	}

	public function test_continuation_schedule_failure_fails_with_reason(): void {
		$GLOBALS['ec_test_systemtask_calls'] = array();
		$GLOBALS['ec_test_continuations']    = array();
		$task = self::partialTask( 'queued task requires agent context' );
		$task->executeTask( 95, array( 'city' => 'Denver, CO' ) );

		$this->assertSame( 'failJob', $GLOBALS['ec_test_systemtask_calls'][0]['method'] );
		$this->assertStringContainsString( 'queued task requires agent context', $GLOBALS['ec_test_systemtask_calls'][0]['message'] );
	}

	/** Task double whose runner always returns a partial report. */
	private static function partialTask( $schedule_result ): VenueExpansionSystemTask {
		$GLOBALS['ec_test_schedule_result'] = $schedule_result;
		return new class() extends VenueExpansionSystemTask {
			protected function runCity( array $params ): array {
				$report                     = VenueExpansionRunner::emptyReport( 'Denver, CO', 15 );
				$report['status']           = 'partial';
				$report['remaining_venues'] = 11;
				$report['resume']           = array(
					'pipeline'   => array( 'id' => 9 ),
					'candidates' => array(),
					'next_index' => 4,
				);
				return $report;
			}

			protected function scheduleContinuation( array $params, array $context, string $operation_key, int $scheduled_at = 0 ) {
				$GLOBALS['ec_test_continuations'][] = array(
					'params'        => $params,
					'context'       => $context,
					'operation_key' => $operation_key,
					'scheduled_at'  => $scheduled_at,
				);
				return $GLOBALS['ec_test_schedule_result'];
			}

			protected function persistPartialReport( int $job_id, array $report ): void {
				$GLOBALS['ec_test_partial_report'] = $report;
			}

			protected function completeJob( int $jobId, array $data ): void {
				$GLOBALS['ec_test_systemtask_calls'][] = array(
					'method' => 'completeJob',
					'job_id' => $jobId,
					'data'   => $data,
				);
			}

			protected function failJob( int $jobId, string $message ): void {
				$GLOBALS['ec_test_systemtask_calls'][] = array(
					'method'  => 'failJob',
					'job_id'  => $jobId,
					'message' => $message,
				);
			}
		};
	}
}
