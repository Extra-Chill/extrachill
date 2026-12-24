<?php
/**
 * Which plugin owns the festival callbacks, by Data Machine Events version and load order.
 *
 * Managed WordPress always loads the current Data Machine Events, so each
 * scenario boots Events in its own process with only the symbols that version has.
 *
 * @package ExtraChillEvents\Tests
 */

// phpcs:disable -- Doubles for several versions of another plugin share this isolated script.

namespace {
	$ec_ours     = array(
		'datamachine_duplicate_strategies'           => array( 'ExtraChill_Events_Festival_Duplicate_Strategy::add_strategy' ),
		'data_machine_events_parse_venue_name'       => array( 'ExtraChill_Events_Festivals::parse_venue_name' ),
		'data_machine_events_multi_valued_taxonomies' => array( 'ExtraChill_Events_Festivals::multi_valued_taxonomies' ),
		'data_machine_events_term_checks'            => array( 'ExtraChill_Events_Festivals::term_checks' ),
	);
	$ec_defaults = array(
		'datamachine_duplicate_strategies'           => array(),
		'data_machine_events_parse_venue_name'       => array( 'DataMachineEvents\Core\FestivalTermDefaults::parseVenueName' ),
		'data_machine_events_multi_valued_taxonomies' => array( 'DataMachineEvents\Core\FestivalTermDefaults::multiValuedTaxonomies' ),
		'data_machine_events_term_checks'            => array( 'DataMachineEvents\Core\FestivalTermDefaults::termChecks' ),
	);
	$ec_checks   = array( 'data_machine_events_term_checks' => $ec_defaults['data_machine_events_term_checks'] );
	$ec_expected = array(
		'absent'           => array_fill_keys( array_keys( $ec_ours ), array() ),
		'before-extension' => $ec_defaults,
		'without-interface' => array_merge( $ec_ours, $ec_checks ),
		'without-defaults' => $ec_ours,
		'dme-loads-first'  => $ec_ours,
		'dme-loads-last'   => $ec_ours,
	);

	$ec_scenario = $argv[1] ?? '';
	if ( '' === $ec_scenario ) {
		foreach ( $ec_expected as $ec_name => $ec_owners ) {
			$ec_output = array();
			exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' ' . escapeshellarg( $ec_name ) . ' 2>&1', $ec_output, $ec_exit );
			$ec_result = json_decode( (string) end( $ec_output ), true );
			if ( 0 !== $ec_exit || array( 'owners' => $ec_owners, 'failures' => array() ) !== $ec_result ) {
				throw new RuntimeException( "Festival ownership, {$ec_name}: " . implode( "\n", $ec_output ) );
			}
		}
		echo "PASS: one plugin owns the festival callbacks in every version and load order.\n";
		return;
	}

	/** Load the doubles of one version and register its default callbacks. */
	function ec_load_dme( string $scenario ): void {
		if ( 'absent' === $scenario ) {
			return;
		}
		if ( 'before-extension' === $scenario ) {
			eval( 'namespace DataMachineEvents\Core\DuplicateDetection; class EventDuplicateStrategy { private static function venueContext() {} private static function candidatePagesByDate() {} private static function duplicateResult() {} }' );
		} else {
			eval( 'namespace DataMachineEvents\Core\DuplicateDetection; class EventIdentity { public const MERGE_APPEND_TERMS = "append_terms"; } class EventDuplicateStrategy { public static function venueContext() {} public static function candidatePagesByDate() {} public static function duplicateResult() {} }' );
			eval( 'namespace DataMachineEvents\Core; final class EventTermContributions {}' );
		}
		if ( ! in_array( $scenario, array( 'before-extension', 'without-interface' ), true ) ) {
			eval( 'namespace DataMachineEvents\Core; interface EventTermCheck {}' );
		}
		if ( 'without-defaults' !== $scenario ) {
			$defaults = 'DataMachineEvents\Core\FestivalTermDefaults';
			add_filter( 'data_machine_events_parse_venue_name', array( $defaults, 'parseVenueName' ), 10, 3 );
			add_filter( 'data_machine_events_multi_valued_taxonomies', array( $defaults, 'multiValuedTaxonomies' ) );
			add_filter( 'data_machine_events_term_checks', array( $defaults, 'termChecks' ) );
		}
	}

	// The fixture defines the WordPress functions and boots Events; hoisted
	// functions of this file may call them once it is loading.
	if ( 'dme-loads-last' !== $ec_scenario ) {
		$GLOBALS['bootstrap_matrix_before_events'] = static fn() => ec_load_dme( $ec_scenario );
	}
	ob_start();
	require __DIR__ . '/fixtures/bootstrap-matrix.php';
	$ec_boot = json_decode( (string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR );
	if ( 'dme-loads-last' === $ec_scenario ) {
		ec_load_dme( $ec_scenario );
	}

	$ec_ran = 0;
	foreach ( $GLOBALS['bootstrap_matrix_hooks'] as $ec_hook ) {
		if ( 'plugins_loaded' === $ec_hook[0] && array( 'ExtraChill_Events_Festivals', 'take_over' ) === $ec_hook[1] ) {
			call_user_func( $ec_hook[1] );
			++$ec_ran;
		}
	}
	if ( 1 !== $ec_ran ) {
		throw new RuntimeException( "The takeover is hooked {$ec_ran} times." );
	}

	$ec_owners = array_fill_keys( array_keys( $ec_ours ), array() );
	foreach ( $GLOBALS['bootstrap_matrix_hooks'] as $ec_hook ) {
		if ( isset( $ec_owners[ $ec_hook[0] ] ) ) {
			$ec_owners[ $ec_hook[0] ][] = implode( '::', $ec_hook[1] );
		}
	}
	echo json_encode( array( 'owners' => $ec_owners, 'failures' => $ec_boot['provider_failures'] ) ), "\n";
}
