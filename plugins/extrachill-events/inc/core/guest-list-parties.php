<?php
/**
 * Guest List Parties (extrachill#1128)
 *
 * A venue or promoter host invites a band or artist management to fill
 * guest list spots for one event. The party gets an emailed private link
 * (inc/core/guest-list-invite-page.php) and adds guest names through it
 * with no password and no account. Every name is an ordinary account-less
 * guest list pass (see extrachill_events_add_guest_list_name()) tagged with
 * the party, so it counts against the event's spots, scans at the door, and
 * shows on the door list as "Jake (Slim S.O.U.L.)".
 *
 * Allotments are off by default: parties are limited only by the event's
 * overall capacity. With allotments on, each party is also capped at its
 * own allotment; a party with no allotment set can add no one until the
 * host sets one (fail closed, so turning allotments on always means control).
 *
 * Spots per member (extrachill#2177): instead of a flat number, a host can
 * give a band a member count and spots per member ("2 spots per member").
 * The band's allotment is then members x spots per member; an explicit
 * allotment always overrides it.
 *
 * Revoking a party kills its link. Names it already added stay on the list;
 * the host takes them off one by one from the door list.
 *
 * Authorization for host actions is the caller's job (the abilities check
 * extrachill_events_user_can_manage_event()); party actions are gated by
 * the invite token alone.
 *
 * @package ExtraChillEvents
 */

use ExtraChillEvents\Core\GuestListPartiesTable;
use ExtraChillEvents\Core\RsvpPassesTable;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Endpoint slug for the party's private page, appended to the event permalink. */
const EXTRACHILL_EVENTS_GUEST_INVITE_ENDPOINT = 'guest-invite';

/**
 * Private link that opens a party's add-names page.
 *
 * @param int    $event_id Event post ID.
 * @param string $token    Raw invite token.
 * @return string
 */
function extrachill_events_guest_list_party_invite_url( int $event_id, string $token ): string {
	return trailingslashit( (string) get_permalink( get_post( $event_id ) ) ) . EXTRACHILL_EVENTS_GUEST_INVITE_ENDPOINT . '/' . rawurlencode( $token ) . '/';
}

/**
 * The storage layer is loaded and installed.
 *
 * @return bool
 */
function extrachill_events_guest_list_parties_available(): bool {
	return class_exists( GuestListPartiesTable::class ) && class_exists( RsvpPassesTable::class );
}

/**
 * The error for a temporarily missing storage layer.
 *
 * @return WP_Error
 */
function extrachill_events_guest_list_parties_unavailable_error(): WP_Error {
	return new WP_Error( 'guest_list_unavailable', __( 'The guest list is temporarily unavailable.', 'extrachill-events' ), array( 'status' => 503 ) );
}

/**
 * Normalize a party name or guest name: trimmed, plain text, 100 chars.
 *
 * @param string $name Raw name.
 * @return string
 */
function extrachill_events_guest_list_clean_name( string $name ): string {
	$name = trim( sanitize_text_field( $name ) );
	return function_exists( 'mb_substr' ) ? mb_substr( $name, 0, 100 ) : substr( $name, 0, 100 );
}

/**
 * A party's spot cap right now.
 *
 * @param int   $event_id Event post ID.
 * @param array $party    Party row.
 * @return int|null Null when allotments are off (only overall capacity applies).
 */
function extrachill_events_guest_list_party_cap( int $event_id, array $party ): ?int {
	if ( ! extrachill_events_guest_list_allotments_enabled( $event_id ) ) {
		return null;
	}

	return (int) GuestListPartiesTable::effective_allotment( $party );
}

/**
 * Validate optional per-member limits from host input (extrachill#2177).
 *
 * @param array $limits Any of `member_count`, `spots_per_member` (int or null).
 * @return array|WP_Error The cleaned limits (only keys given), or invalid_per_member.
 */
