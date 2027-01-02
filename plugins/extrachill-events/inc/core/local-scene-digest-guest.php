<?php
/**
 * Email-only (guest) signup for the weekly Local Scene digest (#989).
 *
 * Same shape as guest RSVP (inc/core/rsvp-guest-service.php):
 *
 *   1. `extrachill/resolve-account-by-email` reuses an account or creates an
 *      unclaimed one and hands back a set-password `claim_url`.
 *   2. One email goes out: "Confirm to get this week's shows in {city}",
 *      carrying the claim link when the account is unclaimed.
 *   3. Nothing is subscribed until the inbox owner confirms, so a stranger
 *      can't sign someone else's inbox up for weekly mail. The confirm link
 *      is signed (like the digest's unsubscribe link) and lands on a
 *      scanner-safe page whose button POSTs the confirmation.
 *   4. Confirming records the subscription through the extrachill-users
 *      entity-subscription service, so the existing sender and signed
 *      unsubscribe work unchanged, and saves the city as the account's
 *      Local Scene only when it has none. The sender keys delivery on the
 *      subscribed city (#1569), so an existing different Local Scene never
 *      blocks the confirmed city's digest.
 *
 * Every request also records which city was asked for on the account
 * (`_ec_local_scene_digest_requests` user meta, #465) so an unconfirmed
 * request is not lost. That record is not a subscription and never sets the
 * Local Scene; confirming stamps it so the request→confirm funnel per city
 * stays readable.
 *
 * The public response is always `{ status: 'check_inbox' }`: it never says
 * whether the address had an account, was throttled, or was already in.
 *
 * @package ExtraChillEvents
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/interactivity.php';

const EXTRACHILL_EVENTS_GUEST_DIGEST_CONFIRM_TTL = 604800; // 7 days; a literal so loading never depends on WP time constants.
const EXTRACHILL_EVENTS_GUEST_DIGEST_QUERY_VAR   = 'ec_digest_confirm';

/*
 * Pending/confirmed guest digest city requests, one meta row per account:
 *
 *   array<string slug, array{
 *     requested_at:int|null, confirmed_at:int|null,
 *     email_status:string|null, email_queued_at:int|null,
 *     email_action_id:int|null, email_error:string|null,
 *     email_sent_at:int|null, sends:int|null, reminded_at:int|null,
 *     email_message_tag:string|null, email_outcome:string|null,
 *     email_outcome_at:int|null, email_permanent_bounce:bool|null
 *   }>
 *
 * Unix timestamps. `requested_at` is the first request (repeats never move
 * it); `confirmed_at` is null until the signed link is confirmed.
 *
 * Delivery fields (#2268) record what happened to the confirm email:
 * `email_status` is `queued` or `failed` when the send is queued, then
 * `sent` or `failed` once Data Machine reports the terminal result through
 * `datamachine_queued_email_result` (data-machine#4297). `sends` counts
 * queued confirm emails; `reminded_at` marks the city the account's one
 * reminder was about (the cap itself lives in
 * EXTRACHILL_EVENTS_GUEST_DIGEST_REMINDED_META). Entries
 * written before these fields existed read them back as null. Bounded to
 * EXTRACHILL_EVENTS_GUEST_DIGEST_REQUESTS_MAX cities; the oldest entry drops
 * first. Core deletes it with the rest of the user's meta on account
 * deletion; the privacy exporter/eraser below cover export/erasure requests.
 */
const EXTRACHILL_EVENTS_GUEST_DIGEST_REQUESTS_META = '_ec_local_scene_digest_requests';
const EXTRACHILL_EVENTS_GUEST_DIGEST_REQUESTS_MAX  = 20;

/*
 * Account-level stamp (unix timestamp) of the one guest digest reminder this
 * person will ever get (#2268). Once set, no sweep reminds the account again,
 * whatever cities it asks for later. Covered by the privacy exporter/eraser.
 */
const EXTRACHILL_EVENTS_GUEST_DIGEST_REMINDED_META = '_ec_local_scene_digest_reminded_at';

/** Correlation purpose tagging guest digest confirm sends (data-machine#4297). */
const EXTRACHILL_EVENTS_GUEST_DIGEST_CORRELATION_PURPOSE = 'guest_digest_confirm';

/** Daily reminder sweep (Action Scheduler); one reminder per account, ever. */
const EXTRACHILL_EVENTS_GUEST_DIGEST_REMINDER_HOOK     = 'extrachill_events_guest_digest_reminder_sweep';
const EXTRACHILL_EVENTS_GUEST_DIGEST_REMINDER_GROUP    = 'extrachill-events';
const EXTRACHILL_EVENTS_GUEST_DIGEST_REMINDER_INTERVAL = 86400; // Daily; a literal so loading never depends on WP time constants.
const EXTRACHILL_EVENTS_GUEST_DIGEST_REMINDER_MIN_AGE  = 86400; // Remind only requests older than 24h.
const EXTRACHILL_EVENTS_GUEST_DIGEST_REMINDER_BATCH    = 50;

/**
 * Resolve a digest-eligible city (city-depth location term) by slug.
 *
 * @param string $slug Location slug.
 * @return WP_Term|null
 */
function extrachill_events_guest_digest_city( string $slug ): ?WP_Term {
	$slug = sanitize_title( $slug );
	if ( '' === $slug ) {
		return null;
	}

	$term = get_term_by( 'slug', $slug, EXTRACHILL_EVENTS_LOCAL_SCENE_DIGEST_TAXONOMY );
	if ( ! $term instanceof WP_Term || count( get_ancestors( $term->term_id, EXTRACHILL_EVENTS_LOCAL_SCENE_DIGEST_TAXONOMY, 'taxonomy' ) ) < 2 ) {
		return null;
	}

	return $term;
}

/**
 * Resolve a digest-eligible term for a scope: a city-depth location for the
 * city digest, or any existing venue term for venue show updates (#1724).
 *
 * @param string $slug  Term slug.
 * @param string $scope location|venue.
 * @return WP_Term|null
 */
function extrachill_events_guest_digest_term( string $slug, string $scope = 'location' ): ?WP_Term {
	if ( 'venue' !== extrachill_events_normalize_digest_scope( $scope ) ) {
		return extrachill_events_guest_digest_city( $slug );
	}

	$slug = sanitize_title( $slug );
	if ( '' === $slug ) {
		return null;
	}

	$term = get_term_by( 'slug', $slug, EXTRACHILL_EVENTS_VENUE_UPDATES_TAXONOMY );
	return $term instanceof WP_Term && EXTRACHILL_EVENTS_VENUE_UPDATES_TAXONOMY === $term->taxonomy ? $term : null;
}

/**
 * Seconds before a repeat signup for the same inbox and city re-sends.
 *
 * @return int
 */
function extrachill_events_guest_digest_resend_window(): int {
	/**
	 * Filters the guest digest confirmation re-send window in seconds.
	 *
	 * @param int $window Default 10 minutes.
	 */
	return max( 0, (int) apply_filters( 'extrachill_events_guest_digest_resend_window', 10 * MINUTE_IN_SECONDS ) );
}

/**
 * Transient key bounding confirmation emails per user and city.
 *
 * @param int    $user_id User ID.
 * @param string $slug    City slug.
 * @param string $scope   location|venue.
 * @return string
 */
function extrachill_events_guest_digest_resend_key( int $user_id, string $slug, string $scope = 'location' ): string {
	$scope = extrachill_events_normalize_digest_scope( $scope );
	return 'ec_guest_digest_' . $user_id . '_' . md5( 'venue' === $scope ? 'venue|' . $slug : $slug );
}

/**
 * Ask for the weekly digest by email. Response is deliberately opaque.
 *
 * The same double opt-in serves venue show updates (#1724): pass the venue
 * slug with `$scope = 'venue'`. Nothing is subscribed until the inbox owner
 * confirms the signed link.
 *
 * @param string $slug        City (location) slug, or venue slug for the venue scope.
 * @param string $email       Email address.
 * @param array  $attribution Optional `referrer` (string) and `utm` (array).
 * @param string $scope       location|venue.
 * @return array|WP_Error `{ status: 'check_inbox' }` or a validation error.
 */
