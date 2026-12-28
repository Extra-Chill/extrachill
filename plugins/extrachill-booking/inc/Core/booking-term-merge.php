<?php
/**
 * Protect canonical artist terms referenced by booking records.
 *
 * @package ExtraChillBooking
 */

namespace ExtraChillEvents\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Booking tables live on Events, but their artist IDs belong to the main site.
 *
 * @param array    $blockers Existing merge blockers.
 * @param \WP_Term $source Term about to be deleted.
 * @return array Merge blockers.
 */
function booking_artist_term_merge_blockers( array $blockers, \WP_Term $source ): array {
	if ( 'artist' !== $source->taxonomy || ! function_exists( 'ec_get_blog_id' ) || get_current_blog_id() !== (int) ec_get_blog_id( 'main' ) ) {
		return $blockers;
	}

	$events = (int) ec_get_blog_id( 'events' );
	if ( $events < 1 || ! get_site( $events ) || ! function_exists( 'extrachill_events_contract_run' ) ) {
		return $blockers;
	}

	require_once __DIR__ . '/BookingSchema.php';
	return extrachill_events_contract_run(
		static function () use ( $blockers, $source ): array {
			global $wpdb;
			$references = array(
				'artist_booking'            => array( BookingSchema::bookings_table(), __( 'The source artist term is linked to a booking.', 'extrachill-booking' ) ),
				'artist_booking_attachment' => array( BookingSchema::attachments_table(), __( 'The source artist term is linked to a booking attachment.', 'extrachill-booking' ) ),
			);
			foreach ( $references as $code => list( $table, $message ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The contract may be present without installed booking tables.
				if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
					continue;
				}
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check live references before deletion.
				if ( $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE artist_term_id = %d LIMIT 1', $table, $source->term_id ) ) ) {
					$blockers[] = array(
						'code'    => $code,
						'message' => $message,
					);
				}
			}
			return $blockers;
		},
		$events
	);
}
