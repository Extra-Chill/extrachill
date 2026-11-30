<?php
/**
 * Events Interactivity store (`extrachill/events`).
 *
 * Events business logic that needs client behavior (digest offers, the guest
 * digest signup form, entity subscription toggles) lives in one events-owned
 * Interactivity API store.
 * Generic UI belongs in the theme's `extrachill/ui` store instead.
 *
 * Every piece is its own script module at
 * `assets/js/interactivity/<piece>.js` that calls
 * `store( 'extrachill/events', { ... } )`; stores with the same namespace
 * merge, so pieces never edit each other's files. A renderer enqueues only
 * the piece it prints, prints its state as `data-wp-context`, and passes its
 * markup through extrachill_events_interactivity_render() so the first paint
 * is fully server-rendered.
 *
 * @package ExtraChillEvents
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'EXTRACHILL_EVENTS_STORE' ) ) {
	define( 'EXTRACHILL_EVENTS_STORE', 'extrachill/events' );
}

/**
 * Script module id for an events store piece.
 *
 * @param string $piece Piece name, e.g. `digest-offer`.
 * @return string Module id.
 */
function extrachill_events_interactivity_module_id( string $piece ): string {
	return 'extrachill-events/' . preg_replace( '/[^a-z0-9-]/', '', strtolower( $piece ) );
}

/**
 * Register (idempotently) and enqueue one events store piece.
 *
 * @param string                           $piece        Piece name; the module lives at
 *                                                       assets/js/interactivity/<piece>.js.
 * @param array<int, array{id: string, import?: string}> $dependencies Extra script module dependencies, e.g.
 *                                                       `array( 'id' => '@wordpress/interactivity-router', 'import' => 'dynamic' )`.
 */
function extrachill_events_interactivity_enqueue( string $piece, array $dependencies = array() ): void {
	if ( ! function_exists( 'wp_register_script_module' ) || ! function_exists( 'wp_enqueue_script_module' ) || ! defined( 'EXTRACHILL_EVENTS_PLUGIN_URL' ) ) {
		return;
	}

	$id      = extrachill_events_interactivity_module_id( $piece );
	$file    = substr( $id, strlen( 'extrachill-events/' ) ) . '.js';
	$path    = dirname( __DIR__, 2 ) . '/assets/js/interactivity/' . $file;
	$version = file_exists( $path ) ? (string) filemtime( $path ) : ( defined( 'EXTRACHILL_EVENTS_VERSION' ) ? EXTRACHILL_EVENTS_VERSION : false );

	wp_register_script_module(
		$id,
		EXTRACHILL_EVENTS_PLUGIN_URL . 'assets/js/interactivity/' . $file,
		array_merge( array( array( 'id' => '@wordpress/interactivity' ) ), $dependencies ),
		$version
	);
	wp_enqueue_script_module( $id );
}

/**
 * `data-wp-context` attribute for a piece's server-rendered state.
 *
 * @param array<string, mixed> $context Context.
 * @return string Attribute markup.
 */
function extrachill_events_interactivity_context( array $context ): string {
	if ( function_exists( 'wp_interactivity_data_wp_context' ) ) {
		return wp_interactivity_data_wp_context( $context );
	}

	// Same shape as core, for runtimes without the Interactivity API.
	$json = json_encode( $context, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Mirrors core's encoding flags exactly.
	return "data-wp-context='" . ( false === $json ? '{}' : $json ) . "'";
}

/**
 * Process Interactivity directives on classic-template markup.
 *
 * @param string $html Markup containing a `data-wp-interactive` root.
 * @return string Server-rendered markup.
 */
function extrachill_events_interactivity_render( string $html ): string {
	return function_exists( 'wp_interactivity_process_directives' ) ? wp_interactivity_process_directives( $html ) : $html;
}
