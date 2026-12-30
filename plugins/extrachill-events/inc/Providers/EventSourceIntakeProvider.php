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
		add_filter( 'datamachine_term_merge_blockers', array( self::class, 'artist_unused_deletion_blockers' ), 10, 3 );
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
		if ( 'artist' === $source->taxonomy && get_current_blog_id() === (int) ec_get_blog_id( 'events' ) && \ExtraChillEvents\Core\ArtistUrlSubmissionsTable::has_pending_artist_reference( (int) $source->term_id ) ) {
			$blockers[] = array(
				'code'    => 'artist_url_submission',
				'message' => __( 'The source artist term is linked to a pending artist URL submission.', 'extrachill-events' ),
			);
		}
		return $blockers;
	}

	/**
	 * Protect artists covered on the main site from unused-term deletion, not merges.
	 *
	 * @param array         $blockers Existing merge blockers.
	 * @param \WP_Term      $source   Term about to be deleted.
	 * @param \WP_Term|null $target   Destination term (the source itself for unused deletion).
	 * @return array Merge blockers.
	 */
	public static function artist_unused_deletion_blockers( array $blockers, \WP_Term $source, ?\WP_Term $target = null ): array {
		if ( 'artist' !== $source->taxonomy || null === $target || $source->term_taxonomy_id !== $target->term_taxonomy_id || get_current_blog_id() !== (int) ec_get_blog_id( 'events' ) ) {
			return $blockers;
		}

		if ( ec_network_artist_coverage_cards( $source->slug, 1, (int) ec_get_blog_id( 'main' ) ) ) {
			$blockers[] = array(
				'code'    => 'artist_main_site_coverage',
				'message' => __( 'The artist is linked to published posts on the main site.', 'extrachill-events' ),
			);
		}

		return $blockers;
	}
}
