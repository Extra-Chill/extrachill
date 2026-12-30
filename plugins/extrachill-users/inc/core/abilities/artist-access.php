<?php
/**
 * Artist Access Abilities
 *
 * Registers abilities for managing artist platform access requests.
 * Business logic lives here; REST and CLI are thin wrappers.
 *
 * @package ExtraChill\Users
 * @since   0.7.0
 */

defined( 'ABSPATH' ) || exit;

add_action( 'wp_abilities_api_init', 'extrachill_users_register_artist_access_abilities' );

/**
 * Authorize Artist Platform access administration.
 *
 * @return bool
 */
function extrachill_users_artist_access_admin_permission() {
	return current_user_can( 'manage_network_options' ) || ( defined( 'WP_CLI' ) && WP_CLI );
}

/**
 * Require Artist Platform access administration authorization.
 *
 * @return true|WP_Error
 */
function extrachill_users_require_artist_access_admin() {
	return extrachill_users_artist_access_admin_permission()
		? true
		: new WP_Error( 'artist_access_forbidden', __( 'You cannot manage Artist Platform access.', 'extrachill-users' ), array( 'status' => 403 ) );
}

/**
 * Register artist access management abilities.
 */
function extrachill_users_register_artist_access_abilities() {
	wp_register_ability(
		'extrachill/list-artist-access-requests',
		array(
			'label'               => __( 'List Artist Access Requests', 'extrachill-users' ),
			'description'         => __( 'List legacy pending Artist Platform access requests.', 'extrachill-users' ),
			'category'            => 'extrachill-users',
			'input_schema'        => array(
				'type'    => 'object',
				'default' => array(),
			),
			'output_schema'       => array( 'type' => 'object' ),
			'execute_callback'    => 'extrachill_users_ability_list_artist_access_requests',
			'permission_callback' => 'extrachill_users_artist_access_admin_permission',
			'meta'                => array(
				'show_in_rest' => false,
				'annotations'  => array(
					'readonly'   => true,
					'idempotent' => true,
				),
			),
		)
	);

	wp_register_ability(
		'extrachill/approve-artist-access',
		array(
			'label'               => __( 'Approve Artist Access', 'extrachill-users' ),
			'description'         => __( 'Approve a legacy pending Artist Platform access request.', 'extrachill-users' ),
			'category'            => 'extrachill-users',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'user_id' => array( 'type' => 'integer' ),
					'type'    => array(
						'type' => 'string',
						'enum' => array( 'artist', 'professional' ),
					),
				),
				'required'   => array( 'user_id', 'type' ),
			),
			'output_schema'       => array( 'type' => 'object' ),
			'execute_callback'    => 'extrachill_users_ability_approve_artist_access',
			'permission_callback' => 'extrachill_users_artist_access_admin_permission',
			'meta'                => array(
				'show_in_rest' => false,
				'annotations'  => array(
					'readonly'   => false,
					'idempotent' => true,
				),
			),
		)
	);

	wp_register_ability(
		'extrachill/request-artist-access',
		array(
			'label'               => __( 'Request Artist Access', 'extrachill-users' ),
			'description'         => __( 'Enable Artist Platform access for the current member.', 'extrachill-users' ),
			'category'            => 'extrachill-users',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'type' => array(
						'type' => 'string',
						'enum' => array( 'artist', 'professional' ),
					),
				),
				'required'   => array( 'type' ),
			),
			'output_schema'       => array( 'type' => 'object' ),
			'execute_callback'    => 'extrachill_users_ability_request_artist_access',
			// Self-only: the authenticated user requests access for themselves.
			'permission_callback' => 'is_user_logged_in',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'   => false,
					'idempotent' => true,
				),
			),
		)
	);
}

/**
 * List all pending artist access requests.
 *
 * @return array|WP_Error Array with pending request data, or a permission error.
 */
