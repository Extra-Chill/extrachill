<?php
/**
 * Compare Shop's outbound ticket requests with WordPress core's run controller.
 *
 * @package ExtraChillShop
 */

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- CLI smoke reports failures to stderr.

use ExtraChillEvents\Abilities\TicketAbilities;
use ExtraChillEvents\Abilities\TicketSettlementAbilities;

$core_root = rtrim( (string) getenv( 'HOMEBOY_WORDPRESS_CORE_ROOT' ), '/\\' );
$core_rest = $core_root . '/wp-includes/rest-api/endpoints/';
if ( '' === $core_root || ! is_file( $core_rest . 'class-wp-rest-abilities-v1-run-controller.php' ) ) {
	fwrite( STDERR, "Set HOMEBOY_WORDPRESS_CORE_ROOT to a WordPress source tree with the Abilities REST API.\n" );
	exit( 1 );
}

require_once __DIR__ . '/bootstrap.php';
require_once dirname( __DIR__ ) . '/inc/core/ticket-service-authority.php';
require_once dirname( __DIR__, 2 ) . '/extrachill-events/inc/Abilities/TicketAbilities.php';
require_once dirname( __DIR__, 2 ) . '/extrachill-events/inc/core/priority-boost-service-authority.php';
require_once dirname( __DIR__, 2 ) . '/extrachill-events/inc/core/ticket-service-authority.php';
require_once dirname( __DIR__, 2 ) . '/extrachill-booking/inc/Core/BookingRepository.php';
require_once dirname( __DIR__, 2 ) . '/extrachill-booking/inc/Core/TicketSettlementService.php';
require_once dirname( __DIR__, 2 ) . '/extrachill-booking/inc/Core/TicketReconciliationService.php';
require_once dirname( __DIR__, 2 ) . '/extrachill-booking/inc/Abilities/TicketSettlementAbilities.php';
require_once $core_rest . 'class-wp-rest-controller.php';
require_once $core_rest . 'class-wp-rest-abilities-v1-run-controller.php';

// Capture the real registration arguments without booting a database or executing any ability.
( new TicketAbilities() )->register();
( new TicketSettlementAbilities() )->register();
$controller     = new WP_REST_Abilities_V1_Run_Controller();
$source_methods = array_column( extrachill_shop_register_ticket_source_grants( array() ), 'method', 'route' );
$target_methods = array_column( extrachill_events_ticket_target_grants(), 'method', 'route' );
$operations     = extrachill_shop_ticket_service_operations();
if ( 7 !== count( $operations ) || count( $operations ) !== count( $source_methods ) || $source_methods !== $target_methods ) {
	fwrite( STDERR, "Shop and Events must grant the same seven route/method pairs.\n" );
	exit( 1 );
}

foreach ( $operations as $operation ) {
	$ability     = 'extrachill/' . $operation;
	$annotations = $GLOBALS['test_abilities'][ $ability ]['meta']['annotations'] ?? null;
	$input       = array( 'order_reference' => 'cs_test' );

	$GLOBALS['test_owner_calls'] = array();
	extrachill_shop_execute_ticket_owner_ability( $operation, $input );
	$call = $GLOBALS['test_owner_calls'][0] ?? null;
	if ( ! is_array( $annotations ) || ! $call || true !== $controller->validate_request_method( $call['method'], $annotations ) ) {
		fwrite( STDERR, "Shop did not send the method WordPress requires for {$ability}.\n" );
		exit( 1 );
	}

	$input_key = 'POST' === $call['method'] ? 'body' : 'query';
	$other_key = 'POST' === $call['method'] ? 'query' : 'body';
	if ( 'events' !== $call['site'] || '/wp-abilities/v1/abilities/' . $ability . '/run' !== $call['route']
		|| ( $source_methods[ $call['route'] ] ?? null ) !== $call['method']
		|| ( $call['args'][ $input_key ] ?? null ) !== array( 'input' => $input ) || isset( $call['args'][ $other_key ] ) ) {
		fwrite( STDERR, "Shop did not send {$ability} with its signed route, method, and input placement.\n" );
		exit( 1 );
	}
}
echo "PASS: WordPress core accepted the methods for all seven Shop ticket service operations.\n";
