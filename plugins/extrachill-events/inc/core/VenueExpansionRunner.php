<?php
/**
 * Bounded per-city venue expansion orchestration.
 *
 * @package ExtraChillEvents\Core
 */

namespace ExtraChillEvents\Core;

use DataMachineEvents\Core\Venue_Taxonomy;
use DataMachineEvents\Core\VenueProfileMutations;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/VenueInstagramConnector.php';

/**
 * Reuse the existing city, discovery, qualification, and venue abilities.
 *
 * Wall-clock time limits, in order of scope:
 *
 * - per-venue cap (`per_venue_timeout_seconds`, default 60): a hard
 *   deadline handed to qualify-venue so one slow site cannot hang a run;
 * - per-run budget (`time_budget_seconds`, default 90): checked before
 *   each venue; when spent, the run stops with a resumable `partial`
 *   report and the system task queues a continuation job.
 *
 * The per-venue cap is clamped to the run budget (see
 * effectivePerVenueTimeout()), so a single venue can never outlast a whole
 * run. A venue that starts just inside the budget may still run its full
 * cap, so the worst-case run length is budget + cap (150s by default,
 * 2 x MAX_TIME_BUDGET_SECONDS at most). One slow venue can therefore push a
 * run past its budget and trigger a continuation, which is intended.
 *
 * Connecting a flyer-only venue to Instagram starts only while run budget
 * remains; otherwise the continuation resumes at that venue from its
 * persisted verdict.
 */
class VenueExpansionRunner {

	public const REPORT_SCHEMA = 'extrachill-venue-expansion/v1';

	/** Default per-venue qualification wall-clock cap, in seconds. */
	public const DEFAULT_PER_VENUE_TIMEOUT_SECONDS = 60;

	/** Lower bound for the per-venue qualification cap, in seconds. */
	public const MIN_PER_VENUE_TIMEOUT_SECONDS = 10;

	/** Upper bound for the per-venue qualification cap, in seconds. */
	public const MAX_PER_VENUE_TIMEOUT_SECONDS = 300;

	/** Default per-run wall-clock budget; well below Data Machine runner deadlines. */
	public const DEFAULT_TIME_BUDGET_SECONDS = 90;

	public const MIN_TIME_BUDGET_SECONDS = 10;

	public const MAX_TIME_BUDGET_SECONDS = 180;

	private const INSTAGRAM_MAX_ATTEMPTS        = 3;
	private const INSTAGRAM_RETRY_DELAY_SECONDS = 45 * 60;

	/** @var callable */
	private $ability_resolver;

	/** @var callable */
	private $latest_verdict;

	/** @var callable */
	private $flow_for_url;

	/** @var callable */
	private $known_venue_enricher;

	/** @var VenueInstagramConnector */
	private $instagram;

	/** @var callable */
	private $known_venue_name;

	/** @var callable Returns the current time in seconds. */
	private $clock;

	/** @var array<string,array>|null */
	private $flows_by_url = null;

	/** @var array<string,array> */
	private $new_flows_by_url = array();

	/**
	 * Inject narrow lookups so the orchestration remains independently testable.
	 *
	 * @param callable|null                $ability_resolver     Ability lookup by name.
	 * @param callable|null                $latest_verdict       Latest persisted verdict lookup by URL.
	 * @param callable|null                $flow_for_url         Existing flow lookup by URL.
	 * @param callable|null                $known_venue_enricher Fill-empty metadata writer for known venues.
	 * @param callable|null                $clock                Wall-clock source returning Unix time as a float.
	 * @param VenueInstagramConnector|null $instagram            Connector for flyer-only venues.
	 * @param callable|null                $known_venue_name     Lookup of the matched term's name.
	 */
	public function __construct( ?callable $ability_resolver = null, ?callable $latest_verdict = null, ?callable $flow_for_url = null, ?callable $known_venue_enricher = null, ?callable $clock = null, ?VenueInstagramConnector $instagram = null, ?callable $known_venue_name = null ) {
		$this->clock                = $clock ?? static function (): float {
			return microtime( true );
		};
		$this->ability_resolver     = $ability_resolver ?? static function ( string $name ) {
			return function_exists( 'wp_get_ability' ) ? wp_get_ability( $name ) : null;
		};
		$this->latest_verdict       = $latest_verdict ?? static function ( string $url ): ?array {
			return QualifyVerdictsTable::latest_for_url( $url );
		};
		$this->flow_for_url         = $flow_for_url ?? array( $this, 'findFlowForUrl' );
		$this->known_venue_enricher = $known_venue_enricher ?? array( $this, 'enrichKnownVenue' );
		$this->instagram            = $instagram ?? new VenueInstagramConnector( $this->ability_resolver );
		$this->known_venue_name     = $known_venue_name ?? static function ( int $term_id ): string {
			$term = get_term( $term_id, 'venue' );
			return $term instanceof \WP_Term ? $term->name : '';
		};
	}

