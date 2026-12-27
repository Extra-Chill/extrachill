<?php
/**
 * REST route: GET /wp-json/extrachill/v1/analytics/sessions
 *
 * Returns daily GA4 sessions from Data Machine Business.
 *
 * @package ExtraChillAPI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'extrachill_api_register_routes', 'extrachill_api_register_analytics_sessions_route' );

/** Register the daily sessions read route. */
function extrachill_api_register_analytics_sessions_route() {
	$date_arg = array(
		'required'          => true,
		'type'              => 'string',
		'validate_callback' => 'extrachill_api_analytics_sessions_validate_date',
	);

	register_rest_route(
		'extrachill/v1',
		'/analytics/sessions',
		array(
			'methods'               => WP_REST_Server::READABLE,
			'callback'              => 'extrachill_api_analytics_sessions_handler',
			'permission_callback'   => 'extrachill_api_analytics_reports_permission_check',
			'_extrachill_abilities' => array( 'datamachine/google-analytics' ),
			'args'                  => array(
				'start_date' => $date_arg,
				'end_date'   => $date_arg,
				'hostname'   => array(
					'type'              => 'string',
					'validate_callback' => 'extrachill_api_analytics_sessions_validate_hostname',
				),
			),
		)
	);
}

/**
 * Validate a calendar date in YYYY-MM-DD form.
 *
 * @param mixed $value Date argument.
 * @return bool
 */
function extrachill_api_analytics_sessions_validate_date( $value ) {
	return is_string( $value )
		&& preg_match( '/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $value, $parts )
		&& checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] );
}

/**
 * Accept canonical network hosts and active sites' configured home hosts.
 *
 * @param mixed $hostname Hostname argument.
 * @return bool
 */
function extrachill_api_analytics_sessions_validate_hostname( $hostname ) {
	if ( ! is_string( $hostname ) || '' === $hostname ) {
		return false;
	}

	if ( isset( ec_get_domain_map()[ $hostname ] ) ) {
		return true;
	}

	if ( is_multisite() ) {
		foreach ( ec_get_all_site_ids() as $site_id ) {
			if ( wp_parse_url( get_home_url( $site_id ), PHP_URL_HOST ) === $hostname ) {
				return true;
			}
		}
	}

	return false;
}

/**
 * Read daily sessions for the given dates and optional network hostname.
 *
 * @param WP_REST_Request $request Request object.
 * @return WP_REST_Response|WP_Error
 */
function extrachill_api_analytics_sessions_handler( WP_REST_Request $request ) {
	$start_date = $request->get_param( 'start_date' );
	$end_date   = $request->get_param( 'end_date' );
	if ( $start_date > $end_date ) {
		return new WP_Error( 'invalid_date_range', 'End date must be on or after start date.', array( 'status' => 400 ) );
	}

	$ability = wp_get_ability( 'datamachine/google-analytics' );
	if ( ! $ability ) {
		return new WP_Error( 'ability_not_found', 'Data Machine Business is required.', array( 'status' => 500 ) );
	}

	$input = array(
		'action'     => 'date_stats',
		'start_date' => $start_date,
		'end_date'   => $end_date,
	);

	$hostname = $request->get_param( 'hostname' );
	if ( null !== $hostname ) {
		$input['hostname'] = $hostname;
	}

	// date_stats defaults to one row per day in the requested window.
	$result = $ability->execute( $input );
	if ( is_wp_error( $result ) ) {
		return $result;
	}

	$response = array(
		'success' => (bool) ( $result['success'] ?? false ),
		'results' => array(),
	);

	if ( $response['success'] ) {
		foreach ( $result['results'] ?? array() as $row ) {
			$response['results'][] = array(
				'date'     => (string) $row['date'],
				'sessions' => (int) $row['sessions'],
			);
		}
	} elseif ( isset( $result['error'] ) ) {
		$response['error'] = (string) $result['error'];
	}

	return rest_ensure_response( $response );
}
