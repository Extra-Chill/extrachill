<?php
/**
 * Real database errors on the replay-marker queries of cross-site assertions.
 *
 * A broken query is redirected to a table that does not exist, so $wpdb itself
 * reports the failure. SQLite answers an error by rolling back the open
 * transaction, so these tests commit first and delete their markers afterwards.
 *
 * @package ExtraChillNetwork
 */

trait ReplayStoreFaults {

	/** Marker writes attempted by the code under test. */
	private int $marker_writes = 0;

	/** Queries still to break. */
	private int $broken_queries = 0;

	/** Whether a broken write reaches storage before it reports its error. */
	private bool $broken_writes_land = false;

	private bool $landing = false;

	/** Watch every query that names a replay marker. */
	private function watch_replay_store(): void {
		$this->marker_writes      = 0;
		$this->broken_queries     = 0;
		$this->broken_writes_land = false;
		$this->landing            = false;
		add_filter(
			'query',
			function ( $sql ) {
				if ( $this->landing || ! preg_match( '/^\s*(INSERT|SELECT)\b.*\b_ec_(internal|service)_replay_/is', (string) $sql, $matches ) ) {
					return $sql;
				}
				$is_write             = 'INSERT' === strtoupper( $matches[1] );
				$this->marker_writes += $is_write ? 1 : 0;
				if ( $this->broken_queries < 1 ) {
					return $sql;
				}
				--$this->broken_queries;
				if ( $is_write && $this->broken_writes_land ) {
					$this->landing = true;
					$GLOBALS['wpdb']->query( $sql ); // phpcs:ignore WordPress.DB -- Runs the production statement unchanged.
					$this->landing = false;
				}
				return 'SELECT 1 FROM ec_missing_replay_store';
			}
		);
	}

	/** Make the next marker queries fail. */
	private function break_replay_store( int $queries, bool $writes_land = false ): void {
		$GLOBALS['wpdb']->suppress_errors( true );
		self::commit_transaction();
		$this->broken_queries     = $queries;
		$this->broken_writes_land = $writes_land;
	}

	/** Remove committed markers from the current site. Call before the parent's tear_down(). */
	private function forget_replay_markers(): void {
		global $wpdb;

		$this->broken_queries = 0;
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%_replay_%'" ); // phpcs:ignore WordPress.DB
		self::commit_transaction();
		$wpdb->suppress_errors( false );
	}
}
