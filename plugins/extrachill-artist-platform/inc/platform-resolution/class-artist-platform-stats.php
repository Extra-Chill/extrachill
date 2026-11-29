<?php
/**
 * Local persistence and scheduled refresh for public external stats.
 *
 * @package ExtraChillArtistPlatform
 */

namespace ExtraChillArtistPlatform\Platform_Resolution;

/** Manage snapshots on the Artist Platform site; never used by ranking. */
final class Artist_Platform_Stats {
	const REFRESH_HOOK = 'extrachill_artist_platform_refresh_external_stats';
	const DEEZER_LINK  = '_deezer_url';
	const DEEZER_STATS = '_ec_external_platform_stats_deezer';
	const CURSOR       = 'ec_external_platform_stats_cursor';
	const BATCH_SIZE   = 20;

	/** Schedule on the native artist site, including existing installs. */
	public static function schedule(): void {
		if ( self::is_artist_site() && ! wp_next_scheduled( self::REFRESH_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::REFRESH_HOOK );
		}
	}

	/** Refresh a bounded batch of published profiles, resuming after the last ID. */
	public static function refresh(): void {
		if ( ! self::is_artist_site() ) {
			return;
		}
		global $wpdb;
		$after = (int) get_option( self::CURSOR, 0 );
		// Keyset pagination avoids skipping rows when artists are deleted mid-sweep.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT ID FROM %i WHERE ID > %d AND post_type = %s AND post_status = %s AND EXISTS (SELECT 1 FROM %i WHERE post_id = ID AND meta_key = %s) ORDER BY ID LIMIT %d',
				$wpdb->posts,
				$after,
				'artist_profile',
				'publish',
				$wpdb->postmeta,
				self::DEEZER_LINK,
				self::BATCH_SIZE
			)
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Bounded scheduled query; fresh artist/link state is required.
		if ( $wpdb->last_error ) {
			return;
		}
		foreach ( $ids as $id ) {
			$id   = (int) $id;
			$link = Platform_URL::identify( get_post_meta( $id, self::DEEZER_LINK, true ) );
			if ( ! $link || 'deezer' !== $link['platform'] ) {
				continue;
			}
			$snapshot = get_post_meta( $id, self::DEEZER_STATS, true );
			if ( ( $snapshot['source_url'] ?? null ) === $link['url'] && strtotime( $snapshot['stats'][0]['fetched_at'] ?? '' ) > time() - DAY_IN_SECONDS ) {
				continue;
			}
			$record = ( new Deezer() )->enrich(
				array(
					'links'  => array( 'deezer' => $link['url'] ),
					'images' => array(),
					'stats'  => array(),
				)
			);
			self::store( $id, $record );
		}
		update_option( self::CURSOR, self::BATCH_SIZE === count( $ids ) ? (int) end( $ids ) : 0, false );
	}

	/** Store a Deezer snapshot only when it matches the artist's saved link. */
	public static function store( int $artist_id, array $record ): void {
		if ( empty( $record['stats'] ) || 'artist_profile' !== get_post_type( $artist_id ) ) {
			return;
		}
		$saved = Platform_URL::identify( get_post_meta( $artist_id, self::DEEZER_LINK, true ) );
		if ( ! $saved || ( $record['links']['deezer'] ?? null ) !== $saved['url'] ) {
			return;
		}
		update_post_meta(
			$artist_id,
			self::DEEZER_STATS,
			array(
				'source_url' => $saved['url'],
				'stats'      => $record['stats'],
			)
		);
	}

	/** Cron is owned by the Artist Platform site, not by other network sites. */
	private static function is_artist_site(): bool {
		return function_exists( 'ec_get_blog_id' ) && get_current_blog_id() === (int) ec_get_blog_id( 'artist' );
	}
}