function extrachill_events_guest_list_clean_per_member( array $limits ) {
	$clean = array();
	foreach ( array( 'member_count', 'spots_per_member' ) as $key ) {
		if ( ! array_key_exists( $key, $limits ) ) {
			continue;
		}
		if ( null === $limits[ $key ] ) {
			$clean[ $key ] = null;
			continue;
		}
		$value = (int) $limits[ $key ];
		if ( $value < 0 || $value > 100000 ) {
			return new WP_Error( 'invalid_per_member', __( 'Members and spots per member must be between 0 and 100000.', 'extrachill-events' ), array( 'status' => 400 ) );
		}
		$clean[ $key ] = $value;
	}
	return $clean;
}

/**
 * Public shape of a party for hosts: never the token or its hash.
 *
 * @param int   $event_id Event post ID.
 * @param array $party    Party row.
 * @return array
 */
function extrachill_events_guest_list_party_summary( int $event_id, array $party ): array {
	$cap  = extrachill_events_guest_list_party_cap( $event_id, $party );
	$used = RsvpPassesTable::count_for_party( $event_id, (int) $party['id'] );

	return array(
		'party_id'         => (int) $party['id'],
		'name'             => (string) $party['name'],
		'email'            => (string) $party['email'],
		'status'           => (string) $party['status'],
		// Effective allotment: explicit, else members x spots per member (extrachill#2177).
		'allotment'        => GuestListPartiesTable::effective_allotment( $party ),
		'set_allotment'    => isset( $party['allotment'] ) ? (int) $party['allotment'] : null,
		'member_count'     => isset( $party['member_count'] ) ? (int) $party['member_count'] : null,
		'spots_per_member' => isset( $party['spots_per_member'] ) ? (int) $party['spots_per_member'] : null,
		'used'             => $used,
		'spots_left'       => null === $cap ? null : max( 0, $cap - $used ),
		'created_at'       => (string) ( $party['created_at'] ?? '' ),
		// Requests and submitted lists (extrachill#1129).
		'origin'           => (string) ( $party['origin'] ?? GuestListPartiesTable::ORIGIN_INVITE ),
		'requested_spots'  => isset( $party['requested_spots'] ) ? (int) $party['requested_spots'] : null,
		'request_note'     => (string) ( $party['request_note'] ?? '' ),
		'pending_names'    => RsvpPassesTable::count_pending_for_party( $event_id, (int) $party['id'] ),
	);
}

/**
 * Host invites a band or management to fill guest list spots.
 *
 * @param int      $event_id     Event post ID.
 * @param string   $name         Party name, e.g. "Slim S.O.U.L.".
 * @param string   $email        Where to send the private link.
 * @param int|null $allotment    Spots for this party. Required when allotments are on.
 * @param int      $host_user_id Inviting host.
 * @param array    $per_member   Optional `member_count`, `spots_per_member` (extrachill#2177). Both set stand in for the allotment.
 * @return array|WP_Error `{ party_id, name, email, allotment, member_count, spots_per_member, invite_url, emailed }` or an error.
 */
