<?php
/**
 * Virtual llms.txt for Extra Chill's main, Link Pages, and Events sites.
 *
 * @package ExtraChill\SEO
 */

namespace ExtraChill\SEO\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Serve before WordPress handles 404s, canonical redirects, or the Link Pages catch-all.
add_action(
	'parse_request',
	static function () {
		if ( ec_seo_maybe_serve_llms_txt() ) {
			exit;
		}
	},
	0
);

/**
 * Intercept only GET and HEAD requests for the exact root path.
 *
 * @return bool Whether the response was sent.
 */
function ec_seo_maybe_serve_llms_txt(): bool {
	// phpcs:disable WordPress.Security.ValidatedSanitizedInput -- Only compared against exact request tokens, never output.
	$method = wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' );
	$path   = explode( '?', wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ), 2 )[0];
	// phpcs:enable WordPress.Security.ValidatedSanitizedInput
	if ( '/llms.txt' !== $path || ! in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
		return false;
	}

	$site_key = function_exists( 'ec_get_blog_slug_by_id' ) ? ec_get_blog_slug_by_id( get_current_blog_id() ) : null;
	if ( ! in_array( $site_key, array( 'main', 'link_pages', 'events' ), true ) ) {
		return false;
	}

	status_header( 200 );
	header( 'Content-Type: text/plain; charset=utf-8' );
	if ( 'GET' === $method ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Raw Markdown served as plain text, not HTML.
		echo ec_seo_build_llms_txt( $site_key );
	}
	return true;
}

/**
 * Build the Markdown discovery document for a supported site.
 *
 * @param string $site_key Logical network site key.
 * @return string Markdown document.
 */
function ec_seo_build_llms_txt( string $site_key ): string {
	$summaries = array(
		'main'       => 'Extra Chill is an independent music platform for discovering artists, live music, and music communities.',
		'link_pages' => 'Extra Chill Link Pages lets artists share their music, social profiles, and other links from one public page.',
		'events'     => 'The Extra Chill Events Calendar helps fans find upcoming concerts, festivals, and other live music by artist, venue, and location.',
	);
	$name      = wp_strip_all_tags( get_bloginfo( 'name' ), true );
	$content   = "# {$name}\n\n> {$summaries[ $site_key ]}\n";

	$main_url = ec_get_site_url( 'main' );
	$auth_url = ec_get_site_url( 'auth' );
	if ( $main_url && $auth_url ) {
		$main_url = untrailingslashit( $main_url );
		$auth_url = untrailingslashit( $auth_url );
		$content .= "\n## Agents\n\n";
		$content .= "- [Extra Chill MCP server]({$main_url}/mcp/): Access artist profiles, link pages, events, community, shop, and newsletter.\n";
		$content .= "- [Canonical MCP endpoint]({$auth_url}/wp-json/extrachill-mcp/v1/mcp): OAuth with dynamic client registration and device flow.\n";
		$content .= "- [MCP server card]({$main_url}/.well-known/mcp.json): Machine-readable server details.\n";
	}

	if ( 'events' === $site_key ) {
		$events_url = untrailingslashit( (string) ec_get_site_url( 'events' ) );
		$content   .= "\n## Event listings\n\n";
		$content   .= "- [Browse the Events Calendar]({$events_url}/): Approved listings appear on the public calendar and on relevant artist, venue, and location pages.\n";
		$content   .= "- [Submit an event]({$events_url}/submit/): Listing a show is free. Sign in to import dates from a venue calendar or artist tour page URL, or use the single-show form to submit one event. Submissions are reviewed before publication.\n";
	}

	/**
	 * Filters the Markdown served at /llms.txt.
	 *
	 * @param string $content  Complete Markdown document.
	 * @param string $site_key Logical network site key (main, link_pages, or events).
	 */
	return apply_filters( 'extrachill_seo_llms_txt', $content, $site_key );
}
