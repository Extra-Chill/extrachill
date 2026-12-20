<?php
/**
 * Browser adapter for the manual event submission funnel.
 *
 * @package ExtraChill\Analytics
 */

defined( 'ABSPATH' ) || exit;

/** Register the bounded browser write ability. */
function extrachill_analytics_register_track_event_submission_step_ability(): void {
	wp_register_ability(
		'extrachill/track-event-submission-step',
		array(
			'label'               => __( 'Track Event Submission Step', 'extrachill-analytics' ),
			'description'         => __( 'Record a manual event submission start or browser-side blocker without field values.', 'extrachill-analytics' ),
			'category'            => 'extrachill-analytics',
			'input_schema'        => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'properties'           => array(
					'reason'     => array(
						'type'  => 'string',
						'anyOf' => array(
							array(
								'type' => 'string',
								'enum' => EC_ANALYTICS_EVENT_SUBMISSION_BLOCKERS,
							),
							array(
								'type'    => 'string',
								'pattern' => EC_ANALYTICS_EVENT_SUBMISSION_TURNSTILE_ERROR_PATTERN,
							),
						),
					),
					'source_url' => array(
						'type'      => 'string',
						'maxLength' => 2048,
					),
				),
				'required'             => array( 'source_url' ),
			),
			'output_schema'       => array( 'type' => 'integer' ),
			'execute_callback'    => 'extrachill_analytics_ability_track_event_submission_step',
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
 * Record a client step through the shared browser admission gate.
 *
 * @param array $input Browser beacon input.
 * @return int|WP_Error Event ID, zero on failed write, or admission error.
 */
function extrachill_analytics_ability_track_event_submission_step( array $input ) {
	$data    = array( 'form' => EC_ANALYTICS_EVENT_SUBMISSION_FORM );
	$blocked = array_key_exists( 'reason', $input );
	if ( $blocked ) {
		$data['reason'] = $input['reason'];
	}

	return extrachill_analytics_ability_track_event(
		array(
			'event_type' => $blocked ? EC_ANALYTICS_EVENT_SUBMIT_BLOCKED : EC_ANALYTICS_EVENT_FORM_START,
			'event_data' => $data,
			'source_url' => $input['source_url'] ?? '',
		)
	);
}
