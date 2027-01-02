<?php
/**
 * Event submission endpoint — thin REST wrapper for extrachill/submit-event ability.
 *
 * Calls the underlying extrachill/submit-event ability directly. The legacy
 * extrachill/events-submit wrapper was a pure pass-through and has been
 * removed (see Extra-Chill/extrachill-events#104).
 *
 * @package ExtraChillAPI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'extrachill_api_register_routes', 'extrachill_api_register_event_submission_route' );
add_filter( 'rest_request_after_callbacks', 'extrachill_api_track_event_submission_rejection', 10, 3 );

/**
 * Validate an optional term ID: empty, or a non-negative integer.
 *
 * @param mixed $value Raw request value.
 * @return bool
 */
function extrachill_api_validate_optional_term_id( $value ): bool {
	if ( null === $value || '' === $value ) {
		return true;
	}
	return is_numeric( $value ) && (int) $value == $value && (int) $value >= 0; // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- "104506" must equal 104506.
}

/** Register the normal submission and separate email fallback routes. */
function extrachill_api_register_event_submission_route() {
	$args = array(
		// Not required here: a flyer alone is a valid submission. The
		// extrachill/submit-event ability owns the "title+date or flyer"
		// rule and returns missing_fields (400) when neither is present.
		'event_title'   => array( 'type' => 'string' ),
		'event_date'    => array( 'type' => 'string' ),
		'event_time'    => array( 'type' => 'string' ),
		'venue_name'    => array( 'type' => 'string' ),
		// The form's hidden venue picker posts "" when the submitter types a
		// venue instead of choosing a suggestion; treat that as "no pick" (0).
		'venue_term_id' => array(
			'description'       => 'Venue term ID chosen from suggestions, or empty for a free-text venue.',
			'validate_callback' => 'extrachill_api_validate_optional_term_id',
			'sanitize_callback' => 'absint',
		),
		'event_city'    => array( 'type' => 'string' ),
		'event_lineup'  => array( 'type' => 'string' ),
		'event_link'    => array( 'type' => 'string' ),
		'notes'         => array( 'type' => 'string' ),
		'contact_name'  => array( 'type' => 'string' ),
		'contact_email' => array( 'type' => 'string' ),
	);
	$args += array(
		'correction_event_id' => array(
			'type'    => 'integer',
			'minimum' => 1,
		),
		'correction_problem'  => array( 'type' => 'string' ),
		'correction_detail'   => array( 'type' => 'string' ),
		'correction_source'   => array( 'type' => 'string' ),
	);
	register_rest_route(
		'extrachill/v1',
		'/event-submissions',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'extrachill_api_handle_event_submission',
			'permission_callback' => 'extrachill_api_event_submission_permission',
			'args'                => $args + array(
				'turnstile_response' => array( 'type' => 'string' ),
				'system_prompt'      => array( 'type' => 'string' ),
			),
		)
	);
	register_rest_route(
		'extrachill/v1',
		'/event-submissions/email',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'extrachill_api_email_event_submission',
			'permission_callback' => '__return_true',
			'args'                => $args,
		)
	);
}

/** Guests still go through the original server-side Turnstile check. */
function extrachill_api_event_submission_permission( WP_REST_Request $request ) {
	if ( ! is_user_logged_in() ) {
		return ec_turnstile_permission_callback()( $request );
	}

	$nonce = $request->get_header( 'X-WP-Nonce' );
	if ( ! $nonce || ! wp_verify_nonce( $nonce, 'wp_rest' ) ) {
		return new WP_Error( 'rest_cookie_invalid_nonce', __( 'Your session expired. Sign in again before retrying.', 'extrachill-api' ), array( 'status' => 403 ) );
	}
	return true;
}

/** Hold a guest submission instead of executing the ability. */
function extrachill_api_email_event_submission( WP_REST_Request $request ) {
	if ( ! function_exists( 'extrachill_events_hold_submission' ) ) {
		return new WP_Error( 'ability_not_found', 'extrachill-events plugin is required.', array( 'status' => 503 ) );
	}
	$admitted = extrachill_api_check_public_write_rate_limit( $request, 'event-submission-email', 3 );
	if ( true !== $admitted ) {
		return $admitted;
	}
	if ( $request->has_param( 'correction_event_id' ) ) {
		return extrachill_events_hold_submission(
			extrachill_api_event_correction_fields( $request ) + array( 'contact_email' => sanitize_email( $request->get_param( 'contact_email' ) ) ),
			null
		);
	}
	$files = $request->get_file_params();
	return extrachill_events_hold_submission( extrachill_api_event_submission_fields( $request ), $files['flyer'] ?? null );
}

