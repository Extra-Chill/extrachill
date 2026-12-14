<?php
/**
 * Create User Ability
 *
 * Core primitive for user account creation on community.extrachill.com.
 * All registration paths (form, Google OAuth, REST API, CLI) delegate here.
 *
 * @package ExtraChill\Users
 * @since 0.7.0
 */

defined( 'ABSPATH' ) || exit;

add_action( 'wp_abilities_api_init', 'extrachill_users_register_create_user_ability' );

/**
 * Register the create-user ability.
 */
function extrachill_users_register_create_user_ability() {
	wp_register_ability(
		'extrachill/create-user',
		array(
			'label'               => __( 'Create User', 'extrachill-users' ),
			'description'         => __( 'Create a new user account on community.extrachill.com. Generates username, sets onboarding meta, fires registration hooks, and tracks analytics.', 'extrachill-users' ),
			'category'            => 'extrachill-users',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'email'               => array(
						'type'        => 'string',
						'description' => __( 'User email address.', 'extrachill-users' ),
					),
					'password'            => array(
						'type'        => 'string',
						'description' => __( 'User password.', 'extrachill-users' ),
					),
					'username'            => array(
						'type'        => 'string',
						'description' => __( 'Auto-generated username (temporary until onboarding).', 'extrachill-users' ),
					),
					'from_join'           => array(
						'type'        => 'boolean',
						'description' => __( 'Whether user registered via /join flow.', 'extrachill-users' ),
					),
					'registration_page'   => array(
						'type'        => 'string',
						'description' => __( 'URL where registration occurred.', 'extrachill-users' ),
					),
					'registration_source' => array(
						'type'        => 'string',
						'description' => __( 'Source label (e.g. web, extrachill-app).', 'extrachill-users' ),
					),
					'registration_method' => array(
						'type'        => 'string',
						'description' => __( 'Method label (e.g. standard, google).', 'extrachill-users' ),
					),
					'role'                => array(
						'type'        => 'string',
						'description' => __( 'Role to assign on the community blog (e.g. subscriber). Defaults to the blog default_role when empty.', 'extrachill-users' ),
					),
					'unclaimed'           => array(
						'type'        => 'boolean',
						'description' => __( 'Mark the account unclaimed (ec_unclaimed=1) so it cannot be logged into until the user sets their password. Used by attribution-on-submission flows that create an account on a user\'s behalf.', 'extrachill-users' ),
					),
					'provisioned'         => array(
						'type'        => 'boolean',
						'description' => __( 'Whether the account was created on the user’s behalf rather than through signup. Suppresses the new-user registration hook and analytics event.', 'extrachill-users' ),
					),
					'referrer'            => array(
						'type'        => 'string',
						'description' => __( 'External referrer URL captured at registration (last-touch attribution). Optional.', 'extrachill-users' ),
					),
					'utm'                 => array(
						'type'        => 'object',
						'description' => __( 'UTM query parameters (utm_source/medium/campaign/term/content) captured at registration. Optional.', 'extrachill-users' ),
					),
				),
				'required'   => array( 'email', 'password', 'username' ),
			),
			'output_schema'       => array(
				'type'        => 'integer',
				'description' => __( 'The created user ID.', 'extrachill-users' ),
			),
			'execute_callback'    => 'extrachill_users_ability_create_user',
			'permission_callback' => '__return_true',
			'meta'                => array(
				'show_in_rest' => false,
				'annotations'  => array(
					'readonly'    => false,
					'idempotent'  => false,
					'destructive' => false,
				),
			),
		)
	);
}

/**
 * Canonical UTM parameter keys captured for source attribution.
 *
 * @return string[] The five standard UTM parameter names (without the utm_ prefix).
 */
function extrachill_users_utm_keys() {
	return array( 'source', 'medium', 'campaign', 'term', 'content' );
}

/**
 * Sanitize a raw UTM array down to the canonical keys with text-field values.
 *
 * Accepts either short keys (source, medium, ...) or full keys (utm_source, ...).
 * Drops anything outside the canonical set and any empty values so the stored
 * payload contains only meaningful, attributable parameters.
 *
 * @param mixed $raw Raw UTM input (expected associative array; anything else yields empty).
 * @return array Sanitized map of short-key => value, possibly empty.
 */
function extrachill_users_sanitize_utm( $raw ) {
	if ( ! is_array( $raw ) ) {
		return array();
	}

	$clean = array();
	foreach ( extrachill_users_utm_keys() as $key ) {
		$value = '';
		if ( isset( $raw[ $key ] ) ) {
			$value = $raw[ $key ];
		} elseif ( isset( $raw[ 'utm_' . $key ] ) ) {
			$value = $raw[ 'utm_' . $key ];
		}

		$value = sanitize_text_field( (string) $value );
		if ( '' !== $value ) {
			$clean[ $key ] = $value;
		}
	}

	return $clean;
}

