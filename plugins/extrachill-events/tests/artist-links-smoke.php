<?php
/**
 * Standalone artist archive link renderer and cache hook regression tests.
 *
 * @package ExtraChillEvents
 */

// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter, Generic.Files.OneObjectStructurePerFile, Universal.Files.SeparateFunctionsFromOO -- Standalone WordPress and Data Machine Events doubles.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped, WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Test failure diagnostics go to the terminal.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local source and sprite fixtures.

define( 'ABSPATH', __DIR__ );

class WP_Term {
	public $term_id = 42;
}

class WP_Error {}

class ArtistLinksTestTermLinks {
	public static $links = array();

	public static function readForTerm( int $term_id, string $taxonomy ): array {
		return 42 === $term_id && 'artist' === $taxonomy ? self::$links : array();
	}
}

class ArtistLinksTestInstagramHandle {
	public static $handle = '';

	public static function read( int $term_id, string $taxonomy ): string {
		return 42 === $term_id && 'artist' === $taxonomy ? self::$handle : '';
	}
}

function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['artist_links_hooks'][ $hook ] = array( $callback, $accepted_args );
}

function add_filter( ...$args ) {}

function esc_attr( $value ) {
	return htmlspecialchars( $value, ENT_QUOTES, 'UTF-8' );
}

function esc_html( $value ) {
	return esc_attr( $value );
}

function esc_url( $value ) {
	return esc_attr( $value );
}

function get_term_link( $term_id, $taxonomy ) {
	return 42 === $term_id && 'artist' === $taxonomy ? 'https://events.extrachill.com/artist/example/' : new WP_Error();
}

function is_wp_error( $value ) {
	return $value instanceof WP_Error;
}

// Mirrors extrachill-cache's signature; the blog defaults to the current one.
function extrachill_cache_delete_url( $url, $blog_id = 0 ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- signature double.
	$GLOBALS['artist_links_purged'][] = $url;
}

$events_dir = dirname( __DIR__ );
$theme_dir  = dirname( $events_dir, 2 ) . '/themes/extrachill';
require $theme_dir . '/inc/core/icons.php';
require $events_dir . '/inc/core/artist-links.php';
require $events_dir . '/inc/core/page-cache.php';

$expect = static function ( $expected, $actual, $message ) {
	if ( $expected !== $actual ) {
		throw new RuntimeException( $message . ' Actual: ' . var_export( $actual, true ) );
	}
};
$render = static function () {
	ob_start();
	$GLOBALS['artist_links_hooks']['extrachill_events_artist_archive_actions'][0]( new WP_Term() );
	return ob_get_clean();
};

$expect( '', $render(), 'Render nothing when Data Machine Events helpers are unavailable.' );
class_alias( ArtistLinksTestInstagramHandle::class, 'DataMachineEvents\Core\InstagramHandle' );
ArtistLinksTestInstagramHandle::$handle = 'the.band';
$expect( 1, substr_count( $render(), 'href="https://www.instagram.com/the.band/"' ), 'Render Instagram even on releases without TermLinks.' );

class_alias( ArtistLinksTestTermLinks::class, 'DataMachineEvents\Core\TermLinks' );
ArtistLinksTestInstagramHandle::$handle = '';
$expect( '', $render(), 'No wrapper for an empty profile.' );
ArtistLinksTestInstagramHandle::$handle = 'the.band';
ArtistLinksTestTermLinks::$links        = array(
	'website'     => 'https://example.com/?q=artist&ref=music',
	'apple_music' => 'https://music.apple.com/artist/example',
	'x'           => 'https://x.com/example',
	'facebook'    => 'https://www.facebook.com/example',
	'tiktok'      => 'https://www.tiktok.com/@example',
	'youtube'     => 'https://www.youtube.com/@example',
	'soundcloud'  => 'https://soundcloud.com/example',
	'bandcamp'    => 'https://example.bandcamp.com',
	'spotify'     => 'https://open.spotify.com/artist/example',
);
$html                                   = $render();
preg_match_all( '/<a href="([^"]+)" target="_blank" rel="noopener" aria-label="([^"]+)">/', $html, $anchors );
$expect( array( 'Spotify', 'Apple Music', 'Bandcamp', 'SoundCloud', 'YouTube', 'TikTok', 'Facebook', 'X', 'Website', 'Instagram' ), $anchors[2], 'Labels and outbound attributes are stable regardless of stored order.' );
$expect(
	array(
		'https://open.spotify.com/artist/example',
		'https://music.apple.com/artist/example',
		'https://example.bandcamp.com',
		'https://soundcloud.com/example',
		'https://www.youtube.com/@example',
		'https://www.tiktok.com/@example',
		'https://www.facebook.com/example',
		'https://x.com/example',
		'https://example.com/?q=artist&amp;ref=music',
		'https://www.instagram.com/the.band/',
	),
	$anchors[1],
	'Expected escaped outbound URLs.'
);
$expect( 1, preg_match( '/aria-label="Apple Music">\s*Apple Music\s*<\/a>/', $html ), 'Use text when a platform has no sprite icon.' );

$allowed_classes = array( 'social-links', 'social-icon-svg', 'ec-icon' );
foreach ( array( file_get_contents( $events_dir . '/inc/core/artist-links.php' ), $html ) as $markup ) {
	preg_match_all( '/\bclass="([^"]+)"/', $markup, $classes );
	foreach ( $classes[1] as $class_attribute ) {
		$expect( array(), array_values( array_diff( explode( ' ', $class_attribute ), $allowed_classes ) ), 'Only allow-listed theme classes may be used.' );
	}
}
$sprite = file_get_contents( $theme_dir . '/assets/fonts/extrachill.svg' );
preg_match_all( '/<use href="#([^"]+)"/', $html, $icons );
$expect( array( 'spotify', 'bandcamp', 'soundcloud', 'youtube', 'tiktok', 'facebook', 'x-twitter', 'globe', 'instagram' ), $icons[1], 'Expected the platform icons where supported.' );
foreach ( $icons[1] as $icon ) {
	$expect( true, str_contains( $sprite, 'id="' . $icon . '"' ), 'Icon must exist in the sprite.' );
}

$GLOBALS['artist_links_purged'] = array();
foreach ( array( 'added_term_meta', 'updated_term_meta', 'deleted_term_meta' ) as $hook ) {
	list( $callback, $accepted_args ) = $GLOBALS['artist_links_hooks'][ $hook ];
	$expect( 3, $accepted_args, 'Cache hook must receive the meta key.' );
	$meta_ids = 'deleted_term_meta' === $hook ? array( 1 ) : 1;
	$callback( $meta_ids, 42, 'links' );
	$callback( $meta_ids, 42, 'instagram' );
	$callback( $meta_ids, 42, 'unrelated' );
	$callback( $meta_ids, 99, 'links' );
}
$expect( array_fill( 0, 6, 'https://events.extrachill.com/artist/example/' ), $GLOBALS['artist_links_purged'], 'Only artist link and handle mutations purge the archive URL.' );

echo "Artist archive link and cache hook tests passed.\n";