function extrachill_events_guest_subscribe_local_scene_digest( string $slug, string $email, array $attribution = array(), string $scope = 'location' ) {
	$scope = extrachill_events_normalize_digest_scope( $scope );
	$term  = extrachill_events_guest_digest_term( $slug, $scope );
	if ( null === $term ) {
		return 'venue' === $scope
			? new WP_Error( 'venue_not_found', __( 'That venue could not be found.', 'extrachill-events' ), array( 'status' => 404 ) )
			: new WP_Error( 'city_not_found', __( 'That city could not be found.', 'extrachill-events' ), array( 'status' => 404 ) );
	}

	$email = sanitize_email( $email );
	if ( '' === $email || ! is_email( $email ) ) {
		return new WP_Error( 'invalid_email', __( 'Enter a valid email address.', 'extrachill-events' ), array( 'status' => 400 ) );
	}

	$resolve = function_exists( 'wp_get_ability' ) ? wp_get_ability( 'extrachill/resolve-account-by-email' ) : null;
	if ( ! $resolve ) {
		return new WP_Error( 'guest_digest_unavailable', __( 'Email signup is temporarily unavailable.', 'extrachill-events' ), array( 'status' => 503 ) );
	}

	$resolve_input = array(
		'email'               => $email,
		'registration_source' => extrachill_events_digest_scope( $scope )['utm_source'],
	);

	$registration_page = get_term_link( $term );
	if ( ! is_wp_error( $registration_page ) ) {
		$resolve_input['registration_page'] = $registration_page;
	}
	if ( ! empty( $attribution['referrer'] ) ) {
		$resolve_input['referrer'] = (string) $attribution['referrer'];
	}
	if ( ! empty( $attribution['utm'] ) && is_array( $attribution['utm'] ) ) {
		$resolve_input['utm'] = $attribution['utm'];
	}

	$account = $resolve->execute( $resolve_input );
	if ( is_wp_error( $account ) ) {
		return 'invalid_email' === $account->get_error_code()
			? $account
			: new WP_Error( 'guest_digest_failed', __( 'Something went wrong. Try again.', 'extrachill-events' ), array( 'status' => 500 ) );
	}

	$user_id = (int) ( $account['user_id'] ?? 0 );
	if ( $user_id <= 0 ) {
		return new WP_Error( 'guest_digest_failed', __( 'Something went wrong. Try again.', 'extrachill-events' ), array( 'status' => 500 ) );
	}

	// Record the city before the resend throttle so every request is kept.
	// The request ledger is the city digest's funnel; venue requests are not recorded.
	if ( 'location' === $scope ) {
		extrachill_events_record_guest_digest_request( $user_id, $term->slug );
	}

	$throttle = extrachill_events_guest_digest_resend_key( $user_id, $term->slug, $scope );
	if ( false === get_transient( $throttle ) ) {
		$sent = extrachill_events_send_guest_digest_confirm_email( $user_id, $email, $term, (string) ( $account['claim_url'] ?? '' ), $scope, ! empty( $attribution['eventbrite_import'] ) );
		if ( $sent && extrachill_events_guest_digest_resend_window() > 0 ) {
			set_transient( $throttle, 1, extrachill_events_guest_digest_resend_window() );
		}
	}

	return array( 'status' => 'check_inbox' );
}

/**
 * Normalize one stored request entry. Fields missing from entries written
 * before they existed read back as null.
 *
 * @param array<string, mixed> $entry Stored entry.
 * @return array<string, mixed>
 */
function extrachill_events_normalize_guest_digest_request( array $entry ): array {
	$int    = static fn( string $key ): ?int => isset( $entry[ $key ] ) && is_numeric( $entry[ $key ] ) ? (int) $entry[ $key ] : null;
	$status = isset( $entry['email_status'] ) && in_array( $entry['email_status'], array( 'queued', 'failed', 'sent' ), true ) ? $entry['email_status'] : null;

	return array(
		'requested_at'           => $int( 'requested_at' ),
		'confirmed_at'           => $int( 'confirmed_at' ),
		'email_status'           => $status,
		'email_queued_at'        => $int( 'email_queued_at' ),
		'email_action_id'        => $int( 'email_action_id' ),
		'email_error'            => isset( $entry['email_error'] ) && is_scalar( $entry['email_error'] ) && '' !== (string) $entry['email_error'] ? (string) $entry['email_error'] : null,
		'email_sent_at'          => $int( 'email_sent_at' ),
		'email_message_tag'      => isset( $entry['email_message_tag'] ) && is_string( $entry['email_message_tag'] ) && preg_match( '/\A[a-f0-9]{32}\z/', $entry['email_message_tag'] ) ? $entry['email_message_tag'] : null,
		'email_outcome'          => in_array( $entry['email_outcome'] ?? null, array( 'delivered', 'bounced', 'complained' ), true ) ? $entry['email_outcome'] : null,
		'email_outcome_at'       => $int( 'email_outcome_at' ),
		'email_permanent_bounce' => true === ( $entry['email_permanent_bounce'] ?? null ) ? true : null,
		'sends'                  => $int( 'sends' ),
		'reminded_at'            => $int( 'reminded_at' ),
	);
}

/**
 * Read an account's guest digest city requests.
 *
 * @param int $user_id User ID.
 * @return array<string, array<string, mixed>> Slug-keyed normalized entries.
 */
function extrachill_events_get_guest_digest_requests( int $user_id ): array {
	if ( $user_id <= 0 ) {
		return array();
	}

	$stored = get_user_meta( $user_id, EXTRACHILL_EVENTS_GUEST_DIGEST_REQUESTS_META, true );
	if ( ! is_array( $stored ) ) {
		return array();
	}

	$requests = array();
	foreach ( $stored as $slug => $entry ) {
		$slug = sanitize_title( (string) $slug );
		if ( '' === $slug || ! is_array( $entry ) ) {
			continue;
		}
		$requests[ $slug ] = extrachill_events_normalize_guest_digest_request( $entry );
	}

	return $requests;
}

/**
 * Count pending (requested, not yet confirmed) guest digest requests per city.
 *
 * Walks only the accounts carrying the request ledger meta, network-wide,
 * and normalizes each through extrachill_events_get_guest_digest_requests().
 * Returns counts only.
 *
 * @return array<string,int> City slug => pending request count, slug-sorted.
 */
function extrachill_events_count_pending_guest_digest_requests(): array {
	if ( ! function_exists( 'get_users' ) ) {
		return array();
	}

	$user_ids = get_users(
		array(
			'blog_id'  => 0,
			'meta_key' => EXTRACHILL_EVENTS_GUEST_DIGEST_REQUESTS_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Bounded operator report over the request ledger.
			'fields'   => 'ID',
			'number'   => -1,
		)
	);

	$ledgers = array();
	foreach ( $user_ids as $user_id ) {
		$ledgers[] = extrachill_events_get_guest_digest_requests( (int) $user_id );
	}

	return extrachill_events_tally_pending_guest_digest_requests( $ledgers );
}

/**
 * Tally pending requests across normalized request ledgers.
 *
 * A request is pending when `requested_at` is set and `confirmed_at` is null.
 *
 * @param array<int, array<string, array<string, mixed>>> $ledgers Normalized per-account ledgers (see extrachill_events_get_guest_digest_requests()).
 * @return array<string,int> City slug => pending count, slug-sorted.
 */
function extrachill_events_tally_pending_guest_digest_requests( array $ledgers ): array {
	$pending = array();
	foreach ( $ledgers as $ledger ) {
		foreach ( $ledger as $slug => $entry ) {
			if ( null === ( $entry['requested_at'] ?? null ) || null !== ( $entry['confirmed_at'] ?? null ) ) {
				continue;
			}
			$slug             = (string) $slug;
			$pending[ $slug ] = ( $pending[ $slug ] ?? 0 ) + 1;
		}
	}
	ksort( $pending, SORT_STRING );

	return $pending;
}

/**
 * Network-wide Local Scene digest demand summary (counts only).
 *
 * Backs the extrachill/local-scene-digest-subscriber-summary ability (read by
 * `platform health`) and uses the same readers as extrachill/market-report.
 * `total_subscribers` sums each city's confirmed subscribers, so one account
 * subscribed to two cities counts once per city.
 *
 * @return array{total_subscribers:int,cities:int,pending_guest_requests:int}
 */
function extrachill_events_local_scene_digest_subscriber_summary(): array {
	$counts  = extrachill_events_digest_subscriber_counts( 'location' );
	$pending = extrachill_events_count_pending_guest_digest_requests();

	return array(
		'total_subscribers'      => (int) array_sum( $counts['total'] ),
		'cities'                 => count( $counts['total'] ),
		'pending_guest_requests' => (int) array_sum( $pending ),
	);
}

