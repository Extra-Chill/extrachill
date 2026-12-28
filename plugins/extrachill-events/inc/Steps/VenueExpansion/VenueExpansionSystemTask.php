<?php
/** Data Machine task for one bounded city expansion. */

namespace ExtraChillEvents\Steps\VenueExpansion;

defined( 'ABSPATH' ) || exit;

use DataMachine\Core\Database\Jobs\Jobs;
use DataMachine\Engine\AI\System\Tasks\SystemTask;
use DataMachine\Engine\Tasks\TaskScheduler;
use ExtraChillEvents\Core\VenueExpansionRunner;

class VenueExpansionSystemTask extends SystemTask {
	public const TASK_TYPE = 'extrachill_venue_expansion';

	/** Maximum continuation jobs one city may chain before failing explicitly. */
	public const MAX_CONTINUATIONS = 10;

	/** Task params carried from one run to its continuation. */
	private const CARRIED_PARAMS = array(
		'city',
		'country',
		'query',
		'preset',
		'max_discovery_requests',
		'max_venues',
		'qualification_budget',
		'skip_existing',
		'radius',
		'interval',
		'request_delay_ms',
		'max_verdict_age_days',
		'time_budget_seconds',
		'per_venue_timeout_seconds',
		'continuation_root_job_id',
	);

	public function getTaskType(): string {
		return self::TASK_TYPE;
	}

	public static function getTaskMeta(): array {
		return array(
			'label'            => 'Venue expansion (one city)',
			'description'      => 'Runs bounded venue discovery, qualification, and flow creation for one city.',
			'setting_key'      => null,
			'default_enabled'  => true,
			'supports_run'     => false,
			'mutates'          => true,
			'supports_dry_run' => false,
		);
	}

	public function executeTask( int $jobId, array $params ): void {
		$report = $this->runCity( $params );
		if ( ! empty( $report['retryable_failure'] ) ) {
			$this->persistPartialReport( $jobId, $report );
			$this->failJob( $jobId, 'Venue expansion stopped after a partial failure; rerun explicitly to resume.' );
			return;
		}
		if ( 'partial' === ( $report['status'] ?? '' ) ) {
			$this->continueCity( $jobId, $params, $report );
			return;
		}
		$this->completeJob( $jobId, array( 'venue_expansion_report' => $report ) );
	}

	/**
	 * Hand the remaining venues to a follow-up job of the same task type.
	 *
	 * The current job completes with a `continued` report pointing at the
	 * continuation, so no runner ever outlives its process deadline.
	 */
	protected function continueCity( int $job_id, array $params, array $report ): void {
		$attempt = max( 0, (int) ( $params['continuation_attempt'] ?? 0 ) );
		$resume  = (array) ( $report['resume'] ?? array() );
		unset( $report['resume'] );
		$city      = (string) ( $report['city'] ?? ( $params['city'] ?? '' ) );
		$remaining = (int) ( $report['remaining_venues'] ?? 0 );

		if ( $attempt >= self::MAX_CONTINUATIONS ) {
			$report['status']            = 'failed';
			$report['retryable_failure'] = true;
			$report['error']             = array(
				'code'    => 'continuation_limit_exceeded',
				'message' => sprintf( 'Venue expansion for %s exceeded %d continuation jobs with %d venues remaining; rerun explicitly to resume.', $city, self::MAX_CONTINUATIONS, $remaining ),
			);
			$this->persistPartialReport( $job_id, $report );
			$this->failJob( $job_id, $report['error']['message'] );
			return;
		}

		$current_root_id = (int) ( $params['pipeline_job_id'] ?? 0 );
		if ( $current_root_id <= 0 ) {
			$current_root_id = $job_id;
		}
		$next_params = array();
		foreach ( self::CARRIED_PARAMS as $key ) {
			if ( array_key_exists( $key, $params ) ) {
				$next_params[ $key ] = $params[ $key ];
			}
		}
		if ( empty( $next_params['continuation_root_job_id'] ) ) {
			$next_params['continuation_root_job_id'] = $current_root_id;
		}
		$next_params['resume']               = $resume;
		$next_params['continuation_of']      = $current_root_id;
		$next_params['continuation_attempt'] = $attempt + 1;

		$context = array_filter(
			array(
				'origin'     => 'extrachill_venue_expansion',
				'agent_id'   => (int) ( $params['agent_id'] ?? ( $params['job']['agent_id'] ?? 0 ) ),
				'agent_slug' => (string) ( $params['agent_slug'] ?? ( $params['job']['agent_slug'] ?? '' ) ),
			)
		);

		$scheduled_at = (int) ( $report['continuation_scheduled_at'] ?? 0 );
		$scheduled    = $this->scheduleContinuation( $next_params, $context, 'extrachill-venue-expansion-continuation:' . $job_id, $scheduled_at );
		if ( ! is_int( $scheduled ) || $scheduled <= 0 ) {
			$reason                      = is_string( $scheduled ) && '' !== $scheduled ? $scheduled : 'unknown scheduling error';
			$report['status']            = 'failed';
			$report['retryable_failure'] = true;
			$report['error']             = array(
				'code'    => 'continuation_schedule_failed',
				'message' => sprintf( 'Venue expansion for %s has %d venues remaining and the continuation job could not be scheduled: %s', $city, $remaining, $reason ),
			);
			$this->persistPartialReport( $job_id, $report );
			$this->failJob( $job_id, $report['error']['message'] );
			return;
		}

		$report['status']              = 'continued';
		$report['continuation_job_id'] = $scheduled;
		$this->completeJob( $job_id, array( 'venue_expansion_report' => $report ) );
	}

	/**
	 * Schedule the continuation job.
	 *
	 * @return int|string Job ID on success, or a failure reason.
	 */
	protected function scheduleContinuation( array $params, array $context, string $operation_key, int $scheduled_at = 0 ) {
		if ( ! class_exists( TaskScheduler::class ) ) {
			return 'Data Machine task scheduling is unavailable.';
		}
		if ( $scheduled_at > 0 ) {
			$params['scheduled_at'] = $scheduled_at;
		}
		$job_id = TaskScheduler::schedule( self::TASK_TYPE, $params, $context, 0, $operation_key );
		if ( ! is_int( $job_id ) ) {
			$error = TaskScheduler::getLastScheduleError();
			return (string) ( $error['message'] ?? 'TaskScheduler::schedule returned false.' );
		}
		return $job_id;
	}

	protected function runCity( array $params ): array {
		return ( new VenueExpansionRunner() )->runCity( $params );
	}

	/** Persist partial evidence before entering Data Machine's failure path. */
	protected function persistPartialReport( int $job_id, array $report ): void {
		$jobs_db                               = new Jobs();
		$engine_data                           = $jobs_db->retrieve_engine_data( $job_id );
		$engine_data['venue_expansion_report'] = $report;
		$jobs_db->store_engine_data( $job_id, $engine_data );
	}
}
