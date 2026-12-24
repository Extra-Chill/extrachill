<?php
/**
 * Google OAuth Service
 *
 * Handles Google ID token verification and user creation/linking.
 * Uses auto-linking: if email matches existing account, Google is linked automatically.
 *
 * @package ExtraChill\Users\OAuth
 */

defined( 'ABSPATH' ) || exit;

define( 'EC_GOOGLE_JWKS_URL', 'https://www.googleapis.com/oauth2/v3/certs' );
define( 'EC_GOOGLE_ISSUER', 'https://accounts.google.com,accounts.google.com' );

/**
 * Verify Google ID token and extract user info.
 *
 * @param string $id_token Google ID token from frontend.
 * @return array|WP_Error {email, name, google_id, picture} or error.
 */
function ec_verify_google_token( $id_token ) {
	if ( empty( $id_token ) ) {
		return new WP_Error( 'missing_token', 'ID token is required.', array( 'status' => 400 ) );
	}

	$client_id = get_site_option( 'extrachill_google_client_id', '' );
	if ( empty( $client_id ) ) {
		return new WP_Error(
			'google_not_configured',
			'Google Sign-In is not configured.',
			array( 'status' => 500 )
		);
	}

	$payload = ec_verify_rs256_jwt( $id_token, EC_GOOGLE_JWKS_URL, $client_id, EC_GOOGLE_ISSUER );
	if ( is_wp_error( $payload ) ) {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Expected operational logging for OAuth verification failures.
		error_log( 'Google token verification failed: ' . $payload->get_error_message() );
		return new WP_Error(
			'invalid_google_token',
			'Google sign-in failed. Please try again.',
			array( 'status' => 401 )
		);
	}

	if ( empty( $payload['sub'] ) ) {
		return new WP_Error( 'missing_sub', 'Token missing subject identifier.', array( 'status' => 401 ) );
	}

	if ( empty( $payload['email'] ) ) {
		return new WP_Error( 'missing_email', 'Token missing email address.', array( 'status' => 401 ) );
	}

	if ( empty( $payload['email_verified'] ) || true !== $payload['email_verified'] ) {
		return new WP_Error( 'email_not_verified', 'Google email is not verified.', array( 'status' => 401 ) );
	}

	return array(
		'google_id' => $payload['sub'],
		'email'     => $payload['email'],
		'name'      => isset( $payload['name'] ) ? $payload['name'] : '',
		'picture'   => isset( $payload['picture'] ) ? $payload['picture'] : '',
	);
}

/**
 * Find or create user from Google OAuth.
 *
 * Linking strategy:
 * 1. If a user is already linked by Google sub (google_user_id meta), return them.
 * 2. If a user exists with the same email AND Google asserted email_verified=true
 *    (already enforced upstream by ec_verify_google_token), auto-link the Google
 *    account to that user. This is the standard pattern used by NextAuth, Clerk,
 *    Auth0 et al., and is safe because Google has cryptographically attested
 *    that the bearer controls the verified email address.
 * 3. Otherwise create a new account and link it.
 *
 * @param array $google_user {email, name, google_id, picture}
 * @param bool  $from_join   Whether user came from /join flow.
 * @param array $registration_data Optional registration metadata for new users.
 * @return array|WP_Error {user_id: int, is_new: bool, user: WP_User, linked_existing?: bool}
 */
