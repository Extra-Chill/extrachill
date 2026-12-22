<?php
/**
 * How the HTTP loopback reports target errors, retry hints and timeouts.
 *
 * @package ExtraChillNetwork
 */

declare( strict_types=1 );

require_once __DIR__ . '/support/CrossSiteHttpFixtures.php';

/**
 * @group cross-site
 */
final class CrossSiteHttpErrorsTest extends WP_UnitTestCase {
	use CrossSiteHttpFixtures;

	private const PATH = '/example/v1/failing';

	public function set_up() {
		parent::set_up();
		$this->intercept_http();
	}

	public function tear_down() {
		$this->unregister_test_abilities();
		parent::tear_down();
	}

	/** Request a path that the Events site answers with an error. */
	private function error_for( int $status, $body, array $headers = array() ): WP_Error {
		$this->http_answers[ self::PATH ] = $this->http_answer( $status, $body, $headers );

		$error = ec_cross_site_rest_request_http( 'events', 'GET', self::PATH );
		$this->assertWPError( $error );
		return $error;
	}

	/** Error data every failure carries, plus what this failure adds. */
	private function data( int $status, array $extra = array() ): array {
		return array(
			'status'   => $status,
			'site_key' => 'events',
			'path'     => self::PATH,
		) + $extra;
	}

	private function message( string $reason ): string {
		return 'Cross-site request to events ' . self::PATH . ' failed: ' . $reason;
	}

	public function test_target_error_keeps_code_message_and_request_context(): void {
		$path                        = '/wp-abilities/v1/abilities/example/read/run';
		$this->http_answers[ $path ] = $this->http_answer(
			403,
			array(
				'code'    => 'rest_ability_cannot_execute',
				'message' => 'You cannot execute this ability.',
				'data'    => array(
					'status'    => 403,
					'retryable' => false,
				),
			)
		);

		$error = ec_cross_site_rest_request_http( 'events', 'POST', $path );

		$this->assertSame( 'rest_ability_cannot_execute', $error->get_error_code() );
		$this->assertSame( "Cross-site request to events {$path} failed: You cannot execute this ability.", $error->get_error_message() );
		$this->assertSame(
			array(
				'status'    => 403,
				'site_key'  => 'events',
				'path'      => $path,
				'retryable' => false,
			),
			$error->get_error_data()
		);
	}

	public function test_retry_metadata_is_allowlisted_and_cannot_override_the_http_status(): void {
		$error = $this->error_for(
			429,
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
		);

		$this->assertSame( 'target_busy', $error->get_error_code() );
		$this->assertSame( $this->message( 'Try again later.' ), $error->get_error_message() );
		$this->assertSame(
			$this->data(
				429,
				array(
					'retryable'   => true,
					'transient'   => false,
					'retry_after' => 13,
				)
			),
			$error->get_error_data()
		);
	}

	public function test_retry_metadata_of_the_wrong_type_is_omitted(): void {
		$error = $this->error_for( 503, '{"code":"target_busy","data":{"retryable":1,"transient":"true","retry_after":"30"}}' );

		$this->assertSame( $this->data( 503 ), $error->get_error_data() );
	}

	/** @dataProvider provide_retry_delays */
	public function test_json_retry_delay_is_bounded( string $delay, ?int $expected ): void {
		$error = $this->error_for( 503, '{"code":"target_busy","data":{"retry_after":' . $delay . '}}' );

		$this->assertSame( $this->data( 503, null === $expected ? array() : array( 'retry_after' => $expected ) ), $error->get_error_data() );
	}

	public static function provide_retry_delays(): array {
		return array(
			'tiny rounds up'    => array( '0.000001', 1 ),
			'huge is one day'   => array( '1e308', 86400 ),
			'infinite is unset' => array( '1e309', null ),
			'negative is unset' => array( '-2', null ),
			'zero is unset'     => array( '0', null ),
		);
	}

	/** @dataProvider provide_retry_after_headers */
	public function test_retry_after_header_is_bounded( string $header, ?int $expected ): void {
		foreach ( array( 429, 503 ) as $status ) {
			$error = $this->error_for( $status, '<html>nginx error</html>', array( 'Retry-After' => $header ) );
			$this->assertSame( $expected, $error->get_error_data()['retry_after'] ?? null, "HTTP {$status}" );
		}
	}

	public static function provide_retry_after_headers(): array {
		return array(
			'seconds'         => array( '30', 30 ),
			'fraction'        => array( '0.25', 1 ),
			'over a day'      => array( '999999999', 86400 ),
			'zero'            => array( '0', null ),
			'negative'        => array( '-5', null ),
			'not a date'      => array( 'invalid', null ),
			'infinite'        => array( '1e309', null ),
			'past date'       => array( 'Wed, 01 Jan 2020 00:00:00 GMT', null ),
			'date in 2 days'  => array( gmdate( 'D, d M Y H:i:s', time() + 2 * DAY_IN_SECONDS ) . ' GMT', 86400 ),
		);
	}

	/** @dataProvider provide_untrusted_messages */
	public function test_unsafe_target_message_is_not_reflected( string $code, $message, string $expected_code, string $expected_reason ): void {
		$error = $this->error_for(
			500,
			array(
				'code'    => $code,
				'message' => $message,
			)
		);

		$this->assertSame( $expected_code, $error->get_error_code() );
		$this->assertSame( $this->message( $expected_reason ), $error->get_error_message() );
	}

