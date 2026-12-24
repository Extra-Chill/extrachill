<?php
/**
 * Auth token service functions (Extra Chill policy layer).
 *
 * As of the eu#76 auth-stack consolidation, the duplicated token PRIMITIVES
 * (signed-JWT access tokens, opaque refresh generation/hashing, the
 * {base_prefix}extrachill_refresh_tokens table, and the duplicate
 * determine_current_user bearer filter) have been DELETED. wp-native-auth now
 * owns the single token stack:
 *   - wp_native_auth_generate_access_token() / wp_native_auth_validate_access_token()
 *   - wp_native_auth_issue_refresh_token() / wp_native_auth_refresh_tokens()
 *   - wp_native_auth_revoke_refresh_token()
 *   - the {base_prefix}wp_native_auth_refresh_tokens table
 *   - the single determine_current_user @20 bearer filter
 *
 * This file keeps the Extra Chill SERVICE + POLICY layer that wp-native-auth
 * deliberately does not implement (2FA fallback redirect, community-blog membership,
 * user blocking, invite redemption, onboarding response fields, cookie
 * issuance). Client-facing response shapes are UNCHANGED — every function
 * below returns exactly the same array shape it returned before the cutover.
 *
 * @package ExtraChill\Users
 */

defined( 'ABSPATH' ) || exit;

require_once EXTRACHILL_USERS_PLUGIN_DIR . 'inc/auth-tokens/tokens.php';

/**
 * Issue an access + refresh token pair via the wp-native-auth primitives.
 *
 * Internal helper that centralizes the delegation so the login/register/google
 * flows all mint tokens the same way. Returns the raw token pair the EC
 * response shapes wrap.
 *
 * Mint before setting an auth cookie or firing `wp_login`: a failed refresh
 * token write returns an error, which must not leave the browser signed in.
 *
 * @param int    $user_id     User ID.
 * @param string $device_id   Device ID (UUID v4).
 * @param string $device_name Optional device name.
 * @return array{access:array{token:string,expires_at:int}, refresh:array{token:string,expires_at:int}}|WP_Error
 */
function extrachill_users_mint_token_pair( int $user_id, string $device_id, string $device_name = '' ): array|WP_Error {
	$access  = wp_native_auth_generate_access_token( $user_id, $device_id );
	$refresh = wp_native_auth_issue_refresh_token( $user_id, $device_id, $device_name );
	if ( is_wp_error( $refresh ) ) {
		return $refresh;
	}

	return array(
		'access'  => $access,
		'refresh' => $refresh,
	);
}

/**
 * Explain a failed token mint to someone whose account was just created.
 *
 * The account stays, so the message must send the person to sign in rather
 * than register again. The original code and status are kept.
 *
 * @param WP_Error $error   Error from extrachill_users_mint_token_pair().
 * @param string   $message What happened and how to sign in.
 */
function extrachill_users_new_account_mint_error( WP_Error $error, string $message ): WP_Error {
	return new WP_Error( $error->get_error_code(), $message, $error->get_error_data() );
}

/**
 * Build the Extra Chill user payload shape for auth responses.
 *
 * This is the EC client contract — id, username, display_name, avatar_url,
 * profile_url — and it must NOT change. (wp-native-auth's own payload adds
 * email/roles/registered_at, which is a different shape; we do not use it for
 * these EC routes.)
 *
 * @param WP_User $user User.
 * @return array<string,mixed>
 */
function extrachill_users_token_user_payload( WP_User $user ): array {
	return array(
		'id'           => (int) $user->ID,
		'username'     => $user->user_login,
		'display_name' => $user->display_name,
		'avatar_url'   => get_avatar_url( $user->ID, array( 'size' => 96 ) ),
		'profile_url'  => function_exists( 'extrachill_get_user_profile_url' )
			? extrachill_get_user_profile_url( $user->ID, $user->user_email )
			: '',
	);
}

