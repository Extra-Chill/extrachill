<?php
/**
 * Shared helpers for the /guest-list door view and its /guest-list/setup/
 * sibling (extrachill#2185, #2231).
 *
 * The door view's sticky header shows the show's name and time; the setup
 * screen holds the guest list on/off switch (in Guest list settings) and
 * the Team section (only for people who may manage the venue's or
 * promoter's team). Each control is a plain form or link that works
 * without JavaScript; the interactivity piece only opens the collapsible a
 * link points at.
 *
 * Every write goes through an ability, which checks the viewer again:
 * - the switch:            extrachill/set-event-perk (only `enabled`).
 * - a member's access:     extrachill/set-venue-membership-access or
 *                          extrachill/set-promoter-membership-access. The
 *                          team always comes from the show, never the form.
 * - Add team member:       extrachill/grant-door-access (non-owner member).
 * The team listing reads extrachill/list-venue-memberships or
 * extrachill/list-promoter-memberships; a viewer those refuse sees no
 * Team section at all.
 *
 * @package ExtraChillEvents
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Collapsible sections on the setup screen a redirect may reopen (`ec_open`,
 * extrachill#2231): Import list, Team, Bands, Guest list settings, Share
 * link & QR, Owner's list, and the sales report.
 */
const EXTRACHILL_EVENTS_HOST_SCREEN_SECTIONS = array( 'import-list', 'team', 'bands', 'guest-list-settings', 'share-link', 'owners-list', 'show-ticket-report' );

/** Setup sub-view of the guest list endpoint: /guest-list/setup/ (extrachill#2231). */
const EXTRACHILL_EVENTS_GUEST_LIST_SETUP = 'setup';

/** Ticket setup sub-view of the guest list endpoint: /guest-list/tickets/ (extrachill#2231). */
const EXTRACHILL_EVENTS_GUEST_LIST_TICKETS = 'tickets';

/**
 * Setup screen URL (extrachill#2231): the sibling of the door view in the
 * same endpoint, `/events/{slug}/guest-list/setup/`. add_rewrite_endpoint()
 * already captures anything after the endpoint as its value, so no new
 * rewrite rule is needed.
 *
 * @param int    $event_id Event post ID.
 * @param string $section  Setup section to reopen (EXTRACHILL_EVENTS_HOST_SCREEN_SECTIONS), or ''.
 * @param array  $args     Extra query args (confirmations after a save).
 * @param string $anchor   Element ID to land on, without '#'; defaults to the section.
 * @return string
 */
function extrachill_events_guest_list_setup_url( int $event_id, string $section = '', array $args = array(), string $anchor = '' ): string {
	if ( '' !== $section ) {
		$args = array( 'ec_open' => $section ) + $args;
	}
	$url = rtrim( extrachill_events_guest_list_url( $event_id ), '/' ) . '/' . EXTRACHILL_EVENTS_GUEST_LIST_SETUP . '/';
	if ( $args ) {
		$url = add_query_arg( $args, $url );
	}
	if ( '' === $anchor && '' !== $section ) {
		$anchor = 'ec-' . $section;
	}

	return '' !== $anchor ? $url . '#' . $anchor : $url;
}

/**
 * Ticket setup URL (extrachill#2231): ticket pricing, types, discount codes
 * and the seller, on their own page off both guest list screens. The Venue
 * Settings Tickets tab links here.
 *
 * @param int   $event_id Event post ID.
 * @param array $args     Extra query args.
 * @return string
 */
function extrachill_events_ticket_setup_url( int $event_id, array $args = array() ): string {
	$url = rtrim( extrachill_events_guest_list_url( $event_id ), '/' ) . '/' . EXTRACHILL_EVENTS_GUEST_LIST_TICKETS . '/';

	return ( $args ? add_query_arg( $args, $url ) : $url ) . '#ec-ticket-setup';
}


/**
 * URL a host screen form returns to (extrachill#2231): the door view for
 * the check-in list, or the setup screen with one section reopened.
 * "manage-staffing" (before #2231) now means the Team section.
 *
 * @param int    $event_id Event post ID.
 * @param string $section  One of EXTRACHILL_EVENTS_HOST_SCREEN_SECTIONS, or '' for the check-in list.
 * @param array  $args     Extra query args (confirmations).
 * @return string
 */
function extrachill_events_host_screen_url( int $event_id, string $section = '', array $args = array() ): string {
	if ( 'manage-staffing' === $section ) {
		$section = 'team';
	}
	if ( in_array( $section, EXTRACHILL_EVENTS_HOST_SCREEN_SECTIONS, true ) ) {
		return extrachill_events_guest_list_setup_url( $event_id, $section, $args );
	}
	$url = extrachill_events_guest_list_url( $event_id );
	if ( $args ) {
		$url = add_query_arg( $args, $url );
	}

	return $url . '#ec-guest-list-door';
}

