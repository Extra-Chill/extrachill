<?php
/**
 * Event-source intake dependency registration.
 *
 * @package ExtraChillEvents\Providers
 */

namespace ExtraChillEvents\Providers;

defined( 'ABSPATH' ) || exit;

/**
 * Loads the event-source intake table once.
 *
 * The `/event-source/*` REST routes are extrachill-api adapters over the
 * event-source abilities.
 */
final class EventSourceIntakeProvider {

	/**
	 * Whether dependencies have loaded.
	 *
	 * @var bool
	 */
	private static $registered = false;

	/**
	 * Register the event-source intake dependencies.
	 *
	 * @return bool Whether the provider is registered.
	 */
	public static function register(): bool {
		if ( self::$registered ) {
			return true;
		}

		if ( ! function_exists( 'add_action' ) ) {
			return false;
		}

		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/ArtistUrlSubmissionsTable.php';

		add_filter( 'datamachine_term_merge_blockers', array( self::class, 'artist_merge_blockers' ), 10, 2 );
		self::$registered = true;
		return true;
	}

	/**
	 * Protect artist references in the Events review queue.
	 *
	 * @param array    $blockers Existing merge blockers.
	 * @param \WP_Term $source Term about to be deleted.
	 * @return array Merge blockers.
	 */
	public static function artist_merge_blockers( array $blockers, \WP_Term $source ): array {
		if ( 'artist' === $source->taxonomy && function_exists( 'ec_get_blog_id' ) && get_current_blog_id() === (int) ec_get_blog_id( 'events' ) && \ExtraChillEvents\Core\ArtistUrlSubmissionsTable::has_pending_artist_reference( (int) $source->term_id ) ) {
			$blockers[] = array(
				'code'    => 'artist_url_submission',
				'message' => __( 'The source artist term is linked to a pending artist URL submission.', 'extrachill-events' ),
			);
		}
		return $blockers;
	}
}
