<?php
/**
 * Automatic team tier transitions on the main site.
 *
 * @package ExtraChill\Users
 */

defined( 'ABSPATH' ) || exit;

const EC_USERS_TEAM_TIER_SWEEP = 'extrachill_users_team_tier_sweep';

/**
 * Promote a pending author when an editorial post is first published on main.
 *
 * @param string  $new_status New post status.
 * @param string  $old_status Previous post status.
 * @param WP_Post $post       Published post.
 */
function ec_users_promote_pending_author( string $new_status, string $old_status, WP_Post $post ): void {
	if ( 'publish' !== $new_status || 'publish' === $old_status || 'post' !== $post->post_type || ! is_main_site() ) {
		return;
	}

	$user_id = (int) $post->post_author;
	if ( $user_id && 'pending' === ec_users_get_team_tier( $user_id ) ) {
		ec_users_set_team_tier( $user_id, 'active' );
	}
}
add_action( 'transition_post_status', 'ec_users_promote_pending_author', 10, 3 );

/**
 * Expire unused invitations and move inactive team members to alumni.
 *
 * @param bool $dry_run Return proposed transitions without writing or logging them.
 * @return array<int,array{user_id:int,from:string,to:string}> Proposed or applied changes.
 */
function ec_users_sweep_team_tiers( bool $dry_run = false ): array {
	$changes       = array();
	$now           = time();
	$active_cutoff = (int) strtotime( '-12 months', $now );
	$main_id       = (int) get_main_site_id();
	$switched      = (int) get_current_blog_id() !== $main_id;
	if ( $switched ) {
		switch_to_blog( $main_id );
	}

	try {
		$users = get_users( array( 'role__in' => array( EC_USERS_TEAM_TIER_ROLES['pending'], EC_USERS_TEAM_ROLE ) ) );
		foreach ( $users as $user ) {
			$user_id = (int) $user->ID;
			if ( is_super_admin( $user_id ) || get_user_meta( $user_id, 'extrachill_team_tier_locked', true ) ) {
				continue;
			}

			$tier = ec_users_get_team_tier( $user_id );
			if ( 'pending' === $tier ) {
				$pending_since = (int) get_user_meta( $user_id, 'extrachill_team_pending_since', true );
				$registered    = strtotime( $user->user_registered . ' UTC' );
				$since         = max( $pending_since, (int) $registered );
				if ( ! $since || $since >= $now - 90 * DAY_IN_SECONDS ) {
					continue;
				}
				$target = 'none';
			} elseif ( 'active' === $tier ) {
				if ( (int) get_user_meta( $user_id, 'last_active', true ) >= $active_cutoff ) {
					continue;
				}
				$target = 'alumni';
			} else {
				continue;
			}

			$post_query = array(
				'author'         => $user_id,
				'post_type'      => 'post',
				'post_status'    => 'publish',
				'fields'         => 'ids',
				'posts_per_page' => 1,
				'no_found_rows'  => true,
			);
			if ( 'active' === $tier ) {
				$post_query['date_query'] = array(
					array(
						'column'    => 'post_date_gmt',
						'after'     => gmdate( 'Y-m-d H:i:s', $active_cutoff ),
						'inclusive' => true,
					),
				);
			}
			if ( ( new WP_Query( $post_query ) )->posts ) {
				continue;
			}

			if ( ! $dry_run ) {
				$result = ec_users_set_team_tier( $user_id, $target );
				if ( ! $result['sites_removed'] ) {
					continue;
				}
				error_log( sprintf( 'extrachill-users: team tier sweep changed user %d from %s to %s.', $user_id, $tier, $target ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Operational record of automatic demotions.
			}
			$changes[] = array(
				'user_id' => $user_id,
				'from'    => $tier,
				'to'      => $target,
			);
		}
	} finally {
		if ( $switched ) {
			restore_current_blog();
		}
	}

	return $changes;
}
add_action( EC_USERS_TEAM_TIER_SWEEP, 'ec_users_sweep_team_tiers', 10, 0 );

/** Schedule a single daily sweep on the main site. */
function ec_users_schedule_team_tier_sweep(): void {
	if ( is_main_site() && ! wp_next_scheduled( EC_USERS_TEAM_TIER_SWEEP ) ) {
		wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', EC_USERS_TEAM_TIER_SWEEP );
	}
}
add_action( 'init', 'ec_users_schedule_team_tier_sweep' );
