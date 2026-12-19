<?php
// phpcs:disable -- Test double.
/**
 * Network team store double. extrachill-users is network-active, so the real
 * class is loaded on the shop blog. Rows come from `test_team_rows` when a
 * test sets it, otherwise every `test_artist_members` pairing is an active row.
 */

namespace ExtraChill\Users\Teams;

class TeamMembershipRepository {
	public function select( string $team_type, array $criteria, string $order ): array {
		$GLOBALS['test_team_selects'][] = array( $team_type, $criteria );
		$rows = $GLOBALS['test_team_rows'] ?? null;
		if ( null === $rows ) {
			$rows = array();
			foreach ( $GLOBALS['test_artist_members'] ?? array() as $user_id => $artist_ids ) {
				foreach ( $artist_ids as $artist_id ) {
					$rows[] = array( 'team_type' => 'artist', 'artist_id' => $artist_id, 'user_id' => $user_id, 'status' => 'active' );
				}
			}
		}
		return array_values( array_filter( $rows, static function ( $row ) use ( $team_type, $criteria ) {
			return $team_type === $row['team_type']
				&& ( ! isset( $criteria['term'] ) || (int) $criteria['term'] === (int) $row['artist_id'] )
				&& ( ! isset( $criteria['status'] ) || $criteria['status'] === $row['status'] );
		} ) );
	}
}