function extrachill_events_create_guest_list_party( int $event_id, string $name, string $email, ?int $allotment = null, int $host_user_id = 0, array $per_member = array() ) {
	$post = get_post( $event_id );
	if ( ! $post || 'data_machine_events' !== $post->post_type ) {
		return new WP_Error( 'event_not_found', __( 'The event could not be found.', 'extrachill-events' ), array( 'status' => 404 ) );
	}

	if ( ! extrachill_events_perk_enabled( $event_id ) || ! extrachill_events_guest_list_is_gated( $event_id ) ) {
		return new WP_Error( 'guest_list_unavailable', __( 'Turn on the guest list (host list or password mode) and save before inviting bands.', 'extrachill-events' ), array( 'status' => 409 ) );
	}

	$name = extrachill_events_guest_list_clean_name( $name );
	if ( '' === $name ) {
		return new WP_Error( 'party_name_required', __( 'Enter the band or management name.', 'extrachill-events' ), array( 'status' => 400 ) );
	}

	$email = sanitize_email( $email );
	if ( '' === $email || ! is_email( $email ) ) {
		return new WP_Error( 'invalid_email', __( 'Enter a valid email address to send the invite to.', 'extrachill-events' ), array( 'status' => 400 ) );
	}

	if ( null !== $allotment && $allotment < 0 ) {
		return new WP_Error( 'invalid_allotment', __( 'Spots must be 0 or more.', 'extrachill-events' ), array( 'status' => 400 ) );
	}
	$per_member = extrachill_events_guest_list_clean_per_member( $per_member );
	if ( is_wp_error( $per_member ) ) {
		return $per_member;
	}
	$effective = GuestListPartiesTable::effective_allotment( $per_member + array( 'allotment' => $allotment ) );
	if ( null === $effective && extrachill_events_guest_list_allotments_enabled( $event_id ) ) {
		return new WP_Error( 'allotment_required', __( 'Allotments are on: give this band a number of spots, or members and spots per member.', 'extrachill-events' ), array( 'status' => 400 ) );
	}

	if ( ! extrachill_events_guest_list_parties_available() ) {
		return extrachill_events_guest_list_parties_unavailable_error();
	}

	$created = GuestListPartiesTable::create( $event_id, $name, $email, $allotment, $host_user_id, array(), $per_member );
	if ( ! $created ) {
		return new WP_Error( 'party_invite_failed', __( 'The invite could not be saved. Try again.', 'extrachill-events' ), array( 'status' => 500 ) );
	}

	$party      = $created['party'];
	$invite_url = extrachill_events_guest_list_party_invite_url( $event_id, $created['token'] );
	$emailed    = extrachill_events_send_guest_list_party_invite_email( $event_id, $party, $invite_url );

	return array(
		'party_id'         => (int) $party['id'],
		'name'             => $name,
		'email'            => $email,
		'allotment'        => $effective,
		'member_count'     => $per_member['member_count'] ?? null,
		'spots_per_member' => $per_member['spots_per_member'] ?? null,
		'invite_url'       => $invite_url,
		'emailed'          => $emailed,
	);
}

/**
 * Host revokes an invite. The link stops working; names already added stay.
 *
 * @param int $event_id Event post ID.
 * @param int $party_id Party ID.
 * @return array|WP_Error `{ revoked: true, kept_guests }` or an error.
 */
function extrachill_events_revoke_guest_list_party( int $event_id, int $party_id ) {
	if ( ! extrachill_events_guest_list_parties_available() ) {
		return extrachill_events_guest_list_parties_unavailable_error();
	}

	if ( ! GuestListPartiesTable::revoke( $event_id, $party_id ) ) {
		return new WP_Error( 'party_not_revocable', __( 'That invite is not on this event, or was already revoked.', 'extrachill-events' ), array( 'status' => 404 ) );
	}

	// Names still waiting for approval (extrachill#1129) die with the invite.
	RsvpPassesTable::deny_pending_for_party( $event_id, $party_id );

	return array(
		'revoked'     => true,
		'kept_guests' => RsvpPassesTable::count_for_party( $event_id, $party_id ),
	);
}

/**
 * Host sets a party's allotment (null clears it).
 *
 * @param int      $event_id  Event post ID.
 * @param int      $party_id  Party ID.
 * @param int|null $allotment Spots.
 * @return array|WP_Error Party summary or an error.
 */
function extrachill_events_set_guest_list_party_allotment( int $event_id, int $party_id, ?int $allotment ) {
	return extrachill_events_set_guest_list_party_limits( $event_id, $party_id, array( 'allotment' => $allotment ) );
}

