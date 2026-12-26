<?php
/**
 * Data Machine Events configuration tests.
 *
 * @package ExtraChillEvents\Tests
 */

/** Reads the settings Data Machine and Data Machine Events ask the running plugin for. */
final class DataMachineEventsConfigurationTest extends WP_UnitTestCase {
	public function test_configures_canonical_events_site(): void {
		$events_blog_id = (int) ec_get_blog_id( 'events' );
		$this->assertGreaterThan( 1, $events_blog_id );
		$this->assertSame( $events_blog_id, apply_filters( 'data_machine_events_events_blog_id', 1 ) );
	}

	public function test_configures_network_bot_for_automated_imports(): void {
		$bot_id = self::factory()->user->create();
		add_filter( 'extrachill_network_bot_user_id', static fn(): int => $bot_id );

		$this->assertSame( $bot_id, ec_get_network_bot_user_id() );
		$this->assertSame( $bot_id, apply_filters( 'data_machine_events_fallback_author_id', 0, array(), null ) );
	}

	public function test_configures_events_retention_policy(): void {
		$this->assertSame( 2, apply_filters( 'datamachine_as_actions_max_age_days', 7 ) );
		$this->assertSame( 2, apply_filters( 'datamachine_log_max_age_days', 7 ) );
		$this->assertSame( 14, apply_filters( 'datamachine_completed_jobs_max_age_days', 30 ) );
		$this->assertSame( 14, apply_filters( 'datamachine_failed_jobs_max_age_days', 30 ) );
		$this->assertSame( 14, apply_filters( 'datamachine_processed_items_max_age_days', 30 ) );
	}
}
