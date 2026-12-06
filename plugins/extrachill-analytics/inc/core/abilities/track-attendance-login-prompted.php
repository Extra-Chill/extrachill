<?php
/**
 * Browser adapter for the attendance funnel's login gate step.
 *
 * The logged-out attendance UI (extrachill-users) shows a login/signup gate;
 * this ability records that the gate was shown, so the drop-off between the
 * click, the gate, and `attendance_intent_resumed` is measurable.
 *
 * @package ExtraChill\Analytics
 */

defined( 'ABSPATH' ) || exit;

/** Register the bounded browser write ability. */
function extrachill_analytics_register_track_attendance_login_prompted_ability(): void {
	wp_register_ability(
		'extrachill/track-attendance-login-prompted',
		array(
			'label'               => __( 'Track Attendance Login Prompt', 'extrachill-analytics' ),
			'description'         => __( 'Record that the logged-out attendance UI showed its login/signup gate. Never records a user identity.', 'extrachill-analytics' ),
			'category'            => 'extrachill-analytics',
			'input_schema'        => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'properties'           => array(
					'event_id'   => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'blog_id'    => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'timing'     => array(
						'type' => 'string',
						'enum' => EC_ANALYTICS_ATTENDANCE_TIMINGS,
					),
					'action'     => array(
						'type' => 'string',
						'enum' => EC_ANALYTICS_ATTENDANCE_PROMPT_ACTIONS,
					),
					'context'    => array(
						'type' => 'string',
						'enum' => EC_ANALYTICS_ATTENDANCE_PROMPT_CONTEXTS,
					),
					'source_url' => array(
						'type'      => 'string',
						'maxLength' => 2048,
					),
				),
				'required'             => array( 'event_id', 'blog_id', 'timing', 'action', 'source_url' ),
			),
			'output_schema'       => array( 'type' => 'integer' ),
			'execute_callback'    => 'extrachill_analytics_ability_track_attendance_login_prompted',
			'permission_callback' => '__return_true',
			'meta'                => array(
				'show_in_rest' => true,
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
 * Record a login gate impression through the shared browser admission gate.
 *
 * @param array $input Browser beacon input.
 * @return int|WP_Error Event ID, zero on failed write, or admission error.
 */
function extrachill_analytics_ability_track_attendance_login_prompted( array $input ) {
	$data = array();
	foreach ( array( 'event_id', 'blog_id', 'timing', 'action', 'context' ) as $field ) {
		if ( array_key_exists( $field, $input ) ) {
			$data[ $field ] = $input[ $field ];
		}
	}

	return extrachill_analytics_ability_track_event(
		array(
			'event_type' => EC_ANALYTICS_EVENT_ATTENDANCE_LOGIN_PROMPTED,
			'event_data' => $data,
			'source_url' => $input['source_url'] ?? '',
		)
	);
}
