<?php
/**
 * Runtime guard for #2361: normalized query-string caching and anonymous PHP
 * admission control, evaluated by a real nginx (Docker, nginx:stable).
 *
 * - `nginx -t` on the production server block and bot-blocking.conf, with the
 *   host-only pieces (certificates, 404 snippet) stubbed.
 * - A harness server includes bot-blocking.conf and reports the production
 *   cache-key expression, $page_cache_skip and the anonymous limit keys, so
 *   the assertions run against nginx's own map and regex evaluation.
 * - The production PHP location's limit directives are copied into a harness
 *   location to exercise per-IP throttling and saturate each concurrency lane.
 *
 * Run: php deploy/tests/nginx-query-cache-admission-smoke.php
 * Skips (exit 0) when Docker is unavailable, unless NGINX_SMOKE_REQUIRED=1.
 */
declare( strict_types=1 );

$root  = dirname( __DIR__, 2 );
$image = getenv( 'NGINX_SMOKE_IMAGE' ) ?: 'nginx:stable';
$conf  = (string) file_get_contents( $root . '/deploy/nginx/conf.d/bot-blocking.conf' );
$site  = (string) file_get_contents( $root . '/deploy/nginx/sites-enabled/extrachill' );

function sh( string $cmd, ?int &$code = null ): string {
	$out = array();
	exec( $cmd . ' 2>&1', $out, $code );
	return implode( "\n", $out );
}

sh( 'docker info --format "{{.ServerVersion}}"', $docker_code );
if ( 0 !== $docker_code ) {
	if ( '1' === getenv( 'NGINX_SMOKE_REQUIRED' ) ) {
		fwrite( STDERR, "FAIL: Docker is required (NGINX_SMOKE_REQUIRED=1) but unavailable\n" );
		exit( 1 );
	}
	echo "SKIP: Docker unavailable; nginx runtime checks not run\n";
	exit( 0 );
}

// Production directives the harness reuses verbatim.
preg_match( '/^\s*fastcgi_cache_key\s+"([^"]+)";/m', $site, $key_match );
$cache_key = $key_match[1] ?? '';
preg_match( '/location ~ \\\\\.php\$ \{(.*?)\n    \}/s', $site, $php_loc );
preg_match_all( '/^\s*((?:limit_req zone=anon_php|limit_conn anon_php_(?:\w+_)?conn|add_header Retry-After)[^;]*;)/m', $php_loc[1] ?? '', $limit_lines );
if ( '' === $cache_key || 6 !== count( $limit_lines[1] ) ) {
	fwrite( STDERR, "FAIL: could not extract fastcgi_cache_key and anonymous limit directives from the PHP location\n" );
	exit( 1 );
}

$tmp = sys_get_temp_dir() . '/ec-nginx-smoke-' . bin2hex( random_bytes( 4 ) );
mkdir( $tmp . '/conf.d', 0755, true );
mkdir( $tmp . '/sites-enabled', 0755, true );
mkdir( $tmp . '/snippets', 0755, true );
mkdir( $tmp . '/html', 0755, true );
copy( $root . '/deploy/nginx/conf.d/bot-blocking.conf', $tmp . '/conf.d/bot-blocking.conf' );
file_put_contents( $tmp . '/sites-enabled/extrachill', str_replace( '/etc/letsencrypt/live/extrachill.com/', '/etc/nginx/test-certs/', $site ) );
file_put_contents( $tmp . '/snippets/extrachill-404-fixes.conf', "# host-only snippet, stubbed for nginx -t\n" );
// Owned by wp-coding-agents (installed by its setup/upgrade); mirror it so the deny is real.
file_put_contents( $tmp . '/snippets/wp-coding-agents-deny-agent-md.conf', "location ~ ^/[^/]+\\.md\$ {\n    return 404;\n}\n" );
file_put_contents( $tmp . '/snippets/fastcgi-php.conf', "fastcgi_split_path_info ^(.+?\\.php)(/.*)\$;\ntry_files \$fastcgi_script_name =404;\nfastcgi_index index.php;\n" );
file_put_contents( $tmp . '/html/index.html', "ok\n" );
file_put_contents( $tmp . '/html/slow.html', str_repeat( 'x', 65536 ) );
file_put_contents(
	$tmp . '/production.conf',
	"events {}\nhttp {\n    include mime.types;\n    include conf.d/bot-blocking.conf;\n    include sites-enabled/extrachill;\n}\n"
);
$limits = implode( "\n            ", $limit_lines[1] );
file_put_contents(
	$tmp . '/harness.conf',
	<<<NGINX
events {}
http {
    include conf.d/bot-blocking.conf;
    map \$limit_key \$anon_ip_key_set { default 1; "" 0; }
    map \$arg_hold \$fixture {
        default /index.html;
        1 /slow.html;
    }
    map \$arg_hold \$fixture_rate {
        default 0;
        1 1024;
    }
    server {
        listen 8080;
        set_real_ip_from 0.0.0.0/0;
        real_ip_header X-Test-Client;
        root /etc/nginx/html;
        location / {
            add_header X-Cache-Key "{$cache_key}" always;
            add_header X-Skip \$page_cache_skip always;
            add_header X-Anon-Ip-Key \$anon_ip_key_set always;
            add_header X-Anon-Class "[\$anon_php_lane]" always;
            try_files /index.html =404;
        }
        location /limited/ {
            {$limits}
            limit_rate \$fixture_rate;
            try_files \$fixture =404;
        }
    }
}
NGINX
);