	/**
	 * Expand one city. A retry safely resumes from persisted verdicts and flows.
	 *
	 * Each run is bounded by `time_budget_seconds`. When the budget runs out
	 * with venues remaining, the report status is `partial` and `resume`
	 * carries the discovered candidates, processed rows, counts, and rate
	 * usage so a continuation run (`params['resume']`) can finish the city
	 * without repeating `add-city` or discovery.
	 */
	public function runCity( array $params ): array {
		$city                 = sanitize_text_field( (string) ( $params['city'] ?? '' ) );
		$max_venues           = max( 1, min( 20, (int) ( $params['max_venues'] ?? 10 ) ) );
		$qualification_budget = max( 0, min( $max_venues, (int) ( $params['qualification_budget'] ?? $max_venues ) ) );
		$max_verdict_age_days = (int) ( $params['max_verdict_age_days'] ?? 30 );
		$country              = strtoupper( sanitize_text_field( (string) ( $params['country'] ?? '' ) ) );
		$request_delay_ms     = max( 0, min( 10000, (int) ( $params['request_delay_ms'] ?? 0 ) ) );
		$time_budget          = self::normalizeTimeBudget( $params['time_budget_seconds'] ?? null );
		$started_at           = (float) ( $this->clock )();
		$resume               = is_array( $params['resume'] ?? null ) ? $params['resume'] : null;
		$per_venue_timeout    = self::effectivePerVenueTimeout( self::normalizePerVenueTimeout( $params['per_venue_timeout_seconds'] ?? null ), $time_budget );

		$report = self::emptyReport( $city, $qualification_budget );
		if ( (int) ( $params['continuation_attempt'] ?? 0 ) > 0 ) {
			$report['continuation_attempt'] = (int) $params['continuation_attempt'];
		}
		if ( '' === $city ) {
			return $this->fail( $report, 'missing_city', 'City is required.' );
		}

		$qualify = $this->ability( 'extrachill/qualify-venue' );
		$add     = $this->ability( 'extrachill/add-venue' );

		if ( null !== $resume ) {
			if ( ! $qualify || ! $add ) {
				return $this->fail( $report, 'missing_ability', 'A venue expansion primitive is unavailable.' );
			}
			$venues      = array_values( array_filter( array_slice( (array) ( $resume['candidates'] ?? array() ), 0, $max_venues ), 'is_array' ) );
			$start_index = max( 0, min( count( $venues ), (int) ( $resume['next_index'] ?? 0 ) ) );
			$report      = self::applyResumeState( $report, $resume, count( $venues ) );
			if ( $report['pipeline']['id'] <= 0 ) {
				return $this->fail( $report, 'missing_pipeline', 'Continuation state did not carry a pipeline ID.' );
			}
		} else {
			$add_city = $this->ability( 'extrachill/add-city' );
			$discover = $this->ability( 'extrachill/discover-venues' );
			if ( ! $add_city || ! $discover || ! $qualify || ! $add ) {
				return $this->fail( $report, 'missing_ability', 'A venue expansion primitive is unavailable.' );
			}

			$has_country_suffix = '' !== $country && 1 === preg_match( '/(?:^|,\s*)' . preg_quote( $country, '/' ) . '$/i', $city );
			$city_input         = '' !== $country && ! $has_country_suffix ? $city . ', ' . $country : $city;
			$city_result        = $add_city->execute(
				array(
					'city'     => $city_input,
					'radius'   => (string) ( $params['radius'] ?? '50' ),
					'interval' => (string) ( $params['interval'] ?? 'daily' ),
				)
			);
			if ( is_wp_error( $city_result ) ) {
				if ( 'city_exists' !== $city_result->get_error_code() ) {
					return $this->fail( $report, (string) $city_result->get_error_code(), $city_result->get_error_message() );
				}
				$error_data                   = (array) $city_result->get_error_data();
				$report['pipeline']['status'] = 'existing';
				$report['pipeline']['id']     = (int) ( $error_data['pipeline_id'] ?? 0 );
			} else {
				$report['pipeline']['status'] = 'created';
				$report['pipeline']['id']     = (int) ( $city_result['pipeline_id'] ?? 0 );
			}

			if ( $report['pipeline']['id'] <= 0 ) {
				return $this->fail( $report, 'missing_pipeline', 'City primitive did not return a pipeline ID.' );
			}

			$custom_query    = sanitize_text_field( (string) ( $params['query'] ?? '' ) );
			$preset          = sanitize_text_field( (string) ( $params['preset'] ?? '' ) );
			$discovery_input = array(
				'city'          => $city,
				'query'         => '' !== $custom_query ? $custom_query : 'music venues in ' . $city_input,
				'include_known' => true,
			);
			if ( '' !== $preset ) {
				$discovery_input['preset'] = $preset;
			}
			if ( 'small-town' === $preset ) {
				$discovery_input['radius'] = max( 1, (int) ( $params['radius'] ?? 50 ) );
			}
			if ( '' !== $custom_query || '' !== $preset ) {
				$discovery_input['location'] = $city_input;
			}
			if ( ! empty( $params['max_discovery_requests'] ) ) {
				$discovery_input['max_requests'] = (int) $params['max_discovery_requests'];
			}
			$discovery = $discover->execute( $discovery_input );
			if ( is_wp_error( $discovery ) ) {
				return $this->fail( $report, (string) $discovery->get_error_code(), $discovery->get_error_message() );
			}

			// Keep scanning in discovery order until the cap is filled with eligible candidates.
			$venues = array();
			foreach ( (array) ( $discovery['venues'] ?? array() ) as $candidate ) {
				if ( ! is_array( $candidate ) ) {
					continue;
				}
				if ( ( $params['skip_existing'] ?? true ) && $this->isCurrentCandidate( $candidate, $max_verdict_age_days ) ) {
					++$report['counts']['skipped'];
					continue;
				}
				$venues[] = $candidate;
				if ( count( $venues ) >= $max_venues ) {
					break;
				}
			}

			$start_index                           = 0;
			$report['counts']['discovered']        = count( $venues );
			$report['rate']['discovery_used']      = 1;
			$report['rate']['discovery_requests']  = (int) ( $discovery['requests'] ?? 0 );
			$report['discovery_queries']           = array_values( (array) ( $discovery['queries'] ?? array() ) );
			$report['rate']['web_search_requests'] = (int) ( $discovery['web_search_requests'] ?? 0 );
			$report['web_search_errors']           = $discovery['web_search_errors'] ?? array();
			if ( 'small-town' === $preset && ! empty( $discovery['web_search_unavailable'] ) ) {
				$report['warnings'][] = 'web_search_unavailable';
			}
		}

		$instagram_pending           = (array) ( $resume['instagram_pending'] ?? array() );
		$report['instagram_waiting'] = array_values( array_map( array( self::class, 'waitingInstagramRow' ), $instagram_pending ) );
		$venue_count                 = count( $venues );
		for ( $index = $start_index; $index < $venue_count; $index++ ) {
			// Bound wall-clock time so a long city never outlives its runner.
			// Always make progress on at least one venue per run.
			if ( $index > $start_index && ( (float) ( $this->clock )() - $started_at ) >= $time_budget ) {
				return $this->partial( $report, $venues, $index, $time_budget, $per_venue_timeout, $instagram_pending );
			}
			$venue = (array) $venues[ $index ];

			$name                    = sanitize_text_field( (string) ( $venue['name'] ?? '' ) );
			$website                 = esc_url_raw( (string) ( $venue['website'] ?? '' ) );
			$term_id                 = (int) ( $venue['known_term_id'] ?? 0 );
			$is_known                = $term_id > 0 || ! empty( $venue['is_known'] );
			$row                     = array(
				'name'            => $name,
				'url'             => $website,
				'status'          => '',
				'verdict'         => '',
				'flow_id'         => 0,
				'events_url'      => '',
				'known_term_id'   => $term_id,
				'enriched_fields' => array(),
				'room_size'       => self::roomSize( $venue ),
			);
			$qualification_performed = false;

			$location      = array(
				'city'  => ! empty( $venue['city'] ) ? $venue['city'] : $city,
				'state' => $venue['state'] ?? '',
			);
			$identity_name = $name;
			if ( $is_known ) {
				if ( $term_id <= 0 ) {
					return $this->fail( $report, 'known_venue_missing_term', 'Discovery did not identify the matched venue term.' );
				}
				$identity_name = (string) ( $this->known_venue_name )( $term_id );
				if ( ! VenueNameIdentity::namesAgree( $name, $identity_name, $location ) ) {
					$row['rejection_reason'] = 'known_venue_name_conflict';
					$this->reject( $report, $row, $row['rejection_reason'] );
					continue;
				}
			}

			$existing_flow = '' !== $website ? $this->findExistingFlow( $website ) : null;
			$prior         = '' !== $website && ! is_array( $existing_flow ) ? ( $this->latest_verdict )( $website ) : null;
			$qualification = null;
			if ( is_array( $prior ) && $this->isReusableVerdict( $prior, $max_verdict_age_days ) ) {
				$qualification         = $prior;
				$row['status']         = $is_known ? 'known_skipped_current' : 'resumed_verdict';
				$row['current_reason'] = 'fresh_verdict';
			} elseif ( '' !== $website && ! is_array( $existing_flow ) && $report['rate']['qualification_used'] < $qualification_budget ) {
				++$report['rate']['qualification_used'];
				$qualification_performed = true;
				if ( $report['rate']['qualification_used'] > 1 && $request_delay_ms > 0 ) {
					usleep( $request_delay_ms * 1000 );
				}
				// Cooperative per-venue cap: one slow venue must not consume the
				// whole city job. Qualification enforces it internally.
				$qualification = $qualify->execute(
					array(
						'url'             => $website,
						'name'            => $name,
						'persist_verdict' => true,
						'deadline'        => (float) ( $this->clock )() + $per_venue_timeout,
						'timeout_seconds' => $per_venue_timeout,
					)
				);
				if ( is_wp_error( $qualification ) ) {
					return $this->fail( $report, (string) $qualification->get_error_code(), $qualification->get_error_message() );
				}
			}

			$instagram = null;
			if ( QualifyVerdict::QUALIFIED_FOR_FLYER === ( $qualification['verdict'] ?? '' ) && empty( $qualification['timed_out'] ) ) {
				// Qualification was this run's progress; resume here from its verdict.
				if ( $qualification_performed && ( (float) ( $this->clock )() - $started_at ) >= $time_budget ) {
					return $this->partial( $report, $venues, $index, $time_budget, $per_venue_timeout, $instagram_pending );
				}
				$instagram = $this->instagram->discoverHandle( $venue, $term_id, $identity_name, $location + array( 'website' => $website ) );
			}

			// Check the account before writing even fill-empty metadata.
			if ( $is_known && VenueInstagramConnector::REASON_PARENT_ACCOUNT !== ( $instagram['reason'] ?? '' ) ) {
				$metadata = $this->knownVenueMetadata( $venue );
				if ( ! empty( $metadata ) ) {
					$enrichment = ( $this->known_venue_enricher )( $term_id, $metadata );
					if ( is_wp_error( $enrichment ) ) {
						if ( 'known_venue_geography_conflict' === $enrichment->get_error_code() ) {
							$this->reject( $report, $row, 'known_venue_geography_conflict' );
							continue;
						}
						return $this->fail( $report, (string) $enrichment->get_error_code(), $enrichment->get_error_message() );
					}
					$row['enriched_fields'] = array_values( (array) ( $enrichment['updated_fields'] ?? array() ) );
					if ( ! empty( $row['enriched_fields'] ) ) {
						++$report['counts']['enriched'];
					}
				}
			}

			if ( '' === $website ) {
				$this->reject( $report, $row, 'no_website', $is_known && ! empty( $row['enriched_fields'] ) ? 'known_enriched' : 'rejected' );
				continue;
			}
			if ( is_array( $existing_flow ) ) {
				$row['status']         = $is_known ? 'known_skipped_current' : 'skipped_existing_flow';
				$row['current_reason'] = 'existing_flow';
				$row['flow_id']        = (int) ( $existing_flow['flow_id'] ?? 0 );
				$report['venues'][]    = $row;
				++$report['counts']['skipped'];
				continue;
			}
			if ( null === $qualification ) {
				$this->reject( $report, $row, 'rate_budget_exhausted', $is_known && ! empty( $row['enriched_fields'] ) ? 'known_enriched' : 'rejected' );
				continue;
			}
			if ( QualifyVerdict::TIMEOUT === (string) ( $qualification['verdict'] ?? '' ) || ! empty( $qualification['timed_out'] ) ) {
				$row['verdict'] = QualifyVerdict::TIMEOUT;
				$this->reject( $report, $row, QualifyVerdict::TIMEOUT, QualifyVerdict::TIMEOUT );
				continue;
			}

			$verdict           = (string) ( $qualification['verdict'] ?? '' );
			$row['verdict']    = $verdict;
			$row['events_url'] = esc_url_raw( (string) ( $qualification['events_url'] ?? $website ) );
			$venue_data        = array(
				'website' => $website,
				'address' => sanitize_text_field( (string) ( $venue['address'] ?? '' ) ),
				'city'    => sanitize_text_field( (string) ( ! empty( $venue['city'] ) ? $venue['city'] : $city ) ),
				'state'   => sanitize_text_field( (string) ( $venue['state'] ?? '' ) ),
				'zip'     => sanitize_text_field( (string) ( $venue['zip'] ?? '' ) ),
				'country' => sanitize_text_field( (string) ( $venue['country'] ?? '' ) ),
			);
			if ( null !== $instagram ) {
				$connection = compact( 'row', 'instagram', 'venue_data', 'is_known', 'qualification_performed' );
				$deferred   = $this->connectInstagram( $report, $connection );
				if ( null !== $deferred ) {
					$instagram_pending[]           = $deferred;
					$report['instagram_waiting'][] = self::waitingInstagramRow( $deferred );
				}
				continue;
			}
			if ( QualifyVerdict::QUALIFIED_STRUCTURED !== $verdict ) {
				$status = $is_known ? ( $qualification_performed ? 'known_qualified' : 'known_skipped_current' ) : 'rejected';
				$this->reject( $report, $row, '' !== $verdict ? $verdict : 'missing_verdict', $status );
				continue;
			}
			$events_flow = $this->findExistingFlow( $row['events_url'] );
			if ( is_array( $events_flow ) ) {
				$row['status']         = $is_known ? ( $qualification_performed ? 'known_qualified' : 'known_skipped_current' ) : 'skipped_existing_flow';
				$row['current_reason'] = 'existing_flow';
				$row['flow_id']        = (int) ( $events_flow['flow_id'] ?? 0 );
				$report['venues'][]    = $row;
				++$report['counts']['qualified'];
				++$report['counts']['skipped'];
				continue;
			}

			++$report['counts']['qualified'];
			$add_input = array_merge(
				$venue_data,
				array(
					'pipeline_id' => $report['pipeline']['id'],
					'name'        => $name,
					'url'         => $row['events_url'],
					'interval'    => (string) ( $params['interval'] ?? 'daily' ),
				)
			);
			if ( $is_known ) {
				$add_input['venue_term_id'] = $term_id;
			}
			$add_result = $add->execute( $add_input );
			if ( is_wp_error( $add_result ) ) {
				if ( 'venue_exists' !== $add_result->get_error_code() ) {
					return $this->fail( $report, (string) $add_result->get_error_code(), $add_result->get_error_message() );
				}
				$error_data     = (array) $add_result->get_error_data();
				$row['status']  = 'skipped_existing_flow';
				$row['flow_id'] = (int) ( $error_data['flow_id'] ?? 0 );
				++$report['counts']['skipped'];
			} else {
				$row['status']  = 'added';
				$row['flow_id'] = (int) ( $add_result['flow_id'] ?? 0 );
				$this->rememberFlow( $website, $row );
				$this->rememberFlow( $row['events_url'], $row );
				++$report['counts']['added'];
			}
			if ( $is_known ) {
				$row['status'] = $qualification_performed ? 'known_qualified' : 'known_skipped_current';
			}
			$report['venues'][] = $row;
		}

		$made_progress = $start_index < $venue_count;
		foreach ( $instagram_pending as $key => $connection ) {
			$now = (float) ( $this->clock )();
			if ( $now < $connection['retry_at'] ) {
				continue;
			}
			if ( $made_progress && $now - $started_at >= $time_budget ) {
				return $this->partial( $report, $venues, $venue_count, $time_budget, $per_venue_timeout, $instagram_pending );
			}
			$made_progress = true;
			$deferred      = $this->connectInstagram( $report, $connection );
			if ( null === $deferred ) {
				unset( $instagram_pending[ $key ] );
			} else {
				$instagram_pending[ $key ] = $deferred;
			}
		}
		if ( $instagram_pending ) {
			// Group cooling venues into one job instead of scheduling a job per handle.
			$retry_at = max( array_column( $instagram_pending, 'retry_at' ) );
			return $this->partial( $report, $venues, $venue_count, $time_budget, $per_venue_timeout, $instagram_pending, $retry_at );
		}

		$report['instagram_waiting'] = array();
		$report['status']            = 'completed';
		return $report;
	}

