<?php
/**
 * REST route: POST /wp-json/extrachill/v1/newsletter/subscribe
 *
 * Unified newsletter subscription endpoint supporting both single and bulk subscriptions.
 * Wraps the extrachill/subscribe ability from extrachill-newsletter.
 *
 * - Public: Uses 'context' to look up Sendy list from integrations config
 * - Admin: Uses 'list_id' directly (requires manage_options capability)
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'extrachill_api_register_routes', 'extrachill_api_register_newsletter_subscription_route' );

function extrachill_api_register_newsletter_subscription_route() {
	// Admin-mode submissions (list_id present + manage_options/super-admin user) skip
	// the Turnstile check; only public/anonymous context-based submissions need it.
	// The closure handles that distinction without forking the route.
	$permission_callback = function ( WP_REST_Request $request ) {
		$list_id       = (string) $request->get_param( 'list_id' );
		$is_admin_mode = '' !== $list_id;

		if ( $is_admin_mode ) {
			if ( ! is_super_admin() && ! current_user_can( 'manage_options' ) ) {
				return new WP_Error(
					'unauthorized',
					'Admin capability required for direct list subscription',
					array( 'status' => 403 )
				);
			}
			return true;
		}

		if ( ! function_exists( 'ec_turnstile_check_request' ) ) {
			return new WP_Error(
				'turnstile_missing',
				__( 'Security verification unavailable.', 'extrachill-api' ),
				array( 'status' => 500 )
			);
		}

		return ec_turnstile_check_request( $request );
	};

	register_rest_route(
		'extrachill/v1',
		'/newsletter/subscribe',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'extrachill_api_newsletter_subscribe_handler',
			'permission_callback' => $permission_callback,
			'args'                => array(
				'emails'             => array(
					'required'          => true,
					'type'              => 'array',
					'validate_callback' => 'extrachill_api_validate_emails_array',
				),
				'context'            => array(
					'required'          => false,
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'list_id'            => array(
					'required'          => false,
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'source'             => array(
					'required'          => false,
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'source_url'         => array(
					'required'          => false,
					'type'              => 'string',
					'sanitize_callback' => 'esc_url_raw',
				),
				'turnstile_response' => array(
					'required'          => false,
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_text_field',
				),
			),
		)
	);
}

/**
 * Validate emails array parameter
 */
function extrachill_api_validate_emails_array( $emails, $request, $key ) {
	unset( $request, $key ); // REST callback signature.
	if ( ! is_array( $emails ) || empty( $emails ) ) {
		return new WP_Error( 'invalid_emails', 'emails must be a non-empty array' );
	}

	foreach ( $emails as $entry ) {
		if ( ! is_array( $entry ) || ! isset( $entry['email'] ) ) {
			return new WP_Error( 'invalid_email_entry', 'Each email entry must have an email field' );
		}
		if ( ! is_email( $entry['email'] ) ) {
			return new WP_Error( 'invalid_email', 'Invalid email address: ' . $entry['email'] );
		}
	}

	return true;
}

function extrachill_api_newsletter_subscribe_handler( $request ) {
	$emails     = $request->get_param( 'emails' );
	$context    = $request->get_param( 'context' );
	$list_id    = $request->get_param( 'list_id' );
	$source     = $request->get_param( 'source' ) ? $request->get_param( 'source' ) : '';
	$source_url = $request->get_param( 'source_url' ) ? $request->get_param( 'source_url' ) : '';

	// Determine subscription mode: direct list_id (admin) or context lookup (public).
	// Admin-mode capability and public-mode Turnstile checks are enforced in the
	// permission_callback; this handler only needs to validate input shape.
	$is_admin_mode = ! empty( $list_id );

	if ( ! $is_admin_mode && empty( $context ) ) {
		return new WP_Error(
			'missing_context',
			'Either list_id (admin) or context (public) is required',
			array( 'status' => 400 )
		);
	}

	// Use ability.
	$ability = wp_get_ability( 'extrachill/subscribe' );
	if ( ! $ability ) {
		return new WP_Error(
			'ability_not_available',
			'Newsletter subscribe ability not available. Ensure extrachill-newsletter plugin is activated.',
			array( 'status' => 500 )
		);
	}

	// Process subscriptions via ability.
	$subscribed         = 0;
	$already_subscribed = 0;
	$failed             = 0;
	$errors             = array();
	$last_status        = '';

	foreach ( $emails as $entry ) {
		$email = sanitize_email( $entry['email'] );
		$name  = isset( $entry['name'] ) ? sanitize_text_field( $entry['name'] ) : '';

		$input = array(
			'email'      => $email,
			'name'       => $name,
			'source_url' => $source_url,
		);

		if ( $is_admin_mode ) {
			$input['list_id'] = $list_id;
			$input['context'] = $source;
		} else {
			$input['context'] = $context;
		}

		$result = $ability->execute( $input );

		if ( is_wp_error( $result ) ) {
			$last_status = 'error';
			++$failed;
			$errors[] = $email . ': ' . $result->get_error_message();
			continue;
		}

		$last_status = isset( $result['status'] ) ? (string) $result['status'] : '';

		if ( ! empty( $result['success'] ) ) {
			++$subscribed;
		} elseif ( isset( $result['status'] ) && 'already_subscribed' === $result['status'] ) {
			++$already_subscribed;
		} else {
			++$failed;
			$errors[] = $email . ': ' . ( $result['message'] ?? '' );
		}
	}

	$total   = count( $emails );
	$success = 0 === $failed;

	if ( ! $is_admin_mode && 1 === $total ) {
		if ( $subscribed ) {
			$last_status = 'subscribed';
		}
		$message = extrachill_api_newsletter_single_signup_message( $last_status );
	} else {
		$message = sprintf(
			'Processed %d emails: %d subscribed, %d already subscribed, %d failed',
			$total,
			$subscribed,
			$already_subscribed,
			$failed
		);
	}

	return rest_ensure_response(
		array(
			'success'            => $success,
			'subscribed'         => $subscribed,
			'already_subscribed' => $already_subscribed,
			'failed'             => $failed,
			'errors'             => $errors,
			'message'            => $message,
		)
	);
}

/**
 * Reader-facing message for a single public signup, keyed by the subscribe
 * ability's result status. Bulk/admin submissions keep the count message.
 *
 * @param string $status Subscribe ability result status ('error' for WP_Error).
 * @return string
 */
function extrachill_api_newsletter_single_signup_message( $status ) {
	switch ( $status ) {
		case 'subscribed':
			return "You're subscribed. Thanks for signing up!";
		case 'already_subscribed':
			return "You're already subscribed. Thanks for reading!";
		case 'invalid':
			return 'Please enter a valid email address.';
		default:
			return "We couldn't sign you up right now. Please try again in a moment.";
	}
}
