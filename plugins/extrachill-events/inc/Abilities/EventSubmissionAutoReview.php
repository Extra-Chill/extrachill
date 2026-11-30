<?php
/** Events Bot: asynchronous review of pending public event submissions. */

namespace ExtraChillEvents\Abilities;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/EventSubmissionJudge.php';

/**
 * Reviews a persisted `pending` submission and approves, rejects, or escalates it.
 *
 * Approve and reject resolve the submission's existing Data Machine pending
 * action as the Events Bot agent, so publication and trashing go through
 * EventSubmissionApproval exactly as a human click does. The pending action is
 * staged with a resolver grant limited to the bot, this kind, accept/reject,
 * and requiring `rationale`, `checks` and `decision` evidence. Anything
 * uncertain escalates to the existing review email with the bot's notes.
 */
final class EventSubmissionAutoReview {
	public const HOOK               = 'extrachill_events_bot_review_submission';
	public const ENABLED_OPTION     = 'extrachill_events_bot_auto_decisions';
	public const AGENT_OPTION       = 'extrachill_events_bot_agent_slug';
	public const AGENT_ID_OPTION    = 'extrachill_events_bot_agent_id';
	public const DEFAULT_AGENT      = 'events-bot';
	public const LOG_OPTION         = 'extrachill_events_bot_recent_decisions';
	public const FACTS_META         = '_extrachill_submission_review_facts';
	public const REVIEW_META        = '_extrachill_events_bot_review';
	public const EVIDENCE_FIELDS    = array( 'rationale', 'checks', 'decision' );
	public const JUNK_REASONS       = array( 'spam', 'non_music', 'abuse' );
	public const APPROVAL_CHECKS    = array( 'music_event', 'not_junk', 'future_date', 'venue_city', 'source_artist', 'source_date', 'source_city', 'not_duplicate' );
	private const LOG_LIMIT         = 100;
	private static bool $registered = false;
	private static ?array $agent    = null;

	/** @var callable */
	private $fetch;
	/** @var callable */
	private $resolver;
	/** @var callable */
	private $duplicates;
	/** @var callable */
	private $notify;

	public function __construct( private ?EventSubmissionJudge $judge = null, ?callable $fetch = null, ?callable $resolver = null, ?callable $duplicates = null, ?callable $notify = null ) {
		$this->fetch      = $fetch ?? array( self::class, 'fetchSource' );
		$this->resolver   = $resolver ?? array( self::class, 'resolveAsAgent' );
		$this->duplicates = $duplicates ?? array( self::class, 'findDuplicates' );
		$this->notify     = $notify ?? array( EventSubmissionApproval::class, 'notifyReviewer' );
	}

