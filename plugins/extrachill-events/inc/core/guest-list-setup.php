<?php
/**
 * Setup screen on /guest-list/setup/ and the ticket setup page on
 * /guest-list/tickets/ (extrachill#2231).
 *
 * The door view stays check-in only; everything a host sets up before the
 * show is here, in separate collapsibles that all start closed: Import list
 * (one box to type or paste names, one Add a file: a photo goes to the
 * photo flow, a buyer spreadsheet to the ticket list import with its vendor
 * detected, a text file is a list of names; the Eventbrite options sit
 * behind one line), Team, Bands, Guest list settings (the on/off switch,
 * mode, spots, password), Share link & QR, Owner's list, and the sales
 * report with its downloads. Every form posts to the handlers the host
 * screen already used.
 *
 * Ticket pricing, types, discount codes and the seller are on neither
 * guest list screen: they have their own ticket setup page, which the Venue
 * Settings Tickets tab links to. The TicketAbilities / TicketTypes logic is
 * unchanged.
 *
 * Both pages render only for people who may set the show up
 * (extrachill_events_user_can_set_up_event()); door staff never see them.
 *
 * @package ExtraChillEvents
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One part of the guest list panel (templates/guest-list-management.php):
 * 'settings', 'share', 'bands' or 'add'.
 *
 * @param int    $event_id Event post ID.
 * @param string $part     Part to render.
 * @return string
 */
function extrachill_events_guest_list_management_part_html( int $event_id, string $part ): string {
	if ( ! function_exists( 'extrachill_events_render_guest_list_management' ) ) {
		return '';
	}
	ob_start();
	extrachill_events_render_guest_list_management( $event_id, true, $part );
	return (string) ob_get_clean();
}

/**
 * Label of the Guest list settings save button (extrachill#2393). Saving
 * always leaves the list on, so "Save and enable" only while it is off;
 * once it is on, the button just saves.
 *
 * @param bool $guest_list_on Whether the guest list is on.
 * @return string
 */
function extrachill_events_guest_list_settings_save_label( bool $guest_list_on ): string {
	return $guest_list_on
		? __( 'Save guest list settings', 'extrachill-events' )
		: __( 'Save and enable guest list', 'extrachill-events' );
}

/**
 * Owner's list markup for the setup screen.
 *
 * @param int $event_id Event post ID.
 * @return string
 */
function extrachill_events_guest_list_owner_lists_html( int $event_id ): string {
	if ( ! function_exists( 'extrachill_events_render_owner_guest_lists' ) ) {
		return '';
	}
	ob_start();
	extrachill_events_render_owner_guest_lists( $event_id );
	return (string) ob_get_clean();
}

/**
 * Eventbrite / venue show-updates import markup (templates/eventbrite-import.php),
 * behind its one line in Import list.
 *
 * @param int $event_id Event post ID.
 * @return string
 */
function extrachill_events_guest_list_ticket_import_html( int $event_id ): string {
	if ( ! extrachill_events_user_can_manage_event( get_current_user_id(), $event_id ) ) {
		return '';
	}
	ob_start();
	include EXTRACHILL_EVENTS_PLUGIN_DIR . 'templates/eventbrite-import.php';
	return (string) ob_get_clean();
}

/**
 * Render the setup screen (extrachill#2231). Renders nothing unless the
 * current user may set the show up.
 *
 * @param int $event_id Event post ID.
 */