	/**
	 * Bound the per-venue qualification cap the same way the plan does.
	 *
	 * @param mixed $value Requested seconds; null or empty uses the default.
	 * @return int Seconds within [MIN, MAX].
	 */
	public static function normalizePerVenueTimeout( $value ): int {
		$seconds = null === $value || '' === $value ? self::DEFAULT_PER_VENUE_TIMEOUT_SECONDS : (int) $value;
		return max( self::MIN_PER_VENUE_TIMEOUT_SECONDS, min( self::MAX_PER_VENUE_TIMEOUT_SECONDS, $seconds ) );
	}

	/**
	 * Fit the per-venue cap inside the per-run budget.
	 *
	 * @param int $per_venue_timeout Normalized per-venue cap, in seconds.
	 * @param int $time_budget       Normalized per-run budget, in seconds.
	 * @return int Seconds, never more than the run budget.
	 */
	public static function effectivePerVenueTimeout( int $per_venue_timeout, int $time_budget ): int {
		return max( 1, min( $per_venue_timeout, $time_budget ) );
	}

	/** Clamp the per-run wall-clock budget, in seconds. */
	public static function normalizeTimeBudget( $value ): int {
		if ( null === $value || '' === $value ) {
			return self::DEFAULT_TIME_BUDGET_SECONDS;
		}
		return max( self::MIN_TIME_BUDGET_SECONDS, min( self::MAX_TIME_BUDGET_SECONDS, (int) $value ) );
	}

