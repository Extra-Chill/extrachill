<?php
/**
 * Standalone tests for cross-site REST transport fallback.
 */

if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $text ) {
		return trim( strip_tags( (string) $text ) );
	}
}

define( 'ABSPATH', __DIR__ . '/' );
define( 'AUTH_SALT', 'cross-site-rest-test-salt' );

$GLOBALS['csr_blog_id']         = 2;
$GLOBALS['csr_blog_stack']      = array();
$GLOBALS['csr_current_user_id'] = 17;
$GLOBALS['csr_http_requests']   = array();
$GLOBALS['csr_http_responses']  = array();
$GLOBALS['csr_in_process']      = array();
$GLOBALS['csr_ability_notices'] = array();
$GLOBALS['csr_abilities']       = array( 'example/shared-ability' );
$GLOBALS['csr_routes']          = array(
	'/example/v1/shared' => array( 'shared' => true ),
);

class WP_Error {
	private string $code;
	private string $message;
	private $data;

	public function __construct( $code, $message, $data = null ) {
		$this->code    = (string) $code;
		$this->message = (string) $message;
		$this->data    = $data;
	}

	public function get_error_code() {
		return $this->code;
	}

	public function get_error_message() {
		return $this->message;
	}

	public function get_error_data() {
		return $this->data;
	}
}

class WP_REST_Request {
	private string $method;
	private string $route;
	private array $headers  = array();
	private array $query    = array();
	private string $body    = '';

	public function __construct( $method, $route ) {
		$this->method = (string) $method;
		$this->route  = (string) $route;
	}

	public function add_header( $name, $value ) {
		$this->headers[ $name ] = $value;
	}

	public function set_header( $name, $value ) {
		$this->headers[ $name ] = $value;
	}

	public function set_query_params( $query ) {
		$this->query = $query;
	}

	public function set_body( $body ) {
		$this->body = (string) $body;
	}

	public function get_route() {
		return $this->route;
	}
}

class CrossSiteRestResponse {
	private $data;
	private ?WP_Error $error;

	public function __construct( $data = null, ?WP_Error $error = null ) {
		$this->data  = $data;
		$this->error = $error;
	}

	public function is_error() {
		return null !== $this->error;
	}

	public function as_error() {
		return $this->error;
	}

	public function get_data() {
		return $this->data;
	}
}

function add_filter() {}

function apply_filters( $hook, $value ) {
	unset( $hook );
	return $value;
}

function is_wp_error( $value ) {
	return $value instanceof WP_Error;
}

function wp_has_ability( $name ) {
	return in_array( $name, $GLOBALS['csr_abilities'], true );
}

function get_current_blog_id() {
	return $GLOBALS['csr_blog_id'];
}

function switch_to_blog( $blog_id ) {
	$GLOBALS['csr_blog_stack'][] = $GLOBALS['csr_blog_id'];
	$GLOBALS['csr_blog_id']      = (int) $blog_id;
	return true;
}

function restore_current_blog() {
	$GLOBALS['csr_blog_id'] = array_pop( $GLOBALS['csr_blog_stack'] );
	return true;
}

function get_current_user_id() {
	return $GLOBALS['csr_current_user_id'];
}

function wp_set_current_user( $user_id ) {
	$GLOBALS['csr_current_user_id'] = (int) $user_id;
}

function ec_get_blog_id( $site_key ) {
	return 'target' === $site_key ? 5 : null;
}

function ec_get_site_url( $site_key ) {
	return 'target' === $site_key ? 'https://target.example.test' : null;
}

function wp_json_encode( $value ) {
	return json_encode( $value );
}

function wp_parse_url( $url, $component = -1 ) {
	return parse_url( $url, $component );
}

