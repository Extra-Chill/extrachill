<?php
/**
 * Artist manager deep links, selection and the "Where to play" tab (extrachill#2336).
 *
 * The artist manager (/manage-artist/ on the artist site, the
 * `extrachill/artist-manager` block) is the one place artists use their
 * Extra Chill tools. Other surfaces deep-link into it with two query args:
 *
 * - `artist_id`: the artist profile to select. Honoured only when the
 *   current user manages that profile, else the default selection is kept.
 * - `tab`: one of EXTRACHILL_ARTIST_MANAGER_TABS, e.g. `where-to-play`.
 *
 * The "Where to play" tab calls the public /extrachill/v1/where-to-play
 * route (events-site affinity, backed by `extrachill/booking-intel-query`).
 * Its prefill (Events artist slug and city) is resolved by
 * extrachill_artist_platform_where_to_play_prefill() and only handed to the
 * browser through the same management check the manager uses.
 *
 * @package ExtraChillArtistPlatform
 */

defined( 'ABSPATH' ) || exit;

/** Query arg selecting the artist profile in the manager. */
const EXTRACHILL_ARTIST_MANAGER_ARTIST_ARG = 'artist_id';

/** Query arg selecting the manager tab. */
const EXTRACHILL_ARTIST_MANAGER_TAB_ARG = 'tab';

/** The "Where to play" tab ID. */
const EXTRACHILL_ARTIST_MANAGER_WHERE_TO_PLAY_TAB = 'where-to-play';

/** Tabs the manager renders, in order (mirrors view.js). */
const EXTRACHILL_ARTIST_MANAGER_TABS = array(
	'info',
	'shows',
	'where-to-play',
	'managers',
	'subscribers',
	'local-support',
);

/**
 * URL of the artist manager, optionally selecting a profile and a tab.
 *
 * Works from any network site: the artist site URL comes from the network
 * site map when available.
 *
 * @param int    $artist_id Artist profile ID, or 0 for the default selection.
 * @param string $tab       Tab ID from EXTRACHILL_ARTIST_MANAGER_TABS, or ''.
 * @return string
 */
function extrachill_artist_platform_manager_url( int $artist_id = 0, string $tab = '' ): string {
	$base = function_exists( 'ec_get_site_url' ) ? (string) ec_get_site_url( 'artist' ) : '';
	if ( '' === $base ) {
		$base = (string) home_url( '/' );
	}
	$url  = trailingslashit( $base ) . 'manage-artist/';
	$args = array();
	if ( $artist_id > 0 ) {
		$args[ EXTRACHILL_ARTIST_MANAGER_ARTIST_ARG ] = $artist_id;
	}
	$tab = sanitize_key( $tab );
	if ( '' !== $tab && in_array( $tab, EXTRACHILL_ARTIST_MANAGER_TABS, true ) ) {
		$args[ EXTRACHILL_ARTIST_MANAGER_TAB_ARG ] = $tab;
	}
	return empty( $args ) ? $url : $url . '?' . http_build_query( $args, '', '&', PHP_QUERY_RFC3986 );
}

/**
 * Whether a user manages an artist profile. User 0 never does.
 *
 * ec_can_manage_artist() falls back to the current user for a falsy user
 * ID, so a logged-out caller is rejected here first.
 *
 * @param int $user_id   User ID.
 * @param int $artist_id Artist profile ID.
 */
function extrachill_artist_platform_manager_can_manage( int $user_id, int $artist_id ): bool {
	return $user_id > 0 && $artist_id > 0 && function_exists( 'ec_can_manage_artist' ) && ec_can_manage_artist( $user_id, $artist_id );
}

/**
 * Read the manager deep-link args from a query array (render passes $_GET).
 *
 * @param array $query   Raw query args.
 * @param int   $user_id Current user ID.
 * @return array{artist_id:int,tab:string} artist_id 0 unless the user manages it; tab '' unless known.
 */
function extrachill_artist_platform_manager_request( array $query, int $user_id ): array {
	$artist_id = isset( $query[ EXTRACHILL_ARTIST_MANAGER_ARTIST_ARG ] ) && is_scalar( $query[ EXTRACHILL_ARTIST_MANAGER_ARTIST_ARG ] )
		? absint( $query[ EXTRACHILL_ARTIST_MANAGER_ARTIST_ARG ] )
		: 0;
	$tab       = isset( $query[ EXTRACHILL_ARTIST_MANAGER_TAB_ARG ] ) && is_scalar( $query[ EXTRACHILL_ARTIST_MANAGER_TAB_ARG ] )
		? sanitize_key( wp_unslash( (string) $query[ EXTRACHILL_ARTIST_MANAGER_TAB_ARG ] ) )
		: '';

	return array(
		'artist_id' => extrachill_artist_platform_manager_can_manage( $user_id, $artist_id ) ? $artist_id : 0,
		'tab'       => in_array( $tab, EXTRACHILL_ARTIST_MANAGER_TABS, true ) ? $tab : '',
	);
}