/**
 * The bands invited to fill guest list spots, for the small Bands line in
 * Import list (extrachill#2221): "Door Test Band — 0 of 8 spots" (or "2
 * names added" with allotments off). Shows a band before it adds anyone.
 * Pending requests and revoked invites are left out.
 *
 * @param int $event_id Event post ID.
 * @return string[] One line per active band, in invite order.
 */
function extrachill_events_host_screen_bands( int $event_id ): array {
	$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( 'extrachill/list-guest-list-parties' ) : null;
	if ( ! $ability ) {
		return array();
	}
	// The ability's permission check keeps the line to people who run the door.
	$listing = $ability->execute( array( 'event_id' => $event_id ) );
	if ( ! is_array( $listing ) ) {
		return array();
	}

	$lines = array();
	foreach ( (array) ( $listing['parties'] ?? array() ) as $party ) {
		if ( 'active' !== ( $party['status'] ?? '' ) ) {
			continue;
		}
		$used  = (int) ( $party['used'] ?? 0 );
		$spots = ! empty( $listing['allotments_enabled'] ) && null !== ( $party['allotment'] ?? null )
			/* translators: 1: names added, 2: spots the band was given. */
			? sprintf( _n( '%1$d of %2$d spot', '%1$d of %2$d spots', (int) $party['allotment'], 'extrachill-events' ), $used, (int) $party['allotment'] )
			/* translators: %d: names the band added. */
			: sprintf( _n( '%d name added', '%d names added', $used, 'extrachill-events' ), $used );
		$lines[] = sprintf(
			/* translators: 1: band or management name, 2: spots used, e.g. "0 of 8 spots". */
			__( '%1$s — %2$s', 'extrachill-events' ),
			(string) ( $party['name'] ?? '' ),
			$spots
		);
	}

	return $lines;
}

/**
 * The collapsible section a redirect asked to reopen, or ''.
 *
 * @return string
 */
function extrachill_events_host_screen_open_section(): string {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only flag set by our own redirects.
	$section = isset( $_GET['ec_open'] ) ? sanitize_key( wp_unslash( $_GET['ec_open'] ) ) : '';
	$section = 'manage-staffing' === $section ? 'team' : $section;

	return in_array( $section, EXTRACHILL_EVENTS_HOST_SCREEN_SECTIONS, true ) ? $section : '';
}

/**
 * What the top of the host screen shows: where Back to event goes, the
 * date and time, and the flyer.
 *
 * @param int $event_id Event post ID.
 * @return array{back_url: string, when: string, doors: string, flyer_url: string, flyer_alt: string}
 */
function extrachill_events_host_screen_heading( int $event_id ): array {
	$flyer_url = function_exists( 'extrachill_events_get_pass_image_url' ) ? extrachill_events_get_pass_image_url( $event_id ) : '';
	$post      = get_post( $event_id );

	return array(
		'back_url'  => $post && function_exists( 'get_permalink' ) ? (string) get_permalink( $post ) : '',
		'when'      => function_exists( 'extrachill_events_get_pass_card_time' ) ? extrachill_events_get_pass_card_time( $event_id ) : '',
		// Same door time source as the Door tab in Venue Settings.
		'doors'     => (string) apply_filters( 'extrachill_events_venue_door_show_door_time', '', $event_id ),
		'flyer_url' => $flyer_url,
		'flyer_alt' => '' !== $flyer_url && function_exists( 'extrachill_events_get_pass_image_alt' ) ? extrachill_events_get_pass_image_alt( $event_id ) : '',
	);
}

/**
 * Run one ability, or return why it could not run.
 *
 * @param string $name  Ability name.
 * @param array  $input Ability input.
 * @return mixed|WP_Error
 */
function extrachill_events_host_screen_run_ability( string $name, array $input ) {
	$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( $name ) : null;
	if ( ! $ability ) {
		return new WP_Error( 'host_screen_unavailable', __( 'That is unavailable right now. Try again in a minute.', 'extrachill-events' ), array( 'status' => 503 ) );
	}

	return $ability->execute( $input );
}

/**
 * Turn the guest list on or off from the top of the host screen. Sends
 * only `enabled`: every other setting keeps its value.
 *
 * @param int  $event_id Event post ID.
 * @param bool $enabled  On or off.
 * @return mixed|WP_Error Ability result.
 */
function extrachill_events_host_screen_set_guest_list( int $event_id, bool $enabled ) {
	return extrachill_events_host_screen_run_ability(
		'extrachill/set-event-perk',
		array(
			'event'   => (string) $event_id,
			'enabled' => $enabled,
		)
	);
}

