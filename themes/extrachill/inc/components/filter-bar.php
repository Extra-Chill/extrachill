<?php
/**
 * Universal Filter Bar Component
 *
 * Extensible filter/sort bar for archives, shop, community forums.
 * Plugins register items via extrachill_filter_bar_items filter.
 *
 * Item types: dropdown, search, reset
 *
 * @package ExtraChill
 * @since 1.3.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Render the filter bar.
 *
 * Enqueues CSS on first call, then renders form with registered items.
 * Plugins hook into extrachill_filter_bar_items to add dropdowns/search.
 */
function extrachill_filter_bar() {
	static $css_enqueued = false;

	if ( ! $css_enqueued ) {
		$css_file = get_template_directory() . '/assets/css/filter-bar.css';
		if ( file_exists( $css_file ) ) {
			wp_enqueue_style(
				'extrachill-filter-bar',
				get_template_directory_uri() . '/assets/css/filter-bar.css',
				array(),
				(string) filemtime( $css_file )
			);
		}
		$css_enqueued = true;
	}

	$override = apply_filters( 'extrachill_filter_bar_override', '' );
	if ( ! empty( $override ) ) {
		echo wp_kses_post( $override );
		return;
	}

	$items = apply_filters( 'extrachill_filter_bar_items', array() );

	if ( empty( $items ) ) {
		return;
	}

	$form_action = is_search() ? home_url( '/' ) : (string) strtok( isset( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : '/', '?' );

	/**
	 * Filter the URL the filter bar submits to.
	 *
	 * @param string $form_action Site search on search results, otherwise the current path.
	 */
	$form_action = apply_filters( 'extrachill_filter_bar_form_action', $form_action );

	// Separate dropdowns (left) from search (right)
	$dropdowns = array();
	$searches  = array();
	$resets    = array();
	$visible   = 0;

	foreach ( $items as $item ) {
		$type = $item['type'] ?? '';
		if ( 'dropdown' === $type ) {
			$dropdowns[] = $item;
			if ( ! empty( $item['options'] ) && ! empty( $item['name'] ) ) {
				++$visible;
			}
		} elseif ( 'search' === $type ) {
			$searches[] = $item;
		} elseif ( 'reset' === $type ) {
			$resets[] = $item;
		}
	}

	// Three or more dropdowns do not fit one phone row, so they get a grid there.
	$class = 'extrachill-filter-bar' . ( $visible > 2 ? ' extrachill-filter-bar--grid' : '' );

	echo '<form method="get" action="' . esc_url( $form_action ) . '" class="' . esc_attr( $class ) . '">';

	do_action( 'extrachill_filter_bar_start' );

	// Render dropdowns in left wrapper
	if ( ! empty( $dropdowns ) ) {
		echo '<div class="filter-bar-dropdowns">';
		foreach ( $dropdowns as $dropdown ) {
			extrachill_render_filter_dropdown( $dropdown );
		}
		echo '</div>';
	}

	// Render search items on the right
	foreach ( $searches as $search ) {
		extrachill_render_filter_search( $search );
	}

	foreach ( $resets as $reset ) {
		if ( ! empty( $reset['url'] ) ) {
			echo '<a class="filter-bar-reset" href="' . esc_url( $reset['url'] ) . '">' . esc_html( $reset['label'] ?? __( 'Reset filters', 'extrachill' ) ) . '</a>';
		}
	}

	do_action( 'extrachill_filter_bar_end' );

	echo '</form>';
}

/**
 * Render a dropdown item.
 *
 * Supports two modes:
 * - Standard: Form submission with name/value params
 * - Redirect: Direct URL navigation (for category/term links)
 *
 * A standard dropdown can opt in to type-to-find with `searchable`. The select
 * stays in the form as the submitted control, and is what readers without
 * JavaScript use. `label` names the field for screen readers. The first option
 * must be the "All" choice, with an empty value.
 *
 * @param array $item Dropdown configuration.
 */
function extrachill_render_filter_dropdown( $item ) {
	$id       = $item['id'] ?? '';
	$name     = $item['name'] ?? '';
	$options  = $item['options'] ?? array();
	$current  = $item['current'] ?? '';
	$redirect = $item['redirect'] ?? false;
	$picker   = ! $redirect && ! empty( $item['searchable'] );

	if ( empty( $options ) || empty( $name ) ) {
		return;
	}

	if ( $picker ) {
		extrachill_enqueue_filter_bar_picker();
		$id = ! empty( $id ) ? $id : 'filter-bar-' . $name;
		echo '<div class="filter-bar-picker">';
	}

	$onchange = $redirect
		? 'if(this.value)window.location.href=this.value;'
		: 'this.form.submit();';

	echo '<select';
	if ( ! empty( $id ) ) {
		echo ' id="' . esc_attr( $id ) . '"';
	}
	if ( ! $redirect ) {
		echo ' name="' . esc_attr( $name ) . '"';
	}
	if ( $picker ) {
		// Without autocomplete="off" a browser can restore an old choice on reload.
		echo ' aria-label="' . esc_attr( $item['label'] ?? reset( $options ) ) . '" autocomplete="off"';
	}
	echo ' onchange="' . esc_attr( $onchange ) . '">';

	foreach ( $options as $value => $label ) {
		$is_selected = ( (string) $value === (string) $current );
		echo '<option value="' . esc_attr( $value ) . '"' . ( $is_selected ? ' selected' : '' ) . '>' . esc_html( $label ) . '</option>';
	}

	echo '</select>';

	if ( $picker ) {
		echo '</div>';
	}
}

/**
 * Enqueue the type-to-find script for searchable dropdowns.
 *
 * Its styles are part of filter-bar.css.
 */
function extrachill_enqueue_filter_bar_picker() {
	$js_file = get_template_directory() . '/assets/js/filter-bar-picker.js';
	if ( file_exists( $js_file ) ) {
		wp_enqueue_script(
			'extrachill-filter-bar-picker',
			get_template_directory_uri() . '/assets/js/filter-bar-picker.js',
			array(),
			(string) filemtime( $js_file ),
			true
		);
	}
}

/**
 * Render a search item.
 *
 * @param array $item Search configuration.
 */
function extrachill_render_filter_search( $item ) {
	$id          = $item['id'] ?? '';
	$name        = $item['name'] ?? 's';
	$placeholder = $item['placeholder'] ?? __( 'Search...', 'extrachill' );
	$current     = $item['current'] ?? '';
	$button_icon = $item['button_icon'] ?? '';

	echo '<div class="filter-bar-search">';

	echo '<input type="text"';
	if ( ! empty( $id ) ) {
		echo ' id="' . esc_attr( $id ) . '"';
	}
	echo ' name="' . esc_attr( $name ) . '"';
	echo ' placeholder="' . esc_attr( $placeholder ) . '"';
	echo ' value="' . esc_attr( $current ) . '"';
	echo '>';

	echo '<button type="submit" aria-label="' . esc_attr__( 'Search', 'extrachill' ) . '">';
	if ( ! empty( $button_icon ) ) {
		echo wp_kses_post( $button_icon );
	} elseif ( function_exists( 'ec_icon' ) ) {
		echo ec_icon( 'search' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- ec_icon() returns SVG markup built from a fixed template with esc_attr()'d values.
	} else {
		echo esc_html__( 'Search', 'extrachill' );
	}
	echo '</button>';

	echo '</div>';
}

add_action( 'extrachill_archive_above_posts', 'extrachill_filter_bar' );