/**
 * Roll back a user created by the create-user ability.
 *
 * Multisite requires network deletion. Removing the user from only the
 * Community site would leave the generated-password global account intact.
 *
 * @param int $user_id User ID to delete.
 * @return bool Whether the user no longer exists.
 */
function extrachill_users_rollback_created_user( $user_id ) {
	$existing_user = get_userdata( $user_id );
	if ( ! $existing_user ) {
		return true;
	}

	if ( is_multisite() ) {
		if ( ! function_exists( 'wpmu_delete_user' ) ) {
			require_once ABSPATH . 'wp-admin/includes/ms.php';
		}
		wpmu_delete_user( $user_id );
	} else {
		if ( ! function_exists( 'wp_delete_user' ) ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
		}
		wp_delete_user( $user_id );
	}

	return ! get_userdata( $user_id );
}

/**
 * Create a community user account.
 *
 * Switches to the community blog, creates the WordPress user, sets onboarding
 * meta, and emits registration signals for signups only.
 *
 * @param array $input Account fields and optional signup attribution or provisioning flags (see the ability schema).
 * @return int|WP_Error User ID on success, WP_Error on failure.
 */
function extrachill_users_ability_create_user( $input ) {
	$username            = isset( $input['username'] ) ? $input['username'] : '';
	$password            = isset( $input['password'] ) ? $input['password'] : '';
	$email               = isset( $input['email'] ) ? $input['email'] : '';
	$from_join           = isset( $input['from_join'] ) ? (bool) $input['from_join'] : false;
	$registration_page   = isset( $input['registration_page'] ) ? $input['registration_page'] : '';
	$registration_source = isset( $input['registration_source'] ) ? sanitize_text_field( (string) $input['registration_source'] ) : '';
	$registration_method = isset( $input['registration_method'] ) ? $input['registration_method'] : '';
	$role                = isset( $input['role'] ) ? sanitize_text_field( (string) $input['role'] ) : '';
	$unclaimed           = ! empty( $input['unclaimed'] );
	$provisioned         = ! empty( $input['provisioned'] );
	$defer_registration  = $unclaimed && ! $provisioned && 'email_only' === $registration_method;
	$referrer            = isset( $input['referrer'] ) ? esc_url_raw( (string) $input['referrer'] ) : '';
	$utm                 = extrachill_users_sanitize_utm( isset( $input['utm'] ) ? $input['utm'] : array() );

	if ( empty( $username ) || empty( $password ) || empty( $email ) ) {
		return new WP_Error( 'missing_fields', 'Username, password, and email are required.' );
	}

	// Public signup supplies an attribution label too; it is not an invitation.
	$is_team_invite = 'team_invite' === $registration_source
		&& ( current_user_can( 'manage_network_options' ) || ( defined( 'WP_CLI' ) && WP_CLI ) );

	// Switch to community blog if needed.
	$current_blog_id   = get_current_blog_id();
	$switched          = false;
	$community_blog_id = ec_get_blog_id( 'community' );

	if ( $community_blog_id && $current_blog_id !== $community_blog_id ) {
		switch_to_blog( $community_blog_id );
		$switched = true;
	}

	try {
		$user_id = wp_create_user( $username, $password, $email );

		if ( ! is_wp_error( $user_id ) && $unclaimed ) {
			update_user_meta( $user_id, 'ec_unclaimed', 1 );

			if ( '1' !== (string) get_user_meta( $user_id, 'ec_unclaimed', true ) ||
				( $defer_registration && ! update_user_meta( $user_id, '_ec_pending_email_registration', '1' ) ) ) {
				$rolled_back = extrachill_users_rollback_created_user( $user_id );

				if ( ! $rolled_back ) {
					return new WP_Error(
						'unclaimed_state_reconciliation_required',
						'Unable to store the unclaimed account state or roll back the created account. Manual reconciliation is required.',
						array(
							'status'         => 500,
							'classification' => 'manual_reconciliation',
							'retryable'      => false,
							'user_id'        => $user_id,
						)
					);
				}

				return new WP_Error(
					'unclaimed_state_persistence_failed',
					'Unable to store the unclaimed account state. The created account was rolled back.',
					array(
						'status'         => 500,
						'classification' => 'rolled_back',
						'retryable'      => false,
					)
				);
			}
		}

		if ( ! is_wp_error( $user_id ) ) {
			if ( ! empty( $registration_page ) ) {
				update_user_meta( $user_id, 'registration_page', esc_url_raw( (string) $registration_page ) );
			}

			if ( ! empty( $registration_source ) ) {
				update_user_meta( $user_id, 'registration_source', sanitize_text_field( (string) $registration_source ) );
			}

			if ( ! empty( $registration_method ) ) {
				update_user_meta( $user_id, 'registration_method', sanitize_text_field( (string) $registration_method ) );
			}

			// Explicit role override. wp_create_user() assigns the blog default_role
			// (subscriber on the community blog); callers that need a specific role —
			// e.g. event-submission attribution creating a locked subscriber account —
			// pass `role` to pin it. Runs in the switched (community) context so the
			// role lands on the right blog's capabilities meta.
			if ( ! empty( $role ) ) {
				$user = new WP_User( $user_id );
				$user->set_role( $role );
			}

			// Source attribution (last-touch): persist the external referrer and any
			// UTM parameters captured at registration so new-member growth can be
			// attributed to its traffic source. Both are optional and absent for
			// legacy/internal-only signups.
			if ( ! empty( $referrer ) ) {
				update_user_meta( $user_id, 'registration_referrer', $referrer );
			}

			if ( ! empty( $utm ) ) {
				update_user_meta( $user_id, 'registration_utm', $utm );
			}

			if ( function_exists( 'ec_mark_user_for_onboarding' ) ) {
				ec_mark_user_for_onboarding( $user_id, $from_join );
			} else {
				update_user_meta( $user_id, 'onboarding_completed', '0' );
				update_user_meta( $user_id, 'onboarding_from_join', $from_join ? '1' : '0' );
			}

			update_user_meta( $user_id, 'welcome_email_sent', '0' );
		}
	} finally {
		if ( $switched ) {
			restore_current_blog();
		}
	}

	if ( ! is_wp_error( $user_id ) && $is_team_invite ) {
		ec_users_set_team_tier( (int) $user_id, 'pending', true );
	}

	if ( ! is_wp_error( $user_id ) && ! $provisioned && ! $defer_registration ) {
		ec_users_emit_registration( $user_id, $registration_page, $registration_source, $registration_method, $referrer, $utm );
	}

	return $user_id;
}

