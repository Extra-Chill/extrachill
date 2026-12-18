<?php
/**
 * Standalone security tests for the HTTP-loopback internal user assertion (#37).
 *
 * Covers the purpose-derived key, the signed nonce, single-use consumption,
 * fail-closed replay storage, and the localhost restriction.
 */

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['ila_current_user'] = 0;

class WP_Error {
	public function __construct( public $code = '', public $message = '', public $data = null ) {}
}

class wpdb {}

function add_filter( ...$args ) {}
function add_action( ...$args ) {}
function wp_salt( $scheme = 'auth' ) { return 'test-network-secret'; }
function sanitize_text_field( $value ) { return (string) $value; }
function get_main_site_id() { return 1; }
function get_user_by( $field, $id ) { return 41 === (int) $id ? (object) array( 'ID' => 41 ) : false; }
function wp_set_current_user( $id ) { $GLOBALS['ila_current_user'] = (int) $id; }

require_once __DIR__ . '/../inc/core/cross-site-rest.php';

$failures = 0;
function ila_assert( bool $condition, string $message ): void {
	global $failures;
	if ( $condition ) {
		echo "PASS: {$message}\n";
		return;
	}
	++$failures;
	echo "FAIL: {$message}\n";
}

/** Fake wpdb whose INSERT IGNORE honors a unique option_name. */
function ila_reset(): void {
	$_SERVER                     = array( 'REMOTE_ADDR' => '127.0.0.1' );
	$GLOBALS['ila_current_user'] = 0;
	$GLOBALS['wpdb']             = new class() extends wpdb {
		public $last_error = '';
		public $seen       = array();
		public $fail       = false;
		public $fail_next  = 0;     // Errored INSERTs before storage recovers.
		public $land_error = false; // An errored INSERT that still wrote.
		public $inserts    = 0;
		public $reads      = 0;
		public $deletes    = array();
		public function get_blog_prefix( $id ) { return 'wp_'; }
		public function esc_like( $value ) { return addcslashes( $value, '_%' ); }
		public function prepare( $sql, ...$args ) { return array( $sql, $args ); }
		public function query( $query ) {
			$this->last_error = '';
			if ( $this->fail ) {
				$this->last_error = 'SQLSTATE[HY000]: General error: 10 disk I/O error';
				return false;
			}
			if ( str_starts_with( $query[0], 'INSERT' ) ) {
				++$this->inserts;
				if ( $this->fail_next > 0 ) {
					--$this->fail_next;
					if ( $this->land_error && ! isset( $this->seen[ $query[1][1] ] ) ) {
						$this->seen[ $query[1][1] ] = $query[1][2];
					}
					$this->last_error = 'SQLSTATE[HY000]: General error: 10 disk I/O error';
					return false;
				}
			}
			if ( str_starts_with( $query[0], 'DELETE' ) ) {
				$this->deletes[] = $query;
				return 0;
			}
			$key = $query[1][1]; // [0] is the %i table identifier.
			if ( isset( $this->seen[ $key ] ) ) {
				return 0;
			}
			$this->seen[ $key ] = $query[1][2];
			return 1;
		}
		public function get_var( $query ) {
			$this->last_error = '';
			++$this->reads;
			if ( $this->fail ) {
				$this->last_error = 'SQLSTATE[HY000]: General error: 10 disk I/O error';
				return null;
			}
			return $this->seen[ $query[1][1] ] ?? null;
		}
	};
}

/** Build signed headers for user 41 and expose them as request headers. */
function ila_send(): array {
	$headers = ec_cross_site_build_auth_headers( 41 );
	foreach ( $headers as $key => $value ) {
		$_SERVER[ 'HTTP_' . strtoupper( str_replace( '-', '_', $key ) ) ] = $value;
	}
	return $headers;
}

// A valid assertion authenticates once; verification stays side-effect free.
ila_reset();
$headers = ila_send();
ila_assert( true === ec_cross_site_authenticate_internal_request( null ), 'valid assertion authenticates' );
ila_assert( 41 === $GLOBALS['ila_current_user'], 'valid assertion sets the asserted user' );
ila_assert( ec_cross_site_verify_signature( 41, (int) $headers['X-EC-Internal-Timestamp'], $headers['X-EC-Internal-Signature'] ), 'signature verification is pure (does not consume)' );
ila_assert( ec_cross_site_authenticate_internal_request( null ) instanceof WP_Error, 'replayed assertion is rejected' );

