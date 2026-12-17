<?php
/**
 * Shared, conservative signup spam-shape heuristic (not a moderation verdict).
 *
 * @package ExtraChill\Analytics
 */

defined( 'ABSPATH' ) || exit;

/**
 * Check account identifiers before looking for browsing history.
 *
 * @param WP_User $user Account to inspect; identifiers never leave the report.
 * @return bool
 */
function extrachill_analytics_signup_has_spam_shape( WP_User $user ): bool {
	$domain = strtolower( (string) substr( (string) strrchr( $user->user_email, '@' ), 1 ) );
	$shape  = in_array( $domain, array( 'mailinator.com', 'guerrillamail.com', 'tempmail.com', 'yopmail.com', '10minutemail.com' ), true )
		|| 1 === preg_match( '/(?:seo|casino|betting|backlinks)[_-]?\d{2,}$/i', $user->user_login );

	return (bool) apply_filters( 'extrachill_analytics_signup_has_spam_shape', $shape, $user );
}

/**
 * Classify a signup using the shared attribution/cohort heuristic.
 *
 * @param bool $has_spam_shape Whether the account identifiers look spam-shaped.
 * @param bool $has_history Whether human pre-signup activity was observed.
 * @param bool $has_return Whether human post-session activity was observed.
 * @return bool
 */
function extrachill_analytics_signup_is_suspect( bool $has_spam_shape, bool $has_history, bool $has_return ): bool {
	return $has_spam_shape && ! $has_history && ! $has_return;
}
