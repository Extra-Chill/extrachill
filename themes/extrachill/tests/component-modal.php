<?php
/**
 * Contract test for extrachill_ui_modal(), its trigger attributes and the
 * `extrachill/ui-modal` piece wiring.
 *
 * @package ExtraChill
 */

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.Security.EscapeOutput.OutputNotEscaped -- Standalone test doubles and failure reporting.

define( 'ABSPATH', __DIR__ . '/' );

/** Hook double. */
function add_action() {}

/**
 * Translation double.
 *
 * @param string $text Text.
 */
function __( $text ) {
	return $text;
}

/** Theme directory double. */
function get_template_directory() {
	return dirname( __DIR__ );
}

/** Theme URL double. */
function get_template_directory_uri() {
	return 'https://example.org/theme';
}

/**
 * Script module registration double.
 *
 * @param string $id   Module id.
 * @param string $src  Module URL.
 * @param array  $deps Dependencies.
 */
function wp_register_script_module( $id, $src, $deps = array() ) {
	$GLOBALS['ui_test_modules'][ $id ] = array( $src, $deps );
}

/**
 * Script module enqueue double.
 *
 * @param string $id Module id.
 */
function wp_enqueue_script_module( $id ) {
	$GLOBALS['ui_test_enqueued'][ $id ] = true;
}

/**
 * State double that merges like core.
 *
 * @param string $store_namespace Store namespace.
 * @param array  $state           State.
 */
function wp_interactivity_state( $store_namespace, $state = array() ) {
	$current                                      = $GLOBALS['ui_test_state'][ $store_namespace ] ?? array();
	$GLOBALS['ui_test_state'][ $store_namespace ] = array_replace_recursive( $current, $state );
	return $GLOBALS['ui_test_state'][ $store_namespace ];
}

/** Context double for derived state closures. */
function wp_interactivity_get_context() {
	return $GLOBALS['ui_test_context'];
}

/**
 * Context attribute double matching core's output shape.
 *
 * @param array $context Context.
 */
function wp_interactivity_data_wp_context( array $context ) {
	return "data-wp-context='" . json_encode( $context, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE ) . "'";
}

/**
 * Directive processing double: records the processed shell.
 *
 * @param string $html Markup.
 */
function wp_interactivity_process_directives( $html ) {
	$GLOBALS['ui_test_processed'][] = $html;
	return $html;
}

/**
 * Parse-args double.
 *
 * @param array $args     Arguments.
 * @param array $defaults Defaults.
 */
function wp_parse_args( $args, $defaults ) {
	return array_merge( $defaults, $args );
}

/**
 * Key sanitizer double.
 *
 * @param string $key Key.
 */
function sanitize_key( $key ) {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) );
}

/**
 * Class sanitizer double.
 *
 * @param string $value Class.
 */
function sanitize_html_class( $value ) {
	return preg_replace( '/[^A-Za-z0-9_-]/', '', $value );
}

/**
 * Attribute escaper double.
 *
 * @param string $value Value.
 */
function esc_attr( $value ) {
	return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' );
}

/**
 * HTML escaper double.
 *
 * @param string $value Value.
 */
function esc_html( $value ) {
	return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' );
}

/**
 * Report a failed contract assertion.
 *
 * @param bool   $condition Whether the contract holds.
 * @param string $message   Failure message.
 */
function ui_test_require( $condition, $message ) {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: $message\n" );
		exit( 1 );
	}
}

/**
 * Find the first element whose opening tag contains $needle.
 *
 * @param string $html   Markup.
 * @param string $needle Attribute snippet.
 * @return string Opening tag, or ''.
 */
function ui_test_tag( $html, $needle ) {
	return preg_match( '/<[a-z0-9]+\b[^>]*' . preg_quote( $needle, '/' ) . '[^>]*>/', $html, $match ) ? $match[0] : '';
}

require dirname( __DIR__ ) . '/inc/components/ui.php';
require dirname( __DIR__ ) . '/inc/components/ui-modal.php';

$html = extrachill_ui_modal(
	array(
		'id'                 => 'extrch-subscribe-modal',
		'title'              => 'Subscribe to "The Band" & friends',
		'describedby'        => 'extrch-subscribe-modal-description',
		'content'            => '<form data-wp-on--submit="extrachill-link-pages::actions.submitSubscribe"><input type="email" data-ec-test></form>',
		'close_label'        => 'Close subscribe dialog',
		'initial_focus'      => 'input[type="email"]',
		'content_attributes' => array(
			'data-bg-type' => 'color',
			'onclick'      => 'alert(1)',
			'class'        => 'nope',
		),
	)
);