$name = 'ec-nginx-smoke-' . bin2hex( random_bytes( 4 ) );
$boot = 'cp -r /t/. /etc/nginx/ && mkdir -p /etc/nginx/test-certs'
	. ' && openssl req -x509 -nodes -newkey rsa:2048 -days 1 -subj /CN=extrachill.com'
	. ' -keyout /etc/nginx/test-certs/privkey.pem -out /etc/nginx/test-certs/fullchain.pem >/dev/null 2>&1'
	. ' && nginx -g "daemon off;" -c /etc/nginx/harness.conf';
$run  = sh( sprintf( 'docker run -d --rm --name %s -v %s:/t:ro %s sh -c %s', $name, escapeshellarg( $tmp ), escapeshellarg( $image ), escapeshellarg( $boot ) ), $run_code );
register_shutdown_function(
	static function () use ( $name, $tmp ): void {
		sh( 'docker rm -f ' . escapeshellarg( $name ) );
		sh( 'rm -rf ' . escapeshellarg( $tmp ) );
	}
);
if ( 0 !== $run_code ) {
	fwrite( STDERR, "FAIL: could not start {$image}: {$run}\n" );
	exit( 1 );
}

$dexec = static fn( string $cmd, ?int &$code = null ): string => sh( sprintf( 'docker exec %s sh -c %s', $name, escapeshellarg( $cmd ) ), $code );
for ( $i = 0; $i < 50 && '200' !== trim( $dexec( 'curl -s -o /dev/null -w "%{http_code}" http://127.0.0.1:8080/' ) ); $i++ ) {
	usleep( 200000 );
}

/**
 * Request the harness and return status + lower-cased headers.
 *
 * @param array<int,string> $headers Extra request headers.
 * @return array{status:int,headers:array<string,string>}
 */
$req = static function ( string $path, array $headers = array(), string $host = 'events.extrachill.com' ) use ( $dexec ): array {
	$args = '-s --max-time 5 -o /dev/null -D - -H ' . escapeshellarg( 'Host: ' . $host );
	foreach ( $headers as $h ) {
		$args .= ' -H ' . escapeshellarg( $h );
	}
	$raw    = $dexec( 'curl ' . $args . ' ' . escapeshellarg( 'http://127.0.0.1:8080' . $path ) );
	$lines  = preg_split( '/\r?\n/', $raw );
	$status = (int) ( explode( ' ', (string) array_shift( $lines ) )[1] ?? 0 );
	$out    = array();
	foreach ( $lines as $line ) {
		if ( str_contains( $line, ':' ) ) {
			list( $k, $v )                   = explode( ':', $line, 2 );
			$out[ strtolower( trim( $k ) ) ] = trim( $v );
		}
	}
	return array( 'status' => $status, 'headers' => $out );
};

$ext    = 'X-Test-Client: 203.0.113.7';
$cookie = 'Cookie: wordpress_logged_in_abc=user%7C1%7Ctoken%7Chmac';
$key    = static fn( string $path, array $h = array() ) => $req( $path, array_merge( array( $ext ), $h ) )['headers']['x-cache-key'] ?? '';
$skip   = static fn( string $path, array $h = array() ) => $req( $path, array_merge( array( $ext ), $h ) )['headers']['x-skip'] ?? '';