	public static function provide_untrusted_messages(): array {
		return array(
			'credential'   => array( 'target_failure', 'Authorization: Bearer private-token', 'target_failure', 'Cross-site request failed' ),
			'list'         => array( 'target_failure', array( 'one', 'two' ), 'target_failure', 'Cross-site request failed' ),
			'invalid code' => array( 'Target Busy', array( 'nested' => 'message' ), 'ec_cross_site_error', 'Cross-site request failed (HTTP 500)' ),
		);
	}

	/** @dataProvider provide_non_json_errors */
	public function test_non_json_error_names_the_status_without_upstream_details( int $status, string $body, string $code, bool $retryable ): void {
		$error = $this->error_for( $status, $body );
		$hints = array(
			'retryable' => true,
			'transient' => true,
		);

		$this->assertSame( $code, $error->get_error_code() );
		$this->assertSame( $this->message( "Cross-site request failed (HTTP {$status})" ), $error->get_error_message() );
		$this->assertSame( $this->data( $status, $retryable ? $hints : array() ), $error->get_error_data() );
	}

	public static function provide_non_json_errors(): array {
		$html = '<html>nginx error: private upstream details</html>';
		return array(
			'rate limited'   => array( 429, $html, 'ec_cross_site_rate_limited', true ),
			'unavailable'    => array( 503, $html, 'ec_cross_site_unavailable', true ),
			'server error'   => array( 500, $html, 'ec_cross_site_error', false ),
			'bad gateway'    => array( 502, '<html>bad gateway</html>', 'ec_cross_site_error', false ),
			'malformed JSON' => array( 503, '{"data":{"retry_after":NaN}}', 'ec_cross_site_unavailable', true ),
		);
	}

	public function test_json_error_is_not_overridden_by_status_hints_or_headers(): void {
		$error = $this->error_for(
			503,
			array(
				'code'    => 'target_failure',
				'message' => 'private details',
				'data'    => array( 'retryable' => false ),
			),
			array( 'Retry-After' => '60' )
		);

		$this->assertSame( 'target_failure', $error->get_error_code() );
		$this->assertSame( $this->message( 'private details' ), $error->get_error_message() );
		$this->assertSame( $this->data( 503, array( 'retryable' => false ) ), $error->get_error_data() );
	}

	public function test_reads_get_a_longer_default_timeout(): void {
		$this->register_test_ability( 'example/read', array( 'meta' => array( 'annotations' => array( 'readonly' => true ) ) ) );
		$this->register_test_ability( 'example/write', array( 'meta' => array( 'annotations' => array( 'readonly' => false ) ) ) );

		$timeouts = array();
		foreach ( array( 'read', 'write', 'missing' ) as $ability ) {
			ec_cross_site_rest_request_http( 'events', 'POST', "/wp-abilities/v1/abilities/example/{$ability}/run" );
			$timeouts[ $ability ] = $this->last_http_request()['args']['timeout'];
		}

		$this->assertSame(
			array(
				'read'    => 30.0,
				'write'   => 15.0,
				'missing' => 15.0,
			),
			$timeouts,
			'An unknown ability is not assumed to be a read.'
		);
	}

	public function test_transport_failures_distinguish_timeouts(): void {
		add_filter( 'ec_cross_site_http_timeout', static fn ( $timeout, $site_key, $method, $path, $is_read ) => $is_read ? 42 : $timeout, 10, 5 );
		$this->http_answers['/wp/v2/posts'] = new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 42002 milliseconds' );

		$error = ec_cross_site_rest_request_http( 'events', 'GET', '/wp/v2/posts' );
		$this->assertSame( 'cross_site_timeout', $error->get_error_code() );
		$this->assertSame( 42.0, $this->last_http_request()['args']['timeout'] );
		$this->assertStringContainsString( 'events /wp/v2/posts timed out after 42 seconds', $error->get_error_message() );
		$this->assertSame( 'events', $error->get_error_data()['site_key'] );
		$this->assertSame( '/wp/v2/posts', $error->get_error_data()['path'] );

		ec_cross_site_rest_request_http( 'events', 'GET', '/wp/v2/posts', array( 'timeout' => 7 ) );
		$this->assertSame( 7.0, $this->last_http_request()['args']['timeout'], 'An explicit timeout wins.' );

		$this->http_answers['/wp/v2/posts'] = new WP_Error( 'http_request_failed', 'Connection refused' );
		$this->assertSame( 'ec_cross_site_request_failed', ec_cross_site_rest_request_http( 'events', 'GET', '/wp/v2/posts' )->get_error_code() );
	}

	public function test_success_returns_the_decoded_body(): void {
		$this->http_answers['/wp/v2/posts'] = $this->http_answer( 200, array( 'ok' => true ) );

		$this->assertSame( array( 'ok' => true ), ec_cross_site_rest_request_http( 'events', 'GET', '/wp/v2/posts' ) );
	}

	/** @dataProvider provide_missing_runtime_results */
	public function test_only_a_missing_runtime_retries_over_http( $result, bool $expected ): void {
		$this->assertSame( $expected, ec_cross_site_rest_is_missing_runtime_error( $result ) );
	}

	public static function provide_missing_runtime_results(): array {
		return array(
			'missing ability' => array( new WP_Error( 'rest_ability_not_found', 'x' ), true ),
			'forbidden'       => array( new WP_Error( 'rest_forbidden', 'x' ), false ),
			'success'         => array( array( 'ok' => true ), false ),
		);
	}
}
