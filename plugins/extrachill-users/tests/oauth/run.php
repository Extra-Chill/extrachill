<?php
/** Standalone OAuth unit tests: php tests/oauth/run.php (PHP OpenSSL required). */
// phpcs:disable Universal.Files.SeparateFunctionsFromOO.Mixed, Generic.CodeAnalysis.UnusedFunctionParameter, WordPress.WP.AlternativeFunctions.json_encode_json_encode, WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- standalone test harness stubs WordPress functions.
define( 'ABSPATH', __DIR__ );
define( 'MINUTE_IN_SECONDS', 60 );
class WP_Error {
	public function __construct( public $code, public $message, public $data = array() ) {}
	public function get_error_message() { return $this->message; }
}
function is_wp_error( $v ) { return $v instanceof WP_Error; }
function sanitize_text_field( $v ) { return trim( strip_tags( $v ) ); }
function sanitize_email( $v ) { return filter_var( $v, FILTER_SANITIZE_EMAIL ); }
function esc_url_raw( $v ) { return $v; }
function absint( $v ) { return abs( (int) $v ); }
function get_site_option( $k, $default_value = '' ) { return $GLOBALS['options'][ $k ] ?? $default_value; }
function get_site_transient( $key ) { return $GLOBALS['site_transients'][ $key ] ?? false; }
function set_site_transient( $key, $value, $ttl ) {
	$GLOBALS['site_transients'][ $key ] = $value;
	return true;
}
function delete_site_transient( $key ) {
	if ( ! isset( $GLOBALS['site_transients'][ $key ] ) ) {
		return false;
	}
	unset( $GLOBALS['site_transients'][ $key ] );
	return true;
}
function get_transient( $k ) { return false; }
function set_transient( $k, $v, $ttl ) {}
function wp_remote_post( $url, $args ) {
	if ( 'https://appleid.apple.com/auth/token' === $url ) {
		$GLOBALS['apple_token_requests'][] = $args['body'];
		return $GLOBALS['apple_token_response'];
	}
	check( 'https://github.com/login/oauth/access_token' === $url && 'pkce-verifier' === $args['body']['code_verifier'], 'GitHub server token exchange uses PKCE' );
	return array( 'access_token' => 'gho_mock' );
}
function wp_remote_get( $url, $args ) {
	if ( str_starts_with( $url, 'https://api.github.com/' ) ) {
		check( 'Bearer gho_mock' === $args['headers']['Authorization'] && 0 === $args['redirection'], 'GitHub authenticated request does not follow redirects' );
		$GLOBALS['github_requests'][] = $url;
		return $GLOBALS['github_responses'][ $url ];
	}
	check( in_array( $url, array( 'https://appleid.apple.com/auth/keys', EC_GOOGLE_JWKS_URL ), true ), 'JWKS URL' );
	return array( 'keys' => array( $GLOBALS['jwk'] ) );
}
function wp_remote_retrieve_response_code( $r ) { return 200; }
function wp_remote_retrieve_body( $r ) { return json_encode( $r ); }
function wp_remote_retrieve_header( $r, $h ) { return 'max-age=3600'; }
function get_users( $args ) {
	foreach ( $GLOBALS['users'] as $u ) {
		if ( ( $GLOBALS['meta'][ $u->ID ][ $args['meta_key'] ] ?? '' ) === $args['meta_value'] ) {
			return array( $u ); }
	}
	return array();
}
function get_user_by( $field, $v ) {
	foreach ( $GLOBALS['users'] as $u ) {
		if ( ( 'email' === $field ? $u->user_email : $u->ID ) === $v ) {
			return $u; }
	}
	return false;
}
function update_user_meta( $id, $k, $v ) { $GLOBALS['meta'][ $id ][ $k ] = $v; }
function get_user_meta( $id, $key, $single ) { return $GLOBALS['meta'][ $id ][ $key ] ?? ''; }
function add_user_meta( $id, $key, $value, $unique ) {
	if ( $unique && isset( $GLOBALS['meta'][ $id ][ $key ] ) ) {
		return false;
	}
	$GLOBALS['meta'][ $id ][ $key ] = $value;
	return true;
}
function is_email( $value ) { return filter_var( $value, FILTER_VALIDATE_EMAIL ); }
function __( $text, $domain ) { return $text; }
function wp_generate_uuid4() { return '12345678-1234-4234-8234-123456789abc'; }
function get_rest_url( $blog_id, $path, $scheme ) { return $scheme . '://community.extrachill.com/wp-json/' . $path; }
function rest_url( $path ) { return get_rest_url( 2, $path, 'https' ); }
function home_url( $path ) { return 'https://community.extrachill.com' . $path; }
function add_query_arg( $key, $value, $url ) { return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . $key . '=' . $value; }
function ec_users_login_url_with_redirect( $url, $return_to ) { return add_query_arg( 'redirect_to', rawurlencode( $return_to ), $url ); }
function wp_update_user( $data ) { $GLOBALS['users'][ $data['ID'] ]->display_name = $data['display_name']; }
function wp_generate_password( ...$args ) { return 'random-password'; }
function wp_rand( $min, $max ) { return 12345; }
function ec_generate_username_from_name( $name ) { return strtolower( str_replace( ' ', '', $name ) ); }
function ec_generate_username_from_email( $email ) { return strstr( $email, '@', true ); }
function apply_filters( $hook, $v, ...$args ) {
	if ( 'extrachill_create_community_user' === $hook ) {
		$GLOBALS['created'] = $args[0];
		return add_test_user( $args[0]['email'], $args[0]['username'] )->ID;
	}
	return $GLOBALS['filters'][ $hook ] ?? $v;
}
function do_action( $hook, ...$args ) { $GLOBALS['actions'][ $hook ][] = $args; }
function extrachill_users_is_uuid_v4( $v ) { return (bool) preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $v ); }
function ec_get_blog_id( $v ) { return 2; }
function is_user_member_of_blog( ...$args ) { return $GLOBALS['member']; }
function extrachill_users_record_registration_newsletter_consent( ...$args ) { $GLOBALS['consent'][] = $args; }
function wp_native_auth_generate_access_token( ...$args ) {
	$GLOBALS['access'][] = $args;
	return array(
		'token'      => 'access',
		'expires_at' => 2000000000,
	);
}
function wp_native_auth_issue_refresh_token( ...$args ) {
	$GLOBALS['refresh'][] = $args;
	return array(
		'token'      => 'refresh',
		'expires_at' => 2000001000,
	);
}
function ec_is_onboarding_complete( $id ) { return false; }
function extrachill_users_maybe_challenge_login( $user, $device_id, $login_options, $flow ) {
	if ( empty( $GLOBALS['challenge'] ) ) {
		return null;
	}
	$GLOBALS['challenge_calls'][] = array( $user->ID, $device_id, $login_options, $flow );
	return array(
		'challenge_required' => true,
		'challenge_policy'   => 'two-factor',
	);
}
function ec_users_is_valid_return_to_url( $url ) { return str_starts_with( $url, 'https://community.extrachill.com/' ); }
function ec_users_create_account_created_token( $id ) { return 'created'; }
function ec_users_post_registration_redirect_url( $join, $complete, $url, $token ) { return $url ? $url : 'https://community.extrachill.com/'; }
function get_avatar_url( ...$args ) { return 'avatar'; }
function wp_set_current_user( ...$args ) { ++$GLOBALS['cookies']; }
function wp_set_auth_cookie( ...$args ) { ++$GLOBALS['cookies']; }
require dirname( __DIR__, 2 ) . '/inc/oauth/jwt-rs256.php';
require dirname( __DIR__, 2 ) . '/inc/oauth/google-service.php';
require dirname( __DIR__, 2 ) . '/inc/oauth/apple-service.php';
function ec_is_apple_server_credentials_configured() {
	foreach ( array( 'extrachill_apple_client_id', 'extrachill_apple_team_id', 'extrachill_apple_key_id', 'extrachill_apple_private_key' ) as $k ) {
		if ( empty( $GLOBALS['options'][ $k ] ) ) {
			return false;
		}
	}
	return true;
}
if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( $data ) { return json_encode( $data ); }
}
require dirname( __DIR__, 2 ) . '/inc/oauth/web-flow.php';
require dirname( __DIR__, 2 ) . '/inc/oauth/apple-web.php';
require dirname( __DIR__, 2 ) . '/inc/oauth/github-service.php';

