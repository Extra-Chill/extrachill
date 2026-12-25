<?php
/**
 * Door view on /guest-list and its setup sibling (extrachill#1246, #1702,
 * #2231).
 *
 * Decides who may open /guest-list and which view they get, renders the
 * door view, and puts the one "Guest / Attendee Check-In" button on the
 * event page for managers.
 *
 * The door view (`/guest-list`, for hosts and door staff) is check-in
 * only: a compact Back to event link, a sticky header with the show's name
 * and time, "N of M in" counted in people, and the guest list's on/off
 * status, then one Find a name box over named A to Z sections (the guest
 * list first), each with its own "X of Y in". Checked-in names are dimmed
 * and sorted to the end of their section. One Setup link, only for people
 * who may set the show up (extrachill_events_user_can_set_up_event()).
 *
 * Everything else (Import list, Team, Bands, Guest list settings, Share
 * link & QR, Owner's list, Sales report & download) lives on
 * `/guest-list/setup/` (inc/core/guest-list-setup.php). Ticket pricing,
 * types and codes are on neither: they have their own ticket setup page.
 *
 * @package ExtraChillEvents
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use ExtraChillEvents\Abilities\TicketAbilities;

require_once __DIR__ . '/interactivity-rsvp-pass.php';
require_once __DIR__ . '/guest-list-sort.php';
require_once __DIR__ . '/guest-list-host-screen.php';
require_once __DIR__ . '/guest-list-setup.php';

/**
 * Whether a viewer may open an event's /guest-list page (extrachill#1702).
 *
 * Guests get exactly the existing rule, extrachill_events_has_guest_list_page():
 * an enabled perk or tickets. Anyone who manages the event can always open
 * it, so they can reach the host screen and turn the guest list on from
 * there even when the perk is off and there are no tickets.
 *
 * @param int    $event_id Event post ID.
 * @param int    $user_id  Viewer user ID (0 when logged out).
 * @param string $subview  Requested host screen, if any.
 * @return bool
 */
