<?php
/**
 * Who may skip moderation on public submissions.
 *
 * Trust is expressed through WordPress capabilities, never role names, so
 * the role owner (extrachill-users) decides who holds them:
 *
 * - `manage_options`: site administrators (and network super admins).
 * - `access_events_admin` (TeamAuthorization::ACCESS_CAPABILITY): the
 *   events staff capability, granted today by the Extra Chill Team role.
 *
 * @package ExtraChillEvents
 */

namespace ExtraChillEvents\Abilities;

defined( 'ABSPATH' ) || exit;

final class SubmissionTrustPolicy {
	/** Capabilities that mark a user as events staff. */
	public const STAFF_CAPABILITIES = array( 'manage_options', 'access_events_admin' );
	public const REPEAT_OPTION      = 'extrachill_events_bot_trusted_repeat_submitters';
	private const DEFAULT_MINIMUM   = 3;

	/** Repeat trust only waives unreadable sources during bot review, never intake moderation. */
	public static function trustsRepeatSubmitter( int $post_id ): bool {
		$config = get_site_option( self::REPEAT_OPTION, array() );
		if ( ! is_array( $config ) || ! in_array( $config['enabled'] ?? false, array( true, 1, '1' ), true ) ) {
			return false;
		}
		$email = self::submissionEmail( $post_id );
		if ( '' === $email || get_option( self::rejectionKey( $email ), false ) ) {
			return false;
		}
		$minimum = max( 1, (int) ( $config['minimum_approvals'] ?? self::DEFAULT_MINIMUM ) );
		$args    = array(
			'post_type'    => 'data_machine_events',
			'post__not_in' => array( $post_id ),
			'fields'       => 'ids',
			'meta_query'   => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Exact source and submitter match; results are bounded.
				array(
					'key'   => '_datamachine_event_source',
					'value' => 'event_submission',
				),
				array(
					'key'   => '_datamachine_submitter_email',
					'value' => $email,
				),
			),
		);
		// Include existing rejections in trash, even if they predate the durable marker.
		$rejections = array(
			'post_status'    => 'trash',
			'posts_per_page' => 1,
		);
		if ( get_posts( $args + $rejections ) ) {
			return false;
		}
		$approvals = array(
			'post_status'    => 'publish',
			'posts_per_page' => $minimum,
		);
		return count( get_posts( $args + $approvals ) ) >= $minimum;
	}

	/** Retain review rejections even after WordPress empties the trash. */
	public static function recordRejection( int $post_id ): void {
		$email = self::submissionEmail( $post_id );
		if ( '' !== $email ) {
			add_option( self::rejectionKey( $email ), 1, '', false );
		}
	}

	private static function submissionEmail( int $post_id ): string {
		if ( 'event_submission' !== get_post_meta( $post_id, '_datamachine_event_source', true ) ) {
			return '';
		}
		$email = strtolower( trim( (string) get_post_meta( $post_id, '_datamachine_submitter_email', true ) ) );
		return is_email( $email ) ? $email : '';
	}

	private static function rejectionKey( string $email ): string {
		return '_extrachill_events_rejected_' . hash_hmac( 'sha256', $email, wp_salt( 'auth' ) );
	}

	/**
	 * Events staff: their submissions publish or activate without review.
	 *
	 * @param int $user_id User ID.
	 */
	public static function isStaff( int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		foreach ( self::STAFF_CAPABILITIES as $capability ) {
			if ( user_can( $user_id, $capability ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- access_events_admin is granted by the team role.
				return true;
			}
		}
		return false;
	}

	/**
	 * Single-event trust: staff, or a claimed account with a prior published event.
	 *
	 * @param int  $user_id       User ID.
	 * @param bool $authenticated Whether the request is authenticated as that user.
	 */
	public static function trusts( int $user_id, bool $authenticated ): bool {
		if ( ! $authenticated || $user_id <= 0 || '1' === (string) get_user_meta( $user_id, 'ec_unclaimed', true ) ) {
			return false;
		}

		if ( self::isStaff( $user_id ) ) {
			return true;
		}

		return (bool) get_posts(
			array(
				'post_type'      => defined( 'DATA_MACHINE_EVENTS_POST_TYPE' ) ? DATA_MACHINE_EVENTS_POST_TYPE : 'data_machine_events',
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_key'       => '_datamachine_submitted_by',
				'meta_value'     => (string) $user_id,
			)
		);
	}
}