/**
 * Refresh service: rotate refresh token, extend expiry, return a new access token.
 *
 * Delegates the rotation + validation + rate-limit to the single wp-native-auth
 * token stack (wp_native_auth_refresh_tokens), which owns the refresh table.
 * The wp-native flow runs the wp_native_auth_pre_login filter, on which the EC
 * bridge enforces community-blog membership and user blocking — so EC policy is
 * preserved. We then RE-SHAPE the response to the EC client contract and apply
 * EC-only behavior (optional cookie issuance), so the client-facing shape is
 * identical to the pre-cutover response.
 *
 * Two Factor members: a refresh never upgrades a device session that did not
 * pass the `two-factor` policy. See extrachill_users_two_factor_refresh_gate().
 *
 * @param string $refresh_token Refresh token.
 * @param string $device_id     Device ID (UUIDv4).
 * @param array  $options       Optional. { 'remember' => bool, 'set_cookie' => bool }.
 * @return array|WP_Error
 */
function extrachill_users_refresh_tokens( string $refresh_token, string $device_id, array $options = array() ) {
	$remember   = ! empty( $options['remember'] );
	$set_cookie = ! empty( $options['set_cookie'] );

	// A cookie needs a session that passed 2FA; the refresh gate checks before
	// the token rotates (extrachill_users_two_factor_refresh_gate()).
	extrachill_users_refresh_cookie_requested( $set_cookie );
	try {
		$result = wp_native_auth_refresh_tokens( $refresh_token, $device_id );
	} finally {
		extrachill_users_refresh_cookie_requested( false );
	}

	if ( is_wp_error( $result ) ) {
		return $result;
	}

	$user = get_user_by( 'id', (int) ( $result['user']['id'] ?? 0 ) );
	if ( ! $user ) {
		return new WP_Error(
			'invalid_user',
			'User not found.',
			array( 'status' => 500 )
		);
	}

	if ( $set_cookie && extrachill_users_refresh_may_set_cookie( $user, $device_id ) ) {
		wp_set_current_user( (int) $user->ID, $user->user_login );
		wp_set_auth_cookie( (int) $user->ID, $remember );
	}

	return array(
		'access_token'       => $result['access_token'],
		'access_expires_at'  => $result['access_expires_at'],
		'refresh_token'      => $result['refresh_token'],
		'refresh_expires_at' => $result['refresh_expires_at'],
		'user'               => extrachill_users_token_user_payload( $user ),
	);
}

/**
 * Whether a refreshed device session may become a web cookie session.
 *
 * Members who use Two Factor need a device session that passed the
 * `two-factor` policy. The refresh gate already refused anything else before
 * the rotation; this is the last check before the cookie is set.
 *
 * @param WP_User $user      Session owner.
 * @param string  $device_id Device UUID.
 */
function extrachill_users_refresh_may_set_cookie( WP_User $user, string $device_id ): bool {
	return ! extrachill_users_user_uses_two_factor( (int) $user->ID )
		|| extrachill_users_two_factor_device_session_time( (int) $user->ID, $device_id ) > 0;
}

/**
 * Revoke a refresh token for a user/device.
 *
 * Delegates to the single wp-native-auth token stack.
 *
 * @param int    $user_id   User ID.
 * @param string $device_id Device ID (UUIDv4).
 * @return bool True if revoked, false if not found.
 */
function extrachill_users_revoke_refresh_token( int $user_id, string $device_id ): bool {
	return wp_native_auth_revoke_refresh_token( $user_id, $device_id );
}

