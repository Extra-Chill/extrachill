<?php
/**
 * Events-site 404 links.
 *
 * Most events-site 404s come from old event URLs, so the network 404 page
 * points lost visitors at the calendar, Near Me and event submission instead
 * of the network-wide contact/docs/support defaults. Network renders the
 * buttons; this only supplies the list via `extrachill_404_links`.
 *
 * @package ExtraChillEvents
 */

defined( 'ABSPATH' ) || exit;

add_filter( 'extrachill_404_links', 'extrachill_events_404_links' );

/**
 * Replace the network default 404 links with events destinations.
 *
 * @param array $links Network default links (label + url items).
 * @return array<int,array{label:string,url:string}>
 */
function extrachill_events_404_links( $links ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- filter contract; the events site replaces the defaults.
	return array(
		array(
			'label' => __( 'Events Calendar', 'extrachill-events' ),
			'url'   => home_url( '/' ),
		),
		array(
			'label' => __( 'Shows Near Me', 'extrachill-events' ),
			'url'   => home_url( '/near-me/' ),
		),
		array(
			'label' => __( 'Submit an Event', 'extrachill-events' ),
			'url'   => home_url( '/submit/' ),
		),
	);
}
