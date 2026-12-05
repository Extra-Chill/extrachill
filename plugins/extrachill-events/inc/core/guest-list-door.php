<?php
/**
 * Host screen on /guest-list (extrachill#1246, #1702).
 *
 * Decides who may open /guest-list and which view they get (the host
 * screen for anyone who manages the event, otherwise the guest view for
 * the access mode), renders the host screen, and puts the one "Guest /
 * Attendee Check-In" button on the event page for managers.
 *
 * The host screen is the single home for door and host tools: Back to
 * event, the date and time, title and flyer, the action row (guest list
 * switch, Import list, Manage staffing; extrachill#2185), then the
 * check-in lists (the guest list, then each named list such as a ticket
 * vendor's buyers, tickets, Eventbrite and standing lists, each A to Z in
 * its own collapsible section, extrachill#1143, #2221), then closed
 * collapsibles: Import list (with the ticket vendor import and a Bands
 * line), Manage staffing (with guest list settings, share link and QR,
 * band invites and requests, owner's lists), Buy tickets, Going no pass,
 * and the sales report with the door list downloads. The event page itself
 * stays the public listing.
 *
 * @package ExtraChillEvents
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/interactivity-rsvp-pass.php';
require_once __DIR__ . '/guest-list-sort.php';
require_once __DIR__ . '/guest-list-host-screen.php';

/**
 * Whether a viewer may open an event's /guest-list page (extrachill#1702).
 *
 * Guests get exactly the existing rule, extrachill_events_has_guest_list_page():
 * an enabled perk or tickets. Anyone who manages the event can always open
 * it, so they can reach the host screen and turn the guest list on from
 * there even when the perk is off and there are no tickets.
 *
 * @param int $event_id Event post ID.
 * @param int $user_id  Viewer user ID (0 when logged out).
 * @return bool
 */
function extrachill_events_user_can_reach_guest_list_page( int $event_id, int $user_id ): bool {
	if ( $event_id <= 0 ) {
		return false;
	}

	if ( extrachill_events_has_guest_list_page( $event_id ) ) {
		return true;
	}

	return $user_id > 0
		&& function_exists( 'extrachill_events_user_can_manage_event' )
		&& extrachill_events_user_can_manage_event( $user_id, $event_id );
}

/**
 * The one manager entry point on the event page (extrachill#1702): a red
 * "Guest / Attendee Check-In" button that opens the host screen on
 * /guest-list. Same red medium button as the host screen's Back to event,
 * so the two read as one round trip (extrachill#2185).
 *
 * Managers only; everyone else sees nothing. Rendered on every event a
 * viewer manages, guest list on or off, since the host screen is where the
 * list gets turned on. Fires first on data_machine_events_action_buttons so
 * it leads the action row for the people who work the door. A small
 * "Only organizers see this" hint sits under the button so managers know
 * visitors never see it (extrachill#2091).
 *
 * @hook data_machine_events_action_buttons
 * @param int    $post_id    Event post ID.
 * @param string $ticket_url Unused here.
 * @param string $timing     Unused here.
 */
function extrachill_events_render_guest_check_in_button( $post_id, $ticket_url = '', $timing = '' ): void {
	unset( $ticket_url, $timing );

	if ( ! function_exists( 'ec_is_events_site' ) || ! ec_is_events_site() ) {
		return;
	}

	$post_id = (int) $post_id;
	$user_id = (int) get_current_user_id();
	if ( $post_id <= 0 || $user_id <= 0 || ! extrachill_events_user_can_manage_event( $user_id, $post_id ) ) {
		return;
	}
	// The hint tells managers this button is not public (extrachill#2091).
	?>
	<div class="ec-guest-check-in">
		<a class="button-danger button-medium" href="<?php echo esc_url( extrachill_events_guest_list_url( $post_id ) ); ?>"><?php esc_html_e( 'Guest / Attendee Check-In', 'extrachill-events' ); ?></a>
		<span class="ec-guest-check-in__hint"><?php esc_html_e( 'Only organizers see this', 'extrachill-events' ); ?></span>
	</div>
	<?php
}
add_action( 'data_machine_events_action_buttons', 'extrachill_events_render_guest_check_in_button', 4, 3 );

