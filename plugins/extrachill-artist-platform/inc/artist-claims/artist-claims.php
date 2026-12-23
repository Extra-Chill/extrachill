<?php
/**
 * Claim-this-artist operations: submit, review, cancel, list.
 *
 * The claim row, its transaction, optimistic version and operator-only
 * review live in the generic network team claim lifecycle
 * (extrachill-users TeamOnboardingService), the same one venue claims use.
 * This file adds the artist policy around it: the claimability check, the
 * advisory evidence, binding on approval, and the funnel events.
 *
 * Submitting a claim grants nothing. Only an operator approval binds the
 * artist and adds the claimant as a member.
 *
 * @package ExtraChillArtistPlatform
 */

defined( 'ABSPATH' ) || exit;

/**
 * The claim lifecycle service for Events artist claims.
 *
 * @return \ExtraChill\Users\Teams\TeamOnboardingService|WP_Error
 */
function ec_artist_claim_service() {
	$service = apply_filters( 'extrachill_artist_claim_service', null );
	if ( $service instanceof \ExtraChill\Users\Teams\TeamOnboardingService ) {
		return $service;
	}
	if ( ! class_exists( '\ExtraChill\Users\Teams\TeamOnboardingService' ) || ! class_exists( '\ExtraChillArtistPlatform\ArtistClaimAdapter' ) ) {
		return new WP_Error( 'artist_claim_unavailable', __( 'Artist claims are unavailable.', 'extrachill-artist-platform' ), array( 'status' => 503 ) );
	}
	return new \ExtraChill\Users\Teams\TeamOnboardingService( new \ExtraChillArtistPlatform\ArtistClaimAdapter() );
}

/**
 * Submit (or idempotently return) the user's claim on an Events artist term.
 *
 * @param int    $user_id        Claimant.
 * @param int    $events_term_id Events artist term ID.
 * @param string $evidence_url   Optional official site or social URL.
 * @return array|WP_Error Public claim.
 */
function ec_artist_claim_submit( int $user_id, int $events_term_id, string $evidence_url = '' ) {
	if ( $user_id < 1 ) {
		return new WP_Error( 'artist_claim_login_required', __( 'Log in to claim this artist.', 'extrachill-artist-platform' ), array( 'status' => 401 ) );
	}
	$evidence_url = trim( $evidence_url );
	if ( '' !== $evidence_url ) {
		// esc_url_raw() prepends http:// to bare text, so require an explicit
		// scheme and a dotted host before sanitizing.
		$host  = (string) wp_parse_url( $evidence_url, PHP_URL_HOST );
		$clean = preg_match( '#^https?://#i', $evidence_url ) && false !== filter_var( $evidence_url, FILTER_VALIDATE_URL ) && str_contains( $host, '.' )
			? esc_url_raw( $evidence_url, array( 'http', 'https' ) )
			: '';
		if ( '' === $clean || ! wp_parse_url( $clean, PHP_URL_HOST ) ) {
			return new WP_Error( 'invalid_artist_claim_evidence', __( 'Enter a full link to an official site or social profile.', 'extrachill-artist-platform' ), array( 'status' => 400 ) );
		}
		$evidence_url = $clean;
	}

	$claimable = ec_artist_claim_check_claimable( $events_term_id, $user_id );
	if ( is_wp_error( $claimable ) ) {
		return $claimable;
	}
	$service = ec_artist_claim_service();
	if ( is_wp_error( $service ) ) {
		return $service;
	}
	// The evidence page is fetched only once a claim is filed. The notifier asks
	// for the signals while sending a new claim's notice, so the check runs then;
	// otherwise (repeat submission, no review address) it runs below.
	$recorded = null;
	$record   = static function ( array $claim ) use ( &$recorded, $evidence_url ): void {
		$recorded = $recorded ?? ec_artist_claim_record_evidence( $claim, $evidence_url );
	};
	$claim    = $service->submit_claim(
		$user_id,
		$events_term_id,
		array(
			'evidence_url'        => $evidence_url,
			'evidence_signals'    => static function ( array $claim ) use ( $record ): array {
				$record( $claim );
				return ec_artist_claim_labeled_signals( $claim );
			},
			'unverified_text'     => ec_artist_claim_unverified_text(),
			'known_instagram_url' => ec_artist_claim_known_instagram_url( $events_term_id, $user_id ),
			'verification'        => ec_artist_claim_verification_text(),
		)
	);
	if ( is_wp_error( $claim ) ) {
		return $claim;
	}

	if ( \ExtraChill\Users\Teams\TeamOnboardingRepository::CLAIM_PENDING === $claim['status'] ) {
		$record( $claim );

		// A repeat submission of the same pending claim is not a new funnel step.
		if ( $recorded['is_new'] ) {
			ec_artist_claim_track(
				defined( 'EC_ANALYTICS_EVENT_ARTIST_CLAIM_SUBMITTED' ) ? EC_ANALYTICS_EVENT_ARTIST_CLAIM_SUBMITTED : 'artist_claim_submitted',
				array(
					'user_id'        => $user_id,
					'artist_term_id' => $events_term_id,
					'claim_id'       => (int) $claim['id'],
				),
				true
			);
		}
	}

	return ec_artist_claim_public( $claim );
}

