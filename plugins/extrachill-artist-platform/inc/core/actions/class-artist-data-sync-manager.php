<?php
/**
 * Re-entrancy guard for artist identity pushes to the Link Page.
 *
 * @package ExtraChillArtistPlatform
 */

defined( 'ABSPATH' ) || exit;

/**
 * Re-entrancy guard for identity pushes.
 */
class ArtistDataSyncManager {
	/**
	 * Whether a push is in progress.
	 *
	 * @var bool
	 */
	private static $is_syncing = false;

	/** @var array<int, true> Artist saves that own their final identity push. */
	private static $managed_saves = array();

	/** @var array<int, true> Artists whose first bio was written in this request. */
	private static $first_bios = array();

	/** Remember that this artist's profile just got its first bio. */
	public static function record_first_bio( int $artist_id ): void {
		self::$first_bios[ $artist_id ] = true;
	}

	/** Whether the artist's first bio awaits its Link Page. */
	public static function has_first_bio( int $artist_id ): bool {
		return isset( self::$first_bios[ $artist_id ] );
	}

	/** Forget the first bio once its Link Page has been handled. */
	public static function forget_first_bio( int $artist_id ): void {
		unset( self::$first_bios[ $artist_id ] );
	}

	/**
	 * Suppress intermediate post and thumbnail pushes during a managed save.
	 *
	 * @template T
	 * @param int           $artist_id Artist profile ID.
	 * @param callable(): T $save      Mutation callback.
	 * @return T
	 */
	public static function during_managed_save( int $artist_id, callable $save ) {
		$already_managed = self::is_managing_save( $artist_id );
		if ( ! $already_managed ) {
			self::$managed_saves[ $artist_id ] = true;
		}
		try {
			return $save();
		} finally {
			if ( ! $already_managed ) {
				unset( self::$managed_saves[ $artist_id ] );
			}
		}
	}

	/** Whether the save handler owns the identity push for this artist. */
	public static function is_managing_save( int $artist_id ): bool {
		return isset( self::$managed_saves[ $artist_id ] );
	}

	public static function is_syncing() {
		return self::$is_syncing;
	}

	public static function start_sync() {
		self::$is_syncing = true;
	}

	public static function stop_sync() {
		self::$is_syncing = false;
	}
}
