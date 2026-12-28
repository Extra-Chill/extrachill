<?php
/**
 * Daily retention for site-local generated OG cards.
 *
 * @package ExtraChillNetwork\OgCards
 */

namespace ExtraChillNetwork\OgCards;

use DataMachine\Engine\AI\System\Tasks\SystemTask;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class OgCardRetentionTask extends SystemTask {

	public const TYPE        = 'og_card_retention';
	private const BATCH_SIZE = 250;
	// A renderer writes the file before recording the URL in post meta.
	private const ORPHAN_MIN_AGE = 3600;

	public function getTaskType(): string {
		return self::TYPE;
	}

	public function requiresAgentContext(): bool {
		return false;
	}

	public static function getTaskMeta(): array {
		return array(
			'label'           => 'OG Card Retention',
			'description'     => 'Remove expired event cards and orphan files from the site upload bucket.',
			'setting_key'     => 'og_card_retention_enabled',
			'default_enabled' => true,
			'supports_run'    => true,
		);
	}

	public function executeTask( int $jobId, array $params ): void {
		try {
			$this->completeJob( $jobId, self::sweep() );
		} catch ( \RuntimeException $error ) {
			$this->failJob( $jobId, $error->getMessage() );
		}
	}

	/** Scan only posts with card meta, then reconcile the bucket in file batches. */
	public static function sweep(): array {
		global $wpdb;

		$now     = time();
		$expired = 0;
		if ( function_exists( 'datamachine_get_event_dates' ) ) {
			// Read the IDs once. Paging this join with DISTINCT, ORDER BY and LIMIT
			// made MariaDB rebuild a temporary table of the remaining cards per page.
			// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Live card references; results must not be cached.
			$ids = $wpdb->get_col( $wpdb->prepare(
				"SELECT DISTINCT m.post_id FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE p.post_type = %s AND m.meta_key IN (%s, %s)",
				EVENT_POST_TYPE,
				OgCardGenerationTask::META_URL,
				OgCardGenerationTask::META_SIGNATURE
			) );
			// phpcs:enable WordPress.DB.DirectDatabaseQuery
			self::check_query();
			foreach ( array_chunk( $ids, self::BATCH_SIZE ) as $chunk ) {
				foreach ( $chunk as $id ) {
					$id = (int) $id;
					if ( false === event_in_card_window( $id, $now ) ) {
						OgCardGenerationTask::invalidate( $id );
						purge_card_page( $id );
						++$expired;
					}
				}
				if ( wp_cache_supports( 'flush_runtime' ) ) {
					wp_cache_flush_runtime();
				}
			}
		}

		$orphans = 0;
		$batch   = array();
		foreach ( self::bucket_files() as $name => $path ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A concurrent regeneration or delete may remove the entry after iteration.
			$mtime = @filemtime( $path );
			if ( false === $mtime || $mtime > $now - self::ORPHAN_MIN_AGE ) {
				continue;
			}
			$batch[ $name ] = $path;
			if ( count( $batch ) === self::BATCH_SIZE ) {
				$orphans += self::remove_orphans( $batch );
				$batch    = array();
			}
		}
		$orphans += self::remove_orphans( $batch );

		return array_merge( self::status(), array(
			'expired' => $expired,
			'orphans' => $orphans,
		) );
	}

	/** Find live references by URL path, tolerating host/scheme changes. */
	private static function remove_orphans( array $files ): int {
		global $wpdb;

		if ( empty( $files ) ) {
			return 0;
		}

		$owners  = array();
		$blog_id = (int) get_current_blog_id();
		foreach ( $files as $name => $path ) {
			if ( preg_match( '/^b(\d+)-.+?-(\d+)(?:-(?:[a-f0-9]{8}|nosig000)(?:-\d+)?)?\.png$/', $name, $matches ) ) {
				if ( $blog_id !== (int) $matches[1] ) {
					// Protect other sites if they share an uploads directory.
					unset( $files[ $name ] );
					continue;
				}
				$owners[] = (int) $matches[2];
			}
		}

		// Check encoded owners first so normal live cards use the post_id index.
		$urls = array();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- Placeholder lists contain only fixed SQL fragments; values are prepared. Reads must reflect live references.
		if ( $owners ) {
			$placeholders = implode( ', ', array_fill( 0, count( $owners ), '%d' ) );
			$urls         = $wpdb->get_col( $wpdb->prepare(
				"SELECT m.meta_value FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = %s AND m.post_id IN ($placeholders)",
				array_merge( array( OgCardGenerationTask::META_URL ), $owners )
			) );
			self::check_query();
		}
		foreach ( $urls as $url ) {
			unset( $files[ OgCardGenerationTask::bucket_filename_for_url( $url ) ] );
		}

		// Before deleting, also check for legacy or unusual references on a
		// different post. Normal live cards avoid this more expensive lookup.
		if ( $files ) {
			// Patterns are open-ended because a stored URL may carry a query or
			// fragment; bucket_filename_for_url() below makes the exact match.
			$patterns = array();
			foreach ( $files as $name => $path ) {
				$patterns[] = '%' . $wpdb->esc_like( '/' . OgCardGenerationTask::CACHE_BUCKET . '/' . $name ) . '%';
			}
			$conditions = implode( ' OR ', array_fill( 0, count( $patterns ), 'm.meta_value LIKE %s' ) );
			$urls       = $wpdb->get_col( $wpdb->prepare(
				"SELECT m.meta_value FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = %s AND ($conditions)",
				array_merge( array( OgCardGenerationTask::META_URL ), $patterns )
			) );
			self::check_query();
			foreach ( $urls as $url ) {
				unset( $files[ OgCardGenerationTask::bucket_filename_for_url( $url ) ] );
			}
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL

		$removed = 0;
		foreach ( $files as $path ) {
			// Recheck after the DB lookup in case a renderer refreshed the file.
			clearstatcache( true, $path );
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A concurrent post change may already have removed the file.
			$mtime = ! is_link( $path ) ? @filemtime( $path ) : false;
			if ( false !== $mtime && $mtime <= time() - self::ORPHAN_MIN_AGE && wp_delete_file( $path ) ) {
				++$removed;
			}
		}
		return $removed;
	}

	private static function check_query(): void {
		global $wpdb;
		if ( $wpdb->last_error ) {
			throw new \RuntimeException( 'Could not read OG card references.' );
		}
	}

	/** Report actual disk usage, including any files awaiting cleanup. */
	public static function status(): array {
		$count = 0;
		$bytes = 0;
		foreach ( self::bucket_files() as $path ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Skip files concurrently removed during the scan.
			$size = @filesize( $path );
			if ( false !== $size ) {
				++$count;
				$bytes += $size;
			}
		}
		return array(
			'card_count' => $count,
			'bytes'      => $bytes,
		);
	}

	/** Stream regular PNGs without materializing the directory or following links. */
	private static function bucket_files(): \Generator {
		$upload = wp_upload_dir( null, false );
		$bucket = trailingslashit( $upload['basedir'] ) . OgCardGenerationTask::CACHE_BUCKET;
		if ( ! is_dir( $bucket ) || is_link( $bucket ) ) {
			return;
		}
		foreach ( new \FilesystemIterator( $bucket ) as $entry ) {
			if ( ! $entry instanceof \SplFileInfo ) {
				continue;
			}
			if ( 'png' === $entry->getExtension() && ! $entry->isLink() && $entry->isFile() ) {
				yield $entry->getFilename() => $entry->getPathname();
			}
		}
	}
}