	/** Stop with a resumable partial report carrying the full continuation state. */
	private function partial( array $report, array $venues, int $next_index, int $time_budget, int $per_venue_timeout, array $instagram_pending, int $retry_at = 0 ): array {
		$report['status']            = 'partial';
		$report['time_budget']       = array(
			'seconds'                   => $time_budget,
			'per_venue_timeout_seconds' => $per_venue_timeout,
			'exhausted'                 => 0 === $retry_at,
		);
		$report['remaining_venues']  = count( $venues ) - $next_index + count( $instagram_pending );
		$report['instagram_waiting'] = array_values( array_map( array( self::class, 'waitingInstagramRow' ), $instagram_pending ) );
		if ( $retry_at > 0 ) {
			$report['continuation_scheduled_at'] = $retry_at;
		}
		$report['resume']                      = array(
			'pipeline'          => $report['pipeline'],
			'candidates'        => array_values( $venues ),
			'next_index'        => $next_index,
			'counts'            => $report['counts'],
			'rejection_reasons' => $report['rejection_reasons'],
			'rate'              => $report['rate'],
			'venues'            => $report['venues'],
			'discovery_queries' => array_values( (array) ( $report['discovery_queries'] ?? array() ) ),
			'web_search_errors' => $report['web_search_errors'],
			'warnings'          => $report['warnings'],
		);
		$report['resume']['instagram_pending'] = array_values( $instagram_pending );
		return $report;
	}

