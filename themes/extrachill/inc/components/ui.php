<?php
/**
 * Extra Chill UI Interactivity store (`extrachill/ui`).
 *
 * The theme owns one generic Interactivity API store for server-rendered UI
 * pieces (tabs today; disclosure, modal and dropdown later). The store is a
 * script module that imports `@wordpress/interactivity` from core, and it is
 * only enqueued when a renderer such as extrachill_ui_tabs() prints markup
 * that needs it.
 *
 * @package ExtraChill
 * @since 2.26.0
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'EXTRACHILL_UI_STORE' ) ) {
	define( 'EXTRACHILL_UI_STORE', 'extrachill/ui' );
}

/**
 * Register the `extrachill/ui` script module.
 *
 * Registration is idempotent, so renderers can call it before enqueueing even
 * when they run ahead of the `init` hook.
 */
function extrachill_ui_register_script_module() {
	$path = get_template_directory() . '/assets/js/ui.js';

	wp_register_script_module(
		EXTRACHILL_UI_STORE,
		get_template_directory_uri() . '/assets/js/ui.js',
		array( array( 'id' => '@wordpress/interactivity' ) ),
		file_exists( $path ) ? (string) filemtime( $path ) : false
	);
}
add_action( 'init', 'extrachill_ui_register_script_module' );

/**
 * Script module id of a store piece.
 *
 * @param string $piece Piece name, e.g. 'modal'.
 * @return string Module id, e.g. 'extrachill/ui-modal'.
 */
function extrachill_ui_piece_module_id( $piece ) {
	return EXTRACHILL_UI_STORE . '-' . sanitize_key( (string) $piece );
}

/**
 * Register a store piece: `assets/js/ui/<piece>.js`, a script module that
 * calls store( 'extrachill/ui', ... ) so it merges into the shared store.
 *
 * Idempotent, like extrachill_ui_register_script_module().
 *
 * @param string $piece Piece name.
 */
function extrachill_ui_register_piece( $piece ) {
	$file = 'assets/js/ui/' . sanitize_key( (string) $piece ) . '.js';
	$path = get_template_directory() . '/' . $file;

	wp_register_script_module(
		extrachill_ui_piece_module_id( $piece ),
		get_template_directory_uri() . '/' . $file,
		array( array( 'id' => '@wordpress/interactivity' ) ),
		file_exists( $path ) ? (string) filemtime( $path ) : false
	);
}

/**
 * Enqueue a store piece's script module. Pieces seed their own derived state.
 *
 * @param string $piece Piece name.
 */
function extrachill_ui_enqueue_piece( $piece ) {
	extrachill_ui_register_piece( $piece );
	wp_enqueue_script_module( extrachill_ui_piece_module_id( $piece ) );
}

/**
 * Server-side derived state mirroring the store's client getters.
 *
 * wp_interactivity_process_directives() evaluates these closures against the
 * current directive context, so the first paint matches what the client store
 * computes after hydration.
 *
 * @return array<string, Closure> Derived state keyed by state path.
 */
function extrachill_ui_derived_state() {
	$is_tab_active = static function () {
		$context = wp_interactivity_get_context( EXTRACHILL_UI_STORE );
		return isset( $context['tabId'], $context['activeTab'] ) && $context['activeTab'] === $context['tabId'];
	};
	$is_panel_open = static function () use ( $is_tab_active ) {
		$context = wp_interactivity_get_context( EXTRACHILL_UI_STORE );
		return $is_tab_active() && ! empty( $context['expanded'] );
	};

	return array(
		'isTabActive'    => $is_tab_active,
		'isPanelOpen'    => $is_panel_open,
		'tabIndex'       => static function () use ( $is_tab_active ) {
			return $is_tab_active() ? '0' : '-1';
		},
		'accordionArrow' => static function () use ( $is_panel_open ) {
			return $is_panel_open() ? '▲' : '▼';
		},
	);
}

/**
 * Enqueue the store and seed its server state for this request.
 */
function extrachill_ui_enqueue() {
	static $seeded = false;

	extrachill_ui_register_script_module();
	wp_enqueue_script_module( EXTRACHILL_UI_STORE );

	if ( ! $seeded ) {
		wp_interactivity_state( EXTRACHILL_UI_STORE, extrachill_ui_derived_state() );
		$seeded = true;
	}
}
