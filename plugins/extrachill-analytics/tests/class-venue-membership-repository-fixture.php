<?php
/**
 * Venue membership contract for the isolated analytics harness.
 *
 * @package ExtraChill\Analytics
 */

namespace ExtraChillEvents\Core;

if ( ! class_exists( VenueMembershipRepository::class ) ) {
	/** Venue membership test double. */
	class VenueMembershipRepository {
		/**
		 * Return the fixture's active membership for an exact venue and user.
		 *
		 * @param int $venue_term_id Events venue term.
		 * @param int $user_id       Network user.
		 * @return array|null
		 */
		public function get_active( int $venue_term_id, int $user_id ): ?array {
			return $GLOBALS['event_stats_venue_members'][ $venue_term_id ][ $user_id ] ?? null;
		}
	}
}
