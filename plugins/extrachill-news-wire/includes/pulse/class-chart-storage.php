<?php
/**
 * Wire-site storage for normalized chart entries.
 *
 * @package ExtraChillNewsWire
 */

namespace ExtraChill\NewsWire\Pulse;

use RuntimeException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ChartStorage {
	private const SCHEMA_OPTION  = 'ec_pulse_chart_schema_version';
	private const SCHEMA_VERSION = '1';

	public function ensure_schema(): void {
		global $wpdb;

		$table = $this->table();
		if ( self::SCHEMA_VERSION === get_option( self::SCHEMA_OPTION ) ) {
			return;
		}

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE $table (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				source varchar(32) NOT NULL,
				chart varchar(96) NOT NULL,
				snapshot_date date NOT NULL,
				position smallint unsigned NOT NULL,
				artist_name varchar(255) NOT NULL,
				track_name varchar(255) DEFAULT NULL,
				external_id varchar(128) DEFAULT NULL,
				mbid char(36) DEFAULT NULL,
				artist_term_id bigint unsigned DEFAULT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY chart_day_position (source,chart,snapshot_date,position),
				KEY artist_name (artist_name),
				KEY artist_term_date (artist_term_id,snapshot_date),
				KEY snapshot_date (snapshot_date)
			) $charset;"
		);

		if ( $wpdb->last_error || $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
			throw new RuntimeException( 'Could not install the Pulse chart table.' );
		}
		update_option( self::SCHEMA_OPTION, self::SCHEMA_VERSION, true );
	}

	/** Upsert one feed in a single statement; report rows processed, not SQL rows affected. */
	public function upsert( string $source, string $chart, string $date, array $rows ): int {
		global $wpdb;

		if ( ! $rows ) {
			return 0;
		}

		$values = array( $this->table() );
		foreach ( $rows as $row ) {
			array_push( $values, $source, $chart, $date, $row['position'], $row['artist_name'], $row['track_name'] ?? '', $row['external_id'] ?? '' );
		}
		$tuples = implode( ', ', array_fill( 0, count( $rows ), "(%s, %s, %s, %d, %s, NULLIF(%s, ''), NULLIF(%s, ''))" ) );

		// phpcs:disable WordPress.DB -- Chart rows live in a custom table; all values and the table identifier are prepared. The tuples contain only placeholders.
		$result = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO %i (source, chart, snapshot_date, position, artist_name, track_name, external_id)
				VALUES $tuples
				ON DUPLICATE KEY UPDATE artist_name = VALUES(artist_name), track_name = VALUES(track_name), external_id = VALUES(external_id)",
				$values
			)
		);
		// phpcs:enable WordPress.DB
		if ( false === $result ) {
			throw new RuntimeException( 'Could not store the chart rows.' );
		}

		return count( $rows );
	}

	/** Delete rows strictly before the cutoff day. */
	public function prune( string $cutoff ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Retention for the custom Pulse table.
		$result = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE snapshot_date < %s', $this->table(), $cutoff ) );
		if ( false === $result ) {
			throw new RuntimeException( 'Could not prune expired Pulse entries.' );
		}

		return $result;
	}

	private function table(): string {
		global $wpdb;

		if ( ! is_wire_site() ) {
			throw new RuntimeException( 'Pulse storage is only available on the Wire site.' );
		}

		return $wpdb->prefix . 'ec_pulse_chart_entries';
	}
}
