<?php
/**
 * Guest attendance endpoints: thin REST adapters (Extra-Chill/extrachill#2293).
 *
 * POST /extrachill/v1/events/{id}/guest-attendance
 *   Logged-out Going / I Was There / Check in with only an email. Adapter for
 *   extrachill/guest-mark-event (extrachill-users). Cloudflare Turnstile, then
 *   the shared per-client public-write rate limit. The response is always
 *   `{ status: 'check_inbox' }`; it never reveals whether the email had an
 *   account or had already confirmed.
 *
 * POST /extrachill/v1/events/{id}/guest-attendance/prompt
 *   Records that a logged-out visitor opened the inline email step, or the
 *   optional `step` they then reached in it. Adapter for
 *   extrachill/record-guest-attendance-prompt. Anonymous (event only),
 *   behind the public-write rate limit. No Turnstile: the widget has not run
 *   yet when the step opens.
 *
 * The extrachill-users abilities own everything behind these routes and are
 * hidden from the core REST runner.
 *
 * @package ExtraChillAPI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Keep in sync with the owner abilities' attendance analytics contexts.
const EXTRACHILL_API_GUEST_ATTENDANCE_CONTEXTS = array( 'partner_rsvp', 'ticket_click' );

// Keep in sync with EC_USERS_GUEST_ATTENDANCE_STEPS in extrachill-users.
const EXTRACHILL_API_GUEST_ATTENDANCE_STEPS = array( 'viewed', 'started', 'failed' );

add_action( 'extrachill_api_register_routes', 'extrachill_api_register_guest_attendance_routes' );

/** Register the public guest attendance adapters. */
function extrachill_api_register_guest_attendance_routes() {
	$event_args = array(
		'id'                => array(
			'required'          => true,
			'type'              => 'integer',
			'sanitize_callback' => 'absint',
		),
		'blog_id'           => array(
			'type'    => 'integer',
			'default' => 0,
		),
		'analytics_context' => array(
			'type' => 'string',
			'enum' => EXTRACHILL_API_GUEST_ATTENDANCE_CONTEXTS,
		),
	);

	register_rest_route(
		'extrachill/v1',
		'/events/(?P<id>\d+)/guest-attendance',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'extrachill_api_handle_guest_attendance',
			'permission_callback' => 'extrachill_api_guest_attendance_permission',
			'args'                => $event_args + array(
				'email'              => array(
					'required' => true,
					'type'     => 'string',
				),
				'digest_opt_in'      => array(
					'type'    => 'boolean',
					'default' => false,
				),
				'referrer'           => array( 'type' => 'string' ),
				'utm'                => array( 'type' => 'object' ),
				'turnstile_response' => array(
					'required' => false,
					'type'     => 'string',
				),
			),
		)
	);

	register_rest_route(
		'extrachill/v1',
		'/events/(?P<id>\d+)/guest-attendance/prompt',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'extrachill_api_handle_guest_attendance_prompt',
			'permission_callback' => 'extrachill_api_guest_attendance_prompt_permission',
			'args'                => $event_args + array(
				'step' => array(
					'type' => 'string',
					'enum' => EXTRACHILL_API_GUEST_ATTENDANCE_STEPS,
				),
			),
		)
	);
}

/**
 * Turnstile first, then the public-write budget.
 *
 * @param WP_REST_Request $request REST request.
 * @return true|WP_Error
 */
function extrachill_api_guest_attendance_permission( WP_REST_Request $request ) {
	$turnstile = ec_turnstile_check_request( $request );
	if ( is_wp_error( $turnstile ) ) {
		return $turnstile;
	}

	/**
	 * Filters the guest attendance writes allowed per client per minute.
	 *
	 * @param int $limit Default 5.
	 */
	$limit = (int) apply_filters( 'extrachill_api_guest_attendance_rate_limit', 5 );
	return extrachill_api_check_public_write_rate_limit( $request, 'guest-attendance', $limit );
}

