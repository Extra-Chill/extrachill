<?php
/**
 * Diagnostic Event Retention System Task.
 *
 * Runs `extrachill_analytics_run_event_retention()` daily through Data
 * Machine's recurring schedule on the network main site:
 *
 *   wp datamachine system run analytics_event_retention
 *   wp datamachine jobs list --task=analytics_event_retention
 *
 * @package ExtraChill\Analytics
 */

namespace ExtraChill\Analytics;

use DataMachine\Engine\AI\System\Tasks\SystemTask;

defined( 'ABSPATH' ) || exit;

class EventRetentionTask extends SystemTask {

	/**
	 * Task type identifier.
	 */
	public const TASK_TYPE = 'analytics_event_retention';

	/**
	 * Get the task type identifier.
	 *
	 * @return string
	 */
	public function getTaskType(): string {
		return self::TASK_TYPE;
	}

	/**
	 * Agent-less maintenance task.
	 *
	 * @return bool
	 */
	public function requiresAgentContext(): bool {
		return false;
	}

	/**
	 * Task metadata for the Data Machine system surface.
	 *
	 * @return array
	 */
	public static function getTaskMeta(): array {
		return array(
			'label'           => 'Analytics Event Retention',
			'description'     => 'Deletes diagnostic analytics events (404_error, search, search_attack, redirect_fire, bridge_impression) older than 90 days, in bounded batches. Other event types are kept.',
			'setting_key'     => EXTRACHILL_ANALYTICS_EVENT_RETENTION_SETTING,
			'default_enabled' => true,
			'supports_run'    => true,
		);
	}

	/**
	 * Run one retention pass.
	 *
	 * Params (optional): `dry_run` (bool), `max_rows` (int), `batch_size` (int).
	 *
	 * @param int   $jobId  Job ID from DM Jobs table.
	 * @param array $params Task parameters.
	 */
	public function executeTask( int $jobId, array $params ): void {
		if ( is_multisite() && ! is_main_site() ) {
			$this->completeJob(
				$jobId,
				array(
					'skipped' => true,
					'reason'  => 'Analytics event retention runs on the network main site only.',
				)
			);
			return;
		}

		try {
			$this->completeJob( $jobId, extrachill_analytics_run_event_retention( $params ) );
		} catch ( \RuntimeException $error ) {
			$this->failJob( $jobId, $error->getMessage() );
		}
	}
}