function rest_do_request( WP_REST_Request $request ) {
	$GLOBALS['csr_in_process'][] = array(
		'blog_id' => get_current_blog_id(),
		'user_id' => get_current_user_id(),
		'route'   => $request->get_route(),
	);

	$route = $request->get_route();
	if ( preg_match( '#^/wp-abilities/v1/abilities/([a-zA-Z0-9\-/]+)/run/?$#', $route, $matches ) ) {
		if ( ! wp_has_ability( $matches[1] ) ) {
			$GLOBALS['csr_ability_notices'][] = $matches[1];
			return new CrossSiteRestResponse(
				null,
				new WP_Error( 'rest_ability_not_found', 'Ability not found.', array( 'status' => 404 ) )
			);
		}

		return new CrossSiteRestResponse( array( 'ability' => $matches[1], 'runtime' => 'shared' ) );
	}

	if ( '/example/v1/adapter' === $route ) {
		// A network-shared adapter route whose wrapped ability is registered
		// only by a plugin activated on the target site.
		return new CrossSiteRestResponse(
			null,
			new WP_Error( 'ability_not_found', 'Target plugin is required.', array( 'status' => 500 ) )
		);
	}

	if ( isset( $GLOBALS['csr_routes'][ $route ] ) ) {
		return new CrossSiteRestResponse( $GLOBALS['csr_routes'][ $route ] );
	}

	return new CrossSiteRestResponse(
		null,
		new WP_Error( 'rest_no_route', 'No route was found matching the URL and request method.', array( 'status' => 404 ) )
	);
}

function is_multisite() {
	return true;
}

function get_current_network_id() {
	return 1;
}

function get_site( $id ) {
	return 5 === $id ? (object) array( 'site_id' => 1, 'public' => 1, 'archived' => 0, 'spam' => 0, 'deleted' => 0, 'domain' => 'target.example.test', 'path' => '/subsite/' ) : null;
}

function wp_remote_request( $url, $args ) {
	$GLOBALS['csr_http_requests'][] = array(
		'url'            => $url,
		'args'           => $args,
		'caller_blog_id' => get_current_blog_id(),
		'caller_user_id' => get_current_user_id(),
	);

	$host  = $args['headers']['Host'] ?? '';
	$route = (string) parse_url( $url, PHP_URL_PATH );
	if ( 'target.example.test' === $host && '/wp-json/example/v1/target-only' === $route ) {
		return array(
			'response' => array( 'code' => 200 ),
			'body'     => wp_json_encode( array( 'target_blog_id' => 5, 'owner' => 'site-activated-plugin' ) ),
		);
	}
	if ( 'target.example.test' === $host && '/wp-json/wp-abilities/v1/abilities/example/target-only-ability/run' === $route ) {
		return array(
			'response' => array( 'code' => 200 ),
			'body'     => wp_json_encode( array( 'ability' => 'example/target-only-ability', 'runtime' => 'target' ) ),
		);
	}
	if ( 'target.example.test' === $host && '/wp-json/example/v1/adapter' === $route ) {
		return array(
			'response' => array( 'code' => 200 ),
			'body'     => wp_json_encode( array( 'owner' => 'target-ability', 'query' => (string) parse_url( $url, PHP_URL_QUERY ) ) ),
		);
	}
	if ( isset( $GLOBALS['csr_http_responses'][ $route ] ) ) {
		return $GLOBALS['csr_http_responses'][ $route ];
	}

	return array(
		'response' => array( 'code' => 404 ),
		'body'     => wp_json_encode( array( 'code' => 'rest_no_route', 'message' => 'No route found.' ) ),
	);
}

function wp_remote_retrieve_response_code( $response ) {
	return $response['response']['code'];
}

function wp_remote_retrieve_header( $response, $header ) {
	return $response['headers'][ strtolower( $header ) ] ?? '';
}

function wp_remote_retrieve_body( $response ) {
	return $response['body'];
}

function wp_salt() {
	return AUTH_SALT;
}

function sanitize_text_field( $value ) {
	return trim( (string) $value );
}

function get_user_by( $field, $user_id ) {
	unset( $field );
	return (object) array( 'ID' => $user_id );
}