function ec_oauth_google_user( $google_user, $from_join = false, $registration_data = array() ) {
	$google_id = isset( $google_user['google_id'] ) ? sanitize_text_field( $google_user['google_id'] ) : '';
	$email     = isset( $google_user['email'] ) ? sanitize_email( $google_user['email'] ) : '';
	$name      = isset( $google_user['name'] ) ? sanitize_text_field( $google_user['name'] ) : '';

	if ( empty( $google_id ) || empty( $email ) ) {
		return new WP_Error( 'missing_google_data', 'Missing Google user data.', array( 'status' => 400 ) );
	}

	// Check if user already linked with this Google ID.
	$existing_by_google = ec_get_user_by_google_id( $google_id );
	if ( $existing_by_google ) {
		ec_users_record_verified_oauth_email( (int) $existing_by_google->ID, $email );
		return array(
			'user_id' => $existing_by_google->ID,
			'is_new'  => false,
			'user'    => $existing_by_google,
		);
	}

	/**
	 * Allow disabling auto-linking on verified email match.
	 *
	 * Defaults to true. Sites that require explicit user consent before linking
	 * can return false here and implement their own linking UI.
	 *
	 * @param bool   $enabled   Whether to auto-link Google to existing email accounts.
	 * @param string $email     Verified email address from Google.
	 * @param string $google_id Google sub claim.
	 */
	$auto_link_enabled = (bool) apply_filters( 'ec_google_auto_link_verified_email', true, $email, $google_id );

	// Check if user exists with this email. Email is already verified upstream
	// (ec_verify_google_token rejects tokens without email_verified=true), so
	// auto-linking by email is safe.
	$existing_by_email = get_user_by( 'email', $email );
	if ( $existing_by_email ) {
		if ( ! $auto_link_enabled ) {
			return new WP_Error(
				'account_exists_unlinked',
				'An account with this email already exists. Please log in with your password to link your Google account.',
				array( 'status' => 409 )
			);
		}

		ec_link_google_account( (int) $existing_by_email->ID, $google_id );
		ec_users_record_verified_oauth_email( (int) $existing_by_email->ID, $email );

		do_action( 'ec_google_account_linked', (int) $existing_by_email->ID, $google_id, $email );

		return array(
			'user_id'         => (int) $existing_by_email->ID,
			'is_new'          => false,
			'user'            => $existing_by_email,
			'linked_existing' => true,
		);
	}

	// Create new user.
	$username = function_exists( 'ec_generate_username_from_name' ) && ! empty( $name )
		? ec_generate_username_from_name( $name )
		: ( function_exists( 'ec_generate_username_from_email' )
			? ec_generate_username_from_email( $email )
			: 'user' . wp_rand( 10000, 99999 ) );

	$registration_data = array_merge(
		array(
			'username'  => $username,
			'password'  => wp_generate_password( 24, true, true ),
			'email'     => $email,
			'from_join' => $from_join,
		),
		array_filter( $registration_data )
	);

	$user_id = apply_filters( 'extrachill_create_community_user', false, $registration_data );
	if ( is_wp_error( $user_id ) ) {
		return new WP_Error(
			'user_creation_failed',
			'Failed to create user account.',
			array(
				'status' => 500,
				'reason' => $user_id->get_error_message(),
			)
		);
	}

	if ( empty( $user_id ) ) {
		return new WP_Error(
			'user_creation_failed',
			'Failed to create user account.',
			array( 'status' => 500 )
		);
	}

	// Link Google account.
	ec_link_google_account( (int) $user_id, $google_id );

	// Update display name from Google.
	if ( ! empty( $name ) ) {
		wp_update_user(
			array(
				'ID'           => (int) $user_id,
				'display_name' => $name,
			)
		);
	}

	$user = get_user_by( 'id', (int) $user_id );
	if ( ! $user ) {
		return new WP_Error( 'user_not_found', 'User not found after creation.', array( 'status' => 500 ) );
	}

	ec_users_record_verified_oauth_email( (int) $user_id, $email );
	return array(
		'user_id' => (int) $user_id,
		'is_new'  => true,
		'user'    => $user,
	);
}

/**
 * Store the attested address, never a flag that can follow an email change.
 *
 * @param int    $user_id Account resolved from the provider identity.
 * @param string $email   Address from the verified provider claims.
 */
function ec_users_record_verified_oauth_email( int $user_id, string $email ): void {
	$email = strtolower( $email );
	if ( is_email( $email ) ) {
		update_user_meta( $user_id, '_ec_verified_oauth_email', $email );
	}
}

/**
 * Check whether Google or Apple attested this exact address for the account.
 *
 * @param int    $user_id Account ID.
 * @param string $email   Address to check.
 */
function ec_users_has_verified_oauth_email( int $user_id, string $email ): bool {
	return '' !== $email && strtolower( $email ) === get_user_meta( $user_id, '_ec_verified_oauth_email', true );
}

/**
 * Link Google account to existing user.
 *
 * @param int    $user_id   WordPress user ID.
 * @param string $google_id Google sub claim.
 * @return bool Success.
 */
function ec_link_google_account( $user_id, $google_id ) {
	$user_id   = absint( $user_id );
	$google_id = sanitize_text_field( $google_id );

	if ( ! $user_id || empty( $google_id ) ) {
		return false;
	}

	update_user_meta( $user_id, 'google_user_id', $google_id );
	update_user_meta( $user_id, 'oauth_linked_at', time() );

	return true;
}

/**
 * Find user by Google ID.
 *
 * @param string $google_id Google sub claim.
 * @return WP_User|false User object or false.
 */
function ec_get_user_by_google_id( $google_id ) {
	$google_id = sanitize_text_field( $google_id );
	if ( empty( $google_id ) ) {
		return false;
	}

	$users = get_users(
		array(
			'blog_id'    => 0, // Accounts are network-wide; the default only finds members of the current site.
			'meta_key'   => 'google_user_id',
			'meta_value' => $google_id,
			'number'     => 1,
		)
	);

	return ! empty( $users ) ? $users[0] : false;
}