/**
 * The show's team the viewer may manage: its one venue first, else its one
 * promoter. Null when the show has neither or the viewer may not manage
 * either team (the list ability refuses them).
 *
 * @param int $event_id Event post ID.
 * @return array{type: string, term_id: int, name: string, members: array[]}|null
 */
function extrachill_events_host_screen_team( int $event_id ): ?array {
	foreach ( array( 'venue', 'promoter' ) as $type ) {
		$terms = wp_get_post_terms( $event_id, $type );
		if ( is_wp_error( $terms ) || 1 !== count( $terms ) ) {
			continue;
		}
		$term    = array_values( $terms )[0];
		$term_id = (int) $term->term_id;
		if ( $term_id < 1 ) {
			continue;
		}
		$rows = 'venue' === $type
			? extrachill_events_host_screen_run_ability(
				'extrachill/list-venue-memberships',
				array(
					'venue_term_id' => $term_id,
					'limit'         => 100,
				)
			)
			: extrachill_events_host_screen_run_ability( 'extrachill/list-promoter-memberships', array( 'promoter_term_id' => $term_id ) );
		if ( ! is_array( $rows ) ) {
			continue;
		}

		return array(
			'type'    => $type,
			'term_id' => $term_id,
			'name'    => (string) $term->name,
			'members' => extrachill_events_host_screen_team_members( $rows, (int) get_current_user_id() ),
		);
	}

	return null;
}

/**
 * Team rows for the Team section, A to Z: active, switched off (paused) and
 * invited members. Revoked members are gone. Owners and the viewer have no
 * switch: owners can't be switched off, and nobody locks themselves out.
 *
 * @param array[] $rows      Membership rows from the list ability.
 * @param int     $viewer_id Current user.
 * @return array[] Each: user_id, name, email, is_owner, status, version, on, can_switch.
 */
function extrachill_events_host_screen_team_members( array $rows, int $viewer_id ): array {
	$members = array();
	foreach ( $rows as $row ) {
		$status = (string) ( $row['status'] ?? '' );
		if ( ! in_array( $status, array( 'active', 'paused', 'invited' ), true ) ) {
			continue;
		}
		$user_id = (int) ( $row['user_id'] ?? 0 );
		$name    = trim( (string) ( $row['display_name'] ?? '' ) );
		$email   = (string) ( $row['email'] ?? '' );
		if ( ( '' === $name || '' === $email ) && function_exists( 'get_userdata' ) ) {
			$user  = get_userdata( $user_id );
			$name  = '' !== $name ? $name : (string) ( $user->display_name ?? '' );
			$email = '' !== $email ? $email : (string) ( $user->user_email ?? '' );
		}
		$is_owner  = ! empty( $row['is_owner'] );
		$members[] = array(
			'user_id'    => $user_id,
			'name'       => '' !== $name ? $name : $email,
			'email'      => $email,
			'is_owner'   => $is_owner,
			'status'     => $status,
			'version'    => (int) ( $row['version'] ?? 0 ),
			'on'         => 'active' === $status,
			'can_switch' => ! $is_owner && $user_id !== $viewer_id && in_array( $status, array( 'active', 'paused' ), true ),
		);
	}
	usort(
		$members,
		static function ( array $a, array $b ): int {
			return strcasecmp( $a['name'], $b['name'] );
		}
	);

	return $members;
}

/**
 * Switch one team member's access on or off. The team comes from the show
 * (never the form), the member must be on it and switchable, and the
 * access ability checks the viewer again at the expected version.
 *
 * @param int  $event_id         Event post ID.
 * @param int  $user_id          Member to switch.
 * @param bool $enabled          On or off.
 * @param int  $expected_version Membership version the host saw.
 * @return mixed|WP_Error Ability result.
 */
function extrachill_events_host_screen_set_member_access( int $event_id, int $user_id, bool $enabled, int $expected_version ) {
	$team = extrachill_events_host_screen_team( $event_id );
	if ( null === $team ) {
		return new WP_Error( 'host_screen_team_forbidden', __( 'Only people who manage this team can change who has access.', 'extrachill-events' ), array( 'status' => 403 ) );
	}
	$member = null;
	foreach ( $team['members'] as $candidate ) {
		if ( $candidate['user_id'] === $user_id ) {
			$member = $candidate;
			break;
		}
	}
	if ( null === $member || ! $member['can_switch'] ) {
		return new WP_Error( 'host_screen_member_locked', __( 'That person\'s access can\'t be switched here.', 'extrachill-events' ), array( 'status' => 409 ) );
	}

	$venue = 'venue' === $team['type'];
	$input = array(
		'user_id'          => $user_id,
		'enabled'          => $enabled,
		'expected_version' => $expected_version > 0 ? $expected_version : $member['version'],
	);

	$input[ $venue ? 'venue_term_id' : 'promoter_term_id' ] = $team['term_id'];

	return extrachill_events_host_screen_run_ability( $venue ? 'extrachill/set-venue-membership-access' : 'extrachill/set-promoter-membership-access', $input );
}