	public static function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( self::HOOK, array( self::class, 'run' ) );
	}

	/** Kill switch: default on. Off escalates everything, with the bot's notes. */
	public static function autoDecisionsEnabled(): bool {
		$enabled = get_option( self::ENABLED_OPTION, '1' );
		$enabled = ! in_array( $enabled, array( false, 0, '0', 'no', 'off', '' ), true );
		return (bool) apply_filters( 'extrachill_events_bot_auto_decisions_enabled', $enabled );
	}

	public static function agentSlug(): string {
		$slug = (string) get_option( self::AGENT_OPTION, self::DEFAULT_AGENT );
		$slug = (string) apply_filters( 'extrachill_events_bot_agent_slug', '' !== $slug ? $slug : self::DEFAULT_AGENT );
		return '' !== $slug ? $slug : self::DEFAULT_AGENT;
	}

	/** @return array{agent_id:int,owner_id:int}|null */
	public static function agent(): ?array {
		if ( null !== self::$agent ) {
			return self::$agent['agent_id'] > 0 ? array(
				'agent_id' => (int) self::$agent['agent_id'],
				'owner_id' => (int) self::$agent['owner_id'],
			) : null;
		}
		$agent = array(
			'agent_id' => (int) get_option( self::AGENT_ID_OPTION, 0 ),
			'owner_id' => 0,
		);
		if ( class_exists( '\\DataMachine\\Core\\Database\\Agents\\Agents' ) ) {
			$row = ( new \DataMachine\Core\Database\Agents\Agents() )->get_by_slug( self::agentSlug() );
			if ( is_array( $row ) && ( $agent['agent_id'] <= 0 || (int) $row['agent_id'] === $agent['agent_id'] ) ) {
				$agent = array(
					'agent_id' => (int) $row['agent_id'],
					'owner_id' => (int) ( $row['owner_id'] ?? 0 ),
				);
			}
		}
		$agent       = apply_filters( 'extrachill_events_bot_agent', $agent, self::agentSlug() );
		$agent       = is_array( $agent ) ? $agent : array();
		self::$agent = array(
			'agent_id' => (int) ( $agent['agent_id'] ?? 0 ),
			'owner_id' => (int) ( $agent['owner_id'] ?? 0 ),
		);
		return self::$agent['agent_id'] > 0 ? self::$agent : null;
	}

	/** Test/runtime hook to forget the cached agent lookup. */
	public static function resetAgent(): void {
		self::$agent = null;
	}

	/**
	 * Resolver grant staged on each submission's pending action.
	 *
	 * Never a blanket bypass: no grant at all when the bot is not configured,
	 * because a grant without `resolvers` would match every machine resolver.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function resolverGrants(): array {
		$agent = self::agent();
		if ( ! $agent ) {
			return array();
		}
		$id = (string) $agent['agent_id'];
		return array(
			array(
				'types'                   => array( 'system_task', 'agent' ),
				'resolvers'               => array( 'system_task:' . $id, 'agent:' . $id ),
				'kinds'                   => array( EventSubmissionApproval::KIND ),
				'decisions'               => array( 'accepted', 'rejected' ),
				'required_payload_fields' => self::EVIDENCE_FIELDS,
			),
		);
	}

	/** True when a Data Machine resolver identity is the configured Events Bot. */
	public static function isBotResolver( string $resolver ): bool {
		foreach ( self::resolverGrants() as $grant ) {
			if ( in_array( $resolver, $grant['resolvers'], true ) ) {
				return true;
			}
		}
		return false;
	}

	/** Persist what the submitter told us, before venue resolution can rewrite it. */
	public static function captureFacts( int $post_id, $context ): void {
		$event = is_array( $context ) && is_array( $context['event'] ?? null ) ? $context['event'] : array();
		if ( ! $event ) {
			return;
		}
		$facts = array();
		foreach ( array(
			'title'     => 'title',
			'performer' => 'performer',
			'venue'     => 'venue',
			'city'      => 'venueCity',
			'state'     => 'venueState',
			'date'      => 'startDate',
			'time'      => 'startTime',
			'info_url'  => 'ticketUrl',
		) as $key => $field ) {
			$facts[ $key ] = is_scalar( $event[ $field ] ?? null ) ? trim( (string) $event[ $field ] ) : '';
		}
		update_post_meta( $post_id, self::FACTS_META, $facts );
	}

	/** Queue the review; never runs inline with the submission request. */
	public static function schedule( int $post_id ): bool {
		if ( ! function_exists( 'wp_schedule_single_event' ) ) {
			return false;
		}
		$args = array( $post_id );
		if ( function_exists( 'wp_next_scheduled' ) && wp_next_scheduled( self::HOOK, $args ) ) {
			return true;
		}
		return true === wp_schedule_single_event( time(), self::HOOK, $args, true );
	}

	/** Cron entry point. */
	public static function run( $post_id ): void {
		$judge = apply_filters( 'extrachill_events_bot_judge', null );
		( new self( $judge instanceof EventSubmissionJudge ? $judge : null ) )->review( (int) $post_id );
	}

	/** Review one submission. Failures escalate; they never throw. */
	public function review( int $post_id ): array {
		$post = get_post( $post_id );
		if ( ! $post || 'data_machine_events' !== $post->post_type || 'pending' !== $post->post_status ) {
			return array( 'decision' => 'noop' );
		}
		try {
			$facts      = self::facts( $post_id );
			$source     = '' !== $facts['info_url'] ? (string) call_user_func( $this->fetch, $facts['info_url'] ) : '';
			$judgement  = $this->judge ? $this->judge->judge( $facts, $source ) : array(
				'music_event' => null,
				'junk'        => '',
				'rationale'   => 'No AI judge is configured; music/spam judgement was not made.',
			);
			$duplicates = (array) call_user_func( $this->duplicates, $facts );
			$verdict    = self::decide( self::evaluate( $facts, $source, $judgement, $duplicates ), $judgement, self::autoDecisionsEnabled() );
		} catch ( \Throwable $error ) {
			$verdict = array(
				'decision'     => 'escalate',
				'would_decide' => 'escalate',
				'rationale'    => 'Events Bot review failed: ' . $error->getMessage(),
				'checks'       => array(),
				'failed'       => array( 'review' ),
			);
		}

		if ( 'escalate' !== $verdict['decision'] ) {
			$result = $this->resolve( $post_id, $verdict );
			if ( is_wp_error( $result ) ) {
				$verdict['checks']['resolution'] = array(
					'status' => 'fail',
					'detail' => $result->get_error_message(),
				);
				$verdict['failed'][]             = 'resolution';
				$verdict['rationale']           .= ' Resolution was refused, so the submission was escalated.';
				$verdict['decision']             = 'escalate';
			}
		}

		$verdict['reviewed_at'] = time();
		$verdict['agent']       = self::agentSlug();
		update_post_meta( $post_id, self::REVIEW_META, $verdict );

		if ( 'escalate' === $verdict['decision'] ) {
			call_user_func( $this->notify, $post_id, $verdict );
		} else {
			self::logDecision( $post_id, (string) $post->post_title, $verdict );
		}
		return $verdict;
	}

	/** Accept/reject the existing pending action with evidence. Refuses without it. */
	public function resolve( int $post_id, array $verdict ) {
		if ( '' === trim( (string) ( $verdict['rationale'] ?? '' ) ) || empty( $verdict['checks'] ) ) {
			return new \WP_Error( 'events_bot_missing_evidence', 'Events Bot resolutions require a rationale and per-check results.' );
		}
		$action_id = (string) get_post_meta( $post_id, EventSubmissionApproval::ACTION_META, true );
		if ( '' === $action_id ) {
			return new \WP_Error( 'events_bot_no_pending_action', 'The submission has no pending action to resolve.' );
		}
		$decision = 'approve' === $verdict['decision'] ? 'accepted' : 'rejected';
		$result   = call_user_func(
			$this->resolver,
			$action_id,
			$decision,
			array(
				'rationale' => (string) $verdict['rationale'],
				'checks'    => $verdict['checks'],
				'decision'  => (string) $verdict['decision'],
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( ! is_array( $result ) || empty( $result['success'] ) ) {
			return new \WP_Error( 'events_bot_resolution_failed', is_array( $result ) ? (string) ( $result['error'] ?? 'Resolution failed.' ) : 'Resolution failed.' );
		}
		return $result;
	}

	/** Default resolver: Data Machine's resolve ability, as the bot's system-task principal. */
	public static function resolveAsAgent( string $action_id, string $decision, array $payload ) {
		$helper  = '\\DataMachine\\Abilities\\PermissionHelper';
		$resolve = '\\DataMachine\\Engine\\AI\\Actions\\ResolvePendingActionAbility';
		$agent   = self::agent();
		if ( ! $agent || ! class_exists( $resolve ) || ! is_callable( array( $helper, 'run_as_agent_context' ) ) ) {
			return new \WP_Error( 'events_bot_unavailable', 'The Events Bot agent or Data Machine resolver is unavailable.' );
		}
		$previous_user = get_current_user_id();
		wp_set_current_user( $agent['owner_id'] );
		try {
			return $helper::run_as_agent_context(
				$agent['agent_id'],
				$agent['owner_id'],
				static function () use ( $helper, $resolve, $agent, $action_id, $decision, $payload ) {
					// Same principal a Data Machine AI step owned by the agent uses: system_task:<agent_id>.
					$helper::set_system_agent_context( $agent['agent_id'], $agent['owner_id'] );
					return $resolve::execute(
						array(
							'action_id' => $action_id,
							'decision'  => $decision,
							'payload'   => $payload,
							'context'   => array( 'source' => 'events-bot-review' ),
						)
					);
				}
			);
		} finally {
			wp_set_current_user( $previous_user );
		}
	}

	/** @return array<string,mixed> */
	public static function facts( int $post_id ): array {
		$post      = get_post( $post_id );
		$submitted = get_post_meta( $post_id, self::FACTS_META, true );
		$submitted = is_array( $submitted ) ? $submitted : array();
		$date      = class_exists( '\\DataMachineEvents\\Core\\EventDatesTable' ) ? \DataMachineEvents\Core\EventDatesTable::get( $post_id ) : null;
		$terms     = wp_get_post_terms( $post_id, 'venue', array( 'fields' => 'ids' ) );
		$term_id   = ! is_wp_error( $terms ) && $terms ? (int) reset( $terms ) : 0;
		$venue     = $term_id && class_exists( '\\DataMachineEvents\\Core\\Venue_Taxonomy' ) ? (array) \DataMachineEvents\Core\Venue_Taxonomy::get_venue_data( $term_id ) : array();
		$title     = (string) ( $post->post_title ?? ( $submitted['title'] ?? '' ) );
		return array(
			'post_id'         => $post_id,
			'title'           => $title,
			'artist'          => self::headliner( (string) ( $submitted['performer'] ?? '' ), $title ),
			'start'           => (string) ( $date->start_datetime ?? ( $submitted['date'] ?? '' ) ),
			'venue_term_id'   => $term_id,
			'venue_name'      => (string) ( $venue['name'] ?? '' ),
			'venue_city'      => (string) ( $venue['city'] ?? '' ),
			'venue_state'     => (string) ( $venue['state'] ?? '' ),
			'submitted_venue' => (string) ( $submitted['venue'] ?? '' ),
			'submitted_city'  => (string) ( $submitted['city'] ?? '' ),
			'submitted_state' => (string) ( $submitted['state'] ?? '' ),
			'info_url'        => (string) ( $submitted['info_url'] ?? '' ),
		);
	}

	/** First performer, else the title before a " - ", " at " or " @ " separator. */
	public static function headliner( string $performer, string $title ): string {
		$parts = preg_split( '/\s*(?:,|;|\bw\/|\bwith\b|\+)\s*/i', $performer );
		$first = trim( (string) ( is_array( $parts ) ? $parts[0] : $performer ) );
		if ( '' !== $first ) {
			return $first;
		}
		$parts = preg_split( '/\s+(?:-|–|—|@|at)\s+/iu', $title );
		return trim( (string) ( is_array( $parts ) ? $parts[0] : $title ) );
	}

	/**
	 * Deterministic per-check results.
	 *
	 * @return array<string,array<string,string>>
	 */
	public static function evaluate( array $facts, string $source, array $judgement, array $duplicates, ?int $now = null ): array {
		$now    = $now ?? time();
		$checks = array();
		$text   = self::normalize( $source );

		$music                 = $judgement['music_event'] ?? null;
		$checks['music_event'] = self::check( null === $music ? null : (bool) $music, null === $music ? 'Not determined.' : ( $music ? 'Judged a music event.' : 'Judged not a music event.' ) );
		$junk                  = (string) ( $judgement['junk'] ?? '' );
		$checks['not_junk']    = self::check( '' === $junk ? ( null === $music ? null : true ) : false, '' === $junk ? ( null === $music ? 'Not determined.' : 'No spam/abuse signals.' ) : 'Judged ' . $junk . '.' );

		$start = '' !== $facts['start'] ? strtotime( (string) $facts['start'] ) : false;
		if ( false === $start ) {
			$checks['future_date'] = self::check( null, 'No event date.' );
		} else {
			// Compare whole days so a show later today still counts as upcoming.
			$checks['future_date'] = self::check( gmdate( 'Y-m-d', $start ) >= gmdate( 'Y-m-d', $now ), 'Event date ' . gmdate( 'Y-m-d', $start ) . '.' );
		}

		$checks['venue_city'] = self::venueCityCheck( $facts );

		if ( '' === $facts['info_url'] ) {
			$missing = self::check( null, 'No info/ticket URL submitted.' );
			$checks += array(
				'source_artist' => $missing,
				'source_date'   => $missing,
				'source_city'   => $missing,
			);
		} elseif ( '' === $text ) {
			$missing = self::check( null, 'Info/ticket page could not be fetched.' );
			$checks += array(
				'source_artist' => $missing,
				'source_date'   => $missing,
				'source_city'   => $missing,
			);
		} else {
			$artist                  = self::normalize( (string) $facts['artist'] );
			$checks['source_artist'] = self::check( '' === $artist ? null : self::contains( $text, $artist ), 'Artist "' . $facts['artist'] . '" ' . ( '' !== $artist && self::contains( $text, $artist ) ? 'found' : 'not found' ) . ' on the source page.' );
			$date_found              = false !== $start && self::containsDate( $text, $start );
			$checks['source_date']   = self::check( false === $start ? null : $date_found, 'Event date ' . ( $date_found ? 'found' : 'not found' ) . ' on the source page.' );
			$city                    = self::normalize( (string) $facts['venue_city'] );
			$city_found              = '' !== $city && self::contains( $text, $city );
			$checks['source_city']   = self::check( '' === $city ? null : $city_found, 'Venue city "' . $facts['venue_city'] . '" ' . ( $city_found ? 'found' : 'not found' ) . ' on the source page.' );
		}

		$checks['not_duplicate'] = self::check( ! $duplicates, $duplicates ? 'Possible duplicate of event(s) ' . implode( ', ', array_map( 'intval', $duplicates ) ) . ' at the same venue and date.' : 'No same venue/date/headliner event found.' );
		return $checks;
	}

	/**
	 * Turn checks into one decision.
	 *
	 * Reject only for clear junk (judged spam/non-music/abuse, or a past
	 * date). Approve only when every approval check passes. Otherwise escalate.
	 */
	public static function decide( array $checks, array $judgement, bool $enabled ): array {
		$failed  = array_keys( array_filter( $checks, static fn( $check ) => 'pass' !== ( $check['status'] ?? '' ) ) );
		$junk    = in_array( (string) ( $judgement['junk'] ?? '' ), self::JUNK_REASONS, true ) ? (string) $judgement['junk'] : '';
		$past    = 'fail' === ( $checks['future_date']['status'] ?? '' );
		$missing = array_diff( self::APPROVAL_CHECKS, array_keys( $checks ) );
		if ( '' !== $junk || $past ) {
			$would  = 'reject';
			$reason = 'Clear junk: ' . ( '' !== $junk ? $junk : 'past_date' ) . '.';
		} elseif ( ! $missing && ! array_intersect( self::APPROVAL_CHECKS, $failed ) ) {
			$would  = 'approve';
			$reason = 'Music event, upcoming, corroborated by the source page, venue city matches, not a duplicate.';
		} else {
			$would  = 'escalate';
			$reason = 'Needs a human: ' . implode( ', ', array_values( array_intersect( self::APPROVAL_CHECKS, $failed ) ) ) . ' did not pass.';
		}
		$notes = trim( (string) ( $judgement['rationale'] ?? '' ) );
		if ( '' !== $notes ) {
			$reason .= ' ' . $notes;
		}
		if ( ! $enabled && 'escalate' !== $would ) {
			$reason = 'Auto-decisions are off; the bot would have chosen ' . $would . '. ' . $reason;
		}
		return array(
			'decision'     => $enabled ? $would : 'escalate',
			'would_decide' => $would,
			'rationale'    => $reason,
			'checks'       => $checks,
			'failed'       => $failed,
		);
	}

	private static function venueCityCheck( array $facts ): array {
		$submitted = self::normalize( (string) $facts['submitted_city'] );
		$venue     = self::normalize( (string) $facts['venue_city'] );
		if ( '' === $venue ) {
			return self::check( null, 'Venue term has no city.' );
		}
		if ( '' === $submitted ) {
			return self::check( null, 'Submission has no city to compare with venue city "' . $facts['venue_city'] . '".' );
		}
		$state_submitted = self::normalize( (string) $facts['submitted_state'] );
		$state_venue     = self::normalize( (string) $facts['venue_state'] );
		$match           = $submitted === $venue && ( '' === $state_submitted || '' === $state_venue || $state_submitted === $state_venue );
		$where           = trim( $facts['venue_city'] . ( '' !== $facts['venue_state'] ? ', ' . $facts['venue_state'] : '' ) );
		return self::check( $match, $match ? 'Venue city matches the submitted city.' : 'Submitted city "' . $facts['submitted_city'] . '" but venue "' . $facts['venue_name'] . '" is in ' . $where . '.' );
	}

	private static function check( ?bool $pass, string $detail ): array {
		return array(
			'status' => null === $pass ? 'unknown' : ( $pass ? 'pass' : 'fail' ),
			'detail' => $detail,
		);
	}

	public static function normalize( string $text ): string {
		// Script/style bodies are not page content (trackers, config blobs).
		$text = (string) preg_replace( '#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $text );
		$text = html_entity_decode( (string) preg_replace( '/<[^>]*>/', ' ', $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = strtolower( (string) preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $text ) );
		return trim( $text );
	}

	private static function contains( string $haystack, string $needle ): bool {
		return '' !== $needle && str_contains( ' ' . $haystack . ' ', ' ' . $needle . ' ' );
	}

	private static function containsDate( string $text, int $start ): bool {
		foreach ( array( 'F j', 'M j', 'F jS', 'M jS', 'j F', 'j M', 'Y-m-d', 'n/j/Y', 'm/d/Y' ) as $format ) {
			if ( self::contains( $text, self::normalize( gmdate( $format, $start ) ) ) ) {
				return true;
			}
		}
		return false;
	}

	/** Default fetcher: the info/ticket page as text. */
	public static function fetchSource( string $url ): string {
		if ( ! function_exists( 'wp_safe_remote_get' ) || ! preg_match( '#^https?://#i', $url ) ) {
			return '';
		}
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 10,
				'redirection'         => 3,
				'limit_response_size' => 1048576,
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return '';
		}
		return (string) wp_remote_retrieve_body( $response );
	}

	/** Default duplicate finder: other live/pending events at the same venue, date and headliner. */
	public static function findDuplicates( array $facts ): array {
		if ( empty( $facts['venue_term_id'] ) || '' === $facts['start'] || ! function_exists( 'get_posts' ) || ! class_exists( '\\DataMachineEvents\\Core\\EventDatesTable' ) ) {
			return array();
		}
		$day    = substr( (string) $facts['start'], 0, 10 );
		$artist = self::normalize( (string) $facts['artist'] );
		$ids    = get_posts(
			array(
				'post_type'      => 'data_machine_events',
				'post_status'    => array( 'publish', 'pending', 'future' ),
				'posts_per_page' => 50,
				'fields'         => 'ids',
				'post__not_in'   => array( (int) $facts['post_id'] ),
				'tax_query'      => array(
					array(
						'taxonomy' => 'venue',
						'field'    => 'term_id',
						'terms'    => array( (int) $facts['venue_term_id'] ),
					),
				),
			)
		);
		$found  = array();
		foreach ( $ids as $id ) {
			$date = \DataMachineEvents\Core\EventDatesTable::get( (int) $id );
			if ( $date && substr( (string) $date->start_datetime, 0, 10 ) === $day && '' !== $artist && self::contains( self::normalize( get_the_title( $id ) ), $artist ) ) {
				$found[] = (int) $id;
			}
		}
		return $found;
	}

	/** Remember auto approvals/rejections for the reviewer digest. */
	private static function logDecision( int $post_id, string $title, array $verdict ): void {
		$log   = get_option( self::LOG_OPTION, array() );
		$log   = is_array( $log ) ? $log : array();
		$log[] = array(
			'post_id'   => $post_id,
			'title'     => $title,
			'decision'  => $verdict['decision'],
			'rationale' => $verdict['rationale'],
			'at'        => time(),
		);
		update_option( self::LOG_OPTION, array_slice( $log, -self::LOG_LIMIT ), false );
	}

	public static function hasLoggedDecisions(): bool {
		$log = get_option( self::LOG_OPTION, array() );
		return is_array( $log ) && (bool) $log;
	}

	/** Drain logged decisions (called by the daily digest). */
	public static function takeLoggedDecisions(): array {
		if ( ! function_exists( 'update_option' ) ) {
			return array();
		}
		$log = get_option( self::LOG_OPTION, array() );
		if ( ! is_array( $log ) || ! $log ) {
			return array();
		}
		update_option( self::LOG_OPTION, array(), false );
		return array_values( array_filter( $log, 'is_array' ) );
	}
}