/**
 * Google OAuth login service.
 * Authenticates via Google, optionally sets cookies, and returns tokens.
 *
 * @param string $id_token  Google ID token.
 * @param string $device_id Device ID (UUIDv4).
 * @param array  $options   { 'device_name' => string, 'remember' => bool, 'set_cookie' => bool, 'from_join' => bool, 'success_redirect_url' => string }.
 * @return array|WP_Error Token response or error.
 */
function ec_google_login_with_tokens( $id_token, $device_id, $options = array() ) {
	$from_join           = ! empty( $options['from_join'] );
	$registration_source = isset( $options['registration_source'] ) ? sanitize_text_field( (string) $options['registration_source'] ) : '';

	if ( empty( $registration_source ) ) {
		$registration_source = 'web';
	}

	if ( empty( $options['registration_method'] ) ) {
		$options['registration_method'] = 'google';
	}

	$options['registration_method'] = sanitize_text_field( (string) $options['registration_method'] );

	// Validate device_id.
	if ( empty( $device_id ) || ! extrachill_users_is_uuid_v4( $device_id ) ) {
		return new WP_Error(
			'invalid_device_id',
			'device_id must be a UUID v4.',
			array( 'status' => 400 )
		);
	}

	// Verify Google token.
	$google_user = ec_verify_google_token( $id_token );
	if ( is_wp_error( $google_user ) ) {
		return $google_user;
	}

	// Find or create user.
	$registration_data = array(
		'registration_page'   => isset( $options['registration_page'] ) ? esc_url_raw( (string) $options['registration_page'] ) : '',
		'registration_source' => $registration_source,
		'registration_method' => sanitize_text_field( (string) $options['registration_method'] ),
	);

	$result = ec_oauth_google_user( $google_user, $from_join, $registration_data );
	if ( is_wp_error( $result ) ) {
		return $result;
	}

	return ec_oauth_complete_token_login( $result, $device_id, $options, $registration_data );
}

/**
 * Complete a verified OAuth login for any provider.
 *
 * Call only after device validation and identity resolution. Browser-only options
 * are supported for web sign-in; native clients must omit them.
 *
 * @param array  $result            Resolved user, user_id and is_new.
 * @param string $device_id         Validated UUIDv4.
 * @param array  $options           Token and browser login options.
 * @param array  $registration_data Sanitized registration metadata.
 * @return array|WP_Error Token response, a challenge returned untouched from
 *                        wp-native-auth's policy loop (for example 2FA), or error.
 */
function ec_oauth_complete_token_login( $result, $device_id, $options, $registration_data ) {
	$device_name          = isset( $options['device_name'] ) ? (string) $options['device_name'] : '';
	$remember             = ! empty( $options['remember'] );
	$set_cookie           = ! empty( $options['set_cookie'] );
	$from_join            = ! empty( $options['from_join'] );
	$success_redirect_url = isset( $options['success_redirect_url'] ) ? (string) $options['success_redirect_url'] : '';
	$newsletter_consent   = ! empty( $options['newsletter_consent'] );
	$registration_source  = $registration_data['registration_source'];

	$user_id = $result['user_id'];
	$is_new  = $result['is_new'];
	$user    = $result['user'];

	// Verify community membership.
	$community_blog_id = ec_get_blog_id( 'community' );
	if ( empty( $community_blog_id ) ) {
		return new WP_Error(
			'extrachill_dependency_missing',
			'Community blog ID is not available.',
			array( 'status' => 500 )
		);
	}

	if ( ! is_user_member_of_blog( $user_id, $community_blog_id ) ) {
		return new WP_Error(
			'extrachill_not_a_member',
			'User is not a member of the community site.',
			array( 'status' => 403 )
		);
	}

	if ( $is_new ) {
		extrachill_users_record_registration_newsletter_consent(
			(int) $user_id,
			(string) $user->user_email,
			$newsletter_consent,
			$registration_source,
			(string) $options['registration_method'],
			(string) $registration_data['registration_page']
		);
	}

	// Social sign-in must not skip 2FA: run wp-native-auth's challenge
	// policies before any cookie or token exists. The flow data rides with
	// the continuation so the continued response matches this one.
	$challenge = extrachill_users_maybe_challenge_login(
		$user,
		$device_id,
		array(
			'device_name' => $device_name,
			'remember'    => $remember,
			'set_cookie'  => $set_cookie,
		),
		array(
			'flow'                 => 'oauth',
			'provider'             => isset( $options['registration_method'] ) ? (string) $options['registration_method'] : '',
			'is_new'               => (bool) $is_new,
			'set_cookie'           => $set_cookie,
			'from_join'            => $from_join,
			'success_redirect_url' => (string) $success_redirect_url,
		)
	);
	if ( null !== $challenge ) {
		return $challenge;
	}

	// Mint before any sign-in side effect, so a failed mint leaves no session.
	$tokens = extrachill_users_mint_token_pair( (int) $user_id, $device_id, $device_name );
	if ( is_wp_error( $tokens ) ) {
		return $is_new
			? extrachill_users_new_account_mint_error(
				$tokens,
				__( 'Your account was created, but we could not sign you in. Please try signing in again.', 'extrachill-users' )
			)
			: $tokens;
	}

	// Set cookies if requested.
	if ( $set_cookie ) {
		wp_set_current_user( $user_id, $user->user_login );
		wp_set_auth_cookie( $user_id, $remember );
		do_action( 'wp_login', $user->user_login, $user );
	}

	return ec_oauth_token_login_response(
		$user,
		array(
			'access_token'       => $tokens['access']['token'],
			'access_expires_at'  => gmdate( 'c', (int) $tokens['access']['expires_at'] ),
			'refresh_token'      => $tokens['refresh']['token'],
			'refresh_expires_at' => gmdate( 'c', (int) $tokens['refresh']['expires_at'] ),
		),
		array(
			'is_new'               => (bool) $is_new,
			'set_cookie'           => $set_cookie,
			'from_join'            => $from_join,
			'success_redirect_url' => (string) $success_redirect_url,
		)
	);
}