/**
 * The "Where to play" prefill for a profile, for its managers only.
 *
 * @param int $artist_id Artist profile ID.
 * @param int $user_id   User asking.
 * @return array{artist:string,city:string}|WP_Error 403 for non-managers.
 */
function extrachill_artist_platform_manager_where_to_play_prefill( int $artist_id, int $user_id ) {
	if ( ! extrachill_artist_platform_manager_can_manage( $user_id, $artist_id ) ) {
		return new WP_Error(
			'artist_action_forbidden',
			__( 'You are not authorized to perform this artist action.', 'extrachill-artist-platform' ),
			array( 'status' => $user_id > 0 ? 403 : 401 )
		);
	}
	if ( ! function_exists( 'extrachill_artist_platform_where_to_play_prefill' ) ) {
		return array(
			'artist' => '',
			'city'   => '',
		);
	}
	return extrachill_artist_platform_where_to_play_prefill( $artist_id );
}

/**
 * Where a member with finance access sees the artist's ticket buyers and
 * door lists (extrachill#2671): the Events ticket sales page.
 *
 * Empty for members without finance access (extrachill#2672); the page and
 * its sales list check the same thing again.
 *
 * @param int $artist_id Artist profile ID.
 * @param int $user_id   Member user ID.
 * @return string
 */
function extrachill_artist_platform_ticket_sales_url( int $artist_id, int $user_id ): string {
	if ( $artist_id < 1 || $user_id < 1 || ! function_exists( 'ec_can_manage_artist_finances' ) || ! ec_can_manage_artist_finances( $user_id, $artist_id ) ) {
		return '';
	}
	$events = function_exists( 'ec_get_site_url' ) ? untrailingslashit( (string) ec_get_site_url( 'events' ) ) : '';
	return '' === $events ? '' : $events . '/ticket-sales/?artist=' . $artist_id;
}

/**
 * Manager selection state for a user: switcher artists, selected profile,
 * initial tab, and the "Where to play" prefill per managed profile.
 *
 * Every profile listed comes from the user's own managed artists and passes
 * the management check before its prefill is included.
 *
 * @param int   $user_id Current user ID.
 * @param array $query   Raw query args (render passes $_GET).
 * @return array{userArtists:array,selectedId:int,initialTab:string}
 */
function extrachill_artist_platform_manager_state( int $user_id, array $query ): array {
	$state = array(
		'userArtists' => array(),
		'selectedId'  => 0,
		'initialTab'  => '',
	);
	if ( $user_id < 1 || ! function_exists( 'ec_get_artists_for_user' ) ) {
		return $state;
	}

	// Include pending so join-flow prefills can proceed.
	$user_artists = array_map( 'intval', (array) ec_get_artists_for_user( $user_id, true ) );
	if ( ! empty( $user_artists ) ) {
		$state['selectedId'] = function_exists( 'ec_get_latest_artist_for_user' )
			? (int) ec_get_latest_artist_for_user( $user_id )
			: (int) reset( $user_artists );
	}

	$request = extrachill_artist_platform_manager_request( $query, $user_id );
	if ( $request['artist_id'] > 0 ) {
		$state['selectedId'] = $request['artist_id'];
	}
	$state['initialTab'] = $request['tab'];

	// Switcher list: published only.
	foreach ( $user_artists as $artist_id ) {
		$artist_post = get_post( $artist_id );
		if ( ! $artist_post || 'publish' !== $artist_post->post_status ) {
			continue;
		}
		$entry   = array(
			'id'   => (int) $artist_id,
			'name' => $artist_post->post_title,
			'slug' => $artist_post->post_name,
		);
		$prefill = extrachill_artist_platform_manager_where_to_play_prefill( (int) $artist_id, $user_id );
		if ( ! is_wp_error( $prefill ) ) {
			$entry['whereToPlay'] = $prefill;
		}
		$ticket_sales = extrachill_artist_platform_ticket_sales_url( (int) $artist_id, $user_id );
		if ( '' !== $ticket_sales ) {
			$entry['ticketSalesUrl'] = $ticket_sales;
		}
		$state['userArtists'][] = $entry;
	}

	return $state;
}

/**
 * The manager URL for the profile bound to an Events artist term.
 *
 * @param int    $events_term_id Events artist term ID.
 * @param string $tab            Tab ID, or ''.
 * @return string '' when the term is not bound to a profile yet.
 */
function extrachill_artist_platform_manager_url_for_events_term( int $events_term_id, string $tab = '' ): string {
	if ( $events_term_id < 1 || ! function_exists( 'ec_artist_claim_term_state' ) ) {
		return '';
	}
	$state = ec_artist_claim_term_state( $events_term_id );
	if ( is_wp_error( $state ) || (int) $state['artist_id'] < 1 ) {
		return '';
	}
	return extrachill_artist_platform_manager_url( (int) $state['artist_id'], $tab );
}
