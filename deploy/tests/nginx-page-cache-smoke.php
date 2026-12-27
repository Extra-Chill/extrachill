<?php
/**
 * Regression guard for the anonymous page cache and AI crawler throttle:
 * every request that can be personalised must bypass the cache, query strings
 * are cached only by a normalized key (#2361), anonymous PHP is admitted by
 * class, and the AI throttle must key by crawler, never by visitor.
 * Runtime checks against a real nginx: nginx-query-cache-admission-smoke.php.
 * Run: php deploy/tests/nginx-page-cache-smoke.php
 */
declare( strict_types=1 );

$root = dirname( __DIR__, 2 );
$conf = (string) file_get_contents( $root . '/deploy/nginx/conf.d/bot-blocking.conf' );
$site = (string) file_get_contents( $root . '/deploy/nginx/sites-enabled/extrachill' );

preg_match( '/map \$http_cookie \$page_cache_skip_cookie \{.*?"([^"]+)" 1;/s', $conf, $cookie );
$cookie_pattern = '/' . substr( $cookie[1] ?? '', 2 ) . '/i';
$skipped_cookies = array( 'wordpress_logged_in_x', 'comment_author_x', 'wp-postpass_x', 'woocommerce_items_in_cart', 'wp_woocommerce_session_x', 'extrachill_notices', '__Host-ec_link_session_state', 'ec_link_signed_out', '__Host-ec_oauth_challenge' );

preg_match( '/map \$request_uri \$page_cache_skip_uri \{\s*default 0;\s*"~\*([^"]+)" 1;/s', $conf, $uri );
$uri_pattern = '#' . ( $uri[1] ?? '' ) . '#i';
$skipped_uris = array( '/wp-admin/', '/wp-json/wp/v2/posts', '/wp-login.php', '/login', '/register/', '/cart/', '/checkout/', '/my-account/', '/edit', '/wp-cron.php' );

$checks = array(
	'every personalising cookie bypasses the cache' => array() === array_filter( $skipped_cookies, fn( $c ) => 1 !== preg_match( $cookie_pattern, $c ) ),
	'analytics visitor cookie alone stays cacheable' => 1 !== preg_match( $cookie_pattern, 'ec_vid=abc' ),
	'every account, admin and API path bypasses the cache' => array() === array_filter( $skipped_uris, fn( $u ) => 1 !== preg_match( $uri_pattern, $u ) ),
	'content paths stay cacheable' => 1 !== preg_match( $uri_pattern, '/events/zz-top-33/' ),
	'a query string alone no longer bypasses the cache' => ! str_contains( $conf, '"~\\?" 1;' ),
	'query args are judged by the normalized-args map' => str_contains( $conf, 'map "$page_cache_skip_cookie$page_cache_skip_host$page_cache_skip_uri$page_cache_skip_args$page_cache_skip_method" $page_cache_skip {' ) && str_contains( $conf, '"00000" 0;' ),
	'unknown args bypass by default' => 1 === preg_match( '/map \$args \$page_cache_skip_args \{\s*default 1;/', $conf ),
	'per-user and signed args always bypass' => str_contains( $conf, '"~(^|&)(ec_events_intent[^=&]*|s|replytocom|[^=&]*nonce[^=&]*|preview)(=|&|$)" 1;' ),
	'cache key is path plus public args plus the homepage device split' => str_contains( $site, 'fastcgi_cache_key "$scheme$host$page_cache_path$page_cache_args$page_cache_device";' ),
	'only the homepage is split by device (#2375)' => 1 === preg_match( '/map \$page_cache_path \$page_cache_device \{\s*default "";\s*"\/"\s+"#\$page_cache_ua_device";\s*\}/', $conf ),
	'nginx device rules mirror extrachill_cache_device_class()' => str_contains( $conf, '"~*iPad|Tablet"' ) && str_contains( $conf, '"~*Mobile|Android.+Mobile|iPhone|iPod|BlackBerry|Opera Mini|IEMobile" mobile;' ) && str_contains( (string) file_get_contents( $root . '/plugins/extrachill-cache/inc/cache-store.php' ), "'/Mobile|Android.+Mobile|iPhone|iPod|BlackBerry|Opera Mini|IEMobile/i'" ),
	'anonymous PHP is rate limited per IP and capped in total' => str_contains( $conf, 'limit_req_zone $limit_key zone=anon_php:10m rate=1r/s;' ) && str_contains( $conf, 'limit_conn_zone $anon_php_class zone=anon_php_conn:1m;' ) && str_contains( $site, 'limit_req zone=anon_php burst=20 nodelay;' ) && str_contains( $site, 'limit_conn anon_php_conn 26;' ),
	'anonymous concurrency key is empty unless anonymous and external' => 1 === preg_match( '/map "\$is_loopback:\$wp_logged_in" \$anon_php_class \{\s*default "";\s*"0:0"\s+anon;\s*\}/', $conf ),
	'rejections carry Retry-After' => str_contains( $site, 'add_header Retry-After $retry_after always;' ) && str_contains( $conf, 'limit_conn_status 503;' ),
	'stale cached pages keep serving' => str_contains( $site, 'fastcgi_cache_use_stale error timeout updating http_500 http_503;' ),
	'only GET is cached' => 1 === preg_match( '/map \$request_method \$page_cache_skip_method \{\s*default 1;\s*GET\s+0;\s*\}/', $conf ),
	'shop and auth hosts are never cached' => str_contains( $conf, 'shop.extrachill.com 1;' ) && str_contains( $conf, 'auth.extrachill.com 1;' ),
	'cache is bypassed and not stored on skip' => str_contains( $site, 'fastcgi_cache_bypass $page_cache_skip;' ) && str_contains( $site, 'fastcgi_no_cache $page_cache_skip;' ),
	'only 200 and 301 responses are cached, for 10 minutes' => str_contains( $site, 'fastcgi_cache_valid 200 301 10m;' ),
	'AI throttle keys by crawler name with an empty default' => 1 === preg_match( '/map \$http_user_agent \$ai_crawler \{\s*default\s+"";/', $conf ) && str_contains( $conf, 'limit_req_zone $ai_crawler zone=ai_crawlers:1m rate=30r/m;' ),
	'user-triggered AI fetchers are not throttled' => 1 !== preg_match( '/ChatGPT-User|Claude-User|Perplexity-User"/', (string) preg_replace( '/#.*$/m', '', $conf ) ),
	'rotating crawler networks share the crawler budget per network' => 1 === preg_match( '/geo \$crawler_net \{\s*default\s+"";/', $conf ) && str_contains( $conf, 'limit_req_zone $crawler_net zone=crawler_nets:1m rate=30r/m;' ) && str_contains( $site, 'limit_req zone=crawler_nets burst=10 nodelay;' ),
	'82.23.206.0/24 scraper fleet is blocked, not budgeted' => 1 === preg_match( '/geo \$crawler_block_net \{[^}]*^\s*82\.23\.206\.0\/24\s+1;/m', $conf ) && 1 !== preg_match( '/geo \$crawler_net \{[^}]*82\.23\.206\.0\/24/', $conf ) && str_contains( $site, 'if ($crawler_block_net) { return 444; }' ),
	'AI throttle applies to PHP requests' => str_contains( $site, 'limit_req zone=ai_crawlers burst=10 nodelay;' ),
);

foreach ( $checks as $label => $ok ) {
	echo ( $ok ? 'PASS' : 'FAIL' ) . ": {$label}\n";
}
exit( in_array( false, $checks, true ) ? 1 : 0 );
