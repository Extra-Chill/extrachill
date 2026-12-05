<?php
/**
 * Headless renderer registration for the Data Machine Events tiered fetcher.
 *
 * Supplies the Sweatpants web-render renderer through the generic
 * `data_machine_events_headless_renderer` filter. The headless tier itself
 * still only runs when `data_machine_events_fetch_tiers.headless_enabled` is
 * true; this file never changes that option.
 *
 * @package ExtraChillEvents
 */

defined( 'ABSPATH' ) || exit;

/**
 * Register the renderer filter when the Data Machine Events renderer contract exists.
 */
function extrachill_events_init_headless_renderer(): void {
	if ( ! interface_exists( '\DataMachineEvents\Core\Fetch\HeadlessRenderer' ) ) {
		return;
	}

	add_filter( 'data_machine_events_headless_renderer', 'extrachill_events_filter_headless_renderer', 10, 2 );
}

/**
 * Provide the Sweatpants renderer unless another renderer is already set.
 *
 * @param mixed $renderer Renderer from earlier callbacks, or null.
 * @param mixed $settings Fetch tier settings (unused).
 * @return mixed
 */
function extrachill_events_filter_headless_renderer( $renderer, $settings = array() ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Filter signature.
	if ( ! interface_exists( '\DataMachineEvents\Core\Fetch\HeadlessRenderer' ) ) {
		return $renderer;
	}
	if ( $renderer instanceof \DataMachineEvents\Core\Fetch\HeadlessRenderer ) {
		return $renderer;
	}

	require_once dirname( __DIR__ ) . '/SweatpantsRenderer.php';

	return new \ExtraChillEvents\Core\SweatpantsRenderer();
}
