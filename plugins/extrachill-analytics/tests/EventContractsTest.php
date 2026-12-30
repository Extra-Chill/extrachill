<?php
/**
 * Drift tests for canonical analytics event contracts.
 *
 * @package ExtraChill\Analytics
 */

require_once __DIR__ . '/class-extrachill-analytics-test-case.php';

/**
 * Keep active emitters and report readers on canonical names.
 */
final class EventContractsTest extends Extrachill_Analytics_TestCase {
	/**
	 * Establish identified, privacy-eligible experiment fixtures.
	 */
	public function set_up(): void {
		parent::set_up();

		$_COOKIE[ EXTRACHILL_ANALYTICS_VISITOR_COOKIE ] = '123e4567-e89b-42d3-a456-426614174000';
	}

	/**
	 * Active cross-plugin and report-critical names remain exact.
	 */
	public function test_canonical_active_event_names(): void {
		$this->assertSame( 'user_registration', EC_ANALYTICS_EVENT_USER_REGISTRATION );
		$this->assertSame( 'newsletter_signup', EC_ANALYTICS_EVENT_NEWSLETTER_SIGNUP );
		$this->assertSame( 'search', EC_ANALYTICS_EVENT_SEARCH );
		$this->assertSame( 'search_attack', EC_ANALYTICS_EVENT_SEARCH_ATTACK );
		$this->assertSame( 'share_click', EC_ANALYTICS_EVENT_SHARE_CLICK );
		$this->assertSame( 'bridge_click', EC_ANALYTICS_EVENT_BRIDGE_CLICK );
		$this->assertSame( 'bridge_impression', EC_ANALYTICS_EVENT_BRIDGE_IMPRESSION );
		$this->assertSame( 'outbound_click', EC_ANALYTICS_EVENT_OUTBOUND_CLICK );
		$this->assertSame( '404_error', EC_ANALYTICS_EVENT_404_ERROR );
		$this->assertSame( 'email_sent', EC_ANALYTICS_EVENT_EMAIL_SENT );
		$this->assertSame( 'email_failed', EC_ANALYTICS_EVENT_EMAIL_FAILED );
		$this->assertSame( 'redirect_fire', EC_ANALYTICS_EVENT_REDIRECT_FIRE );
		$this->assertSame( 'experiment_assignment', EC_ANALYTICS_EVENT_EXPERIMENT_ASSIGNMENT );
		$this->assertSame( 'experiment_exposure', EC_ANALYTICS_EVENT_EXPERIMENT_EXPOSURE );
		$this->assertNotSame( EC_ANALYTICS_EVENT_EXPERIMENT_ASSIGNMENT, EC_ANALYTICS_EVENT_EXPERIMENT_EXPOSURE );
		$this->assertSame( 'geo-bridge-holdout', EC_ANALYTICS_EXPERIMENT_GEO_BRIDGE_HOLDOUT );
		$this->assertSame( 'single-post-bridge', EC_ANALYTICS_EXPERIMENT_SURFACE_SINGLE_POST_BRIDGE );
		$this->assertSame( 'artist_access_granted', EC_ANALYTICS_EVENT_ARTIST_ACCESS_GRANTED );
		$this->assertSame( 'onboarding', EC_ANALYTICS_ARTIST_ACCESS_GRANTED_SOURCE_ONBOARDING );
		$this->assertSame( 'request', EC_ANALYTICS_ARTIST_ACCESS_GRANTED_SOURCE_REQUEST );
		$this->assertSame(
			array( 'artist', 'professional', 'artist_and_professional' ),
			EC_ANALYTICS_ARTIST_ACCESS_GRANTED_METHODS
		);
		$this->assertContains( EC_ANALYTICS_EVENT_ARTIST_ACCESS_GRANTED, EC_ANALYTICS_ARTIST_FUNNEL_EVENTS );
		$this->assertSame( 'attendance_marked', EC_ANALYTICS_EVENT_ATTENDANCE_MARKED );
		$this->assertSame( 'attendance_unmarked', EC_ANALYTICS_EVENT_ATTENDANCE_UNMARKED );
		$this->assertSame( 'attendance_intent_resumed', EC_ANALYTICS_EVENT_ATTENDANCE_INTENT_RESUMED );
		$this->assertSame( 'attendance_login_prompted', EC_ANALYTICS_EVENT_ATTENDANCE_LOGIN_PROMPTED );
		$this->assertSame( 'attendance_guest_prompted', EC_ANALYTICS_EVENT_ATTENDANCE_GUEST_PROMPTED );
		$this->assertSame( 'attendance_guest_step', EC_ANALYTICS_EVENT_ATTENDANCE_GUEST_STEP );
		$this->assertSame( 'attendance_guest_submitted', EC_ANALYTICS_EVENT_ATTENDANCE_GUEST_SUBMITTED );
		$this->assertSame( 'attendance_guest_confirmed', EC_ANALYTICS_EVENT_ATTENDANCE_GUEST_CONFIRMED );
		$this->assertSame( 'show_rating_prompted', EC_ANALYTICS_EVENT_SHOW_RATING_PROMPTED );
		$this->assertSame( 'show_rating_saved', EC_ANALYTICS_EVENT_SHOW_RATING_SAVED );
		$this->assertNotContains( EC_ANALYTICS_EVENT_SHOW_RATING_SAVED, EC_ANALYTICS_PUBLIC_BROWSER_EVENTS );
		$this->assertSame(
			array(
				EC_ANALYTICS_EVENT_ATTENDANCE_LOGIN_PROMPTED,
				EC_ANALYTICS_EVENT_ATTENDANCE_GUEST_PROMPTED,
				EC_ANALYTICS_EVENT_ATTENDANCE_GUEST_STEP,
				EC_ANALYTICS_EVENT_ATTENDANCE_GUEST_SUBMITTED,
				EC_ANALYTICS_EVENT_ATTENDANCE_GUEST_CONFIRMED,
				EC_ANALYTICS_EVENT_ATTENDANCE_INTENT_RESUMED,
				EC_ANALYTICS_EVENT_ATTENDANCE_MARKED,
				EC_ANALYTICS_EVENT_ATTENDANCE_UNMARKED,
			),
			EC_ANALYTICS_ATTENDANCE_FUNNEL_EVENTS
		);
		$this->assertSame( 'local_scene_digest_subscribed', EC_ANALYTICS_EVENT_LOCAL_SCENE_DIGEST_SUBSCRIBED );
		$this->assertSame( array( EC_ANALYTICS_EVENT_LOCAL_SCENE_DIGEST_SUBSCRIBED ), EC_ANALYTICS_LOCAL_SCENE_DIGEST_EVENTS );
		$this->assertContains( EC_ANALYTICS_EVENT_ATTENDANCE_MARKED, extrachill_analytics_experiment_outcome_types() );
		$this->assertContains( EC_ANALYTICS_EVENT_ATTENDANCE_GUEST_CONFIRMED, extrachill_analytics_experiment_outcome_types() );
		$this->assertContains( EC_ANALYTICS_EVENT_LOCAL_SCENE_DIGEST_SUBSCRIBED, extrachill_analytics_experiment_outcome_types() );
		// The login gate is the one browser-originated attendance step.
		$this->assertContains( EC_ANALYTICS_EVENT_ATTENDANCE_LOGIN_PROMPTED, EC_ANALYTICS_PUBLIC_BROWSER_EVENTS );
		$server_only_attendance = array_diff( EC_ANALYTICS_ATTENDANCE_FUNNEL_EVENTS, array( EC_ANALYTICS_EVENT_ATTENDANCE_LOGIN_PROMPTED ) );
		foreach ( array_merge( $server_only_attendance, EC_ANALYTICS_LOCAL_SCENE_DIGEST_EVENTS ) as $server_only ) {
			$this->assertNotContains( $server_only, EC_ANALYTICS_PUBLIC_BROWSER_EVENTS );
		}
		$this->assertSame( 'mcp_session_started', EC_ANALYTICS_EVENT_MCP_SESSION_STARTED );
		$this->assertSame( 'mcp_tool_invoked', EC_ANALYTICS_EVENT_MCP_TOOL_INVOKED );
		$this->assertSame(
			array(
				EC_ANALYTICS_EVENT_MCP_SESSION_STARTED,
				EC_ANALYTICS_EVENT_MCP_TOOL_INVOKED,
			),
			EC_ANALYTICS_MCP_USAGE_EVENTS
		);
		$this->assertSame(
			array(
				EC_ANALYTICS_EVENT_ARTIST_ACCESS_REQUESTED,
				EC_ANALYTICS_EVENT_ARTIST_ACCESS_APPROVED,
				EC_ANALYTICS_EVENT_ARTIST_ACCESS_GRANTED,
				EC_ANALYTICS_EVENT_ARTIST_CLAIM_CTA_CLICKED,
				EC_ANALYTICS_EVENT_ARTIST_CLAIM_SUBMITTED,
				EC_ANALYTICS_EVENT_ARTIST_CLAIM_APPROVED,
			),
			EC_ANALYTICS_ARTIST_ACCESS_EVENTS
		);
		$this->assertSame( 'artist_claim_cta_clicked', EC_ANALYTICS_EVENT_ARTIST_CLAIM_CTA_CLICKED );
		$this->assertSame( 'artist_claim_submitted', EC_ANALYTICS_EVENT_ARTIST_CLAIM_SUBMITTED );
		$this->assertSame( 'artist_claim_approved', EC_ANALYTICS_EVENT_ARTIST_CLAIM_APPROVED );
		$this->assertSame(
			array(
				EC_ANALYTICS_EVENT_ARTIST_CLAIM_CTA_CLICKED,
				EC_ANALYTICS_EVENT_ARTIST_CLAIM_SUBMITTED,
				EC_ANALYTICS_EVENT_ARTIST_CLAIM_APPROVED,
			),
			EC_ANALYTICS_ARTIST_CLAIM_EVENTS
		);
		foreach ( EC_ANALYTICS_ARTIST_CLAIM_EVENTS as $claim_event ) {
			$this->assertContains( $claim_event, EC_ANALYTICS_ARTIST_ACCESS_EVENTS );
			$this->assertNotContains( $claim_event, EC_ANALYTICS_PUBLIC_BROWSER_EVENTS );
		}
	}

