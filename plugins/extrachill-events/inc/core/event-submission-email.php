<?php
/**
 * Guest email confirmation for event submissions.
 *
 * @package ExtraChillEvents
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const EXTRACHILL_EVENTS_SUBMISSION_EMAIL_PURPOSE = 'event-submission-email';
const EXTRACHILL_EVENTS_SUBMISSION_EMAIL_PREFIX  = 'ec_held_show_';
const EXTRACHILL_EVENTS_SUBMISSION_EMAIL_TTL     = HOUR_IN_SECONDS;

/** Validate and read a bounded PHP upload without moving it into public uploads. */
function extrachill_events_read_held_flyer( $flyer ) {
	if ( null === $flyer || ( is_array( $flyer ) && UPLOAD_ERR_NO_FILE === ( $flyer['error'] ?? null ) ) ) {
		return null;
	}
	$error = new WP_Error( 'invalid_flyer', __( 'Choose a JPG, PNG, WebP or PDF flyer no larger than 2 MB.', 'extrachill-events' ), array( 'status' => 400 ) );
	if ( ! is_array( $flyer ) || UPLOAD_ERR_OK !== ( $flyer['error'] ?? null ) || ! is_string( $flyer['tmp_name'] ?? null ) || ! is_string( $flyer['name'] ?? null ) || ! is_uploaded_file( $flyer['tmp_name'] ) ) {
		return $error;
	}
	return extrachill_events_read_held_flyer_file( $flyer['tmp_name'], $flyer['name'] );
}