function extrachill_events_user_can_reach_guest_list_page( int $event_id, int $user_id, string $subview = '' ): bool {
	if ( $event_id <= 0 ) {
		return false;
	}

	if ( 'tickets' === $subview && extrachill_events_user_can_set_up_tickets( $user_id, $event_id ) ) {
		return true;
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

/** Link artists to their ticket setup from the published show. */
function extrachill_events_render_artist_ticket_setup_button( int $event_id ): void {
	$user_id = get_current_user_id();
	if ( ! function_exists( 'ec_is_events_site' ) || ! ec_is_events_site() || ! class_exists( TicketAbilities::class )
		|| ! TicketAbilities::can_set_up_as_artist( $user_id, $event_id ) || extrachill_events_user_can_set_up_event( $user_id, $event_id ) ) {
		return;
	}
	?>
	<a class="button-2 button-medium" href="<?php echo esc_url( extrachill_events_ticket_setup_url( $event_id ) ); ?>"><?php esc_html_e( 'Set up tickets', 'extrachill-events' ); ?></a>
	<?php
}
add_action( 'data_machine_events_action_buttons', 'extrachill_events_render_artist_ticket_setup_button', 5 );

/** Ticket setup is also available to eligible artists on their own shows. */
function extrachill_events_user_can_set_up_tickets( int $user_id, int $event_id ): bool {
	return extrachill_events_user_can_set_up_event( $user_id, $event_id )
		|| ( class_exists( TicketAbilities::class ) && TicketAbilities::can_set_up_as_artist( $user_id, $event_id ) );
}

/**
 * Whether a viewer may set the show up (extrachill#2231): open
 * /guest-list/setup/ and see the door view's Setup link.
 *
 * Narrower than extrachill_events_user_can_manage_event(), which also lets
 * door staff (non-owner team members added through Add team member) work
 * the door. Setting up needs one of: site admin, edit rights on the event,
 * or the right to manage the members of the show's venue or promoter team
 * (team owners). Door-staff-only users never see Setup.
 *
 * @param int $user_id  Viewer user ID.
 * @param int $event_id Event post ID.
 * @return bool
 */
function extrachill_events_user_can_set_up_event( int $user_id, int $event_id ): bool {
	if ( $user_id < 1 || ! extrachill_events_user_can_manage_event( $user_id, $event_id ) ) {
		return false;
	}

	$allowed = user_can( $user_id, 'manage_options' ) || user_can( $user_id, 'manage_network_options' ) || user_can( $user_id, 'edit_post', $event_id );
	if ( ! $allowed ) {
		$term_capabilities = array(
			'venue'    => 'ec_manage_venue_members',
			'promoter' => 'ec_manage_promoter_members',
		);
		foreach ( $term_capabilities as $taxonomy => $capability ) {
			$terms = wp_get_post_terms( $event_id, $taxonomy );
			foreach ( is_wp_error( $terms ) ? array() : (array) $terms as $term ) {
				if ( user_can( $user_id, $capability, (int) $term->term_id ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Term-scoped meta-capability mapped by TeamCapabilities.
					$allowed = true;
					break 2;
				}
			}
		}
	}

	/**
	 * Filter whether a user may open the guest list setup screen.
	 *
	 * @param bool $allowed  Whether the user may set the show up.
	 * @param int  $user_id  Viewer user ID.
	 * @param int  $event_id Event post ID.
	 */
	return (bool) apply_filters( 'extrachill_events_user_can_set_up_event', $allowed, $user_id, $event_id );
}

/**
 * Seconds after a check-in when anyone working the door may undo it
 * (extrachill#2391).
 */
const EXTRACHILL_EVENTS_UNDO_CHECK_IN_WINDOW = 120;

/**
 * Whether a user may undo one check-in at the door (extrachill#2391).
 *
 * A mis-tap gets fixed from the phone: whoever made the check-in may undo
 * it, anyone working this door may undo it for a short window after it
 * happened (EXTRACHILL_EVENTS_UNDO_CHECK_IN_WINDOW), and people who may set
 * the show up (owners and managers) may undo any check-in. Never more than
 * extrachill_events_user_can_manage_event(), the redeem-event-pass gate.
 *
 * @param int    $user_id       Door user ID.
 * @param int    $event_id      Event post ID.
 * @param string $checked_in_at Check-in time, MySQL UTC datetime.
 * @param int    $checked_in_by User who made the check-in, 0 when unknown.
 * @return bool
 */
function extrachill_events_user_can_undo_check_in( int $user_id, int $event_id, string $checked_in_at, int $checked_in_by ): bool {
	if ( $user_id < 1 || ! extrachill_events_user_can_manage_event( $user_id, $event_id ) ) {
		return false;
	}

	if ( $checked_in_by === $user_id || extrachill_events_user_can_set_up_event( $user_id, $event_id ) ) {
		return true;
	}

	$at = '' !== $checked_in_at ? strtotime( $checked_in_at . ' UTC' ) : false;
	if ( false === $at ) {
		return false;
	}

	/**
	 * Filter the seconds after a check-in when any door staff may undo it.
	 *
	 * @param int $window   Seconds.
	 * @param int $event_id Event post ID.
	 */
	$window = (int) apply_filters( 'extrachill_events_undo_check_in_window', EXTRACHILL_EVENTS_UNDO_CHECK_IN_WINDOW, $event_id );

	return time() - $at <= $window;
}

/**
 * Which /guest-list view a viewer gets (extrachill#1246, #2231).
 *
 * - door:         someone who manages the event (hosts and door staff): the
 *                 check-in view.
 * - setup:        /guest-list/setup/ for someone who may set the show up.
 * - tickets:      /guest-list/tickets/ (ticket pricing, types and codes)
 *                 for setup managers and eligible artist submitters.
 * - claim:        password mode: name and password in, pass out.
 * - host_managed: host_list mode: a "the host manages this list" notice.
 *                 No password prompt; pass links still open their pass.
 * - going:        going mode: mark Going on the event page for a pass.
 * - pass_only:    no guest list (a ticket-only event): pass links only.
 *
 * Door staff asking for setup or tickets get the door view.
 *
 * @param int    $event_id Event post ID.
 * @param int    $user_id  Viewer user ID (0 when logged out).
 * @param string $subview  extrachill_events_guest_list_subview(): '', 'setup' or 'tickets'.
 * @return string
 */
function extrachill_events_guest_list_page_view( int $event_id, int $user_id, string $subview = '' ): string {
	if ( 'tickets' === $subview && extrachill_events_user_can_set_up_tickets( $user_id, $event_id ) ) {
		return 'tickets';
	}

	if ( $user_id > 0 && function_exists( 'extrachill_events_user_can_manage_event' ) && extrachill_events_user_can_manage_event( $user_id, $event_id ) ) {
		if ( 'setup' === $subview && extrachill_events_user_can_set_up_event( $user_id, $event_id ) ) {
			return $subview;
		}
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
 * Rows the door view lists: everyone holding a pass that checks in at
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
		$row['checked_in_by'] = (int) ( $row['checked_in_by'] ?? 0 );
		$row['checked_in']    = 'redeemed' === $status;
		// The row's first line is the name alone; the source (band, vendor)
		// moves to its small second line (extrachill#2221).
		$row['name'] = 'attendee' === ( $row['kind'] ?? '' ) ? (string) ( $row['display_name'] ?? '' ) : (string) ( $row['door_name'] ?? $row['label'] );

		$rows[] = $row;
	}

	return $rows;
}

/**
 * Mark the checked-in door rows this viewer may undo (extrachill#2391):
 * each row gains `can_undo` (extrachill_events_user_can_undo_check_in()).
 * Rows not checked in never can.
 *
 * @param array[] $rows     extrachill_events_guest_list_door_rows() rows.
 * @param int     $user_id  Door user ID.
 * @param int     $event_id Event post ID.
 * @return array[]
 */
function extrachill_events_door_rows_with_undo( array $rows, int $user_id, int $event_id ): array {
	foreach ( $rows as $index => $row ) {
		$rows[ $index ]['can_undo'] = ! empty( $row['checked_in'] )
			&& extrachill_events_user_can_undo_check_in( $user_id, $event_id, (string) ( $row['checked_in_at'] ?? '' ), (int) ( $row['checked_in_by'] ?? 0 ) );
	}
	return $rows;
}

/**
 * The source line of a door row (extrachill#2221, #2231): exactly one of
 * the vendor name (an imported buyer), the band name (a band's guest),
 * "Photo import" (read from a photo of a list), "Walk-up, added by X" (a
 * walk-up an owner or manager added, extrachill#2392, #2408), or "Added
 * by X" (a name a host typed in). Standing-list rows already read "Name (Venue list)",
 * and accounts, tickets, and rows with nothing to say get no line.
 *
 * @param array $row extrachill_events_guest_list_door_rows() row.
 * @return string '' when there is nothing to say.
 */
function extrachill_events_door_row_meta( array $row ): string {
	if ( ! empty( $row['owner_list'] ) || 'attendee' === ( $row['kind'] ?? '' ) || 'ticket' === ( $row['source_kind'] ?? '' ) ) {
		return '';
	}
	if ( ! empty( $row['photo_import'] ) ) {
		return __( 'Photo import', 'extrachill-events' );
	}
	// Added and checked in at the door (extrachill#2392), with the owner or
	// manager who did it (extrachill#2408), so walk-ups can be audited later.
	if ( ! empty( $row['walk_up'] ) ) {
		$added_by = trim( (string) ( $row['added_by'] ?? '' ) );
		return '' !== $added_by
			/* translators: %s: name of the owner or manager who added the walk-up. */
			? sprintf( __( 'Walk-up, added by %s', 'extrachill-events' ), $added_by )
			: __( 'Walk-up', 'extrachill-events' );
	}
	// A vendor's name or a band's name.
	$source = trim( (string) ( $row['source'] ?? '' ) );
	if ( '' !== $source ) {
		return $source;
	}
	$added_by = trim( (string) ( $row['added_by'] ?? '' ) );
	if ( '' !== $added_by ) {
		/* translators: %s: name of the host who added the guest. */
		return sprintf( __( 'Added by %s', 'extrachill-events' ), $added_by );
	}

	return '';
}

/**
 * A check-in time as the door reads it ("10:42 pm"), in the site's time
 * zone and time format (extrachill#2387).
 *
 * @param string $checked_in_at MySQL UTC datetime.
 * @return string '' when there is no time.
 */
function extrachill_events_door_time( string $checked_in_at ): string {
	if ( '' === $checked_in_at ) {
		return '';
	}
	$format = function_exists( 'get_option' ) ? (string) get_option( 'time_format' ) : '';
	$format = '' !== $format ? $format : 'g:i a';
	if ( function_exists( 'mysql2date' ) && function_exists( 'get_date_from_gmt' ) ) {
		return (string) mysql2date( $format, get_date_from_gmt( $checked_in_at ) );
	}
	$timestamp = strtotime( $checked_in_at . ' UTC' );

	return false === $timestamp ? '' : gmdate( $format, $timestamp );
}

/**
 * Where a door row came from, for its ALREADY IN line (extrachill#2387):
 * the row's source line (vendor, band, "Photo import", "Walk-up, added by
 * X", "Added by X"), else the section it sits in ("Guest list", a named list, "Extra Chill
 * tickets").
 *
 * @param array  $row           extrachill_events_guest_list_door_rows() row.
 * @param string $section_title extrachill_events_door_section_title() of the row's section.
 * @return string
 */
function extrachill_events_door_row_source( array $row, string $section_title = '' ): string {
	$meta = extrachill_events_door_row_meta( $row );

	return '' !== $meta ? $meta : trim( $section_title );
}

/**
 * "Checked in 10:42 pm · Wholly Ticket" under ALREADY IN (extrachill#2387).
 * Either part may be missing; with neither it reads "Checked in".
 *
 * @param string $time   extrachill_events_door_time() result.
 * @param string $source extrachill_events_door_row_source() result.
 * @return string
 */
function extrachill_events_door_checked_in_text( string $time, string $source ): string {
	$text = '' !== $time
		/* translators: %s: check-in time. */
		? sprintf( __( 'Checked in %s', 'extrachill-events' ), $time )
		: __( 'Checked in', 'extrachill-events' );

	return '' !== $source ? $text . ' · ' . $source : $text;
}

/**
 * The ALREADY IN line for checked-in door rows (extrachill#2387): the
 * latest check-in time among them and where the first came from.
 *
 * @param array[] $rows          Checked-in door rows, primary first.
 * @param string  $section_title extrachill_events_door_section_title() of their section.
 * @return string
 */
function extrachill_events_door_rows_checked_in_text( array $rows, string $section_title = '' ): string {
	$latest = '';
	foreach ( $rows as $row ) {
		$at = (string) ( $row['checked_in_at'] ?? '' );
		if ( $at > $latest ) {
			$latest = $at;
		}
	}
	$first = array_values( $rows )[0] ?? array();

	return extrachill_events_door_checked_in_text( extrachill_events_door_time( $latest ), extrachill_events_door_row_source( $first, $section_title ) );
}

/**
 * The band a door row came from (extrachill#2389): its folded name, or ''
 * for anyone a band did not add. Find a name matches it, so typing the
 * band's name finds every one of its guests.
 *
 * @param array $row extrachill_events_guest_list_door_rows() row.
 * @return string Folded band name, '' when the row is not a band guest.
 */
function extrachill_events_door_row_band( array $row ): string {
	if ( 'band' !== ( $row['source_kind'] ?? '' ) ) {
		return '';
	}

	return extrachill_events_normalize_guest_name( (string) ( $row['source'] ?? '' ) );
}

/**
 * Each band's door usage (extrachill#2389), so door staff can answer "I'm
 * with the band" with "Door Test Band · 8 of 8 in": people checked in out
 * of the band's spots. The spots are the band's cap
 * (extrachill_events_guest_list_party_cap(), in each row's `party_spots`)
 * or, with allotments off or more names than spots, the names it added.
 *
 * @param array[] $rows extrachill_events_guest_list_door_rows() rows.
 * @return array<string, array{name: string, in: int, total: int}> Keyed by extrachill_events_door_row_band().
 */
function extrachill_events_door_band_counts( array $rows ): array {
	$bands = array();
	foreach ( $rows as $row ) {
		$key = extrachill_events_door_row_band( (array) $row );
		if ( '' === $key ) {
			continue;
		}
		if ( ! isset( $bands[ $key ] ) ) {
			$bands[ $key ] = array(
				'name'  => trim( (string) $row['source'] ),
				'in'    => 0,
				'names' => 0,
				'spots' => 0,
			);
		}
		++$bands[ $key ]['names'];
		if ( ! empty( $row['checked_in'] ) ) {
			++$bands[ $key ]['in'];
		}
		if ( isset( $row['party_spots'] ) ) {
			$bands[ $key ]['spots'] = max( $bands[ $key ]['spots'], (int) $row['party_spots'] );
		}
	}

	$counts = array();
	foreach ( $bands as $key => $band ) {
		$counts[ $key ] = array(
			'name'  => $band['name'],
			'in'    => $band['in'],
			'total' => max( $band['names'], $band['spots'] ),
		);
	}

	return $counts;
}

/**
 * People in and on the list (extrachill#2231). Every pass is one person:
 * each ticket of a multi-ticket order and each plus-one counts on its own.
 *
 * @param array[] $rows extrachill_events_guest_list_door_rows() rows.
 * @return array{in: int, total: int}
 */
function extrachill_events_door_headcount( array $rows ): array {
	$in = 0;
	foreach ( $rows as $row ) {
		if ( ! empty( $row['checked_in'] ) ) {
			++$in;
		}
	}

	return array(
		'in'    => $in,
		'total' => count( $rows ),
	);
}

/**
 * "N of M in" for a headcount (extrachill#2231).
 *
 * @param array{in: int, total: int} $count extrachill_events_door_headcount() result.
 * @return string
 */
function extrachill_events_door_headcount_text( array $count ): string {
	/* translators: 1: people checked in, 2: people on the list. */
	return sprintf( __( '%1$d of %2$d in', 'extrachill-events' ), (int) $count['in'], (int) $count['total'] );
}

/**
 * Heading for one door section (extrachill#1143).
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
 * A section's groups with the ones fully checked in moved to the end
 * (extrachill#2231), each half keeping its A to Z order. They stay on the
 * page, dimmed, so Find a name still finds them.
 *
 * @param array[] $rows One section's rows.
 * @return array[][] Groups of rows.
 */
function extrachill_events_door_section_groups( array $rows ): array {
	$waiting = array();
	$in      = array();
	foreach ( extrachill_events_guest_list_door_groups( $rows ) as $group ) {
		if ( extrachill_events_door_group_is_in( $group ) ) {
			$in[] = $group;
		} else {
			$waiting[] = $group;
		}
	}

	return array_merge( $waiting, $in );
}

/**
 * Whether every pass in a group has checked in.
 *
 * @param array[] $group Rows of one group.
 * @return bool
 */
function extrachill_events_door_group_is_in( array $group ): bool {
	foreach ( $group as $row ) {
		if ( empty( $row['checked_in'] ) ) {
			return false;
		}
	}

	return array() !== $group;
}

/**
 * Accounts marked Going with no pass to check in (extrachill-events#879):
 * every RSVP on an event without a perk, or a Going without a pass. They
 * are not on the check-in list, so the setup screen lists them for
 * planning. Cancelled RSVPs (revoked passes) are left out.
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
 * Drop the site-wide footer extras from the setup and ticket screens
 * (extrachill#2221): the community "online now / members" widget and "Back
 * to Events Calendar". The door view has no theme header or footer at all
 * (extrachill#2231). Other pages keep both.
 */
function extrachill_events_host_screen_drop_site_chrome(): void {
	remove_action( 'extrachill_before_footer', 'extrachill_users_maybe_display_online_stats' );
	remove_action( 'extrachill_above_footer', 'extrachill_display_back_to_home_link', 20 );
}

/**
 * Hide the admin bar on the door view (extrachill#2231): the door is a
 * phone screen, and the bar would sit over the sticky header.
 */
function extrachill_events_door_view_hide_admin_bar(): void {
	show_admin_bar( false );
	remove_action( 'wp_head', '_admin_bar_bump_cb' );
	remove_action( 'wp_enqueue_scripts', 'wp_enqueue_admin_bar_bump_styles' );
	remove_action( 'wp_enqueue_scripts', 'wp_enqueue_admin_bar_header_styles' );
	remove_action( 'wp_body_open', 'wp_admin_bar_render', 0 );
	remove_action( 'wp_footer', 'wp_admin_bar_render', 1000 );
}

/**
 * Print the door view as its own minimal document (extrachill#2231): no
 * theme header, footer, breadcrumbs or community widgets, but wp_head()
 * and wp_footer() so the stylesheets and interactivity modules load. The
 * door markup is rendered first, so everything it enqueues lands in
 * <head>.
 *
 * @param int $event_id Event post ID.
 */
function extrachill_events_render_door_document( int $event_id ): void {
	extrachill_events_door_view_hide_admin_bar();
	ob_start();
	extrachill_events_render_guest_list_door( $event_id );
	$door_html = (string) ob_get_clean();
	?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<?php wp_head(); ?>
</head>
<body <?php body_class( 'ec-door-page' ); ?>>
	<?php wp_body_open(); ?>
	<main class="ec-guest-list-page">
		<?php echo $door_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by templates/guest-list-door.php. ?>
	</main>
	<?php wp_footer(); ?>
</body>
</html>
	<?php
}

/**
 * Render the door view on /guest-list (extrachill#1246, #1702, #2231): a
 * compact Back to event link, the sticky header (show name and time,
 * "N of M in", guest list on/off), Find a name, and the named A to Z
 * sections with Check in, Check in one more, Name the rest, and Remove in
 * More. One Setup link for people who may set the show up. No setup forms.
 *
 * Check-in posts to the extrachill/redeem-event-pass ability (and its
 * manager permission check and REST nonce) through the `extrachill/events`
 * rsvp-pass piece; Find a name, Remove confirms and the live counts come
 * from its guest-list-management piece (extrachill#2030).
 *
 * Renders nothing unless the current user manages the event.
 *
 * @param int $event_id Event post ID.
 */
function extrachill_events_render_guest_list_door( int $event_id ): void {
	$user_id = (int) get_current_user_id();
	if ( ! extrachill_events_user_can_manage_event( $user_id, $event_id ) ) {
		return;
	}

	// Check in (rsvp-pass piece); find a name and Remove confirms
	// (guest-list-management piece).
	extrachill_events_rsvp_pass_interactivity();
	extrachill_events_guest_list_management_interactivity( __( 'Share link copied.', 'extrachill-events' ) );
	// Scan with camera on the Scan a ticket form (extrachill#2360).
	extrachill_events_door_camera_interactivity();
	// Only owners and managers may add a walk-up (extrachill#2408); door
	// staff get "Not on the list" with no add button.
	$can_set_up   = extrachill_events_user_can_set_up_event( $user_id, $event_id );
	$can_walk_up  = $can_set_up;
	$door_context = array(
		'eventId'           => $event_id,
		'doorQuery'         => '',
		'doorVisible'       => array(),
		'doorFilterStatus'  => '',
		// Walk-up add on no match (extrachill#2392), owners and managers only (extrachill#2408).
		'canWalkUp'         => $can_walk_up,
		'doorWalkUpName'    => '',
		'doorWalkUpLabel'   => '',
		'doorWalkUpBusy'    => false,
		'doorWalkUpDone'    => false,
		'doorWalkUpError'   => false,
		'doorWalkUpMessage' => '',
	);

	$door_list      = extrachill_events_get_door_list_rows( $event_id );
	$door_rows      = extrachill_events_door_rows_with_undo( extrachill_events_guest_list_door_rows( $door_list['door_rows'] ), $user_id, $event_id );
	$door_sections  = extrachill_events_door_list_sections( $door_rows );
	$door_count     = extrachill_events_door_headcount( $door_rows );
	$door_bands     = extrachill_events_door_band_counts( $door_rows );
	$has_guest_list = extrachill_events_has_guest_list_page( $event_id );
	$event_title    = (string) get_the_title( $event_id );
	$heading        = extrachill_events_host_screen_heading( $event_id );
	$guest_list_on  = extrachill_events_perk_enabled( $event_id );
	$setup_url      = $can_set_up ? extrachill_events_guest_list_setup_url( $event_id ) : '';

	ob_start();
	include EXTRACHILL_EVENTS_PLUGIN_DIR . 'templates/guest-list-door.php';
	echo extrachill_events_interactivity_render( (string) ob_get_clean() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the template.
}
