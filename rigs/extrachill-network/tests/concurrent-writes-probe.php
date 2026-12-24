<?php
/**
 * Request workers, nested loopback children and this process write to one
 * table at once. Prints a report; loopback-smoke.mjs asserts it.
 */
global $wpdb;
$rounds = __ROUNDS__;
$wpdb->query( 'CREATE TABLE rig_writes (id bigint(20) NOT NULL AUTO_INCREMENT, token varchar(191) NOT NULL, PRIMARY KEY (id))' );
$pdo    = $wpdb->dbh->get_connection()->get_pdo();
$report = array(
	'journal_mode'    => $pdo->query( 'PRAGMA journal_mode' )->fetchColumn(),
	'busy_timeout'    => $pdo->query( 'PRAGMA busy_timeout' )->fetchColumn(),
	'attempts'        => 0,
	'errors'          => array(),
	'shared_pids'     => array(),
	'slowest_request' => 0,
);

$handle = static function ( $token, $depth ) {
	$curl = curl_init( 'http://127.0.0.1:__PORT__/wp-json/rig-test/v1/write' );
	curl_setopt_array( $curl, array(
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_TIMEOUT        => 80,
		CURLOPT_POSTFIELDS     => wp_json_encode( array( 'token' => $token, 'depth' => $depth ) ),
		CURLOPT_HTTPHEADER     => array( 'Content-Type: application/json', 'Host: main.example.test' ),
	) );
	return $curl;
};
// Playground answers its first request with a login redirect.
curl_exec( $handle( 'warmup', 0 ) );
$wpdb->query( 'DELETE FROM rig_writes' );

$tokens = array();
for ( $round = 0; $round < $rounds; $round++ ) {
	$multi   = curl_multi_init();
	$handles = array();
	for ( $i = 0; $i < 3; $i++ ) {
		$handles[ $i ] = $handle( "r$round.k$i", 2 );
		curl_multi_add_handle( $multi, $handles[ $i ] );
	}
	$batch = 0;
	do {
		curl_multi_exec( $multi, $running );
		$token = "r$round.main" . $batch++;
		for ( $i = 0; $i < 2; $i++ ) {
			$tokens[] = "$token:$i";
		}
		$report['errors'] = array_merge( $report['errors'], ec_rig_test_write( $token, 2 ) );
		curl_multi_select( $multi, 0.02 );
	} while ( $running );

	$pids = array( getmypid() );
	foreach ( $handles as $i => $curl ) {
		$body   = curl_multi_getcontent( $curl );
		$result = json_decode( (string) $body, true );
		$report['slowest_request'] = max( $report['slowest_request'], round( curl_getinfo( $curl, CURLINFO_TOTAL_TIME ), 2 ) );
		if ( 200 !== curl_getinfo( $curl, CURLINFO_HTTP_CODE ) || ! isset( $result['tokens'] ) ) {
			$report['errors'][] = "request r$round.k$i: HTTP " . curl_getinfo( $curl, CURLINFO_HTTP_CODE ) . ' ' . curl_error( $curl ) . ' ' . substr( (string) $body, 0, 300 );
			continue;
		}
		$pids             = array_merge( $pids, $result['pids'] );
		$report['errors'] = array_merge( $report['errors'], $result['errors'] );
		foreach ( $result['tokens'] as $token ) {
			for ( $n = 0; $n < 10; $n++ ) {
				$tokens[] = "$token:$n";
			}
		}
	}
	// All of these processes were alive together, so no id may repeat.
	$report['shared_pids'][] = array_keys( array_filter( array_count_values( $pids ), static fn( $uses ) => $uses > 1 ) );
}

$rows                 = $wpdb->get_col( 'SELECT token FROM rig_writes' );
$report['attempts']   = count( $tokens );
$report['rows']       = count( $rows );
$report['lost']       = array_values( array_diff( $tokens, $rows ) );
$report['duplicated'] = array_keys( array_filter( array_count_values( $rows ), static fn( $uses ) => $uses > 1 ) );
$report['integrity']  = $pdo->query( 'PRAGMA integrity_check' )->fetchColumn();
echo 'RIG_WRITES<<' . base64_encode( wp_json_encode( $report ) ) . '>>';
