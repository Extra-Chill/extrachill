<?php
/**
 * Security boundary of the signed internal user assertion (#37): the derived key,
 * the signed nonce, single use, fail-closed replay storage and the localhost rule.
 *
 * @package ExtraChillNetwork
 */

declare( strict_types=1 );

require_once __DIR__ . '/support/ReplayStoreFaults.php';

/**
 * @group cross-site
 * @group security
 */
final class InternalLoopbackAuthTest extends WP_UnitTestCase {
	use ReplayStoreFaults;

	private const HEADERS = array( 'HTTP_X_EC_INTERNAL_USER', 'HTTP_X_EC_INTERNAL_TIMESTAMP', 'HTTP_X_EC_INTERNAL_NONCE', 'HTTP_X_EC_INTERNAL_SIGNATURE' );

	private static int $user_id;

	private array $server_backup;

	public static function wpSetUpBeforeClass( WP_UnitTest_Factory $factory ): void {
		self::$user_id = $factory->user->create();
	}

	public function set_up() {
		parent::set_up();
		$this->server_backup    = $_SERVER;
		$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
		wp_set_current_user( 0 );
		$this->watch_replay_store();
	}

	public function tear_down() {
		$_SERVER = $this->server_backup;
		$this->forget_replay_markers();
		parent::tear_down();
	}

	/** Present an assertion the way the loopback request delivers it. */
	private function present( array $headers ): array {
		foreach ( self::HEADERS as $name ) {
			unset( $_SERVER[ $name ] );
		}
		foreach ( $headers as $name => $value ) {
			$_SERVER[ 'HTTP_' . strtoupper( str_replace( '-', '_', $name ) ) ] = $value;
		}
		return $headers;
	}

	private function present_valid(): array {
		return $this->present( ec_cross_site_build_auth_headers( self::$user_id ) );
	}

	/** Present an assertion with chosen parts. */
	private function present_signed( int $timestamp, string $nonce, string $signature ): void {
		$this->present(
			array(
				'X-EC-Internal-User'      => (string) self::$user_id,
				'X-EC-Internal-Timestamp' => (string) $timestamp,
				'X-EC-Internal-Nonce'     => $nonce,
				'X-EC-Internal-Signature' => $signature,
			)
		);
	}

	private function assert_accepted( string $message = '' ): void {
		$this->assertTrue( ec_cross_site_authenticate_internal_request( null ), $message );
		$this->assertSame( self::$user_id, get_current_user_id(), $message );
	}

	/** A refusal names its cause and never sets a user. */
	private function assert_refused( string $code = 'ec_internal_auth_failed', int $status = 403 ): void {
		wp_set_current_user( 0 );
		$result = ec_cross_site_authenticate_internal_request( null );
		$this->assertWPError( $result );
		$this->assertSame( $code, $result->get_error_code() );
		$this->assertSame( $status, $result->get_error_data()['status'] );
		$this->assertSame( 0, get_current_user_id() );
	}

