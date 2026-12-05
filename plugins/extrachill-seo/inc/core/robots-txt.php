<?php
/**
 * Robots.txt Management
 *
 * Enhances WordPress core virtual robots.txt with Extra Chill rules.
 * WordPress core provides the base (User-agent, Disallow wp-admin, Sitemap per-subsite).
 * This filter adds query parameter and wp-json restrictions, plus asset allowances.
 * No crawlers are blocked by name unless configured through a filter.
 *
 * Replaces the static robots.txt file that served the same content to every subsite
 * with a dynamic per-subsite output via WordPress's `robots_txt` filter.
 *
 * @package ExtraChill\SEO
 */

namespace ExtraChill\SEO\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Filter the virtual robots.txt output.
 *
 * WordPress core generates:
 *   User-agent: *
 *   Disallow: /wp-admin/
 *   Allow: /wp-admin/admin-ajax.php
 *   Sitemap: {site_url}/wp-sitemap.xml
 *
 * We append additional rules after the core output.
 */
add_filter(
	'robots_txt',
	function ( $output, $is_public ) {
		// If the site is set to discourage indexing, WordPress core already
		// outputs Disallow: / — don't add anything else.
		if ( '0' === (string) $is_public ) {
			return $output;
		}

		$extra_rules = "\n";

		/**
		 * Filters the crawler user-agent names to block on public sites.
		 *
		 * @param string[] $blocked_crawlers Crawler names, empty by default.
		 */
		$blocked_crawlers = apply_filters( 'extrachill_seo_robots_blocked_crawlers', array() );

		/**
		 * Filters additional robots.txt disallow paths for the wildcard user-agent.
		 *
		 * @param string[] $extra_disallow_paths Path patterns without the "Disallow:" prefix, empty by default.
		 */
		$extra_disallow_paths = apply_filters( 'extrachill_seo_robots_extra_disallow_paths', array() );

		foreach ( $blocked_crawlers as $bot ) {
			$extra_rules .= "User-agent: {$bot}\n";
			$extra_rules .= "Disallow: /\n\n";
		}

		// Block junk query parameter pages from being crawled.
		$extra_rules .= "# Block junk query parameter URLs\n";
		$extra_rules .= "User-agent: *\n";
		$extra_rules .= "Disallow: /*?replytocom=\n";
		$extra_rules .= "Disallow: /*?s=\n";

		// Block WP REST API from indexing (content is served via HTML pages).
		$extra_rules .= "Disallow: /wp-json/\n";

		// Login endpoints are never crawl targets; every hit is a full PHP request.
		$extra_rules .= "Disallow: /wp-login.php\n";
		$extra_rules .= "Disallow: /login\n";
		$extra_rules .= "Disallow: /*?ec_events_intent_request=\n";

		// Shortlinks and per-post comment feeds duplicate every post URL.
		$extra_rules .= "Disallow: /*?p=\n";
		$extra_rules .= "Disallow: /events/*/feed\n";

		foreach ( $extra_disallow_paths as $path ) {
			$extra_rules .= "Disallow: {$path}\n";
		}

		// Allow specific wp-content directories for assets.
		$extra_rules .= "\n# Allow assets\n";
		$extra_rules .= "Allow: /wp-content/uploads/\n";
		$extra_rules .= "Allow: /wp-content/themes/\n";
		$extra_rules .= "Allow: /wp-content/plugins/\n";

		$output .= $extra_rules;

		return $output;
	},
	10,
	2
);