/**
 * Host sets a party's spot limits (extrachill#2177). Only the keys given
 * change; null clears one. The effective allotment is the explicit
 * allotment, else members x spots per member.
 *
 * @param int   $event_id Event post ID.
 * @param int   $party_id Party ID.
 * @param array $limits   Any of `allotment`, `member_count`, `spots_per_member` (int or null).
 * @return array|WP_Error Party summary or an error.
 */
function extrachill_events_set_guest_list_party_limits( int $event_id, int $party_id, array $limits ) {
	$allotment = array_key_exists( 'allotment', $limits ) ? $limits['allotment'] : null;
	if ( null !== $allotment && (int) $allotment < 0 ) {
		return new WP_Error( 'invalid_allotment', __( 'Spots must be 0 or more.', 'extrachill-events' ), array( 'status' => 400 ) );
	}

	$clean = extrachill_events_guest_list_clean_per_member( $limits );
	if ( is_wp_error( $clean ) ) {
		return $clean;
	}
	if ( array_key_exists( 'allotment', $limits ) ) {
		$clean['allotment'] = null === $allotment ? null : (int) $allotment;
	}

	if ( ! extrachill_events_guest_list_parties_available() ) {
		return extrachill_events_guest_list_parties_unavailable_error();
	}

	if ( ! GuestListPartiesTable::set_limits( $event_id, $party_id, $clean ) ) {
		return new WP_Error( 'party_not_found', __( 'That invite is not on this event.', 'extrachill-events' ), array( 'status' => 404 ) );
	}

	return extrachill_events_guest_list_party_summary( $event_id, (array) GuestListPartiesTable::find( $party_id ) );
}

/**
 * Host lists the parties invited to an event, with spots used.
 *
 * @param int $event_id Event post ID.
 * @return array|WP_Error `{ allotments_enabled, parties: [] }` or an error.
 */
function extrachill_events_list_guest_list_parties( int $event_id ) {
	if ( ! extrachill_events_guest_list_parties_available() ) {
		return extrachill_events_guest_list_parties_unavailable_error();
	}

	$parties = array();
	foreach ( GuestListPartiesTable::list_for_event( $event_id ) as $party ) {
		$parties[] = extrachill_events_guest_list_party_summary( $event_id, $party );
	}

	return array(
		'allotments_enabled' => extrachill_events_guest_list_allotments_enabled( $event_id ),
		'parties'            => $parties,
	);
}

/**
 * Resolve an invite token to its active party.
 *
 * @param string $token Raw invite token.
 * @return array|WP_Error Party row, or invalid_invite / invite_revoked.
 */
function extrachill_events_resolve_guest_list_party( string $token ) {
	if ( ! extrachill_events_guest_list_parties_available() ) {
		return extrachill_events_guest_list_parties_unavailable_error();
	}

	$party = GuestListPartiesTable::find_by_token( strtolower( trim( $token ) ) );
	if ( ! $party ) {
		return new WP_Error( 'invalid_invite', __( 'This invite link is not valid.', 'extrachill-events' ), array( 'status' => 404 ) );
	}

	if ( GuestListPartiesTable::STATUS_ACTIVE !== $party['status'] ) {
		return new WP_Error( 'invite_revoked', __( 'This invite was cancelled by the venue. Contact them if you think that is a mistake.', 'extrachill-events' ), array( 'status' => 410 ) );
	}

	return $party;
}

/**
 * The error when a party has used every spot it was given.
 *
 * @return WP_Error
 */
function extrachill_events_guest_list_party_full_error(): WP_Error {
	return new WP_Error( 'party_allotment_full', __( "You've used all your guest list spots. Ask the venue for more.", 'extrachill-events' ), array( 'status' => 409 ) );
}

/**
 * An invited party adds a guest by name, through its invite token.
 *
 * @param string $token Raw invite token.
 * @param string $name  Guest name.
 * @param string $email Optional address to send the pass to.
 * @return array|WP_Error Same as extrachill_events_add_guest_list_name() plus `party_spots_left`.
 */
