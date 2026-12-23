<?php
/** Local Scene digest SystemTask contract tests. */

namespace ExtraChillEvents\Tests\Unit\Core;

use DateTimeImmutable;
use DateTimeZone;
use ExtraChillEvents\Providers\IngestionProvider;
use ExtraChillEvents\Steps\LocalSceneDigest\LocalSceneDigestSystemTask;
use ExtraChillEvents\Tests\Support\DigestFixtures;
use WP_UnitTestCase;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';
require_once dirname( __DIR__, 2 ) . '/Support/DigestFixtures.php';

/** Runs the weekly digest task against stored Data Machine jobs. */
class LocalSceneDigestSystemTaskTest extends WP_UnitTestCase {
	use DigestFixtures;

	public function test_task_is_feature_gated_and_manually_runnable(): void {
		$task = new LocalSceneDigestSystemTask();
		$meta = $task::getTaskMeta();
		$this->assertSame( 'extrachill_local_scene_digest', $task->getTaskType() );
		$this->assertSame( 'extrachill_local_scene_digest_enabled', $meta['setting_key'] );
		$this->assertFalse( $meta['default_enabled'] );
		$this->assertTrue( $meta['supports_run'] );
		$this->assertTrue( $meta['mutates'] );
		$this->assertTrue( $meta['supports_dry_run'] );
		$this->assertSame( array( 'days', 'limit', 'dry_run' ), $meta['params_schema']['accepted'] );
		$this->assertSame( 14, $meta['params_schema']['properties']['days']['maximum'] );
		$this->assertSame( 20, $meta['params_schema']['properties']['limit']['maximum'] );
		$this->assertFalse( $task->requiresAgentContext(), 'Recurring site-scoped execution must not require an agent envelope.' );
	}

	public function test_execute_fails_job_for_retryable_runner_evidence(): void {
		$this->publish_austin_show();
		remove_filter( 'extrachill_users_entity_subscription_producer_authorized', 'extrachill_events_authorize_local_scene_digest_producer' );

		$job = $this->run_task( new LocalSceneDigestSystemTask(), array( 'dry_run' => true ) );

		$this->assertStringStartsWith( 'failed', $job['status'] );
		$evidence = $job['status'] . ' ' . wp_json_encode( $job['engine_data'] );
		$this->assertStringContainsString( 'Local Scene digest encountered a retryable delivery failure.', $evidence );
		$this->assertStringNotContainsString( 'austin', strtolower( $evidence ) );
	}

	public function test_execute_completes_nonretryable_evidence(): void {
		$this->set_feature( 'extrachill_local_scene_digest_enabled', true );
		add_filter( 'extrachill_local_scene_digest_candidate_cap', static fn(): int => 20 );
		$this->publish_austin_show( 21 );

		$job = $this->run_task( new LocalSceneDigestSystemTask(), array() );

		$this->assertSame( 'completed', $job['status'] );
		$this->assertFalse( $job['engine_data']['retryable_failure'] );
		$this->assertSame( 1, $job['engine_data']['counts']['candidate_queries_truncated'] );
	}

	public function test_disabled_dry_run_executes_preview(): void {
		$this->set_feature( 'extrachill_local_scene_digest_enabled', false );
		$this->publish_austin_show( 3 );
		foreach ( range( 1, 2 ) as $unused ) {
			$this->subscribe( $this->create_user(), 'austin' );
		}

		$job = $this->run_task(
			new LocalSceneDigestSystemTask(),
			array(
				'days'    => 7,
				'limit'   => 8,
				'dry_run' => true,
			)
		);

		$this->assertSame( 'completed', $job['status'] );
		$this->assertTrue( $job['engine_data']['dry_run'], 'Dry runs must not depend on the live sender setting.' );
		$this->assertSame( 3, $job['engine_data']['counts']['qualified_events'] );
		$this->assertSame( 2, $job['engine_data']['counts']['recipients'] );
		$this->assertSame( array(), $this->deliver_queued_mail() );
	}

	public function test_disabled_live_run_remains_skipped(): void {
		$this->set_feature( 'extrachill_local_scene_digest_enabled', false );
		$this->publish_austin_show();
		$this->subscribe( $this->create_user(), 'austin' );

		$job = $this->run_task( new LocalSceneDigestSystemTask(), array( 'dry_run' => false ) );

		$this->assertSame( 'completed', $job['status'] );
		$this->assertTrue( $job['engine_data']['skipped'] );
		$this->assertSame( 'Weekly Local Scene digest disabled.', $job['engine_data']['reason'] );
		$this->assertArrayNotHasKey( 'counts', $job['engine_data'], 'The digest never runs.' );
		$this->assertSame( array(), $this->deliver_queued_mail() );
	}

	public function test_recurring_schedule_is_default_disabled_and_explicitly_delivers(): void {
		$schedule = IngestionProvider::register_recurring_schedules( array() )['extrachill_local_scene_digest'];
		$this->assertSame( 'extrachill_local_scene_digest_enabled', $schedule['enabled_setting'] );
		$this->assertFalse( $schedule['default_enabled'] );
		$this->assertFalse( $schedule['task_params']['dry_run'] );
	}

	/** Publish shows in Austin tomorrow night. */
	private function publish_austin_show( int $count = 1 ): void {
		$terms = array(
			'location' => $this->create_city( 'Austin', 'Texas' ),
			'venue'    => $this->create_venue( 'Club' ),
		);
		foreach ( range( 1, $count ) as $number ) {
			$this->create_show( 'Show ' . $number, $terms, new DateTimeImmutable( 'tomorrow 20:00', new DateTimeZone( 'America/Chicago' ) ) );
		}
	}
}