require_once dirname( __DIR__ ) . '/inc/core/cross-site-rest.php';

function csr_assert( $condition, $message ) {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
	echo "PASS: {$message}\n";
}

$shared = ec_cross_site_rest_request( 'target', 'GET', '/example/v1/shared' );
csr_assert( array( 'shared' => true ) === $shared, 'network-shared route dispatches in process' );
csr_assert( 5 === $GLOBALS['csr_in_process'][0]['blog_id'], 'in-process route runs in the target blog context' );
csr_assert( array() === $GLOBALS['csr_http_requests'], 'successful in-process dispatch does not consume an HTTP worker' );
csr_assert( 2 === get_current_blog_id() && 17 === get_current_user_id(), 'shared-route dispatch restores caller context' );

$shared_ability = ec_cross_site_rest_request( 'target', 'GET', '/wp-abilities/v1/abilities/example/shared-ability/run' );
csr_assert( 'shared' === $shared_ability['runtime'], 'registered shared ability dispatches in process' );
csr_assert( 2 === count( $GLOBALS['csr_in_process'] ), 'registered shared ability does not consume an HTTP worker' );

$target_only_ability = ec_cross_site_rest_request( 'target', 'GET', '/wp-abilities/v1/abilities/example/target-only-ability/run' );
csr_assert( 'target' === $target_only_ability['runtime'], 'source-missing ability dispatches through the target bootstrap' );
csr_assert( array() === $GLOBALS['csr_ability_notices'], 'source-missing ability does not invoke the noticing registry lookup' );
csr_assert( 2 === count( $GLOBALS['csr_in_process'] ), 'source-missing ability skips in-process dispatch' );
csr_assert( 1 === count( $GLOBALS['csr_http_requests'] ), 'source-missing ability performs one HTTP request' );

$target_only = ec_cross_site_rest_request(
	'target',
	'GET',
	'/example/v1/target-only',
	array( 'user_id' => 29 )
);
csr_assert( 'site-activated-plugin' === $target_only['owner'], 'target-only route retries through its canonical host bootstrap' );
csr_assert( 5 === $GLOBALS['csr_in_process'][2]['blog_id'] && 29 === $GLOBALS['csr_in_process'][2]['user_id'], 'initial attempt uses target blog and requested user contexts' );
csr_assert( 2 === count( $GLOBALS['csr_http_requests'] ), 'missing in-process route performs one HTTP fallback' );
$fallback = $GLOBALS['csr_http_requests'][1];
csr_assert( 2 === $fallback['caller_blog_id'] && 17 === $fallback['caller_user_id'], 'blog and user contexts are restored before HTTP fallback' );
csr_assert( isset( $fallback['args']['headers']['X-EC-Internal-Signature'] ), 'HTTP fallback preserves signed user authentication' );
csr_assert( 2 === get_current_blog_id() && 17 === get_current_user_id(), 'target-only dispatch leaves caller context unchanged' );
csr_assert( ! isset( $GLOBALS['ec_in_cross_site_dispatch'] ), 'cross-site dispatch marker is restored' );

$in_process_before = count( $GLOBALS['csr_in_process'] );
$http_before       = count( $GLOBALS['csr_http_requests'] );
$adapter           = ec_cross_site_rest_request(
	'target',
	'GET',
	'/example/v1/adapter',
	array(
		'user_id' => 31,
		'query'   => array( 'seller_type' => 'venue', 'seller_id' => 4 ),
	)
);
csr_assert( is_array( $adapter ) && 'target-ability' === $adapter['owner'], 'in-process ability_not_found retries through the target bootstrap' );
csr_assert( $in_process_before + 1 === count( $GLOBALS['csr_in_process'] ), 'adapter route is attempted in process once' );
csr_assert( $http_before + 1 === count( $GLOBALS['csr_http_requests'] ), 'ability_not_found performs exactly one HTTP fallback' );
csr_assert( 'seller_type=venue&seller_id=4' === $adapter['query'], 'ability_not_found fallback preserves query arguments' );
$adapter_fallback = end( $GLOBALS['csr_http_requests'] );
csr_assert( 2 === $adapter_fallback['caller_blog_id'] && 17 === $adapter_fallback['caller_user_id'], 'caller context is restored before the ability_not_found fallback' );
csr_assert( '31' === ( $adapter_fallback['args']['headers']['X-EC-Internal-User'] ?? '' ), 'ability_not_found fallback signs the requested user' );

