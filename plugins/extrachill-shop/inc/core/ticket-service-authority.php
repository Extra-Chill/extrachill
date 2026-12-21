<?php
/** Bounded Shop source authority for the Events ticket and seller-notification service operations. */
defined( 'ABSPATH' ) || exit;

function extrachill_shop_ticket_service_operations() {
	return function_exists( 'ec_ticket_service_endpoints' ) ? array_keys( ec_ticket_service_endpoints() ) : array();
}

function extrachill_shop_register_ticket_source_grants( array $grants ) {
	if ( ! function_exists( 'ec_ticket_service_endpoints' ) ) {
		return $grants;
	}

	// Network-provisioned keys by default; deployment constants remain an optional override.
	$auto   = function_exists( 'ec_cross_site_service_assertion_service_keys' ) ? ec_cross_site_service_assertion_service_keys( 'extrachill.events.tickets' ) : array(
		'active_key_id' => '',
		'keys'          => array(),
	);
	$keys   = defined( 'EXTRACHILL_SHOP_TICKET_SERVICE_ASSERTION_KEYS' ) ? EXTRACHILL_SHOP_TICKET_SERVICE_ASSERTION_KEYS : $auto['keys'];
	$active = defined( 'EXTRACHILL_SHOP_TICKET_SERVICE_ASSERTION_ACTIVE_KEY_ID' ) ? EXTRACHILL_SHOP_TICKET_SERVICE_ASSERTION_ACTIVE_KEY_ID : $auto['active_key_id'];
	$keys   = apply_filters( 'extrachill_shop_ticket_service_assertion_keys', $keys );
	$active = apply_filters( 'extrachill_shop_ticket_service_assertion_active_key_id', $active );
	$host   = wp_parse_url( (string) ec_get_site_url( 'events' ), PHP_URL_HOST );
	if ( ! is_array( $keys ) || ! is_string( $active ) || ! isset( $keys[ $active ] ) || ! $host || ! ec_get_blog_id( 'shop' ) || ! ec_get_blog_id( 'events' ) ) {
		return $grants; }
	foreach ( ec_ticket_service_endpoints() as $endpoint ) {
		$grants[] = $endpoint + array(
			'service_id'     => 'extrachill.events.tickets',
			'scope'          => 'extrachill/events:tickets',
			'source_site_id' => (int) ec_get_blog_id( 'shop' ),
			'target_site_id' => (int) ec_get_blog_id( 'events' ),
			'target_host'    => strtolower( $host ),
			'active_key_id'  => $active,
			'keys'           => $keys,
		);
	}
	return $grants;
}
add_filter( 'ec_cross_site_service_assertion_source_grants', 'extrachill_shop_register_ticket_source_grants' );

function extrachill_shop_execute_ticket_owner_ability( $operation, array $input ) {
	$endpoints = function_exists( 'ec_ticket_service_endpoints' ) ? ec_ticket_service_endpoints() : array();
	if ( ! isset( $endpoints[ $operation ] ) || ! function_exists( 'ec_cross_site_rest_request_http' ) ) {
		return new WP_Error( 'owner_runtime_unavailable', 'Ticket service unavailable.', array( 'status' => 503 ) );
	}

	$endpoint = $endpoints[ $operation ];
	$method   = $endpoint['method'];
	$args     = array(
		'user_id'           => 0,
		'service_assertion' => array(
			'service_id' => 'extrachill.events.tickets',
			'scope'      => 'extrachill/events:tickets',
		),
	);
	$args[ 'POST' === $method ? 'body' : 'query' ] = array( 'input' => $input );

	$result = ec_cross_site_rest_request_http( 'events', $method, $endpoint['route'], $args );
	if ( is_wp_error( $result ) && 'ec_service_assertion_unavailable' === $result->get_error_code() ) {
		// Events could not record the nonce, so the operation never ran.
		// Retry once with a fresh assertion. Do not retry ambiguous transport errors or rejected assertions.
		return ec_cross_site_rest_request_http( 'events', $method, $endpoint['route'], $args );
	}
	return $result;
}
