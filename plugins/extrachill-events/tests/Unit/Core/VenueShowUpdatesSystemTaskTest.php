<?php
/** Venue show-updates SystemTask contract tests (extrachill#1724). */

namespace ExtraChillEvents\Tests\Unit\Core;

use DateTimeImmutable;
use DateTimeZone;
use ExtraChillEvents\Steps\VenueShowUpdates\VenueShowUpdatesSystemTask;
use ExtraChillEvents\Tests\Support\DigestFixtures;
use WP_UnitTestCase;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';
require_once dirname( __DIR__, 2 ) . '/Support/DigestFixtures.php';

/** Runs the venue updates task against stored Data Machine jobs. */
class VenueShowUpdatesSystemTaskTest extends WP_UnitTestCase {
	use DigestFixtures;

	public function test_task_is_feature_gated_and_manually_runnable(): void {
		$task = new VenueShowUpdatesSystemTask();
		$meta = $task::getTaskMeta();
		$this->assertSame( 'extrachill_venue_show_updates', $task->getTaskType() );
		$this->assertSame( 'extrachill_venue_show_updates_enabled', $meta['setting_key'] );
		$this->assertFalse( $meta['default_enabled'] );
		$this->assertTrue( $meta['supports_run'] );
		$this->assertTrue( $meta['supports_dry_run'] );
		$this->assertSame( array( 'days', 'limit', 'dry_run' ), $meta['params_schema']['accepted'] );
		$this->assertFalse( $task->requiresAgentContext() );
	}

	public function test_disabled_live_run_is_skipped_but_dry_run_previews(): void {
		$this->set_feature( 'extrachill_venue_show_updates_enabled', false );
		$terms = array( 'venue' => $this->create_venue( 'Lofi Brewing' ) );
		$this->create_show( 'Lofi Night', $terms, new DateTimeImmutable( 'tomorrow 20:00', new DateTimeZone( 'America/Chicago' ) ) );
		$this->subscribe( $this->create_user(), 'lofi-brewing', 'venue' );

		$live = $this->run_task( new VenueShowUpdatesSystemTask(), array( 'dry_run' => false ) );
		$this->assertSame( 'completed', $live['status'] );
		$this->assertTrue( $live['engine_data']['skipped'] );
		$this->assertSame( 'Weekly venue show updates disabled.', $live['engine_data']['reason'] );
		$this->assertArrayNotHasKey( 'counts', $live['engine_data'], 'The digest never runs.' );

		$preview = $this->run_task( new VenueShowUpdatesSystemTask(), array( 'dry_run' => true ) );
		$this->assertSame( 'completed', $preview['status'] );
		$this->assertSame( 1, $preview['engine_data']['counts']['venues_scanned'] );
		$this->assertSame( array(), $this->deliver_queued_mail() );
	}

	public function test_retryable_evidence_fails_the_job(): void {
		$this->set_feature( 'extrachill_venue_show_updates_enabled', true );
		remove_filter( 'extrachill_users_entity_subscription_producer_authorized', 'extrachill_events_authorize_local_scene_digest_producer' );

		$job = $this->run_task( new VenueShowUpdatesSystemTask(), array() );

		$this->assertStringStartsWith( 'failed', $job['status'] );
	}
}