/**
 * Which /guest-list view a viewer gets (extrachill#1246).
 *
 * - door:         someone who manages the event: the host door view.
 * - claim:        password mode: name and password in, pass out.
 * - host_managed: host_list mode: a "the host manages this list" notice.
 *                 No password prompt; pass links still open their pass.
 * - going:        going mode: mark Going on the event page for a pass.
 * - pass_only:    no guest list (a ticket-only event): pass links only.
 *
 * @param int $event_id Event post ID.
 * @param int $user_id  Viewer user ID (0 when logged out).
 * @return string
 */
function extrachill_events_guest_list_page_view( int $event_id, int $user_id ): string {
	if ( $user_id > 0 && function_exists( 'extrachill_events_user_can_manage_event' ) && extrachill_events_user_can_manage_event( $user_id, $event_id ) ) {
		return 'door';
	}

	// Ticket-only events keep the page for purchased pass links, nothing else.
	if ( ! extrachill_events_perk_enabled( $event_id ) ) {
		return 'pass_only';
	}

	switch ( extrachill_events_get_perk_mode( $event_id ) ) {
		case EXTRACHILL_EVENTS_PERK_MODE_HOST_LIST:
			return 'host_managed';
		case EXTRACHILL_EVENTS_PERK_MODE_PASSWORD:
			return extrachill_events_guest_list_accepts_claims( $event_id ) ? 'claim' : 'host_managed';
		default:
			return 'going';
	}
}

/**
 * Rows the host door view lists: everyone holding a pass that checks in at
 * this event (active or already checked in), A to Z. Going without a pass
 * (host_list and password modes) is not on the door.
 *
 * @param array[] $door_rows extrachill_events_get_door_list_rows()['door_rows'].
 * @return array[] Each gains `checked_in` (bool) and `check_in` (user_id or code target).
 */
function extrachill_events_guest_list_door_rows( array $door_rows ): array {
	$rows = array();
	foreach ( $door_rows as $row ) {
		$status = 'attendee' === ( $row['kind'] ?? '' ) ? (string) ( $row['pass_status'] ?? '' ) : (string) ( $row['status'] ?? '' );
		if ( ! in_array( $status, array( 'active', 'redeemed' ), true ) ) {
			continue;
		}
		$row['status']        = $status;
		$row['label']         = (string) ( $row['label'] ?? $row['display_name'] ?? '' );
		$row['source']        = (string) ( $row['source'] ?? '' );
		$row['source_kind']   = (string) ( $row['source_kind'] ?? 'attendee' );
		$row['ticket_type']   = (string) ( $row['ticket_type'] ?? '' );
		$row['checked_in_at'] = (string) ( $row['checked_in_at'] ?? '' );
		$row['checked_in']    = 'redeemed' === $status;
		// The row's first line is the name alone; the source (band, vendor)
		// moves to its small second line (extrachill#2221).
		$row['name'] = 'attendee' === ( $row['kind'] ?? '' ) ? (string) ( $row['display_name'] ?? '' ) : (string) ( $row['door_name'] ?? $row['label'] );

		$rows[] = $row;
	}

	return $rows;
}

/**
 * The small second line of a host screen row (extrachill#2221): where the
 * name came from (the band, or the ticket vendor) and who added it, e.g.
 * "Slim S.O.U.L. · Added by Gardner". Standing-list rows already read
 * "Name (Venue list)", and a vendor's buyers sit under that vendor's list
 * heading, so they skip the source.
 *
 * @param array $row extrachill_events_guest_list_door_rows() row.
 * @return string '' when there is nothing to say.
 */
function extrachill_events_door_row_meta( array $row ): string {
	$parts  = array();
	$source = empty( $row['owner_list'] ) ? trim( (string) ( $row['source'] ?? '' ) ) : '';
	// A vendor's buyers already sit under that vendor's list heading.
	if ( '' !== $source && (string) ( $row['door_list'] ?? '' ) !== $source ) {
		$parts[] = $source;
	}
	$added_by = trim( (string) ( $row['added_by'] ?? '' ) );
	if ( '' !== $added_by ) {
		/* translators: %s: name of the host who added the guest. */
		$parts[] = sprintf( __( 'Added by %s', 'extrachill-events' ), $added_by );
	}

	return implode( ' · ', $parts );
}

/**
 * Heading for one host screen section (extrachill#1143).
 *
 * @param array $section extrachill_events_door_list_sections() item.
 * @return string
 */
