<?php
/** Stored redirects do not depend on registration of the retired content model. */
defined( 'ABSPATH' ) || exit;

function extrachill_docs_redirect_target( string $path ): int {
	$map = get_option( 'extrachill_docs_legacy_redirects', array() );
	return (int) ( $map[ '/' . trim( $path, '/' ) . '/' ] ?? 0 );
}

function extrachill_docs_redirect_legacy_path(): void {
	$path = wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ?? '/' ), PHP_URL_PATH );
	$id   = extrachill_docs_redirect_target( (string) $path );
	if ( ! $id || 'publish' !== get_post_status( $id ) ) {
		return;
	}
	$url = get_permalink( $id );
	if ( ! $url || rtrim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' ) === rtrim( (string) $path, '/' ) ) {
		return;
	}
	wp_safe_redirect( $url, 301 );
	exit;
}
add_action( 'template_redirect', 'extrachill_docs_redirect_legacy_path', 1 );

/** Bump whenever the plugin's effect on the stored rewrite rules changes. */
const EXTRACHILL_DOCS_REWRITE_VERSION = '1';

/** Option holding the rewrite version the stored rules were last built with. */
const EXTRACHILL_DOCS_REWRITE_VERSION_OPTION = 'extrachill_docs_rewrite_version';

/*
 * Core's search/(.+)/?$ rule matches before the page rules, so it hijacks
 * child pages of the "search" page. Site search uses ?s= and needs no rules.
 */
add_filter( 'search_rewrite_rules', '__return_empty_array' );

/**
 * Rebuild the stored rewrite rules once per rewrite version.
 *
 * Runs on wp_loaded, when every rule is registered and core flushes
 * immediately, so the version is only recorded after the rebuild.
 */
function extrachill_docs_maybe_flush_rewrite_rules(): void {
	if ( EXTRACHILL_DOCS_REWRITE_VERSION === (string) get_option( EXTRACHILL_DOCS_REWRITE_VERSION_OPTION, '' ) ) {
		return;
	}
	flush_rewrite_rules( false );
	update_option( EXTRACHILL_DOCS_REWRITE_VERSION_OPTION, EXTRACHILL_DOCS_REWRITE_VERSION );
}
add_action( 'wp_loaded', 'extrachill_docs_maybe_flush_rewrite_rules' );