/** Inspect the actual file and bound how much data is held in the database. */
function extrachill_events_read_held_flyer_file( string $path, string $name ) {
	$limit = 2 * MB_IN_BYTES;
	$error = new WP_Error( 'invalid_flyer', __( 'Choose a JPG, PNG, WebP or PDF flyer no larger than 2 MB.', 'extrachill-events' ), array( 'status' => 400 ) );
	$size  = is_readable( $path ) ? filesize( $path ) : false;
	if ( ! $size || $size > $limit ) {
		return $error;
	}
	$name  = sanitize_file_name( $name );
	$mimes = array(
		'jpg|jpeg' => 'image/jpeg',
		'png'      => 'image/png',
		'webp'     => 'image/webp',
		'pdf'      => 'application/pdf',
	);
	$type  = wp_check_filetype( $name, $mimes )['type'];
	if ( ! $type || ( 'application/pdf' !== $type && wp_get_image_mime( $path ) !== $type ) ) {
		return $error;
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read only the bounded, local PHP upload.
	$bytes = file_get_contents( $path, false, null, 0, $limit + 1 );
	if ( false === $bytes || strlen( $bytes ) !== $size || ( 'application/pdf' === $type && ! str_starts_with( $bytes, '%PDF-' ) ) ) {
		return $error;
	}
	return array(
		'name'  => $name,
		'type'  => $type,
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary payload in a text database column.
		'bytes' => base64_encode( $bytes ),
	);
}

/** Validate and hold a guest submission; send only a confirmation email. */
function extrachill_events_hold_submission( array $input, $upload ) {
	$is_correction = array_key_exists( 'correction_event_id', $input );
	$email         = strtolower( $input['contact_email'] ?? '' );
	if ( strlen( $email ) > 254 || ! is_email( $email ) || ( ! $is_correction && empty( $input['contact_name'] ) ) ) {
		$message = $is_correction ? __( 'Enter a valid email address.', 'extrachill-events' ) : __( 'Enter your name and a valid email address.', 'extrachill-events' );
		return new WP_Error( 'missing_contact', $message, array( 'status' => 400 ) );
	}
	if ( $is_correction ) {
		$report = \ExtraChillEvents\Abilities\EventCorrectionRequest::validate( $input );
		if ( is_wp_error( $report ) ) {
			return $report;
		}
		// The reporter's address is only needed to send the link.
		unset( $input['contact_email'] );
		$flyer = null;
	} else {
		foreach ( $input as $value ) {
			if ( is_string( $value ) && strlen( $value ) > 4096 ) {
				return new WP_Error( 'submission_too_long', __( 'One of the event fields is too long.', 'extrachill-events' ), array( 'status' => 400 ) );
			}
		}
		$flyer = extrachill_events_validate_show_hold( $input, $upload );
		if ( is_wp_error( $flyer ) ) {
			return $flyer;
		}
	}
	$admitted = extrachill_rate_limit_admit( 'event-submission:email:' . hash_hmac( 'sha256', $email, wp_salt( 'nonce' ) ), 2, HOUR_IN_SECONDS );
	if ( is_wp_error( $admitted ) ) {
		return $admitted;
	}
	if ( true !== $admitted ) {
		return new WP_Error( 'submission_email_rate_limited', __( 'Too many links requested for this address. Please try again later.', 'extrachill-events' ), array( 'status' => 429 ) );
	}

	$expires = time() + EXTRACHILL_EVENTS_SUBMISSION_EMAIL_TTL;
	$key     = EXTRACHILL_EVENTS_SUBMISSION_EMAIL_PREFIX . $expires . '_' . wp_generate_uuid4();
	$token   = extrachill_sign( EXTRACHILL_EVENTS_SUBMISSION_EMAIL_PURPOSE, array( 'key' => $key ), EXTRACHILL_EVENTS_SUBMISSION_EMAIL_TTL );
	if ( ! $token || ! add_option( $key, array(
		'input' => $input,
		'flyer' => $flyer,
	), '', false ) ) {
		return new WP_Error( 'submission_hold_failed', __( 'Could not hold this submission. Please try again.', 'extrachill-events' ), array( 'status' => 503 ) );
	}

	$url     = add_query_arg( 'ec_confirm_show', $token, home_url( '/' ) );
	$subject = $is_correction ? __( 'Confirm your Extra Chill event correction', 'extrachill-events' ) : __( 'Confirm your Extra Chill show submission', 'extrachill-events' );
	/* translators: %s: Confirmation link. */
	$message = $is_correction ? __( "Open this link and press Confirm submission to send your correction for review. The link expires in one hour. If you didn't request it, ignore this email.\n\n%s", 'extrachill-events' )
		/* translators: %s: Confirmation link. */
		: __( "Open this link and press Confirm submission to send your show for review. The link expires in one hour. If you didn't request it, ignore this email.\n\n%s", 'extrachill-events' );
	if ( ! wp_mail( $email, $subject, sprintf( $message, $url ) ) ) {
		delete_option( $key );
		return new WP_Error( 'submission_email_failed', __( 'Could not send the confirmation email. Please try again.', 'extrachill-events' ), array( 'status' => 503 ) );
	}

	extrachill_events_track_submission_email( 'link_sent' );
	return array( 'sent' => true );
}

/** Validate a held new show and return its optional flyer. */
function extrachill_events_validate_show_hold( array $input, $upload ) {
	$date = $input['event_date'] ?? '';
	$time = $input['event_time'] ?? '';
	if ( ( '' !== $date && ( ! preg_match( '/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $date, $parts ) || ! checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] ) ) )
		|| ( '' !== $time && ! preg_match( '/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $time ) ) ) {
		return new WP_Error( 'invalid_event_date', __( 'Enter a valid event date and time.', 'extrachill-events' ), array( 'status' => 400 ) );
	}
	$flyer = extrachill_events_read_held_flyer( $upload );
	if ( is_wp_error( $flyer ) ) {
		return $flyer;
	}
	if ( null === $flyer && ( empty( $input['event_title'] ) || '' === $date ) ) {
		return new WP_Error( 'missing_fields', __( 'Add a flyer, or an event title and date.', 'extrachill-events' ), array( 'status' => 400 ) );
	}
	return $flyer;
}

/** Share the server analytics event without including any form data or tokens. */
function extrachill_events_track_submission_email( string $step ): void {
	extrachill_track_analytics_event( 'event_submission_email', array( 'step' => $step ) );
}

/** Resolve a signed hold. Only POST may atomically consume it and run the ability. */
function extrachill_events_confirm_held_submission( string $token, bool $is_post ) {
	$claims = extrachill_verify( EXTRACHILL_EVENTS_SUBMISSION_EMAIL_PURPOSE, $token );
	$key    = $claims['key'] ?? '';
	$error  = new WP_Error( 'invalid_submission_link', __( 'This link is invalid, expired or already used. Request a new link from the submission form.', 'extrachill-events' ), array( 'status' => 410 ) );
	if ( ! is_string( $key ) || ! preg_match( '/^ec_held_show_([0-9]{10})_[0-9a-f-]{36}$/D', $key, $parts ) || (int) $parts[1] <= time() ) {
		return $error;
	}
	$record = get_option( $key );
	if ( ! is_array( $record ) ) {
		return $error;
	}
	if ( ! $is_post ) {
		return true;
	}

	$ability = wp_has_ability( 'extrachill/submit-event' ) ? wp_get_ability( 'extrachill/submit-event' ) : null;
	if ( ! $ability ) {
		return new WP_Error( 'ability_not_found', __( 'Event submissions are temporarily unavailable.', 'extrachill-events' ), array( 'status' => 503 ) );
	}
	// delete_option() returns true only when this request deleted the DB row.
	// A concurrent POST may have read it, but only one can execute the ability.
	if ( ! delete_option( $key ) ) {
		return $error;
	}

	// A different account may be signed in when the email is opened. Always
	// use the verified contact and the normal untrusted guest review policy.
	$user_id = get_current_user_id();
	wp_set_current_user( 0 );
	try {
		$result = Extrachill_Events_Held_Flyer::execute( $ability, $record['input'], $record['flyer'] );
		if ( ! is_wp_error( $result ) ) {
			extrachill_events_track_submission_email( 'confirmed' );
		}
		return $result;
	} finally {
		wp_set_current_user( $user_id );
	}
}

/** Present a standalone, non-cacheable confirmation page without tracking its URL. */
function extrachill_events_handle_submission_email_confirm(): void {
	// phpcs:disable WordPress.Security.NonceVerification -- The signed single-use token authorizes POST; GET is read-only.
	$method  = sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) );
	$is_post = 'POST' === $method;
	$source  = $is_post ? $_POST : $_GET;
	if ( ! isset( $source['ec_confirm_show'] ) ) {
		return;
	}
	$token = is_string( $source['ec_confirm_show'] ) ? wp_unslash( $source['ec_confirm_show'] ) : '';
	// phpcs:enable WordPress.Security.NonceVerification

	nocache_headers();
	header( 'Referrer-Policy: no-referrer' );
	header( 'Content-Type: text/html; charset=utf-8' );
	header( 'X-Robots-Tag: noindex, nofollow' );
	$result  = extrachill_events_confirm_held_submission( $token, $is_post );
	$title   = __( 'Confirm your event submission', 'extrachill-events' );
	$message = __( 'Press Confirm submission to send this to the team for review.', 'extrachill-events' );
	$form    = '';
	if ( is_wp_error( $result ) ) {
		status_header( (int) ( $result->get_error_data()['status'] ?? 500 ) );
		$message = $result->get_error_message();
	} elseif ( $is_post ) {
		$message = __( 'Thanks! Your submission was sent for review.', 'extrachill-events' );
	} else {
		$form = '<form method="post" action="' . esc_url( home_url( '/' ) ) . '">'
			. '<input type="hidden" name="ec_confirm_show" value="' . esc_attr( $token ) . '">'
			. '<button type="submit">' . esc_html__( 'Confirm submission', 'extrachill-events' ) . '</button></form>';
	}
	echo extrachill_events_build_local_scene_digest_unsubscribe_page( $title, $message, $form ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the page and form builders.
	exit;
}
add_action( 'template_redirect', 'extrachill_events_handle_submission_email_confirm', 1 );

/** Ensure a site-local cleanup schedule; held bytes expire with their record. */
function extrachill_events_schedule_submission_email_cleanup(): void {
	if ( ! wp_next_scheduled( 'extrachill_events_cleanup_held_submissions' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'extrachill_events_cleanup_held_submissions' );
	}
}
add_action( 'init', 'extrachill_events_schedule_submission_email_cleanup' );

/** Sweep expired records in bounded batches without reading their payloads. */
function extrachill_events_cleanup_held_submissions(): void {
	global $wpdb;
	$prefix = EXTRACHILL_EVENTS_SUBMISSION_EMAIL_PREFIX;
	// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Lookup by indexed option name; no cached result should hide newly expired records.
	$keys = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s AND option_name < %s ORDER BY option_name LIMIT 100",
			$wpdb->esc_like( $prefix ) . '%',
			$prefix . ( time() + 1 )
		)
	);
	// phpcs:enable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	foreach ( $keys as $key ) {
		delete_option( $key );
	}
	if ( 100 === count( $keys ) && ! wp_next_scheduled( 'extrachill_events_continue_held_submission_cleanup' ) ) {
		wp_schedule_single_event( time() + MINUTE_IN_SECONDS, 'extrachill_events_continue_held_submission_cleanup' );
	}
}
add_action( 'extrachill_events_cleanup_held_submissions', 'extrachill_events_cleanup_held_submissions' );
add_action( 'extrachill_events_continue_held_submission_cleanup', 'extrachill_events_cleanup_held_submissions' );