	/** Seed a continuation report from carried state so counts merge across runs. */
	private static function applyResumeState( array $report, array $resume, int $candidate_count ): array {
		$pipeline                     = (array) ( $resume['pipeline'] ?? array() );
		$report['pipeline']['id']     = (int) ( $pipeline['id'] ?? 0 );
		$report['pipeline']['status'] = sanitize_text_field( (string) ( $pipeline['status'] ?? 'existing' ) );
		foreach ( array_keys( $report['counts'] ) as $key ) {
			$report['counts'][ $key ] = max( 0, (int) ( $resume['counts'][ $key ] ?? 0 ) );
		}
		if ( $report['counts']['discovered'] <= 0 ) {
			$report['counts']['discovered'] = $candidate_count;
		}
		foreach ( (array) ( $resume['rejection_reasons'] ?? array() ) as $reason => $count ) {
			$report['rejection_reasons'][ sanitize_text_field( (string) $reason ) ] = max( 0, (int) $count );
		}
		$report['rate']['discovery_used']      = max( 0, (int) ( $resume['rate']['discovery_used'] ?? 1 ) );
		$report['rate']['qualification_used']  = max( 0, (int) ( $resume['rate']['qualification_used'] ?? 0 ) );
		$report['rate']['discovery_requests']  = max( 0, (int) ( $resume['rate']['discovery_requests'] ?? 0 ) );
		$report['rate']['web_search_requests'] = max( 0, (int) ( $resume['rate']['web_search_requests'] ?? 0 ) );
		$report['venues']                      = array_values( array_filter( (array) ( $resume['venues'] ?? array() ), 'is_array' ) );
		$report['web_search_errors']           = $resume['web_search_errors'] ?? array();
		$report['warnings']                    = $resume['warnings'] ?? array();
		if ( ! empty( $resume['discovery_queries'] ) ) {
			$report['discovery_queries'] = array_map( 'sanitize_text_field', array_values( array_filter( (array) $resume['discovery_queries'], 'is_string' ) ) );
		}
		return $report;
	}