	/**
	 * Team and experiment readers follow live surfaces, not retired Roadie.
	 */
	public function test_team_experience_group_tracks_live_mcp_usage(): void {
		$this->assertSame(
			array(
				EC_ANALYTICS_EVENT_TEAM_MEMBER_ADDED,
				EC_ANALYTICS_EVENT_TEAM_MEMBER_REMOVED,
				EC_ANALYTICS_EVENT_STUDIO_DRAFT_CREATED,
				EC_ANALYTICS_EVENT_STUDIO_SUBMITTED,
				EC_ANALYTICS_EVENT_STUDIO_TRANSCRIPTION_RUN,
				EC_ANALYTICS_EVENT_MCP_SESSION_STARTED,
				EC_ANALYTICS_EVENT_MCP_TOOL_INVOKED,
			),
			EC_ANALYTICS_TEAM_EXPERIENCE_EVENTS
		);
		$outcomes = extrachill_analytics_experiment_outcome_types();
		foreach ( EC_ANALYTICS_MCP_USAGE_EVENTS as $type ) {
			$this->assertContains( $type, $outcomes );
			$this->assertNotContains( $type, EC_ANALYTICS_PUBLIC_BROWSER_EVENTS );
		}
		foreach ( array( 'roadie_session_started', 'roadie_tool_invoked' ) as $type ) {
			$this->assertNotContains( $type, EC_ANALYTICS_TEAM_EXPERIENCE_EVENTS );
			$this->assertNotContains( $type, $outcomes );
		}
		$this->assertFalse( defined( 'EC_ANALYTICS_EVENT_ROADIE_SESSION_STARTED' ) );
		$this->assertFalse( defined( 'EC_ANALYTICS_EVENT_ROADIE_TOOL_INVOKED' ) );
	}