$iphone  = 'User-Agent: Mozilla/5.0 (iPhone; CPU iPhone OS 17_4 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.4 Mobile/15E148 Safari/604.1';
$android = 'User-Agent: Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Mobile Safari/537.36';
$ipad    = 'User-Agent: Mozilla/5.0 (iPad; CPU OS 17_4 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.4 Mobile/15E148 Safari/604.1';
$desktop = 'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36';

$nginx_t = $dexec( 'nginx -t -c /etc/nginx/production.conf', $t_code );

$anon     = $req( '/', array( $ext ) )['headers'];
$logged   = $req( '/', array( $ext, $cookie ) )['headers'];
$loopback = $req( '/' )['headers'];
$own_ip   = $req( '/', array( 'X-Test-Client: 178.156.238.82' ) )['headers'];

$checks = array(
	'nginx -t accepts the production config' => 0 === $t_code,
	'artist page with past=1 is cacheable' => '0' === $skip( '/artist/zz-top/?past=1' ),
	'location archive with paged=2 is cacheable' => '0' === $skip( '/location/austin/?paged=2' ),
	'where-to-play artist+city is cacheable' => '0' === $skip( '/where-to-play/?artist=zz-top&city=austin' ),
	'past=1 gets its own cache key' => $key( '/artist/zz-top/?past=1' ) !== $key( '/artist/zz-top/' ),
	'clean URL keeps the pre-#2361 key' => 'httpevents.extrachill.com/artist/zz-top/' === $key( '/artist/zz-top/' ),
	'utm_source shares the clean URL key' => '0' === $skip( '/artist/zz-top/?utm_source=x' ) && $key( '/artist/zz-top/?utm_source=x' ) === $key( '/artist/zz-top/' ),
	'fbclid/gclid/cb/_/_fcb do not fragment the key' => $key( '/artist/zz-top/?past=1&fbclid=a&gclid=b&cb=1&_=2&_fcb=3&utm_medium=y' ) === $key( '/artist/zz-top/?past=1' ),
	'public arg order does not fragment the key' => $key( '/where-to-play/?city=austin&artist=zz-top' ) === $key( '/where-to-play/?artist=zz-top&city=austin' ),
	'homepage is keyed per device (#2375)' => $key( '/', array( $iphone ) ) !== $key( '/', array( $desktop ) ),
	'homepage mobile key carries the mobile class' => str_ends_with( $key( '/', array( $iphone ) ), '/#mobile' ) && str_ends_with( $key( '/', array( $android ) ), '/#mobile' ),
	'homepage tablets and desktops share the desktop key' => str_ends_with( $key( '/', array( $desktop ) ), '/#desktop' ) && $key( '/', array( $ipad ) ) === $key( '/', array( $desktop ) ) && $key( '/' ) === $key( '/', array( $desktop ) ),
	'homepage tracking args keep the device key' => $key( '/?utm_source=x', array( $iphone ) ) === $key( '/', array( $iphone ) ),
	'non-homepage paths stay device-less' => $key( '/artist/zz-top/', array( $iphone ) ) === $key( '/artist/zz-top/', array( $desktop ) ) && 'httpevents.extrachill.com/artist/zz-top/' === $key( '/artist/zz-top/', array( $iphone ) ),
	'ec_events_intent_request bypasses' => '1' === $skip( '/events/zz-top-33/?ec_events_intent_request=abc' ),
	'ec_events_intent bypasses even with public args' => '1' === $skip( '/events/zz-top-33/?past=1&ec_events_intent=rsvp' ),
	'search, replytocom and nonce args bypass' => '1' === $skip( '/?s=zz' ) && '1' === $skip( '/x/?replytocom=5' ) && '1' === $skip( '/x/?_wpnonce=abc' ),
	'unknown args bypass' => '1' === $skip( '/artist/zz-top/?ec_open=1' ) && '1' === $skip( '/artist/zz-top/?tax_filter%5Bvenue%5D%5B%5D=3' ),
	'uppercase public arg bypasses (nginx $arg_* ignores case, PHP does not)' => '1' === $skip( '/artist/zz-top/?PAST=1' ),
	'repeated public arg bypasses' => '1' === $skip( '/artist/zz-top/?past=&past=1' ),
	'logged-in bypasses the cache' => '1' === $skip( '/artist/zz-top/?past=1', array( $cookie ) ) && '1' === $skip( '/artist/zz-top/', array( $cookie ) ),
	'anonymous external request has both limit keys' => '1' === ( $anon['x-anon-ip-key'] ?? '' ) && '[anon]' === ( $anon['x-anon-class'] ?? '' ),
	'logged-in limit keys are empty' => '0' === ( $logged['x-anon-ip-key'] ?? '' ) && '[]' === ( $logged['x-anon-class'] ?? '' ),
	'loopback limit keys are empty' => '0' === ( $loopback['x-anon-ip-key'] ?? '' ) && '[]' === ( $loopback['x-anon-class'] ?? '' ),
	'host public IP limit keys are empty' => '0' === ( $own_ip['x-anon-ip-key'] ?? '' ) && '[]' === ( $own_ip['x-anon-class'] ?? '' ),
);

