<?php
/**
 * Network-wide signup engagement report ability.
 *
 * @package ExtraChill\Analytics
 */

defined( 'ABSPATH' ) || exit;

/** Register the read-only signup cohorts ability. */
function extrachill_analytics_register_signup_cohorts_ability(): void {
	wp_register_ability(
		'extrachill/get-signup-cohorts',
		array(
			'label'               => __( 'Get Signup Cohorts', 'extrachill-analytics' ),
			'description'         => __( 'Show post-signup engagement and next-step drop-off by signup week and entry path.', 'extrachill-analytics' ),
			'category'            => 'extrachill-analytics',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'weeks'  => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 52,
						'default' => 8,
					),
					'source' => array( 'type' => 'string' ),
				),
			),
			'output_schema'       => array( 'type' => 'object' ),
			'execute_callback'    => 'extrachill_analytics_compute_signup_cohorts',
			'permission_callback' => 'extrachill_analytics_can_read_reports',
			'meta'                => array(
				'show_in_rest' => false,
				'annotations'  => array(
					'readonly'    => true,
					'idempotent'  => true,
					'destructive' => false,
				),
			),
		)
	);
}