function extrachill_events_party_add_guest_list_name( string $token, string $name, string $email = '' ) {
	$party = extrachill_events_resolve_guest_list_party( $token );
	if ( is_wp_error( $party ) ) {
		return $party;
	}

	$event_id = (int) $party['event_id'];
	$party_id = (int) $party['id'];
	$cap      = extrachill_events_guest_list_party_cap( $event_id, $party );

	// Allotments on: no allotment means no spots, and a full allotment is
	// rejected before anything is written. The table re-checks under the lock.
	if ( null !== $cap && ( $cap <= 0 || RsvpPassesTable::count_for_party( $event_id, $party_id ) >= $cap ) ) {
		return extrachill_events_guest_list_party_full_error();
	}

	$result = extrachill_events_add_guest_list_name( $event_id, $name, $email, 0, $party_id, (int) $cap );
	if ( is_wp_error( $result ) ) {
		if ( 'guest_list_full' === $result->get_error_code() && null !== $cap && RsvpPassesTable::count_for_party( $event_id, $party_id ) >= $cap ) {
			return extrachill_events_guest_list_party_full_error();
		}
		return $result;
	}

	$result['party_spots_left'] = null === $cap ? null : max( 0, $cap - RsvpPassesTable::count_for_party( $event_id, $party_id ) );
	return $result;
}

/**
 * An invited party takes one of its own guests off the list.
 *
 * @param string $token Raw invite token.
 * @param string $code  Pass code of a guest this party added.
 * @return array|WP_Error `{ removed: true }` or an error.
 */
function extrachill_events_party_remove_guest_list_name( string $token, string $code ) {
	$party = extrachill_events_resolve_guest_list_party( $token );
	if ( is_wp_error( $party ) ) {
		return $party;
	}

	$event_id = (int) $party['event_id'];
	$code     = strtoupper( trim( $code ) );
	if ( '' === $code || ! RsvpPassesTable::revoke_by_code( $event_id, $code, (int) $party['id'] ) ) {
		return new WP_Error( 'guest_not_removable', __( 'That guest is not on your list, or has already checked in.', 'extrachill-events' ), array( 'status' => 404 ) );
	}

	if ( function_exists( 'extrachill_cache_purge_post' ) ) {
		extrachill_cache_purge_post( $event_id );
	}

	return array( 'removed' => true );
}

/**
 * The names a party has on the list (active and checked in), plus the
 * names it submitted that are waiting for (or were refused) the venue's
 * OK (extrachill#1129), oldest first.
 *
 * @param array $party Party row.
 * @return array[] Pass rows.
 */
function extrachill_events_guest_list_party_passes( array $party ): array {
	$passes = array();
	foreach ( RsvpPassesTable::list_guest_passes( (int) $party['event_id'] ) as $pass ) {
		if ( (int) ( $pass['party_id'] ?? 0 ) === (int) $party['id'] && RsvpPassesTable::STATUS_REVOKED !== $pass['status'] ) {
			$passes[] = $pass;
		}
	}
	return $passes;
}

/**
 * Door-facing name for a guest list pass: "Jake (Slim S.O.U.L.)" when an
 * invited party added it, the bare name otherwise.
 *
 * @param string $guest_name Guest name ('' falls back to a generic label).
 * @param string $party_name Party name, or '' for none.
 * @return string
 */
function extrachill_events_guest_list_pass_label( string $guest_name, string $party_name = '' ): string {
	$guest_name = '' !== $guest_name ? $guest_name : __( 'Guest list pass', 'extrachill-events' );
	if ( '' === $party_name ) {
		return $guest_name;
	}

	/* translators: 1: guest name, 2: band or management that added them. */
	return sprintf( __( '%1$s (%2$s)', 'extrachill-events' ), $guest_name, $party_name );
}

/**
 * Party name for one pass row, for the verify page.
 *
 * @param array $pass Pass row.
 * @return string '' when the pass came from no party.
 */
