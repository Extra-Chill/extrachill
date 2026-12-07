<?php
/**
 * Booking handoff for the "Where should my band play?" lookup.
 *
 * The extrachill-events plugin owns the lookup (`extrachill/booking-intel-query`) and
 * never reads booking state. This file is the only bridge:
 *
 * 1. `extrachill_events_where_to_play_venue_action` swaps the fallback
 *    "Tell this venue about Extra Chill" path for a "Send booking inquiry"
 *    link when the venue has booking enabled. The link points at the
 *    existing inquiry form on the venue archive (`#booking-inquiry`), so
 *    inquiries land in the same inbox as every other inquiry.
 * 2. When an inquiry is created from a page reached through that link
 *    (`ec_from=where-to-play` on the referring venue URL), the inquiry is
 *    recorded as `booking_intel_inquiry_sent` through extrachill-analytics.
 *
 * @package ExtraChillBooking
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Query arg that marks a venue page reached from the lookup. */
const EXTRACHILL_BOOKING_WHERE_TO_PLAY_REF = 'where-to-play';

add_filter( 'extrachill_events_where_to_play_venue_action', 'extrachill_booking_where_to_play_action', 10, 2 );

/**
 * Return the inquiry action for booking-enabled venues.
 *
 * @param array         $action     Fallback action from the lookup.
 * @param int           $venue_id   Venue term ID.
 * @param callable|null $projection Optional public-config reader (tests).
 * @param callable|null $url        Optional venue inquiry URL builder (tests).
 * @return array
 */
function extrachill_booking_where_to_play_action( $action, $venue_id, ?callable $projection = null, ?callable $url = null ) {
	$venue_id = absint( $venue_id );
	if ( $venue_id < 1 ) {
		return $action;
	}

	$projection = $projection ?? static function ( int $id ) {
		return ( new \ExtraChillEvents\Core\VenueBookingConfig() )->get_public_projection( $id );
	};
	$config     = $projection( $venue_id );
	if ( ! is_array( $config ) || empty( $config['enabled'] ) ) {
		return $action;
	}

	$url  = $url ?? static function ( int $id ): string {
		$term = get_term( $id, 'venue' );
		return $term instanceof \WP_Term ? (string) \ExtraChillEvents\Core\VenueBookingEmbed::booking_url( $term ) : '';
	};
	$href = (string) $url( $venue_id );
	if ( '' === $href ) {
		return $action;
	}

	$parts    = explode( '#', $href, 2 );
	$fragment = isset( $parts[1] ) && '' !== $parts[1] ? $parts[1] : 'booking-inquiry';
	$base     = $parts[0] . ( str_contains( $parts[0], '?' ) ? '&' : '?' ) . 'ec_from=' . EXTRACHILL_BOOKING_WHERE_TO_PLAY_REF;

	return array(
		'type'      => 'inquiry',
		'label'     => __( 'Send booking inquiry', 'extrachill-booking' ),
		'url'       => $base . '#' . $fragment,
		'claim_url' => '',
	);
}

/**
 * Whether a referring URL came from a lookup inquiry link.
 *
 * @param string $referer Referring URL.
 * @return bool
 */
function extrachill_booking_is_where_to_play_referral( string $referer ): bool {
	if ( '' === $referer || ! str_contains( $referer, 'ec_from=' ) ) {
		return false;
	}
	$query = (string) wp_parse_url( $referer, PHP_URL_QUERY );
	if ( '' === $query ) {
		return false;
	}
	parse_str( $query, $args );
	return EXTRACHILL_BOOKING_WHERE_TO_PLAY_REF === ( $args['ec_from'] ?? '' );
}

/**
 * Record an inquiry sent from the lookup.
 *
 * Fires once per inquiry receipt: replays of the same idempotent inquiry
 * return the same public ID and are not counted again.
 *
 * @param mixed         $receipt  Inquiry admission result.
 * @param string        $referer  Referring URL of the inquiry request.
 * @param callable|null $tracker  Optional tracker (tests).
 * @param callable|null $seen     Optional once-per-receipt guard (tests).
 * @return bool Whether the inquiry was recorded.
 */
function extrachill_booking_track_where_to_play_inquiry( $receipt, string $referer, ?callable $tracker = null, ?callable $seen = null ): bool {
	if ( ! is_array( $receipt ) || empty( $receipt['public_id'] ) || ! extrachill_booking_is_where_to_play_referral( $referer ) ) {
		return false;
	}

	$seen = $seen ?? static function ( string $public_id ): bool {
		$key = 'ec_wtp_inquiry_' . md5( $public_id );
		if ( false !== get_transient( $key ) ) {
			return true;
		}
		set_transient( $key, 1, DAY_IN_SECONDS );
		return false;
	};
	if ( $seen( (string) $receipt['public_id'] ) ) {
		return false;
	}

	$tracker = $tracker ?? static function ( array $event_data ): void {
		if ( ! defined( 'EC_ANALYTICS_EVENT_BOOKING_INTEL_INQUIRY_SENT' ) ) {
			return;
		}
		$ability = wp_get_ability( 'extrachill/track-analytics-event' );
		if ( $ability ) {
			$ability->execute(
				array(
					'event_type' => constant( 'EC_ANALYTICS_EVENT_BOOKING_INTEL_INQUIRY_SENT' ),
					'event_data' => $event_data,
				)
			);
		}
	};
	$tracker(
		array(
			'venue_term_id' => absint( $receipt['venue_term_id'] ?? 0 ),
			'surface'       => 'where_to_play',
		)
	);

	return true;
}
