<?php
/**
 * festival_wire → news_wire migration logic.
 *
 * Plain class with no Data Machine dependency, so the logic is testable on its
 * own. EC_News_Wire_Post_Type_Migration adapts it to Data Machine's
 * migrations API (`news-wire.post-type`).
 *
 * GATED: until the option `ec_news_wire_migration_enabled` is truthy the
 * migration reports complete and apply() does nothing. Data Machine's runner
 * auto-queues every incomplete registered migration on web requests, so the
 * gate is what keeps this deploy behavior-neutral. marker() includes the gate
 * state, so enabling the option invalidates the runner's "complete" record
 * and the migration is picked up.
 *
 * Each post is migrated in place: it gets the `festivals` wire_topic when it
 * has no topic yet, then its post_type flips to news_wire through
 * $wpdb->update() and its cache is cleaned. Post IDs, meta, and existing
 * terms are untouched. Posts are processed in ascending ID order and the
 * remaining set is always "festival_wire posts", so batches are idempotent
 * and resume wherever the last one stopped.
 *
 * @package ExtraChillNewsWire
 * @since 0.9.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__ ) . '/core/post-types.php';

/**
 * Bounded, resumable festival_wire → news_wire migration.
 */
class EC_News_Wire_Post_Type_Migrator {

	/** Migration id on the Data Machine migrations API. */
	public const ID = 'news-wire.post-type';

	/** Bump to re-check the migration after changing what it does. */
	public const VERSION = 1;

	/** Per-site option that opens the gate. */
	public const ENABLED_OPTION = 'ec_news_wire_migration_enabled';

	/** wire_topic assigned to migrated posts that have no topic. */
	public const DEFAULT_TOPIC = 'festivals';

	/** Taxonomy holding the topic. */
	public const TOPIC_TAXONOMY = 'wire_topic';

	/**
	 * Whether the operator has opened the gate.
	 */
	public function is_enabled(): bool {
		return (bool) get_option( self::ENABLED_OPTION, false );
	}

	/**
	 * Completion marker: version plus gate state.
	 *
	 * A "complete" record written while gated goes stale once the gate opens.
	 */
	public function marker(): string {
		return self::VERSION . ':' . ( $this->is_enabled() ? 'enabled' : 'gated' );
	}