/**
 * Persist requests, keeping the newest EXTRACHILL_EVENTS_GUEST_DIGEST_REQUESTS_MAX.
 *
 * @param int   $user_id  User ID.
 * @param array $requests Slug-keyed request map.
 */
function extrachill_events_save_guest_digest_requests( int $user_id, array $requests ): void {
	if ( count( $requests ) > EXTRACHILL_EVENTS_GUEST_DIGEST_REQUESTS_MAX ) {
		uasort(
			$requests,
			static function ( array $a, array $b ): int {
				return ( $b['requested_at'] ?? $b['confirmed_at'] ?? 0 ) <=> ( $a['requested_at'] ?? $a['confirmed_at'] ?? 0 );
			}
		);
		$requests = array_slice( $requests, 0, EXTRACHILL_EVENTS_GUEST_DIGEST_REQUESTS_MAX, true );
	}

	update_user_meta( $user_id, EXTRACHILL_EVENTS_GUEST_DIGEST_REQUESTS_META, $requests );
}

/**
 * Record that this account asked for a city's digest. Idempotent: a repeat
 * request for a city already on record changes nothing, so `requested_at`
 * stays the first ask. Does not subscribe or touch the Local Scene.
 *
 * @param int    $user_id User ID.
 * @param string $slug    City slug.
 */
function extrachill_events_record_guest_digest_request( int $user_id, string $slug ): void {
	$slug     = sanitize_title( $slug );
	$requests = extrachill_events_get_guest_digest_requests( $user_id );
	if ( '' === $slug || $user_id <= 0 || isset( $requests[ $slug ] ) ) {
		return;
	}

	$requests[ $slug ] = extrachill_events_normalize_guest_digest_request( array( 'requested_at' => time() ) );
	extrachill_events_save_guest_digest_requests( $user_id, $requests );
}

/**
 * Mark a city's request confirmed. Kept (not cleared) so the per-city
 * request→confirm funnel survives. A confirm with no request on record
 * (link minted before requests were recorded) is stored with a null
 * `requested_at`.
 *
 * @param int    $user_id User ID.
 * @param string $slug    City slug.
 */
function extrachill_events_mark_guest_digest_request_confirmed( int $user_id, string $slug ): void {
	$slug     = sanitize_title( $slug );
	$requests = extrachill_events_get_guest_digest_requests( $user_id );
	if ( '' === $slug || $user_id <= 0 || null !== ( $requests[ $slug ]['confirmed_at'] ?? null ) ) {
		return;
	}

	$requests[ $slug ]                 = $requests[ $slug ] ?? extrachill_events_normalize_guest_digest_request( array() );
	$requests[ $slug ]['confirmed_at'] = time();
	extrachill_events_save_guest_digest_requests( $user_id, $requests );
}

/**
 * Record a confirm email's queue result on its request entry.
 *
 * Only updates an entry already on record; a send never creates one.
 *
 * @param int                  $user_id User ID.
 * @param string               $slug    City slug.
 * @param array<string, mixed> $result  `ec_send_email_queued()` result.
 */
function extrachill_events_record_guest_digest_queue_result( int $user_id, string $slug, array $result ): void {
	$slug = sanitize_title( $slug );
	for ( $attempt = 0; $attempt < 5; ++$attempt ) {
		$stored = extrachill_events_read_guest_digest_ledger_for_update( $user_id );
		if ( ! is_array( $stored[ $slug ] ?? null ) ) {
			return;
		}

		$entry = extrachill_events_normalize_guest_digest_request( $stored[ $slug ] );
		if ( true === ( $result['success'] ?? false ) ) {
			$action_id                = (int) ( $result['action_id'] ?? 0 );
			$entry['email_status']    = 'queued';
			$entry['email_queued_at'] = time();
			$entry['email_action_id'] = $action_id > 0 ? $action_id : null;
			$entry['email_error']     = null;
			$entry['email_sent_at']   = null;
			$entry['sends']           = (int) $entry['sends'] + 1;
		} else {
			$error                    = (string) ( $result['error_code'] ?? '' );
			$entry['email_status']    = 'failed';
			$entry['email_action_id'] = null;
			$entry['email_error']     = '' !== $error ? $error : ( '' !== (string) ( $result['error'] ?? '' ) ? (string) $result['error'] : 'not_queued' );
		}

		$updated          = $stored;
		$updated[ $slug ] = $entry;
		if ( $updated === $stored || update_user_meta( $user_id, EXTRACHILL_EVENTS_GUEST_DIGEST_REQUESTS_META, wp_slash( $updated ), $stored ) ) {
			return;
		}
	}
}

/**
 * Flip a request entry to its terminal send result.
 *
 * Data Machine fires `datamachine_queued_email_result` once a queued send
 * succeeds or permanently fails, only for sends that carried a non-empty
 * `correlation` (data-machine#4297). Until Data Machine ships that action,
 * this listener never runs. Correlations from other senders are ignored, and
 * a result for an older send (different action ID) never overwrites a newer
 * queue result.
 *
 * @hook datamachine_queued_email_result
 * @param string $status      `sent` or `failed`.
 * @param mixed  $correlation Correlation passed at queue time.
 * @param mixed  $meta        Result details (`action_id`, `error`, ...).
 */
function extrachill_events_handle_guest_digest_email_result( $status, $correlation = array(), $meta = array() ): void {
	$receipt = extrachill_analytics_ses_send_receipt();
	if ( ! is_array( $correlation ) || EXTRACHILL_EVENTS_GUEST_DIGEST_CORRELATION_PURPOSE !== ( $correlation['purpose'] ?? null ) || ! in_array( $status, array( 'sent', 'failed' ), true ) ) {
		return;
	}

	$user_id = (int) ( $correlation['user_id'] ?? 0 );
	$slug    = sanitize_title( (string) ( $correlation['slug'] ?? '' ) );
	if ( $user_id <= 0 || '' === $slug ) {
		return;
	}

	$meta      = is_array( $meta ) ? $meta : array();
	$action_id = (int) ( $meta['action_id'] ?? 0 );
	$tag       = null;
	$hash      = '';
	if ( 'sent' === $status && isset( $receipt['message_tag'], $correlation['confirm_token_hash'] ) ) {
		$user = get_userdata( $user_id );
		$hash = $user ? extrachill_analytics_email_recipient_hash( $user->user_email ) : '';
		// The last success could be unrelated (even mail to the same account).
		// Require the exact confirmation token that was queued with this send.
		if ( in_array( $hash, $receipt['recipient_hashes'], true ) && preg_match_all( '/[?&]token=([A-Za-z0-9_-]+\.[a-f0-9]{64})(?![A-Za-z0-9_-])/', html_entity_decode( $receipt['message'], ENT_QUOTES | ENT_HTML5 ), $tokens ) ) {
			foreach ( $tokens[1] as $token ) {
				if ( hash( 'sha256', $token ) === $correlation['confirm_token_hash'] ) {
					$tag = $receipt['message_tag'];
					break;
				}
			}
		}
	}

	for ( $attempt = 0; $attempt < 5; ++$attempt ) {
		$stored = extrachill_events_read_guest_digest_ledger_for_update( $user_id );
		if ( ! is_array( $stored[ $slug ] ?? null ) ) {
			return;
		}
		$entry = extrachill_events_normalize_guest_digest_request( $stored[ $slug ] );
		if ( $action_id > 0 && null !== $entry['email_action_id'] && $action_id !== $entry['email_action_id'] ) {
			return;
		}
		if ( 'sent' === $status ) {
			$new_send = 'sent' !== $entry['email_status'] || ( null !== $tag && $tag !== $entry['email_message_tag'] );
			if ( $new_send ) {
				if ( extrachill_events_digest_outcome_rank( $entry['email_outcome'], true === $entry['email_permanent_bounce'] ) < 3 ) {
					$entry['email_outcome']          = null;
					$entry['email_outcome_at']       = null;
					$entry['email_permanent_bounce'] = null;
				}
				$entry['email_message_tag'] = $tag;
				$entry['email_sent_at']     = time();
			}
			$entry['email_status'] = 'sent';
			$entry['email_error']  = null;
		} else {
			$error                 = (string) ( $meta['error_code'] ?? $meta['error'] ?? '' );
			$entry['email_status'] = 'failed';
			$entry['email_error']  = '' !== $error ? $error : 'send_failed';
		}

		$updated          = $stored;
		$updated[ $slug ] = $entry;
		if ( $updated === $stored || update_user_meta( $user_id, EXTRACHILL_EVENTS_GUEST_DIGEST_REQUESTS_META, wp_slash( $updated ), $stored ) ) {
			// Store the tag first, then replay. If SNS commits after this read,
			// its live listener instead sees the tag and applies the outcome.
			if ( null !== $tag ) {
				extrachill_analytics_ses_replay_outcomes( $tag, $hash, $user_id );
			}
			return;
		}
	}
}
add_action( 'datamachine_queued_email_result', 'extrachill_events_handle_guest_digest_email_result', 10, 3 );

