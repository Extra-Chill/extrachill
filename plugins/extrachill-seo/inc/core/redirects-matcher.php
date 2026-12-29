<?php
/**
 * Redirect Rules Matcher
 *
 * On 404, checks the redirect rules table for a matching source URL
 * and performs the redirect. Fires AFTER pattern-based redirects (like .html)
 * so patterns handle the bulk, and the rules table handles one-offs.
 *
 * @package ExtraChill\SEO
 * @since 0.9.0
 */

namespace ExtraChill\SEO\Core;

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Match incoming 404 requests against the redirect rules table.
 *
 * Priority 6 — after pattern redirects (priority 5), before 404 tracking.
 */
add_action(
	'template_redirect',
	function () {
		if ( ! is_404() ) {
			return;
		}

		$raw_uri = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '';

		// Strip query string for matching.
		$request_path = substr( $raw_uri, 0, strcspn( $raw_uri, '?#' ) );

		// Normalize: ensure leading slash, strip trailing slash.
		$request_path = '/' . ltrim( $request_path, '/' );
		$request_path = untrailingslashit( $request_path );

		if ( empty( $request_path ) || '/' === $request_path ) {
			return;
		}

		// Look up in redirect rules table.
		$rule = extrachill_seo_get_redirect_by_url( $request_path );

		if ( ! $rule ) {
			// Also try with trailing slash variant.
			$rule = extrachill_seo_get_redirect_by_url( $request_path . '/' );
		}

		if ( ! $rule ) {
			return;
		}

		$to_url = $rule->to_url;
		if ( strpos( $to_url, 'http' ) !== 0 ) {
			$to_url = home_url( $to_url );
		}

		// A legacy inbound rule may start on the surviving term's path. It
		// can still redirect from another site, but must never loop here.
		if ( extrachill_seo_redirect_origin( home_url() ) === extrachill_seo_redirect_origin( $to_url ) && extrachill_seo_normalize_redirect_url( $to_url ) === $request_path ) {
			return;
		}

		// Record the hit.
		extrachill_seo_record_redirect_hit( $rule->id );

		// Capture a first-party conversion-fire event (bot-filtered, ec_vid-stitched)
		// so what the user does on the destination is measurable, not a black box.
		extrachill_seo_record_redirect_fire( $rule );

		$status_code = in_array( (int) $rule->status_code, array( 301, 302, 307, 308 ), true )
			? (int) $rule->status_code
			: 301;

		ec_send_404_redirect_cache_headers( $status_code );
		wp_safe_redirect( $to_url, $status_code );
		exit;
	},
	6
);
