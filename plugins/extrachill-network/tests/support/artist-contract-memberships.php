<?php
/** Network team storage double for the standalone site contract smoke. */

namespace ExtraChill\Users\Teams;

class TeamMembershipRepository {
	public function select( $type, $filters, $order ) {
		if ( 'artist' !== $type || array( 'term' => 40, 'status' => 'active' ) !== $filters || 'id ASC' !== $order ) {
			throw new \RuntimeException( 'Unexpected roster lookup.' );
		}
		return array( array( 'user_id' => 22 ), array( 'user_id' => 23 ) );
	}

	public function term_ids( $type, $filters ) {
		if ( 'artist' !== $type || array( 'user_id' => 22, 'status' => 'active' ) !== $filters ) {
			throw new \RuntimeException( 'Unexpected membership lookup.' );
		}
		return array( 40, 41, 42, 99 );
	}
}
