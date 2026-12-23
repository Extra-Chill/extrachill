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
 * the Blog contract owns the article projection.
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
	return $main_blog_id > 0 && current_user_can_for_site( $main_blog_id, EC_STUDIO_REVIEW_QUEUE_CAP );
}

/**
 * Fetch pending Studio submissions from main extrachill.com.
 *
 * Previously ran WP_Query inside `switch_to_blog( main )` for pending posts authored by
 * active or pending Extra Chill team members or administrators. WordPress's pending status is the
 * authoritative editorial handoff; Studio provenance is optional metadata and
 * must never gate visibility.
 *
 * Each returned row is a plain array of the queue fields, resolved
 * by the Blog contract (author display name, edit/preview URLs).
 *
 * @since 0.20.1
 *
 * @param int $main_blog_id Resolved main blog id.
 * @return array<int, array<string, mixed>> Queue rows.
 */
function ec_studio_review_queue_fetch_submissions( int $main_blog_id ): array {
	return $main_blog_id > 0 ? ec_blog_pending_team_articles() : array();
}

/** Clear the retired hourly recovery event left scheduled by earlier versions. */
function ec_studio_review_queue_clear_legacy_notification_cron(): void {
	if ( wp_next_scheduled( EC_STUDIO_LEGACY_REVIEW_NOTIFICATION_CRON ) ) {
		wp_clear_scheduled_hook( EC_STUDIO_LEGACY_REVIEW_NOTIFICATION_CRON );
	}
}
add_action( 'init', 'ec_studio_review_queue_clear_legacy_notification_cron' );