/**
 * Approve or reject a claim. Approval binds first, then records the decision.
 *
 * The binding lock cannot be held inside the claim transaction, so the term
 * is bound (idempotently) before the review transaction, which then verifies
 * the binding under the claim lock. If the review fails after binding, the
 * claim stays pending and re-approving is a safe retry.
 *
 * @param int    $actor_user_id    Operator.
 * @param int    $claim_id         Claim ID.
 * @param string $decision         `approved` or `rejected`.
 * @param int    $expected_version Claim version the operator reviewed.
 * @param int    $artist_id        Optional existing profile of the claimant to bind.
 * @param string $reason           Optional reviewer reason, stored on the claim and emailed on rejection.
 * @return array|WP_Error Public claim, with `binding` on approval.
 */
function ec_artist_claim_review( int $actor_user_id, int $claim_id, string $decision, int $expected_version, int $artist_id = 0, string $reason = '' ) {
	if ( $actor_user_id < 1 || ! function_exists( 'ec_users_can_review_team_claims' ) || ! ec_users_can_review_team_claims( $actor_user_id ) ) {
		return new WP_Error( 'artist_action_forbidden', __( 'You are not authorized to perform this artist action.', 'extrachill-artist-platform' ), array( 'status' => 403 ) );
	}
	$service = ec_artist_claim_service();
	if ( is_wp_error( $service ) ) {
		return $service;
	}
	$approved = \ExtraChill\Users\Teams\TeamOnboardingRepository::CLAIM_APPROVED;
	$pending  = \ExtraChill\Users\Teams\TeamOnboardingRepository::CLAIM_PENDING;
	$binding  = null;
	$was      = '';

	if ( $approved === $decision ) {
		$claim = $service->get_claim( $actor_user_id, $claim_id );
		if ( is_wp_error( $claim ) ) {
			return $claim;
		}
		$was = (string) $claim['status'];
		// Only a reviewable claim is bound; anything else falls through to the
		// lifecycle, which reports the precise transition or version conflict.
		if ( $approved === $was || ( $pending === $was && $expected_version === (int) $claim['version'] ) ) {
			$binding = ec_artist_claim_bind( $claim, $artist_id );
			if ( is_wp_error( $binding ) ) {
				return $binding;
			}
		}
	}

	$result = $service->review_claim( $actor_user_id, $claim_id, $decision, $expected_version, $reason );
	if ( is_wp_error( $result ) ) {
		return $result;
	}

	if ( $approved === $decision && $pending === $was && is_array( $binding ) ) {
		ec_artist_claim_track(
			defined( 'EC_ANALYTICS_EVENT_ARTIST_CLAIM_APPROVED' ) ? EC_ANALYTICS_EVENT_ARTIST_CLAIM_APPROVED : 'artist_claim_approved',
			array(
				'user_id'        => (int) $result['claimant_user_id'],
				'artist_term_id' => (int) $result['team_id'],
				'claim_id'       => (int) $result['id'],
				'artist_id'      => (int) $binding['artist_id'],
			),
			false
		);
	}

	$public = ec_artist_claim_public( $result );
	if ( is_array( $binding ) ) {
		$public['binding'] = $binding;
	}
	return $public;
}

