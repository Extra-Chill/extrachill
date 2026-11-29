<?php
/**
 * Events and Users plugin contracts for the isolated analytics harness.
 *
 * @package ExtraChill\Analytics
 */

if ( ! function_exists( 'ec_get_artists_for_user' ) ) {
	/**
	 * Return the actor's fixture profile IDs.
	 *
	 * @param int  $user_id        Network user.
	 * @param bool $admin_override Unused.
	 * @return int[]
	 */
	function ec_get_artists_for_user( $user_id, $admin_override = false ) {
		unset( $admin_override );
		return $GLOBALS['event_stats_artist_members'][ $user_id ] ?? array();
	}
}

if ( ! function_exists( 'ec_get_artist_identity' ) ) {
	/**
	 * Resolve a fixture identity by profile ID or canonical term ID.
	 *
	 * @param array $by Lookup.
	 * @return array|null
	 */
	function ec_get_artist_identity( array $by ) {
		$identity = $GLOBALS['event_stats_artist_identity'] ?? array();
		$key      = array_key_first( $by );
		return ( $identity[ $key ] ?? null ) === $by[ $key ] ? $identity : null;
	}
}

if ( ! function_exists( 'extrachill_events_resolve_artist_term' ) ) {
	/**
	 * Resolve a fixture canonical mapping, recording the read-only flag.
	 *
	 * @param int  $artist_term_id Canonical artist term.
	 * @param bool $allow_mapping  Whether the caller permits a mapping write.
	 * @return array|null
	 */
	function extrachill_events_resolve_artist_term( int $artist_term_id, bool $allow_mapping = true ) {
		$GLOBALS['event_stats_mapping_writes'][] = $allow_mapping;
		return $GLOBALS['event_stats_artist_mappings'][ $artist_term_id ] ?? null;
	}
}

if ( ! function_exists( 'ec_is_team_member' ) ) {
	/**
	 * Test whether this is the fixture staff account.
	 *
	 * @param int $user_id Network user.
	 * @return bool
	 */
	function ec_is_team_member( $user_id = 0 ) {
		return ( $GLOBALS['event_stats_staff'] ?? null ) === $user_id;
	}
}

require_once __DIR__ . '/class-venue-membership-repository-fixture.php';