function check( $condition, $label ) {
	if ( ! $condition ) {
		throw new RuntimeException( $label ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI test failure label.
	}
	$GLOBALS['checks'] = ( $GLOBALS['checks'] ?? 0 ) + 1;
}
function add_test_user( $email, $name = 'existing' ) {
	$id                      = count( $GLOBALS['users'] ) + 1;
	$GLOBALS['users'][ $id ] = (object) array(
		'ID'           => $id,
		'user_email'   => $email,
		'user_login'   => $name,
		'display_name' => $name,
	);
	return $GLOBALS['users'][ $id ];
}
function reset_accounts() {
	foreach ( array( 'users', 'meta', 'filters', 'actions', 'consent', 'access', 'refresh', 'challenge_calls' ) as $key ) {
		$GLOBALS[ $key ] = array();
	}
	$GLOBALS['member']    = true;
	$GLOBALS['challenge'] = false;
	$GLOBALS['cookies']   = 0;
}
function b64( $s ) {
	return rtrim( strtr( base64_encode( $s ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- base64url encoding for JWT fixtures.
}
function jwt( $claims ) {
	$body = b64( json_encode( array(
		'alg' => 'RS256',
		'kid' => 'local',
	) ) ) . '.' . b64( json_encode( $claims ) );
	openssl_sign( $body, $signature, $GLOBALS['key'], OPENSSL_ALGO_SHA256 );
	return $body . '.' . b64( $signature );
}
$GLOBALS['key']     = openssl_pkey_new( array(
	'private_key_bits' => 2048,
	'private_key_type' => OPENSSL_KEYTYPE_RSA,
) );
$details            = openssl_pkey_get_details( $GLOBALS['key'] );
$GLOBALS['jwk']     = array(
	'kid' => 'local',
	'kty' => 'RSA',
	'n'   => b64( $details['rsa']['n'] ),
	'e'   => b64( $details['rsa']['e'] ),
);
$GLOBALS['options'] = array(
	'extrachill_apple_bundle_id'  => 'com.extrachill.app',
	'extrachill_apple_client_id'  => 'com.extrachill.web',
	'extrachill_google_client_id' => 'google-client',
);
$claims             = array(
	'sub'              => 'apple-sub',
	'aud'              => 'com.extrachill.app',
	'iss'              => 'https://appleid.apple.com',
	'exp'              => time() + 3600,
	'iat'              => time(),
	'nonce'            => hash( 'sha256', 'raw-nonce' ),
	'email'            => 'relay@privaterelay.appleid.com',
	'email_verified'   => true,
	'is_private_email' => 'true',
);
foreach ( array( true, 'true', false, 'false', 1 ) as $verified ) {
	$c = array_merge( $claims, array(
		'email_verified'   => $verified,
		'is_private_email' => $verified,
	) );
	$r = ec_verify_apple_token( jwt( $c ), 'raw-nonce' );
	check( ! is_wp_error( $r ) && in_array( $verified, array( true, 'true' ), true ) === $r['email_verified'] && $r['is_private_email'] === $r['email_verified'], 'strict Apple boolean normalization' );
}
foreach ( array( '', 'wrong-nonce' ) as $nonce ) {
	check( is_wp_error( ec_verify_apple_token( jwt( $claims ), $nonce ) ), 'required matching raw nonce' ); }
foreach ( array( 'nonce', 'sub' ) as $missing ) {
	$c = $claims;
	unset( $c[ $missing ] );
	check( is_wp_error( ec_verify_apple_token( jwt( $c ), 'raw-nonce' ) ), 'required claim ' . $missing );
}
foreach ( array( 'com.extrachill.app', 'com.extrachill.web', 'unknown' ) as $aud ) {
	$c = array_merge( $claims, array( 'aud' => $aud ) );
	check( is_wp_error( ec_verify_apple_token( jwt( $c ), 'raw-nonce' ) ) === ( 'unknown' === $aud ), 'audience allowlist' );
}
$c = array_merge( $claims, array( 'aud' => array( 'unknown', 'com.extrachill.app' ) ) );
check( ! is_wp_error( ec_verify_apple_token( jwt( $c ), 'raw-nonce' ) ), 'array token audience' );
$tampered = jwt( $claims );
$parts    = explode( '.', $tampered );
$parts[1] = b64( json_encode( array_merge( $claims, array( 'sub' => 'forged' ) ) ) );
check( is_wp_error( ec_verify_apple_token( implode( '.', $parts ), 'raw-nonce' ) ), 'forged signature rejected' );
foreach ( array( array( 'exp' => time() - 60 ), array( 'iat' => time() + 600 ), array( 'iss' => 'https://evil.example' ) ) as $override ) {
	check( is_wp_error( ec_verify_apple_token( jwt( array_merge( $claims, $override ) ), 'raw-nonce' ) ), 'registered JWT claim validation' );
}
$identity = ec_verify_apple_token( jwt( $claims ), 'raw-nonce' );
reset_accounts();
$linked = add_test_user( 'different@example.com' );
ec_link_apple_account( $linked->ID, 'apple-sub' );
$other = add_test_user( $identity['email'] );
$r     = ec_oauth_apple_user( $identity, array( 'given_name' => 'Untrusted' ), array() );
check( $r['user_id'] === $linked->ID && 'existing' === $r['user']->display_name, 'subject takes precedence; profile never updates linked users' );
$no_email = $identity;
unset( $no_email['email'] );
check( ec_oauth_apple_user( $no_email, array(), array() )['user_id'] === $linked->ID, 'linked subject without email' );
reset_accounts();
check( is_wp_error( ec_oauth_apple_user( $no_email, array(), array() ) ), 'unlinked subject requires email' );
$existing = add_test_user( $identity['email'] );
$GLOBALS['filters']['ec_apple_auto_link_verified_email'] = false;
$r = ec_oauth_apple_user( $identity, array(), array() );
check( is_wp_error( $r ) && 409 === $r->data['status'], 'disabled email linking conflict' );
$GLOBALS['filters'] = array();
$unverified         = array_merge( $identity, array( 'email_verified' => false ) );
check( is_wp_error( ec_oauth_apple_user( $unverified, array(), array() ) ) && empty( $GLOBALS['meta'] ), 'unverified email cannot link' );
$r = ec_oauth_apple_user( $identity, array( 'given_name' => 'Ignored' ), array() );
check( $r['linked_existing'] && $r['user_id'] === $existing->ID && isset( $GLOBALS['actions']['ec_apple_account_linked'] ) && isset( $GLOBALS['meta'][ $existing->ID ]['oauth_linked_at'] ), 'verified email auto-links and fires action' );
check( ec_users_has_verified_oauth_email( $existing->ID, $identity['email'] ), 'verified Apple email can be reused as inbox proof' );
check( ! ec_users_has_verified_oauth_email( $existing->ID, 'different@example.com' ), 'OAuth proof cannot follow an account email change' );
reset_accounts();
$r = ec_oauth_apple_user( $identity, array(
	'given_name'  => 'Apple',
	'family_name' => 'User',
), array( 'email' => 'attacker@example.com' ) );
check( $r['is_new'] && 'Apple User' === $r['user']->display_name && $identity['email'] === $r['user']->user_email && 'appleuser' === $r['user']->user_login, 'creation uses relay email and creation-only profile' );

$device = '12345678-1234-4234-8234-123456789abc';
reset_accounts();
$r = ec_apple_login_with_tokens( jwt( $claims ), $device, array(
	'raw_nonce'            => 'raw-nonce',
	'newsletter_consent'   => true,
	'device_name'          => 'iPhone',
	'set_cookie'           => true,
	'success_redirect_url' => 'https://evil.example/',
) );
check( $r['success'] && 'access' === $r['access_token'] && 'refresh' === $r['refresh_token'] && false === $r['onboarding_completed'], 'Apple shared token response' );
check( 0 === $GLOBALS['cookies'] && 'https://community.extrachill.com/' === $r['redirect_url'], 'native flow ignores cookie and redirect options' );
check( array( 1, $identity['email'], true, 'web', 'apple', '' ) === $GLOBALS['consent'][0] && array( 1, $device, 'iPhone' ) === $GLOBALS['refresh'][0], 'Apple consent and token inputs' );
check( is_wp_error( ec_apple_login_with_tokens( jwt( $claims ), 'bad', array( 'raw_nonce' => 'raw-nonce' ) ) ), 'device validation' );
$GLOBALS['member'] = false;
check( is_wp_error( ec_apple_login_with_tokens( jwt( $claims ), $device, array( 'raw_nonce' => 'raw-nonce' ) ) ) && 1 === count( $GLOBALS['access'] ), 'membership checked before tokens' );
reset_accounts();
$google = array_merge( $claims, array(
	'sub'  => 'google-sub',
	'aud'  => 'google-client',
	'iss'  => 'accounts.google.com',
	'name' => 'Google User',
) );
$r      = ec_google_login_with_tokens( jwt( $google ), $device, array(
	'newsletter_consent'   => true,
	'set_cookie'           => true,
	'device_name'          => 'browser',
	'success_redirect_url' => 'https://community.extrachill.com/feature/',
) );
check( $r['success'] && 'access' === $r['access_token'] && 2 === $GLOBALS['cookies'] && 'https://community.extrachill.com/feature/' === $r['redirect_url'], 'Google still uses shared tail with browser behavior' );
check( 'google' === $GLOBALS['consent'][0][4] && array( 1, $device, 'browser' ) === $GLOBALS['refresh'][0], 'Google attribution and device preserved' );
check( array( 'success', 'access_token', 'access_expires_at', 'refresh_token', 'refresh_expires_at', 'onboarding_completed', 'redirect_url', 'user' ) === array_keys( $r ), 'unchanged token response keys' );
reset_accounts();
$GLOBALS['challenge'] = true;
$r                    = ec_google_login_with_tokens( jwt( $google ), $device, array(
	'set_cookie'           => true,
	'success_redirect_url' => 'https://community.extrachill.com/feature/',
) );
check( ! empty( $r['challenge_required'] ) && 0 === $GLOBALS['cookies'] && empty( $GLOBALS['access'] ) && empty( $GLOBALS['refresh'] ), 'Google 2FA challenge stops before cookies and tokens' );
check( 'oauth' === $GLOBALS['challenge_calls'][0][3]['flow'] && 'google' === $GLOBALS['challenge_calls'][0][3]['provider'] && 'https://community.extrachill.com/feature/' === $GLOBALS['challenge_calls'][0][3]['success_redirect_url'], 'Google challenge carries the OAuth flow' );
reset_accounts();
$GLOBALS['challenge'] = true;
$r                    = ec_apple_login_with_tokens( jwt( $claims ), $device, array( 'raw_nonce' => 'raw-nonce' ) );
check( ! empty( $r['challenge_required'] ) && empty( $GLOBALS['access'] ) && 'apple' === $GLOBALS['challenge_calls'][0][3]['provider'], 'Apple 2FA challenge stops before tokens' );
$google['aud'] = array( 'other', 'google-client' );
check( ! is_wp_error( ec_verify_google_token( jwt( $google ) ) ), 'Google array audience compatibility' );
$google['email_verified'] = 'true';
check( is_wp_error( ec_verify_google_token( jwt( $google ) ) ), 'Google still requires boolean verified email' );
// GitHub OAuth state must match the initiating browser, be fresh and be used once.
$state   = str_repeat( 'a', 64 );
$browser = str_repeat( 'b', 64 );
$state_key = 'ec_github_state_' . hash( 'sha256', $state );
$flow    = array(
	'browser_hash' => hash( 'sha256', $browser ),
	'expires_at'   => time() + 600,
	'pkce'         => 'pkce-verifier',
	'from_join'    => true,
	'return_to'    => 'https://community.extrachill.com/feature/',
);
$GLOBALS['site_transients'][ $state_key ] = $flow;
check( is_wp_error( ec_github_consume_state( '', $browser ) ), 'GitHub missing state rejected' );
check( is_wp_error( ec_github_consume_state( str_repeat( 'c', 64 ), $browser ) ), 'GitHub unknown state rejected' );
check( is_wp_error( ec_github_consume_state( $state, '' ) ), 'GitHub missing browser binding rejected' );
check( is_wp_error( ec_github_consume_state( $state, str_repeat( 'c', 64 ) ) ), 'GitHub wrong browser rejected' );
check( $flow === ec_github_consume_state( $state, $browser ), 'GitHub valid state returns stored flow' );
check( is_wp_error( ec_github_consume_state( $state, $browser ) ), 'GitHub consumed state rejected' );
$GLOBALS['site_transients'][ $state_key ] = array_merge( $flow, array( 'expires_at' => time() - 1 ) );
check( is_wp_error( ec_github_consume_state( $state, $browser ) ), 'GitHub expired state rejected' );
check( '' === ec_github_signin_url( $flow['return_to'], false ), 'GitHub does not expose an unconfigured entry point' );
$GLOBALS['options']['extrachill_github_client_id'] = 'client';
check( ! ec_is_github_oauth_configured(), 'GitHub requires both credentials' );
$GLOBALS['options']['extrachill_github_client_secret'] = 'secret';
check( ec_is_github_oauth_configured(), 'GitHub enabled with both credentials' );
$start = ec_github_start_oauth( 'https://untrusted.example/', true );
parse_str( parse_url( $start, PHP_URL_QUERY ), $start_query );
$stored_flow = get_site_transient( 'ec_github_state_' . hash( 'sha256', $start_query['state'] ) );
check( 'user:email' === $start_query['scope'] && 'S256' === $start_query['code_challenge_method'] && b64( hash( 'sha256', $stored_flow['pkce'], true ) ) === $start_query['code_challenge'], 'GitHub start uses email scope and binds PKCE' );
check( 'https://community.extrachill.com/wp-json/extrachill/v1/auth/github/callback' === $start_query['redirect_uri'] && '' === $stored_flow['return_to'] && $stored_flow['from_join'], 'GitHub start pins the canonical callback and drops unsafe destinations' );

reset_accounts();
$existing = add_test_user( 'developer@example.com' );
$profile  = 'https://api.github.com/user';
$emails   = 'https://api.github.com/user/emails?per_page=100';
$GLOBALS['github_responses'] = array(
	$profile => array( 'id' => 123, 'email' => $existing->user_email ),
	$emails  => array(),
);
foreach ( array( array( true, false ), array( false, true ), array( true, 'true' ) ) as list( $primary, $verified ) ) {
	$GLOBALS['github_responses'][ $emails ] = array( array(
		'email'    => $existing->user_email,
		'primary'  => $primary,
		'verified' => $verified,
	) );
	check( is_wp_error( ec_github_complete_oauth( 'code', $flow ) ) && empty( $GLOBALS['meta'] ) && 0 === $GLOBALS['cookies'] && 1 === count( $GLOBALS['users'] ), 'Only a boolean verified primary email can link or register' );
}
$GLOBALS['github_responses'][ $emails ][0]['verified'] = true;
check( array( 'redirect_url' => $flow['return_to'] ) === ec_github_complete_oauth( 'code', $flow ) && 2 === $GLOBALS['cookies'], 'GitHub browser login returns only a redirect and sets cookies' );
check( '123' === $GLOBALS['meta'][ $existing->ID ]['github_user_id'] && 1 === count( $GLOBALS['users'] ), 'GitHub links the existing account by verified primary email' );
$GLOBALS['github_responses'][ $profile ]['id'] = 124;
check( is_wp_error( ec_github_complete_oauth( 'code', $flow ) ) && '123' === $GLOBALS['meta'][ $existing->ID ]['github_user_id'], 'GitHub cannot replace a different linked ID' );
$GLOBALS['github_responses'][ $profile ]['id'] = 123;
$GLOBALS['github_requests']                   = array();
check( ! is_wp_error( ec_github_complete_oauth( 'code', $flow ) ) && array( $profile ) === $GLOBALS['github_requests'], 'GitHub linked ID signs in without reading email' );

reset_accounts();
check( ! is_wp_error( ec_github_complete_oauth( 'code', $flow ) ) && 'github' === $GLOBALS['created']['registration_method'] && $GLOBALS['created']['from_join'], 'GitHub registration uses the shared creation path and carries join intent' );

reset_accounts();
$GLOBALS['challenge'] = true;
$r                    = ec_github_complete_oauth( 'code', $flow );
check( str_starts_with( $r['redirect_url'], 'https://community.extrachill.com/login/' ) && str_contains( $r['redirect_url'], 'oauth_challenge=1' ), 'GitHub hands the challenge back to the login block' );
check( 0 === $GLOBALS['cookies'] && empty( $GLOBALS['access'] ) && 'github' === $GLOBALS['challenge_calls'][0][3]['provider'], 'GitHub 2FA stops before authentication cookies and tokens' );

// Apple web sign-in.
$GLOBALS['apple_token_response'] = null;
openssl_pkey_export( openssl_pkey_new( array( 'private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1' ) ), $apple_pem );
check( '' === ec_apple_web_signin_url( 'https://community.extrachill.com/feature/', false ), 'Apple web hidden without server credentials' );
$GLOBALS['options']['extrachill_apple_team_id']     = 'TEAM';
$GLOBALS['options']['extrachill_apple_key_id']      = 'KEY';
$GLOBALS['options']['extrachill_apple_private_key'] = $apple_pem;
check( str_contains( ec_apple_web_signin_url( 'https://community.extrachill.com/feature/', true ), '/auth/apple/web/start' ), 'Apple web entry point exposed when configured' );
$apple_start = ec_apple_web_start_oauth( 'https://untrusted.example/', true );
parse_str( parse_url( $apple_start, PHP_URL_QUERY ), $apple_query );
$apple_flow = get_site_transient( 'ec_apple_state_' . hash( 'sha256', $apple_query['state'] ) );
check( str_starts_with( $apple_start, 'https://appleid.apple.com/auth/authorize?' ) && 'form_post' === $apple_query['response_mode'] && 'code' === $apple_query['response_type'] && 'name email' === $apple_query['scope'] && 'com.extrachill.web' === $apple_query['client_id'], 'Apple start requests a form_post code with name and email' );
check( hash( 'sha256', $apple_flow['nonce'] ) === $apple_query['nonce'] && 'https://community.extrachill.com/wp-json/extrachill/v1/auth/apple/web/callback' === $apple_query['redirect_uri'] && '' === $apple_flow['return_to'] && $apple_flow['from_join'], 'Apple start binds a hashed nonce, pins the callback, and drops unsafe destinations' );
check( array( 'given_name' => 'Jerry', 'family_name' => 'Garcia' ) === ec_apple_web_profile( '{"name":{"firstName":"Jerry","lastName":"Garcia"},"email":"x@example.com"}' ) && array( 'given_name' => '', 'family_name' => '' ) === ec_apple_web_profile( 'not json' ), 'Apple first-authorization name is parsed defensively' );
check( str_contains( ec_apple_web_callback_redirect( str_repeat( 'a', 64 ), 'code' ), 'apple_error=1' ), 'Apple callback without a browser binding returns to the login block with an error' );

reset_accounts();
$web_flow = array(
	'nonce'     => 'raw-web-nonce',
	'return_to' => 'https://community.extrachill.com/feature/',
	'from_join' => false,
);
$apple_claims = array(
	'iss'            => 'https://appleid.apple.com',
	'aud'            => 'com.extrachill.web',
	'sub'            => 'apple-web-sub',
	'email'          => 'fan@privaterelay.appleid.com',
	'email_verified' => 'true',
	'iat'            => time(),
	'exp'            => time() + 300,
	'nonce'          => hash( 'sha256', 'raw-web-nonce' ),
);
$GLOBALS['apple_token_response'] = array( 'id_token' => jwt( array_merge( $apple_claims, array( 'nonce' => hash( 'sha256', 'other' ) ) ) ), 'refresh_token' => 'r1' );
check( is_wp_error( ec_apple_web_complete_oauth( 'code', $web_flow ) ) && empty( $GLOBALS['users'] ) && 0 === $GLOBALS['cookies'], 'Apple web rejects an identity token for another nonce' );
$GLOBALS['apple_token_response'] = array( 'id_token' => jwt( $apple_claims ), 'refresh_token' => 'r1' );
$r = ec_apple_web_complete_oauth( 'code', $web_flow, '{"name":{"firstName":"Jerry","lastName":"Garcia"}}' );
$new_id = array_key_last( $GLOBALS['users'] );
check( array( 'redirect_url' => $web_flow['return_to'] ) === $r && 2 === $GLOBALS['cookies'], 'Apple web login returns only a redirect and sets cookies' );
check( 'apple-web-sub' === $GLOBALS['meta'][ $new_id ]['apple_user_id'] && 'r1' === $GLOBALS['meta'][ $new_id ]['apple_refresh_token'] && 'Jerry Garcia' === $GLOBALS['users'][ $new_id ]->display_name, 'Apple web links the subject, stores the refresh token for revocation, and uses the first-auth name' );
$last = end( $GLOBALS['apple_token_requests'] );
check( 3 === count( explode( '.', $last['client_secret'] ) ) && 'authorization_code' === $last['grant_type'] && 'com.extrachill.web' === $last['client_id'], 'Apple web exchanges the code with the ES256 client secret' );

reset_accounts();
$GLOBALS['challenge'] = true;
$r                    = ec_apple_web_complete_oauth( 'code', $web_flow );
check( str_contains( $r['redirect_url'], 'oauth_challenge=1' ) && 0 === $GLOBALS['cookies'] && 'apple' === $GLOBALS['challenge_calls'][0][3]['provider'], 'Apple web 2FA hands off to the login block before cookies' );

echo 'Passed ' . (int) $GLOBALS['checks'] . " OAuth checks.\n";