	/**
	 * Count festival_wire posts left to migrate (every status but auto-draft).
	 */
	public function remaining(): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration progress must read live rows.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_status <> 'auto-draft'",
				EC_NEWS_WIRE_LEGACY_POST_TYPE
			)
		);
	}

	/**
	 * Whether nothing is left to do. Always true while gated.
	 */
	public function is_complete(): bool {
		if ( ! $this->is_enabled() ) {
			return true;
		}

		return 0 === $this->remaining();
	}

	/**
	 * Report progress without mutating anything.
	 *
	 * @return array<string,mixed>
	 */
	public function inspect(): array {
		$enabled   = $this->is_enabled();
		$remaining = $this->remaining();

		if ( ! $enabled ) {
			$status = 'gated';
		} else {
			$status = 0 === $remaining ? 'complete' : 'migration_required';
		}

		return array(
			'status'    => $status,
			'enabled'   => $enabled,
			'remaining' => $remaining,
		);
	}

	/**
	 * Migrate the next $limit festival_wire posts in ascending ID order.
	 *
	 * @param int $limit Maximum posts this batch may touch.
	 * @return array<string,mixed> Includes success, complete, progress, status.
	 */
	public function apply( int $limit ): array {
		if ( ! $this->is_enabled() ) {
			return array(
				'success'   => true,
				'complete'  => true,
				'progress'  => 0,
				'migrated'  => 0,
				'status'    => 'gated',
				'remaining' => $this->remaining(),
			);
		}

		if ( ! taxonomy_exists( self::TOPIC_TAXONOMY ) ) {
			return array(
				'success'  => false,
				'complete' => false,
				'progress' => 0,
				'migrated' => 0,
				'status'   => 'error',
				'error'    => 'The wire_topic taxonomy is not registered in this request.',
			);
		}

		$topic_id = $this->default_topic_id();
		$stats    = array(
			'migrated'       => 0,
			'topics_added'   => 0,
			'topics_failed'  => 0,
			'update_failed'  => 0,
			'last_processed' => 0,
		);

		foreach ( $this->next_batch( max( 1, $limit ) ) as $post_id ) {
			$this->migrate_post( $post_id, $topic_id, $stats );
			$stats['last_processed'] = $post_id;
		}

		if ( $topic_id > 0 && $stats['topics_added'] > 0 ) {
			// Topics were attached while posts were still festival_wire, which
			// wire_topic's count callback ignores; recount now that they flipped.
			$topic = get_term( $topic_id, self::TOPIC_TAXONOMY );
			if ( $topic instanceof WP_Term ) {
				wp_update_term_count_now( array( (int) $topic->term_taxonomy_id ), self::TOPIC_TAXONOMY );
			}
		}

		$remaining = $this->remaining();
		$complete  = 0 === $remaining;
		// A batch that moved nothing because writes failed must not report
		// success, or the runner would retry the same rows forever.
		$stalled = ! $complete && 0 === $stats['migrated'] && $stats['update_failed'] > 0;

		if ( $stats['migrated'] > 0 || $stats['update_failed'] > 0 || $stats['topics_failed'] > 0 ) {
			do_action(
				'datamachine_log',
				$stats['update_failed'] > 0 || $stats['topics_failed'] > 0 ? 'warning' : 'info',
				'Migrated a batch of festival_wire posts to news_wire.',
				array_merge(
					$stats,
					array(
						'remaining' => $remaining,
						'complete'  => $complete,
					)
				)
			);
		}

		return array_merge(
			$stats,
			array(
				'success'   => ! $stalled,
				'complete'  => $complete,
				'progress'  => $stats['migrated'],
				'status'    => $complete ? 'complete' : ( $stalled ? 'error' : 'in_progress' ),
				'remaining' => $remaining,
			)
		);
	}

	/**
	 * IDs of the next festival_wire posts to migrate.
	 *
	 * @param int $limit Batch size.
	 * @return int[]
	 */
	private function next_batch( int $limit ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration must read live rows.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status <> 'auto-draft' ORDER BY ID ASC LIMIT %d",
				EC_NEWS_WIRE_LEGACY_POST_TYPE,
				$limit
			)
		);

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Term ID of the default topic, created when missing. 0 when unavailable.
	 */
	private function default_topic_id(): int {
		$term = get_term_by( 'slug', self::DEFAULT_TOPIC, self::TOPIC_TAXONOMY );
		if ( $term instanceof WP_Term ) {
			return (int) $term->term_id;
		}

		$created = wp_insert_term( ucfirst( self::DEFAULT_TOPIC ), self::TOPIC_TAXONOMY, array( 'slug' => self::DEFAULT_TOPIC ) );

		return is_wp_error( $created ) ? 0 : (int) $created['term_id'];
	}

	/**
	 * Migrate one post: topic first, then the post type flip.
	 *
	 * Assigning the topic before the flip keeps a crash between the two steps
	 * resumable: the post is still festival_wire and is picked up again.
	 *
	 * @param int               $post_id  Post ID.
	 * @param int               $topic_id Default topic term ID.
	 * @param array<string,int> $stats    Counters, updated in place.
	 */
	private function migrate_post( int $post_id, int $topic_id, array &$stats ): void {
		global $wpdb;

		$topics = wp_get_object_terms( $post_id, self::TOPIC_TAXONOMY, array( 'fields' => 'ids' ) );
		if ( ! is_wp_error( $topics ) && empty( $topics ) ) {
			$assigned = $topic_id > 0 ? wp_set_object_terms( $post_id, array( $topic_id ), self::TOPIC_TAXONOMY, false ) : null;
			if ( is_array( $assigned ) && ! empty( $assigned ) ) {
				++$stats['topics_added'];
			} else {
				++$stats['topics_failed'];
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- In-place type flip keeps IDs, meta, and terms.
		$updated = $wpdb->update(
			$wpdb->posts,
			array( 'post_type' => EC_NEWS_WIRE_POST_TYPE ),
			array(
				'ID'        => $post_id,
				'post_type' => EC_NEWS_WIRE_LEGACY_POST_TYPE,
			),
			array( '%s' ),
			array( '%d', '%s' )
		);

		clean_post_cache( $post_id );

		if ( false === $updated ) {
			++$stats['update_failed'];
			return;
		}

		if ( $updated > 0 ) {
			++$stats['migrated'];
		}
	}
}