/**
 * Fetch a pending claim's evidence page again and store the result.
 *
 * For claims filed before the page check existed, or whose check failed.
 * Decides nothing: the claim stays pending.
 *
 * @param int $actor_user_id Operator.
 * @param int $claim_id      Claim ID.
 * @return array|WP_Error Public claim with its evidence and check result.
 */
function ec_artist_claim_recheck_evidence( int $actor_user_id, int $claim_id ) {
	if ( $actor_user_id < 1 || ! function_exists( 'ec_users_can_review_team_claims' ) || ! ec_users_can_review_team_claims( $actor_user_id ) ) {
		return new WP_Error( 'artist_action_forbidden', __( 'You are not authorized to perform this artist action.', 'extrachill-artist-platform' ), array( 'status' => 403 ) );
	}
	$service = ec_artist_claim_service();
	if ( is_wp_error( $service ) ) {
		return $service;
	}
	$claim = $service->get_claim( $actor_user_id, $claim_id );
	if ( is_wp_error( $claim ) ) {
		return $claim;
	}
	if ( \ExtraChill\Users\Teams\TeamOnboardingRepository::CLAIM_PENDING !== $claim['status'] ) {
		return new WP_Error( 'artist_claim_not_pending', __( 'Only a pending claim can be rechecked.', 'extrachill-artist-platform' ), array( 'status' => 409 ) );
	}
	if ( '' === ec_artist_claim_evidence( $claim )['evidence_url'] ) {
		return new WP_Error( 'artist_claim_no_evidence', __( 'This claim has no evidence link to check.', 'extrachill-artist-platform' ), array( 'status' => 409 ) );
	}
	$record   = ec_artist_claim_record_evidence( $claim, '', true )['record'];
	$evidence = ec_artist_claim_evidence( $claim );
	return array_merge(
		ec_artist_claim_public( $claim ),
		array(
			'evidence_url'         => $evidence['evidence_url'],
			'evidence_signals'     => $evidence['signals'],
			'evidence_checked_at'  => (string) ( $record['checked_at'] ?? '' ),
			'evidence_check_error' => (string) ( $record['check_error'] ?? '' ),
		)
	);
}

/**
 * Cancel a pending claim as its claimant or an operator.
 *
 * @param int $actor_user_id    Actor.
 * @param int $claim_id         Claim ID.
 * @param int $expected_version Expected version.
 * @return array|WP_Error
 */
function ec_artist_claim_cancel( int $actor_user_id, int $claim_id, int $expected_version ) {
	$service = ec_artist_claim_service();
	if ( is_wp_error( $service ) ) {
		return $service;
	}
	$result = $service->cancel_claim( $actor_user_id, $claim_id, $expected_version );
	return is_wp_error( $result ) ? $result : ec_artist_claim_public( $result );
}

/**
 * List claims for operators, with the artist and advisory evidence attached.
 *
 * @param int    $actor_user_id Operator.
 * @param string $status        Optional status filter.
 * @return array|WP_Error
 */
