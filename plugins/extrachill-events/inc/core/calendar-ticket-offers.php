<?php
/**
 * Load current native ticket offers alongside the cacheable calendar cards.
 *
 * @package ExtraChillEvents
 */

defined( 'ABSPATH' ) || exit;

/**
 * Enqueue the card enhancement whenever Data Machine renders a calendar.
 *
 * @param string $html Calendar block markup.
 * @return string Unchanged markup.
 */
function extrachill_events_calendar_ticket_offers( string $html ): string {
	$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( 'extrachill/get-calendar-ticket-offers' ) : null;
	if ( ! $ability || empty( $ability->get_meta_item( 'annotations' )['readonly'] ) ) {
		return $html;
	}

	$handle = 'ec-calendar-ticket-offers';
	wp_enqueue_script( $handle, EXTRACHILL_EVENTS_PLUGIN_URL . 'assets/js/calendar-ticket-offers.js', array(), EXTRACHILL_EVENTS_VERSION, true );
	wp_localize_script(
		$handle,
		'ecCalendarTicketOffers',
		array(
			'url'       => rest_url( 'wp-abilities/v1/abilities/extrachill/get-calendar-ticket-offers/run' ),
			'method'    => 'GET', // Core's runner uses GET for readonly abilities.
			'batchSize' => \ExtraChillEvents\Abilities\TicketAbilities::CALENDAR_BATCH_SIZE,
		)
	);
	return $html;
}
add_filter( 'render_block_data-machine-events/calendar', 'extrachill_events_calendar_ticket_offers' );