$GLOBALS['csr_http_responses']['/wp-json/wp/v2/media'] = array(
	'response' => array( 'code' => 201 ),
	'headers'  => array( 'x-wp-total' => '30', 'x-wp-totalpages' => '3', 'set-cookie' => 'private' ),
	'body'     => '{"id":22}',
);
$in_process_before = count( $GLOBALS['csr_in_process'] );
$bytes = "\x00\xFFimage";
$upload = ec_cross_site_rest_request(
	'target',
	'POST',
	'/wp/v2/media',
	array(
		'target_runtime' => true,
		'rest_response'  => true,
		'raw_body'       => $bytes,
		'query'          => array( 'alt_text' => 'Cover shot' ),
		'headers'        => array( 'Content-Type' => 'image/png', 'Content-Disposition' => 'attachment; filename="cover.png"' ),
	)
);
$upload_request = end( $GLOBALS['csr_http_requests'] );
csr_assert( $in_process_before === count( $GLOBALS['csr_in_process'] ), 'target runtime skips in-process REST even for core routes' );
csr_assert( $bytes === $upload_request['args']['body'] && 'image/png' === $upload_request['args']['headers']['Content-Type'], 'binary upload is not JSON encoded' );
csr_assert( 'alt_text=Cover+shot' === parse_url( $upload_request['url'], PHP_URL_QUERY ), 'upload forwards attachment fields' );
csr_assert( array( 'data' => array( 'id' => 22 ), 'status' => 201, 'headers' => array( 'X-WP-Total' => '30', 'X-WP-TotalPages' => '3' ) ) === $upload, 'REST envelope preserves status and pagination, not cookies' );

csr_assert( ec_cross_site_rest_is_missing_runtime_error( new WP_Error( 'rest_ability_not_found', 'x' ) ), 'core rest_ability_not_found counts as a missing target runtime' );
csr_assert( ! ec_cross_site_rest_is_missing_runtime_error( new WP_Error( 'rest_forbidden', 'x' ) ), 'authorization errors do not retry over HTTP' );
csr_assert( ! ec_cross_site_rest_is_missing_runtime_error( array( 'ok' => true ) ), 'successful results do not retry over HTTP' );

$GLOBALS['csr_http_responses']['/wp-json/example/v1/retry'] = array(
	'response' => array( 'code' => 429 ),
	'body'     => wp_json_encode(
		array(
			'code'    => 'target_busy',
			'message' => 'Try again later.',
			'data'    => array(
				'status'      => 418,
				'retryable'   => true,
				'transient'   => false,
				'retry_after' => 12.25,
				'secret'      => 'do-not-reflect',
				'context'     => array( 'token' => 'also-secret' ),
			),
		)
	),
);
$retry_error = ec_cross_site_rest_request_http( 'target', 'GET', '/example/v1/retry' );
csr_assert( 'target_busy' === $retry_error->get_error_code(), 'valid target machine code is preserved' );
csr_assert( 'Cross-site request to target /example/v1/retry failed: Try again later.' === $retry_error->get_error_message(), 'target-provided error message includes request context' );
csr_assert(
	array(
		'status'      => 429,
		'site_key'    => 'target',
		'path'        => '/example/v1/retry',
		'retryable'   => true,
		'transient'   => false,
		'retry_after' => 13,
	) === $retry_error->get_error_data(),
	'typed retry metadata is allowlisted and target status cannot override HTTP'
);

