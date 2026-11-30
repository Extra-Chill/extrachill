<?php
/**
 * Server-rendered modal dialog for the `extrachill/ui` store.
 *
 * Emits the `ec-modal` markup from `@extrachill/components` with Interactivity
 * API directives. The `extrachill/ui-modal` script module (assets/js/ui/modal.js)
 * owns the mechanics every modal shares: open from a trigger, close from the
 * close button, the backdrop or Escape, a Tab focus trap, initial focus, focus
 * return to the trigger and body scroll locking. Business behavior (sharing,
 * subscribing, posting) stays with the plugin that renders the dialog body.
 *
 * Modals are keyed by DOM id in `state.modals`, so a trigger anywhere on the
 * page opens a dialog rendered anywhere else (for example in the footer).
 *
 * @package ExtraChill
 * @since 2.26.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Server-side derived state mirroring the modal piece's client getters.
 *
 * @return array<string, Closure> Derived state keyed by state path.
 */
function extrachill_ui_modal_derived_state() {
	return array(
		'isModalOpen' => static function () {
			$context = wp_interactivity_get_context( EXTRACHILL_UI_STORE );
			$state   = wp_interactivity_state( EXTRACHILL_UI_STORE );
			$id      = isset( $context['modalId'] ) ? (string) $context['modalId'] : '';

			return '' !== $id && ! empty( $state['modals'][ $id ]['open'] );
		},
	);
}

/**
 * Enqueue the modal piece and seed its derived state.
 *
 * Callers that render a modal late (for example on `wp_footer`, after script
 * modules print) must call this from `wp_enqueue_scripts` instead.
 */
function extrachill_ui_modal_enqueue() {
	static $seeded = false;

	extrachill_ui_enqueue_piece( 'modal' );

	if ( ! $seeded ) {
		wp_interactivity_state( EXTRACHILL_UI_STORE, extrachill_ui_modal_derived_state() );
		$seeded = true;
	}
}

/**
 * Attributes that make an element open a modal.
 *
 * Print them inside the trigger's opening tag. Links keep their `href` as a
 * no-JS fallback; the open action prevents the navigation.
 *
 * @param string $modal_id Dialog DOM id.
 * @param array  $payload  Optional JSON-safe data the dialog's owner reads from
 *                         `state.modals[ id ].payload` (for example a share URL).
 * @return string Attribute string (escaped).
 */
function extrachill_ui_modal_trigger_attributes( $modal_id, array $payload = array() ) {
	$modal_id = sanitize_html_class( (string) $modal_id );
	if ( '' === $modal_id ) {
		return '';
	}

	extrachill_ui_modal_enqueue();

	$context = array( 'modalId' => $modal_id );
	if ( ! empty( $payload ) ) {
		$context['modalPayload'] = $payload;
	}

	return sprintf(
		'data-wp-interactive="%1$s" %2$s data-wp-on--click="actions.openModal" aria-haspopup="dialog" aria-controls="%3$s"',
		esc_attr( EXTRACHILL_UI_STORE ),
		wp_interactivity_data_wp_context( $context ),
		esc_attr( $modal_id )
	);
}

/**
 * Render a modal dialog, closed on first paint.
 *
 * @param array $args {
 *     Rendering options.
 *
 *     @type string $id                 Required. Dialog DOM id.
 *     @type string $title              Plain-text heading (escaped), printed as
 *                                      `<h2 id="{labelledby}">`. Default ''.
 *     @type string $header             Header HTML replacing the default heading,
 *                                      output as given. It must contain the
 *                                      element `labelledby` points at.
 *     @type string $labelledby         Id of the dialog's name. Default '{id}-title'.
 *     @type string $describedby        Id of the dialog's description. Default ''.
 *     @type string $content            Body HTML, output as given (the caller
 *                                      escapes it). Default ''.
 *     @type string $close_label        Accessible name of the close button.
 *     @type string $initial_focus      Selector focused on open. Falls back to the
 *                                      close button. Default '[data-modal-close]'.
 *     @type bool   $auto_open          Open on hydration. Default false.
 *     @type string $escape_unless      Selector matched against the document
 *                                      element; while it matches, Escape is left
 *                                      to the page (for example a fullscreen
 *                                      editor). Default ''.
 *     @type array  $content_attributes Extra attributes for `.ec-modal__content`.
 *     @type string $class              Extra classes for the root. Default ''.
 * }
 * @return string Dialog HTML, or '' without an id.
 */