$class = static fn( array $h, string $path = '/' ): string => $req( $path, $h )['headers']['x-anon-class'] ?? '';
$google_referrer = 'Referer: https://www.google.com/search?q=extra+chill';
$checks['published IPv4 and IPv6 crawler addresses qualify without a crawler UA'] = '[crawler]' === $class( array( 'X-Test-Client: 34.22.85.1' ) ) && '[crawler]' === $class( array( 'X-Test-Client: 2001:4860:4801:2::1' ) );
$checks['bingbot and both OpenAI feeds qualify'] = '[crawler]' === $class( array( 'X-Test-Client: 13.66.139.1' ) ) && '[crawler]' === $class( array( 'X-Test-Client: 4.227.36.1' ) ) && '[crawler]' === $class( array( 'X-Test-Client: 4.151.71.177' ) );
$checks['verified address takes precedence over referral'] = '[crawler]' === $class( array( 'X-Test-Client: 34.22.85.1', $google_referrer ) );
$checks['search and ChatGPT referrers qualify'] = '[referral]' === $class( array( $ext, $google_referrer ) ) && '[referral]' === $class( array( $ext, 'Referer: https://duckduckgo.com/?q=extra' ) ) && '[referral]' === $class( array( $ext, 'Referer: https://chatgpt.com/c/example' ) );
$checks['only the matching UTM source qualifies'] = '[referral]' === $class( array( $ext ), '/?utm_source=chatgpt.com' ) && '[anon]' === $class( array( $ext ), '/?utm_source=chatgpt.com.example.org' );
$checks['internal and deceptive referrers stay shared'] = '[anon]' === $class( array( $ext, 'Referer: https://events.extrachill.com/' ) ) && '[anon]' === $class( array( $ext, 'Referer: https://www.google.com.example.org/' ) ) && '[anon]' === $class( array( $ext, 'Referer: https://example.org/?url=https://google.com' ) );

// Flood the referral lane from one IP: a spoofable referral does not skip 429.

$statuses = array();
$retry    = '';
for ( $i = 0; $i < 40; $i++ ) {
	$r          = $req( '/limited/', array( 'X-Test-Client: 198.51.100.9', $google_referrer ) );
	$statuses[] = $r['status'];
	if ( 429 === $r['status'] ) {
		$retry = $r['headers']['retry-after'] ?? '';
	}
}
$counts = array_count_values( $statuses );
$checks['referral flood past the per-IP budget gets 429']        = ( $counts[429] ?? 0 ) > 0 && ( $counts[200] ?? 0 ) >= 20;
$checks['429 carries Retry-After']                                = '' !== $retry;
$checks['logged-in request from the flooding IP still gets 200'] = 200 === $req( '/limited/', array( 'X-Test-Client: 198.51.100.9', $cookie ) )['status'];
$checks['loopback request during the flood still gets 200']      = 200 === $req( '/limited/' )['status'];
$checks['successful responses carry no Retry-After']             = ! isset( $req( '/limited/', array( 'X-Test-Client: 192.0.2.44' ) )['headers']['retry-after'] );