/**
 * Shape a completed OAuth login for Extra Chill clients.
 *
 * Shared by the direct login and by a login continued after a challenge.
 *
 * @param WP_User              $user   Logged-in user.
 * @param array<string,string> $tokens access_token, access_expires_at, refresh_token, refresh_expires_at.
 * @param array<string,mixed>  $flow   is_new, set_cookie, from_join, success_redirect_url.
 * @return array<string,mixed>
 */
function ec_oauth_token_login_response( $user, array $tokens, array $flow ): array {
	$user_id              = (int) $user->ID;
	$is_new               = ! empty( $flow['is_new'] );
	$set_cookie           = ! empty( $flow['set_cookie'] );
	$from_join            = ! empty( $flow['from_join'] );
	$success_redirect_url = isset( $flow['success_redirect_url'] ) ? (string) $flow['success_redirect_url'] : '';

	// Preserve profile-completion state for progressive onboarding without
	// making it an entry gate for ordinary OAuth registrations.
	$onboarding_completed = function_exists( 'ec_is_onboarding_complete' )
		? ec_is_onboarding_complete( $user_id )
		: true;

	// Open-redirect guard: only honor the client-supplied success_redirect_url
	// if it points at an allowlisted *.extrachill.com host. Anything else is
	// silently dropped in favor of the default post-auth destination. Without
	// this check, an attacker could craft a sign-in link with
	// success_redirect_url=https://phishing.example.com/fake-login/ and the
	// browser would 302 there immediately after a successful Google auth.
	$safe_success_redirect_url = '';
	if ( '' !== $success_redirect_url
		&& function_exists( 'ec_users_is_valid_return_to_url' )
		&& ec_users_is_valid_return_to_url( $success_redirect_url ) ) {
		$safe_success_redirect_url = $success_redirect_url;
	}

	if ( $from_join && ! $onboarding_completed ) {
		// The artist/professional join flow still completes onboarding before
		// returning to its original destination.
		update_user_meta( $user_id, 'onboarding_from_join', '1' );
		if ( '' !== $safe_success_redirect_url ) {
			update_user_meta( $user_id, 'onboarding_redirect_url', $safe_success_redirect_url );
		}
	}

	$account_created_token = $is_new && $set_cookie ? ec_users_create_account_created_token( $user_id ) : '';
	$redirect_url          = ec_users_post_registration_redirect_url( $from_join, $onboarding_completed, $safe_success_redirect_url, $account_created_token );

	return array(
		'success'              => true,
		'access_token'         => $tokens['access_token'],
		'access_expires_at'    => $tokens['access_expires_at'],
		'refresh_token'        => $tokens['refresh_token'],
		'refresh_expires_at'   => $tokens['refresh_expires_at'],
		'onboarding_completed' => $onboarding_completed,
		'redirect_url'         => $redirect_url,
		'user'                 => array(
			'id'           => $user_id,
			'username'     => $user->user_login,
			'email'        => $user->user_email,
			'display_name' => $user->display_name,
			'avatar_url'   => get_avatar_url( $user_id, array( 'size' => 96 ) ),
			'profile_url'  => function_exists( 'extrachill_get_user_profile_url' )
				? extrachill_get_user_profile_url( $user_id, $user->user_email )
				: '',
		),
	);
}