/**
 * Fallback 2FA hand-off to the validate_2fa page.
 *
 * Resolves the user by identifier, validates their password, and if they have
 * 2FA enabled, creates a Two Factor login nonce and returns a response that
 * instructs the frontend to redirect to the wp-login.php validate_2fa page.
 *
 * Fallback only: used while the installed Two Factor plugin lacks its
 * non-rendering login API or wp-native-auth lacks its challenge loop (see
 * extrachill_users_two_factor_policy_active()). With both present, the
 * `two-factor` challenge policy asks for the code in the app or the login
 * block and this function returns null.
 *
 * @param string $identifier Username or email.
 * @param string $password   Password.
 * @param bool   $remember   Whether to remember the user.
 * @param string $redirect_to Optional. URL to redirect to after 2FA. Defaults to home_url().
 * @return array|WP_Error|null Array with requires_2fa on 2FA redirect, WP_Error on bad credentials, null to continue normal flow.
 */
function extrachill_users_maybe_handle_two_factor( string $identifier, string $password, bool $remember = false, string $redirect_to = '' ) {
	if ( ! class_exists( 'Two_Factor_Core' ) || extrachill_users_two_factor_policy_active() ) {
		return null;
	}

	// Resolve the user by username or email.
	$user = get_user_by( 'login', $identifier );
	if ( ! $user ) {
		$user = get_user_by( 'email', $identifier );
	}
	if ( ! $user ) {
		return null; // Let wp_authenticate() handle the "user not found" error.
	}

	if ( ! Two_Factor_Core::is_user_using_two_factor( $user->ID ) ) {
		return null; // Not a 2FA user, continue normal flow.
	}

	// 2FA user detected — validate password before creating nonce.
	if ( ! wp_check_password( $password, $user->user_pass, $user->ID ) ) {
		return new WP_Error(
			'invalid_credentials',
			'Invalid username or password.',
			array( 'status' => 401 )
		);
	}

	// Password valid, 2FA required. Create the login nonce.
	$login_nonce = Two_Factor_Core::create_login_nonce( $user->ID );
	if ( ! $login_nonce ) {
		return new WP_Error(
			'two_factor_nonce_failed',
			'Unable to initiate two-factor authentication. Please try again.',
			array( 'status' => 500 )
		);
	}

	/*
	 * Build the validate_2fa URL with the same parameters Two Factor expects.
	 *
	 * Values must be encoded before add_query_arg() sees them: it does not
	 * encode, so a redirect_to carrying its own query string is spliced in
	 * raw and every '&' in it becomes a separator of *this* URL. The
	 * destination then truncates at the first one.
	 *
	 * That silently broke OAuth sign-in. An authorization URL survived the
	 * login page intact and came back from 2FA as bare
	 * /authorize?response_type=code, with client_id, redirect_uri, state and
	 * the PKCE challenge stripped, producing "The authorization request is
	 * missing a client_id."
	 *
	 * urlencode_deep() mirrors what Two_Factor_Core::login_url() does with
	 * its own params, so any parameter added here is safe by construction.
	 */
	$redirect_url = add_query_arg(
		urlencode_deep(
			array(
				'action'        => 'validate_2fa',
				'wp-auth-id'    => $user->ID,
				'wp-auth-nonce' => $login_nonce['key'],
				'rememberme'    => $remember ? 1 : 0,
				'redirect_to'   => $redirect_to ? $redirect_to : home_url(),
			)
		),
		site_url( 'wp-login.php' )
	);

	return array(
		'requires_2fa' => true,
		'redirect_url' => $redirect_url,
	);
}

/**
 * Login service: authenticates, optionally sets cookies, and returns tokens.
 *
 * EC policy (community membership, user blocking) is enforced here, then
 * wp-native-auth's challenge policies run; token minting is delegated to the
 * wp-native-auth primitives.
 *
 * Returns one of:
 * - the token response (access/refresh tokens, redirect_url, user);
 * - a challenge, returned untouched from wp-native-auth:
 *   { challenge_required: true, challenge_policy, challenge, continuation_token,
 *   continuation_expires_at }. Finish it with
 *   extrachill_users_continue_login_with_tokens();
 * - the fallback { requires_2fa: true, redirect_url } when in-app 2FA is
 *   unavailable (see extrachill_users_maybe_handle_two_factor()).
 *
 * @param string $identifier Username or email.
 * @param string $password Password.
 * @param string $device_id Device ID (UUIDv4).
 * @param array  $options Optional. { 'device_name' => string, 'remember' => bool, 'set_cookie' => bool, 'redirect_to' => string }.
 * @return array|WP_Error
 */
