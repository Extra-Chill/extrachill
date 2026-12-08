<?php
/**
 * Standalone tests for the shared device-class helper (#2375).
 *
 * The page cache keys stored pages by this class, and device-aware templates
 * (homepage Latest Stories) branch on it, so both must agree on every UA.
 *
 * @package ExtraChillCache
 */

// phpcs:disable -- Standalone test harness intentionally writes CLI output directly.

define( 'EXTRACHILL_CACHE_DROPIN', true );
define( 'EXTRACHILL_CACHE_DIR', sys_get_temp_dir() . '/extrachill-cache-device-tests-' . getmypid() );

require dirname( __DIR__ ) . '/inc/cache-store.php';

$cases = array(
	'no user agent'      => array( null, 'desktop' ),
	'desktop chrome'     => array( 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36', 'desktop' ),
	'iphone safari'      => array( 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_4 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.4 Mobile/15E148 Safari/604.1', 'mobile' ),
	'android phone'      => array( 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Mobile Safari/537.36', 'mobile' ),
	'ipad is desktop'    => array( 'Mozilla/5.0 (iPad; CPU OS 17_4 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.4 Mobile/15E148 Safari/604.1', 'desktop' ),
	'android tablet'     => array( 'Mozilla/5.0 (Linux; Android 13; SM-X700) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36', 'desktop' ),
	'generic tablet ua'  => array( 'Mozilla/5.0 (Linux; Android 12; Tablet Mobile) AppleWebKit/537.36', 'desktop' ),
);

$failures = 0;
foreach ( $cases as $label => $case ) {
	list( $ua, $expected ) = $case;
	if ( null === $ua ) {
		unset( $_SERVER['HTTP_USER_AGENT'] );
	} else {
		$_SERVER['HTTP_USER_AGENT'] = $ua;
	}

	$class     = extrachill_cache_device_class();
	$is_mobile = extrachill_cache_is_mobile_request();
	$ok        = $expected === $class && ( 'mobile' === $class ) === $is_mobile;
	echo ( $ok ? 'PASS' : 'FAIL' ) . ": {$label} => {$class}\n";
	if ( ! $ok ) {
		++$failures;
	}
}

// Device class must split the page-cache key so variants never collide.
$_SERVER['HTTP_USER_AGENT'] = $cases['iphone safari'][0];
$mobile_key                 = extrachill_cache_key( 'https://extrachill.com/', extrachill_cache_device_class() );
$_SERVER['HTTP_USER_AGENT'] = $cases['desktop chrome'][0];
$desktop_key                = extrachill_cache_key( 'https://extrachill.com/', extrachill_cache_device_class() );
$ok                         = $mobile_key !== $desktop_key;
echo ( $ok ? 'PASS' : 'FAIL' ) . ": mobile and desktop homepage cache keys differ\n";
if ( ! $ok ) {
	++$failures;
}

// The drop-in and WP-layer store must both key by the shared helper.
$sources = array( 'inc/dropin-template.php', 'inc/page-cache.php' );
foreach ( $sources as $source ) {
	$code = (string) file_get_contents( dirname( __DIR__ ) . '/' . $source );
	$ok   = false !== strpos( $code, 'extrachill_cache_device_class()' );
	echo ( $ok ? 'PASS' : 'FAIL' ) . ": {$source} keys by extrachill_cache_device_class()\n";
	if ( ! $ok ) {
		++$failures;
	}
}

exit( $failures > 0 ? 1 : 0 );