$GLOBALS['csr_http_responses']['/wp-json/example/v1/invalid-retry'] = array(
	'response' => array( 'code' => 503 ),
	'body'     => wp_json_encode(
		array(
			'code' => 'target_busy',
			'data' => array(
				'retryable'   => 1,
				'transient'   => 'true',
				'retry_after' => '30',
			),
		)
	),
);
$invalid_retry = ec_cross_site_rest_request_http( 'target', 'GET', '/example/v1/invalid-retry' );
csr_assert( array( 'status' => 503, 'site_key' => 'target', 'path' => '/example/v1/invalid-retry' ) === $invalid_retry->get_error_data(), 'invalid retry metadata types are omitted' );

$GLOBALS['csr_http_responses']['/wp-json/example/v1/retry-tiny']     = array(
	'response' => array( 'code' => 503 ),
	'body'     => wp_json_encode( array( 'code' => 'target_busy', 'data' => array( 'retry_after' => 0.000001 ) ) ),
);
$GLOBALS['csr_http_responses']['/wp-json/example/v1/retry-huge']     = array(
	'response' => array( 'code' => 503 ),
	'body'     => '{"code":"target_busy","data":{"retry_after":1e308}}',
);
$GLOBALS['csr_http_responses']['/wp-json/example/v1/retry-infinite'] = array(
	'response' => array( 'code' => 503 ),
	'body'     => '{"code":"target_busy","data":{"retry_after":1e309}}',
);
$retry_tiny     = ec_cross_site_rest_request_http( 'target', 'GET', '/example/v1/retry-tiny' );
$retry_huge     = ec_cross_site_rest_request_http( 'target', 'GET', '/example/v1/retry-huge' );
$retry_infinite = ec_cross_site_rest_request_http( 'target', 'GET', '/example/v1/retry-infinite' );
csr_assert( 1 === $retry_tiny->get_error_data()['retry_after'], 'tiny positive retry delay rounds up to one second' );
csr_assert( 86400 === $retry_huge->get_error_data()['retry_after'], 'huge finite retry delay clamps before integer conversion' );
csr_assert( array( 'status' => 503, 'site_key' => 'target', 'path' => '/example/v1/retry-infinite' ) === $retry_infinite->get_error_data(), 'infinite retry delay is omitted' );

$GLOBALS['csr_http_responses']['/wp-json/example/v1/retry-negative'] = array(
	'response' => array( 'code' => 503 ),
	'body'     => wp_json_encode( array( 'code' => 'target_busy', 'data' => array( 'retry_after' => -2 ) ) ),
);
$GLOBALS['csr_http_responses']['/wp-json/example/v1/retry-zero']     = array(
	'response' => array( 'code' => 503 ),
	'body'     => wp_json_encode( array( 'code' => 'target_busy', 'data' => array( 'retry_after' => 0 ) ) ),
);
$retry_negative = ec_cross_site_rest_request_http( 'target', 'GET', '/example/v1/retry-negative' );
$retry_zero     = ec_cross_site_rest_request_http( 'target', 'GET', '/example/v1/retry-zero' );
csr_assert( array( 'status' => 503, 'site_key' => 'target', 'path' => '/example/v1/retry-negative' ) === $retry_negative->get_error_data(), 'negative retry delay is omitted' );
csr_assert( array( 'status' => 503, 'site_key' => 'target', 'path' => '/example/v1/retry-zero' ) === $retry_zero->get_error_data(), 'zero retry delay is omitted' );

$GLOBALS['csr_http_responses']['/wp-json/example/v1/credential-message'] = array(
	'response' => array( 'code' => 500 ),
	'body'     => wp_json_encode(
		array(
			'code'    => 'target_failure',
			'message' => 'Authorization: Bearer private-token',
		)
	),
);
$credential_message = ec_cross_site_rest_request_http( 'target', 'GET', '/example/v1/credential-message' );
csr_assert( 'target_failure' === $credential_message->get_error_code(), 'credential message does not affect valid target code' );
csr_assert( 'Cross-site request to target /example/v1/credential-message failed: Cross-site request failed' === $credential_message->get_error_message(), 'credential-shaped target messages are not reflected' );