function extrachill_ui_modal( array $args ) {
	$args = wp_parse_args(
		$args,
		array(
			'id'                 => '',
			'title'              => '',
			'header'             => null,
			'labelledby'         => '',
			'describedby'        => '',
			'content'            => '',
			'close_label'        => __( 'Close dialog', 'extrachill' ),
			'initial_focus'      => '',
			'auto_open'          => false,
			'escape_unless'      => '',
			'content_attributes' => array(),
			'class'              => '',
		)
	);

	$id = sanitize_html_class( (string) $args['id'] );
	if ( '' === $id ) {
		return '';
	}

	extrachill_ui_modal_enqueue();
	wp_interactivity_state( EXTRACHILL_UI_STORE, array( 'modals' => array( $id => array( 'open' => false ) ) ) );

	$labelledby = '' !== (string) $args['labelledby'] ? sanitize_html_class( (string) $args['labelledby'] ) : $id . '-title';
	$header     = null === $args['header']
		? sprintf( '<h2 id="%1$s">%2$s</h2>', esc_attr( $labelledby ), esc_html( (string) $args['title'] ) )
		: (string) $args['header'];

	$context = array( 'modalId' => $id );
	if ( '' !== (string) $args['initial_focus'] ) {
		$context['focusSelector'] = (string) $args['initial_focus'];
	}
	if ( $args['auto_open'] ) {
		$context['autoOpen'] = true;
	}
	if ( '' !== (string) $args['escape_unless'] ) {
		$context['escapeUnless'] = (string) $args['escape_unless'];
	}

	$described = '' !== (string) $args['describedby'] ? sprintf( ' aria-describedby="%s"', esc_attr( (string) $args['describedby'] ) ) : '';

	$content_attributes = '';
	foreach ( (array) $args['content_attributes'] as $name => $value ) {
		$name = strtolower( (string) preg_replace( '/[^a-zA-Z0-9_:-]/', '', (string) $name ) );
		if ( '' === $name || 'class' === $name || str_starts_with( $name, 'on' ) || str_starts_with( $name, 'data-wp-' ) ) {
			continue;
		}
		$content_attributes .= sprintf( ' %1$s="%2$s"', esc_attr( $name ), esc_attr( (string) $value ) );
	}

	$placeholders = array(
		'<!--extrachill-ui-modal-header-->' => $header,
		'<!--extrachill-ui-modal-body-->'   => (string) $args['content'],
	);

	$html = sprintf(
		'<div id="%1$s" class="%2$s" role="dialog" aria-modal="true" aria-labelledby="%3$s"%4$s hidden data-wp-interactive="%5$s" %6$s data-wp-bind--hidden="!state.isModalOpen" data-wp-init="callbacks.initModal" data-wp-watch="callbacks.syncModalFocus" data-wp-on-document--keydown="actions.handleModalKeydown"><div class="ec-modal__backdrop" aria-hidden="true" data-wp-on--click="actions.closeModal"></div><div class="ec-modal__content"%7$s><div class="ec-modal__header"><!--extrachill-ui-modal-header--><button type="button" data-modal-close aria-label="%8$s" data-wp-on--click="actions.closeModal">&times;</button></div><div class="ec-modal__body"><!--extrachill-ui-modal-body--></div></div></div>',
		esc_attr( $id ),
		esc_attr( trim( 'ec-modal ' . (string) $args['class'] ) ),
		esc_attr( $labelledby ),
		$described,
		esc_attr( EXTRACHILL_UI_STORE ),
		wp_interactivity_data_wp_context( $context ),
		$content_attributes,
		esc_attr( (string) $args['close_label'] )
	);

	/*
	 * Directives are processed on the shell only; caller HTML is swapped in
	 * afterwards so it is never re-processed under this store (callers may
	 * reference their own store with `namespace::` directive values).
	 */
	return strtr( wp_interactivity_process_directives( $html ), $placeholders );
}
