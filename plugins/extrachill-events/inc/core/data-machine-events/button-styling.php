<?php
/**
 * Button Styling
 *
 * Map data-machine-events buttons to theme button classes.
 *
 * @package ExtraChillEvents
 * @since 0.4.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Initialize button styling hooks
 */
function extrachill_events_init_button_styling() {
	add_filter( 'data_machine_events_modal_button_classes', 'extrachill_events_add_modal_button_classes', 10, 2 );
	add_filter( 'data_machine_events_ticket_button_classes', 'extrachill_events_add_ticket_button_classes', 10, 3 );
	add_filter( 'data_machine_events_add_to_calendar_button_classes', 'extrachill_events_add_calendar_toggle_button_classes', 10, 1 );
	add_filter( 'data_machine_events_more_info_button_classes', 'extrachill_events_add_more_info_button_classes', 10, 1 );
}

/**
 * Add theme button classes to modal buttons
 *
 * Confirm is the modal's primary action; clear and close are tertiary.
 *
 * @param array  $classes     Default button classes from data-machine-events.
 * @param string $button_type Button type ('primary' or 'secondary').
 * @return array Enhanced button classes with theme styling.
 */
function extrachill_events_add_modal_button_classes( $classes, $button_type ) {
	switch ( $button_type ) {
		case 'primary':
			$classes[] = 'button-primary';
			$classes[] = 'button-large';
			break;
		case 'secondary':
			$classes[] = 'button-tertiary';
			$classes[] = 'button-medium';
			break;
	}
	return $classes;
}

/**
 * Add theme button classes to ticket button
 *
 * Attendance takes precedence on past events and on the partner RSVP surface.
 *
 * @param array  $classes Default button classes from data-machine-events.
 * @param int    $post_id Event post ID.
 * @param string $timing  Event timing from the details block.
 * @return array Enhanced button classes with theme styling.
 */
function extrachill_events_add_ticket_button_classes( $classes, $post_id = 0, $timing = '' ) {
	$is_partner_rsvp = function_exists( 'ec_events_is_partner_rsvp' ) && ec_events_is_partner_rsvp( (int) $post_id, $timing );
	$classes[]       = 'past' === $timing || $is_partner_rsvp ? 'button-tertiary' : 'button-primary';
	$classes[]       = 'button-medium';
	return $classes;
}

/**
 * Add theme button classes to the Add-to-Calendar toggle
 *
 * Keep the calendar toggle tertiary so it doesn't compete with tickets or RSVP.
 * The toggle's own base classes handle icon alignment and dropdown positioning.
 *
 * @param array $classes Default style classes from data-machine-events.
 * @return array Enhanced button classes with theme styling.
 */
function extrachill_events_add_calendar_toggle_button_classes( $classes ) {
	$classes[] = 'button-tertiary';
	$classes[] = 'button-medium';
	return $classes;
}

/**
 * Add theme button classes to more info button
 *
 * Applies neutral theme button styling (button-tertiary) with small size
 * to calendar card "More Info" links for secondary call-to-action appearance.
 *
 * @param array $classes Default button classes from data-machine-events.
 * @return array Enhanced button classes with theme styling.
 */
function extrachill_events_add_more_info_button_classes( $classes ) {
	$classes[] = 'button-tertiary';
	$classes[] = 'button-small';
	return $classes;
}