function extrachill_users_login_with_tokens( string $identifier, string $password, string $device_id, array $options = array() ) {
	$device_name      = isset( $options['device_name'] ) ? (string) $options['device_name'] : '';
	$remember         = ! empty( $options['remember'] );
	$set_cookie       = ! empty( $options['set_cookie'] );
	$redirect_to      = isset( $options['redirect_to'] ) ? (string) $options['redirect_to'] : '';
	$safe_redirect_to = function_exists( 'ec_users_is_valid_return_to_url' )
		&& ec_users_is_valid_return_to_url( $redirect_to )
		? esc_url_raw( $redirect_to )
		: home_url();

	$community_blog_id = ec_get_blog_id( 'community' );
	if ( empty( $community_blog_id ) ) {
		return new WP_Error(
			'extrachill_dependency_missing',
			'Community blog ID is not available.',
			array( 'status' => 500 )
		);
	}

	/*
	 * Two-Factor Authentication.
	 *
	 * With the `two-factor` challenge policy active, a 2FA user's password
	 * passes through the normal authenticate stack and the challenge loop
	 * below returns a continuation; the code step happens in the client.
	 *
	 * Without it, Two Factor's filter_authenticate() (priority 31) rejects
	 * REST logins for 2FA users and its wp_login handler exits after
	 * rendering HTML, so 2FA users are detected first and handed to the
	 * validate_2fa page instead.
	 */
	$two_factor_redirect = extrachill_users_maybe_handle_two_factor( $identifier, $password, $remember, $safe_redirect_to );
	if ( null !== $two_factor_redirect ) {
		return $two_factor_redirect;
	}

	$user = extrachill_users_authenticate_primary( $identifier, $password );
	if ( is_wp_error( $user ) ) {
		return new WP_Error(
			'invalid_credentials',
			'Invalid username or password.',
			array( 'status' => 401 )
		);
	}

	if ( function_exists( 'extrachill_users_is_blocked' ) && extrachill_users_is_blocked( (int) $user->ID ) ) {
		return new WP_Error(
			'extrachill_user_blocked',
			'This account has been suspended. Please contact support if you believe this is a mistake.',
			array( 'status' => 403 )
		);
	}

	if ( ! is_user_member_of_blog( $user->ID, $community_blog_id ) ) {
		return new WP_Error(
			'extrachill_not_a_member',
			'User is not a member of the community site.',
			array( 'status' => 403 )
		);
	}

	$challenge = extrachill_users_maybe_challenge_login(
		$user,
		$device_id,
		array(
			'device_name' => $device_name,
			'remember'    => $remember,
			'set_cookie'  => $set_cookie,
		),
		array(
			'flow'        => 'password',
			'redirect_to' => $safe_redirect_to,
		)
	);
	if ( null !== $challenge ) {
		return $challenge;
	}

	$tokens = extrachill_users_mint_token_pair( (int) $user->ID, $device_id, $device_name );
	if ( is_wp_error( $tokens ) ) {
		return $tokens;
	}

	if ( $set_cookie ) {
		wp_set_current_user( $user->ID, $user->user_login );
		wp_set_auth_cookie( $user->ID, $remember );
		do_action( 'wp_login', $user->user_login, $user );
	}

	return extrachill_users_password_login_response(
		$user,
		array(
			'access_token'       => $tokens['access']['token'],
			'access_expires_at'  => gmdate( 'c', (int) $tokens['access']['expires_at'] ),
			'refresh_token'      => $tokens['refresh']['token'],
			'refresh_expires_at' => gmdate( 'c', (int) $tokens['refresh']['expires_at'] ),
		),
		$safe_redirect_to
	);
}

