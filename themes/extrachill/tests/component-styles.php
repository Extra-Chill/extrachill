<?php
/**
 * Check the shared stylesheet's enqueue and published class contract.
 *
 * @package ExtraChill
 */

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone test doubles and failure reporting.

/**
 * Hook double: retain frontend registrations.
 *
 * @param string $hook     Hook name.
 * @param string $callback Callback name.
 * @param int    $priority Hook priority.
 */
function add_action( $hook, $callback, $priority = 10 ) {
	$GLOBALS['component_test_hooks'][ $hook ][ $priority ][] = $callback;
}

/** Filter double. */
function add_filter() {}

/** Theme directory double. */
function get_template_directory() {
	return dirname( __DIR__ );
}

/** Theme URL double. */
function get_template_directory_uri() {
	return 'https://example.org/theme';
}

/**
 * Enqueue double: retain asset metadata.
 *
 * @param string   $handle       Asset handle.
 * @param string   $url          Asset URL.
 * @param string[] $dependencies Dependency handles.
 * @param string   $version      Cache version.
 */
function wp_enqueue_style( $handle, $url, $dependencies, $version ) {
	$GLOBALS['component_test_styles'][ $handle ] = array( $url, $dependencies, $version );
}

/**
 * Report a failed contract assertion.
 *
 * @param bool   $condition Whether the contract holds.
 * @param string $message   Failure message.
 */
function component_test_require( $condition, $message ) {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: $message\n" );
		exit( 1 );
	}
}

require dirname( __DIR__ ) . '/inc/core/assets.php';

$callback = 'extrachill_enqueue_component_styles';
component_test_require(
	in_array( $callback, $GLOBALS['component_test_hooks']['wp_enqueue_scripts'][6] ?? array(), true ),
	'The component stylesheet must be wired to the frontend after the root tokens.'
);
$callback();

$relative_path = '/assets/css/components.css';
$asset_path    = dirname( __DIR__ ) . $relative_path;
$asset         = $GLOBALS['component_test_styles']['extrachill-components'] ?? null;
$reference     = file_get_contents( dirname( __DIR__ ) . '/design-system.html' );
$selectors     = array(
	'ec-modal',
	'ec-modal__backdrop',
	'ec-modal__content',
	'ec-modal__header',
	'ec-modal__body',
	'ec-badge',
	'ec-inline-status',
	'ec-action-row',
	'ec-field-group',
	'ec-data-table',
	'ec-data-table__empty',
	'ec-pagination',
);

component_test_require( str_contains( $reference, 'href="assets/css/components.css"' ), 'The design system must load the same stylesheet.' );
foreach ( $selectors as $selector ) {
	component_test_require( str_contains( $reference, "<code>.$selector</code>" ), "The design system must list .$selector." );
}

// The modal renderer may only emit published modal classes.
preg_match_all( '/ec-modal[\w-]*/', (string) file_get_contents( dirname( __DIR__ ) . '/inc/components/ui-modal.php' ), $modal_classes );
$modal_classes = array_values( array_unique( $modal_classes[0] ) );
component_test_require( in_array( 'ec-modal__content', $modal_classes, true ), 'extrachill_ui_modal() must render the shared ec-modal markup.' );
foreach ( $modal_classes as $modal_class ) {
	component_test_require( in_array( $modal_class, $selectors, true ), "extrachill_ui_modal() must only emit published classes; .$modal_class is not in the contract." );
}

if ( ! is_file( $asset_path ) ) {
	component_test_require( null === $asset, 'Do not enqueue a missing asset in an unbuilt checkout.' );
	echo "Component reference and unbuilt asset guard passed. Run the theme build to test the packaged stylesheet.\n";
	return;
}

component_test_require(
	array( get_template_directory_uri() . $relative_path, array( 'extrachill-root' ), (string) filemtime( $asset_path ) ) === $asset,
	'The enqueued component stylesheet must use the shipped path, root dependency and file version.'
);
$css = file_get_contents( $asset_path );
foreach ( $selectors as $selector ) {
	component_test_require( 1 === preg_match( '/\\.' . $selector . '(?![\\w-])/', $css ), "The shipped stylesheet must define .$selector." );
}
component_test_require( 1 === preg_match( '/\.ec-modal\[hidden\]\s*\{\s*display:\s*none\s*;/', $css ), 'The shared CSS must keep closed PHP modals hidden.' );
component_test_require( str_contains( $css, '.ec-responsive-tabs:not(.ec-responsive-tabs--mobile):not(.ec-responsive-tabs--desktop)' ), 'The shared CSS must lay out server-rendered extrachill_ui_tabs() markup.' );

echo "Shared component asset and design-system contract passed.\n";
