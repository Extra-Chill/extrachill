<?php
/**
 * Booking-owned public projections.
 *
 * @package ExtraChillBooking
 */

use ExtraChillEvents\Core\VenueBookingConfig;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/inc/Core/booking-term-merge.php';

if ( ! function_exists( 'ec_booking_public_inquiry' ) ) {
	/**
	 * Read the public inquiry configuration from its canonical storage.
	 *
	 * @param int $venue_id Events venue term ID.
	 * @return array|null
	 */
	function ec_booking_public_inquiry( int $venue_id ): ?array {
		$events_blog_id = (int) ec_get_blog_id( 'events' );
		if ( $venue_id < 1 || $events_blog_id < 1 ) {
			return null;
		}
		if ( get_current_blog_id() !== $events_blog_id && ( ! is_multisite() || ! get_site( $events_blog_id ) ) ) {
			return null;
		}

		foreach ( array( 'BookingAttachmentPolicy', 'BookingAttachmentReadiness', 'VenueBookingConfig' ) as $class ) {
			if ( ! class_exists( 'ExtraChillEvents\\Core\\' . $class, false ) ) {
				require_once __DIR__ . '/inc/Core/' . $class . '.php';
			}
		}

		return ec_with_blog( $events_blog_id, static function () use ( $venue_id ): ?array {
			$venue = get_term( $venue_id, 'venue' );
			if ( ! $venue instanceof WP_Term || 'venue' !== $venue->taxonomy ) {
				return null;
			}

			$booking_config = ( new VenueBookingConfig() )->get_public_projection( $venue_id );
			if ( is_wp_error( $booking_config ) || empty( $booking_config['enabled'] ) ) {
				return null;
			}

			foreach ( $booking_config['fields'] as $field ) {
				if ( ! in_array( $field['type'], VenueBookingConfig::INTAKE_FIELD_TYPES, true ) ) {
					return null;
				}
			}

			$profile  = function_exists( 'data_machine_events_get_venue_profile' ) ? data_machine_events_get_venue_profile( $venue_id ) : array();
			$logo_url = is_array( $profile ) ? (string) ( $profile['logo_url'] ?? '' ) : '';
			$logo_url = filter_var( $logo_url, FILTER_VALIDATE_URL ) ? $logo_url : '';

			$venue_data = function_exists( 'data_machine_events_get_venue_data' ) ? data_machine_events_get_venue_data( $venue_id ) : array();
			try {
				$min_date = ( new DateTimeImmutable( 'now', new DateTimeZone( is_array( $venue_data ) ? (string) ( $venue_data['timezone'] ?? '' ) : '' ) ) )->format( 'Y-m-d' );
			} catch ( Exception $exception ) {
				$min_date = '';
			}

			return array(
				'min_date'       => $min_date,
				'booking_config' => $booking_config,
				'venue'          => array(
					'id'          => $venue_id,
					'name'        => $venue->name,
					'description' => wp_strip_all_tags( $venue->description ),
					'logoUrl'     => $logo_url,
				),
			);
		} );
	}
}
