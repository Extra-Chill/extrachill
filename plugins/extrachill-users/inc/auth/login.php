<?php
/**
 * Login Handler
 *
 * Handles login error redirects via EC_Redirect_Handler and blocks direct wp-login.php access.
 * Includes rate limiting to prevent brute force attacks.
 *
 * @package ExtraChill\Users
 */

defined( 'ABSPATH' ) || exit;

const EXTRACHILL_USERS_LOGIN_RATE_LIMIT  = 5;
const EXTRACHILL_USERS_LOGIN_RATE_WINDOW = 15 * MINUTE_IN_SECONDS;

/**
 * Get the limiter key for login attempts.
 *
 * @param string $username Username being attempted.
 * @return string Limiter key.
 */
function ec_get_login_attempt_key( $username ) {
	$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
	if ( '' === $ip ) {
		return '';
	}

	$identifier = trim( (string) $username );
	$user       = is_email( $identifier ) ? get_user_by( 'email', $identifier ) : get_user_by( 'login', $identifier );
	$identity   = $user instanceof WP_User ? 'user:' . $user->ID : 'identifier:' . strtolower( $identifier );
	return 'ec_login_attempts_' . md5( $ip . '|' . $identity );
}

/**
 * Return a stable error when atomic login accounting is unavailable.
 *
 * @return WP_Error Storage error.
 */
function ec_login_limiter_unavailable_error() {
	return new WP_Error(
		'ec_login_limiter_unavailable',
		__( 'Login is temporarily unavailable. Please try again.', 'extrachill-users' )
	);
}

/**
 * Check if login is blocked due to too many failed attempts.
 *
 * @param string $username Username being attempted.
 * @return bool True if blocked.
 */
function ec_is_login_blocked( $username ) {
	if ( empty( $username ) ) {
		return false;
	}

	$key      = ec_get_login_attempt_key( $username );
	$attempts = '' === $key ? ec_login_limiter_unavailable_error() : extrachill_rate_limit_count( $key, EXTRACHILL_USERS_LOGIN_RATE_WINDOW );
	return is_wp_error( $attempts ) || $attempts >= EXTRACHILL_USERS_LOGIN_RATE_LIMIT;
}

/**
 * Record a failed login attempt.
 *
 * @param string $username Username that failed.
 * @return true|int|WP_Error Admission, retry-after seconds, or a storage error.
 */
function ec_record_failed_login( $username ) {
	if ( empty( $username ) ) {
		return ec_login_limiter_unavailable_error();
	}

	$key    = ec_get_login_attempt_key( $username );
	$result = '' === $key ? ec_login_limiter_unavailable_error() : extrachill_rate_limit_admit( $key, EXTRACHILL_USERS_LOGIN_RATE_LIMIT, EXTRACHILL_USERS_LOGIN_RATE_WINDOW );
	return is_wp_error( $result ) ? ec_login_limiter_unavailable_error() : $result;
}

/**
 * Clear login attempts after successful login.
 *
 * @param string $username Username that succeeded.
 * @return int|WP_Error Zero on success, or an error on storage failure.
 */
function ec_clear_login_attempts( $username ) {
	if ( empty( $username ) ) {
		return ec_login_limiter_unavailable_error();
	}

	$key    = ec_get_login_attempt_key( $username );
	$result = '' === $key ? ec_login_limiter_unavailable_error() : extrachill_rate_limit_reset( $key, EXTRACHILL_USERS_LOGIN_RATE_WINDOW );
	return is_wp_error( $result ) ? ec_login_limiter_unavailable_error() : 0;
}

/**
 * Block authentication if too many failed attempts.
 *
 * @param WP_User|WP_Error|null $user     User object, error, or null.
 * @param string                $username Username being attempted.
 * @return WP_User|WP_Error|null User or error.
 */