function extrachill_users_ability_list_artist_access_requests() {
	$allowed = extrachill_users_require_artist_access_admin();
	if ( is_wp_error( $allowed ) ) {
		return $allowed;
	}

	$user_query = new WP_User_Query(
		array(
			'blog_id'  => 0,
			'meta_key' => 'artist_access_request',
			'fields'   => 'all',
			'orderby'  => 'registered',
			'order'    => 'DESC',
		)
	);

	$users    = $user_query->get_results();
	$requests = array();

	foreach ( $users as $user ) {
		$request_data = get_user_meta( $user->ID, 'artist_access_request', true );
		if ( empty( $request_data ) || ! is_array( $request_data ) ) {
			continue;
		}

		$requests[] = array(
			'user_id'      => $user->ID,
			'user_login'   => $user->user_login,
			'user_email'   => $user->user_email,
			'type'         => isset( $request_data['type'] ) ? $request_data['type'] : 'artist',
			'requested_at' => isset( $request_data['requested_at'] ) ? $request_data['requested_at'] : 0,
		);
	}

	return array( 'requests' => $requests );
}

/**
 * Approve a pending artist access request.
 *
 * Sets the appropriate user meta (user_is_artist or user_is_professional),
 * removes the pending request meta, and sends the approval email.
 *
 * @param array $input Input with 'user_id' and 'type'.
 * @return array|WP_Error Result or error.
 */
function extrachill_users_ability_approve_artist_access( $input ) {
	$allowed = extrachill_users_require_artist_access_admin();
	if ( is_wp_error( $allowed ) ) {
		return $allowed;
	}

	return extrachill_users_grant_artist_access(
		isset( $input['user_id'] ) ? absint( $input['user_id'] ) : 0,
		isset( $input['type'] ) ? sanitize_text_field( $input['type'] ) : ''
	);
}

/**
 * Grant access after the caller has authorized the operation.
 *
 * Internal: callers must enforce self-only access, admin permission, or a pending-action receipt.
 *
 * @param int    $user_id      User requesting access.
 * @param string $type         Access type.
 * @param bool   $self_service Whether the member is enabling their own access.
 * @return array|WP_Error
 */
function extrachill_users_grant_artist_access( int $user_id, string $type, bool $self_service = false ) {
	if ( $user_id <= 0 ) {
		return new WP_Error( 'missing_user_id', 'user_id is required.' );
	}

	if ( ! in_array( $type, array( 'artist', 'professional' ), true ) ) {
		return new WP_Error( 'invalid_type', 'type must be "artist" or "professional".' );
	}

	$user = get_user_by( 'ID', $user_id );
	if ( ! $user ) {
		return new WP_Error( 'user_not_found', 'User not found.' );
	}

	$has_artist       = '1' === get_user_meta( $user_id, 'user_is_artist', true );
	$has_professional = '1' === get_user_meta( $user_id, 'user_is_professional', true );
	$skipped          = $has_artist || $has_professional;

	if ( ! $skipped ) {
		$pending = get_user_meta( $user_id, 'artist_access_request', true );
		if ( ! $self_service && ( empty( $pending ) || ! is_array( $pending ) ) ) {
			return new WP_Error( 'no_pending_request', 'No pending access request found for this user.' );
		}

		$meta_key = 'artist' === $type ? 'user_is_artist' : 'user_is_professional';
		if ( ! update_user_meta( $user_id, $meta_key, '1' ) && '1' !== get_user_meta( $user_id, $meta_key, true ) ) {
			return new WP_Error( 'artist_access_update_failed', __( 'Artist Platform access could not be saved. Please try again.', 'extrachill-users' ), array( 'status' => 500 ) );
		}
	}

	delete_user_meta( $user_id, 'artist_access_request' );

	if ( $self_service ) {
		if ( ! $skipped ) {
			if ( defined( 'EC_ANALYTICS_EVENT_ARTIST_ACCESS_REQUESTED' ) && function_exists( 'ec_users_emit_team_experience_event' ) ) {
				ec_users_emit_team_experience_event( EC_ANALYTICS_EVENT_ARTIST_ACCESS_REQUESTED, $user_id, array( 'type' => $type ) );
			}
			if ( defined( 'EC_ANALYTICS_ARTIST_ACCESS_GRANTED_SOURCE_REQUEST' ) ) {
				ec_users_emit_artist_access_granted( $user_id, EC_ANALYTICS_ARTIST_ACCESS_GRANTED_SOURCE_REQUEST, $type );
			}
		}

		return array(
			'success' => true,
			'message' => __( 'Artist Platform access is on.', 'extrachill-users' ),
			'user_id' => $user_id,
			'type'    => $skipped ? ( $has_artist ? 'artist' : 'professional' ) : $type,
		);
	}

	if ( $skipped ) {
		return array(
			'success' => true,
			'message' => 'User already has artist/professional access.',
			'user_id' => $user_id,
			'skipped' => true,
		);
	}

	if ( defined( 'EC_ANALYTICS_EVENT_ARTIST_ACCESS_APPROVED' ) && function_exists( 'ec_users_emit_team_experience_event' ) ) {
		ec_users_emit_team_experience_event( EC_ANALYTICS_EVENT_ARTIST_ACCESS_APPROVED, $user_id, array( 'type' => $type ) );
	}

	extrachill_users_send_artist_access_approval_email( $user, $type );

	return array(
		'success'    => true,
		'message'    => 'User approved as ' . $type . '.',
		'user_id'    => $user_id,
		'user_login' => $user->user_login,
		'type'       => $type,
	);
}

