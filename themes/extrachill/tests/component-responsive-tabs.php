<?php
/**
 * Contract test for extrachill_ui_tabs() and the `extrachill/ui` store wiring.
 *
 * @package ExtraChill
 */

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.Security.EscapeOutput.OutputNotEscaped -- Standalone test doubles and failure reporting.

define( 'ABSPATH', __DIR__ . '/' );

/** Hook double. */
function add_action() {}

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
	$GLOBALS['ui_test_enqueued'][] = $id;
}

/**
 * State double.
 *
 * @param string $store_namespace Store namespace.
 * @param array  $state           State.
 */
function wp_interactivity_state( $store_namespace, $state = array() ) {
	$GLOBALS['ui_test_state'][ $store_namespace ] = $state;
	return $state;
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
	return preg_match( '/<[a-z]+\b[^>]*' . preg_quote( $needle, '/' ) . '[^>]*>/', $html, $match ) ? $match[0] : '';
}

require dirname( __DIR__ ) . '/inc/components/ui.php';
require dirname( __DIR__ ) . '/inc/components/ui-tabs.php';

$tabs = array(
	array(
		'id'      => 'description',
		'label'   => 'Description',
		'content' => '<p>Pressed on <em>green</em> vinyl.</p>',
	),
	array(
		'id'       => 'reviews',
		'label'    => 'Reviews & "Ratings"',
		'callback' => static function ( $key, $tab ) {
			echo '<p data-wp-text="state.untouched">Callback ' . esc_html( $key ) . ' ' . esc_html( $tab['title'] ) . '</p>';
		},
		'args'     => array( 'reviews', array( 'title' => 'Reviews' ) ),
	),
	array( 'label' => 'No id is skipped' ),
);

$html = extrachill_ui_tabs( $tabs, array( 'label' => 'Product information' ) );

// Store wiring.
ui_test_require( 'extrachill/ui' === EXTRACHILL_UI_STORE, 'The store is named after the generic UI layer.' );
ui_test_require( array( 'extrachill/ui' ) === $GLOBALS['ui_test_enqueued'], 'Rendering enqueues the extrachill/ui module.' );
ui_test_require(
	array( 'https://example.org/theme/assets/js/ui.js', array( array( 'id' => '@wordpress/interactivity' ) ) ) === $GLOBALS['ui_test_modules']['extrachill/ui'],
	'The module is registered from assets/js/ui.js and depends on @wordpress/interactivity.'
);
ui_test_require( file_exists( dirname( __DIR__ ) . '/assets/js/ui.js' ), 'The store module exists.' );
$state = $GLOBALS['ui_test_state']['extrachill/ui'] ?? array();
ui_test_require( array( 'isTabActive', 'isPanelOpen', 'tabIndex', 'accordionArrow' ) === array_keys( $state ), 'Server derived state mirrors the client getters.' );

// Root, directives and context.
$root = ui_test_tag( $html, 'data-wp-interactive="extrachill/ui"' );
ui_test_require( str_starts_with( $html, $root ) && str_contains( $root, 'class="ec-responsive-tabs"' ), 'The root is the interactive ec-responsive-tabs element.' );
ui_test_require( str_contains( $root, 'data-wp-init="callbacks.syncFromHash"' ) && str_contains( $root, 'data-wp-on-window--hashchange="callbacks.syncFromHash"' ), 'The root syncs deep links from the hash.' );
ui_test_require( str_contains( $root, '"activeTab":"description"' ) && str_contains( $root, '"expanded":true' ) && str_contains( $root, '"tabs":["description","reviews"]' ) && str_contains( $root, '"idPrefix":"tab-"' ) && str_contains( $root, '"deepLink":true' ), 'The root context carries the initial state.' );
ui_test_require( str_contains( $html, '<div class="ec-tabs__tabs" role="tablist" aria-label="Product information">' ), 'The tablist has its role and accessible name.' );

// Desktop tabs: ARIA and initial active state.
$first_tab  = ui_test_tag( $html, 'id="tab-description-tab"' );
$second_tab = ui_test_tag( $html, 'id="tab-reviews-tab"' );
foreach ( array( $first_tab, $second_tab ) as $tab ) {
	ui_test_require( str_contains( $tab, 'role="tab"' ) && str_contains( $tab, 'data-wp-on--click="actions.selectTab"' ) && str_contains( $tab, 'data-wp-on--keydown="actions.handleTabKeydown"' ), 'Tabs wire click and keyboard actions.' );
	ui_test_require( str_contains( $tab, 'data-wp-class--is-active="state.isTabActive"' ) && str_contains( $tab, 'data-wp-bind--aria-selected="state.isTabActive"' ) && str_contains( $tab, 'data-wp-bind--tabindex="state.tabIndex"' ), 'Tabs bind active class, aria-selected and roving tabindex.' );
}
ui_test_require( str_contains( $first_tab, 'class="ec-tabs__tab is-active"' ) && str_contains( $first_tab, 'aria-selected="true"' ) && str_contains( $first_tab, 'tabindex="0"' ) && str_contains( $first_tab, 'aria-controls="tab-description"' ), 'The first tab is server-rendered active.' );
ui_test_require( str_contains( $second_tab, 'class="ec-tabs__tab"' ) && str_contains( $second_tab, 'aria-selected="false"' ) && str_contains( $second_tab, 'tabindex="-1"' ), 'Other tabs are server-rendered inactive.' );
ui_test_require( str_contains( $html, '>Reviews &amp; &quot;Ratings&quot;</button>' ), 'Labels are escaped.' );

