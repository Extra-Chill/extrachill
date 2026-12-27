<?php
/**
 * Community totals, readable from any blog through the Community contract.
 *
 * Loaded lazily by contract.php and run on the Community blog.
 *
 * @package ExtraChillCommunity
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'extrachill_community_read_stats' ) ) {
	/**
	 * Count published forums, topics and replies, ranked members and upvotes.
	 *
	 * @return array{forums:int,topics:int,replies:int,active_users:int,total_upvotes:int}|WP_Error
	 */
	function extrachill_community_read_stats() {
		global $wpdb;

		$count_posts = 'SELECT COUNT(*) FROM %i WHERE post_type = %s AND post_status = %s';
		$queries     = array(
			'forums'        => array( $count_posts, $wpdb->posts, 'forum', 'publish' ),
			'topics'        => array( $count_posts, $wpdb->posts, 'topic', 'publish' ),
			'replies'       => array( $count_posts, $wpdb->posts, 'reply', 'publish' ),
			'active_users'  => array( 'SELECT COUNT(DISTINCT user_id) FROM %i WHERE meta_key = %s', $wpdb->usermeta, 'extrachill_total_points' ),
			'total_upvotes' => array( 'SELECT COALESCE(SUM(meta_value), 0) FROM %i WHERE meta_key = %s', $wpdb->postmeta, 'upvote_count' ),
		);
		$stats       = array(
			'forums'        => 0,
			'topics'        => 0,
			'replies'       => 0,
			'active_users'  => 0,
			'total_upvotes' => 0,
		);
		foreach ( $queries as $field => $query ) {
			$value = $wpdb->get_var( $wpdb->prepare( ...$query ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fixed queries above; consumers cache the totals.
			if ( '' !== (string) $wpdb->last_error ) {
				return new WP_Error( 'community_stats_read_failed', 'Community totals could not be read.', array( 'status' => 503 ) );
			}
			$stats[ $field ] = (int) $value;
		}
		return $stats;
	}
}
