<?php
/** Venue expansion planning, scheduling, and reporting abilities. */

namespace ExtraChillEvents\Abilities;

defined( 'ABSPATH' ) || exit;

use DataMachine\Core\Database\Jobs\Jobs;
use DataMachine\Engine\AI\System\Tasks\SystemTask;
use DataMachine\Engine\Tasks\TaskScheduler;
use ExtraChillEvents\Core\VenueExpansionRunner;
use ExtraChillEvents\Steps\VenueExpansion\VenueExpansionSystemTask;

class VenueExpansionAbilities {
	private static bool $registered = false;

	/** Maximum continuation hops followed when resolving one city's report. */
	public const MAX_CONTINUATION_FOLLOW = 12;

	/** @var callable|null */
	private $scheduler;

	/** @var Jobs|null Jobs repository (get_job, get_children); tests may inject a duck-typed double. */
	private $jobs_db;

	/**
	 * @param callable|null $scheduler Batch scheduler override.
	 * @param Jobs|null     $jobs_db   Jobs repository override (get_job, get_children).
	 */
	public function __construct( ?callable $scheduler = null, ?object $jobs_db = null ) {
		$this->scheduler = $scheduler;
		$this->jobs_db   = $jobs_db;
		if ( ! self::$registered ) {
			add_action( 'wp_abilities_api_init', array( $this, 'registerAbilities' ) );
			self::$registered = true;
		}
	}

