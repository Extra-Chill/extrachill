<?php
/**
 * Server-rendered mini dropdown for the `extrachill/ui` store.
 *
 * Emits the `ec-mini-dropdown` markup styled in style.css with Interactivity
 * API directives. The menu is closed on first paint; the `dropdown` piece
 * (assets/js/ui/dropdown.js) opens it from the toggle, closes it on any click
 * outside the toggle (including a menu pick or another dropdown's toggle) and
 * on Escape, returning focus to the toggle.
 *
 * @package ExtraChill
 * @since 2.26.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Render a mini dropdown.
 *
 * @param array $args {
 *     Rendering options.
 *
 *     @type string $toggle            Required. Toggle button inner HTML, output
 *                                     as given (the caller escapes it).
 *     @type array  $items             Menu item inner HTML strings, each wrapped
 *                                     in `<li role="menuitem">` (the caller
 *                                     escapes them).
 *     @type string $tag               Wrapper element: 'div' or 'span'. Default 'div'.
 *     @type string $class             Extra wrapper classes. Default ''.
 *     @type string $toggle_class      Extra toggle classes. Default ''.
 *     @type string $toggle_action     Toggle click action. Default 'actions.toggleDropdown'.
 *     @type array  $context           Extra context merged into `{ open: false }`.
 *     @type array  $attributes        Extra wrapper attributes (name => value).
 *     @type array  $toggle_attributes Extra toggle attributes (name => value).
 * }
 * @return string Dropdown HTML, or '' without a toggle or items.
 */
function extrachill_ui_dropdown( array $args ) {
	$args = wp_parse_args(
		$args,
		array(
			'toggle'            => '',
			'items'             => array(),
			'tag'               => 'div',
			'class'             => '',
			'toggle_class'      => '',
			'toggle_action'     => 'actions.toggleDropdown',
			'context'           => array(),
			'attributes'        => array(),
			'toggle_attributes' => array(),
		)
	);

	$items = array_filter(
		array_map( 'strval', (array) $args['items'] ),
		static function ( $item ) {
			return '' !== $item;
		}
	);
	if ( '' === (string) $args['toggle'] || empty( $items ) ) {
		return '';
	}

	extrachill_ui_enqueue_piece( 'dropdown' );

	$tag     = 'span' === $args['tag'] ? 'span' : 'div';
	$context = array_merge( (array) $args['context'], array( 'open' => false ) );
	$menu    = '';
	foreach ( $items as $item ) {
		$menu .= '<li role="menuitem">' . $item . '</li>';
	}

	$html = sprintf(
		'<%1$s class="%2$s" aria-expanded="false"%3$s data-wp-interactive="%4$s" %5$s data-wp-bind--aria-expanded="context.open"><button type="button" class="%6$s" aria-haspopup="true" aria-expanded="false"%7$s data-wp-bind--aria-expanded="context.open" data-wp-on--click="%8$s" data-wp-on-document--click="actions.closeDropdownOnOutsideClick" data-wp-on-document--keydown="actions.closeDropdownOnEscape">%9$s</button><ul class="ec-mini-dropdown-menu" role="menu">%10$s</ul></%1$s>',
		$tag,
		esc_attr( trim( 'ec-mini-dropdown ' . (string) $args['class'] ) ),
		extrachill_ui_dropdown_attributes( (array) $args['attributes'] ),
		esc_attr( EXTRACHILL_UI_STORE ),
		wp_interactivity_data_wp_context( $context ),
		esc_attr( trim( 'ec-mini-dropdown-toggle ' . (string) $args['toggle_class'] ) ),
		extrachill_ui_dropdown_attributes( (array) $args['toggle_attributes'] ),
		esc_attr( (string) $args['toggle_action'] ),
		(string) $args['toggle'],
		$menu
	);

	return wp_interactivity_process_directives( $html );
}

/**
 * Build an escaped attribute string, skipping invalid names.
 *
 * @param array $attributes Attribute values keyed by name.
 * @return string Attributes with a leading space each.
 */
function extrachill_ui_dropdown_attributes( array $attributes ) {
	$html = '';
	foreach ( $attributes as $name => $value ) {
		$name = strtolower( (string) $name );
		if ( ! preg_match( '/^[a-z][a-z0-9_.:-]*$/', $name ) ) {
			continue;
		}
		$html .= sprintf( ' %s="%s"', $name, esc_attr( (string) $value ) );
	}

	return $html;
}
