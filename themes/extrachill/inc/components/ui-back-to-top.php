<?php
/**
 * Back-to-top control for the `extrachill/ui` store.
 *
 * Long singular views get a fixed button that appears once the reader has
 * scrolled past the first screen. The button is server-rendered hidden; the
 * `back-to-top` piece (assets/js/ui/back-to-top.js) reveals it on scroll,
 * scrolls to the top and moves focus to the masthead.
 *
 * `data-ec-track` opts the button into extrachill-analytics' cta_click
 * tracking under a stable `back-to-top` id, so clicks are countable per page.
 *
 * @package ExtraChill
 * @since 2.26.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Determine whether the current view should include back-to-top navigation.
 *
 * @return bool
 */
function extrachill_should_show_back_to_top() {
	return (bool) apply_filters( 'extrachill_show_back_to_top', is_singular() );
}

/**
 * Server-side derived state mirroring the piece's client getters.
 *
 * @return array<string, Closure> Derived state keyed by state path.
 */
function extrachill_ui_back_to_top_state() {
	$is_visible = static function () {
		$context = wp_interactivity_get_context( EXTRACHILL_UI_STORE );
		return ! empty( $context['backToTopVisible'] );
	};

	return array(
		'isBackToTopHidden' => static function () use ( $is_visible ) {
			return ! $is_visible();
		},
		'backToTopTabIndex' => static function () use ( $is_visible ) {
			return $is_visible() ? '0' : '-1';
		},
	);
}

/**
 * Enqueue the piece and seed its derived state.
 */
function extrachill_ui_back_to_top_enqueue() {
	static $seeded = false;

	extrachill_ui_enqueue_piece( 'back-to-top' );
	if ( ! $seeded ) {
		wp_interactivity_state( EXTRACHILL_UI_STORE, extrachill_ui_back_to_top_state() );
		$seeded = true;
	}
}

/**
 * Enqueue back-to-top behavior only where the control can render.
 */
function extrachill_enqueue_back_to_top() {
	if ( extrachill_should_show_back_to_top() ) {
		extrachill_ui_back_to_top_enqueue();
	}
}
add_action( 'wp_enqueue_scripts', 'extrachill_enqueue_back_to_top' );

/**
 * Render the back-to-top button.
 *
 * @return string Button HTML.
 */
function extrachill_ui_back_to_top() {
	extrachill_ui_back_to_top_enqueue();

	$html = sprintf(
		'<button class="back-to-top" type="button" aria-label="%1$s" aria-hidden="true" tabindex="-1" data-ec-track="back-to-top" data-ec-track-placement="floating" data-wp-interactive="%2$s" %3$s data-wp-init="callbacks.updateBackToTop" data-wp-on-async-window--scroll="callbacks.updateBackToTop" data-wp-class--is-visible="context.backToTopVisible" data-wp-bind--aria-hidden="state.isBackToTopHidden" data-wp-bind--tabindex="state.backToTopTabIndex" data-wp-on--click="actions.scrollToTop">%4$s</button>',
		esc_attr__( 'Back to top', 'extrachill' ),
		esc_attr( EXTRACHILL_UI_STORE ),
		wp_interactivity_data_wp_context( array( 'backToTopVisible' => false ) ),
		ec_icon( 'circle-up-outline' )
	);

	return wp_interactivity_process_directives( $html );
}

/**
 * Print the back-to-top control in the footer of eligible views.
 */
function extrachill_render_back_to_top() {
	if ( extrachill_should_show_back_to_top() ) {
		echo extrachill_ui_back_to_top(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped values and ec_icon() sprite markup.
	}
}
add_action( 'wp_footer', 'extrachill_render_back_to_top', 5 );
