<?php
/**
 * Attach Artist Platform to the Extra Chill Link Pages runtime.
 *
 * extrachill-link-pages is the only provider of the generic ec_*link_page*
 * API. Artist Platform declares it as a hard dependency (Requires Plugins) and
 * carries no copy of its own. This file checks that the plugin is loaded and its
 * storage site is available, then registers the artist adapters into it.
 * Otherwise the adapters are skipped and an admin notice explains why.
 *
 * @package ExtraChillArtistPlatform
 */

defined( 'ABSPATH' ) || exit;

/** Unregistered post type used when the Link Pages runtime is unavailable. */
const EXTRACHILL_ARTIST_PLATFORM_NO_LINK_PAGE_POST_TYPE = 'ec_link_page_missing';

/**
 * Resolve the Link Page post type at the point of use.
 *
 * Every consumer in this plugin calls this instead of a post type literal. It
 * is deliberately never memoized: the runtime resolves the post type from the
 * current storage blog. Without the runtime there is no Link
 * Page post type, so this returns an unregistered sentinel that matches no
 * post. An empty string would not: WP_Query treats an empty post_type as
 * 'post'.
 *
 * @return string
 */
function extrachill_artist_platform_link_page_post_type() {
	// Missing when Link Pages is inactive or activated later in the request; see tests/fixtures/link-pages-*-smoke.php.
	return function_exists( 'ec_link_page_post_type' ) ? ec_link_page_post_type() : EXTRACHILL_ARTIST_PLATFORM_NO_LINK_PAGE_POST_TYPE;
}

/**
 * Check that Link Pages is loaded and its storage site is available.
 *
 * @return true|WP_Error
 */
function extrachill_artist_platform_validate_link_pages_runtime() {
	// Missing when Link Pages is inactive or activated later in the request; see tests/fixtures/link-pages-*-smoke.php.
	if ( ! function_exists( 'ec_get_link_page_storage_blog_id' ) ) {
		return new WP_Error( 'extrachill_link_pages_runtime_missing', 'Extra Chill Artist Platform requires the Extra Chill Link Pages plugin. Activate extrachill-link-pages to enable artist Link Pages.' );
	}
	if ( ! class_exists( \ExtraChill\LinkPages\Owned_Link_Pages::class ) ) {
		return new WP_Error( 'extrachill_link_pages_runtime_incompatible', 'The Extra Chill Link Pages runtime does not provide the owned Link Page engine.' );
	}
	if ( ! ec_get_link_page_storage_blog_id() ) {
		return new WP_Error( 'extrachill_link_pages_storage_unavailable', 'The canonical Link Page storage blog is unavailable.' );
	}

	return true;
}

/**
 * Register Artist Platform's owner adapters exactly once.
 *
 * @return true|WP_Error
 */
function extrachill_artist_platform_register_link_page_adapters() {
	static $registered = false;
	if ( $registered ) {
		return true;
	}

	$valid = extrachill_artist_platform_validate_link_pages_runtime();
	if ( is_wp_error( $valid ) ) {
		return $valid;
	}

	require_once EXTRACHILL_ARTIST_PLATFORM_PLUGIN_DIR . 'inc/link-pages/class-artist-link-pages.php';
	require_once EXTRACHILL_ARTIST_PLATFORM_PLUGIN_DIR . 'inc/link-pages/artist-public-runtime-adapter.php';
	add_filter( 'ec_link_page_public_query_var', 'ec_artist_link_page_public_query_var' );
	add_filter( 'ec_link_page_public_query_vars', 'ec_artist_link_page_public_query_vars' );
	add_filter( 'ec_link_page_public_exclusions', 'ec_artist_link_page_public_exclusions' );
	add_filter( 'ec_link_page_public_special_route', 'ec_artist_link_page_public_special_route', 10, 2 );

	// One owner definition supplies both providers; public pages render from
	// its stored snapshot plus page-owned content.
	$definition       = \ExtraChillArtistPlatform\Artist_Link_Pages::class;
	$operation_result = ec_register_link_page_operation_provider( 'artist-platform', array( $definition, 'operation_provider' ) );
	if ( is_wp_error( $operation_result ) ) {
		return $operation_result;
	}
	$projection_result = ec_register_link_page_public_projection_provider( 'artist-platform', array( $definition, 'public_projection_provider' ) );
	if ( is_wp_error( $projection_result ) ) {
		return $projection_result;
	}
	$definition::register_hooks();

	$registered = true;
	return true;
}

/**
 * Attach the artist adapters to the Link Pages runtime.
 *
 * Link Pages loads its generic API with its plugin file, so it is available by
 * plugins_loaded priority 20. Its CPT registration remains its own init hook.
 * When it is missing or has no storage site, the adapters are skipped and an
 * admin notice is raised.
 *
 * @return true|WP_Error
 */
function extrachill_artist_platform_boot_link_pages_runtime() {
	$result = extrachill_artist_platform_register_link_page_adapters();
	if ( is_wp_error( $result ) ) {
		$GLOBALS['extrachill_artist_platform_link_pages_runtime_error'] = $result;
		add_action( 'admin_notices', 'extrachill_artist_platform_link_pages_runtime_notice' );
	}

	return $result;
}

/**
 * Display an explicit operator-facing error for a missing or incomplete runtime.
 *
 * @return void
 */
function extrachill_artist_platform_link_pages_runtime_notice() {
	$error = $GLOBALS['extrachill_artist_platform_link_pages_runtime_error'] ?? null;
	if ( ! is_wp_error( $error ) ) {
		return;
	}

	printf(
		'<div class="notice notice-error"><p>%s</p></div>',
		esc_html( $error->get_error_message() )
	);
}