/**
 * Finalize registrations deferred at email-only account creation. Consuming
 * the marker makes confirmation and password claim mutually idempotent and
 * avoids emitting a second event for accounts created before deferral existed.
 *
 * @param int $user_id Verified account ID.
 */
function ec_users_complete_email_registration( int $user_id ): void {
	if ( ! delete_user_meta( $user_id, '_ec_pending_email_registration', '1' ) ) {
		return;
	}

	$utm = get_user_meta( $user_id, 'registration_utm', true );
	ec_users_emit_registration(
		$user_id,
		(string) get_user_meta( $user_id, 'registration_page', true ),
		(string) get_user_meta( $user_id, 'registration_source', true ),
		'email_only',
		(string) get_user_meta( $user_id, 'registration_referrer', true ),
		is_array( $utm ) ? $utm : array()
	);
}

/**
 * Emit the registration signals once the signup is complete.
 *
 * @param int    $user_id             User ID.
 * @param string $registration_page  Original signup page.
 * @param string $registration_source Signup source label.
 * @param string $registration_method Signup method label.
 * @param string $referrer            Original referrer.
 * @param array  $utm                 Original UTM attribution.
 */
function ec_users_emit_registration( $user_id, $registration_page, $registration_source, $registration_method, $referrer, $utm ): void {
	/**
	 * Fires after a new user signs up via Extra Chill, not when provisioned on their behalf.
	 *
	 * @param int    $user_id             User ID.
	 * @param string $registration_page   URL where registration occurred.
	 * @param string $registration_source Source label (e.g. web, extrachill-app).
	 * @param string $registration_method Method label (e.g. standard, google).
	 */
	do_action( 'extrachill_new_user_registered', $user_id, $registration_page, $registration_source, $registration_method );

	// Analytics is optional; probing a missing ability raises a WP 6.9+ notice.
	if ( ! function_exists( 'wp_has_ability' ) || ! wp_has_ability( 'extrachill/track-analytics-event' ) ) {
		return;
	}

	$event_data = array(
		'user_id' => $user_id,
		'source'  => $registration_source,
		'method'  => $registration_method,
	);
	if ( ! empty( $referrer ) ) {
		$event_data['referrer'] = $referrer;
	}
	if ( ! empty( $utm ) ) {
		$event_data['utm'] = $utm;
	}

	wp_get_ability( 'extrachill/track-analytics-event' )->execute(
		array(
			'event_type' => 'user_registration',
			'event_data' => $event_data,
			'source_url' => $registration_page,
		)
	);
}
