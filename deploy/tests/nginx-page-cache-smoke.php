<?php
/**
 * Regression guard for the anonymous page cache and AI crawler throttle:
 * every request that can be personalised must bypass the cache, and the AI
 * throttle must key by crawler, never by visitor.
 * Run: php deploy/tests/nginx-page-cache-smoke.php
 */
declare( strict_types=1 );

$root = dirname( __DIR__, 2 );
$conf = (string) file_get_contents( $root . '/deploy/nginx/conf.d/bot-blocking.conf' );
$site = (string) file_get_contents( $root . '/deploy/nginx/sites-enabled/extrachill' );

preg_match( '/map \$http_cookie \$page_cache_skip_cookie \{.*?"([^"]+)" 1;/s', $conf, $cookie );
$cookie_pattern = '/' . substr( $cookie[1] ?? '', 2 ) . '/i';
$skipped_cookies = array( 'wordpress_logged_in_x', 'comment_author_x', 'wp-postpass_x', 'woocommerce_items_in_cart', 'wp_woocommerce_session_x', 'extrachill_notices', '__Host-ec_link_session_state', 'ec_link_signed_out', '__Host-ec_oauth_challenge' );

preg_match( '/map \$request_uri \$page_cache_skip_uri \{.*?"~\\\\\?" 1;\s*"~\*([^"]+)" 1;/s', $conf, $uri );
$uri_pattern = '#' . ( $uri[1] ?? '' ) . '#i';
$skipped_uris = array( '/wp-admin/', '/wp-json/wp/v2/posts', '/wp-login.php', '/login', '/register/', '/cart/', '/checkout/', '/my-account/', '/edit', '/wp-cron.php' );

$checks = array(
	'every personalising cookie bypasses the cache' => array() === array_filter( $skipped_cookies, fn( $c ) => 1 !== preg_match( $cookie_pattern, $c ) ),
	'analytics visitor cookie alone stays cacheable' => 1 !== preg_match( $cookie_pattern, 'ec_vid=abc' ),
	'every account, admin and API path bypasses the cache' => array() === array_filter( $skipped_uris, fn( $u ) => 1 !== preg_match( $uri_pattern, $u ) ),
	'content paths stay cacheable' => 1 !== preg_match( $uri_pattern, '/events/zz-top-33/' ),
	'query strings bypass the cache' => str_contains( $conf, '"~\\?" 1;' ),
	'only GET is cached' => 1 === preg_match( '/map \$request_method \$page_cache_skip_method \{\s*default 1;\s*GET\s+0;\s*\}/', $conf ),
	'shop and auth hosts are never cached' => str_contains( $conf, 'shop.extrachill.com 1;' ) && str_contains( $conf, 'auth.extrachill.com 1;' ),
	'cache is bypassed and not stored on skip' => str_contains( $site, 'fastcgi_cache_bypass $page_cache_skip;' ) && str_contains( $site, 'fastcgi_no_cache $page_cache_skip;' ),
	'only 200 and 301 responses are cached, for 10 minutes' => str_contains( $site, 'fastcgi_cache_valid 200 301 10m;' ),
	'AI throttle keys by crawler name with an empty default' => 1 === preg_match( '/map \$http_user_agent \$ai_crawler \{\s*default\s+"";/', $conf ) && str_contains( $conf, 'limit_req_zone $ai_crawler zone=ai_crawlers:1m rate=30r/m;' ),
	'user-triggered AI fetchers are not throttled' => 1 !== preg_match( '/ChatGPT-User|Claude-User|Perplexity-User"/', (string) preg_replace( '/#.*$/m', '', $conf ) ),
	'AI throttle applies to PHP requests' => str_contains( $site, 'limit_req zone=ai_crawlers burst=10 nodelay;' ),
);

foreach ( $checks as $label => $ok ) {
	echo ( $ok ? 'PASS' : 'FAIL' ) . ": {$label}\n";
}
exit( in_array( false, $checks, true ) ? 1 : 0 );