function ec_artist_claim_list( int $actor_user_id, string $status = '' ) {
	$service = ec_artist_claim_service();
	if ( is_wp_error( $service ) ) {
		return $service;
	}
	$claims = $service->list_claims( $actor_user_id, $status );
	if ( is_wp_error( $claims ) ) {
		return $claims;
	}
	$rows = array();
	foreach ( $claims as $claim ) {
		$row      = array_merge(
			ec_artist_claim_public( $claim ),
			array_intersect_key( $claim, array_flip( array( 'claim_type', 'claimant_name', 'claimant_email', 'team_name', 'team_url', 'review_url' ) ) )
		);
		$events   = ec_artist_claim_read_events_term( (int) $claim['team_id'] );
		$state    = ec_artist_claim_term_state( (int) $claim['team_id'] );
		$evidence = ec_artist_claim_evidence( $claim );

		$row['artist_name']      = $events['name'] ?? '';
		$row['artist_url']       = ec_artist_claim_term_url( (int) $claim['team_id'] );
		$row['bound_artist_id']  = is_wp_error( $state ) ? 0 : $state['artist_id'];
		$row['evidence_url']     = $evidence['evidence_url'];
		$row['evidence_signals'] = $evidence['signals'];

		$row['known_instagram_url'] = ec_artist_claim_known_instagram_url( (int) $claim['team_id'], (int) $claim['claimant_user_id'] );

		$rows[] = $row;
	}
	return $rows;
}

/**
 * The public claim shape: scalar fields only, no internal keys.
 *
 * @param array $claim Hydrated claim.
 */
function ec_artist_claim_public( array $claim ): array {
	return array(
		'id'                  => (int) $claim['id'],
		'public_id'           => (string) ( $claim['public_id'] ?? '' ),
		'artist_term_id'      => (int) $claim['team_id'],
		'claimant_user_id'    => (int) $claim['claimant_user_id'],
		'status'              => (string) $claim['status'],
		'version'             => (int) $claim['version'],
		'reviewed_by_user_id' => $claim['reviewed_by_user_id'] ?? null,
		'created_at'          => (string) ( $claim['created_at'] ?? '' ),
		'resolved_at'         => $claim['resolved_at'] ?? null,
		'review_reason'       => (string) ( $claim['review_reason'] ?? '' ),
	);
}

/**
 * Public URL of an Events artist term.
 *
 * @param int $events_term_id Events artist term ID.
 */
function ec_artist_claim_term_url( int $events_term_id ): string {
	$events_blog_id = (int) ec_get_blog_id( 'events' );
	if ( $events_blog_id < 1 || $events_term_id < 1 ) {
		return home_url( '/' );
	}
	return extrachill_events_artist_term_url( $events_term_id );
}

/**
 * Emit one claim funnel event.
 *
 * Steps a visitor takes carry their anonymous visitor_id so the click before
 * login stitches to the claim after it. Approval is an operator action, so it
 * carries no visitor_id: the operator's browser must never be stitched to the
 * claimant.
 *
 * @param string $event_type   Event type.
 * @param array  $event_data   Server-owned integer payload.
 * @param bool   $with_visitor Whether the current visitor took this step.
 */
function ec_artist_claim_track( string $event_type, array $event_data, bool $with_visitor ): void {
	if ( $with_visitor && function_exists( 'ec_artist_platform_emit_funnel_event' ) ) {
		ec_artist_platform_emit_funnel_event( $event_type, $event_data );
		return;
	}
	if ( ! function_exists( 'wp_has_ability' ) || ! wp_has_ability( 'extrachill/track-analytics-event' ) ) {
		return;
	}
	wp_get_ability( 'extrachill/track-analytics-event' )->execute(
		array(
			'event_type' => $event_type,
			'event_data' => $event_data,
			'visitor_id' => '',
		)
	);
}

add_action( 'wp_abilities_api_init', 'ec_artist_claim_register_abilities' );

/**
 * Register the claim-this-artist abilities.
 *
 * They exist only where this plugin is active: the artist site. The Events
 * site reaches them across sites (extrachill#2334): the CTA reads
 * `extrachill/get-artist-claim-term-state` through
 * ec_cross_site_rest_request(), and the claim form posts to
 * `POST /extrachill/v1/artist-claims` (extrachill-api), which forwards to
 * `extrachill/submit-artist-claim` here as the current user.
 */
