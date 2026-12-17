<?php
/**
 * Shared signup quality heuristic for attribution and cohort reports.
 *
 * @package ExtraChill\Analytics
 */

defined( 'ABSPATH' ) || exit;

/**
 * Flag a spam-shaped login only when neither side of signup shows activity.
 *
 * This is a reporting bucket, not a moderation decision. Missing account
 * information alone is not evidence. Keep the name patterns conservative:
 * match explicit disposable/test tokens or brand-like support/marketing terms.
 *
 * @param string $login Account login (not returned in reports).
 * @param bool   $has_pre_signup_history Whether browsing was observed before signup.
 * @param bool   $has_post_signup_activity Whether activity was observed after signup.
 * @return bool Whether this signup belongs in the suspect bucket.
 */
function extrachill_analytics_is_suspect_signup( $login, $has_pre_signup_history, $has_post_signup_activity ) {
	if ( $has_pre_signup_history || $has_post_signup_activity ) {
		return false;
	}

	return 1 === preg_match( '/(?:^|[._-])(?:temp(?:mail)?|disposable|throwaway|mailinator|test(?:user|account)?|support|official|marketing|promo|seo)(?:[._-]|\d|$)/i', $login );
}
