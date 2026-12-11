<?php
/**
 * Automatic team tier transitions on the main site.
 *
 * @package ExtraChill\Users
 */

defined( 'ABSPATH' ) || exit;

const EC_USERS_TEAM_TIER_SWEEP = 'extrachill_users_team_tier_sweep';

/**
 * Whether Co-Authors Plus is loaded and exposes its byline API.
 */
function ec_users_coauthors_available(): bool {
	global $coauthors_plus;
	return is_object( $coauthors_plus ) && method_exists( $coauthors_plus, 'get_coauthor_by' ) && method_exists( $coauthors_plus, 'get_author_term' );
}

/** CAP author taxonomy name. */
function ec_users_coauthor_taxonomy(): string {
	global $coauthors_plus;
	return is_object( $coauthors_plus ) && ! empty( $coauthors_plus->coauthor_taxonomy ) ? (string) $coauthors_plus->coauthor_taxonomy : 'author';
}

/**
 * Resolve the WP user ID behind a Co-Authors Plus byline object.
 *
 * @param object $coauthor CAP co-author (WP user or guest author).
 * @return int User ID, or 0 for an unlinked guest author.
 */
function ec_users_coauthor_user_id( object $coauthor ): int {
	if ( isset( $coauthor->type ) && 'guest-author' === $coauthor->type ) {
		$linked = empty( $coauthor->linked_account ) ? false : get_user_by( 'login', $coauthor->linked_account );
		return $linked ? (int) $linked->ID : 0;
	}
	return isset( $coauthor->ID ) ? (int) $coauthor->ID : 0;
}

/**
 * User IDs credited on a post: every linked co-author, or post_author without CAP.
 *
 * @param WP_Post $post Post.
 * @return int[] User IDs.
 */
function ec_users_get_post_byline_user_ids( WP_Post $post ): array {
	$user_ids = array( (int) $post->post_author );
	if ( ec_users_coauthors_available() && function_exists( 'get_coauthors' ) ) {
		foreach ( (array) get_coauthors( $post->ID ) as $coauthor ) {
			if ( is_object( $coauthor ) ) {
				$user_ids[] = ec_users_coauthor_user_id( $coauthor );
			}
		}
	}
	return array_values( array_unique( array_filter( $user_ids ) ) );
}

/**
 * CAP author term IDs for a user's bylines, including a linked guest author.
 *
 * @param WP_User $user User.
 * @return int[] Term IDs in the CAP author taxonomy.
 */
function ec_users_get_coauthor_term_ids( WP_User $user ): array {
	global $coauthors_plus;
	if ( ! ec_users_coauthors_available() ) {
		return array();
	}

	$taxonomy   = ec_users_coauthor_taxonomy();
	$candidates = array( $user );
	// CAP swaps in the guest author linked to this account when one exists.
	$coauthor = $coauthors_plus->get_coauthor_by( 'user_login', $user->user_login );
	if ( is_object( $coauthor ) ) {
		$candidates[] = $coauthor;
	}

	$term_ids = array();
	foreach ( $candidates as $candidate ) {
		$terms = array( $coauthors_plus->get_author_term( $candidate ) );
		if ( ! empty( $candidate->user_nicename ) ) {
			$terms[] = get_term_by( 'slug', 'cap-' . $candidate->user_nicename, $taxonomy );
		}
		foreach ( $terms as $term ) {
			if ( $term instanceof WP_Term && $taxonomy === $term->taxonomy ) {
				$term_ids[] = (int) $term->term_id;
			}
		}
	}
	return array_values( array_unique( $term_ids ) );
}

/**
 * Whether a user has a published main-site post as author or co-author.
 *
 * @param WP_User  $user  User.
 * @param int|null $after Only count posts published at or after this timestamp.
 */
function ec_users_has_published_byline( WP_User $user, ?int $after = null ): bool {
	$base = array(
		'post_type'        => 'post',
		'post_status'      => 'publish',
		'fields'           => 'ids',
		'posts_per_page'   => 1,
		'no_found_rows'    => true,
		'suppress_filters' => true,
	);
	if ( null !== $after ) {
		$base['date_query'] = array(
			array(
				'column'    => 'post_date_gmt',
				'after'     => gmdate( 'Y-m-d H:i:s', $after ),
				'inclusive' => true,
			),
		);
	}

	if ( ( new WP_Query( $base + array( 'author' => (int) $user->ID ) ) )->posts ) {
		return true;
	}

	$term_ids = ec_users_get_coauthor_term_ids( $user );
	if ( ! $term_ids ) {
		return false;
	}
	$query = $base + array(
		'tax_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- Daily sweep over a small team.
			array(
				'taxonomy' => ec_users_coauthor_taxonomy(),
				'field'    => 'term_id',
				'terms'    => $term_ids,
			),
		),
	);
	return (bool) ( new WP_Query( $query ) )->posts;
}

/**
 * Promote every pending team member credited on a published main-site post.
 *
 * @param WP_Post $post Published post.
 */
function ec_users_promote_pending_bylines( WP_Post $post ): void {
	if ( 'publish' !== $post->post_status || 'post' !== $post->post_type || ! is_main_site() ) {
		return;
	}
	foreach ( ec_users_get_post_byline_user_ids( $post ) as $user_id ) {
		if ( 'pending' === ec_users_get_team_tier( $user_id ) ) {
			ec_users_set_team_tier( $user_id, 'active' );
		}
	}
}

/**
 * Promote pending authors when an editorial post is first published on main.
 *
 * @param string  $new_status New post status.
 * @param string  $old_status Previous post status.
 * @param WP_Post $post       Published post.
 */
function ec_users_promote_pending_author( string $new_status, string $old_status, WP_Post $post ): void {
	if ( 'publish' !== $new_status || 'publish' === $old_status ) {
		return;
	}
	ec_users_promote_pending_bylines( $post );
}
add_action( 'transition_post_status', 'ec_users_promote_pending_author', 10, 3 );

/**
 * Promote pending co-authors when CAP bylines are saved on a published post.
 *
 * CAP writes its author terms after the status transition, and co-authors can
 * be added to an already published post.
 *
 * @param int    $object_id Object ID.
 * @param array  $terms     Terms.
 * @param array  $tt_ids    Term taxonomy IDs.
 * @param string $taxonomy  Taxonomy.
 */
function ec_users_promote_pending_coauthors( int $object_id, $terms, $tt_ids, string $taxonomy ): void {
	if ( ! ec_users_coauthors_available() || ec_users_coauthor_taxonomy() !== $taxonomy ) {
		return;
	}
	$post = get_post( $object_id );
	if ( $post instanceof WP_Post ) {
		ec_users_promote_pending_bylines( $post );
	}
}
add_action( 'set_object_terms', 'ec_users_promote_pending_coauthors', 10, 4 );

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

			if ( ec_users_has_published_byline( $user, 'active' === $tier ? $active_cutoff : null ) ) {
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