/**
 * Shape a completed password login for Extra Chill clients.
 *
 * @param WP_User              $user         Logged-in user.
 * @param array<string,string> $tokens       access_token, access_expires_at, refresh_token, refresh_expires_at.
 * @param string               $redirect_url Validated destination.
 * @return array<string,mixed>
 */
function extrachill_users_password_login_response( WP_User $user, array $tokens, string $redirect_url ): array {
	return array(
		'access_token'       => $tokens['access_token'],
		'access_expires_at'  => $tokens['access_expires_at'],
		'refresh_token'      => $tokens['refresh_token'],
		'refresh_expires_at' => $tokens['refresh_expires_at'],
		'redirect_url'       => $redirect_url,
		'user'               => extrachill_users_token_user_payload( $user ),
	);
}

/**
 * Continue a login paused by a challenge policy (for example 2FA).
 *
 * Verification, attempt limits, and session minting belong to wp-native-auth.
 * A completed login is reshaped to the response of the entry point that
 * started it (password or Google/Apple), including the destination bound
 * when the challenge was issued. A re-challenge (a re-sent code) comes back
 * unchanged with the same continuation token.
 *
 * @param string              $continuation_token Opaque continuation from the login response.
 * @param string              $device_id          Device UUID used for the login.
 * @param array<string,mixed> $challenge_response Policy response, e.g. { provider, code } or { provider, resend: true }.
 * @return array<string,mixed>|WP_Error
 */
function extrachill_users_continue_login_with_tokens( string $continuation_token, string $device_id, array $challenge_response ) {
	if ( ! function_exists( 'wp_native_auth_continue_login' ) ) {
		return new WP_Error(
			'extrachill_dependency_missing',
			'wp-native-auth is required to continue a login.',
			array( 'status' => 500 )
		);
	}

	extrachill_users_continued_login_flow( array() );

	$result = wp_native_auth_continue_login( $continuation_token, $device_id, $challenge_response );
	if ( is_wp_error( $result ) || ! empty( $result['challenge_required'] ) ) {
		return $result;
	}

	$user = get_user_by( 'id', (int) ( $result['user']['id'] ?? 0 ) );
	if ( ! $user ) {
		return new WP_Error(
			'invalid_user',
			'User not found.',
			array( 'status' => 500 )
		);
	}

	$tokens = array(
		'access_token'       => (string) $result['access_token'],
		'access_expires_at'  => (string) $result['access_expires_at'],
		'refresh_token'      => (string) $result['refresh_token'],
		'refresh_expires_at' => (string) $result['refresh_expires_at'],
	);

	$flow = extrachill_users_continued_login_flow();

	if ( 'oauth' === ( $flow['flow'] ?? '' ) && function_exists( 'ec_oauth_token_login_response' ) ) {
		return ec_oauth_token_login_response(
			$user,
			$tokens,
			array(
				'is_new'               => ! empty( $flow['is_new'] ),
				'set_cookie'           => ! empty( $flow['set_cookie'] ),
				'from_join'            => ! empty( $flow['from_join'] ),
				'success_redirect_url' => isset( $flow['success_redirect_url'] ) ? (string) $flow['success_redirect_url'] : '',
			)
		);
	}

	$redirect_to = isset( $flow['redirect_to'] ) ? (string) $flow['redirect_to'] : '';
	if ( ! function_exists( 'ec_users_is_valid_return_to_url' ) || ! ec_users_is_valid_return_to_url( $redirect_to ) ) {
		$redirect_to = home_url();
	}

	return extrachill_users_password_login_response( $user, $tokens, esc_url_raw( $redirect_to ) );
}

