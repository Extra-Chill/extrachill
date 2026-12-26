<?php
/**
 * Guest attendance abilities (Extra-Chill/extrachill#2293).
 *
 * - `extrachill/guest-mark-event`: mark attendance with only an email. The
 *   mark is recorded as pending confirmation; see
 *   inc/concert-tracking/guest-attendance.php.
 * - `extrachill/record-guest-attendance-prompt`: record that a logged-out
 *   visitor opened the inline email step, or reached a `step` in it
 *   (anonymous funnel events).
 *
 * Both are hidden from the generic Abilities REST runner. The public write
 * boundary (Turnstile, per-client rate limits) is the dedicated
 * extrachill-api adapter under `extrachill/v1`.
 *
 * @package ExtraChill\Users
 */

defined( 'ABSPATH' ) || exit;

add_action( 'wp_abilities_api_init', 'extrachill_users_register_guest_attendance_abilities' );

/**
 * Register the guest attendance abilities.
 */
function extrachill_users_register_guest_attendance_abilities() {
	$event_properties = array(
		'event_id'          => array(
			'type'        => 'integer',
			'description' => __( 'Event post ID.', 'extrachill-users' ),
		),
		'blog_id'           => array(
			'type'        => 'integer',
			'description' => __( 'Blog ID. Defaults to the events blog.', 'extrachill-users' ),
			'default'     => 0,
		),
		'analytics_context' => array(
			'type'        => 'string',
			'enum'        => EC_USERS_ATTENDANCE_ANALYTICS_CONTEXTS,
			'description' => __( 'Optional path attribution. Analytics only.', 'extrachill-users' ),
		),
	);

	wp_register_ability(
		'extrachill/guest-mark-event',
		array(
			'label'               => __( 'Guest Mark Event', 'extrachill-users' ),
			'description'         => __( 'Mark attendance with only an email. Reuses or creates an email-only account, records the mark as pending confirmation, and emails a signed confirm link that confirms the mark and claims the account. Optionally asks for the event city\'s weekly digest.', 'extrachill-users' ),
			'category'            => 'extrachill-users',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => $event_properties + array(
					'email'         => array(
						'type'        => 'string',
						'description' => __( 'Email address.', 'extrachill-users' ),
					),
					'digest_opt_in' => array(
						'type'        => 'boolean',
						'description' => __( 'Also ask for the event city\'s weekly Local Scene digest. Off unless the visitor ticked it.', 'extrachill-users' ),
						'default'     => false,
					),
					'referrer'      => array(
						'type'        => 'string',
						'description' => __( 'Optional external referrer URL for attribution.', 'extrachill-users' ),
					),
					'utm'           => array(
						'type'        => 'object',
						'description' => __( 'Optional UTM parameters for attribution.', 'extrachill-users' ),
					),
				),
				'required'             => array( 'event_id', 'email' ),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'status' => array( 'type' => 'string' ),
				),
				'required'   => array( 'status' ),
			),
			'execute_callback'    => 'extrachill_users_ability_guest_mark_event',
			// Public write boundary (Turnstile) is the dedicated extrachill-api route.
			'permission_callback' => '__return_true',
			'meta'                => array(
				'show_in_rest' => false,
				'annotations'  => array(
					'readonly'     => false,
					'idempotent'   => true,
					'destructive'  => false,
					'instructions' => __( 'Always returns { status: check_inbox } on success. Never reveals whether the email had an account, was throttled, or had already confirmed.', 'extrachill-users' ),
				),
			),
		)
	);

	wp_register_ability(
		'extrachill/record-guest-attendance-prompt',
		array(
			'label'               => __( 'Record Guest Attendance Prompt', 'extrachill-users' ),
			'description'         => __( 'Record that a logged-out visitor opened the inline email step on an attendance button, or the step they then reached in it. Anonymous: carries only the event.', 'extrachill-users' ),
			'category'            => 'extrachill-users',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => $event_properties + array(
					'step' => array(
						'type'        => 'string',
						'enum'        => EC_USERS_GUEST_ATTENDANCE_STEPS,
						'description' => __( 'Step reached in the open email step. Omit to record that it opened.', 'extrachill-users' ),
					),
				),
				'required'             => array( 'event_id' ),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'status' => array( 'type' => 'string' ),
				),
				'required'   => array( 'status' ),
			),
			'execute_callback'    => 'extrachill_users_ability_record_guest_attendance_prompt',
			// Public write boundary (rate limit) is the dedicated extrachill-api route.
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
 * Guest mark ability callback.
 *
 * @param array $input Ability input.
 * @return array|WP_Error
 */
function extrachill_users_ability_guest_mark_event( array $input ) {
	return ec_users_guest_mark_event(
		(string) ( $input['email'] ?? '' ),
		(int) ( $input['event_id'] ?? 0 ),
		(int) ( $input['blog_id'] ?? 0 ),
		array(
			'digest_opt_in' => true === ( $input['digest_opt_in'] ?? false ),
			'referrer'      => (string) ( $input['referrer'] ?? '' ),
			'utm'           => is_array( $input['utm'] ?? null ) ? $input['utm'] : array(),
			'context'       => (string) ( $input['analytics_context'] ?? '' ),
		)
	);
}

/**
 * Guest prompt ability callback.
 *
 * @param array $input Ability input.
 * @return array|WP_Error
 */
function extrachill_users_ability_record_guest_attendance_prompt( array $input ) {
	return ec_users_record_guest_attendance_prompt(
		(int) ( $input['event_id'] ?? 0 ),
		(int) ( $input['blog_id'] ?? 0 ),
		(string) ( $input['analytics_context'] ?? '' ),
		(string) ( $input['step'] ?? '' )
	);
}
