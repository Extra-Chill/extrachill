<?php
/**
 * Events artist mapping advisory lock.
 *
 * @package ExtraChillEvents\Core
 */

namespace ExtraChillEvents\Core;

defined( 'ABSPATH' ) || exit;

/** Serializes claims for one exact Events artist term. */
final class ArtistMappingLock {
	/**
	 * Locks held by this request.
	 *
	 * @var array<string,bool>
	 */
	private static $held = array();

	/**
	 * Option-row leases held by this request, keyed by lock name.
	 *
	 * @var array<string,array{table:string,option:string,value:string}>
	 */
	private static $leases = array();

	/** Seconds before an abandoned lease may be taken over. */
	private const LEASE_TTL = 30;

	/** Seconds to wait for a held lock, matching the advisory lock timeout. */
	private const WAIT_SECONDS = 5;

	/**
	 * Acquire one Events artist mapping lock.
	 *
	 * MySQL uses an advisory lock. SQLite has no advisory locks (its driver
	 * accepts GET_LOCK() but does not lock), so it uses an expiring option-row
	 * lease fenced by the options table's unique key.
	 *
	 * @param int $events_term_id Events artist term ID.
	 * @return string|\WP_Error Lock name or a stable failure.
	 */
	public static function acquire( int $events_term_id ) {
		global $wpdb;
		$backend = strtolower( (string) get_class( $wpdb ) );
		if ( $events_term_id < 1 || preg_match( '/pgsql|postgres/', $backend ) ) {
			return new \WP_Error( 'events_artist_mapping_lock_unsupported', __( 'Artist mapping serialization requires MySQL advisory locks or SQLite.', 'extrachill-events' ), array( 'status' => 503 ) );
		}
		$lock_name = 'ec_events_artist_mapping_' . $events_term_id;
		if ( ! empty( self::$held[ $lock_name ] ) ) {
			return new \WP_Error( 'events_artist_mapping_lock_busy', __( 'This artist mapping is already being changed.', 'extrachill-events' ), array( 'status' => 409 ) );
		}
		if ( str_contains( $backend, 'sqlite' ) ) {
			$acquired = self::acquire_lease( $lock_name ) ? '1' : '0';
		} else {
			$acquired = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock_name, self::WAIT_SECONDS ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Exact mapping advisory lock.
		}
		if ( '1' !== (string) $acquired ) {
			return new \WP_Error( 'events_artist_mapping_lock_failed', __( 'Artist mapping serialization is temporarily unavailable.', 'extrachill-events' ), array( 'status' => 503 ) );
		}
		self::$held[ $lock_name ] = true;
		return $lock_name;
	}

	/**
	 * Release a previously acquired mapping lock without dropping failed tracking.
	 *
	 * @param string $lock_name Lock name returned by acquire().
	 * @return true|\WP_Error True on release or a stable failure.
	 */
	public static function release( string $lock_name ) {
		global $wpdb;
		if ( empty( self::$held[ $lock_name ] ) ) {
			return true;
		}
		if ( isset( self::$leases[ $lock_name ] ) ) {
			$released = self::release_lease( $lock_name ) ? '1' : '0';
		} else {
			$released = $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Exact mapping advisory unlock.
		}
		if ( '1' !== (string) $released ) {
			return new \WP_Error( 'events_artist_mapping_release_failed', __( 'Artist mapping lock cleanup failed.', 'extrachill-events' ), array( 'status' => 503 ) );
		}
		unset( self::$held[ $lock_name ] );
		return true;
	}

	/**
	 * Take the network-wide option-row lease for one lock, waiting while it is held.
	 *
	 * A plain INSERT fails on the option_name unique key while another request
	 * holds the row; an expired row is replaced only if it is unchanged.
	 *
	 * @param string $lock_name Lock name.
	 * @return bool Whether this request now holds the lease.
	 */
	private static function acquire_lease( string $lock_name ): bool {
		global $wpdb;
		$table    = $wpdb->get_blog_prefix( get_main_site_id() ) . 'options';
		$option   = 'ec_events_lock_' . md5( $lock_name );
		$value    = maybe_serialize(
			array(
				'owner'   => wp_generate_uuid4(),
				'expires' => time() + self::LEASE_TTL,
			)
		);
		$deadline = microtime( true ) + self::WAIT_SECONDS;
		$won      = false;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The option row is the lock; the object cache must not answer for it.
		while ( ! $won ) {
			$suppressed = $wpdb->suppress_errors( true );
			$won        = 1 === $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', $table, $option, $value, 'off' ) );
			$wpdb->suppress_errors( $suppressed );
			if ( $won ) {
				break;
			}
			$current = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $table, $option ) );
			$lease   = is_string( $current ) ? maybe_unserialize( $current ) : null;
			$expires = is_array( $lease ) ? (int) ( $lease['expires'] ?? 0 ) : 0;
			if ( is_string( $current ) && $expires <= time() ) {
				// Take over an abandoned lease only if nobody changed it since it was read.
				$won = 1 === $wpdb->query( $wpdb->prepare( 'UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s', $table, $value, $option, $current ) );
			}
			if ( ! $won && microtime( true ) >= $deadline ) {
				return false;
			}
			if ( ! $won ) {
				usleep( 100000 );
			}
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		self::$leases[ $lock_name ] = array(
			'table'  => $table,
			'option' => $option,
			'value'  => $value,
		);
		return true;
	}

	/**
	 * Delete this request's lease only if it still owns the row.
	 *
	 * @param string $lock_name Lock name.
	 * @return bool Whether this request's lease was deleted.
	 */
	private static function release_lease( string $lock_name ): bool {
		global $wpdb;
		$lease   = self::$leases[ $lock_name ];
		$deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND option_value = %s', $lease['table'], $lease['option'], $lease['value'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Compare-and-delete fences a taken-over lease.
		if ( 1 !== $deleted ) {
			return false;
		}
		unset( self::$leases[ $lock_name ] );
		return true;
	}
}