	public function registerAbilities(): void {
		wp_register_ability(
			'extrachill/expand-venues',
			array(
				'label'               => __( 'Expand Venues', 'extrachill-events' ),
				'description'         => __( 'Plan or schedule bounded, resumable venue expansion for one or more cities.', 'extrachill-events' ),
				'category'            => 'extrachill-events',
				'input_schema'        => self::inputSchema(),
				'output_schema'       => array( 'type' => 'object' ),
				'execute_callback'    => array( $this, 'executeExpand' ),
				'permission_callback' => static function () {
					return current_user_can( 'manage_options' );
				},
				'meta'                => array( 'show_in_rest' => true ),
			)
		);
		wp_register_ability(
			'extrachill/venue-expansion-report',
			array(
				'label'               => __( 'Venue Expansion Report', 'extrachill-events' ),
				'description'         => __( 'Read per-city and aggregate results for venue expansion jobs.', 'extrachill-events' ),
				'category'            => 'extrachill-events',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'batch_job_id' => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'job_ids'      => array(
							'type'  => 'array',
							'items' => array( 'type' => 'integer' ),
						),
					),
				),
				'output_schema'       => array( 'type' => 'object' ),
				'execute_callback'    => array( $this, 'executeReport' ),
				'permission_callback' => static function () {
					return current_user_can( 'manage_options' );
				},
				'meta'                => array( 'show_in_rest' => true ),
			)
		);
	}

	public function executeExpand( array $input ): array|\WP_Error {
		self::loadDiscovery();
		$preset = sanitize_text_field( (string) ( $input['preset'] ?? '' ) );
		if ( '' !== $preset && ! VenueDiscoveryAbilities::isValidPreset( $preset ) ) {
			return new \WP_Error( 'invalid_preset', sprintf( 'Unknown discovery preset "%s".', $preset ), array( 'status' => 400 ) );
		}
		$plan = self::buildPlan( $input );
		if ( empty( $plan['cities'] ) ) {
			return new \WP_Error( 'missing_cities', 'At least one city is required.', array( 'status' => 400 ) );
		}
		if ( empty( $input['apply'] ) ) {
			return array(
				'mode' => 'plan',
				'plan' => $plan,
			);
		}
		if ( null === $this->scheduler && ! class_exists( TaskScheduler::class ) ) {
			return new \WP_Error( 'batch_unavailable', 'Data Machine batch scheduling is unavailable.', array( 'status' => 503 ) );
		}
		if ( null === $this->scheduler && ! self::ensureExpansionTaskAvailable() ) {
			return new \WP_Error( 'expansion_task_unavailable', 'Venue expansion task registration is unavailable.', array( 'status' => 503 ) );
		}
		$agent_context = array_filter(
			array(
				'agent_id'   => (int) ( $input['agent_id'] ?? 0 ),
				'agent_slug' => sanitize_text_field( (string) ( $input['agent_slug'] ?? '' ) ),
			)
		);
		if ( empty( $agent_context ) ) {
			return new \WP_Error( 'agent_context_required', 'Apply requires agent_id or agent_slug for queued ability permissions.', array( 'status' => 400 ) );
		}
		$context   = array_merge( array( 'origin' => 'extrachill_venue_expansion' ), $agent_context );
		$scheduler = $this->scheduler ?? static function ( array $items ) use ( $context ) {
			return TaskScheduler::scheduleBatch( VenueExpansionSystemTask::TASK_TYPE, $items, $context );
		};
		$batch     = $scheduler( $plan['items'] );
		if ( false === $batch ) {
			return new \WP_Error( 'batch_schedule_failed', 'Data Machine could not schedule the venue expansion batch.', array( 'status' => 500 ) );
		}
		$plan['dry_run'] = false;
		return array(
			'mode'  => 'apply',
			'plan'  => $plan,
			'batch' => $batch,
		);
	}

	/** Load the task lazily for CLI requests that execute before task registry hydration. */
	private static function ensureExpansionTaskAvailable(): bool {
		if ( class_exists( VenueExpansionSystemTask::class ) ) {
			return true;
		}
		if ( ! class_exists( SystemTask::class ) ) {
			return false;
		}
		require_once dirname( __DIR__ ) . '/core/VenueExpansionRunner.php';
		require_once dirname( __DIR__ ) . '/Steps/VenueExpansion/VenueExpansionSystemTask.php';
		return class_exists( VenueExpansionSystemTask::class );
	}

	/** Discovery owns preset definitions; load it for plan-time query counting. */
	private static function loadDiscovery(): void {
		if ( ! class_exists( VenueDiscoveryAbilities::class ) ) {
			require_once __DIR__ . '/VenueDiscoveryAbilities.php';
		}
	}

	/**
	 * Normalize bounds and allocate a global qualification-operation budget.
	 *
	 * `discovery_budget` caps discovery operations (one per city). A city may
	 * run several Places queries (custom query and/or preset); its Places
	 * request ceiling is reported as `discovery_requests` and forwarded to
	 * discovery as `max_discovery_requests`.
	 *
	 * @param array $input Expand-venues ability input.
	 * @return array Plan.
	 */
	public static function buildPlan( array $input ): array {
		self::loadDiscovery();
		$query  = sanitize_text_field( (string) ( $input['query'] ?? '' ) );
		$preset = sanitize_text_field( (string) ( $input['preset'] ?? '' ) );
		if ( ! VenueDiscoveryAbilities::isValidPreset( $preset ) ) {
			$preset = '';
		}
		$country_hint = strtoupper( sanitize_text_field( (string) ( $input['country'] ?? '' ) ) );
		$cities       = array();
		foreach ( (array) ( $input['cities'] ?? array( $input['city'] ?? '' ) ) as $city ) {
			$city = sanitize_text_field( (string) $city );
			if ( '' !== $city && ! in_array( $city, $cities, true ) ) {
				$cities[] = $city;
			}
		}
		$max_cities        = max( 1, min( 100, (int) ( $input['max_cities'] ?? 10 ) ) );
		$discovery_limit   = max( 1, min( 100, (int) ( $input['discovery_budget'] ?? $max_cities ) ) );
		$cities            = array_slice( $cities, 0, min( $max_cities, $discovery_limit ) );
		$max_venues        = max( 1, min( 20, (int) ( $input['max_venues_per_city'] ?? 10 ) ) );
		$remaining         = max( 0, min( 2000, (int) ( $input['qualification_budget'] ?? count( $cities ) * $max_venues ) ) );
		$city_delay        = max( 1, min( 3600, (int) ( $input['city_delay_seconds'] ?? 60 ) ) );
		$time_budget       = VenueExpansionRunner::normalizeTimeBudget( $input['city_time_budget_seconds'] ?? null );
		$per_venue_timeout = VenueExpansionRunner::effectivePerVenueTimeout( VenueExpansionRunner::normalizePerVenueTimeout( $input['per_venue_timeout_seconds'] ?? null ), $time_budget );
		$web_requests      = VenueDiscoveryAbilities::PRESET_SMALL_TOWN === $preset ? VenueDiscoveryAbilities::WEB_SEARCH_REQUESTS : 0;
		$start_time        = time();
		$items             = array();
		$city_plans        = array();
		foreach ( $cities as $index => $city ) {
			$location = '' !== $country_hint && 1 !== preg_match( '/(?:^|,\s*)' . preg_quote( $country_hint, '/' ) . '$/i', $city ) ? $city . ', ' . $country_hint : $city;
			$queries  = VenueDiscoveryAbilities::discoveryQueries( $location, '' !== $query ? $query : 'music venues in ' . $location, $preset );
			$requests = VenueDiscoveryAbilities::requestBudgetForQueries( count( $queries ) );
			if ( $web_requests > 0 ) {
				$requests = VenueDiscoveryAbilities::withWebResolutionBudget( $requests );
			}
			$allocated    = min( $max_venues, $remaining );
			$remaining   -= $allocated;
			$scheduled_at = $start_time + $index * $city_delay;
			$item         = array(
				'city'                      => $city,
				'country'                   => $country_hint,
				'query'                     => $query,
				'preset'                    => $preset,
				'max_discovery_requests'    => $requests,
				'max_venues'                => $max_venues,
				'qualification_budget'      => $allocated,
				'skip_existing'             => ! array_key_exists( 'skip_existing', $input ) || (bool) $input['skip_existing'],
				'radius'                    => max( 1, (int) ( $input['radius'] ?? 50 ) ),
				'interval'                  => sanitize_text_field( (string) ( $input['interval'] ?? 'daily' ) ),
				'request_delay_ms'          => max( 0, min( 10000, (int) ( $input['request_delay_ms'] ?? 1000 ) ) ),
				'max_verdict_age_days'      => max( 1, min( 365, (int) ( $input['max_verdict_age_days'] ?? 30 ) ) ),
				'time_budget_seconds'       => $time_budget,
				'per_venue_timeout_seconds' => $per_venue_timeout,
				'scheduled_at'              => $scheduled_at,
			);
			$items[]      = $item;
			$city_plans[] = array(
				'city'                     => $city,
				'discovery_queries'        => $queries,
				'discovery_requests'       => $requests,
				'web_search_requests'      => $web_requests,
				'qualification_operations' => $allocated,
				'max_venues'               => $max_venues,
				'scheduled_at'             => $scheduled_at,
			);
		}
		return array(
			'schema'      => VenueExpansionRunner::REPORT_SCHEMA,
			'dry_run'     => true,
			'bounds'      => array(
				'max_cities'                => $max_cities,
				'max_venues_per_city'       => $max_venues,
				'city_time_budget_seconds'  => $time_budget,
				'per_venue_timeout_seconds' => $per_venue_timeout,
			),
			'rate_budget' => array(
				'discovery_operations'     => count( $cities ),
				'discovery_requests'       => array_sum( array_column( $city_plans, 'discovery_requests' ) ),
				'web_search_requests'      => count( $cities ) * $web_requests,
				'qualification_operations' => array_sum( array_column( $city_plans, 'qualification_operations' ) ),
				'city_start_interval'      => $city_delay,
			),
			'cities'      => $city_plans,
			'items'       => $items,
		);
	}

	public function executeReport( array $input ): array|\WP_Error {
		$jobs_db      = $this->jobs_db ?? new Jobs();
		$roots        = array();
		$scheduled    = 0;
		$batch_status = '';
		if ( ! empty( $input['batch_job_id'] ) ) {
			$batch_job = $jobs_db->get_job( (int) $input['batch_job_id'] );
			if ( ! $batch_job || empty( $batch_job['engine_data']['batch'] ) ) {
				return new \WP_Error( 'jobs_not_found', 'Venue expansion batch was not found.', array( 'status' => 404 ) );
			}
			$scheduled    = (int) ( $batch_job['engine_data']['batch_total'] ?? 0 );
			$batch_status = (string) ( $batch_job['status'] ?? '' );
			$roots        = array_values(
				array_filter(
					(array) $jobs_db->get_children( (int) $input['batch_job_id'] ),
					static function ( $root ): bool {
						// Continuations are followed from their origin job, never counted twice.
						return empty( $root['engine_data']['task_params']['continuation_of'] );
					}
				)
			);
		} else {
			foreach ( (array) ( $input['job_ids'] ?? array() ) as $job_id ) {
				$job = $jobs_db->get_job( (int) $job_id );
				if ( $job ) {
					$roots[] = $job;
				}
			}
		}
		if ( empty( $roots ) && $scheduled <= 0 ) {
			return new \WP_Error( 'jobs_not_found', 'No venue expansion jobs were found.', array( 'status' => 404 ) );
		}
		$rows = array();
		foreach ( $roots as $root ) {
			$rows[] = self::resolveCityReport( $jobs_db, (array) $root );
		}
		$result = self::aggregateReports( $rows, $scheduled > 0 ? $scheduled : count( $roots ) );
		if ( '' !== $batch_status ) {
			$result['batch_status'] = $batch_status;
			if ( count( $roots ) < $scheduled && ! in_array( $batch_status, array( 'pending', 'processing' ), true ) ) {
				$result['status']           = 'completed_with_failures';
				$result['unstarted_cities'] = $scheduled - count( $roots );
			}
		}
		return $result;
	}

	/**
	 * Resolve one city's report from its root job, following continuations.
	 *
	 * @param Jobs   $jobs_db Jobs repository (get_job, get_children); tests may inject a duck-typed double.
	 * @param array  $root    Root task job row.
	 */
	public static function resolveCityReport( object $jobs_db, array $root ): array {
		$job         = $root;
		$last_report = null;
		$chain       = array();
		for ( $hop = 0; ; $hop++ ) {
			$children = (array) $jobs_db->get_children( (int) ( $job['job_id'] ?? 0 ) );
			$report   = null;
			foreach ( $children as $child ) {
				$candidate = $child['engine_data']['venue_expansion_report'] ?? null;
				if ( is_array( $candidate ) ) {
					$report = $candidate;
				}
			}

			if ( null === $report ) {
				$row = self::reportWithoutChildReport( $job, $children, $last_report );
				break;
			}

			$continuation_id = (int) ( $report['continuation_job_id'] ?? 0 );
			if ( 'continued' !== ( $report['status'] ?? '' ) || $continuation_id <= 0 ) {
				$row = $report;
				if ( 'failed' === ( $row['status'] ?? '' ) && self::isFailedStatus( (string) ( $job['status'] ?? '' ) ) ) {
					$row['error']        = (array) ( $row['error'] ?? array() );
					$row['error']['job'] = self::failureCause( $job, $children );
				}
				break;
			}

			$chain[]     = $continuation_id;
			$last_report = $report;
			if ( $hop + 1 >= self::MAX_CONTINUATION_FOLLOW ) {
				$row           = $report;
				$row['status'] = 'processing';
				$row['note']   = sprintf( 'Stopped following continuations after %d hops; last continuation job #%d.', self::MAX_CONTINUATION_FOLLOW, $continuation_id );
				break;
			}
			$next = $jobs_db->get_job( $continuation_id );
			if ( ! is_array( $next ) ) {
				$row           = $report;
				$row['status'] = 'failed';
				$row['error']  = array(
					'code'    => 'continuation_missing',
					'message' => sprintf( 'Continuation job #%d was not found.', $continuation_id ),
				);
				break;
			}
			$job = $next;
		}

		if ( ! empty( $chain ) ) {
			$row['continuation_chain'] = $chain;
		}
		return $row;
	}

	/** Build a row for a job whose step child has not (yet) persisted a report. */
	private static function reportWithoutChildReport( array $job, array $children, ?array $last_report ): array {
		$engine = (array) ( $job['engine_data'] ?? array() );
		$params = (array) ( $engine['task_params'] ?? array() );
		$row    = $last_report ?? VenueExpansionRunner::emptyReport(
			(string) ( $params['city'] ?? '' ),
			(int) ( $params['qualification_budget'] ?? 0 )
		);
		unset( $row['continuation_job_id'] );
		if ( self::isFailedStatus( (string) ( $job['status'] ?? '' ) ) ) {
			$row['status'] = 'failed';
			$row['error']  = self::failureCause( $job, $children );
			return $row;
		}
		$row['status'] = 'processing';
		if ( null !== $last_report ) {
			$row['pending_continuation_job_id'] = (int) ( $job['job_id'] ?? 0 );
		}
		return $row;
	}

	/** Whether a Data Machine status string is a failure. */
	private static function isFailedStatus( string $status ): bool {
		return 0 === strpos( $status, 'failed' );
	}

	/**
	 * Explain why a root job failed, including its step child's state.
	 *
	 * Never returns a bare "failed": the status reason, engine error detail,
	 * and child job id/status/error are all surfaced when present.
	 */
	public static function failureCause( array $job, array $children = array() ): array {
		$job_id  = (int) ( $job['job_id'] ?? 0 );
		$engine  = (array) ( $job['engine_data'] ?? array() );
		$status  = (string) ( $job['status'] ?? 'failed' );
		$reason  = self::statusReason( $job );
		$base    = false !== strpos( $status, ' - ' ) ? trim( explode( ' - ', $status, 2 )[0] ) : $status;
		$display = '' !== $reason ? $base . ' - ' . $reason : $base;
		$parts   = array( sprintf( 'job #%d %s', $job_id, $display ) );
		$cause   = array(
			'code'       => 'task_failed',
			'job_id'     => $job_id,
			'job_status' => $display,
		);

		$engine_error = self::engineError( $engine );
		if ( '' !== $engine_error && $engine_error !== $reason ) {
			$parts[]               = 'error: ' . $engine_error;
			$cause['engine_error'] = $engine_error;
		}
		if ( ! empty( $engine['error_diagnostics'] ) ) {
			$cause['error_diagnostics'] = $engine['error_diagnostics'];
		}

		$child = empty( $children ) ? null : (array) end( $children );
		if ( null !== $child ) {
			$child_id      = (int) ( $child['job_id'] ?? 0 );
			$child_status  = (string) ( $child['status'] ?? '' );
			$child_reason  = self::statusReason( $child );
			$child_display = '' !== $child_reason && false === strpos( $child_status, ' - ' ) ? $child_status . ' - ' . $child_reason : $child_status;
			$child_error   = self::engineError( (array) ( $child['engine_data'] ?? array() ) );

			$cause['child'] = array_filter(
				array(
					'job_id' => $child_id,
					'status' => $child_display,
					'error'  => $child_error,
				)
			);
			if ( in_array( $child_status, array( 'processing', 'pending' ), true ) ) {
				$cause['code'] = 'child_orphaned';
				$parts[]       = sprintf( 'child job #%d still %s under the failed parent (the city run was likely killed by a worker process deadline before it could finish)', $child_id, $child_status );
			} else {
				$parts[] = sprintf( 'child job #%d %s', $child_id, $child_display );
				if ( '' !== $child_error ) {
					$parts[] = 'child error: ' . $child_error;
				}
			}
		} elseif ( '' === $reason && '' === $engine_error ) {
			$parts[] = 'no failure reason or step child job was recorded';
		}

		$cause['message'] = implode( '; ', $parts );
		return array(
			'code'    => $cause['code'],
			'message' => $cause['message'],
		) + $cause;
	}

	/** Read a job status reason from the column, engine snapshot, or compound status. */
	private static function statusReason( array $job ): string {
		$reason = (string) ( $job['status_reason'] ?? '' );
		if ( '' === $reason ) {
			$reason = (string) ( $job['engine_data']['job_status_reason'] ?? '' );
		}
		$status = (string) ( $job['status'] ?? '' );
		if ( '' === $reason && false !== strpos( $status, ' - ' ) ) {
			$reason = trim( explode( ' - ', $status, 2 )[1] );
		}
		return $reason;
	}

	/** Extract the most specific error detail recorded in engine_data. */
	private static function engineError( array $engine ): string {
		foreach ( array( 'error_message', 'error', 'ai_error' ) as $key ) {
			if ( isset( $engine[ $key ] ) && is_scalar( $engine[ $key ] ) && '' !== (string) $engine[ $key ] ) {
				return (string) $engine[ $key ];
			}
		}
		$report_error = $engine['venue_expansion_report']['error']['message'] ?? '';
		return is_string( $report_error ) ? $report_error : '';
	}

	/** Aggregate stable per-city report envelopes without losing evidence. */
	public static function aggregateReports( array $reports, int $scheduled = 0 ): array {
		$aggregate  = array(
			'discovered'      => 0,
			'qualified'       => 0,
			'enriched'        => 0,
			'added'           => 0,
			'added_instagram' => 0,
			'rejected'        => 0,
			'skipped'         => 0,
		);
		$reasons    = array();
		$web_errors = array();
		$web_failed = 0;
		$statuses   = array(
			'completed'  => 0,
			'failed'     => 0,
			'processing' => 0,
		);
		foreach ( $reports as $index => $report ) {
			$reports[ $index ]['instagram_venues'] = self::instagramVenues( $report );

			$city_status = (string) ( $report['status'] ?? 'processing' );
			if ( ! isset( $statuses[ $city_status ] ) ) {
				$city_status = 'processing';
			}
			++$statuses[ $city_status ];
			foreach ( $aggregate as $key => $value ) {
				$aggregate[ $key ] += (int) ( $report['counts'][ $key ] ?? 0 );
			}
			foreach ( (array) ( $report['rejection_reasons'] ?? array() ) as $reason => $count ) {
				$reasons[ $reason ] = (int) ( $reasons[ $reason ] ?? 0 ) + (int) $count;
			}
			$city_codes = array();
			foreach ( (array) ( $report['web_search_errors'] ?? array() ) as $error ) {
				$code = (string) ( $error['code'] ?? '' );
				if ( '' === $code || isset( $city_codes[ $code ] ) ) {
					continue;
				}
				$city_codes[ $code ]   = true;
				$web_errors[ $code ] ??= array(
					'count'   => 0,
					'message' => (string) ( $error['message'] ?? '' ),
				);
				++$web_errors[ $code ]['count'];
			}
			if ( ! empty( $city_codes ) ) {
				++$web_failed;
			}
		}
		$status = $statuses['processing'] > 0 || count( $reports ) < $scheduled ? 'processing' : ( $statuses['failed'] > 0 ? 'completed_with_failures' : 'completed' );
		$result = array(
			'schema'            => VenueExpansionRunner::REPORT_SCHEMA,
			'status'            => $status,
			'cities_scheduled'  => $scheduled,
			'cities_reported'   => $statuses['completed'] + $statuses['failed'],
			'city_statuses'     => $statuses,
			'counts'            => $aggregate,
			'rejection_reasons' => $reasons,
			'web_search_errors' => $web_errors,
			'cities'            => array_values( $reports ),
		);
		if ( $web_failed > 0 ) {
			$first_error                  = reset( $web_errors );
			$result['web_search_summary'] = sprintf(
				/* translators: 1: Number of cities with web-search errors, 2: Total cities, 3: First error message. */
				__( 'Web search failed in %1$d/%2$d cities: %3$s', 'extrachill-events' ),
				$web_failed,
				$scheduled > 0 ? $scheduled : count( $reports ),
				$first_error['message'] ?? ''
			);
		}
		return $result;
	}

	/**
	 * List the venues one city run connected to Instagram.
	 *
	 * @param array $report Per-city report.
	 * @return array<int, array{name:string, instagram:string, flow_id:int}>
	 */
	private static function instagramVenues( array $report ): array {
		$connected = array();
		foreach ( (array) ( $report['venues'] ?? array() ) as $row ) {
			if ( is_array( $row ) && 'added_instagram' === ( $row['status'] ?? '' ) ) {
				$connected[] = array(
					'name'      => (string) ( $row['name'] ?? '' ),
					'instagram' => (string) ( $row['instagram'] ?? '' ),
					'flow_id'   => (int) ( $row['flow_id'] ?? 0 ),
				);
			}
		}
		return $connected;
	}

	private static function inputSchema(): array {
		self::loadDiscovery();
		return array(
			'type'       => 'object',
			'properties' => array(
				'city'                      => array( 'type' => 'string' ),
				'cities'                    => array(
					'type'  => 'array',
					'items' => array( 'type' => 'string' ),
				),
				'country'                   => array( 'type' => 'string' ),
				'query'                     => array(
					'type'        => 'string',
					'description' => 'Custom discovery query, e.g. "jazz clubs". Defaults to "music venues in {city}".',
				),
				'preset'                    => array(
					'type'        => 'string',
					'enum'        => VenueDiscoveryAbilities::presetNames(),
					'description' => 'Discovery preset. "small-room" adds small-room Places queries; "small-town" prioritizes Places-verified leads from Data Machine web search. Results merge by place ID.',
				),
				'max_cities'                => array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => 100,
				),
				'max_venues_per_city'       => array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => 20,
				),
				'discovery_budget'          => array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => 100,
				),
				'qualification_budget'      => array(
					'type'    => 'integer',
					'minimum' => 0,
					'maximum' => 2000,
				),
				'skip_existing'             => array(
					'type'        => 'boolean',
					'default'     => true,
					'description' => 'Exclude venues with an existing flow or a current verdict that needs no follow-up before applying the per-city cap.',
				),
				'radius'                    => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'interval'                  => array( 'type' => 'string' ),
				'request_delay_ms'          => array(
					'type'    => 'integer',
					'minimum' => 0,
					'maximum' => 10000,
				),
				'max_verdict_age_days'      => array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => 365,
				),
				'city_delay_seconds'        => array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => 3600,
				),
				'per_venue_timeout_seconds' => array(
					'type'        => 'integer',
					'minimum'     => VenueExpansionRunner::MIN_PER_VENUE_TIMEOUT_SECONDS,
					'maximum'     => VenueExpansionRunner::MAX_PER_VENUE_TIMEOUT_SECONDS,
					'default'     => VenueExpansionRunner::DEFAULT_PER_VENUE_TIMEOUT_SECONDS,
					'description' => 'Hard wall-clock cap for qualifying one venue; a venue that hits it is reported as a timeout and the city continues.',
				),
				'city_time_budget_seconds'  => array(
					'type'        => 'integer',
					'minimum'     => VenueExpansionRunner::MIN_TIME_BUDGET_SECONDS,
					'maximum'     => VenueExpansionRunner::MAX_TIME_BUDGET_SECONDS,
					'default'     => VenueExpansionRunner::DEFAULT_TIME_BUDGET_SECONDS,
					'description' => 'Wall-clock budget per city job run; remaining venues continue in a follow-up job. The per-venue cap is clamped to this budget.',
				),
				'agent_id'                  => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'agent_slug'                => array( 'type' => 'string' ),
				'apply'                     => array(
					'type'    => 'boolean',
					'default' => false,
				),
			),
		);
	}
}
