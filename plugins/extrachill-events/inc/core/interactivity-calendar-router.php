<?php
/**
 * `extrachill/events` piece: calendar navigation through the Interactivity router.
 *
 * Server half of assets/js/interactivity/calendar-router.js. Discovery scope
 * tabs and the Near Me geolocation step both navigate to real, server-rendered
 * URLs (`/location/<city>/<scope>/` and `/near-me/?lat=&lng=`) through core's
 * `@wordpress/interactivity-router` instead of swapping calendar HTML from a
 * REST response by hand.
 *
 * - The calendar block output is wrapped in the `extrachill-events/calendar`
 *   router region. The calendar root is patched in place, so the listeners the
 *   Data Machine calendar bound on first paint survive a swap; the result
 *   regions inside it (content, counter, pagination, past navigation) are
 *   keyed per request URL, so a swap mounts them fresh instead of patching
 *   nodes the calendar's own scripts have already rewritten.
 * - The discovery header (H1 + scope tabs) is the
 *   `extrachill-events/discovery-header` region, so the title, active tab and
 *   `aria-current` always come from the server for the current URL, on clicks
 *   and on history navigation alike.
 *
 * @package ExtraChillEvents
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/interactivity.php';

if ( ! defined( 'EXTRACHILL_EVENTS_CALENDAR_REGION' ) ) {
	define( 'EXTRACHILL_EVENTS_CALENDAR_REGION', 'extrachill-events/calendar' );
}

if ( ! defined( 'EXTRACHILL_EVENTS_DISCOVERY_HEADER_REGION' ) ) {
	define( 'EXTRACHILL_EVENTS_DISCOVERY_HEADER_REGION', 'extrachill-events/discovery-header' );
}

/**
 * Result regions inside the calendar root that are keyed per request URL.
 *
 * @return string[] Class names.
 */
function extrachill_events_calendar_router_keyed_classes(): array {
	return array(
		'data-machine-events-content',
		'data-machine-events-results-counter',
		'data-machine-events-pagination',
		'data-machine-events-past-navigation',
	);
}

/**
 * Stable key for the calendar results of one request URL.
 *
 * @param string|null $request_uri Request URI; defaults to the current request.
 * @return string Key.
 */
function extrachill_events_calendar_router_key( ?string $request_uri = null ): string {
	if ( null === $request_uri ) {
		$request_uri = (string) add_query_arg( array() );
	}

	return 'calendar-' . substr( md5( $request_uri ), 0, 12 );
}

/**
 * Whether the current request routes its calendar through the router.
 *
 * @return bool True on discovery (scoped location) pages and the Near Me page.
 */
function extrachill_events_calendar_router_enabled(): bool {
	$enabled = ( function_exists( 'extrachill_events_is_discovery_page' ) && extrachill_events_is_discovery_page() )
		|| ( function_exists( 'extrachill_events_is_near_me_page' ) && extrachill_events_is_near_me_page() );

	/**
	 * Filter whether the calendar on this request is a router region.
	 *
	 * @param bool $enabled Whether the calendar is routed.
	 */
	return (bool) apply_filters( 'extrachill_events_calendar_router_enabled', $enabled );
}

/**
 * Enqueue the calendar-router piece and seed its server state.
 */
function extrachill_events_calendar_router_enqueue(): void {
	extrachill_events_interactivity_enqueue(
		'calendar-router',
		array(
			array(
				'id'     => '@wordpress/interactivity-router',
				'import' => 'dynamic',
			),
		)
	);

	if ( function_exists( 'wp_interactivity_state' ) ) {
		wp_interactivity_state(
			EXTRACHILL_EVENTS_STORE,
			array(
				'calendarLoading' => false,
				'calendarKey'     => extrachill_events_calendar_router_key(),
			)
		);
	}
}

/**
 * Turn rendered calendar block markup into the calendar router region.
 *
 * @param string $html Calendar block markup.
 * @return string Region markup, or the input when it holds no calendar.
 */
function extrachill_events_calendar_router_region( string $html ): string {
	if ( ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
		return $html;
	}

	$key       = extrachill_events_calendar_router_key();
	$keyed     = extrachill_events_calendar_router_keyed_classes();
	$processor = new WP_HTML_Tag_Processor( $html );
	$calendar  = false;

	while ( $processor->next_tag() ) {
		if ( ! $calendar && $processor->has_class( 'data-machine-events-calendar' ) ) {
			$calendar = true;
			$processor->set_attribute( 'data-wp-bind--aria-busy', 'state.calendarBusy' );
			continue;
		}

		if ( ! $calendar ) {
			continue;
		}

		foreach ( $keyed as $class ) {
			if ( $processor->has_class( $class ) ) {
				$processor->set_attribute( 'data-wp-key', $key . ':' . $class );
				if ( 'data-machine-events-content' === $class ) {
					$processor->set_attribute( 'data-wp-class--loading', 'state.calendarLoading' );
				}
				break;
			}
		}
	}

	if ( ! $calendar ) {
		return $html;
	}

	extrachill_events_calendar_router_enqueue();

	return extrachill_events_interactivity_render(
		sprintf(
			'<div class="extrachill-events-calendar-region" data-wp-interactive="%1$s" data-wp-router-region="%2$s" data-wp-watch="callbacks.syncCalendarRegion">%3$s</div>',
			esc_attr( EXTRACHILL_EVENTS_STORE ),
			esc_attr( EXTRACHILL_EVENTS_CALENDAR_REGION ),
			$processor->get_updated_html()
		)
	);
}

/**
 * Wrap the first calendar block on a routed request in the router region.
 *
 * Region ids are unique per document, so only the first calendar is routed.
 *
 * @hook render_block
 * @param mixed                $block_content Rendered block markup (filters may pass non-strings).
 * @param array<string, mixed> $block         Parsed block.
 * @return string Block markup.
 */
function extrachill_events_calendar_router_render_block( $block_content, $block ) {
	static $routed = false;

	if ( $routed || ! is_string( $block_content ) || 'data-machine-events/calendar' !== ( $block['blockName'] ?? '' ) || ! extrachill_events_calendar_router_enabled() ) {
		return $block_content;
	}

	$region = extrachill_events_calendar_router_region( $block_content );
	$routed = $region !== $block_content;

	return $region;
}
add_filter( 'render_block', 'extrachill_events_calendar_router_render_block', 10, 2 );

/**
 * Wrap the discovery header (H1 + scope tabs) in its router region.
 *
 * @param string $html Header markup.
 * @return string Region markup, processed for the first paint.
 */
function extrachill_events_discovery_header_region( string $html ): string {
	extrachill_events_calendar_router_enqueue();

	return extrachill_events_interactivity_render(
		sprintf(
			'<div class="extrachill-events-discovery-header" data-wp-interactive="%1$s" data-wp-router-region="%2$s">%3$s</div>',
			esc_attr( EXTRACHILL_EVENTS_STORE ),
			esc_attr( EXTRACHILL_EVENTS_DISCOVERY_HEADER_REGION ),
			$html
		)
	);
}
