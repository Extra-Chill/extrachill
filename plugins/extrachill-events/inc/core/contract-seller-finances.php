<?php
/**
 * Seller finance authority, readable from any blog through the Events contract.
 *
 * Loaded lazily by contract.php and run on the Events blog. Venue authority is
 * the same TeamCapabilities policy that `extrachill/get-commerce-seller` asks,
 * so both answers come from one implementation.
 *
 * @package ExtraChillEvents\Core
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/TeamCapabilities.php';
require_once __DIR__ . '/VenueMembershipRepository.php';
require_once __DIR__ . '/PromoterAuthorityRepository.php';

if ( ! function_exists( 'extrachill_events_read_seller_finance_authority' ) ) {
	/**
	 * Whether a user may manage a venue's or promoter's finances.
	 *
	 * @param string $type    Seller type: venue or promoter.
	 * @param int    $id      Seller term ID.
	 * @param int    $user_id Network user ID.
	 */
	function extrachill_events_read_seller_finance_authority( string $type, int $id, int $user_id ): bool {
		if ( 'venue' === $type ) {
			return true === \ExtraChillEvents\Core\TeamCapabilities::authorize( 'ec_manage_venue_finances', $id, $user_id );
		}

		// The promoter taxonomy is registered only on Events, so get_term() would
		// refuse every promoter when another blog asks.
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live authority read on the owner's tables.
		if ( null === $wpdb->get_var( $wpdb->prepare( 'SELECT term_id FROM %i WHERE term_id = %d AND taxonomy = %s', $wpdb->term_taxonomy, $id, 'promoter' ) ) || ! get_userdata( $user_id ) ) {
			return false;
		}
		$promoters    = new \ExtraChillEvents\Core\PromoterAuthorityRepository();
		$organization = $promoters->get_organization( $id );
		if ( ! is_array( $organization ) || \ExtraChillEvents\Core\PromoterAuthorityRepository::STATUS_ACTIVE !== ( $organization['status'] ?? '' ) ) {
			return false;
		}
		$membership = $promoters->get_active_membership( $id, $user_id );
		return is_array( $membership ) && ! empty( $membership['is_owner'] );
	}
}
