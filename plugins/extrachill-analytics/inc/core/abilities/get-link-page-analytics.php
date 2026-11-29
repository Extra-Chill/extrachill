<?php
/**
 * Read aggregated analytics for a Link Page over a configurable date range.
 *
 * @package ExtraChill\Analytics
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

/** Register the Link Page analytics ability. */
function extrachill_analytics_register_get_link_page_analytics_ability(): void {
	wp_register_ability(
		'extrachill/get-link-page-analytics',
		array(
			'label'               => __( 'Get Link Page Analytics', 'extrachill-analytics' ),
			'description'         => __( 'Returns aggregated analytics data for a Link Page.', 'extrachill-analytics' ),
			'category'            => 'extrachill-analytics',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'link_page_id' => array(
						'type'        => 'integer',
						'description' => __( 'The link page post ID.', 'extrachill-analytics' ),
					),
					'date_range'   => array(
						'type'        => 'integer',
						'description' => __( 'Number of days to query. Defaults to 30.', 'extrachill-analytics' ),
						'default'     => 30,
					),
					'start_date'   => array(
						'type'        => 'string',
						'description' => __( 'Inclusive start date in Y-m-d format. Requires end_date.', 'extrachill-analytics' ),
					),
					'end_date'     => array(
						'type'        => 'string',
						'description' => __( 'Inclusive end date in Y-m-d format. Requires start_date.', 'extrachill-analytics' ),
					),
				),
				'required'   => array( 'link_page_id' ),
			),
			'output_schema'       => array(
				'type'        => 'object',
				'description' => __( 'Aggregated analytics data for the link page.', 'extrachill-analytics' ),
			),
			'execute_callback'    => 'extrachill_analytics_ability_get_link_page_analytics',
			'permission_callback' => 'extrachill_analytics_can_read_link_page_analytics',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => true,
					'idempotent'  => true,
					'destructive' => false,
				),
			),
		)
	);
}

/** Check the same owner authority used by other Link Page operations. */
function extrachill_analytics_can_read_link_page_analytics( $input ): bool {
	$link_page_id = (int) ( $input['link_page_id'] ?? 0 );
	return is_user_logged_in() && $link_page_id > 0 && function_exists( 'ec_prepare_link_page_operation' )
		&& ! is_wp_error( ec_prepare_link_page_operation( $link_page_id, 'read-analytics' ) );
}

/** Read analytics through the shared provider after ability authorization. */
function extrachill_analytics_ability_get_link_page_analytics( array $input ) {
	$link_page_id = (int) $input['link_page_id'];
	$date_range   = isset( $input['date_range'] ) ? (int) $input['date_range'] : 30;
	$date_window  = extrachill_analytics_resolve_date_range( $input, 90 );

	if ( is_wp_error( $date_window ) ) {
		return $date_window;
	}

	$result = apply_filters( 'extrachill_get_link_page_analytics', null, $link_page_id, $date_range, $date_window );
	if ( is_wp_error( $result ) || is_array( $result ) ) {
		return $result;
	}
	return new WP_Error( 'analytics_unavailable', __( 'Analytics data could not be retrieved.', 'extrachill-analytics' ), array( 'status' => 500 ) );
}
