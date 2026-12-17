<?php
/**
 * Retention cohort response helpers.
 *
 * @package ExtraChill\Analytics
 */

defined( 'ABSPATH' ) || exit;

/**
 * A weekly cohort is mature once even its last signup could reach the horizon.
 *
 * @param int|false $week_start Monday UTC timestamp.
 * @param int       $as_of Observation cutoff timestamp.
 * @param int       $days Days of observation after the cohort week closes.
 * @return bool
 */
function extrachill_analytics_weekly_cohort_is_mature( $week_start, $as_of, $days ) {
	return false !== $week_start && $as_of >= $week_start + ( ( 7 + $days ) * DAY_IN_SECONDS );
}

/**
 * Apply observation-horizon semantics to exact-week cohort aggregates.
 *
 * @param array<\stdClass> $rows Cohort query rows.
 * @param string           $as_of UTC observation cutoff.
 * @return array<int,array<string,int|float|string|bool|null>> Cohort response rows.
 */
function extrachill_analytics_build_cohort_retention( $rows, $as_of ) {
	$cohorts = array();
	$as_of   = strtotime( $as_of . ' UTC' );

	foreach ( (array) $rows as $row ) {
		$week_start  = (string) $row->cohort_week_start;
		$week_time   = strtotime( $week_start . ' UTC' );
		$size        = (int) $row->cohort_size;
		$w1_mature   = extrachill_analytics_weekly_cohort_is_mature( $week_time, (int) $as_of, 7 );
		$w2_mature   = extrachill_analytics_weekly_cohort_is_mature( $week_time, (int) $as_of, 14 );
		$returned_w1 = (int) $row->returned_w1;
		$returned_w2 = (int) $row->returned_w2;

		$cohorts[] = array(
			// cohort_week remains for consumers that previously used YEARWEEK labels.
			'cohort_week'       => false !== $week_time ? gmdate( 'oW', $week_time ) : $week_start,
			'cohort_week_start' => $week_start,
			'cohort_size'       => $size,
			'w1_mature'         => $w1_mature,
			'w2_mature'         => $w2_mature,
			'returned_w1'       => $w1_mature ? $returned_w1 : null,
			'returned_w2'       => $w2_mature ? $returned_w2 : null,
			'retention_w1'      => $w1_mature && $size > 0 ? round( $returned_w1 / $size, 4 ) : null,
			'retention_w2'      => $w2_mature && $size > 0 ? round( $returned_w2 / $size, 4 ) : null,
		);
	}

	return $cohorts;
}