function ec_artist_claim_register_abilities(): void {
	if ( ! function_exists( 'wp_register_ability' ) ) {
		return;
	}
	$id       = array(
		'type'    => 'integer',
		'minimum' => 1,
	);
	$statuses = class_exists( '\ExtraChill\Users\Teams\TeamOnboardingRepository' ) ? \ExtraChill\Users\Teams\TeamOnboardingRepository::claim_statuses() : array( 'pending', 'approved', 'rejected', 'cancelled' );

	wp_register_ability(
		'extrachill/submit-artist-claim',
		ec_artist_claim_ability_args(
			__( 'Submit Artist Claim', 'extrachill-artist-platform' ),
			__( 'Files a pending claim on an Events artist for operator review. Grants nothing until approved.', 'extrachill-artist-platform' ),
			array(
				'artist_term_id' => $id,
				'evidence_url'   => array(
					'type'      => 'string',
					'maxLength' => 500,
				),
			),
			array( 'artist_term_id' ),
			static function ( array $input ) {
				return ec_artist_claim_submit( get_current_user_id(), absint( $input['artist_term_id'] ?? 0 ), (string) ( $input['evidence_url'] ?? '' ) );
			},
			'ec_artist_claim_permission_authenticated',
			array( false, true, false )
		)
	);
	$state_args                  = ec_artist_claim_ability_args(
		__( 'Get Artist Claim Term State', 'extrachill-artist-platform' ),
		__( 'Reports whether an Events artist is claimed: its canonical artist term and the bound artist profile (0 when unclaimed). Public; reveals nothing about claimants.', 'extrachill-artist-platform' ),
		array( 'artist_term_id' => $id ),
		array( 'artist_term_id' ),
		'ec_artist_claim_ability_term_state',
		'__return_true',
		array( false, true, true )
	);
	$state_args['output_schema'] = array(
		'type'       => 'object',
		'properties' => array(
			'canonical_term_id' => array( 'type' => 'integer' ),
			'artist_id'         => array( 'type' => 'integer' ),
		),
		'required'   => array( 'canonical_term_id', 'artist_id' ),
	);
	wp_register_ability( 'extrachill/get-artist-claim-term-state', $state_args );
	wp_register_ability(
		'extrachill/review-artist-claim',
		ec_artist_claim_ability_args(
			__( 'Review Artist Claim', 'extrachill-artist-platform' ),
			__( 'Approves or rejects a pending artist claim. Approval binds the Events artist to a claimant-managed artist profile and makes the claimant a member.', 'extrachill-artist-platform' ),
			array(
				'claim_id'         => $id,
				'decision'         => array(
					'type' => 'string',
					'enum' => array( 'approved', 'rejected' ),
				),
				'expected_version' => $id,
				'artist_id'        => $id,
				'reason'           => array(
					'type'      => 'string',
					'maxLength' => 1000,
				),
			),
			array( 'claim_id', 'decision', 'expected_version' ),
			static function ( array $input ) {
				return ec_artist_claim_review( get_current_user_id(), absint( $input['claim_id'] ?? 0 ), sanitize_key( $input['decision'] ?? '' ), absint( $input['expected_version'] ?? 0 ), absint( $input['artist_id'] ?? 0 ), (string) ( $input['reason'] ?? '' ) );
			},
			'ec_artist_claim_permission_reviewer',
			array( true, true, false )
		)
	);
	wp_register_ability(
		'extrachill/recheck-artist-claim-evidence',
		ec_artist_claim_ability_args(
			__( 'Recheck Artist Claim Evidence', 'extrachill-artist-platform' ),
			__( 'Fetches a pending artist claim\'s evidence page again and stores whether the claimant\'s email appears on it. Advisory; never decides the claim.', 'extrachill-artist-platform' ),
			array( 'claim_id' => $id ),
			array( 'claim_id' ),
			static function ( array $input ) {
				return ec_artist_claim_recheck_evidence( get_current_user_id(), absint( $input['claim_id'] ?? 0 ) );
			},
			'ec_artist_claim_permission_reviewer',
			array( false, true, false )
		)
	);
	wp_register_ability(
		'extrachill/cancel-artist-claim',
		ec_artist_claim_ability_args(
			__( 'Cancel Artist Claim', 'extrachill-artist-platform' ),
			__( 'Cancels a pending artist claim as its claimant or an operator.', 'extrachill-artist-platform' ),
			array(
				'claim_id'         => $id,
				'expected_version' => $id,
			),
			array( 'claim_id', 'expected_version' ),
			static function ( array $input ) {
				return ec_artist_claim_cancel( get_current_user_id(), absint( $input['claim_id'] ?? 0 ), absint( $input['expected_version'] ?? 0 ) );
			},
			'ec_artist_claim_permission_authenticated',
			array( true, true, false )
		)
	);
	wp_register_ability(
		'extrachill/list-artist-claims',
		ec_artist_claim_ability_args(
			__( 'List Artist Claims', 'extrachill-artist-platform' ),
			__( 'Lists artist claims for operator review with advisory verification signals.', 'extrachill-artist-platform' ),
			array(
				'status' => array(
					'type' => 'string',
					'enum' => $statuses,
				),
			),
			array(),
			static function ( array $input ) {
				return ec_artist_claim_list( get_current_user_id(), sanitize_key( $input['status'] ?? '' ) );
			},
			'ec_artist_claim_permission_reviewer',
			array( false, true, true )
		)
	);
}