// The nonce is required and covered by the signature.
ila_reset();
ila_send();
$_SERVER['HTTP_X_EC_INTERNAL_NONCE'] = str_repeat( 'a', 32 );
ila_assert( ec_cross_site_authenticate_internal_request( null ) instanceof WP_Error, 'swapped nonce is rejected' );
unset( $_SERVER['HTTP_X_EC_INTERNAL_NONCE'] );
ila_assert( ec_cross_site_authenticate_internal_request( null ) instanceof WP_Error, 'missing nonce is rejected' );
ila_assert( 0 === $GLOBALS['ila_current_user'], 'rejected nonces never set a user' );

// The key is derived for this purpose, never AUTH_SALT directly; expiry holds.
$nonce = str_repeat( 'b', 32 );
$now   = time();
$sig   = ec_cross_site_sign_request( 41, $now, $nonce );
ila_assert( hash_hmac( 'sha256', "ec-internal:41:$now", wp_salt( 'auth' ) ) !== $sig, 'legacy AUTH_SALT signature is not accepted' );
ila_assert( hash_hmac( 'sha256', "ec-internal-v2:41:$now:$nonce", wp_salt( 'auth' ) ) !== $sig, 'raw salt is not used as the HMAC key' );
ila_assert( ! ec_cross_site_verify_signature( 41, $now - 301, ec_cross_site_sign_request( 41, $now - 301, $nonce ), $nonce ), 'expired assertion fails' );
ila_assert( ! ec_cross_site_verify_signature( 41, $now + 301, ec_cross_site_sign_request( 41, $now + 301, $nonce ), $nonce ), 'future-dated assertion fails' );

// Localhost alone is not authority; non-local callers are ignored; storage failure fails closed.
ila_reset();
ila_assert( null === ec_cross_site_authenticate_internal_request( null ), 'localhost without an assertion does nothing' );
ila_send();
$_SERVER['REMOTE_ADDR'] = '203.0.113.1';
ila_assert( null === ec_cross_site_authenticate_internal_request( null ), 'non-local caller is ignored' );
$_SERVER['REMOTE_ADDR'] = '::1';
$GLOBALS['wpdb']->fail  = true;
$denied                = ec_cross_site_authenticate_internal_request( null );
ila_assert( $denied instanceof WP_Error, 'replay-store failure denies authentication' );
ila_assert( 0 === $GLOBALS['ila_current_user'], 'replay-store failure never sets a user' );
ila_assert( $denied instanceof WP_Error && 'ec_internal_auth_unavailable' === $denied->code && 503 === $denied->data['status'], 'replay-store failure is reported as unavailable, not as a bad assertion' );

// A transient replay-store error is retried, bounded (extrachill#2666).
ila_reset();
ila_send();
$GLOBALS['wpdb']->fail_next = 2;
ila_assert( true === ec_cross_site_authenticate_internal_request( null ), 'assertion authenticates after two transient store errors' );
ila_assert( 3 === $GLOBALS['wpdb']->inserts, 'store errors are retried until the marker is written' );
ila_assert( 41 === $GLOBALS['ila_current_user'], 'retried assertion sets the asserted user' );
$GLOBALS['ila_current_user'] = 0;
ila_assert( ec_cross_site_authenticate_internal_request( null ) instanceof WP_Error, 'retried assertion is still single use' );
ila_assert( 0 === $GLOBALS['ila_current_user'], 'replay after a retry never sets a user' );

ila_reset();
ila_send();
$GLOBALS['wpdb']->fail_next = 3;
$denied                     = ec_cross_site_authenticate_internal_request( null );
ila_assert( $denied instanceof WP_Error && 'ec_internal_auth_unavailable' === $denied->code, 'store errors past the retry budget deny authentication' );
ila_assert( 3 === $GLOBALS['wpdb']->inserts, 'retries are bounded to three writes' );
ila_assert( 0 === $GLOBALS['ila_current_user'], 'exhausted retries never set a user' );