	/**
	 * Experiment events never enter the generic public browser event boundary.
	 */
	public function test_experiment_events_are_not_public_browser_events(): void {
		$this->assertNotContains( EC_ANALYTICS_EVENT_EXPERIMENT_ASSIGNMENT, extrachill_analytics_public_browser_event_types() );
		$this->assertNotContains( EC_ANALYTICS_EVENT_EXPERIMENT_EXPOSURE, extrachill_analytics_public_browser_event_types() );
		$result = extrachill_analytics_ability_track_event(
			array(
				'event_type' => EC_ANALYTICS_EVENT_EXPERIMENT_ASSIGNMENT,
				'event_data' => array(
					'experiment_key'     => 'copy-test',
					'definition_version' => 1,
					'assignment_policy'  => 'weighted_random',
					'variant'            => 'control',
					'surface'            => 'hero',
				),
			)
		);
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'protected_event_type', $result->get_error_code() );
		$this->assertSame( 0, $this->event_count() );
	}

	public function test_submission_review_event_is_server_only(): void {
		$this->assertSame( 'event_submission_review', EC_ANALYTICS_EVENT_SUBMISSION_REVIEW );
		$this->assertNotContains( EC_ANALYTICS_EVENT_SUBMISSION_REVIEW, extrachill_analytics_public_browser_event_types() );
	}

	/**
	 * Booking-intel lookup names stay exact and server-only (extrachill#2251).
	 */
	public function test_booking_intel_events_are_exact_and_server_only(): void {
		$this->assertSame( 'booking_intel_lookup', EC_ANALYTICS_EVENT_BOOKING_INTEL_LOOKUP );
		$this->assertSame( 'booking_intel_inquiry_sent', EC_ANALYTICS_EVENT_BOOKING_INTEL_INQUIRY_SENT );
		$this->assertSame( 'booking_intel_venue_view', EC_ANALYTICS_CTA_BOOKING_INTEL_VENUE_VIEW );
		$this->assertSame( 'where_to_play_contact_clicked', EC_ANALYTICS_CTA_WHERE_TO_PLAY_CONTACT_CLICKED );
		$this->assertNotContains( EC_ANALYTICS_CTA_WHERE_TO_PLAY_CONTACT_CLICKED, EC_ANALYTICS_BOOKING_INTEL_EVENTS, 'Contact clicks are cta_click rows, not server events.' );
		foreach ( EC_ANALYTICS_BOOKING_INTEL_EVENTS as $server_only ) {
			$this->assertNotContains( $server_only, EC_ANALYTICS_PUBLIC_BROWSER_EVENTS );
		}
	}

	/**
	 * Where-to-play links from artist surfaces are cta_click rows with a fixed
	 * CTA id and a surface enum carried as placement (extrachill#2332).
	 */
	public function test_where_to_play_link_cta_and_surfaces_are_exact(): void {
		$this->assertSame( 'where_to_play_link', EC_ANALYTICS_CTA_WHERE_TO_PLAY_LINK );
		$this->assertSame(
			array( 'events_artist_archive', 'artist_claim_confirmation', 'artist_platform_manage' ),
			EC_ANALYTICS_WHERE_TO_PLAY_LINK_SURFACES
		);
		$this->assertContains( EC_ANALYTICS_EVENT_CTA_CLICK, EC_ANALYTICS_PUBLIC_BROWSER_EVENTS );
		$this->assertLessThanOrEqual( 80, strlen( EC_ANALYTICS_CTA_WHERE_TO_PLAY_LINK ), 'cta_override is capped at 80 characters.' );
		foreach ( EC_ANALYTICS_WHERE_TO_PLAY_LINK_SURFACES as $surface ) {
			$this->assertMatchesRegularExpression( '/^[a-z_]{1,40}$/', $surface, 'Placement is capped at 40 characters.' );
		}
	}

	/**
	 * The flexible event ability remains internal and absent from public REST.
	 */
	public function test_flexible_event_ability_remains_private(): void {
		$ability = wp_get_ability( 'extrachill/track-analytics-event' );
		$this->assertInstanceOf( WP_Ability::class, $ability );
		$this->assertFalse( $ability->get_meta_item( 'show_in_rest' ) );
		$this->assertTrue( $ability->check_permissions( array() ) );
	}

	/**
	 * Analytics contributes the existing read-only visitor subject.
	 */
	public function test_subject_provider_preserves_authenticated_subject_and_falls_back_to_ec_vid(): void {
		$this->assertSame( 'wp-user:42', extrachill_analytics_experiment_subject_key( 'wp-user:42' ) );
		$this->assertSame(
			'ec-vid:123e4567-e89b-42d3-a456-426614174000',
			extrachill_analytics_experiment_subject_key( '' )
		);
	}

	/**
	 * Analytics' provider denies measurement under either established opt-out.
	 *
	 * @dataProvider privacy_header_provider
	 *
	 * @param string $header Privacy header.
	 */
	public function test_measurement_provider_honors_privacy_headers( $header ): void {
		$this->assertTrue( extrachill_analytics_experiment_measurement_eligible( false ) );
		$_SERVER[ $header ] = '1';
		$this->assertFalse( extrachill_analytics_experiment_measurement_eligible( true ) );
		$this->assertSame( '', extrachill_analytics_experiment_subject_key( '' ) );
	}

	/**
	 * Supported privacy headers.
	 *
	 * @return array<string,array{string}>
	 */
	public function privacy_header_provider() {
		return array(
			'global privacy control' => array( 'HTTP_SEC_GPC' ),
			'do not track'           => array( 'HTTP_DNT' ),
		);
	}

	/**
	 * Network hooks persist distinct canonical events with exact bounded fields.
	 */
	public function test_network_hooks_persist_exact_assignment_and_exposure_payloads(): void {
		extrachill_analytics_record_experiment_assignment(
			array(
				'experiment_key'     => 'geo-bridge-holdout',
				'definition_version' => 1,
				'assignment_policy'  => 'weighted_random',
				'variant'            => 'control',
				'surface'            => 'single-post-bridge',
			)
		);
		extrachill_analytics_record_experiment_exposure(
			array(
				'experiment_key'     => 'artist-cta-copy',
				'definition_version' => 3,
				'assignment_policy'  => 'weighted_random',
				'variant'            => 'challenger-b',
				'surface'            => 'artist-link-page',
			)
		);

		$this->assertSame( 2, $this->event_count() );
		$rows            = $this->event_rows();
		$assignment_data = $this->event_data( $rows[0] );
		$exposure_data   = $this->event_data( $rows[1] );
		// The real writer stamps is_bot at write time; the recorder contract
		// under test is the payload the recorder itself built.
		unset( $assignment_data['is_bot'], $exposure_data['is_bot'] );
		$this->assertSame( EC_ANALYTICS_EVENT_EXPERIMENT_ASSIGNMENT, $rows[0]->event_type );
		$this->assertSame( EC_ANALYTICS_EVENT_EXPERIMENT_EXPOSURE, $rows[1]->event_type );
		$this->assertSame(
			array(
				'experiment_key'     => 'geo-bridge-holdout',
				'definition_version' => 1,
				'assignment_policy'  => 'weighted_random',
				'variant'            => 'control',
				'surface'            => 'single-post-bridge',
			),
			$assignment_data
		);
		$this->assertSame( array( 'experiment_key', 'definition_version', 'assignment_policy', 'variant', 'surface' ), array_keys( $exposure_data ) );
	}

	/**
	 * Analytics stays aligned to Network's exact one-array action contract.
	 */
	public function test_network_hook_names_and_accepted_payload_shape_do_not_drift(): void {
		$this->assertSame(
			10,
			has_action( 'extrachill_experiment_assignment', 'extrachill_analytics_record_experiment_assignment' )
		);
		$this->assertSame(
			10,
			has_action( 'extrachill_experiment_exposure', 'extrachill_analytics_record_experiment_exposure' )
		);
		$this->assertFalse(
			has_action( 'extrachill_experiment_assignment_recorded', 'extrachill_analytics_record_experiment_assignment' )
		);
		$this->assertFalse(
			has_action( 'extrachill_experiment_exposure_recorded', 'extrachill_analytics_record_experiment_exposure' )
		);

		$this->assertFalse(
			extrachill_analytics_record_experiment_event(
				EC_ANALYTICS_EVENT_EXPERIMENT_ASSIGNMENT,
				array(
					'experiment_key'     => 'geo-bridge-holdout',
					'definition_version' => 1,
					'assignment_policy'  => 'weighted_random',
					'variant'            => 'control',
					'surface'            => 'single-post-bridge',
					'extra'              => 'rejected',
				)
			)
		);
		$this->assertSame( 0, $this->event_count() );
	}

	/**
	 * The persistence listener rejects drift and privacy exclusion.
	 */
	public function test_experiment_listener_rejects_unbounded_contract_values(): void {
		$this->assertFalse(
			extrachill_analytics_record_experiment_event(
				EC_ANALYTICS_EVENT_EXPERIMENT_ASSIGNMENT,
				array(
					'experiment_key'     => 'invalid key',
					'definition_version' => 1,
					'assignment_policy'  => 'weighted_random',
					'variant'            => 'control',
					'surface'            => 'single-post-bridge',
				)
			)
		);
		$this->assertFalse(
			extrachill_analytics_record_experiment_event(
				EC_ANALYTICS_EVENT_EXPERIMENT_ASSIGNMENT,
				array(
					'experiment_key'     => 'geo-bridge-holdout',
					'definition_version' => 0,
					'assignment_policy'  => 'weighted_random',
					'variant'            => 'challenger',
					'surface'            => 'single-post-bridge',
				)
			)
		);
		$this->assertFalse(
			extrachill_analytics_record_experiment_event(
				EC_ANALYTICS_EVENT_EXPERIMENT_EXPOSURE,
				array(
					'experiment_key'     => 'geo-bridge-holdout',
					'definition_version' => 1,
					'assignment_policy'  => str_repeat( 'x', 65 ),
					'variant'            => 'treatment',
					'surface'            => 'other',
				)
			)
		);

		$_SERVER['HTTP_SEC_GPC'] = '1';
		$this->assertFalse(
			extrachill_analytics_record_experiment_event(
				EC_ANALYTICS_EVENT_EXPERIMENT_EXPOSURE,
				array(
					'experiment_key'     => 'geo-bridge-holdout',
					'definition_version' => 1,
					'assignment_policy'  => 'weighted_random',
					'variant'            => 'treatment',
					'surface'            => 'single-post-bridge',
				)
			)
		);
		$this->assertSame( 0, $this->event_count() );
	}
}