/**
 * Execute `extrachill/get-artist-claim-term-state`.
 *
 * @param array $input Ability input.
 * @return array{canonical_term_id:int,artist_id:int}|WP_Error
 */
function ec_artist_claim_ability_term_state( array $input ) {
	return ec_artist_claim_term_state( absint( $input['artist_term_id'] ?? 0 ) );
}

/**
 * Shared ability arguments.
 *
 * @param string   $label       Label.
 * @param string   $description Description.
 * @param array    $properties  Input properties.
 * @param string[] $required    Required inputs.
 * @param callable $execute     Execute callback.
 * @param callable $permission  Permission callback.
 * @param bool[]   $annotations destructive, idempotent, readonly.
 */
function ec_artist_claim_ability_args( string $label, string $description, array $properties, array $required, callable $execute, callable $permission, array $annotations ): array {
	return array(
		'label'               => $label,
		'description'         => $description,
		'category'            => 'extrachill-artist-platform',
		'input_schema'        => array(
			'type'                 => 'object',
			'properties'           => $properties,
			'required'             => $required,
			'additionalProperties' => false,
		),
		'output_schema'       => array( 'type' => array( 'object', 'array' ) ),
		'execute_callback'    => $execute,
		'permission_callback' => $permission,
		'meta'                => array(
			'show_in_rest' => true,
			'annotations'  => array(
				'destructive' => $annotations[0],
				'idempotent'  => $annotations[1],
				'readonly'    => $annotations[2],
			),
		),
	);
}

/** Any logged-in user may file or cancel their own claim. */
function ec_artist_claim_permission_authenticated() {
	return get_current_user_id() > 0 ? true : new WP_Error( 'artist_action_forbidden', __( 'Authentication is required.', 'extrachill-artist-platform' ), array( 'status' => 401 ) );
}

/** Only team claim reviewers (`review_team_claims`) review and list claims. */
function ec_artist_claim_permission_reviewer() {
	if ( function_exists( 'ec_users_team_claims_permission' ) && true === ec_users_team_claims_permission() ) {
		return true;
	}
	return new WP_Error( 'artist_action_forbidden', __( 'Team claim review access is required.', 'extrachill-artist-platform' ), array( 'status' => get_current_user_id() > 0 ? 403 : 401 ) );
}
