<?php
/**
 * Shared contract for Shop's signed calls to Events ticket abilities.
 *
 * @package ExtraChillNetwork
 */

defined( 'ABSPATH' ) || exit;

/**
 * Return the annotations for the bounded service operations, keyed by ability slug.
 *
 * Shop does not load the Events or Booking ability registry. The owners use
 * these same annotations at registration so both runtimes can agree offline.
 *
 * @return array<string,array<string,bool>>
 */
function ec_ticket_service_annotations(): array {
	$write = array(
		'readonly'    => false,
		'idempotent'  => true,
		'destructive' => false,
	);

	return array(
		// Seller lookup reads only, but uses POST to carry the ticket service assertion.
		'get-event-ticket-seller'       => $write,
		'issue-ticket-passes'           => $write,
		'get-ticket-order-status'       => array( 'readonly' => true ) + $write,
		'revoke-ticket-passes'          => array( 'destructive' => true ) + $write,
		'restore-ticket-passes'         => $write,
		'record-checkout-ticket-sales'  => $write,
		'notify-commerce-seller'        => $write,
		// A resend can email the buyer again on each call.
		'resend-ticket-pass-emails'     => array( 'idempotent' => false ) + $write,
		'email-recovered-ticket-passes' => array( 'idempotent' => false ) + $write,
	);
}

/**
 * Build the signed run routes and methods for the ticket service.
 *
 * @return array<string,array{method:string,route:string}> Routes keyed by ability slug.
 */
function ec_ticket_service_endpoints(): array {
	$endpoints = array();
	foreach ( ec_ticket_service_annotations() as $operation => $annotations ) {
		// Match WP_REST_Abilities_V1_Run_Controller::validate_request_method().
		$method = 'POST';
		if ( $annotations['readonly'] ) {
			$method = 'GET';
		} elseif ( $annotations['destructive'] && $annotations['idempotent'] ) {
			$method = 'DELETE';
		}

		$endpoints[ $operation ] = array(
			'method' => $method,
			'route'  => '/wp-abilities/v1/abilities/extrachill/' . $operation . '/run',
		);
	}
	return $endpoints;
}
