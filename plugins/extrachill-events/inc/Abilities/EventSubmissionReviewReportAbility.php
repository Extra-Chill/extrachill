<?php
/** Aggregate the Events site's submission review telemetry. */

namespace ExtraChillEvents\Abilities;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/EventSubmissionReviewTelemetry.php';

final class EventSubmissionReviewReportAbility {
	public function __construct() {
		add_action( 'wp_abilities_api_init', array( $this, 'register' ) );
	}

	public function register(): void {
		wp_register_ability(
			'extrachill/event-submission-review-report',
			array(
				'label'               => __( 'Event Submission Review Report', 'extrachill-events' ),
				'description'         => __( 'Summarize submission verdicts, resolutions and corrections.', 'extrachill-events' ),
				'category'            => 'extrachill-events',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'days' => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 365,
							'default' => 30,
						),
					),
				),
				'output_schema'       => array( 'type' => 'object' ),
				'execute_callback'    => array( self::class, 'report' ),
				'permission_callback' => static function (): bool {
					return current_user_can( 'edit_others_posts' );
				},
				'meta'                => array(
					'show_in_rest' => false,
					'annotations'  => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
				),
			)
		);
	}

	public static function report( ?array $input = null ): array|\WP_Error {
		if ( ! function_exists( 'extrachill_get_analytics_events' ) ) {
			return new \WP_Error( 'review_analytics_unavailable', __( 'Submission review reporting requires Extra Chill Analytics.', 'extrachill-events' ) );
		}
		$days  = (int) ( $input['days'] ?? 30 );
		$since = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		return array(
			'days'      => $days,
			'since_utc' => $since,
		) + self::aggregate( self::rows( $since ) );
	}

	/** Keyset pagination over the existing analytics reader, scoped to the Events site. */
	private static function rows( string $since ): \Generator {
		$args = array(
			'event_type' => EventSubmissionReviewTelemetry::EVENT_TYPE,
			'blog_id'    => get_current_blog_id(),
			'date_from'  => substr( $since, 0, 10 ),
			'orderby'    => 'id',
			'order'      => 'DESC',
			'limit'      => 500,
		);
		do {
			$page      = extrachill_get_analytics_events( $args );
			$page_size = count( $page );
			foreach ( $page as $row ) {
				$args['before_id'] = (int) $row->id;
				if ( $row->created_at >= $since && is_array( $row->event_data ) ) {
					yield $row->event_data;
				}
			}
		} while ( $page_size === $args['limit'] );
	}

	/** Rates are fractions, or null when the denominator is empty. */
	public static function aggregate( iterable $rows ): array {
		$decisions = array_fill_keys( array( 'approve', 'reject', 'escalate' ), 0 );
		$checks    = array();
		$refusals  = array();
		$fields    = array();
		$durations = array();
		$resolved  = 0;
		$bot       = 0;
		$compared  = 0;
		$matched   = 0;

		foreach ( $rows as $row ) {
			if ( 'bot_verdict' === ( $row['stage'] ?? null ) ) {
				$decision = $row['decision'] ?? '';
				if ( isset( $decisions[ $decision ] ) ) {
					++$decisions[ $decision ];
				}
				$code = $row['refusal_code'] ?? '';
				if ( '' !== $code ) {
					$refusals[ $code ] = ( $refusals[ $code ] ?? 0 ) + 1;
				}
				foreach ( $row['non_passing_checks'] ?? array() as $check ) {
					$key            = $check['check'] . ':' . $check['status'];
					$checks[ $key ] = ( $checks[ $key ] ?? 0 ) + 1;
				}
			} elseif ( 'resolved' === ( $row['stage'] ?? null ) ) {
				++$resolved;
				$is_bot = 'bot' === ( $row['resolver_type'] ?? null );
				$bot   += (int) $is_bot;
				$agree  = $row['matched_would_decide'] ?? null;
				if ( ! $is_bot && is_bool( $agree ) ) {
					++$compared;
					$matched += (int) $agree;
				}
				if ( ! $is_bot && 'accepted' === ( $row['decision'] ?? null ) ) {
					foreach ( $row['corrected_fields'] ?? array() as $field ) {
						$fields[ $field ] = ( $fields[ $field ] ?? 0 ) + 1;
					}
				}
				if ( isset( $row['seconds_to_resolution'] ) ) {
					$durations[] = (int) $row['seconds_to_resolution'];
				}
			}
		}

		sort( $durations, SORT_NUMERIC );
		$count  = count( $durations );
		$median = $count ? ( $durations[ intdiv( $count - 1, 2 ) ] + $durations[ intdiv( $count, 2 ) ] ) / 2 : null;
		return array(
			'bot_decisions'                => $decisions,
			'resolutions'                  => $resolved,
			'autonomous_resolutions'       => $bot,
			'autonomous_resolution_rate'   => $resolved ? $bot / $resolved : null,
			'human_comparable_resolutions' => $compared,
			'human_matches'                => $matched,
			'human_agreement_rate'         => $compared ? $matched / $compared : null,
			'top_non_passing_checks'       => self::rank( $checks ),
			'top_refusal_codes'            => self::rank( $refusals ),
			'top_corrected_fields'         => self::rank( $fields ),
			'median_seconds_to_resolution' => $median,
		);
	}

	private static function rank( array $counts ): array {
		ksort( $counts );
		arsort( $counts, SORT_NUMERIC );
		return $counts;
	}
}