function ec_rate_limit_login( $user, $username ) {
	if ( empty( $username ) ) {
		return $user;
	}

	if ( is_wp_error( $user ) ) {
		$attempts = ec_record_failed_login( $username );
		if ( is_wp_error( $attempts ) ) {
			return $attempts;
		}
		$blocked = true !== $attempts;
	} else {
		$key      = ec_get_login_attempt_key( $username );
		$attempts = '' === $key ? ec_login_limiter_unavailable_error() : extrachill_rate_limit_count( $key, EXTRACHILL_USERS_LOGIN_RATE_WINDOW );
		if ( is_wp_error( $attempts ) ) {
			return ec_login_limiter_unavailable_error();
		}
		$blocked = $attempts >= EXTRACHILL_USERS_LOGIN_RATE_LIMIT;
	}

	if ( $blocked ) {
		return new WP_Error(
			'ec_login_blocked',
			__( 'Too many failed login attempts. Please try again in 15 minutes.', 'extrachill-users' )
		);
	}

	return $user;
}
add_filter( 'authenticate', 'ec_rate_limit_login', 20, 2 );

/**
 * Clear login attempts on successful login.
 *
 * @param string  $user_login Username.
 * @param WP_User $user       User object.
 */
function ec_clear_attempts_on_login( $user_login, $user ) {
	unset( $user );
	if ( empty( $user_login ) ) {
		return;
	}
	ec_clear_login_attempts( $user_login );
}
add_action( 'wp_login', 'ec_clear_attempts_on_login', 10, 2 );

/**
 * Clear login attempts after successful Two-Factor Authentication.
 *
 * The REST login flow redirects 2FA users before wp_authenticate() runs,
 * so the wp_login action never fires. This hooks into the Two Factor plugin's
 * own authenticated action to clear the attempts counter.
 *
 * @param WP_User $user User that completed 2FA.
 */
function ec_clear_attempts_on_two_factor( WP_User $user ) {
	ec_clear_login_attempts( $user->user_login );
}
add_action( 'two_factor_user_authenticated', 'ec_clear_attempts_on_two_factor' );

/**
 * Handle failed login attempts by setting error transient and redirecting.
 *
 * @param string $username Username attempted
 */
function extrachill_handle_login_failed( $username ) {
	unset( $username );
	if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
		return;
	}

	$referrer = isset( $_SERVER['HTTP_REFERER'] ) ? esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : '';

	if ( empty( $referrer ) || false !== strpos( $referrer, 'wp-login' ) || false !== strpos( $referrer, 'wp-admin' ) ) {
		return;
	}

	// phpcs:disable WordPress.Security.NonceVerification.Missing -- Login failure callback runs after core auth handling; values are used only for redirect context.
	$source_url = isset( $_POST['source_url'] ) ? esc_url_raw( wp_unslash( $_POST['source_url'] ) ) : '';
	$fragment   = isset( $_POST['source_fragment'] ) ? sanitize_text_field( wp_unslash( $_POST['source_fragment'] ) ) : 'tab-login';
	// phpcs:enable WordPress.Security.NonceVerification.Missing

	if ( empty( $source_url ) ) {
		$source_url = home_url( user_trailingslashit( '/login' ) );
	}

	$redirect = new EC_Redirect_Handler( $source_url, $fragment, 'ec_login' );
	$redirect->error( __( 'Invalid username or password. Please try again.', 'extrachill-users' ) );
}
add_action( 'wp_login_failed', 'extrachill_handle_login_failed' );

/**
 * Intercept authentication errors and redirect with transient message.
 *
 * @param WP_User|WP_Error $user     User object or error
 * @param string           $username Username
 * @param string           $password Password
 * @return WP_User|WP_Error
 */
// phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable,Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress authenticate filter signature.
function extrachill_intercept_auth_error( $user, $username, $password ) {
	if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
		return $user;
	}

	if ( empty( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
		return $user;
	}

	// phpcs:disable WordPress.Security.NonceVerification.Missing -- Authenticate filter runs during core login handling; values are used only for redirect context.
	if ( ! isset( $_POST['log'] ) || ! isset( $_POST['pwd'] ) ) {
		return $user;
	}

	if ( ! is_wp_error( $user ) ) {
		return $user;
	}

	$source_url = isset( $_POST['source_url'] ) ? esc_url_raw( wp_unslash( $_POST['source_url'] ) ) : '';
	$fragment   = isset( $_POST['source_fragment'] ) ? sanitize_text_field( wp_unslash( $_POST['source_fragment'] ) ) : 'tab-login';
	// phpcs:enable WordPress.Security.NonceVerification.Missing

	if ( empty( $source_url ) ) {
		$source_url = home_url( user_trailingslashit( '/login' ) );
	}

	$redirect = new EC_Redirect_Handler( $source_url, $fragment, 'ec_login' );
	$redirect->error( __( 'Invalid username or password. Please try again.', 'extrachill-users' ) );
	// Unreachable: error() always exits via wp_safe_redirect()/exit.
}
add_filter( 'authenticate', 'extrachill_intercept_auth_error', 99, 3 );

/**
 * Redirect direct wp-login.php access to custom login page.
 *
 * Password reset links from WordPress core emails point at
 * wp-login.php?action=rp&key=...&login=... — without special handling
 * the generic redirect strips the query string and dumps users on
 * /login/ with no way to set a new password. We catch action=rp /
 * action=resetpass explicitly and redirect to the community
 * /reset-password/ page so the key + login survive the hop.
 * action=lostpassword / action=retrievepassword links (Two Factor's
 * compromised-password email) go to the same page to request a new link.
 */
function extrachill_redirect_wp_login_access() {
	if ( false === strpos( strtolower( $_SERVER['REQUEST_URI'] ), '/wp-login.php' ) ) {
		return;
	}

	if ( is_user_logged_in() ) {
		return;
	}

	if ( 'POST' === $_SERVER['REQUEST_METHOD'] ) {
		return;
	}

	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Reading reset key from query string for redirect routing; no state change here.
	$action = isset( $_GET['action'] ) ? sanitize_text_field( wp_unslash( $_GET['action'] ) ) : '';

	// Allow two-factor challenges and Agents API invite links through.
	if ( in_array( $action, array( 'validate_2fa', 'revalidate_2fa', 'agents_invite' ), true ) ) {
		return;
	}

	// "Create a new password" links (Two Factor's compromised-password email
	// and login notice build them from wp_login_url()) go to the reset page.
	if ( in_array( $action, array( 'lostpassword', 'retrievepassword' ), true ) ) {
		wp_safe_redirect( wp_lostpassword_url() );
		exit;
	}

	// Route password reset links to the community /reset-password/ handler.
	if ( in_array( $action, array( 'rp', 'resetpass' ), true ) ) {
		$key   = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
		$login = isset( $_GET['login'] ) ? sanitize_text_field( wp_unslash( $_GET['login'] ) ) : '';

		$reset_url = add_query_arg(
			array(
				'action' => 'reset',
				'key'    => rawurlencode( $key ),
				'login'  => rawurlencode( $login ),
			),
			ec_get_site_url( 'community' ) . '/reset-password'
		);

		wp_safe_redirect( $reset_url );
		exit;
	}
	// phpcs:enable WordPress.Security.NonceVerification.Recommended

	$login_url = home_url( user_trailingslashit( '/login' ) );
	if ( function_exists( 'ec_users_get_validated_login_redirect_from_request' )
		&& function_exists( 'ec_users_login_url_with_redirect' ) ) {
		$redirect_to = ec_users_get_validated_login_redirect_from_request();
		if ( null !== $redirect_to ) {
			$login_url = ec_users_login_url_with_redirect( $login_url, $redirect_to );
		}
	}

	wp_safe_redirect( $login_url );
	exit;
}
add_action( 'init', 'extrachill_redirect_wp_login_access' );