	/** Every stored marker, by option name. */
	private function markers(): array {
		global $wpdb;
		return array_column( $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE '%_ec_internal_replay_%'", ARRAY_A ), 'option_value', 'option_name' ); // phpcs:ignore WordPress.DB
	}

	public function test_valid_assertion_authenticates_a_rest_request_once(): void {
		$headers = $this->present_valid();

		$this->assertTrue( rest_get_server()->check_authentication() );
		$this->assertSame( self::$user_id, get_current_user_id() );
		$this->assertTrue(
			ec_cross_site_verify_signature( self::$user_id, (int) $headers['X-EC-Internal-Timestamp'], $headers['X-EC-Internal-Signature'] ),
			'Verifying the signature alone does not consume it.'
		);

		$this->marker_writes = 0;
		$this->assert_refused();
		$this->assertSame( 1, $this->marker_writes, 'A replay is not retried.' );
	}

	public function test_nonce_is_required_and_signed(): void {
		$headers = $this->present_valid();

		$this->present( array( 'X-EC-Internal-Nonce' => str_repeat( 'a', 32 ) ) + $headers );
		$this->assert_refused();

		unset( $headers['X-EC-Internal-Nonce'] );
		$this->present( $headers );
		$this->assert_refused();
	}

	public function test_signature_must_use_the_purpose_derived_key(): void {
		$now     = time();
		$nonce   = str_repeat( 'b', 32 );
		$payload = 'ec-internal-v2:' . self::$user_id . ":{$now}:{$nonce}";
		$forged  = array(
			'legacy AUTH_SALT signature' => hash_hmac( 'sha256', 'ec-internal:' . self::$user_id . ":{$now}", wp_salt( 'auth' ) ),
			'raw salt as the key'        => hash_hmac( 'sha256', $payload, wp_salt( 'auth' ) ),
			'another network\'s key'     => hash_hmac( 'sha256', $payload, hash_hmac( 'sha256', 'ec-cross-site-internal-v2', 'another-network-secret', true ) ),
		);

		foreach ( $forged as $label => $signature ) {
			$this->assertNotSame( ec_cross_site_sign_request( self::$user_id, $now, $nonce ), $signature, $label );
			$this->present_signed( $now, $nonce, $signature );
			$this->assert_refused();
		}
	}

	/** @dataProvider provide_stale_offsets */
	public function test_timestamp_outside_the_window_is_refused( int $offset ): void {
		$timestamp = time() + $offset;
		$nonce     = str_repeat( 'c', 32 );
		$this->present_signed( $timestamp, $nonce, ec_cross_site_sign_request( self::$user_id, $timestamp, $nonce ) );

		$this->assert_refused();
	}

	public static function provide_stale_offsets(): array {
		return array(
			'expired'      => array( -301 ),
			'future-dated' => array( 310 ),
		);
	}

	public function test_unknown_user_is_refused(): void {
		$this->present( ec_cross_site_build_auth_headers( 999999 ) );

		$this->assert_refused( 'ec_internal_user_not_found' );
	}

	public function test_localhost_alone_is_not_authority_and_other_callers_are_ignored(): void {
		$this->present( array() );
		$this->assertNull( ec_cross_site_authenticate_internal_request( null ) );

		$this->present_valid();
		$_SERVER['REMOTE_ADDR'] = '203.0.113.1';
		$this->assertNull( ec_cross_site_authenticate_internal_request( null ) );
		$this->assertSame( 0, get_current_user_id() );
	}

	public function test_replay_store_outage_fails_closed(): void {
		$this->present_valid();
		$_SERVER['REMOTE_ADDR'] = '::1';
		$this->break_replay_store( PHP_INT_MAX );

		$this->assert_refused( 'ec_internal_auth_unavailable', 503 );
		$this->assertSame( 3, $this->marker_writes, 'Retries are bounded to three writes.' );
	}

	/** A transient store error is retried (extrachill#2666), and the assertion stays single use. */
	public function test_transient_store_errors_are_retried(): void {
		$this->present_valid();
		// The first write fails, then the read that looks for its marker, then the second write.
		$this->break_replay_store( 3 );

		$this->assert_accepted();
		$this->assertSame( 3, $this->marker_writes );
		$this->assert_refused();
	}

	/** SQLite can commit a row and then fail syncing the journal: the stored claim is this request's own. */
	public function test_errored_write_that_landed_admits_its_own_request_once(): void {
		$this->present_valid();
		$this->break_replay_store( 1, true );

		$this->assert_accepted();
		$this->assertSame( 1, $this->marker_writes, 'A landed write is not written again.' );
		$this->assert_refused();
	}

	/** The stored claim belongs to the first request, so an error on the second never admits it. */
	public function test_replay_whose_write_errors_is_still_a_replay(): void {
		$this->present_valid();
		$this->assert_accepted();
		$this->marker_writes = 0;
		$this->break_replay_store( 1, true );

		$this->assert_refused();
		$this->assertSame( 1, $this->marker_writes );
	}

	public function test_only_expired_markers_are_cleaned_up(): void {
		$expired = '_ec_internal_replay_' . str_repeat( '0', 64 );
		add_option( $expired, sprintf( '%010d', time() - 1 ) . ':' . str_repeat( 'd', 32 ), '', false );
		$this->present_valid();
		$cleanup = array();
		add_filter(
			'query',
			static function ( $sql ) use ( &$cleanup ) {
				if ( str_starts_with( (string) $sql, 'DELETE' ) ) {
					$cleanup[] = $sql;
				}
				return $sql;
			}
		);

		$this->assert_accepted();

		$markers = $this->markers();
		$this->assertCount( 1, $markers, 'The expired marker is gone and the fresh one stays.' );
		$this->assertArrayNotHasKey( $expired, $markers );
		$this->assertMatchesRegularExpression( '/^\d{10}:[0-9a-f]{32}$/D', reset( $markers ), 'A fixed-width expiry, then a random claim.' );
		$this->assertCount( 1, $cleanup );
		$this->assertMatchesRegularExpression( "/option_value < '\d{10}'/", $cleanup[0], 'Markers are compared as fixed-width strings.' );
	}

	public function test_each_assertion_has_a_fresh_nonce(): void {
		$this->assertNotSame(
			ec_cross_site_build_auth_headers( self::$user_id )['X-EC-Internal-Nonce'],
			ec_cross_site_build_auth_headers( self::$user_id )['X-EC-Internal-Nonce']
		);
	}

	public function test_earlier_authentication_result_is_kept(): void {
		$this->present_valid();

		$this->assertTrue( ec_cross_site_authenticate_internal_request( true ) );
		$this->assertSame( 0, get_current_user_id() );
	}
}