/**
 * Public-write budget for the anonymous prompt and step events.
 *
 * @param WP_REST_Request $request REST request.
 * @return true|WP_Error
 */
function extrachill_api_guest_attendance_prompt_permission( WP_REST_Request $request ) {
	/**
	 * Filters the guest attendance prompt events allowed per client per minute.
	 *
	 * One opened email step sends up to four: the prompt and three steps.
	 *
	 * @param int $limit Default 40, room for 10 opened steps.
	 */
	$limit = (int) apply_filters( 'extrachill_api_guest_attendance_prompt_rate_limit', 40 );
	return extrachill_api_check_public_write_rate_limit( $request, 'guest-attendance-prompt', $limit );
}

/**
 * Shared event fields forwarded to both abilities.
 *
 * @param WP_REST_Request $request Admitted REST request.
 * @return array
 */
function extrachill_api_guest_attendance_event_input( WP_REST_Request $request ) {
	$input = array(
		'event_id' => absint( $request->get_param( 'id' ) ),
		'blog_id'  => absint( $request->get_param( 'blog_id' ) ),
	);

	$context = $request->get_param( 'analytics_context' );
	if ( in_array( $context, EXTRACHILL_API_GUEST_ATTENDANCE_CONTEXTS, true ) ) {
		$input['analytics_context'] = $context;
	}

	return $input;
}

/**
 * Execute an admitted guest mark through the owner ability.
 *
 * @param WP_REST_Request $request Admitted REST request.
 * @return WP_REST_Response|WP_Error
 */
function extrachill_api_handle_guest_attendance( WP_REST_Request $request ) {
	$ability = wp_get_ability( 'extrachill/guest-mark-event' );
	if ( ! $ability ) {
		return new WP_Error( 'ability_not_found', __( 'Email check-in is unavailable.', 'extrachill-api' ), array( 'status' => 503 ) );
	}

	$input                  = extrachill_api_guest_attendance_event_input( $request );
	$input['email']         = sanitize_email( (string) $request->get_param( 'email' ) );
	$input['digest_opt_in'] = wp_validate_boolean( $request->get_param( 'digest_opt_in' ) );

	$referrer = esc_url_raw( (string) $request->get_param( 'referrer' ) );
	if ( '' !== $referrer ) {
		$input['referrer'] = $referrer;
	}

	$utm = $request->get_param( 'utm' );
	if ( is_array( $utm ) ) {
		$clean = array();
		foreach ( $utm as $key => $value ) {
			$key = sanitize_key( (string) $key );
			if ( 0 === strpos( $key, 'utm_' ) && is_scalar( $value ) ) {
				$clean[ $key ] = sanitize_text_field( (string) $value );
			}
		}
		if ( $clean ) {
			$input['utm'] = $clean;
		}
	}

	$result = $ability->execute( $input );
	if ( is_wp_error( $result ) ) {
		return $result;
	}

	return rest_ensure_response( array( 'status' => 'check_inbox' ) );
}

/**
 * Execute an admitted prompt event through the owner ability.
 *
 * @param WP_REST_Request $request Admitted REST request.
 * @return WP_REST_Response|WP_Error
 */
function extrachill_api_handle_guest_attendance_prompt( WP_REST_Request $request ) {
	$ability = wp_get_ability( 'extrachill/record-guest-attendance-prompt' );
	if ( ! $ability ) {
		return new WP_Error( 'ability_not_found', __( 'Attendance analytics are unavailable.', 'extrachill-api' ), array( 'status' => 503 ) );
	}

	$input = extrachill_api_guest_attendance_event_input( $request );
	// Never drop an unknown step here: without one, the ability records a prompt.
	$step = $request->get_param( 'step' );
	if ( null !== $step ) {
		$input['step'] = $step;
	}

	$result = $ability->execute( $input );
	if ( is_wp_error( $result ) ) {
		return $result;
	}

	return rest_ensure_response( array( 'status' => 'recorded' ) );
}