// Slow responses retain their slots. Wait for a body byte from each holder
// before probing; each curl also has an upper bound if readiness fails.
$saturation = $dexec( <<<'SH'
set -eu
work=$(mktemp -d)
pids=''
trap 'for pid in $pids; do kill "$pid" 2>/dev/null || :; wait "$pid" 2>/dev/null || :; done; rm -rf "$work"' EXIT
url=http://127.0.0.1:8080/limited/
ref='Referer: https://www.google.com/'

hold() {
    file="$work/$1"
    shift
    curl -fsSN --max-time 20 -o "$file" "$url?hold=1" "$@" &
    pid=$!
    pids="$pids $pid"
    for i in $(seq 1 100); do
        [ ! -s "$file" ] || return 0
        kill -0 "$pid" 2>/dev/null || break
        sleep 0.02
    done
    echo "holder failed: $file" >&2
    exit 1
}

probe() {
    label=$1
    query=$2
    shift 2
    status=$(curl -sS --max-time 3 -o /dev/null -D "$work/headers" -w '%{http_code}' "$url$query" "$@")
    retry=$(awk 'tolower($1) == "retry-after:" { sub(/\r$/, "", $2); print $2 }' "$work/headers")
    printf '%s %s %s\n' "$label" "$status" "$retry"
}

release() {
    for pid in $pids; do
        kill "$pid" 2>/dev/null || :
        wait "$pid" 2>/dev/null || :
    done
    pids=''
    # Let nginx notice the closed connections and free their slots.
    sleep 1
}

# Ordinary traffic at its cap: search still has the rest of the total.
for i in $(seq 1 24); do
    hold "shared-$i" -H "X-Test-Client: 192.0.2.$i"
done
probe spoof '' -H 'X-Test-Client: 192.0.2.90' -A Googlebot
probe crawler '' -H 'X-Test-Client: 34.22.85.1'
probe referrer '' -H 'X-Test-Client: 192.0.2.91' -H "$ref"
probe utm '?utm_source=chatgpt.com' -H 'X-Test-Client: 192.0.2.92'
for i in $(seq 1 6); do
    hold "reserved-$i" -H "X-Test-Client: 34.22.85.$i"
done
probe total_full '' -H 'X-Test-Client: 192.0.2.93' -H "$ref"
probe logged_in '' -H 'X-Test-Client: 192.0.2.95' -H "$ref" -H 'Cookie: wordpress_logged_in_abc=fixture'
probe loopback '' -H "$ref"
release

# Quiet site: each search lane stops at its own cap.
for i in $(seq 1 10); do
    hold "crawler-$i" -H "X-Test-Client: 34.22.85.$i"
done
probe crawler_full '' -H 'X-Test-Client: 34.22.85.11' -H "$ref"
probe referral_still_open '' -H 'X-Test-Client: 192.0.2.93' -H "$ref"
for i in $(seq 1 8); do
    hold "referral-$i" -H "X-Test-Client: 192.0.2.10$i" -H "$ref"
done
probe referral_full '?utm_source=chatgpt.com' -H 'X-Test-Client: 192.0.2.94'
probe shared_still_open '' -H 'X-Test-Client: 192.0.2.96'
SH, $saturation_code );
$checks['concurrency fixtures held all configured slots'] = 0 === $saturation_code;
$probes = array_map( 'trim', explode( "\n", $saturation ) );
foreach ( array(
	'spoof 503 10' => 'spoofed Googlebot hits the full shared lane and gets Retry-After',
	'crawler 200' => 'verified crawler passes the full shared lane',
	'referrer 200' => 'search-referred visitor passes the full shared lane',
	'utm 200' => 'ChatGPT-tagged visitor passes the full shared lane',
	'crawler_full 503 10' => 'crawler lane has its own cap even with a referral',
	'referral_still_open 200' => 'referral lane stays open when the crawler lane is full',
	'total_full 503 10' => 'search traffic is refused once the anonymous total is reached',
	'shared_still_open 200' => 'ordinary traffic passes when both search lanes are full',
	'referral_full 503 10' => 'referrer and UTM share the referral cap',
	'logged_in 200' => 'logged-in request passes the full anonymous total',
	'loopback 200' => 'loopback request passes the full anonymous total',
) as $expected => $label ) {
	$checks[ $label ] = in_array( $expected, $probes, true );
}
if ( in_array( false, array_slice( $checks, -12 ), true ) ) {
	echo $saturation . "\n";
}

foreach ( $checks as $label => $ok ) {
	echo ( $ok ? 'PASS' : 'FAIL' ) . ": {$label}\n";
}
if ( 0 !== $t_code ) {
	echo $nginx_t . "\n";
}
exit( in_array( false, $checks, true ) ? 1 : 0 );
