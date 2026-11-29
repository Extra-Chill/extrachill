<?php
/**
 * Bootstrap the artist platform resolver and refresh hooks.
 *
 * @package ExtraChillArtistPlatform
 */

use ExtraChillArtistPlatform\Platform_Resolution\Artist_Platform_Stats;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/interface-provider.php';
require_once __DIR__ . '/class-platform-url.php';
require_once __DIR__ . '/class-http.php';
require_once __DIR__ . '/class-musicbrainz.php';
require_once __DIR__ . '/class-deezer.php';
require_once __DIR__ . '/class-itunes.php';
require_once __DIR__ . '/class-resolver.php';
require_once __DIR__ . '/class-artist-platform-stats.php';

add_action( 'init', array( Artist_Platform_Stats::class, 'schedule' ), 20 );
add_action( Artist_Platform_Stats::REFRESH_HOOK, array( Artist_Platform_Stats::class, 'refresh' ) );