/**
 * Register service: validates, creates user, optionally sets cookies, and returns tokens.
 *
 * User is created with an auto-generated username. Ordinary registrations can
 * participate immediately and customize their profile later; /join still
 * requires artist/professional onboarding.
 *
 * EC policy (Turnstile, invite redemption, onboarding redirect fields,
 * community provisioning) is enforced here; token minting is delegated to the
 * wp-native-auth primitives. Response shape is unchanged.
 *
 * @param array $payload Registration payload from REST route.
 * @return array|WP_Error
 */
function extrachill_users_register_with_tokens( array $payload ) {
	$email            = isset( $payload['email'] ) ? sanitize_email( (string) $payload['email'] ) : '';
	$password         = isset( $payload['password'] ) ? (string) $payload['password'] : '';
	$password_confirm = isset( $payload['password_confirm'] ) ? (string) $payload['password_confirm'] : '';
	$turnstile_token  = isset( $payload['turnstile_response'] ) ? (string) $payload['turnstile_response'] : '';
	$device_id        = isset( $payload['device_id'] ) ? (string) $payload['device_id'] : '';

	$device_name          = isset( $payload['device_name'] ) ? (string) $payload['device_name'] : '';
	$remember             = ! empty( $payload['remember'] );
	$set_cookie           = ! empty( $payload['set_cookie'] );
	$from_join            = ! empty( $payload['from_join'] );
	$registration_page    = isset( $payload['registration_page'] ) ? esc_url_raw( (string) $payload['registration_page'] ) : '';
	$registration_source  = isset( $payload['registration_source'] ) ? sanitize_text_field( (string) $payload['registration_source'] ) : '';
	$registration_method  = isset( $payload['registration_method'] ) ? sanitize_text_field( (string) $payload['registration_method'] ) : '';
	$newsletter_consent   = ! empty( $payload['newsletter_consent'] );
	$success_redirect_url = isset( $payload['success_redirect_url'] ) ? (string) $payload['success_redirect_url'] : '';
	if ( ! function_exists( 'ec_users_is_valid_return_to_url' )
		|| ! ec_users_is_valid_return_to_url( $success_redirect_url ) ) {
		$success_redirect_url = '';
	} else {
		$success_redirect_url = esc_url_raw( $success_redirect_url );
	}
	$referrer = isset( $payload['referrer'] ) ? esc_url_raw( (string) $payload['referrer'] ) : '';
	$utm      = ( isset( $payload['utm'] ) && function_exists( 'extrachill_users_sanitize_utm' ) )
		? extrachill_users_sanitize_utm( $payload['utm'] )
		: array();

	$check = extrachill_users_validate_password_registration( $email, $turnstile_token );
	if ( is_wp_error( $check ) ) {
		return $check;
	}

	if ( empty( $email ) || empty( $password ) || empty( $password_confirm ) ) {
		return new WP_Error(
			'missing_fields',
			'email, password, and password_confirm are required.',
			array( 'status' => 400 )
		);
	}

	if ( ! is_email( $email ) ) {
		return new WP_Error(
			'invalid_email',
			'Email address is not valid.',
			array( 'status' => 400 )
		);
	}

	if ( $password !== $password_confirm ) {
		return new WP_Error(
			'password_mismatch',
			'Passwords do not match.',
			array( 'status' => 400 )
		);
	}

	if ( strlen( $password ) < 8 ) {
		return new WP_Error(
			'password_too_short',
			'Password must be at least 8 characters.',
			array( 'status' => 400 )
		);
	}

	if ( email_exists( $email ) ) {
		// Use generic message to prevent email enumeration.
		return new WP_Error(
			'registration_failed',
			'Registration could not be completed. Please try again or contact support.',
			array( 'status' => 400 )
		);
	}

	if ( empty( $device_id ) || ! extrachill_users_is_uuid_v4( $device_id ) ) {
		return new WP_Error(
			'invalid_device_id',
			'device_id must be a UUID v4.',
			array( 'status' => 400 )
		);
	}

	$community_blog_id = ec_get_blog_id( 'community' );
	if ( empty( $community_blog_id ) ) {
		return new WP_Error(
			'extrachill_dependency_missing',
			'Community blog ID is not available.',
			array( 'status' => 500 )
		);
	}

	$username = function_exists( 'ec_generate_username_from_email' )
		? ec_generate_username_from_email( $email )
		: 'user' . wp_rand( 10000, 99999 );

	$registration_data = array(
		'username'            => $username,
		'password'            => $password,
		'email'               => $email,
		'from_join'           => $from_join,
		'registration_source' => $registration_source,
		'registration_method' => $registration_method,
	);

	if ( ! empty( $registration_page ) ) {
		$registration_data['registration_page'] = $registration_page;
	}

	// Source attribution (last-touch): forward the external referrer and any
	// UTM parameters to the create-user ability, which persists them and folds
	// them into the user_registration analytics event.
	if ( ! empty( $referrer ) ) {
		$registration_data['referrer'] = $referrer;
	}

	if ( ! empty( $utm ) ) {
		$registration_data['utm'] = $utm;
	}

	$user_id = apply_filters( 'extrachill_create_community_user', false, $registration_data );
	if ( is_wp_error( $user_id ) ) {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Expected operational logging for failed auth/registration flows.
		error_log( 'User registration failed: ' . $user_id->get_error_code() . ' - ' . implode( ', ', $user_id->get_error_messages() ) );
		return new WP_Error(
			'registration_failed',
			'Registration could not be completed. Please try again or contact support.',
			array( 'status' => 500 )
		);
	}

	if ( empty( $user_id ) ) {
		return new WP_Error(
			'registration_failed',
			'User registration failed.',
			array( 'status' => 500 )
		);
	}

	update_user_meta( (int) $user_id, 'registration_timestamp', current_time( 'mysql' ) );

	if ( $from_join && ! empty( $success_redirect_url ) ) {
		update_user_meta( (int) $user_id, 'onboarding_redirect_url', $success_redirect_url );
	}

	extrachill_users_record_registration_newsletter_consent( (int) $user_id, $email, $newsletter_consent, $registration_source, $registration_method, $registration_page );

	$user = get_user_by( 'id', (int) $user_id );
	if ( ! $user ) {
		return new WP_Error(
			'invalid_user',
			'User not found after registration.',
			array( 'status' => 500 )
		);
	}

	if ( ! is_user_member_of_blog( (int) $user_id, $community_blog_id ) ) {
		return new WP_Error(
			'extrachill_not_a_member',
			'User is not a member of the community site.',
			array( 'status' => 403 )
		);
	}

	$tokens = extrachill_users_mint_token_pair( (int) $user_id, $device_id, $device_name );
	if ( is_wp_error( $tokens ) ) {
		return extrachill_users_new_account_mint_error(
			$tokens,
			__( 'Your account was created, but we could not sign you in. Please log in with your email and password.', 'extrachill-users' )
		);
	}

	if ( $set_cookie ) {
		wp_set_current_user( (int) $user_id, $user->user_login );
		wp_set_auth_cookie( (int) $user_id, $remember );
		do_action( 'wp_login', $user->user_login, $user );
	}

	$account_created_token = $set_cookie ? ec_users_create_account_created_token( (int) $user_id ) : '';
	$redirect_url          = ec_users_post_registration_redirect_url( $from_join, false, $success_redirect_url, $account_created_token );

	$response = array(
		'access_token'         => $tokens['access']['token'],
		'access_expires_at'    => gmdate( 'c', (int) $tokens['access']['expires_at'] ),
		'refresh_token'        => $tokens['refresh']['token'],
		'refresh_expires_at'   => gmdate( 'c', (int) $tokens['refresh']['expires_at'] ),
		'onboarding_completed' => false,
		'redirect_url'         => $redirect_url,
		'user'                 => extrachill_users_token_user_payload( $user ),
	);

	return $response;
}