$GLOBALS['csr_http_responses']['/wp-json/example/v1/invalid-envelope'] = array(
	'response' => array( 'code' => 500 ),
	'body'     => wp_json_encode(
		array(
			'code'    => 'Target Busy',
			'message' => array( 'nested' => 'message' ),
		)
	),
);
$invalid_envelope = ec_cross_site_rest_request_http( 'target', 'GET', '/example/v1/invalid-envelope' );
csr_assert( 'ec_cross_site_error' === $invalid_envelope->get_error_code(), 'invalid target machine code is omitted' );
csr_assert( 'Cross-site request to target /example/v1/invalid-envelope failed: Cross-site request failed (HTTP 500)' === $invalid_envelope->get_error_message(), 'invalid envelope gets status without reflecting target message' );

$GLOBALS['csr_http_responses']['/wp-json/example/v1/array-message'] = array(
	'response' => array( 'code' => 500 ),
	'body'     => wp_json_encode(
		array(
			'code'    => 'target_failure',
			'message' => array( 'one', 'two' ),
		)
	),
);
$array_message = ec_cross_site_rest_request_http( 'target', 'GET', '/example/v1/array-message' );
csr_assert( 'Cross-site request to target /example/v1/array-message failed: Cross-site request failed' === $array_message->get_error_message(), 'array-shaped target message is ignored' );

$GLOBALS['csr_http_responses']['/wp-json/example/v1/retry-nan'] = array(
	'response' => array( 'code' => 503 ),
	'body'     => '{"data":{"retry_after":NaN}}',
);
$retry_nan = ec_cross_site_rest_request_http( 'target', 'GET', '/example/v1/retry-nan' );
csr_assert( array( 'status' => 503, 'site_key' => 'target', 'path' => '/example/v1/retry-nan', 'retryable' => true, 'transient' => true ) === $retry_nan->get_error_data(), 'malformed JSON gets status-based retry hints without a delay' );

$GLOBALS['csr_http_responses']['/wp-json/example/v1/malformed'] = array(
	'response' => array( 'code' => 502 ),
	'body'     => '<html>bad gateway</html>',
);
$malformed = ec_cross_site_rest_request_http( 'target', 'GET', '/example/v1/malformed' );
csr_assert( 'ec_cross_site_error' === $malformed->get_error_code() && 'Cross-site request to target /example/v1/malformed failed: Cross-site request failed (HTTP 502)' === $malformed->get_error_message(), 'malformed error body keeps generic code and names HTTP status' );
csr_assert( array( 'status' => 502, 'site_key' => 'target', 'path' => '/example/v1/malformed' ) === $malformed->get_error_data(), 'malformed error body preserves only HTTP status' );

foreach ( array( 429 => 'ec_cross_site_rate_limited', 503 => 'ec_cross_site_unavailable', 500 => 'ec_cross_site_error' ) as $status => $code ) {
	$GLOBALS['csr_http_responses']['/wp-json/example/v1/html-error'] = array(
		'response' => array( 'code' => $status ),
		'body'     => '<html>nginx error: private upstream details</html>',
	);
	$error = ec_cross_site_rest_request_http( 'target', 'GET', '/example/v1/html-error' );
	$expected_data = array( 'status' => $status, 'site_key' => 'target', 'path' => '/example/v1/html-error' );
	if ( 500 !== $status ) {
		$expected_data['retryable'] = true;
		$expected_data['transient'] = true;
	}
	csr_assert( $code === $error->get_error_code(), "HTML HTTP {$status} gets expected code" );
	csr_assert( "Cross-site request to target /example/v1/html-error failed: Cross-site request failed (HTTP {$status})" === $error->get_error_message(), "HTML HTTP {$status} message names status without upstream details" );
	csr_assert( $expected_data === $error->get_error_data(), "HTML HTTP {$status} gets expected retry hints" );
}