function extrachill_events_guest_list_pass_party_name( array $pass ): string {
	$party_id = (int) ( $pass['party_id'] ?? 0 );
	if ( $party_id <= 0 || ! class_exists( GuestListPartiesTable::class ) ) {
		return '';
	}

	$party = GuestListPartiesTable::find( $party_id );
	return $party ? (string) $party['name'] : '';
}

/**
 * Source label for a pass imported from another ticketing service.
 *
 * @param array $pass Pass row.
 * @return string The vendor label ("Eventbrite", "Wholly Ticket") for imports, otherwise ''.
 */
function extrachill_events_door_list_import_source( array $pass ): string {
	return function_exists( 'extrachill_events_pass_import_source_label' ) ? extrachill_events_pass_import_source_label( $pass ) : '';
}

/**
 * The account-less guest rows for the door list, with their source, and
 * the venue's and promoter's standing-list people (owner passes,
 * extrachill#1130/#1521) read in the same query. Owner rows read
 * "Name (Venue list)", carry `owner_list: true` and tonight's check-in.
 *
 * Every name already on the list stays here whether the guest list is on
 * or off: turning it off only closes it to new names (extrachill#2386).
 *
 * @param int $event_id Event post ID.
 * @return array[] Each: pass_id, label, guest_name, source (party name or ''), added_by (host display name or ''), code, status, redeemed_at (formatted), door_list (named list or '').
 */
