<?php
/**
 * Head link cleanup
 *
 * Drops the per-post shortlink (`?p=N`, as both a <link> tag and an HTTP Link
 * header) and the extra feed links (per-post comment feeds, term and author
 * feeds). Crawlers follow every advertised URL, so on a network with hundreds
 * of thousands of posts each of these multiplies uncached PHP requests while
 * adding nothing a reader uses. The main site and comments feeds stay.
 *
 * @package ExtraChill\SEO
 */

namespace ExtraChill\SEO\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

remove_action( 'wp_head', 'wp_shortlink_wp_head', 10 );
remove_action( 'template_redirect', 'wp_shortlink_header', 11 );
remove_action( 'wp_head', 'feed_links_extra', 3 );
