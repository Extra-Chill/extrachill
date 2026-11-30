<?php
/**
 * WordPress doubles for standalone `extrachill/ui` renderer tests.
 *
 * Records script module registration, enqueues, seeded state and processed
 * markup in $GLOBALS so tests can assert the store wiring.
 *
 * @package ExtraChill
 */

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.Security.EscapeOutput.OutputNotEscaped, Universal.Files.SeparateFunctionsFromOO.Mixed -- Standalone test doubles and failure reporting.

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}

$GLOBALS['ui_test_modules']   = array();
$GLOBALS['ui_test_enqueued']  = array();
$GLOBALS['ui_test_state']     = array();
$GLOBALS['ui_test_processed'] = array();
$GLOBALS['ui_test_context']   = array();
$GLOBALS['ui_test_actions']   = array();

/**
 * Hook double: records the callback per hook.
 *
 * @param string   $hook     Hook name.
 * @param callable $callback Callback.
 */
function add_action( $hook, $callback = null ) {
	$GLOBALS['ui_test_actions'][ $hook ][] = $callback;
}

/**
 * Filter double: returns the value.
 *
 * @param string $hook  Hook name.
 * @param mixed  $value Value.
 */
function apply_filters( $hook, $value ) {
	return $GLOBALS['ui_test_filters'][ $hook ] ?? $value;
}

/** Singular double. */
function is_singular() {
	return true;
}

/** Theme directory double. */
function get_template_directory() {
	return dirname( __DIR__, 2 );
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
 * State double: merges like core.
 *
 * @param string $store_namespace Store namespace.
 * @param array  $state           State.
 */
function wp_interactivity_state( $store_namespace, $state = array() ) {
	$GLOBALS['ui_test_state'][ $store_namespace ] = array_merge( $GLOBALS['ui_test_state'][ $store_namespace ] ?? array(), $state );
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
	return "data-wp-context='" . json_encode( $context, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . "'";
}

/**
 * Directive processing double: records the processed markup.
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
 * URL escaper double.
 *
 * @param string $url URL.
 */
function esc_url( $url ) {
	return htmlspecialchars( (string) $url, ENT_QUOTES, 'UTF-8' );
}

/**
 * Raw URL double.
 *
 * @param string $url URL.
 */
function esc_url_raw( $url ) {
	return (string) $url;
}

/**
 * Translation double.
 *
 * @param string $text Text.
 */
function __( $text ) {
	return $text;
}

/**
 * Escaped translation double.
 *
 * @param string $text Text.
 */
function esc_html__( $text ) {
	return esc_html( $text );
}

/**
 * Escaped attribute translation double.
 *
 * @param string $text Text.
 */
function esc_attr__( $text ) {
	return esc_attr( $text );
}

/**
 * Icon double.
 *
 * @param string $icon_id Icon id.
 */
function ec_icon( $icon_id ) {
	return '<svg class="ec-icon" aria-hidden="true"><use href="#' . esc_attr( $icon_id ) . '"></use></svg>';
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

/**
 * Decode the data-wp-context JSON of an opening tag.
 *
 * @param string $tag Opening tag.
 * @return array Context.
 */
function ui_test_context( $tag ) {
	if ( ! preg_match( "/data-wp-context='([^']*)'/", $tag, $match ) ) {
		return array();
	}
	return (array) json_decode( html_entity_decode( $match[1], ENT_QUOTES, 'UTF-8' ), true );
}

/**
 * Classes used in markup that the theme or shared components do not style.
 *
 * @param string $html    Markup.
 * @param array  $allowed Extra pinned hook classes.
 * @return string[] Unknown classes.
 */
function ui_test_unknown_classes( $html, array $allowed = array() ) {
	static $styles = null;
	if ( null === $styles ) {
		$root   = dirname( __DIR__, 2 );
		$styles = (string) file_get_contents( $root . '/style.css' ) . (string) file_get_contents( dirname( $root, 2 ) . '/packages/components/styles/components.scss' );
	}

	preg_match_all( '/\bclass="([^"]+)"/', $html, $matches );
	$classes = array_unique( preg_split( '/\s+/', implode( ' ', $matches[1] ), -1, PREG_SPLIT_NO_EMPTY ) );

	return array_values(
		array_filter(
			$classes,
			static function ( $css_class ) use ( $styles, $allowed ) {
				return ! in_array( $css_class, $allowed, true ) && ! preg_match( '/\.' . preg_quote( $css_class, '/' ) . '(?![\w-])/', $styles );
			}
		)
	);
}

require_once dirname( __DIR__, 2 ) . '/inc/components/ui.php';