function extrachill_events_door_section_title( array $section ): string {
	switch ( (string) ( $section['kind'] ?? '' ) ) {
		case 'list':
		case 'owner':
			return (string) ( $section['name'] ?? '' );
		case 'tickets':
			return __( 'Extra Chill tickets', 'extrachill-events' );
		case 'eventbrite':
			return __( 'Eventbrite', 'extrachill-events' );
		default:
			return __( 'Guest list', 'extrachill-events' );
	}
}

/**
 * The host's named door lists on an event (extrachill#1143), for the
 * "Add to list" suggestions.
 *
 * @param array[] $sections extrachill_events_door_list_sections() result.
 * @return string[]
 */
function extrachill_events_door_named_lists( array $sections ): array {
	$names = array();
	foreach ( $sections as $section ) {
		if ( 'list' === ( $section['kind'] ?? '' ) ) {
			$names[] = (string) $section['name'];
		}
	}

	return $names;
}

/**
 * Door rows collapsed into one entry per party (extrachill#2178).
 *
 * Rows that share a `door_group` (a primary with its "+N" rows, or one
 * ticket order under one name; see extrachill_events_sort_guest_rows())
 * become one group, primary first, so the door shows "Mike" once with
 * "X of N in" and Check in one more. Every other row is a group of one.
 * Group order follows the list.
 *
 * @param array[] $door_rows extrachill_events_guest_list_door_rows() result.
 * @return array[][] Groups of rows.
 */
function extrachill_events_guest_list_door_groups( array $door_rows ): array {
	$groups = array();
	$keys   = array();
	foreach ( array_values( $door_rows ) as $index => $row ) {
		$group = (string) ( $row['door_group'] ?? '' );
		$key   = '' !== $group ? 'group-' . $group : 'row-' . $index;
		if ( ! isset( $keys[ $key ] ) ) {
			$keys[ $key ] = count( $groups );
			$groups[]     = array();
		}
		$groups[ $keys[ $key ] ][] = $row;
	}

	return $groups;
}

/**
 * Accounts marked Going with no pass to check in (extrachill-events#879):
 * every RSVP on an event without a perk, or a Going without a pass. They
 * are not on the check-in list, so the host tools list them for planning.
 * Cancelled RSVPs (revoked passes) are left out.
 *
 * @param array[] $door_rows extrachill_events_get_door_list_rows()['door_rows'].
 * @return array[] Each attendee row as given: display_name, marked_at, user_id.
 */
function extrachill_events_guest_list_going_rows( array $door_rows ): array {
	return array_values(
		array_filter(
			$door_rows,
			static function ( $row ) {
				return 'attendee' === ( $row['kind'] ?? '' ) && '' === (string) ( $row['pass_status'] ?? '' );
			}
		)
	);
}

/**
 * Guest list settings markup for Manage staffing (extrachill#1702, #2221):
 * the guest list panel (settings, counts, share link and QR, add a guest,
 * band invites and requests) and the owner's-list panels, which used to
 * sit in a separate Host tools disclosure. Each renderer checks the
 * viewer's authority itself.
 *
 * @param int $event_id Event post ID.
 * @return string
 */
function extrachill_events_guest_list_host_tools_html( int $event_id ): string {
	ob_start();
	if ( function_exists( 'extrachill_events_render_guest_list_management' ) ) {
		extrachill_events_render_guest_list_management( $event_id, true );
	}
	if ( function_exists( 'extrachill_events_render_owner_guest_lists' ) ) {
		extrachill_events_render_owner_guest_lists( $event_id );
	}
	return (string) ob_get_clean();
}

/**
 * Ticket vendor import markup for Import list (extrachill#2221): the
 * Eventbrite / Wholly Ticket buyer spreadsheet upload, so every way onto
 * the door is in one Import list.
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
 * Drop the site-wide footer extras from the host screen (extrachill#2221):
 * the community "online now / members" widget and "Back to Events
 * Calendar". The host screen has its own Back to event button. Other pages
 * keep both.
 */
function extrachill_events_host_screen_drop_site_chrome(): void {
	remove_action( 'extrachill_before_footer', 'extrachill_users_display_online_stats' );
	remove_action( 'extrachill_above_footer', 'extrachill_display_back_to_home_link', 20 );
}

