<?php
/** Resale-only ticket hosts for Events Bot submission review. */

namespace ExtraChillEvents\Abilities;

defined( 'ABSPATH' ) || exit;

final class ResaleTicketHosts {
	/** Return the URL's normalized host if it is a resale host or subdomain. */
	public static function match( string $url ): ?string {
		$host = strtolower( rtrim( (string) wp_parse_url( trim( $url ), PHP_URL_HOST ), '.' ) );
		if ( '' === $host ) {
			return null;
		}

		/** Filters the list of resale-only domains blocked by Events Bot. */
		$domains = apply_filters(
			'extrachill_events_resale_ticket_hosts',
			array(
				'ticketsmarter.com',
				'stubhub.com',
				'vividseats.com',
				'tickpick.com',
				'viagogo.com',
				'gametime.co',
				'ticketnetwork.com',
				'megaseats.com',
				'ticketcity.com',
				'ticketliquidator.com',
				'eventticketscenter.com',
			)
		);
		foreach ( (array) $domains as $domain ) {
			$domain = is_string( $domain ) ? strtolower( rtrim( trim( $domain ), '.' ) ) : '';
			if ( '' !== $domain && ( $host === $domain || str_ends_with( $host, '.' . $domain ) ) ) {
				return $host;
			}
		}
		return null;
	}
}
