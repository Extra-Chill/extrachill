<?php
/**
 * Geo_Query double for the calendar empty fallback tests.
 *
 * @package ExtraChillEvents\Tests
 */

namespace DataMachineEvents\Blocks\Calendar;

/** Returns fixture venue IDs ordered nearest first. */
class Geo_Query {

	/**
	 * Venue IDs within the radius, from the test fixture.
	 *
	 * @param float  $lat         Latitude.
	 * @param float  $lng         Longitude.
	 * @param float  $radius      Radius.
	 * @param string $radius_unit Unit.
	 * @return int[]
	 */
	public static function get_venue_ids_within_radius( float $lat, float $lng, float $radius = 25, string $radius_unit = 'mi' ): array {
		$GLOBALS['calendar_fallback_test']['geo_calls'][] = array( $lat, $lng, $radius, $radius_unit );
		return $GLOBALS['calendar_fallback_test']['geo_venues'] ?? array();
	}
}