/**
 * Render the host screen on /guest-list (extrachill#1246, #1702, #2185,
 * #2221): Back to event, the date and time, the show title and flyer, the
 * action row (guest list switch, Import list, Manage staffing), the
 * check-in lists with Check in buttons and one find-a-name box across all
 * of them, then Import list (names, photo, file, the ticket vendor import
 * and the Bands line) and Manage staffing (team, guest list settings,
 * share link, bands, owner's lists). Check-in posts to the extrachill/redeem-event-pass
 * ability (and its manager permission check and REST nonce) through the
 * `extrachill/events` rsvp-pass piece; copy, confirm, and filter come from
 * its guest-list-management piece (extrachill#2030).
 *
 * Renders nothing unless the current user manages the event.
 *
 * @param int $event_id Event post ID.
 */
function extrachill_events_render_guest_list_door( int $event_id ): void {
	if ( ! extrachill_events_user_can_manage_event( get_current_user_id(), $event_id ) ) {
		return;
	}

	// Check in (rsvp-pass piece); find a name, Remove confirms, and the host
	// tools' copy buttons (guest-list-management piece).
	extrachill_events_rsvp_pass_interactivity();
	extrachill_events_guest_list_management_interactivity( __( 'Share link copied.', 'extrachill-events' ) );
	$door_context = array(
		'eventId'          => $event_id,
		'doorQuery'        => '',
		'doorVisible'      => array(),
		'doorFilterStatus' => '',
	);

	$door_list       = extrachill_events_get_door_list_rows( $event_id );
	$door_rows       = extrachill_events_guest_list_door_rows( $door_list['door_rows'] );
	$door_sections   = extrachill_events_door_list_sections( $door_rows );
	$door_lists      = extrachill_events_door_named_lists( $door_sections );
	$going_rows      = extrachill_events_guest_list_going_rows( $door_list['door_rows'] );
	$has_guest_list  = extrachill_events_has_guest_list_page( $event_id );
	$event_title     = (string) get_the_title( $event_id );
	$host_tools_html = extrachill_events_guest_list_host_tools_html( $event_id );
	$import_html     = extrachill_events_guest_list_ticket_import_html( $event_id );
	$door_bands      = extrachill_events_host_screen_bands( $event_id );
	// Top of the screen and the action row (extrachill#2185).
	$heading       = extrachill_events_host_screen_heading( $event_id );
	$guest_list_on = extrachill_events_perk_enabled( $event_id );
	$team          = extrachill_events_host_screen_team( $event_id );
	$show_staffing = null !== $team || '' !== trim( $host_tools_html );
	$open_section  = extrachill_events_host_screen_open_section();
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only confirmation after our own redirect.
	$staff_notice = isset( $_GET['ec_staff'] ) ? sanitize_key( wp_unslash( $_GET['ec_staff'] ) ) : '';
	// Sales report, door list downloads and the Buy tickets QR (extrachill#1746).
	$buy_tickets_url     = function_exists( 'extrachill_events_door_buy_tickets_url' ) ? extrachill_events_door_buy_tickets_url( $event_id ) : '';
	$buy_tickets_qr      = '' !== $buy_tickets_url ? extrachill_events_buy_tickets_qr_url( $event_id ) : '';
	$ticket_report       = function_exists( 'extrachill_events_door_ticket_report' ) ? extrachill_events_door_ticket_report( $event_id ) : null;
	$door_list_csv_url   = function_exists( 'extrachill_events_door_list_csv_url' ) ? extrachill_events_door_list_csv_url( $event_id ) : '';
	$door_list_print_url = function_exists( 'extrachill_events_door_list_print_url' ) ? extrachill_events_door_list_print_url( $event_id ) : '';

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only counts after the add redirect.
	$added_summary = isset( $_GET['ec_names_added'] ) ? sanitize_text_field( wp_unslash( $_GET['ec_names_added'] ) ) : '';
	$added_counts  = preg_match( '/^(\d+)\.(\d+)\.(\d+)$/', $added_summary, $added_match ) ? array_map( 'intval', array_slice( $added_match, 1 ) ) : null;
	// Names read from a photo, shown once in the Add names box for review (extrachill#2175).
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only flag; the names are keyed to the current host.
	$image_review = isset( $_GET['ec_image_names'] ) && function_exists( 'extrachill_events_take_guest_list_image_review' ) ? extrachill_events_take_guest_list_image_review( $event_id ) : null;

	ob_start();
	include EXTRACHILL_EVENTS_PLUGIN_DIR . 'templates/guest-list-door.php';
	echo extrachill_events_interactivity_render( (string) ob_get_clean() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the template.
}