	/** Build the stable report envelope. */
	public static function emptyReport( string $city, int $qualification_budget ): array {
		return array(
			'schema'            => self::REPORT_SCHEMA,
			'city'              => $city,
			'status'            => 'processing',
			'pipeline'          => array(
				'id'     => 0,
				'status' => 'unknown',
			),
			'counts'            => array(
				'discovered'      => 0,
				'qualified'       => 0,
				'enriched'        => 0,
				'added'           => 0,
				'added_instagram' => 0,
				'rejected'        => 0,
				'skipped'         => 0,
			),
			'rejection_reasons' => array(),
			'rate'              => array(
				'discovery_used'       => 0,
				'discovery_requests'   => 0,
				'web_search_requests'  => 0,
				'qualification_budget' => $qualification_budget,
				'qualification_used'   => 0,
			),
			'web_search_errors' => array(),
			'instagram_waiting' => array(),
			'warnings'          => array(),
			'venues'            => array(),
		);
	}

	/**
	 * Informational room-size signal from discovery; never filters, skips, or affects verdicts.
	 *
	 * @param array $venue Discovery venue.
	 * @return string "small", "large", or "unknown".
	 */
	private static function roomSize( array $venue ): string {
		$size = (string) ( $venue['room_size'] ?? '' );
		return in_array( $size, array( 'small', 'large' ), true ) ? $size : 'unknown';
	}

	/** Resolve an existing ability. */
	private function ability( string $name ) {
		return ( $this->ability_resolver )( $name );
	}

	/** Add a truthful rejection to the report. */
	private function reject( array &$report, array $row, string $reason, string $status = 'rejected' ): void {
		$row['status'] = $status;
		if ( '' === $row['verdict'] ) {
			$row['verdict'] = $reason;
		}
		$report['venues'][] = $row;
		++$report['counts']['rejected'];
		$report['rejection_reasons'][ $reason ] = 1 + (int) ( $report['rejection_reasons'][ $reason ] ?? 0 );
	}

	/** Connect a flyer-only venue, returning continuation state only when rate limited. */
	private function connectInstagram( array &$report, array $connection ): ?array {
		$row      = $connection['row'];
		$attempts = (int) ( $connection['attempts'] ?? 0 ) + 1;
		$result   = $this->instagram->connect(
			$connection['instagram'],
			$row['name'],
			(int) ( $connection['term_id'] ?? $row['known_term_id'] ),
			$connection['venue_data'],
			function ( string $url ): ?array {
				return $this->findExistingFlow( $url );
			},
			(int) $report['pipeline']['id']
		);

		$row['instagram'] = $result['handle'];
		if ( '' !== $result['detail'] ) {
			$row['instagram_detail'] = $result['detail'];
		}
		if ( $attempts > 1 || VenueInstagramConnector::DEFERRED === $result['status'] ) {
			$row['instagram_attempts'] = $attempts;
		}
		if ( VenueInstagramConnector::DEFERRED === $result['status'] && $attempts < self::INSTAGRAM_MAX_ATTEMPTS ) {
			$connection['term_id']  = $result['term_id'];
			$connection['attempts'] = $attempts;
			$connection['handle']   = $result['handle'];
			$connection['detail']   = $result['detail'];
			$connection['retry_at'] = (int) ceil( ( $this->clock )() ) + self::INSTAGRAM_RETRY_DELAY_SECONDS * $attempts;
			return $connection;
		}
		if ( in_array( $result['status'], array( VenueInstagramConnector::REJECTED, VenueInstagramConnector::DEFERRED ), true ) ) {
			$row['rejection_reason'] = $result['reason'];
			$status                  = $connection['is_known'] && VenueInstagramConnector::REASON_PARENT_ACCOUNT !== $result['reason']
				? ( $connection['qualification_performed'] ? 'known_qualified' : 'known_skipped_current' )
				: 'rejected';
			$this->reject( $report, $row, $result['reason'], $status );
			return null;
		}

		$row['flow_id'] = $result['flow_id'];
		if ( VenueInstagramConnector::COVERED === $result['status'] ) {
			$row['status']         = $connection['is_known'] ? 'known_skipped_current' : 'skipped_existing_flow';
			$row['current_reason'] = $result['reason'];
			++$report['counts']['skipped'];
		} else {
			$row['status']        = 'added_instagram';
			$row['venue_term_id'] = $result['term_id'];
			unset( $row['current_reason'] );
			$this->rememberFlow( VenueInstagramConnector::profileUrl( $result['handle'] ), $row );
			++$report['counts']['added_instagram'];
		}
		$report['venues'][] = $row;
		return null;
	}