/**
 * Add a team member by email: a non-owner member of the show's team,
 * through extrachill/grant-door-access.
 *
 * @param int    $event_id Event post ID.
 * @param string $email    New member's email.
 * @return mixed|WP_Error Ability result.
 */
function extrachill_events_host_screen_add_member( int $event_id, string $email ) {
	$team = extrachill_events_host_screen_team( $event_id );
	if ( null === $team ) {
		return new WP_Error( 'host_screen_team_forbidden', __( 'Only people who manage this team can add to it.', 'extrachill-events' ), array( 'status' => 403 ) );
	}
	$email = trim( $email );
	if ( '' === $email ) {
		return new WP_Error( 'host_screen_member_email', __( 'Type the email of the person to add.', 'extrachill-events' ), array( 'status' => 400 ) );
	}
	$input = array(
		'email'     => $email,
		'team_type' => $team['type'],
	);

	$input[ 'venue' === $team['type'] ? 'venue_term_id' : 'promoter_term_id' ] = $team['term_id'];

	return extrachill_events_host_screen_run_ability( 'extrachill/grant-door-access', $input );
}

/**
 * Stop a host-screen form with the ability's message.
 *
 * @param WP_Error $error Why it failed.
 */
function extrachill_events_host_screen_die( WP_Error $error ): void {
	$data = $error->get_error_data();
	wp_die(
		esc_html( $error->get_error_message() ),
		'',
		array(
			'response'  => is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 400,
			'back_link' => true,
		)
	);
}

/**
 * The guest list on/off switch.
 *
 * @hook admin_post_ec_guest_list_toggle
 */
function extrachill_events_toggle_guest_list_from_host_screen(): void {
	$event_id = isset( $_POST['event_id'] ) ? absint( $_POST['event_id'] ) : 0;
	check_admin_referer( 'ec_guest_list_toggle_' . $event_id );

	$result = extrachill_events_host_screen_set_guest_list( $event_id, ! empty( $_POST['enabled'] ) );
	if ( is_wp_error( $result ) ) {
		extrachill_events_host_screen_die( $result );
	}

	// The switch lives in Guest list settings on the setup screen (extrachill#2231).
	wp_safe_redirect( extrachill_events_host_screen_url( $event_id, 'guest-list-settings' ) );
	exit;
}
add_action( 'admin_post_ec_guest_list_toggle', 'extrachill_events_toggle_guest_list_from_host_screen' );

/**
 * One team member's access switch in the setup screen's Team section.
 *
 * @hook admin_post_ec_team_member_access
 */
function extrachill_events_set_team_member_access_from_host_screen(): void {
	$event_id = isset( $_POST['event_id'] ) ? absint( $_POST['event_id'] ) : 0;
	check_admin_referer( 'ec_team_member_access_' . $event_id );

	$result = extrachill_events_host_screen_set_member_access(
		$event_id,
		isset( $_POST['user_id'] ) ? absint( $_POST['user_id'] ) : 0,
		! empty( $_POST['enabled'] ),
		isset( $_POST['expected_version'] ) ? absint( $_POST['expected_version'] ) : 0
	);
	if ( is_wp_error( $result ) ) {
		extrachill_events_host_screen_die( $result );
	}

	wp_safe_redirect( extrachill_events_host_screen_url( $event_id, 'team', array( 'ec_staff' => 'access' ) ) );
	exit;
}
add_action( 'admin_post_ec_team_member_access', 'extrachill_events_set_team_member_access_from_host_screen' );

/**
 * Add team member in the setup screen's Team section.
 *
 * @hook admin_post_ec_team_member_add
 */
function extrachill_events_add_team_member_from_host_screen(): void {
	$event_id = isset( $_POST['event_id'] ) ? absint( $_POST['event_id'] ) : 0;
	check_admin_referer( 'ec_team_member_add_' . $event_id );

	$result = extrachill_events_host_screen_add_member( $event_id, isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '' );
	if ( is_wp_error( $result ) ) {
		extrachill_events_host_screen_die( $result );
	}

	wp_safe_redirect( extrachill_events_host_screen_url( $event_id, 'team', array( 'ec_staff' => 'added' ) ) );
	exit;
}
add_action( 'admin_post_ec_team_member_add', 'extrachill_events_add_team_member_from_host_screen' );
