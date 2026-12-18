<?php
/**
 * Team membership double for the standalone artist identity consumer smoke.
 *
 * @package ExtraChill\Users
 */

// phpcs:disable Generic.Classes.DuplicateClassName.Found -- Test double for the standalone smoke.

namespace ExtraChill\Users\Teams;

/**
 * Team membership double backed by $GLOBALS['ec_test_rosters'].
 */
class TeamMembershipRepository {
	/*
	 * Static analysis scans this double alongside the real repository, so it
	 * mirrors the read surface artist consumers call (get, select, term_ids).
	 */
	public const STATUS_ACTIVE = 'active';

	/**
	 * Return the seeded active membership row, if any.
	 *
	 * @param string $team_type Team type.
	 * @param int    $term_id   Artist ID.
	 * @param int    $user_id   User ID.
	 * @return array|null
	 */
	public function get( string $team_type, int $term_id, int $user_id ) {
		$ids = $this->term_ids( $team_type, array( 'user_id' => $user_id ) );
		return in_array( $term_id, array_map( 'intval', $ids ), true ) ? array( 'status' => self::STATUS_ACTIVE ) : null;
	}

	/**
	 * Return seeded active rows for one artist.
	 *
	 * @param string   $team_type Team type.
	 * @param array    $criteria  Criteria with term.
	 * @param string   $order     Ignored.
	 * @param int|null $limit     Ignored.
	 * @return array<int, array{user_id:int}>
	 */
	public function select( string $team_type, array $criteria, string $order, ?int $limit = null ): array {
		unset( $order, $limit );
		$rows = array();
		foreach ( (array) ( $GLOBALS['ec_test_rosters'] ?? array() ) as $user_id => $ids ) {
			if ( 'artist' === $team_type && in_array( (int) ( $criteria['term'] ?? 0 ), array_map( 'intval', (array) $ids ), true ) ) {
				$rows[] = array( 'user_id' => (int) $user_id );
			}
		}
		return $rows;
	}

	/**
	 * Return the active artist IDs seeded for the user.
	 *
	 * @param string $team_type Team type.
	 * @param array  $criteria  Criteria with user_id.
	 * @return int[]
	 */
	public function term_ids( string $team_type, array $criteria ): array {
		$user_id = (int) ( $criteria['user_id'] ?? 0 );
		$ids     = 'artist' === $team_type ? ( $GLOBALS['ec_test_rosters'][ $user_id ] ?? array() ) : array();
		// Members listed in $GLOBALS['ec_test_bandmates'] joined without finance access.
		if ( ! empty( $criteria['is_owner'] ) ) {
			$ids = array_values( array_diff( $ids, (array) ( $GLOBALS['ec_test_bandmates'][ $user_id ] ?? array() ) ) );
		}
		return $ids;
	}
}