// Accordion items and panels.
$first_trigger  = ui_test_tag( $html, 'id="tab-description-trigger"' );
$second_trigger = ui_test_tag( $html, 'id="tab-reviews-trigger"' );
ui_test_require( str_contains( $first_trigger, 'class="ec-responsive-tabs__trigger is-active"' ) && str_contains( $first_trigger, 'aria-expanded="true"' ), 'The first accordion item is server-rendered open.' );
ui_test_require( str_contains( $second_trigger, 'aria-expanded="false"' ) && str_contains( $second_trigger, 'data-wp-on--click="actions.toggleAccordion"' ) && str_contains( $second_trigger, 'data-wp-bind--aria-expanded="state.isPanelOpen"' ), 'Accordion triggers toggle and bind aria-expanded.' );
ui_test_require( str_contains( $html, '<div class="ec-responsive-tabs__item is-active" data-wp-context=\'{"tabId":"description"}\' data-wp-class--is-active="state.isTabActive">' ), 'The active accordion item carries its tab context.' );
ui_test_require( str_contains( $html, 'data-wp-text="state.accordionArrow">▲</span>' ) && str_contains( $html, 'data-wp-text="state.accordionArrow">▼</span>' ), 'Accordion arrows reflect the open item.' );
ui_test_require( str_contains( $html, '<div class="ec-responsive-tabs__panel" id="tab-description" role="tabpanel" aria-labelledby="tab-description-tab" tabindex="0"><p>Pressed on <em>green</em> vinyl.</p></div>' ), 'Content panels render once with tabpanel semantics.' );
ui_test_require( str_contains( $html, 'id="tab-reviews" role="tabpanel"' ) && str_contains( $html, '<p data-wp-text="state.untouched">Callback reviews Reviews</p>' ), 'Callback panels receive their args.' );
ui_test_require( 1 === substr_count( $html, 'Pressed on' ), 'Panel content is not duplicated between layouts.' );

// Directive processing runs on the shell, before panel content is swapped in.
$processed = $GLOBALS['ui_test_processed'][0];
ui_test_require( str_contains( $processed, '<!--extrachill-ui-tab-panel:reviews-->' ) && ! str_contains( $processed, 'Callback reviews' ), 'Panel HTML is kept out of directive processing.' );
ui_test_require( ! str_contains( $html, '<!--extrachill-ui-tab-panel:' ), 'Every panel placeholder is replaced.' );

// Requested tab and options.
$html = extrachill_ui_tabs(
	$tabs,
	array(
		'active'    => 'reviews',
		'id_prefix' => 'artist-section-',
		'deep_link' => false,
		'class'     => 'ec-responsive-tabs--inner-narrow',
	)
);
ui_test_require( str_contains( ui_test_tag( $html, 'id="artist-section-reviews-tab"' ), 'aria-selected="true"' ) && str_contains( ui_test_tag( $html, 'id="artist-section-description-tab"' ), 'aria-selected="false"' ), 'The requested tab is server-rendered active.' );
ui_test_require( str_contains( $html, '"activeTab":"reviews"' ) && str_contains( $html, '"deepLink":false' ) && str_contains( $html, 'class="ec-responsive-tabs ec-responsive-tabs--inner-narrow"' ), 'Options flow into context and root classes.' );
ui_test_require( str_contains( extrachill_ui_tabs( $tabs, array( 'active' => 'missing' ) ), '"activeTab":"description"' ), 'An unknown active tab falls back to the first tab.' );
ui_test_require( '' === extrachill_ui_tabs( array() ) && '' === extrachill_ui_tabs( array( array( 'id' => '' ) ) ), 'No renderable tabs renders nothing.' );

// Derived state closures agree with the server-rendered markup.
$GLOBALS['ui_test_context'] = array(
	'activeTab' => 'reviews',
	'expanded'  => true,
	'tabId'     => 'reviews',
);
ui_test_require( true === $state['isTabActive']() && true === $state['isPanelOpen']() && '0' === $state['tabIndex']() && '▲' === $state['accordionArrow'](), 'Derived state marks the active tab open.' );
$GLOBALS['ui_test_context']['expanded'] = false;
ui_test_require( true === $state['isTabActive']() && false === $state['isPanelOpen']() && '▼' === $state['accordionArrow'](), 'A collapsed accordion keeps the tab selected.' );
$GLOBALS['ui_test_context']['tabId'] = 'description';
ui_test_require( false === $state['isTabActive']() && '-1' === $state['tabIndex'](), 'Derived state marks other tabs inactive.' );

// Every class the helper emits is published by the shared component styles.
$styles = (string) file_get_contents( dirname( __DIR__, 3 ) . '/packages/components/styles/components.scss' );
preg_match_all( '/\bclass="([^"]+)"/', $html, $class_matches );
$classes = array_unique( preg_split( '/\s+/', implode( ' ', $class_matches[1] ), -1, PREG_SPLIT_NO_EMPTY ) );
foreach ( $classes as $class ) {
	if ( 'is-active' === $class ) {
		continue;
	}
	ui_test_require( (bool) preg_match( '/\.' . preg_quote( $class, '/' ) . '(?![\w-])/', $styles ), "Class $class must come from @extrachill/components styles." );
}

echo "extrachill_ui_tabs() renders accessible, server-rendered tabs wired to the extrachill/ui store.\n";
