<?php
/**
 * Studio submission review queue — main-site query and edit-access helpers.
 *
 * Compose blog submissions are BORN ON MAIN (blog 1) and land there as
 * `pending` under the writer's authorship (see inc/compose/rest.php and
 * Extra-Chill/extrachill-studio#106/#107). The Studio Review tab surfaces
 * them through the `extrachill/list-review-submissions` and
 * `extrachill/read-review-submissions` abilities, which read the queue
 * through the helpers below.
 *
 * The queue is MAIN's pending posts by active or pending Extra Chill team
 * members and administrators. Studio provenance (`_ec_studio_submission`) enriches the
 * submitted timestamp when present, but is deliberately not an admission
 * rule: a failed or bypassed marker write must not make pending editorial
 * work invisible.
 *
 * This plugin is active only on Studio (blog 12); the DATA is main-side, so
 * the query runs via switch_to_blog + WP_Query, mirroring the cross-site
 * pattern the compose proxy already uses.
 *
 * Distinct from #42 (SOCIALS submissions): that queue is for social drafts;
 * this one is strictly the BLOG compose editorial queue.
 *
 * @package    ExtraChillStudio
 * @subpackage ReviewSubmissions
 * @since      0.20.1
 */

defined( 'ABSPATH' ) || exit;

/**
 * Main-site capability that unlocks the edit link on queue rows.
 *
 * `edit_others_posts` is the core capability that distinguishes editors from
 * authors/contributors; reviewers without it can read but not edit.
 */
const EC_STUDIO_REVIEW_QUEUE_CAP = 'edit_others_posts';

/**
 * Retired hourly recovery hook. Editor alerts now come from extrachill-users'
 * review-notify observer on core's pending transition; the event is cleared.
 */
const EC_STUDIO_LEGACY_REVIEW_NOTIFICATION_CRON = 'ec_studio_recover_review_notifications';

/**
 * Check the current user's editorial capability in the main-site context.
 *
 * Multisite roles are site-specific, so Studio access does not imply main-site
 * review access.
 *
 * @param int $main_blog_id Main site blog ID.
 * @return bool Whether the current user can review others' posts on main.
 */
function ec_studio_review_queue_user_can_review_main( int $main_blog_id ): bool {
	if ( $main_blog_id <= 0 ) {
		return false;
	}

	switch_to_blog( $main_blog_id );
	try {
		return current_user_can( EC_STUDIO_REVIEW_QUEUE_CAP );
	} finally {
		restore_current_blog();
	}
}

/**
 * Fetch pending Studio submissions from main extrachill.com.
 *
 * Runs a WP_Query inside `switch_to_blog( main )` for pending posts authored by
 * active or pending Extra Chill team members or administrators. WordPress's pending status is the
 * authoritative editorial handoff; Studio provenance is optional metadata and
 * must never gate visibility.
 *
 * Each returned row is a plain array of the queue fields, resolved
 * WHILE STILL in main's context (author display name, edit/preview URLs) so the
 * caller never has to switch blogs again. This keeps all cross-site work in one
 * switch/restore pair.
 *
 * @since 0.20.1
 *
 * @param int $main_blog_id Resolved main blog id.
 * @return array<int, array<string, mixed>> Queue rows.
 */
function ec_studio_review_queue_fetch_submissions( int $main_blog_id ): array {
	if ( $main_blog_id <= 0 ) {
		return array();
	}

	$rows = array();

	switch_to_blog( $main_blog_id );
	try {
		$team_author_ids = get_users(
			array(
				'role__in' => array( 'extra_chill_team', 'extra_chill_pending', 'administrator' ),
				'fields'   => 'ID',
			)
		);
		$team_author_ids = array_map( 'intval', $team_author_ids );
		if ( empty( $team_author_ids ) ) {
			return array();
		}

		$query = new \WP_Query(
			array(
				'post_type'      => 'post',
				'post_status'    => 'pending',
				'author__in'     => $team_author_ids,
				'orderby'        => 'modified',
				'order'          => 'DESC',
				'posts_per_page' => -1,
				'no_found_rows'  => true,
			)
		);

		foreach ( $query->posts as $post ) {
			if ( ! $post instanceof \WP_Post ) {
				$post = get_post( $post );
			}
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}

			$submission = get_post_meta( $post->ID, '_ec_studio_submission', true );

			$submitted_at = is_array( $submission ) && ! empty( $submission['submitted_at'] )
				? (string) $submission['submitted_at']
				: '';

			$author_id   = (int) $post->post_author;
			$author_name = $author_id > 0 ? (string) get_the_author_meta( 'display_name', $author_id ) : '';

			$title = (string) get_the_title( $post );

			$rows[] = array(
				'id'           => (int) $post->ID,
				'author_id'    => $author_id,
				'title'        => '' !== $title ? $title : __( '(no title)', 'extrachill-studio' ),
				'author'       => '' !== $author_name ? $author_name : __( 'Unknown', 'extrachill-studio' ),
				'submitted_at' => $submitted_at,
				'modified_gmt' => (string) $post->post_modified_gmt,
				'edit_url'     => (string) get_edit_post_link( $post->ID, 'raw' ),
				'preview_url'  => (string) get_preview_post_link( $post ),
			);
		}
	} finally {
		restore_current_blog();
	}

	return $rows;
}

/** Clear the retired hourly recovery event left scheduled by earlier versions. */
function ec_studio_review_queue_clear_legacy_notification_cron(): void {
	if ( wp_next_scheduled( EC_STUDIO_LEGACY_REVIEW_NOTIFICATION_CRON ) ) {
		wp_clear_scheduled_hook( EC_STUDIO_LEGACY_REVIEW_NOTIFICATION_CRON );
	}
}
add_action( 'init', 'ec_studio_review_queue_clear_legacy_notification_cron' );
