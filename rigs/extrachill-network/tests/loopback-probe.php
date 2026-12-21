<?php
function ec_rig_test_check( $condition, $message ) {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

$url = 'https://127.0.0.1/wp-json/rig-test/v1/marker?q=from%20parent';
$args = array(
	'headers' => array( 'hOsT' => 'events.example.test', 'Content-Type' => 'application/json' ),
	'body'    => '{"marker":"from child"}',
);
$site = get_site_by_path( 'events.example.test', '/' );
update_site_option( 'rig_loopback_parent', 'parent write' );
$denied = wp_remote_post( $url, $args );
ec_rig_test_check( 401 === wp_remote_retrieve_response_code( $denied ), 'The child must enforce REST permissions: ' . ( is_wp_error( $denied ) ? $denied->get_error_message() : wp_remote_retrieve_body( $denied ) ) );
$args['headers']['X-Rig-Test'] = 'fixture-secret';
$response = wp_remote_post( $url, $args );
ec_rig_test_check( 201 === wp_remote_retrieve_response_code( $response ), 'Expected the destination-only route to return 201.' );
ec_rig_test_check( 'child' === wp_remote_retrieve_header( $response, 'X-Rig-Test' ), 'Expected a case-insensitive response header.' );
ec_rig_test_check( array(
	'blog_id' => (int) $site->blog_id,
	'marker'  => 'from child',
	'query'   => 'from parent',
	'parent'  => 'parent write',
) === json_decode( wp_remote_retrieve_body( $response ), true ), 'Expected the child to see the target site, request payload and parent write.' );
ec_rig_test_check( 'from child' === get_blog_option( (int) $site->blog_id, 'rig_loopback_marker' ), 'Expected the child write to persist to the parent SQLite DB.' );
ec_rig_test_check( false === get_option( 'rig_loopback_marker' ), 'Expected the source site to remain unchanged.' );

// Call the preflight directly for negative cases so a regression never sends a network request.
$invalid = array(
	array( 'https://localhost/wp-json/', 'events.example.test' ),
	array( 'http://[::1]/wp-json/', 'events.example.test' ),
	array( 'http://127.1/wp-json/', 'events.example.test' ),
	array( 'https://127.0.0.1/', 'events.example.test' ),
	array( 'https://127.0.0.1/wp-json/', 'unknown.example.test' ),
	array( 'https://127.0.0.1/wp-json/', '' ),
);
foreach ( $invalid as list( $blocked_url, $host ) ) {
	$error = apply_filters( 'pre_http_request', false, array( 'method' => 'GET', 'blocking' => true, 'headers' => array( 'Host' => $host ) ), $blocked_url );
	ec_rig_test_check( is_wp_error( $error ) && 'ec_rig_loopback_blocked' === $error->get_error_code(), 'Expected loopback preflight to fail closed.' );
}
ec_rig_test_check( false === apply_filters( 'pre_http_request', false, array(), 'https://unrelated.example.test/' ), 'Unrelated hosts must not be affected.' );
$mapped = apply_filters( 'pre_http_request', false, array(), 'https://events.example.test/wp-json/' );
ec_rig_test_check( is_wp_error( $mapped ) && 'wp_codebox_mapped_host_egress_blocked' === $mapped->get_error_code(), 'Expected Codebox to retain mapped-domain blocking.' );
$failed = apply_filters( 'pre_http_request', false, $args + array( 'method' => 'POST', 'blocking' => true ), strtok( $url, '?' ) . '?q=abort' );
ec_rig_test_check( is_wp_error( $failed ) && 'ec_rig_loopback_failed' === $failed->get_error_code(), 'Expected a child failure to prevent network fallback.' );

$redirect_blocked = false;
try {
	do_action( 'requests-requests.before_redirect', 'https://127.0.0.1/wp-json/' );
} catch ( \WpOrg\Requests\Exception $e ) {
	$redirect_blocked = 'ec_rig_loopback_blocked' === $e->getType();
}
ec_rig_test_check( $redirect_blocked, 'Expected Requests redirects to loopback to be blocked.' );
echo 'RIG_LOOPBACK_SMOKE_PASSED';