foreach ( array( '30' => 30, '0.25' => 1, '999999999' => 86400, '0' => null, '-5' => null, 'invalid' => null, '1e309' => null, 'Wed, 01 Jan 2020 00:00:00 GMT' => null, gmdate( 'D, d M Y H:i:s', time() + 172800 ) . ' GMT' => 86400 ) as $header => $expected_delay ) {
	foreach ( array( 429, 503 ) as $status ) {
		$GLOBALS['csr_http_responses']['/wp-json/example/v1/header-error'] = array(
			'response' => array( 'code' => $status ),
			'headers'  => array( 'retry-after' => (string) $header ),
			'body'     => '<html>nginx error</html>',
		);
		$error = ec_cross_site_rest_request_http( 'target', 'GET', '/example/v1/header-error' );
		csr_assert( $expected_delay === ( $error->get_error_data()['retry_after'] ?? null ), "HTTP {$status} bounds Retry-After {$header}" );
	}
}

// A valid WordPress code must not acquire status-derived hints or header data.
$GLOBALS['csr_http_responses']['/wp-json/example/v1/json-error'] = array(
	'response' => array( 'code' => 503 ),
	'headers'  => array( 'retry-after' => '60' ),
	'body'     => wp_json_encode( array( 'code' => 'target_failure', 'message' => 'private details', 'data' => array( 'retryable' => false ) ) ),
);
$error = ec_cross_site_rest_request_http( 'target', 'GET', '/example/v1/json-error' );
csr_assert( 'target_failure' === $error->get_error_code() && 'Cross-site request to target /example/v1/json-error failed: private details' === $error->get_error_message(), 'JSON error code and upstream message are preserved' );
csr_assert( array( 'status' => 503, 'site_key' => 'target', 'path' => '/example/v1/json-error', 'retryable' => false ) === $error->get_error_data(), 'JSON error metadata is not overridden by HTTP fallback or headers' );

$before = count( $GLOBALS['csr_in_process'] );
$result = ec_cross_site_rest_request( 'target', 'GET', '/example/v1/target-only', array( 'target_runtime' => true ) );
csr_assert( 'site-activated-plugin' === $result['owner'] && $before === count( $GLOBALS['csr_in_process'] ), 'Runtime-required requests skip the source bootstrap even for shared routes' );

$GLOBALS['csr_http_responses']['/subsite/wp-json/extrachill/v1/tools/markdown-export'] = array(
	'response' => array( 'code' => 200 ),
	'body'     => wp_json_encode( array( 'post_id' => 42, 'blog_id' => 5, 'markdown' => '# Target' ) ),
);
$_SERVER['HTTP_COOKIE'] = 'source_session=test';
$result = ec_cross_site_rest_request( '', 'GET', '/tools/markdown-export', array( 'target_blog_id' => 5, 'user_id' => 0, 'query' => array( 'post_id' => 42 ) ) );
unset( $_SERVER['HTTP_COOKIE'] );
$last   = end( $GLOBALS['csr_http_requests'] );
csr_assert( '# Target' === $result['markdown'] && 2 === get_current_blog_id(), 'Numeric dispatch uses the destination subdirectory without switching' );
csr_assert( 'post_id=42' === parse_url( $last['url'], PHP_URL_QUERY ) && ! isset( $last['args']['headers']['X-EC-Internal-Signature'] ) && ! isset( $last['args']['headers']['Cookie'] ) && 0 === $last['args']['redirection'], 'Public numeric dispatch forwards the query without credentials or redirects' );
$before = count( $GLOBALS['csr_http_requests'] );
$error  = ec_cross_site_rest_request( '', 'GET', '/tools/markdown-export', array( 'target_blog_id' => 999 ) );
csr_assert( 'invalid_blog_id' === $error->get_error_code() && $before === count( $GLOBALS['csr_http_requests'] ), 'Unknown numeric sites fail without making an HTTP request' );

echo "All cross-site REST dispatch tests passed.\n";
