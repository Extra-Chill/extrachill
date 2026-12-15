<?php
/** Server-side telemetry for the public event submission review lifecycle. */

namespace ExtraChillEvents\Abilities;

defined( 'ABSPATH' ) || exit;

final class EventSubmissionReviewTelemetry {
	public const EVENT_TYPE = 'event_submission_review';

	private const FIELDS = array( 'venue_name', 'venue_address', 'venue_city', 'venue_state', 'performer', 'artist_terms', 'title', 'date', 'time', 'ticket_url' );

	/** Read the same persisted fields at intake and resolution, not the raw form values. */
	public static function snapshot( int $post_id ): array {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return array();
		}
		$fields = array( 'title' => trim( (string) $post->post_title ) );
		$event  = function_exists( 'data_machine_events_parse_event_data' ) ? data_machine_events_parse_event_data( $post ) : null;
		if ( is_array( $event ) ) {
			$fields['date']       = trim( (string) ( $event['startDate'] ?? '' ) );
			$fields['time']       = trim( (string) ( $event['startTime'] ?? '' ) );
			$fields['ticket_url'] = trim( (string) ( $event['ticketUrl'] ?? '' ) );
			$fields['performer']  = trim( (string) ( $event['performer'] ?? '' ) );
		}

		$artists = wp_get_post_terms( $post_id, 'artist', array( 'fields' => 'ids' ) );
		if ( is_array( $artists ) ) {
			$artists = array_unique( array_map( 'intval', $artists ) );
			sort( $artists, SORT_NUMERIC );
			$fields['artist_terms'] = $artists;
		}

		$venues = wp_get_post_terms( $post_id, 'venue', array( 'fields' => 'ids' ) );
		if ( is_array( $venues ) && class_exists( '\\DataMachineEvents\\Core\\Venue_Taxonomy' ) ) {
			$venue = $venues ? (array) \DataMachineEvents\Core\Venue_Taxonomy::get_venue_data( (int) reset( $venues ) ) : array();
			foreach ( array( 'name', 'address', 'city', 'state' ) as $field ) {
				$fields[ 'venue_' . $field ] = trim( (string) ( $venue[ $field ] ?? '' ) );
			}
		}
		return $fields;
	}

	/** Do not infer a correction when either side of a field is unknown. */
	public static function correctedFields( array $submitted, array $resolved ): array {
		return array_values(
			array_filter(
				self::FIELDS,
				static fn( $field ) => isset( $submitted[ $field ], $resolved[ $field ] ) && $submitted[ $field ] !== $resolved[ $field ]
			)
		);
	}

	public static function verdict( int $post_id, array $verdict, string $refusal_code, int $job_id ): void {
		$checks = array();
		foreach ( array_merge( EventSubmissionAutoReview::APPROVAL_CHECKS, array( 'events_bot_decision', 'events_bot_job' ) ) as $name ) {
			$status = $verdict['checks'][ $name ]['status'] ?? '';
			if ( in_array( $status, array( 'fail', 'unknown' ), true ) ) {
				$checks[] = array(
					'check'  => $name,
					'status' => $status,
				);
			}
		}
		self::emit(
			array(
				'stage'              => 'bot_verdict',
				'post_id'            => $post_id,
				'decision'           => $verdict['decision'],
				'would_decide'       => $verdict['would_decide'] ?? null,
				'refusal_code'       => '' !== $refusal_code ? $refusal_code : null,
				'non_passing_checks' => $checks,
				'agent_slug'         => $verdict['agent'],
				'review_job_id'      => 0 !== $job_id ? $job_id : null,
			)
		);
	}

	public static function resolved( int $post_id, string $decision, string $resolver ): void {
		$bot          = EventSubmissionAutoReview::isBotResolver( $resolver );
		$review       = get_post_meta( $post_id, EventSubmissionAutoReview::REVIEW_META, true );
		$would_decide = ( $bot ? EventSubmissionAutoReview::inFlightDecision( $post_id ) : null ) ?? ( $review['would_decide'] ?? null );
		$facts        = get_post_meta( $post_id, EventSubmissionAutoReview::FACTS_META, true );
		$baseline     = $facts['review_snapshot'] ?? array();
		$submitted_at = (int) ( $facts['submitted_at'] ?? 0 );
		if ( ! $submitted_at ) {
			$submitted_at = (int) get_post_time( 'U', true, $post_id );
		}

		self::emit(
			array(
				'stage'                 => 'resolved',
				'post_id'               => $post_id,
				'decision'              => $decision,
				'resolver_type'         => $bot ? 'bot' : 'human',
				'resolver_user_id'      => ! $bot && preg_match( '/^user:([1-9][0-9]*)$/D', $resolver, $match ) ? (int) $match[1] : null,
				'seconds_to_resolution' => $submitted_at > 0 ? max( 0, time() - $submitted_at ) : null,
				'matched_would_decide'  => in_array( $would_decide, array( 'approve', 'reject' ), true ) ? ( 'accepted' === $decision ? 'approve' : 'reject' ) === $would_decide : null,
				'corrected_fields'      => $baseline ? self::correctedFields( $baseline, self::snapshot( $post_id ) ) : array(),
			)
		);
	}

	private static function emit( array $data ): void {
		$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( 'extrachill/track-analytics-event' ) : null;
		if ( ! $ability ) {
			return;
		}
		try {
			$result = $ability->execute( array(
				'event_type' => self::EVENT_TYPE,
				'event_data' => $data,
			) );
			if ( is_int( $result ) && $result > 0 ) {
				return;
			}
		} catch ( \Throwable $error ) {
			// A telemetry failure must not change the result of a pending-action resolution.
			unset( $error );
		}
		do_action( 'datamachine_log', 'warning', 'Submission review telemetry was not recorded.', array(
			'post_id' => $data['post_id'],
			'stage'   => $data['stage'],
		) );
	}
}