function extrachill_events_render_guest_list_setup( int $event_id ): void {
	$user_id = (int) get_current_user_id();
	if ( ! extrachill_events_user_can_set_up_event( $user_id, $event_id ) ) {
		return;
	}

	// Copy buttons, Remove confirms and the section links.
	extrachill_events_guest_list_management_interactivity( __( 'Share link copied.', 'extrachill-events' ) );

	$door_list      = extrachill_events_get_door_list_rows( $event_id );
	$door_rows      = extrachill_events_guest_list_door_rows( $door_list['door_rows'] );
	$door_lists     = extrachill_events_door_named_lists( extrachill_events_door_list_sections( $door_rows ) );
	$going_rows     = extrachill_events_guest_list_going_rows( $door_list['door_rows'] );
	$has_guest_list = extrachill_events_has_guest_list_page( $event_id );
	$guest_list_on  = extrachill_events_perk_enabled( $event_id );
	$event_title    = (string) get_the_title( $event_id );
	$heading        = extrachill_events_host_screen_heading( $event_id );
	$door_url       = extrachill_events_guest_list_url( $event_id );
	$open_section   = extrachill_events_host_screen_open_section();
	$team           = extrachill_events_host_screen_team( $event_id );
	$door_bands     = extrachill_events_host_screen_bands( $event_id );
	$settings_html  = extrachill_events_guest_list_management_part_html( $event_id, 'settings' );
	$share_html     = extrachill_events_guest_list_management_part_html( $event_id, 'share' );
	$bands_html     = extrachill_events_guest_list_management_part_html( $event_id, 'bands' );
	$add_html       = extrachill_events_guest_list_management_part_html( $event_id, 'add' );
	$owners_html    = extrachill_events_guest_list_owner_lists_html( $event_id );
	$import_html    = extrachill_events_guest_list_ticket_import_html( $event_id );
	$import_vendors = function_exists( 'extrachill_events_ticket_import_vendors' ) ? extrachill_events_ticket_import_vendors() : array();
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only confirmation after our own redirect.
	$staff_notice = isset( $_GET['ec_staff'] ) ? sanitize_key( wp_unslash( $_GET['ec_staff'] ) ) : '';
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only flag after the import redirect.
	$vendor_imported = isset( $_GET['ec_eventbrite_imported'] );
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only confirmation after the settings save redirect (extrachill#2393).
	$settings_saved = isset( $_GET['ec_guest_list_saved'] );

	// Sales report, door list downloads and the Buy tickets QR (extrachill#1746).
	$buy_tickets_url     = function_exists( 'extrachill_events_door_buy_tickets_url' ) ? extrachill_events_door_buy_tickets_url( $event_id ) : '';
	$buy_tickets_qr      = '' !== $buy_tickets_url && function_exists( 'extrachill_events_buy_tickets_qr_url' ) ? extrachill_events_buy_tickets_qr_url( $event_id ) : '';
	$ticket_report       = function_exists( 'extrachill_events_door_ticket_report' ) ? extrachill_events_door_ticket_report( $event_id ) : null;
	$door_list_csv_url   = function_exists( 'extrachill_events_door_list_csv_url' ) ? extrachill_events_door_list_csv_url( $event_id ) : '';
	$door_list_print_url = function_exists( 'extrachill_events_door_list_print_url' ) ? extrachill_events_door_list_print_url( $event_id ) : '';
	$ticket_setup_url    = extrachill_events_ticket_setup_url( $event_id );

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only counts after the add redirect.
	$added_summary = isset( $_GET['ec_names_added'] ) ? sanitize_text_field( wp_unslash( $_GET['ec_names_added'] ) ) : '';
	$added_counts  = preg_match( '/^(\d+)\.(\d+)\.(\d+)$/', $added_summary, $added_match ) ? array_map( 'intval', array_slice( $added_match, 1 ) ) : null;
	// Names read from a photo, shown once in the names box for review (extrachill#2175).
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only flag; the names are keyed to the current host.
	$image_review = isset( $_GET['ec_image_names'] ) && function_exists( 'extrachill_events_take_guest_list_image_review' ) ? extrachill_events_take_guest_list_image_review( $event_id ) : null;

	ob_start();
	include EXTRACHILL_EVENTS_PLUGIN_DIR . 'templates/guest-list-setup.php';
	echo extrachill_events_interactivity_render( (string) ob_get_clean() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the template.
}

/**
 * Render the ticket setup page (extrachill#2231): ticket pricing, types,
 * discount and access codes, and the seller, saved through the same
 * extrachill/set-event-perk ability as before. Renders nothing unless the
 * current user may set the show up.
 *
 * @param int $event_id Event post ID.
 */
function extrachill_events_render_ticket_setup( int $event_id ): void {
	$user_id = get_current_user_id();
	if ( ! extrachill_events_user_can_set_up_tickets( $user_id, $event_id ) ) {
		return;
	}

	$event_title = (string) get_the_title( $event_id );
	$setup_url   = extrachill_events_user_can_set_up_event( $user_id, $event_id ) ? extrachill_events_guest_list_setup_url( $event_id ) : '';
	$event_url   = '' === $setup_url ? (string) get_permalink( $event_id ) : '';
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only confirmation after our own redirect.
	$saved = isset( $_GET['ec_tickets_saved'] );

	include EXTRACHILL_EVENTS_PLUGIN_DIR . 'templates/ticket-setup.php';
}