function extrachill_events_door_list_guest_rows( int $event_id ): array {
	// A standing list works at every published show its owner is tagged on,
	// guest list perk or not.
	$owners = array();
	$post   = get_post( $event_id );
	if ( $post && 'publish' === $post->post_status && function_exists( 'extrachill_events_owner_list_owners_for_event' ) ) {
		foreach ( extrachill_events_owner_list_owners_for_event( $event_id ) as $owner ) {
			$owners[ $owner['owner_type'] . ':' . $owner['owner_id'] ] = $owner;
		}
	}
	$owner_keys = array_map(
		static function ( $owner ) {
			return array( $owner['owner_type'], $owner['owner_id'] );
		},
		array_values( $owners )
	);
	$passes     = array_values(
		array_filter(
			RsvpPassesTable::list_guest_passes( $event_id, 500, $owner_keys ),
			static function ( $pass ) use ( $owners ) {
				if ( RsvpPassesTable::is_owner_pass( $pass ) ) {
					return isset( $owners[ $pass['owner_type'] . ':' . $pass['owner_term_id'] ] ) && RsvpPassesTable::STATUS_ACTIVE === $pass['status'];
				}
				// Only names the venue put on the list: pending and denied
				// submissions (extrachill#1129) are not on the door list.
				// Paid tickets and every name already added stay on the
				// door once the ticket offer or guest list is switched off
				// (extrachill#1702, #2386).
				return in_array( $pass['status'], array( RsvpPassesTable::STATUS_ACTIVE, RsvpPassesTable::STATUS_REDEEMED ), true );
			}
		)
	);

	$party_names = array();
	$party_spots = array();
	foreach ( $passes as $pass ) {
		if ( ! empty( $pass['party_id'] ) && class_exists( GuestListPartiesTable::class ) ) {
			foreach ( GuestListPartiesTable::list_for_event( $event_id ) as $party ) {
				$party_names[ (int) $party['id'] ] = (string) $party['name'];
				// The band's spots, for "Door Test Band · N of M in" (extrachill#2389).
				$party_spots[ (int) $party['id'] ] = extrachill_events_guest_list_party_cap( $event_id, (array) $party );
			}
			break;
		}
	}

	$checkins = null;
	$rows     = array();
	// Ticket type names for paid passes, so the door sees "Ticket (VIP)".
	$type_names = array();
	if ( class_exists( \ExtraChillEvents\Abilities\TicketAbilities::class ) ) {
		$ticket_types = \ExtraChillEvents\Abilities\TicketTypes::effective( \ExtraChillEvents\Abilities\TicketAbilities::settings( $event_id ) );
		if ( count( $ticket_types ) > 1 ) {
			$type_names = array_column( $ticket_types, 'name', 'id' );
		}
	}
	foreach ( $passes as $pass ) {
		if ( RsvpPassesTable::is_owner_pass( $pass ) ) {
			$checkins = null === $checkins ? RsvpPassesTable::list_checkins_for_event( $event_id ) : $checkins;
			$rows[]   = extrachill_events_owner_list_door_row( $pass, $owners[ $pass['owner_type'] . ':' . $pass['owner_term_id'] ], $checkins[ (int) $pass['id'] ] ?? null );
			continue;
		}
		$added_by_id = (int) ( $pass['issued_by_user_id'] ?? 0 );
		$added_by    = $added_by_id ? get_userdata( $added_by_id ) : false;
		$guest_name  = (string) ( $pass['guest_name'] ?? '' );
		$party_name  = $party_names[ (int) ( $pass['party_id'] ?? 0 ) ] ?? null;
		$source      = $party_name ?? extrachill_events_door_list_import_source( $pass );
		$rows[]      = array(
			'pass_id'         => (int) ( $pass['id'] ?? 0 ),
			'label'           => extrachill_events_door_ticket_prefix( $pass, $type_names ) . extrachill_events_guest_list_pass_label( $guest_name, $source ),
			'guest_name'      => $guest_name,
			'source'          => $source,
			// The band's cap, or null with allotments off (extrachill#2389).
			'party_spots'     => null !== $party_name ? ( $party_spots[ (int) $pass['party_id'] ] ?? null ) : null,
			'added_by'        => $added_by ? (string) $added_by->display_name : '',
			// Read from a photo of a list (extrachill#2231): "Photo import" on the door.
			'photo_import'    => RsvpPassesTable::is_photo_import( $pass ),
			// Added and checked in at the door (extrachill#2392): "Door (walk-up)".
			'walk_up'         => RsvpPassesTable::is_walk_up( $pass ),
			'code'            => (string) $pass['code'],
			'status'          => (string) $pass['status'],
			'redeemed_at'     => ! empty( $pass['redeemed_at'] )
				? mysql2date( (string) get_option( 'time_format' ), get_date_from_gmt( (string) $pass['redeemed_at'] ) )
				: '',
			// Read by the door list CSV export (extrachill#1746).
			'source_kind'     => extrachill_events_door_list_source_kind( $pass, null !== $party_name ),
			'email'           => (string) ( $pass['email'] ?? '' ),
			'order_reference' => (string) ( $pass['order_reference'] ?? '' ),
			'ticket_type'     => (string) ( $pass['ticket_type'] ?? '' ),
			'checked_in_at'   => (string) ( $pass['redeemed_at'] ?? '' ),
			// Who checked them in: lets that staffer undo it (extrachill#2391).
			'checked_in_by'   => (int) ( $pass['redeemed_by_user_id'] ?? 0 ),
			// The host's named list (extrachill#1143); '' is the guest list.
			// Vendor imports from before #2221 carry no list: they still get
			// their vendor's own section, never the guest list.
			'door_list'       => '' !== (string) ( $pass['door_list'] ?? '' ) ? (string) $pass['door_list'] : ( function_exists( 'extrachill_events_ticket_import_door_list' ) && function_exists( 'extrachill_events_pass_import_vendor' ) ? extrachill_events_ticket_import_door_list( extrachill_events_pass_import_vendor( $pass ) ) : '' ),
			// Name alone for the host screen row; the source sits on its own
			// small line under it (extrachill#2221).
			'door_name'       => extrachill_events_door_ticket_prefix( $pass, $type_names ) . extrachill_events_guest_list_pass_label( $guest_name ),
		);
	}

	return $rows;
}