/**
 * Enable Artist Platform access for the authenticated member.
 *
 * @param array $input Input with 'type' (artist|professional).
 * @return array|WP_Error Result or error.
 */
function extrachill_users_ability_request_artist_access( $input ) {
	$user_id = extrachill_users_resolve_self_user_id();
	if ( is_wp_error( $user_id ) ) {
		return $user_id;
	}

	return extrachill_users_grant_artist_access( $user_id, sanitize_text_field( $input['type'] ?? '' ), true );
}

/**
 * Send an approval notification email to the user.
 *
 * @param \WP_User $user The approved user.
 * @param string   $type Access type granted ('artist' or 'professional').
 */
function extrachill_users_send_artist_access_approval_email( $user, $type ) {
	$create_url = 'https://artist.extrachill.com/create-artist';
	$type_label = 'artist' === $type ? 'artist' : 'music industry professional';

	$subject = 'Your Extra Chill Artist Platform Access Has Been Approved';

	$body_html = '<p>' . sprintf(
		/* translators: %s: access type label */
		esc_html__( 'Your request for %s access on Extra Chill has been approved!', 'extrachill-users' ),
		esc_html( $type_label )
	) . '</p>';
	$body_html .= '<p>' . esc_html__( 'You can now create your artist profile and link page.', 'extrachill-users' ) . '</p>';
	$body_html .= '<p>' . esc_html__( 'Your link page will be available at extrachill.link/your-artist-name once you set it up.', 'extrachill-users' ) . '</p>';
	$body_html .= '<p>' . esc_html__( 'Welcome to the platform.', 'extrachill-users' ) . '</p>';
	$body_html .= '<p>— Extra Chill</p>';

	ec_send_email(
		array(
			'to'       => $user->user_email,
			'subject'  => $subject,
			'template' => 'extrachill/branded',
			'context'  => array(
				'subject_html'   => esc_html( $subject ),
				'body_html'      => $body_html,
				'recipient_name' => $user->display_name,
				'cta_url'        => $create_url,
				'cta_label'      => __( 'Create Your Artist Profile', 'extrachill-users' ),
				'preheader'      => __( 'Your artist platform access is approved.', 'extrachill-users' ),
			),
		)
	);
}
