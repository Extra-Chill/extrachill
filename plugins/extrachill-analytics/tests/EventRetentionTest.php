<?php
/**
 * Per-type retention for diagnostic analytics events (Extra-Chill/extrachill#2271).
 *
 * @package ExtraChill\Analytics
 */

require_once __DIR__ . '/class-extrachill-analytics-test-case.php';

/**
 * The retention pass deletes only old rows of diagnostic types.
 */
final class EventRetentionTest extends Extrachill_Analytics_TestCase {

	/**
	 * Insert one event row into the real events table.
	 *
	 * @param string $event_type Event type.
	 * @param int    $age_days   Row age in days.
	 * @return int Row ID.
	 */
	private function event( string $event_type, int $age_days ): int {
		global $wpdb;
		$wpdb->insert(
			extrachill_analytics_events_table(),
			array(
				'event_type' => $event_type,
				'event_data' => '{}',
				'source_url' => 'https://extrachill.com/',
				'blog_id'    => 1,
				'created_at' => gmdate( 'Y-m-d H:i:s', time() - ( $age_days * DAY_IN_SECONDS ) ),
			),
			array( '%s', '%s', '%s', '%d', '%s' )
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Whether a row still exists.
	 *
	 * @param int $id Row ID.
	 * @return bool
	 */
	private function exists( int $id ): bool {
		global $wpdb;
		$table = extrachill_analytics_events_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Code-defined table name.
		return 1 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE id = %d", $id ) );
	}

	/**
	 * An old diagnostic row is removed; an old pageview and a recent diagnostic row are kept.
	 */
	public function test_per_type_cutoff_removes_old_diagnostic_rows_only(): void {
		$old_404      = $this->event( EC_ANALYTICS_EVENT_404_ERROR, 120 );
		$old_search   = $this->event( EC_ANALYTICS_EVENT_SEARCH, 91 );
		$recent_404   = $this->event( EC_ANALYTICS_EVENT_404_ERROR, 10 );
		$old_pageview = $this->event( EC_ANALYTICS_EVENT_PAGEVIEW, 120 );
		$old_outbound = $this->event( EC_ANALYTICS_EVENT_OUTBOUND_CLICK, 120 );

		$dry_run = extrachill_analytics_run_event_retention( array( 'dry_run' => true ) );

		$this->assertSame( 1, $dry_run['types'][ EC_ANALYTICS_EVENT_404_ERROR ]['eligible'] );
		$this->assertSame( 1, $dry_run['types'][ EC_ANALYTICS_EVENT_SEARCH ]['eligible'] );
		$this->assertSame( 0, $dry_run['deleted_total'] );
		$this->assertTrue( $this->exists( $old_404 ) );

		$result = extrachill_analytics_run_event_retention( array( 'batch_size' => 1 ) );

		$this->assertSame( 2, $result['deleted_total'] );
		$this->assertFalse( $result['capped'] );
		$this->assertFalse( $this->exists( $old_404 ) );
		$this->assertFalse( $this->exists( $old_search ) );
		$this->assertTrue( $this->exists( $recent_404 ) );
		$this->assertTrue( $this->exists( $old_pageview ) );
		$this->assertTrue( $this->exists( $old_outbound ) );
		$this->assertArrayNotHasKey( EC_ANALYTICS_EVENT_PAGEVIEW, $result['types'] );
		$this->assertArrayNotHasKey( EC_ANALYTICS_EVENT_OUTBOUND_CLICK, $result['types'] );
	}
}
