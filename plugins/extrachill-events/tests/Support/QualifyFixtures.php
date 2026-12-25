<?php
/**
 * Venue qualification fixtures for managed WordPress tests.
 *
 * @package ExtraChillEvents\Tests\Support
 */

namespace ExtraChillEvents\Tests\Support;

use DataMachine\Core\Database\Flows\Flows;
use ExtraChillEvents\Core\QualifyVerdictsTable;

/** Adds real verdict rows and Data Machine flows. Use with EventsSiteFixtures or DigestFixtures. */
trait QualifyFixtures {

	/** Create the verdicts table outside the per-test transaction, where it is not made temporary. */
	public static function wpSetUpBeforeClass(): void {
		switch_to_blog( (int) ec_get_blog_id( 'events' ) );
		QualifyVerdictsTable::create_table();
		restore_current_blog();
	}

	/** Drop the verdicts table so other tests keep the default schema. */
	public static function wpTearDownAfterClass(): void {
		global $wpdb;
		switch_to_blog( (int) ec_get_blog_id( 'events' ) );
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', QualifyVerdictsTable::table_name() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Disposable integration schema.
		delete_option( QualifyVerdictsTable::SCHEMA_VERSION_OPTION );
		restore_current_blog();
	}

	/**
	 * Store a verdict as qualification does, dated in the site's timezone.
	 *
	 * Rows get ascending IDs, so a row added later with an older date is a backfill.
	 */
	private function add_verdict( string $url, string $verdict, string $qualified_at, array $fingerprint = array() ): int {
		global $wpdb;
		$id = QualifyVerdictsTable::insert(
			array(
				'url'         => $url,
				'verdict'     => $verdict,
				'fingerprint' => $fingerprint,
			)
		);
		$this->assertGreaterThan( 0, $id, $wpdb->last_error );
		$wpdb->update( QualifyVerdictsTable::table_name(), array( 'qualified_at' => $qualified_at ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Dates a past verdict.
		return $id;
	}

	/** Store a flow, optionally with a scraper step reading a URL. */
	private function add_flow( string $name, array $scheduling, string $source_url = '' ): int {
		static $pipeline_id = 0;
		++$pipeline_id;
		$flows   = new Flows();
		$flow_id = (int) $flows->create_flow(
			array(
				'pipeline_id'       => $pipeline_id,
				'flow_name'         => $name,
				'flow_config'       => array(),
				'scheduling_config' => $scheduling,
			)
		);
		$this->assertGreaterThan( 0, $flow_id );
		if ( '' !== $source_url ) {
			$step_id = 'import_' . $flow_id;
			$this->assertTrue(
				$flows->update_flow(
					$flow_id,
					array(
						'flow_config' => array(
							$step_id => array(
								'flow_step_id'     => $step_id,
								'pipeline_step_id' => 'import',
								'pipeline_id'      => $pipeline_id,
								'flow_id'          => $flow_id,
								'execution_order'  => 0,
								'step_type'        => 'event_import',
								'handler_slugs'    => array( 'universal_web_scraper' ),
								'handler_configs'  => array( 'universal_web_scraper' => array( 'source_url' => $source_url ) ),
							),
						),
					)
				)
			);
		}
		return $flow_id;
	}

	/** Collect every query that contains a fragment, as WordPress sends it. */
	private function record_queries( string $fragment ): \ArrayObject {
		$queries = new \ArrayObject();
		add_filter(
			'query',
			static function ( $query ) use ( $queries, $fragment ) {
				if ( str_contains( $query, $fragment ) ) {
					$queries->append( $query );
				}
				return $query;
			}
		);
		return $queries;
	}
}
