<?php
/**
 * Shared, conservative signup spam-shape heuristic for attribution and cohort
 * reports. This is a reporting bucket, not a moderation verdict.
 *
 * @package ExtraChill\Analytics
 */

defined( 'ABSPATH' ) || exit;

/**
 * Whether a login looks spam-shaped: explicit disposable/test tokens,
 * brand-like support/marketing terms, or numbered SEO/casino handles.
 *
 * @param string $login Account login (never returned in reports).
 * @return bool
 */
function extrachill_analytics_signup_login_is_spam_shaped( $login ): bool {
	$login = (string) $login;

	return 1 === preg_match( '/(?:^|[._-])(?:temp(?:mail)?|disposable|throwaway|mailinator|test(?:user|account)?|support|official|marketing|promo|seo)(?:[._-]|\d|$)/i', $login )
		|| 1 === preg_match( '/(?:seo|casino|betting|backlinks)[_-]?\d{2,}$/i', $login );
}

/**
 * Check account identifiers (login and email domain) for spam shape.
 *
 * @param WP_User $user Account to inspect; identifiers never leave the report.
 * @return bool
 */
function extrachill_analytics_signup_has_spam_shape( WP_User $user ): bool {
	$domain = strtolower( (string) substr( (string) strrchr( $user->user_email, '@' ), 1 ) );
	$shape  = in_array( $domain, array( 'mailinator.com', 'guerrillamail.com', 'tempmail.com', 'yopmail.com', '10minutemail.com' ), true )
		|| extrachill_analytics_signup_login_is_spam_shaped( $user->user_login );

	return (bool) apply_filters( 'extrachill_analytics_signup_has_spam_shape', $shape, $user );
}

/**
 * Classify a signup: spam-shaped identifiers and no activity on either side.
 *
 * @param bool $has_spam_shape Whether the account identifiers look spam-shaped.
 * @param bool $has_history Whether human pre-signup activity was observed.
 * @param bool $has_return Whether human post-signup activity was observed.
 * @return bool
 */
function extrachill_analytics_signup_is_suspect( bool $has_spam_shape, bool $has_history, bool $has_return ): bool {
	return $has_spam_shape && ! $has_history && ! $has_return;
}

/**
 * Login-only form used by signup attribution.
 *
 * @param string $login Account login (not returned in reports).
 * @param bool   $has_pre_signup_history Whether browsing was observed before signup.
 * @param bool   $has_post_signup_activity Whether activity was observed after signup.
 * @return bool Whether this signup belongs in the suspect bucket.
 */
function extrachill_analytics_is_suspect_signup( $login, $has_pre_signup_history, $has_post_signup_activity ) {
	return extrachill_analytics_signup_is_suspect( extrachill_analytics_signup_login_is_spam_shaped( (string) $login ), (bool) $has_pre_signup_history, (bool) $has_post_signup_activity );
}