// A replay is never retried: a clean zero-row insert denies at once.
ila_reset();
ila_send();
ila_assert( true === ec_cross_site_authenticate_internal_request( null ), 'first use authenticates' );
$GLOBALS['ila_current_user'] = 0;
$GLOBALS['wpdb']->inserts    = 0;
$denied                      = ec_cross_site_authenticate_internal_request( null );
ila_assert( $denied instanceof WP_Error && 'ec_internal_auth_failed' === $denied->code && 403 === $denied->data['status'], 'replay is denied as a failed assertion' );
ila_assert( 1 === $GLOBALS['wpdb']->inserts, 'replay is not retried' );

// A write that errors but still lands (SQLite commits, then fails syncing
// the journal) admits its own request once: the stored claim is its own.
ila_reset();
ila_send();
$GLOBALS['wpdb']->fail_next  = 1;
$GLOBALS['wpdb']->land_error = true;
ila_assert( true === ec_cross_site_authenticate_internal_request( null ), 'errored write that landed admits its own request' );
ila_assert( 41 === $GLOBALS['ila_current_user'], 'errored write that landed sets the asserted user' );
ila_assert( 1 === $GLOBALS['wpdb']->inserts, 'a landed write is not written again' );
$GLOBALS['ila_current_user'] = 0;
$denied                      = ec_cross_site_authenticate_internal_request( null );
ila_assert( $denied instanceof WP_Error && 'ec_internal_auth_failed' === $denied->code, 'a landed write still makes the assertion single use' );
ila_assert( 0 === $GLOBALS['ila_current_user'], 'replay of a landed write never sets a user' );

// A replay whose own write errors is still denied: the stored claim is
// another request's, so the retry never admits it.
ila_reset();
ila_send();
ila_assert( true === ec_cross_site_authenticate_internal_request( null ), 'first use authenticates' );
$GLOBALS['ila_current_user'] = 0;
$GLOBALS['wpdb']->fail_next  = 1;
$GLOBALS['wpdb']->land_error = true;
$GLOBALS['wpdb']->inserts    = 0;
$denied                      = ec_cross_site_authenticate_internal_request( null );
ila_assert( $denied instanceof WP_Error && 'ec_internal_auth_failed' === $denied->code && 403 === $denied->data['status'], 'replay whose write errors is denied as a replay' );
ila_assert( 1 === $GLOBALS['wpdb']->inserts, 'replay whose write errors is not retried' );
ila_assert( 0 === $GLOBALS['ila_current_user'], 'replay whose write errors never sets a user' );

// Expired-marker cleanup compares the fixed-width expiry prefix as a string.
ila_reset();
ila_send();
ec_cross_site_authenticate_internal_request( null );
$stored = array_values( $GLOBALS['wpdb']->seen )[0] ?? '';
$gc     = $GLOBALS['wpdb']->deletes[0] ?? array( '', array() );
ila_assert( 1 === preg_match( '/^\d{10}:[0-9a-f]{32}$/D', $stored ), 'marker stores a fixed-width expiry and a random claim' );
ila_assert( false === strpos( $gc[0], 'CAST' ) && preg_match( '/^\d{10}$/D', (string) ( $gc[1][2] ?? '' ) ), 'cleanup compares a fixed-width expiry string' );
ila_assert( ( (string) ( $gc[1][2] ?? '' ) ) < $stored, 'a fresh marker sorts after the cleanup cutoff' );

// Each assertion is unique, and earlier authentication results are preserved.
ila_reset();
$first  = ila_send();
$second = ec_cross_site_build_auth_headers( 41 );
ila_assert( $first['X-EC-Internal-Nonce'] !== $second['X-EC-Internal-Nonce'], 'each assertion carries a fresh nonce' );
ila_assert( true === ec_cross_site_authenticate_internal_request( true ), 'existing authentication result is preserved' );
ila_assert( 0 === $GLOBALS['ila_current_user'], 'preserved result does not switch user' );

if ( $failures > 0 ) {
	echo "\n{$failures} failure(s)\n";
	exit( 1 );
}
echo "\nAll internal loopback auth checks passed.\n";