/** Compare outcomes independently of the order SNS delivered them. */
function extrachill_events_digest_outcome_rank( ?string $outcome, bool $permanent ): int {
	return match ( $outcome ) {
		'complained' => 4,
		'bounced' => $permanent ? 3 : 1,
		'delivered' => 2,
		default => 0,
	};
}

/** Read through the metadata cache before a compare-and-swap or live SNS match. */
function extrachill_events_read_guest_digest_ledger_for_update( int $user_id ): array {
	wp_cache_delete( $user_id, 'user_meta' );
	$stored = get_user_meta( $user_id, EXTRACHILL_EVENTS_GUEST_DIGEST_REQUESTS_META, true );
	return is_array( $stored ) ? $stored : array();
}

/** Attribute a notification only to the exact tagged send and affected account. */
function extrachill_events_record_guest_digest_outcome( array $outcome, array $user_ids ): void {
	$tag       = $outcome['message_id'] ?? '';
	$time      = strtotime( (string) ( $outcome['outcome_at'] ?? '' ) );
	$kind      = $outcome['outcome'] ?? null;
	$permanent = 'bounced' === $kind && 'Permanent' === ( $outcome['bounce_type'] ?? null );
	$rank      = extrachill_events_digest_outcome_rank( $kind, $permanent );
	if ( '' === $tag || false === $time || ! $rank ) {
		return;
	}

	foreach ( $user_ids as $user_id ) {
		$user = get_userdata( $user_id );
		if ( ! $user || ! in_array( extrachill_analytics_email_recipient_hash( $user->user_email ), $outcome['recipient_hashes'] ?? array(), true ) ) {
			continue;
		}
		for ( $attempt = 0; $attempt < 5; ++$attempt ) {
			$stored  = extrachill_events_read_guest_digest_ledger_for_update( $user_id );
			$updated = $stored;
			foreach ( $stored as $slug => $entry ) {
				if ( ! is_array( $entry ) || ( $entry['email_message_tag'] ?? null ) !== $tag ) {
					continue;
				}
				$entry    = extrachill_events_normalize_guest_digest_request( $entry );
				$previous = extrachill_events_digest_outcome_rank( $entry['email_outcome'], true === $entry['email_permanent_bounce'] );
				if ( $rank < $previous || ( $rank === $previous && $time <= $entry['email_outcome_at'] ) ) {
					continue;
				}
				$updated[ $slug ]['email_outcome']          = $kind;
				$updated[ $slug ]['email_outcome_at']       = $time;
				$updated[ $slug ]['email_permanent_bounce'] = $permanent ? true : null;
			}
			if ( $updated === $stored || update_user_meta( $user_id, EXTRACHILL_EVENTS_GUEST_DIGEST_REQUESTS_META, wp_slash( $updated ), $stored ) ) {
				break;
			}
		}
	}
}
add_action( 'extrachill_analytics_email_outcome', 'extrachill_events_record_guest_digest_outcome', 10, 2 );

/**
 * Mask an address for operator output: first character and domain only.
 *
 * @param string $email Email address.
 * @return string
 */
function extrachill_events_mask_guest_digest_email( string $email ): string {
	$at = strrpos( $email, '@' );
	if ( false === $at || 0 === $at ) {
		return '' === $email ? '' : '***';
	}

	return substr( $email, 0, 1 ) . '***' . substr( $email, $at );
}

/**
 * List every guest digest request row for operators, emails masked.
 *
 * @param string $status pending|confirmed|all.
 * @return array<int, array<string, mixed>> Rows ordered newest request first.
 */
function extrachill_events_list_guest_digest_requests( string $status = 'all' ): array {
	$rows = array();
	foreach ( extrachill_events_guest_digest_request_user_ids() as $user_id ) {
		$user  = get_userdata( $user_id );
		$email = $user && isset( $user->user_email ) ? (string) $user->user_email : '';
		foreach ( extrachill_events_get_guest_digest_requests( $user_id ) as $slug => $entry ) {
			$row_status = null === $entry['confirmed_at'] ? 'pending' : 'confirmed';
			if ( 'all' !== $status && $status !== $row_status ) {
				continue;
			}
			$rows[] = array_merge(
				array(
					'user_id' => $user_id,
					'email'   => extrachill_events_mask_guest_digest_email( $email ),
					'slug'    => (string) $slug,
					'status'  => $row_status,
				),
				$entry
			);
		}
	}

	usort(
		$rows,
		static function ( array $a, array $b ): int {
			return ( $b['requested_at'] ?? 0 ) <=> ( $a['requested_at'] ?? 0 );
		}
	);

	return $rows;
}

/**
 * Accounts carrying a guest digest request record, network-wide.
 *
 * @return int[]
 */
function extrachill_events_guest_digest_request_user_ids(): array {
	$ids = get_users(
		array(
			'blog_id'      => 0,
			'meta_key'     => EXTRACHILL_EVENTS_GUEST_DIGEST_REQUESTS_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Operator read and daily sweep only.
			'meta_compare' => 'EXISTS',
			'fields'       => 'ID',
			'number'       => 5000,
		)
	);

	return array_map( 'intval', $ids );
}

/**
 * Oldest request (seconds) still worth a reminder.
 *
 * @return int
 */
function extrachill_events_guest_digest_reminder_max_age(): int {
	/**
	 * Filters how old an unconfirmed request may be and still get the reminder.
	 *
	 * @param int $max_age Default 30 days.
	 */
	return max( 0, (int) apply_filters( 'extrachill_events_guest_digest_reminder_max_age', 30 * 86400 ) );
}

/**
 * Whether a request entry falls inside the reminder window.
 *
 * Unconfirmed and requested more than 24h but less than the max age ago.
 * Whether the account may be reminded at all is decided separately
 * (extrachill_events_guest_digest_reminder_blocked()).
 *
 * @param array<string, mixed> $entry Normalized entry.
 * @param int                  $now   Current timestamp.
 * @return bool
 */
function extrachill_events_guest_digest_reminder_due( array $entry, int $now ): bool {
	if ( null !== $entry['confirmed_at'] || null !== $entry['reminded_at'] || null === $entry['requested_at'] ) {
		return false;
	}

	$age = $now - $entry['requested_at'];
	return $age > EXTRACHILL_EVENTS_GUEST_DIGEST_REMINDER_MIN_AGE && $age < extrachill_events_guest_digest_reminder_max_age();
}

/**
 * When the account got its one reminder, or null if it never did.
 *
 * @param int $user_id User ID.
 * @return int|null
 */
function extrachill_events_guest_digest_account_reminded_at( int $user_id ): ?int {
	if ( $user_id <= 0 ) {
		return null;
	}

	$stored = get_user_meta( $user_id, EXTRACHILL_EVENTS_GUEST_DIGEST_REMINDED_META, true );
	return is_numeric( $stored ) && (int) $stored > 0 ? (int) $stored : null;
}

/**
 * Whether the account already receives any Local Scene city digest.
 *
 * Reads the account's entity subscriptions from extrachill-users; when that
 * listing errors, checks every requested city one by one.
 *
 * @param int                                 $user_id  User ID.
 * @param array<string, array<string, mixed>> $requests Slug-keyed request map.
 * @return bool
 */
