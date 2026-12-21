<?php
/**
 * Cached public cloud IP ranges for anonymous analytics classification.
 *
 * @package ExtraChill\Analytics
 */

defined( 'ABSPATH' ) || exit;

const EXTRACHILL_ANALYTICS_DATACENTER_FEEDS = array(
	'aws'   => 'https://ip-ranges.amazonaws.com/ip-ranges.json',
	'gcp'   => 'https://www.gstatic.com/ipranges/cloud.json',
	'azure' => 'https://www.microsoft.com/en-us/download/confirmation.aspx?id=56519',
);

/** Schedule one daily refresh per network, including on plugin updates. */
function extrachill_analytics_schedule_datacenter_refresh() {
	if ( is_main_site() && ! wp_next_scheduled( 'extrachill_analytics_refresh_datacenter_ranges' ) ) {
		wp_schedule_event( time(), 'daily', 'extrachill_analytics_refresh_datacenter_ranges' );
	}
}
add_action( 'init', 'extrachill_analytics_schedule_datacenter_refresh' );
add_action( 'extrachill_analytics_refresh_datacenter_ranges', 'extrachill_analytics_refresh_datacenter_ranges' );

/** Refresh each provider independently; failures retain its last good cache for up to 30 days. */
function extrachill_analytics_refresh_datacenter_ranges() {
	foreach ( EXTRACHILL_ANALYTICS_DATACENTER_FEEDS as $provider => $url ) {
		if ( 'azure' === $provider ) {
			// Microsoft rotates the public service-tag filename weekly.
			$confirmation = extrachill_analytics_fetch_datacenter_feed( $url );
			if ( ! preg_match( '~https://download\.microsoft\.com/download/[a-f0-9/-]+/ServiceTags_Public_[0-9]{8}\.json~i', $confirmation, $matches ) ) {
				continue;
			}
			$url = $matches[0];
		}

		$data  = json_decode( extrachill_analytics_fetch_datacenter_feed( $url ), true );
		$index = extrachill_analytics_index_datacenter_ranges( extrachill_analytics_provider_cidrs( $provider, $data ) );
		if ( $index ) {
			set_site_transient( 'extrachill_analytics_datacenter_' . $provider, $index, 30 * DAY_IN_SECONDS );
		}
	}
}

/**
 * Fetch a provider document, bounded and only called from the refresh task.
 *
 * @param string $url Provider URL.
 * @return string Document body, or an empty string on failure.
 */
function extrachill_analytics_fetch_datacenter_feed( $url ) {
	$response = wp_safe_remote_get(
		$url,
		array(
			'timeout'             => 10,
			'limit_response_size' => 10 * MB_IN_BYTES,
		)
	);

	return 200 === wp_remote_retrieve_response_code( $response ) ? wp_remote_retrieve_body( $response ) : '';
}

/**
 * Extract public cloud prefixes from provider-specific JSON.
 *
 * @param string $provider Provider identifier.
 * @param mixed  $data     Decoded JSON response.
 * @return string[]
 */
function extrachill_analytics_provider_cidrs( $provider, $data ) {
	if ( ! is_array( $data ) ) {
		return array();
	}

	if ( 'azure' === $provider ) {
		foreach ( (array) ( $data['values'] ?? array() ) as $tag ) {
			if ( 'AzureCloud' === ( $tag['name'] ?? '' ) ) {
				return (array) ( $tag['properties']['addressPrefixes'] ?? array() );
			}
		}
		return array();
	}

	if ( 'aws' === $provider ) {
		return array_merge(
			array_column( (array) ( $data['prefixes'] ?? array() ), 'ip_prefix' ),
			array_column( (array) ( $data['ipv6_prefixes'] ?? array() ), 'ipv6_prefix' )
		);
	}

	$prefixes = (array) ( $data['prefixes'] ?? array() );
	return array_merge( array_column( $prefixes, 'ipv4Prefix' ), array_column( $prefixes, 'ipv6Prefix' ) );
}

/**
 * Encode the leading bits of a packed IP as a cache-safe key.
 *
 * @param string $packed Packed IP address.
 * @param int    $bits   Prefix length.
 * @return string
 */
function extrachill_analytics_datacenter_prefix_key( $packed, $bits ) {
	$bytes  = intdiv( $bits, 8 );
	$prefix = substr( $packed, 0, $bytes );
	$tail   = $bits % 8;
	if ( $tail ) {
		$prefix .= chr( ord( $packed[ $bytes ] ) & ( 0xff << ( 8 - $tail ) ) );
	}
	return bin2hex( $prefix );
}

/**
 * Validate and index CIDRs by family and prefix length for bounded lookups.
 *
 * @param array $cidrs Provider CIDRs.
 * @return array
 */
function extrachill_analytics_index_datacenter_ranges( $cidrs ) {
	$index = array();
	foreach ( $cidrs as $cidr ) {
		if ( ! is_string( $cidr ) || ! preg_match( '~^([0-9a-f:.]+)/([0-9]{1,3})$~iD', $cidr, $parts ) ) {
			continue;
		}
		$packed = inet_pton( $parts[1] );
		$bits   = (int) $parts[2];
		if ( false === $packed || $bits < 1 || $bits > 8 * strlen( $packed ) ) {
			continue;
		}
		$index[ strlen( $packed ) ][ $bits ][ extrachill_analytics_datacenter_prefix_key( $packed, $bits ) ] = true;
	}
	return $index;
}

/**
 * Match an IP against the cached provider ranges. Never fetch during classification.
 *
 * @param string $ip Client IP (normally provided by the web server in REMOTE_ADDR).
 * @return bool
 */
function extrachill_analytics_is_datacenter_ip( $ip ) {
	if ( ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
		return false;
	}
	$packed = inet_pton( $ip );
	if ( false === $packed ) {
		return false;
	}
	if ( str_starts_with( $packed, str_repeat( "\0", 10 ) . "\xff\xff" ) ) {
		$packed = substr( $packed, 12 );
	}
	foreach ( EXTRACHILL_ANALYTICS_DATACENTER_FEEDS as $provider => $url ) {
		$index = get_site_transient( 'extrachill_analytics_datacenter_' . $provider );
		foreach ( $index[ strlen( $packed ) ] ?? array() as $bits => $prefixes ) {
			if ( isset( $prefixes[ extrachill_analytics_datacenter_prefix_key( $packed, $bits ) ] ) ) {
				return true;
			}
		}
	}
	return false;
}