/**
 * Execute an admitted event submission through the owner ability.
 *
 * @param WP_REST_Request $request Admitted REST request.
 * @return WP_REST_Response|WP_Error Submission response.
 */
function extrachill_api_handle_event_submission( WP_REST_Request $request ) {
	if ( is_user_logged_in() ) {
		$admitted = extrachill_rate_limit_admit( 'event-submission:user:' . get_current_user_id(), 10, HOUR_IN_SECONDS );
		if ( is_wp_error( $admitted ) ) {
			return $admitted;
		}
		if ( true !== $admitted ) {
			return new WP_Error( 'event_submission_rate_limited', __( 'Too many submissions. Please try again later.', 'extrachill-api' ), array( 'status' => 429 ) );
		}
	}

	$ability = wp_get_ability( 'extrachill/submit-event' );
	if ( ! $ability ) {
		return new WP_Error( 'ability_not_found', 'extrachill-events plugin is required.', array( 'status' => 500 ) );
	}

	if ( $request->has_param( 'correction_event_id' ) ) {
		$result = $ability->execute( extrachill_api_event_correction_fields( $request ) );
		return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
	}

	$input                  = extrachill_api_event_submission_fields( $request );
	$input['system_prompt'] = sanitize_textarea_field( $request->get_param( 'system_prompt' ) );

	$files = $request->get_file_params();
	if ( ! empty( $files['flyer'] ) && ! empty( $files['flyer']['tmp_name'] ) ) {
		$input['flyer'] = $files['flyer'];
	}

	return rest_ensure_response( $ability->execute( $input ) );
}

/** Pick the correction fields; their validation is owned by the events plugin. */
function extrachill_api_event_correction_fields( WP_REST_Request $request ): array {
	return array(
		'correction_event_id' => (int) $request->get_param( 'correction_event_id' ),
		'correction_problem'  => $request->get_param( 'correction_problem' ) ?? '',
		'correction_detail'   => $request->get_param( 'correction_detail' ) ?? '',
		'correction_source'   => $request->get_param( 'correction_source' ) ?? '',
	);
}

/** Sanitize the shared allowlist of event fields. */
function extrachill_api_event_submission_fields( WP_REST_Request $request ): array {
	return array(
		'event_title'   => sanitize_text_field( $request->get_param( 'event_title' ) ),
		'event_date'    => sanitize_text_field( $request->get_param( 'event_date' ) ),
		'event_time'    => sanitize_text_field( $request->get_param( 'event_time' ) ),
		'venue_name'    => sanitize_text_field( $request->get_param( 'venue_name' ) ),
		'venue_term_id' => absint( $request->get_param( 'venue_term_id' ) ),
		'event_city'    => sanitize_text_field( $request->get_param( 'event_city' ) ),
		'event_lineup'  => sanitize_text_field( $request->get_param( 'event_lineup' ) ),
		'event_link'    => esc_url_raw( $request->get_param( 'event_link' ) ),
		'notes'         => sanitize_textarea_field( $request->get_param( 'notes' ) ),
		'contact_name'  => sanitize_text_field( $request->get_param( 'contact_name' ) ),
		'contact_email' => sanitize_email( $request->get_param( 'contact_email' ) ),
	);
}

/**
 * Track route-owned rejections only; the ability records its own results,
 * including missing_contact. Don't track from the permission callback itself:
 * WordPress can also call it to calculate the Allow header.
 *
 * @param mixed           $response REST callback result.
 * @param array           $handler  Matched REST handler.
 * @param WP_REST_Request $request  REST request.
 * @return mixed Unchanged result.
 */
function extrachill_api_track_event_submission_rejection( $response, array $handler, WP_REST_Request $request ) {
	if ( 'extrachill_api_handle_event_submission' !== ( $handler['callback'] ?? null )
		|| 'POST' !== $request->get_method()
		|| ! is_wp_error( $response ) ) {
		return $response;
	}

	$outcome          = $response->get_error_code();
	$early_rejections = array(
		'rest_invalid_param',
		'rest_invalid_json',
		'rest_missing_callback_param',
		'turnstile_missing',
		'turnstile_missing_token',
		'turnstile_failed',
		'ability_not_found',
	);
	if ( in_array( $outcome, $early_rejections, true ) ) {
		$files = $request->get_file_params();
		extrachill_track_analytics_event(
			'event_submission_result',
			array(
				'outcome'       => $outcome,
				'authenticated' => is_user_logged_in(),
				'has_flyer'     => ! empty( $files['flyer']['tmp_name'] ),
				'published'     => false,
			)
		);
	}
	return $response;
}
