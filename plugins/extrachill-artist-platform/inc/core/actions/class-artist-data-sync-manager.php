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