	/** Public report fields for a venue whose next attempt is still queued. */
	private static function waitingInstagramRow( array $connection ): array {
		return array(
			'name'               => $connection['row']['name'],
			'url'                => $connection['row']['url'],
			'instagram'          => $connection['handle'],
			'reason'             => VenueInstagramConnector::REASON_RATE_LIMITED,
			'instagram_detail'   => $connection['detail'],
			'instagram_attempts' => $connection['attempts'],
			'retry_at'           => $connection['retry_at'],
		);
	}

	/** Enrich only compatible terms, using the canonical fill-empty writer. */
	private function enrichKnownVenue( int $term_id, array $metadata ): array|\WP_Error {
		if ( ! class_exists( VenueProfileMutations::class ) || ! class_exists( Venue_Taxonomy::class ) ) {
			return new \WP_Error( 'missing_venue_mutation_contract', 'Canonical venue metadata mutation is unavailable.' );
		}

		$stored    = array();
		$conflicts = array();
		foreach ( array( 'city', 'state', 'country', 'address' ) as $field ) {
			$stored[ $field ] = trim( (string) get_term_meta( $term_id, '_venue_' . $field, true ) );
		}
		foreach ( array( 'city', 'country' ) as $field ) {
			if ( '' !== $stored[ $field ] && ! empty( $metadata[ $field ] )
				&& Venue_Taxonomy::normalize_geographic_value( $stored[ $field ], $field ) !== Venue_Taxonomy::normalize_geographic_value( $metadata[ $field ], $field ) ) {
				$conflicts[] = $field;
			}
		}
		if ( Venue_Taxonomy::states_conflict( $stored['state'], $metadata['state'] ?? '', $stored['country'], $metadata['country'] ?? '' ) ) {
			$conflicts[] = 'state';
		}
		$address = $metadata['address'] ?? '';
		if ( Venue_Taxonomy::address_has_street_component( $address ) && Venue_Taxonomy::address_has_street_component( $stored['address'] ) ) {
			$incoming_street = Venue_Taxonomy::street_identity_key( $address );
			$stored_street   = Venue_Taxonomy::street_identity_key( $stored['address'] );
			// A full address can include locality and postal code after the street.
			if ( ! str_contains( " {$incoming_street} ", " {$stored_street} " ) && ! str_contains( " {$stored_street} ", " {$incoming_street} " ) ) {
				$conflicts[] = 'address';
			}
		}
		if ( $conflicts ) {
			do_action(
				'datamachine_log',
				'warning',
				'Known venue enrichment refused because Places geography conflicts with the existing term.',
				array(
					'term_id'            => $term_id,
					'conflicting_fields' => $conflicts,
				)
			);
			return new \WP_Error( 'known_venue_geography_conflict', 'Places geography conflicts with the known venue term.' );
		}

		return VenueProfileMutations::updateSystem( $term_id, $metadata, VenueProfileMutations::STRATEGY_FILL_EMPTY );
	}

	/** Build bounded canonical metadata supplied by Places for fill-empty enrichment. */
	private function knownVenueMetadata( array $venue ): array {
		$metadata = array(
			'website' => esc_url_raw( (string) ( $venue['website'] ?? '' ) ),
			'address' => sanitize_text_field( (string) ( $venue['address'] ?? '' ) ),
			'city'    => sanitize_text_field( (string) ( $venue['city'] ?? '' ) ),
			'state'   => sanitize_text_field( (string) ( $venue['state'] ?? '' ) ),
			'zip'     => sanitize_text_field( (string) ( $venue['zip'] ?? '' ) ),
			'country' => sanitize_text_field( (string) ( $venue['country'] ?? '' ) ),
		);
		if ( is_numeric( $venue['latitude'] ?? null ) && is_numeric( $venue['longitude'] ?? null ) ) {
			$metadata['coordinates'] = (string) (float) $venue['latitude'] . ',' . (string) (float) $venue['longitude'];
		}
		return array_filter( $metadata, static fn( string $value ): bool => '' !== $value );
	}

	/** Mark a task-level failure so Data Machine can retry the city safely. */
	private function fail( array $report, string $code, string $message ): array {
		$report['status']            = 'failed';
		$report['retryable_failure'] = true;
		$report['error']             = array(
			'code'    => $code,
			'message' => $message,
		);
		return $report;
	}

	/** Resolve persisted and same-run flows through one URL identity path. */
	private function findExistingFlow( string $url ): ?array {
		$canonical = QualifyVerdict::canonicalize_url( $url );
		if ( isset( $this->new_flows_by_url[ $canonical ] ) ) {
			return $this->new_flows_by_url[ $canonical ];
		}
		return ( $this->flow_for_url )( $url );
	}