function extrachill_events_guest_digest_subscribed_to_any_city( int $user_id, array $requests ): bool {
	if ( ! function_exists( 'extrachill_events_digest_scope' ) ) {
		return false;
	}

	$definition = extrachill_events_digest_scope( 'location' );

	$page = 1;
	do {
		$listing = extrachill_users_list_entity_subscriptions( $user_id, $page, 100 );
		if ( ! is_array( $listing ) ) {
			break;
		}
		foreach ( (array) ( $listing['subscriptions'] ?? array() ) as $subscription ) {
			if ( is_array( $subscription ) && ( $subscription['entity_type'] ?? null ) === $definition['entity'] && ( $subscription['taxonomy'] ?? null ) === $definition['taxonomy'] ) {
				return true;
			}
		}
		++$page;
	} while ( $page <= (int) ( $listing['total_pages'] ?? 0 ) );

	if ( is_array( $listing ) ) {
		return false;
	}

	foreach ( array_keys( $requests ) as $slug ) {
		$status = extrachill_users_entity_subscription_status( $user_id, $definition['entity'], $definition['taxonomy'], (string) $slug );
		if ( is_array( $status ) && ! empty( $status['subscribed'] ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Why an account may never get the reminder, or null when it may.
 *
 * The reminder is capped at one per person, ever (#2268). An account is out
 * once it has been reminded (account meta, or a legacy per-city stamp), has
 * confirmed any city, already gets any Local Scene digest, had any confirm
 * send fail, or has an unusable or typo-domain address. Permanent bounces
 * and complaints also disqualify the account.
 *
 * @param int                                 $user_id  User ID.
 * @param string                              $email    Account email.
 * @param array<string, array<string, mixed>> $requests Slug-keyed request map.
 * @return string|null `reminded`, `confirmed`, `failed`, `suppressed`, `email` or `subscribed`.
 */
function extrachill_events_guest_digest_reminder_blocked( int $user_id, string $email, array $requests ): ?string {
	if ( null !== extrachill_events_guest_digest_account_reminded_at( $user_id ) ) {
		return 'reminded';
	}

	foreach ( $requests as $entry ) {
		if ( null !== $entry['reminded_at'] ) {
			return 'reminded';
		}
		if ( null !== $entry['confirmed_at'] ) {
			return 'confirmed';
		}
		if ( 'failed' === $entry['email_status'] ) {
			return 'failed';
		}
		if ( 'complained' === ( $entry['email_outcome'] ?? null ) || true === ( $entry['email_permanent_bounce'] ?? null ) ) {
			return 'suppressed';
		}
	}

	if ( '' === $email || ! is_email( $email ) || null !== ec_users_suggest_email_typo( $email ) ) {
		return 'email';
	}

	return extrachill_events_guest_digest_subscribed_to_any_city( $user_id, $requests ) ? 'subscribed' : null;
}

/**
 * The one city request a reminder would be about: the most recent
 * unconfirmed request inside the reminder window.
 *
 * @param array<string, array<string, mixed>> $requests Slug-keyed request map.
 * @param int                                 $now      Current timestamp.
 * @return string|null City slug.
 */
function extrachill_events_guest_digest_reminder_pick( array $requests, int $now ): ?string {
	$pick   = null;
	$newest = 0;
	foreach ( $requests as $slug => $entry ) {
		if ( extrachill_events_guest_digest_reminder_due( $entry, $now ) && (int) $entry['requested_at'] > $newest ) {
			$pick   = (string) $slug;
			$newest = (int) $entry['requested_at'];
		}
	}

	return $pick;
}

/**
 * Send the one-time reminder: at most one per account, ever.
 *
 * Per account, the sweep picks the most recent unconfirmed city request
 * requested more than 24h and less than the filterable max age ago, and
 * sends one reminder for it, however many cities were asked for. Accounts
 * blocked by extrachill_events_guest_digest_reminder_blocked() get nothing.
 * The account-level `_ec_local_scene_digest_reminded_at` is stamped before
 * the send, so no later sweep or later request ever reminds again; the
 * reminded city's entry also records `reminded_at` for operators.
 *
 * @param int|null $now   Current timestamp.
 * @param int|null $batch Maximum reminders per run.
 * @return array{reminded:int,skipped:int} Skipped counts accounts with a due
 *                                         request that a guard blocked; accounts
 *                                         already reminded are not counted.
 */
function extrachill_events_run_guest_digest_reminder_sweep( ?int $now = null, ?int $batch = null ): array {
	$now      = $now ?? time();
	$batch    = max( 0, $batch ?? (int) apply_filters( 'extrachill_events_guest_digest_reminder_batch', EXTRACHILL_EVENTS_GUEST_DIGEST_REMINDER_BATCH ) );
	$reminded = 0;
	$skipped  = 0;

	foreach ( extrachill_events_guest_digest_request_user_ids() as $user_id ) {
		if ( $reminded >= $batch ) {
			break;
		}

		$requests = extrachill_events_get_guest_digest_requests( $user_id );
		$slug     = extrachill_events_guest_digest_reminder_pick( $requests, $now );
		if ( null === $slug ) {
			continue;
		}

		$user    = get_userdata( $user_id );
		$email   = $user && isset( $user->user_email ) ? (string) $user->user_email : '';
		$blocked = extrachill_events_guest_digest_reminder_blocked( $user_id, $email, $requests );
		if ( 'reminded' === $blocked ) {
			continue;
		}

		$term = extrachill_events_guest_digest_city( $slug );
		if ( null !== $blocked || null === $term ) {
			++$skipped;
			continue;
		}

		// Stamp first: a crash after this point can never cause a second reminder.
		update_user_meta( $user_id, EXTRACHILL_EVENTS_GUEST_DIGEST_REMINDED_META, $now );
		$requests[ $slug ]['reminded_at'] = $now;
		extrachill_events_save_guest_digest_requests( $user_id, $requests );

		extrachill_events_send_guest_digest_confirm_email( $user_id, $email, $term, '', 'location', false, true );
		++$reminded;
	}

	return compact( 'reminded', 'skipped' );
}

/**
 * Action Scheduler entry point for the daily reminder sweep.
 *
 * @hook extrachill_events_guest_digest_reminder_sweep
 */
function extrachill_events_guest_digest_reminder_sweep_action(): void {
	extrachill_events_run_guest_digest_reminder_sweep();
}
add_action( EXTRACHILL_EVENTS_GUEST_DIGEST_REMINDER_HOOK, 'extrachill_events_guest_digest_reminder_sweep_action' );

/**
 * Ensure the daily reminder sweep is scheduled, through the shared gate.
 *
 * @hook init
 */
function extrachill_events_guest_digest_ensure_reminder_schedule(): void {
	if ( ! class_exists( '\\ExtraChillEvents\\Core\\RecurringScheduleGate' ) || ! function_exists( 'as_schedule_recurring_action' ) ) {
		return;
	}

	\ExtraChillEvents\Core\RecurringScheduleGate::ensure(
		EXTRACHILL_EVENTS_GUEST_DIGEST_REMINDER_HOOK,
		EXTRACHILL_EVENTS_GUEST_DIGEST_REMINDER_GROUP,
		static function (): int {
			return (int) as_schedule_recurring_action(
				time() + EXTRACHILL_EVENTS_GUEST_DIGEST_REMINDER_INTERVAL,
				EXTRACHILL_EVENTS_GUEST_DIGEST_REMINDER_INTERVAL,
				EXTRACHILL_EVENTS_GUEST_DIGEST_REMINDER_HOOK,
				array(),
				EXTRACHILL_EVENTS_GUEST_DIGEST_REMINDER_GROUP
			);
		}
	);
}
add_action( 'init', 'extrachill_events_guest_digest_ensure_reminder_schedule' );

/**
 * Register the guest digest request privacy exporter.
 *
 * @hook wp_privacy_personal_data_exporters
 * @param array $exporters Exporters.
 * @return array
 */
function extrachill_events_register_guest_digest_privacy_exporter( array $exporters ): array {
	$exporters['extrachill-events-guest-digest-requests'] = array(
		'exporter_friendly_name' => __( 'Extra Chill weekly email requests', 'extrachill-events' ),
		'callback'               => 'extrachill_events_export_guest_digest_requests',
	);
	return $exporters;
}
add_filter( 'wp_privacy_personal_data_exporters', 'extrachill_events_register_guest_digest_privacy_exporter' );

/**
 * Register the guest digest request privacy eraser.
 *
 * @hook wp_privacy_personal_data_erasers
 * @param array $erasers Erasers.
 * @return array
 */
function extrachill_events_register_guest_digest_privacy_eraser( array $erasers ): array {
	$erasers['extrachill-events-guest-digest-requests'] = array(
		'eraser_friendly_name' => __( 'Extra Chill weekly email requests', 'extrachill-events' ),
		'callback'             => 'extrachill_events_erase_guest_digest_requests',
	);
	return $erasers;
}
add_filter( 'wp_privacy_personal_data_erasers', 'extrachill_events_register_guest_digest_privacy_eraser' );

/**
 * Core privacy exporter callback.
 *
 * @param string $email_address Email address.
 * @param int    $page          Page (single page).
 * @return array{data:array,done:bool}
 */
function extrachill_events_export_guest_digest_requests( string $email_address, int $page = 1 ): array {
	unset( $page );
	$user = get_user_by( 'email', $email_address );
	$data = array();
	if ( $user ) {
		$reminded_at = extrachill_events_guest_digest_account_reminded_at( (int) $user->ID );
		if ( null !== $reminded_at ) {
			$data[] = array(
				'group_id'    => 'extrachill-events-guest-digest-requests',
				'group_label' => __( 'Weekly email requests', 'extrachill-events' ),
				'item_id'     => 'guest-digest-reminder',
				'data'        => array(
					array(
						'name'  => __( 'Confirmation reminder sent', 'extrachill-events' ),
						'value' => gmdate( 'c', $reminded_at ),
					),
				),
			);
		}
		foreach ( extrachill_events_get_guest_digest_requests( (int) $user->ID ) as $slug => $entry ) {
			$data[] = array(
				'group_id'    => 'extrachill-events-guest-digest-requests',
				'group_label' => __( 'Weekly email requests', 'extrachill-events' ),
				'item_id'     => 'guest-digest-request-' . $slug,
				'data'        => array(
					array(
						'name'  => __( 'City', 'extrachill-events' ),
						'value' => $slug,
					),
					array(
						'name'  => __( 'Requested', 'extrachill-events' ),
						'value' => null === $entry['requested_at'] ? '' : gmdate( 'c', $entry['requested_at'] ),
					),
					array(
						'name'  => __( 'Confirmed', 'extrachill-events' ),
						'value' => null === $entry['confirmed_at'] ? '' : gmdate( 'c', $entry['confirmed_at'] ),
					),
					array(
						'name'  => __( 'Confirmation email status', 'extrachill-events' ),
						'value' => (string) $entry['email_status'],
					),
					array(
						'name'  => __( 'Confirmation email queued', 'extrachill-events' ),
						'value' => null === $entry['email_queued_at'] ? '' : gmdate( 'c', $entry['email_queued_at'] ),
					),
					array(
						'name'  => __( 'Confirmation email reference', 'extrachill-events' ),
						'value' => null === $entry['email_action_id'] ? '' : (string) $entry['email_action_id'],
					),
					array(
						'name'  => __( 'Confirmation email error', 'extrachill-events' ),
						'value' => (string) $entry['email_error'],
					),
					array(
						'name'  => __( 'Confirmation email sent', 'extrachill-events' ),
						'value' => null === $entry['email_sent_at'] ? '' : gmdate( 'c', $entry['email_sent_at'] ),
					),
					array(
						'name'  => __( 'Confirmation email message tag', 'extrachill-events' ),
						'value' => (string) $entry['email_message_tag'],
					),
					array(
						'name'  => __( 'Receiving server outcome', 'extrachill-events' ),
						'value' => (string) $entry['email_outcome'],
					),
					array(
						'name'  => __( 'Receiving server outcome recorded at', 'extrachill-events' ),
						'value' => null === $entry['email_outcome_at'] ? '' : gmdate( 'c', $entry['email_outcome_at'] ),
					),
					array(
						'name'  => __( 'Permanent bounce', 'extrachill-events' ),
						'value' => true === $entry['email_permanent_bounce'] ? __( 'Yes', 'extrachill-events' ) : '',
					),
					array(
						'name'  => __( 'Confirmation emails queued', 'extrachill-events' ),
						'value' => null === $entry['sends'] ? '' : (string) $entry['sends'],
					),
					array(
						'name'  => __( 'Reminder sent', 'extrachill-events' ),
						'value' => null === $entry['reminded_at'] ? '' : gmdate( 'c', $entry['reminded_at'] ),
					),
				),
			);
		}
	}

	return array(
		'data' => $data,
		'done' => true,
	);
}

/**
 * Core privacy eraser callback.
 *
 * @param string $email_address Email address.
 * @param int    $page          Page (single page).
 * @return array{items_removed:bool,items_retained:bool,messages:array,done:bool}
 */
function extrachill_events_erase_guest_digest_requests( string $email_address, int $page = 1 ): array {
	unset( $page );
	$user    = get_user_by( 'email', $email_address );
	$removed = false;
	if ( $user && array() !== extrachill_events_get_guest_digest_requests( (int) $user->ID ) ) {
		$removed = (bool) delete_user_meta( (int) $user->ID, EXTRACHILL_EVENTS_GUEST_DIGEST_REQUESTS_META );
	}
	if ( $user && null !== extrachill_events_guest_digest_account_reminded_at( (int) $user->ID ) ) {
		$removed = (bool) delete_user_meta( (int) $user->ID, EXTRACHILL_EVENTS_GUEST_DIGEST_REMINDED_META ) || $removed;
	}

	return array(
		'items_removed'  => $removed,
		'items_retained' => false,
		'messages'       => array(),
		'done'           => true,
	);
}

/**
 * Mint the signed confirm link, landing on the city's calendar.
 *
 * Venue confirm links add a `scope: venue` claim and land on the venue page.
 *
 * @param int      $user_id    User ID.
 * @param WP_Term  $term       City (or venue) term.
 * @param int|null $expires    Optional expiry timestamp.
 * @param string   $scope      location|venue.
 * @param string   $send_nonce Opaque identifier unique to this queued email.
 * @return string
 */
function extrachill_events_guest_digest_confirm_url( int $user_id, WP_Term $term, ?int $expires = null, string $scope = 'location', string $send_nonce = '' ): string {
	$expires = $expires ?? ( time() + EXTRACHILL_EVENTS_GUEST_DIGEST_CONFIRM_TTL );
	$base    = get_term_link( $term );
	$base    = is_wp_error( $base ) ? home_url( '/' ) : (string) $base;
	$claims  = array(
		'user_id' => $user_id,
		'slug'    => $term->slug,
	);
	if ( 'venue' === extrachill_events_normalize_digest_scope( $scope ) ) {
		$claims['scope'] = 'venue';
	}
	if ( '' !== $send_nonce ) {
		$claims['send_nonce'] = $send_nonce;
	}

	return extrachill_events_local_scene_digest_add_query_args(
		$base,
		array(
			EXTRACHILL_EVENTS_GUEST_DIGEST_QUERY_VAR => 1,
			'token'                                  => extrachill_sign(
				'events.guest_digest_confirm',
				$claims,
				max( 1, min( EXTRACHILL_EVENTS_GUEST_DIGEST_CONFIRM_TTL, $expires - time() ) )
			),
		)
	);
}

/**
 * Verify a confirm link's parameters. Does not change anything.
 *
 * @param array    $params Confirm link parameters (`token`).
 * @param int|null $now    Verification time; defaults to now.
 * @return array{user_id:int,term:WP_Term,scope:string,token:string}|WP_Error
 */
function extrachill_events_verify_guest_digest_confirm( array $params, ?int $now = null ) {
	$token  = is_string( $params['token'] ?? null ) ? $params['token'] : '';
	$claims = extrachill_verify( 'events.guest_digest_confirm', $token, $now );
	if ( null !== $claims ) {
		$user_id   = (int) ( $claims['user_id'] ?? 0 );
		$slug      = sanitize_title( (string) ( $claims['slug'] ?? '' ) );
		$raw_scope = (string) ( $claims['scope'] ?? 'location' );
		$scope     = extrachill_events_normalize_digest_scope( $raw_scope );
		$term      = $scope === $raw_scope ? extrachill_events_guest_digest_term( $slug, $scope ) : null;
		if ( $user_id > 0 && null !== $term && get_userdata( $user_id ) ) {
			return compact( 'user_id', 'term', 'token', 'scope' );
		}
	}
	return new WP_Error( 'invalid_guest_digest_confirm', __( 'This confirmation link is invalid or expired.', 'extrachill-events' ), array( 'status' => 403 ) );
}

/**
 * Record a confirmed guest subscription.
 *
 * @param array $params Confirm link parameters.
 * @return array{subscribed:bool,term:WP_Term}|WP_Error
 */
function extrachill_events_confirm_guest_digest( array $params ) {
	$verified = extrachill_events_verify_guest_digest_confirm( $params );
	if ( is_wp_error( $verified ) ) {
		return $verified;
	}

	$user_id    = $verified['user_id'];
	$term       = $verified['term'];
	$definition = extrachill_events_digest_scope( $verified['scope'] );

	extrachill_events_digest_subscription_context(
		array(
			'surface' => 'email_confirm',
			'via'     => 'guest',
		)
	);

	$result = extrachill_users_subscribe_to_entity( $user_id, $definition['entity'], $definition['taxonomy'], $term->slug );
	if ( is_wp_error( $result ) || empty( $result['subscribed'] ) ) {
		return new WP_Error( 'guest_digest_failed', __( 'Something went wrong. Try again.', 'extrachill-events' ), array( 'status' => 500 ) );
	}

	ec_users_complete_email_registration( $user_id );

	// Venue show updates never touch the city request ledger or the Local Scene.
	if ( 'venue' === $definition['scope'] ) {
		return array(
			'subscribed' => true,
			'term'       => $term,
			'scope'      => 'venue',
		);
	}

	extrachill_events_mark_guest_digest_request_confirmed( $user_id, $term->slug );

	// Save the city as the account's Local Scene only when it has none.
	if ( null === extrachill_users_get_local_scene( $user_id ) ) {
		extrachill_users_set_local_scene( $user_id, $term->slug );
	}

	return array(
		'subscribed' => true,
		'term'       => $term,
	);
}

/**
 * Build the confirmation email body.
 *
 * @param WP_Term $term        City.
 * @param string  $confirm_url Signed confirm link.
 * @param string  $claim_url   Optional set-password link for an unclaimed account.
 * @param string  $scope       location|venue.
 * @param bool    $eventbrite_import Whether the request came from an Eventbrite import.
 * @param bool    $reminder    Whether this is the one-time reminder.
 * @return string
 */
function extrachill_events_render_guest_digest_email_body( WP_Term $term, string $confirm_url, string $claim_url = '', string $scope = 'location', bool $eventbrite_import = false, bool $reminder = false ): string {
	$intro = 'venue' === extrachill_events_normalize_digest_scope( $scope )
		/* translators: %s: Venue name. */
		? esc_html__( "Confirm and we'll email you once a week when %s has shows coming up.", 'extrachill-events' )
		/* translators: %s: City name. */
		: esc_html__( "Confirm and we'll send you upcoming shows in %s once a week.", 'extrachill-events' );
	if ( $eventbrite_import && 'venue' === $scope ) {
		/* translators: %s: Venue name. */
		$intro = esc_html__( 'You bought tickets at %s on Eventbrite; confirm to keep getting show updates here.', 'extrachill-events' );
	}
	$html  = '<p>' . sprintf( $intro, esc_html( $term->name ) ) . '</p>';
	$html .= '<p><a href="' . esc_url( $confirm_url ) . '">' . esc_html__( 'Confirm the weekly email', 'extrachill-events' ) . '</a></p>';
	$html .= $reminder
		? '<p>' . esc_html__( "Ignore this and we won't email you again.", 'extrachill-events' ) . '</p>'
		: '<p>' . esc_html__( "Didn't ask for this? Ignore this email and nothing happens.", 'extrachill-events' ) . '</p>';

	if ( '' !== $claim_url ) {
		$html .= '<hr><p>' . esc_html__( 'We made you an Extra Chill account with this email. Set a password any time to save shows and RSVP faster:', 'extrachill-events' ) . '</p>';
		$html .= '<p><a href="' . esc_url( $claim_url ) . '">' . esc_html__( 'Set your password', 'extrachill-events' ) . '</a></p>';
	}

	return $html;
}

/**
 * Queue the one confirmation email.
 *
 * @param int     $user_id   User ID.
 * @param string  $email     Recipient.
 * @param WP_Term $term      City.
 * @param string  $claim_url Optional set-password link.
 * @param string  $scope     location|venue.
 * @param bool    $eventbrite_import Whether the request came from an Eventbrite import.
 * @param bool    $reminder  Whether this is the one-time reminder (distinct subject).
 * @return bool Whether the send was queued.
 */
function extrachill_events_send_guest_digest_confirm_email( int $user_id, string $email, WP_Term $term, string $claim_url = '', string $scope = 'location', bool $eventbrite_import = false, bool $reminder = false ): bool {
	$scope       = extrachill_events_normalize_digest_scope( $scope );
	$is_venue    = 'venue' === $scope;
	$send_nonce  = ! $is_venue && '' !== extrachill_analytics_ses_configuration_set() ? bin2hex( random_bytes( 16 ) ) : '';
	$confirm_url = extrachill_events_guest_digest_confirm_url( $user_id, $term, null, $scope, $send_nonce );
	if ( $is_venue ) {
		/* translators: %s: Venue name. */
		$subject = sprintf( __( 'Confirm to get %s show updates', 'extrachill-events' ), $term->name );
		/* translators: %s: Venue name. */
		$preheader = sprintf( __( 'Tap Confirm to get show updates from %s.', 'extrachill-events' ), $term->name );
	} else {
		$subject = $reminder
			/* translators: %s: City name. */
			? sprintf( __( "Still want this week's shows in %s?", 'extrachill-events' ), $term->name )
			/* translators: %s: City name. */
			: sprintf( __( "Confirm to get this week's shows in %s", 'extrachill-events' ), $term->name );
		/* translators: %s: City name. */
		$preheader = sprintf( __( "Tap Confirm to start getting this week's shows in %s.", 'extrachill-events' ), $term->name );
	}

	$args = array(
		'to'        => $email,
		'subject'   => $subject,
		'from_name' => 'Extra Chill Events',
		// A double opt-in confirm is transactional mail.
		'template'  => 'extrachill/minimal',
		'context'   => array(
			'preheader' => $preheader,
			'body_html' => extrachill_events_render_guest_digest_email_body( $term, $confirm_url, $claim_url, $scope, $eventbrite_import, $reminder && ! $is_venue ),
			'cta_url'   => $confirm_url,
			'cta_label' => __( 'Confirm', 'extrachill-events' ),
		),
	);
	if ( ! $is_venue ) {
		// Core ability validation (rest_validate_value_from_schema) only rejects
		// undeclared properties when the schema sets additionalProperties:false,
		// which datamachine/send-email-queued does not, so this is safe before
		// Data Machine declares `correlation` (data-machine#4297).
		$args['correlation'] = array(
			'purpose' => EXTRACHILL_EVENTS_GUEST_DIGEST_CORRELATION_PURPOSE,
			'user_id' => $user_id,
			'slug'    => $term->slug,
		);
		if ( '' !== $send_nonce ) {
			wp_parse_str( (string) wp_parse_url( $confirm_url, PHP_URL_QUERY ), $confirm_params );
			if ( isset( $confirm_params['token'] ) && is_string( $confirm_params['token'] ) ) {
				$args['correlation']['confirm_token_hash'] = hash( 'sha256', $confirm_params['token'] );
			}
		}
	}

	$result = ec_send_email_queued( $args );

	if ( ! $is_venue ) {
		extrachill_events_record_guest_digest_queue_result( $user_id, $term->slug, $result );
	}

	$queued = true === ( $result['success'] ?? false );
	if ( ! $queued ) {
		do_action(
			'datamachine_log',
			'error',
			'Local Scene digest confirmation email was not queued',
			array(
				'user_id'    => $user_id,
				'error_code' => (string) ( $result['error_code'] ?? '' ),
			)
		);
	}

	return $queued;
}

/**
 * Handle a confirm link: GET shows one button (link scanners never
 * subscribe anyone), POST records the subscription.
 *
 * @hook template_redirect
 */
function extrachill_events_handle_guest_digest_confirm(): void {
	// phpcs:disable WordPress.Security.NonceVerification -- The signed token is the authorization; there is no session to bind a nonce to.
	$source = 'POST' === ( isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( (string) wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '' ) ? $_POST : $_GET;
	if ( empty( $source[ EXTRACHILL_EVENTS_GUEST_DIGEST_QUERY_VAR ] ) ) {
		return;
	}

	$params  = array(
		'token' => isset( $source['token'] ) && is_scalar( $source['token'] ) ? sanitize_text_field( (string) wp_unslash( $source['token'] ) ) : '',
	);
	$is_post = $source === $_POST;
	// phpcs:enable WordPress.Security.NonceVerification

	$page = extrachill_events_guest_digest_confirm_page( $params, $is_post );
	extrachill_events_render_local_scene_digest_unsubscribe_page( $page['title'], $page['message'], $page['action_html'], $page['page_assets'] );
}
add_action( 'template_redirect', 'extrachill_events_handle_guest_digest_confirm', 1 );

/**
 * Decide what a confirm link request shows, subscribing only on POST.
 *
 * The GET page is the one a person lands on from the email, so it opts in to
 * standalone page assets: Extra Chill Analytics loads its view tracker there,
 * which mints the first-party `ec_vid` visitor cookie in the browser. The
 * button's POST then carries that cookie, so the visitor classifier can count
 * the `local_scene_digest_subscribed` event as a person instead of a bot.
 * Scanners that only GET still never subscribe anyone.
 *
 * @param array $params  Confirm link parameters (`token`).
 * @param bool  $is_post Whether the request is the button's POST.
 * @return array{title:string,message:string,action_html:string,page_assets:bool}
 */
function extrachill_events_guest_digest_confirm_page( array $params, bool $is_post ): array {
	$page = array(
		'title'       => __( 'Confirmation link invalid', 'extrachill-events' ),
		'message'     => __( 'This link is invalid or has expired. Ask for the weekly email again from any city calendar.', 'extrachill-events' ),
		'action_html' => '',
		'page_assets' => false,
	);

	$verified = extrachill_events_verify_guest_digest_confirm( $params );
	if ( is_wp_error( $verified ) ) {
		return $page;
	}

	$term     = $verified['term'];
	$is_venue = 'venue' === $verified['scope'];
	if ( ! $is_post ) {
		return array(
			'title'       => $is_venue
				/* translators: %s: Venue name. */
				? sprintf( __( 'Get %s show updates?', 'extrachill-events' ), $term->name )
				/* translators: %s: City name. */
				: sprintf( __( "Get this week's shows in %s?", 'extrachill-events' ), $term->name ),
			'message'     => __( 'One email a week. Unsubscribe from any email.', 'extrachill-events' ),
			'action_html' => extrachill_events_build_guest_digest_confirm_form( $params ),
			'page_assets' => true,
		);
	}

	$result = extrachill_events_confirm_guest_digest( $params );
	if ( is_wp_error( $result ) ) {
		$page['title']   = __( 'Something went wrong', 'extrachill-events' );
		$page['message'] = __( 'Your subscription could not be saved. Open the link from your email again to retry.', 'extrachill-events' );
		return $page;
	}

	$calendar = get_term_link( $term );
	return array(
		'title'       => __( "You're in", 'extrachill-events' ),
		'message'     => $is_venue
			/* translators: %s: Venue name. */
			? sprintf( __( 'Upcoming shows at %s will land in your inbox once a week.', 'extrachill-events' ), $term->name )
			/* translators: %s: City name. */
			: sprintf( __( 'Upcoming shows in %s will land in your inbox once a week.', 'extrachill-events' ), $term->name ),
		'action_html' => is_wp_error( $calendar ) ? '' : '<form><a href="' . esc_url( (string) $calendar ) . '">' . esc_html__( 'See the calendar', 'extrachill-events' ) . '</a></form>',
		'page_assets' => false,
	);
}

/**
 * Build the confirm POST form for the scanner-safe GET page.
 *
 * @param array $params Verified confirm parameters.
 * @return string Escaped markup.
 */
function extrachill_events_build_guest_digest_confirm_form( array $params ): string {
	$html  = '<form method="post" action="">';
	$html .= '<input type="hidden" name="' . esc_attr( EXTRACHILL_EVENTS_GUEST_DIGEST_QUERY_VAR ) . '" value="1">';
	$html .= '<input type="hidden" name="token" value="' . esc_attr( (string) ( $params['token'] ?? '' ) ) . '">';
	$html .= '<button type="submit">' . esc_html__( 'Yes, send me the weekly email', 'extrachill-events' ) . '</button></form>';

	return $html;
}

/**
 * Render the logged-out email form for a city's weekly digest.
 *
 * Templates fire `extrachill_events_render_guest_digest_form` for logged-out
 * visitors; this is the only listener. Signed-in states never call it.
 *
 * The form is an `extrachill/events` Interactivity piece
 * (assets/js/interactivity/guest-digest.js): its state is printed as
 * `data-wp-context` and the markup is server-rendered through
 * extrachill_events_interactivity_render(), so the first paint matches the
 * hydrated form. Turnstile stays third-party; its widget renders inside the
 * form and the store action reads the token it fills in.
 *
 * @hook extrachill_events_render_guest_digest_form
 * @param mixed  $term      City term, or venue term for the venue scope (anything else renders nothing).
 * @param string $placement Analytics placement (event_digest_offer|archive_scene|venue_updates_event|venue_updates_archive).
 * @param string $scope     location|venue.
 */
function extrachill_events_render_guest_digest_form( $term, string $placement = '', string $scope = 'location' ): void {
	if ( ! $term instanceof WP_Term || is_user_logged_in() ) {
		return;
	}

	$scope = extrachill_events_normalize_digest_scope( $scope );
	extrachill_events_enqueue_guest_digest_assets();
	echo extrachill_events_guest_digest_form_html( $term, $placement, $scope ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped while building the markup.
}
add_action( 'extrachill_events_render_guest_digest_form', 'extrachill_events_render_guest_digest_form', 10, 3 );

/**
 * Server-rendered guest signup form markup.
 *
 * @param WP_Term $term      City or venue term.
 * @param string  $placement Analytics placement.
 * @param string  $scope     location|venue (already normalized).
 * @return string Markup.
 */
function extrachill_events_guest_digest_form_html( WP_Term $term, string $placement, string $scope ): string {
	$id      = 'ec-digest-guest-email-' . sanitize_key( $placement . '-' . $term->term_id );
	$context = array(
		'endpoint' => esc_url_raw( rest_url( 'extrachill/v1/events/local-scene-digest/guest-subscribe' ) ),
		'slug'     => (string) $term->slug,
		'scope'    => $scope,
		'sending'  => false,
		'done'     => false,
		'status'   => '',
		'success'  => false,
		'error'    => false,
		'messages' => array(
			'sending' => __( 'Sending...', 'extrachill-events' ),
			'success' => __( 'Check your inbox for an email from Extra Chill and tap Confirm. Not there? Check spam or Promotions.', 'extrachill-events' ),
			'error'   => __( 'Something went wrong. Check your email address and try again.', 'extrachill-events' ),
		),
	);

	$turnstile = wp_kses_post( ec_render_turnstile_widget( array( 'data-appearance' => 'interaction-only' ) ) );

	ob_start();
	?>
	<form class="ec-digest-guest" data-ec-digest-guest data-location-slug="<?php echo esc_attr( $term->slug ); ?>" data-digest-scope="<?php echo esc_attr( $scope ); ?>" novalidate data-wp-interactive="<?php echo esc_attr( EXTRACHILL_EVENTS_STORE ); ?>" <?php echo extrachill_events_interactivity_context( $context ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON attribute encoded with core's flags. ?> data-wp-on--submit="actions.submitGuestDigest">
		<input type="email" id="<?php echo esc_attr( $id ); ?>" aria-label="<?php esc_attr_e( 'Email', 'extrachill-events' ); ?>" name="email" autocomplete="email" data-ec-email-typo placeholder="<?php esc_attr_e( 'you@example.com', 'extrachill-events' ); ?>" required data-wp-bind--disabled="context.done">
		<span aria-live="polite" data-ec-email-typo-hint></span>
		<button type="submit" class="button-secondary button-small" data-ec-track="<?php echo esc_attr( 'digest-guest-' . sanitize_key( $placement ) ); ?>" data-wp-bind--disabled="context.sending" data-wp-bind--hidden="context.done"><?php echo 'venue' === $scope ? esc_html__( 'Get show updates', 'extrachill-events' ) : esc_html__( "Get this week's shows", 'extrachill-events' ); ?></button>
		<?php echo $turnstile; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Passed through wp_kses_post() above. ?>
		<div class="notice ec-digest-guest__status" role="status" hidden data-wp-bind--hidden="!context.status" data-wp-class--notice-success="context.success" data-wp-class--notice-error="context.error" data-wp-text="context.status"></div>
	</form>
	<?php
	return extrachill_events_interactivity_render( (string) ob_get_clean() );
}

/** Enqueue the guest form store piece and Turnstile once. */
function extrachill_events_enqueue_guest_digest_assets(): void {
	ec_enqueue_turnstile_script();

	ec_users_enqueue_email_typo_hint();

	extrachill_events_interactivity_enqueue( 'guest-digest' );
}
