<?php
/**
 * Server-rendered responsive tabs for the `extrachill/ui` store.
 *
 * Emits the `ec-responsive-tabs` / `ec-tabs` markup from
 * `@extrachill/components` with Interactivity API directives. One DOM copy of
 * each panel serves both layouts: at bp-md and up the tablist selects which
 * accordion item is shown, below it the accordion triggers toggle panels.
 *
 * @package ExtraChill
 * @since 2.26.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Render a tab set.
 *
 * Each tab is an array with:
 * - `id`       (string)   Required. Unique within the set; sanitized to a key.
 * - `label`    (string)   Required. Plain-text label (escaped).
 * - `content`  (string)   Panel HTML, output as given (the caller escapes it).
 * - `callback` (callable) Alternative to `content`: echoes the panel HTML.
 * - `args`     (array)    Arguments passed to `callback`.
 *
 * @param array $tabs Tabs, in display order.
 * @param array $args {
 *     Optional. Rendering options.
 *
 *     @type string $active     Initially active tab id. Default first tab.
 *     @type string $id_prefix  Prefix for panel ids, which double as the
 *                              deep-link hash (`#{id_prefix}{id}`). Use a
 *                              distinct prefix per set on a page. Default 'tab-'.
 *     @type bool   $deep_link  Sync the open tab with the URL hash. Default true.
 *     @type string $label      Accessible name for the tablist. Default ''.
 *     @type string $class      Extra classes for the root element. Default ''.
 * }
 * @return string Tabs HTML, or '' when there are no renderable tabs.
 */
function extrachill_ui_tabs( array $tabs, array $args = array() ) {
	$args = wp_parse_args(
		$args,
		array(
			'active'    => '',
			'id_prefix' => 'tab-',
			'deep_link' => true,
			'label'     => '',
			'class'     => '',
		)
	);

	$items = array();
	foreach ( $tabs as $tab ) {
		if ( ! is_array( $tab ) || ! isset( $tab['id'], $tab['label'] ) ) {
			continue;
		}
		$id = sanitize_key( (string) $tab['id'] );
		if ( '' === $id || isset( $items[ $id ] ) ) {
			continue;
		}
		$items[ $id ] = $tab;
	}

	if ( empty( $items ) ) {
		return '';
	}

	$ids       = array_keys( $items );
	$active    = in_array( (string) $args['active'], $ids, true ) ? (string) $args['active'] : $ids[0];
	$id_prefix = sanitize_html_class( (string) $args['id_prefix'] );

	extrachill_ui_enqueue();

	$context = array(
		'activeTab' => $active,
		'expanded'  => true,
		'tabs'      => $ids,
		'idPrefix'  => $id_prefix,
		'deepLink'  => (bool) $args['deep_link'],
	);

	$root_classes = trim( 'ec-responsive-tabs ' . (string) $args['class'] );
	$tablist      = '';
	$accordion    = '';
	$panels       = array();

	foreach ( $items as $id => $tab ) {
		$is_active   = $id === $active;
		$panel_id    = $id_prefix . $id;
		$tab_id      = $panel_id . '-tab';
		$label       = esc_html( (string) $tab['label'] );
		$tab_context = wp_interactivity_data_wp_context( array( 'tabId' => $id ) );
		$placeholder = '<!--extrachill-ui-tab-panel:' . $id . '-->';

		$panels[ $placeholder ] = extrachill_ui_tab_panel_html( $tab );

		$tablist .= sprintf(
			'<button type="button" role="tab" class="%1$s" id="%2$s" aria-controls="%3$s" aria-selected="%4$s" tabindex="%5$s" %6$s data-wp-class--is-active="state.isTabActive" data-wp-bind--aria-selected="state.isTabActive" data-wp-bind--tabindex="state.tabIndex" data-wp-on--click="actions.selectTab" data-wp-on--keydown="actions.handleTabKeydown">%7$s</button>',
			esc_attr( $is_active ? 'ec-tabs__tab is-active' : 'ec-tabs__tab' ),
			esc_attr( $tab_id ),
			esc_attr( $panel_id ),
			$is_active ? 'true' : 'false',
			$is_active ? '0' : '-1',
			$tab_context,
			$label
		);

		$accordion .= sprintf(
			'<div class="%1$s" %2$s data-wp-class--is-active="state.isTabActive"><button type="button" class="%3$s" id="%4$s" aria-controls="%5$s" aria-expanded="%6$s" data-wp-class--is-active="state.isPanelOpen" data-wp-bind--aria-expanded="state.isPanelOpen" data-wp-on--click="actions.toggleAccordion"><span>%7$s</span><span class="ec-responsive-tabs__arrow" aria-hidden="true" data-wp-text="state.accordionArrow">%8$s</span></button><div class="ec-responsive-tabs__panel" id="%5$s" role="tabpanel" aria-labelledby="%9$s" tabindex="0">%10$s</div></div>',
			esc_attr( $is_active ? 'ec-responsive-tabs__item is-active' : 'ec-responsive-tabs__item' ),
			$tab_context,
			esc_attr( $is_active ? 'ec-responsive-tabs__trigger is-active' : 'ec-responsive-tabs__trigger' ),
			esc_attr( $panel_id . '-trigger' ),
			esc_attr( $panel_id ),
			$is_active ? 'true' : 'false',
			$label,
			$is_active ? '▲' : '▼',
			esc_attr( $tab_id ),
			$placeholder
		);
	}

	$tablist_label = '' !== (string) $args['label'] ? sprintf( ' aria-label="%s"', esc_attr( (string) $args['label'] ) ) : '';

	$html = sprintf(
		'<div class="%1$s" data-wp-interactive="%2$s" %3$s data-wp-init="callbacks.syncFromHash" data-wp-on-window--hashchange="callbacks.syncFromHash"><div class="ec-responsive-tabs__inner"><div class="ec-tabs__tabs" role="tablist"%4$s>%5$s</div><div class="ec-responsive-tabs__accordion">%6$s</div></div></div>',
		esc_attr( $root_classes ),
		esc_attr( EXTRACHILL_UI_STORE ),
		wp_interactivity_data_wp_context( $context ),
		$tablist_label,
		$tablist,
		$accordion
	);

	/*
	 * Directives are processed on the shell only. Panel HTML is swapped in
	 * afterwards so caller markup is never re-processed under this store and
	 * an unbalanced panel cannot make the processor bail on the whole set.
	 */
	return strtr( wp_interactivity_process_directives( $html ), $panels );
}

/**
 * Resolve a tab's panel HTML from `content` or `callback`.
 *
 * @param array $tab Tab definition.
 * @return string Panel HTML.
 */
function extrachill_ui_tab_panel_html( array $tab ) {
	if ( isset( $tab['callback'] ) && is_callable( $tab['callback'] ) ) {
		$callback_args = isset( $tab['args'] ) && is_array( $tab['args'] ) ? $tab['args'] : array();
		ob_start();
		call_user_func_array( $tab['callback'], $callback_args );
		return (string) ob_get_clean();
	}

	return isset( $tab['content'] ) ? (string) $tab['content'] : '';
}
