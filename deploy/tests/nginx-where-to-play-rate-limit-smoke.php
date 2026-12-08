<?php
/**
 * Regression guard for #2358: the events "Where should my band play?" lookup
 * keeps a strict per-IP budget and the shared AI crawler budget at the edge.
 * Run: php deploy/tests/nginx-where-to-play-rate-limit-smoke.php
 */
declare( strict_types=1 );

$root = dirname( __DIR__, 2 );
$conf = (string) file_get_contents( $root . '/deploy/nginx/conf.d/bot-blocking.conf' );
$site = (string) file_get_contents( $root . '/deploy/nginx/sites-enabled/extrachill' );

$block = preg_match( '/location ~ \^\/where-to-play\/\?\$ \{(.*?)\n    \}/s', $site, $matches ) ? $matches[1] : '';
$php   = strpos( $site, 'location ~ \.php$ {' );

$checks = array(
	'where_to_play zone is per-IP with this host and logged-in sessions exempt' =>
		str_contains( $conf, 'limit_req_zone $limit_key zone=where_to_play:10m rate=10r/m;' ),
	'the server block has a /where-to-play location' => '' !== $block,
	'the location applies the per-IP budget' => str_contains( $block, 'limit_req zone=where_to_play burst=10 nodelay;' ),
	'the location keeps the AI crawler budget' => str_contains( $block, 'limit_req zone=ai_crawlers burst=10 nodelay;' ),
	'the location hands off to WordPress' => str_contains( $block, 'try_files $uri $uri/ /index.php?$args;' ),
	'the location precedes the PHP handler' => false !== $php && strpos( $site, 'location ~ ^/where-to-play/?$ {' ) < $php,
);

foreach ( $checks as $label => $ok ) {
	echo ( $ok ? 'PASS' : 'FAIL' ) . ": {$label}\n";
}
exit( in_array( false, $checks, true ) ? 1 : 0 );
