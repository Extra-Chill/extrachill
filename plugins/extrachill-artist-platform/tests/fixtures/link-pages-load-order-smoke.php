<?php
/**
 * Standalone smoke: Artist Platform boots before Link Pages is loaded, as in
 * the request that activates Link Pages, and attaches on the next boot.
 *
 * Runs the real Link Pages plugin. The managed suite loads Link Pages first,
 * so this order needs its own process without WordPress.
 *
 * @package ExtraChillArtistPlatform
 */

// phpcs:ignoreFile -- standalone CLI smoke; no WordPress runtime.

require_once dirname( __DIR__ ) . '/support/standalone-wordpress.php';

function apply_filters( $hook, ...$args ) { return EC_Standalone_WordPress::run( $hook, $args ); }
function has_filter( $hook ) { return ! empty( EC_Standalone_WordPress::$hooks[ $hook ] ); }
function get_option( $name, $fallback = false ) { return $fallback; }
function get_site_option( $name, $fallback = false ) { return EC_Standalone_WordPress::$site_options[ $name ] ?? $fallback; }
function update_site_option( $name, $value ) { EC_Standalone_WordPress::$site_options[ $name ] = $value; return true; }
function is_multisite() { return true; }
function get_current_blog_id() { return EC_Standalone_WordPress::$blog_id; }
function get_main_site_id() { return 1; }
function get_site( $blog_id ) { return (object) array( 'blog_id' => (int) $blog_id ); }
function switch_to_blog( $blog_id ) { EC_Standalone_WordPress::$blog_id = (int) $blog_id; return true; }
function restore_current_blog() { EC_Standalone_WordPress::$blog_id = 4; return true; }
function post_type_exists( $post_type ) { return isset( EC_Standalone_WordPress::$post_types[ $post_type ] ); }
function register_post_type( $post_type ) {
	EC_Standalone_WordPress::$post_types[ $post_type ] = ( EC_Standalone_WordPress::$post_types[ $post_type ] ?? 0 ) + 1;
	return (object) array( 'name' => $post_type );
}
function flush_rewrite_rules() { ++EC_Standalone_WordPress::$flushes; }
function __( $text ) { return $text; }
function _x( $text ) { return $text; }

$root = dirname( __DIR__, 2 );
add_filter( 'ec_link_page_storage_blog_id', static fn() => 4 );

require_once $root . '/extrachill-artist-platform.php';
$boot = static fn() => extrachill_artist_platform_boot_link_pages_runtime();
$is   = array( EC_Standalone_WordPress::class, 'expect' );

$is( EC_Standalone_WordPress::hooked( 'plugins_loaded', 'extrachill_artist_platform_boot_link_pages_runtime' ), 'Artist Platform attaches on plugins_loaded.' );
$early = $boot();
$is( is_wp_error( $early ) && 'extrachill_link_pages_runtime_missing' === $early->get_error_code(), 'Booting first reports the missing runtime.' );
$is( ! function_exists( 'ec_get_link_page_owner' ), 'Booting first declares no generic Link Pages API.' );
$is( 4 === apply_filters( 'ec_link_page_storage_blog_id', 0 ), 'The storage site is known before Link Pages loads.' );

// Link Pages activates later in the same request.
$link_pages = getenv( 'EXTRACHILL_LINK_PAGES_PATH' );
$link_pages = $link_pages ? $link_pages : dirname( $root ) . '/extrachill-link-pages';
require_once $link_pages . '/extrachill-link-pages.php';
$activate = EC_Standalone_WordPress::$activation[ basename( $link_pages ) ];
foreach ( array( 'network' => true, 'single site' => false ) as $scope => $network_wide ) {
	EC_Standalone_WordPress::$flushes    = 0;
	EC_Standalone_WordPress::$post_types = array();
	$activate( $network_wide );
	$is( 1 === EC_Standalone_WordPress::$flushes, "A $scope activation flushes rewrite rules once." );
	$is( array( 'ec_link_page' => 1 ) === EC_Standalone_WordPress::$post_types, "A $scope activation registers the post type once." );
	$is( 4 === ec_get_link_page_storage_blog_id(), "A $scope activation uses the Artist site for storage." );
}
$is( true === ec_link_pages_runtime_ready(), 'Link Pages is ready after activation.' );
$is( true === extrachill_artist_platform_validate_link_pages_runtime(), 'Artist Platform accepts the activated runtime.' );
$is( array() === ec_link_page_owner_compatibility_registry()->snapshot(), 'Artist Platform registers no owner compatibility provider.' );
$is( array() === ec_link_page_operation_provider_registry()->snapshot(), 'The activation request registers no adapter.' );
$is( array() === ec_link_page_public_projection_registry()->snapshot(), 'The activation request registers no projection.' );

// The next request boots with Link Pages present.
$is( true === $boot() && true === $boot(), 'Booting again attaches, and a second boot is harmless.' );
$is( array( 'artist-platform' ) === array_column( ec_link_page_operation_provider_registry()->snapshot(), 'name' ), 'One operation adapter is registered.' );
$is( array( 'artist-platform' ) === array_column( ec_link_page_public_projection_registry()->snapshot(), 'name' ), 'One projection adapter is registered.' );
$is( array() === ec_link_page_owner_compatibility_registry()->snapshot(), 'Attaching adds no owner compatibility provider.' );
ec_register_link_page_post_type_if_ready();
$is( array( 'ec_link_page' => 1 ) === EC_Standalone_WordPress::$post_types, 'The post type is not registered twice.' );

echo "Link Pages load order smoke passed.\n";