// Piece wiring: its own module file, registered and enqueued on render.
ui_test_require( 'extrachill/ui-modal' === extrachill_ui_piece_module_id( 'modal' ), 'The modal piece module is extrachill/ui-modal.' );
ui_test_require(
	array( 'https://example.org/theme/assets/js/ui/modal.js', array( array( 'id' => '@wordpress/interactivity' ) ) ) === $GLOBALS['ui_test_modules']['extrachill/ui-modal'],
	'The piece is registered from assets/js/ui/modal.js and depends on @wordpress/interactivity.'
);
ui_test_require( file_exists( dirname( __DIR__ ) . '/assets/js/ui/modal.js' ), 'The modal piece module exists.' );
ui_test_require( array( 'extrachill/ui-modal' => true ) === $GLOBALS['ui_test_enqueued'], 'Rendering enqueues only the modal piece.' );
$state = $GLOBALS['ui_test_state']['extrachill/ui'] ?? array();
ui_test_require( isset( $state['isModalOpen'] ) && $state['isModalOpen'] instanceof Closure, 'Server derived state mirrors the client isModalOpen getter.' );
ui_test_require( array( 'open' => false ) === $state['modals']['extrch-subscribe-modal'], 'Rendering seeds the dialog closed in state.modals.' );

// Root: ARIA, closed first paint, directives and context.
$root = ui_test_tag( $html, 'role="dialog"' );
ui_test_require( str_starts_with( $html, '<div id="extrch-subscribe-modal" class="ec-modal" role="dialog" aria-modal="true" aria-labelledby="extrch-subscribe-modal-title" aria-describedby="extrch-subscribe-modal-description" hidden ' ), 'The root is a labelled, described modal dialog, hidden on first paint.' );
ui_test_require( str_contains( $root, 'data-wp-interactive="extrachill/ui"' ), 'The dialog is an extrachill/ui region.' );
ui_test_require( str_contains( $root, 'data-wp-bind--hidden="!state.isModalOpen"' ), 'Visibility binds to the open state.' );
ui_test_require( str_contains( $root, 'data-wp-init="callbacks.initModal"' ) && str_contains( $root, 'data-wp-watch="callbacks.syncModalFocus"' ), 'The dialog registers itself and manages focus.' );
ui_test_require( str_contains( $root, 'data-wp-on-document--keydown="actions.handleModalKeydown"' ), 'Escape and the focus trap listen on the document.' );
ui_test_require( str_contains( $root, "data-wp-context='{\"modalId\":\"extrch-subscribe-modal\",\"focusSelector\":\"input[type=\\u0022email\\u0022]\"}'" ), 'The context carries the id and initial focus selector.' );

// Structure, close controls and escaping.
ui_test_require( str_contains( $html, '<div class="ec-modal__backdrop" aria-hidden="true" data-wp-on--click="actions.closeModal"></div>' ), 'Backdrop clicks close the dialog.' );
ui_test_require( str_contains( $html, '<div class="ec-modal__content" data-bg-type="color">' ), 'Content attributes pass through; event handlers and class are dropped.' );
ui_test_require( str_contains( $html, '<h2 id="extrch-subscribe-modal-title">Subscribe to &quot;The Band&quot; &amp; friends</h2>' ), 'The default heading is escaped and labels the dialog.' );
ui_test_require( str_contains( $html, '<button type="button" data-modal-close aria-label="Close subscribe dialog" data-wp-on--click="actions.closeModal">&times;</button>' ), 'The close button has an accessible name and closes the dialog.' );
ui_test_require( str_contains( $html, '<div class="ec-modal__body"><form data-wp-on--submit="extrachill-link-pages::actions.submitSubscribe">' ), 'Body HTML is output as given.' );

// Caller HTML is kept out of directive processing.
$processed = end( $GLOBALS['ui_test_processed'] );
ui_test_require( str_contains( $processed, '<!--extrachill-ui-modal-body-->' ) && ! str_contains( $processed, 'data-ec-test' ), 'Body HTML is swapped in after directive processing.' );
ui_test_require( ! str_contains( $html, '<!--extrachill-ui-modal-' ), 'Every placeholder is replaced.' );