/**
 * Which kind of door source a guest pass is: a paid `ticket`, a vendor
 * import (`eventbrite`, `wholly_ticket`, `spreadsheet`), a `band` guest, or a
 * host's `guest_list` name.
 *
 * @param array $pass      Pass row.
 * @param bool  $has_party Whether an invited band or management added it.
 * @return string
 */
function extrachill_events_door_list_source_kind( array $pass, bool $has_party ): string {
	if ( ! empty( $pass['order_reference'] ) ) {
		return 'ticket';
	}
	$vendor = function_exists( 'extrachill_events_pass_import_vendor' ) ? extrachill_events_pass_import_vendor( $pass ) : '';
	if ( '' !== $vendor ) {
		return $vendor;
	}
	return $has_party ? 'band' : 'guest_list';
}

/**
 * Door label prefix for a paid pass: "Ticket · ", or "Ticket (VIP) · " when
 * the show sells more than one type.
 *
 * @param array    $pass       Pass row.
 * @param string[] $type_names Type ID => name, empty for single-type shows.
 * @return string
 */
function extrachill_events_door_ticket_prefix( array $pass, array $type_names ): string {
	if ( empty( $pass['order_reference'] ) ) {
		return '';
	}
	$type = \ExtraChillEvents\Core\RsvpPassesTable::ticket_type_of( $pass );
	if ( isset( $type_names[ $type ] ) ) {
		/* translators: %s: ticket type name. */
		return sprintf( __( 'Ticket (%s) · ', 'extrachill-events' ), $type_names[ $type ] );
	}
	return __( 'Ticket · ', 'extrachill-events' );
}

/**
 * Email a party its private invite link.
 *
 * @param int    $event_id   Event post ID.
 * @param array  $party      Party row.
 * @param string $invite_url Private link.
 * @return bool Whether the email was queued.
 */
function extrachill_events_send_guest_list_party_invite_email( int $event_id, array $party, string $invite_url ): bool {
	$post = get_post( $event_id );
	if ( ! $post || ! function_exists( 'ec_send_email_queued' ) ) {
		return false;
	}

	$title = extrachill_events_rsvp_pass_event_title( $post );
	$cap   = extrachill_events_guest_list_party_cap( $event_id, $party );
	$spots = null === $cap
		? __( 'Add as many names as you need; the list closes when the event is full.', 'extrachill-events' )
		/* translators: %d: number of guest list spots. */
		: sprintf( _n( 'You have %d spot.', 'You have %d spots.', $cap, 'extrachill-events' ), $cap );

	$body = '<p>' . esc_html(
		sprintf(
			/* translators: %s: event title. */
			__( "You're invited to put names on the guest list for %s.", 'extrachill-events' ),
			$title
		)
	) . '</p><p>' . esc_html( $spots ) . '</p><p>' . esc_html__( 'Open the link, type each guest\'s name, and they get a pass that scans at the door. No account or password needed. Keep this link private: anyone with it can add names.', 'extrachill-events' ) . '</p>';

	$result = ec_send_email_queued(
		array(
			'to'        => (string) $party['email'],
			/* translators: %s: event title. */
			'subject'   => sprintf( __( 'Add your guest list for %s', 'extrachill-events' ), $title ),
			'from_name' => 'Extra Chill Events',
			'template'  => 'extrachill/branded',
			'context'   => array(
				'body_html'      => $body,
				'recipient_name' => (string) $party['name'],
				'cta_url'        => $invite_url,
				'cta_label'      => __( 'Add guest names', 'extrachill-events' ),
			),
		)
	);

	$queued = extrachill_events_rsvp_pass_email_queued( $result );
	if ( ! $queued ) {
		do_action(
			'datamachine_log',
			'error',
			'Guest list party invite email was not queued',
			array(
				'event_id'   => $event_id,
				'party_id'   => (int) $party['id'],
				'error_code' => (string) ( $result['error_code'] ?? '' ),
			)
		);
	}
	return $queued;
}