	/**
	 * Return an existing scraper flow, optionally matching an artist's own host.
	 *
	 * Shared publishing and ticketing hosts must retain exact URL identity.
	 *
	 * @param string $url         Source URL.
	 * @param bool   $artist_host Whether to allow dedicated artist host matching.
	 * @return array|null Existing flow identity, if found.
	 */
	public function lookupExistingFlow( string $url, bool $artist_host = false ): ?array {
		$flow = $this->findExistingFlow( $url );
		if ( $flow || ! $artist_host ) {
			return $flow;
		}

		$host = $this->artist_host( $url );
		if ( '' === $host ) {
			return null;
		}
		foreach ( array_merge( $this->flows_by_url ?? array(), $this->new_flows_by_url ) as $source_url => $candidate ) {
			if ( $host === $this->artist_host( $source_url ) ) {
				return $candidate;
			}
		}
		return null;
	}

	/**
	 * Normalize dedicated artist hosts; never merge sources on shared platforms.
	 *
	 * @param string $url Source URL.
	 * @return string Dedicated host, or an empty string for shared hosts.
	 */
	private function artist_host( string $url ): string {
		$host         = preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) );
		$shared_hosts = array(
			'bandcamp.com',
			'linktr.ee',
			'axs.com',
			'bandsintown.com',
			'dice.fm',
			'eventbrite.com',
			'ticketmaster.com',
			'ticketweb.com',
			'etix.com',
			'seetickets.com',
			'tixr.com',
			'spotify.com',
			'facebook.com',
			'instagram.com',
			'jambase.com',
			'songkick.com',
			'allevents.in',
		);
		foreach ( $shared_hosts as $domain ) {
			if ( $host === $domain || str_ends_with( $host, '.' . $domain ) ) {
				return '';
			}
		}
		return $host;
	}

	/** Remember a newly created flow before the next candidate is processed. */
	private function rememberFlow( string $url, array $row ): void {
		$canonical = QualifyVerdict::canonicalize_url( $url );
		if ( '' !== $canonical ) {
			$this->new_flows_by_url[ $canonical ] = array(
				'flow_id'   => (int) ( $row['flow_id'] ?? 0 ),
				'flow_name' => (string) ( $row['name'] ?? '' ),
			);
		}
	}

	/** Correlate a candidate URL with existing scraper and Instagram account flows. */
	private function findFlowForUrl( string $url ): ?array {
		$canonical = QualifyVerdict::canonicalize_url( $url );
		if ( null === $this->flows_by_url ) {
			global $wpdb;
			$table = $wpdb->prefix . 'datamachine_flows';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted table name; candidate filtering is finalized by canonical URL comparison.
			$rows               = $wpdb->get_results( "SELECT flow_id, flow_name, flow_config FROM {$table} WHERE flow_config LIKE '%universal_web_scraper%' OR flow_config LIKE '%instagram_account%'", ARRAY_A );
			$this->flows_by_url = array();
			foreach ( (array) $rows as $row ) {
				$config = json_decode( (string) ( $row['flow_config'] ?? '' ), true );
				foreach ( (array) $config as $step ) {
					$source   = (string) ( $step['handler_config']['source_url'] ?? $step['handler_configs']['universal_web_scraper']['source_url'] ?? '' );
					$username = (string) ( $step['handler_configs']['instagram_account']['username'] ?? '' );
					if ( '' === $source && '' !== $username ) {
						$source = VenueInstagramConnector::profileUrl( strtolower( $username ) );
					}
					$source_key = QualifyVerdict::canonicalize_url( $source );
					if ( '' !== $source_key ) {
						$this->flows_by_url[ $source_key ] = array(
							'flow_id'   => (int) $row['flow_id'],
							'flow_name' => (string) $row['flow_name'],
						);
					}
				}
			}
		}
		return $this->flows_by_url[ $canonical ] ?? null;
	}

	/** Whether a candidate has a flow or a current verdict with no remaining work. */
	private function isCurrentCandidate( array $venue, int $max_age_days ): bool {
		$website = esc_url_raw( (string) ( $venue['website'] ?? '' ) );
		if ( '' === $website ) {
			return false;
		}
		if ( is_array( $this->findExistingFlow( $website ) ) ) {
			return true;
		}

		$prior = ( $this->latest_verdict )( $website );
		if ( ! is_array( $prior ) || ! $this->isReusableVerdict( $prior, $max_age_days ) ) {
			return false;
		}

		// A structured verdict without a flow is a checkpoint, not finished work.
		return QualifyVerdict::QUALIFIED_STRUCTURED !== ( $prior['verdict'] ?? '' )
			|| is_array( $this->findExistingFlow( esc_url_raw( (string) ( $prior['events_url'] ?? $website ) ) ) );
	}

	/** Reuse only current, recent verdicts as safe resumable checkpoints. */
	private function isReusableVerdict( array $verdict, int $max_age_days ): bool {
		if ( QualifyVerdict::TIMEOUT === (string) ( $verdict['verdict'] ?? '' ) ) {
			return false;
		}
		$qualified_at = strtotime( (string) ( $verdict['qualified_at'] ?? '' ) );
		if ( false === $qualified_at || $qualified_at < time() - max( 1, $max_age_days ) * DAY_IN_SECONDS ) {
			return false;
		}
		if ( defined( 'EXTRACHILL_EVENTS_VERSION' ) && (string) EXTRACHILL_EVENTS_VERSION !== (string) ( $verdict['qualifier_version'] ?? '' ) ) {
			return false;
		}
		return true;
	}
}