// Custom header, auto-open and Escape guard.
$html = extrachill_ui_modal(
	array(
		'id'            => 'new-topic-modal',
		'header'        => '<div class="ec-action-row"><h2 id="custom-title" data-wp-text="plugin::state.title"></h2></div>',
		'labelledby'    => 'custom-title',
		'auto_open'     => true,
		'escape_unless' => '.blocks-everywhere-editor-is-fullscreen',
		'class'         => 'is-composer',
	)
);
$root = ui_test_tag( $html, 'role="dialog"' );
ui_test_require( str_contains( $root, 'class="ec-modal is-composer"' ) && str_contains( $root, 'aria-labelledby="custom-title"' ) && ! str_contains( $root, 'aria-describedby' ), 'Root classes and labelledby follow the arguments.' );
ui_test_require( str_contains( $root, '"autoOpen":true' ) && str_contains( $root, '"escapeUnless":".blocks-everywhere-editor-is-fullscreen"' ), 'Auto-open and the Escape guard flow into context.' );
ui_test_require( ! str_contains( $root, 'focusSelector' ), 'Without initial_focus the client focuses the close button.' );
ui_test_require( str_contains( $html, '<div class="ec-modal__header"><div class="ec-action-row"><h2 id="custom-title" data-wp-text="plugin::state.title"></h2></div><button type="button" data-modal-close aria-label="Close dialog"' ), 'Header HTML replaces the default heading.' );
ui_test_require( str_contains( $root, ' hidden ' ), 'Auto-open dialogs still paint closed; the client opens them on hydration.' );
ui_test_require( '' === extrachill_ui_modal( array( 'title' => 'No id' ) ), 'A dialog without an id renders nothing.' );

// Trigger attributes.
$trigger = extrachill_ui_modal_trigger_attributes(
	'extrch-share-modal',
	array(
		'url'   => 'https://extrachill.link/band',
		'title' => 'The "Band"',
	)
);
ui_test_require( str_contains( $trigger, 'data-wp-interactive="extrachill/ui"' ) && str_contains( $trigger, 'data-wp-on--click="actions.openModal"' ), 'Triggers open their dialog through the store.' );
ui_test_require( str_contains( $trigger, 'aria-haspopup="dialog" aria-controls="extrch-share-modal"' ), 'Triggers announce and reference their dialog.' );
ui_test_require( str_contains( $trigger, '"modalId":"extrch-share-modal","modalPayload":{"url":"https:\/\/extrachill.link\/band","title":"The \u0022Band\u0022"}' ), 'Trigger payloads are carried in context.' );
ui_test_require( ! str_contains( extrachill_ui_modal_trigger_attributes( 'new-topic-modal' ), 'modalPayload' ), 'Payload is optional.' );
ui_test_require( '' === extrachill_ui_modal_trigger_attributes( '' ), 'A trigger needs a dialog id.' );

// Derived state agrees with the server-rendered markup.
$GLOBALS['ui_test_context'] = array( 'modalId' => 'extrch-subscribe-modal' );
ui_test_require( false === $state['isModalOpen'](), 'Seeded dialogs are closed.' );
wp_interactivity_state( 'extrachill/ui', array( 'modals' => array( 'extrch-subscribe-modal' => array( 'open' => true ) ) ) );
ui_test_require( true === $state['isModalOpen'](), 'Derived state follows state.modals.' );
$GLOBALS['ui_test_context'] = array();
ui_test_require( false === $state['isModalOpen'](), 'Elements without a modal id are never open.' );

// Every class the renderer emits is published by the shared component styles.
$styles = (string) file_get_contents( dirname( __DIR__, 3 ) . '/packages/components/styles/components.scss' );
preg_match_all( '/\bclass="([^"]+)"/', extrachill_ui_modal( array( 'id' => 'styles-check' ) ), $class_matches );
foreach ( array_unique( preg_split( '/\s+/', implode( ' ', $class_matches[1] ), -1, PREG_SPLIT_NO_EMPTY ) ) as $class ) {
	ui_test_require( (bool) preg_match( '/\.' . preg_quote( $class, '/' ) . '(?![\w-])/', $styles ), "Class $class must come from @extrachill/components styles." );
}

echo "extrachill_ui_modal() renders accessible, closed-on-first-paint dialogs wired to the extrachill/ui store.\n";
