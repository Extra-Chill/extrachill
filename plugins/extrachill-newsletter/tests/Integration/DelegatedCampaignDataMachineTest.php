<?php
/**
 * Real Data Machine delegated campaign contract coverage.
 *
 * @package ExtraChillNewsletter\Tests\Integration
 */

use DataMachine\Core\Database\Jobs\Jobs;
use DataMachine\Core\DelegatedOperations\DelegatedOperationService;
use DataMachine\Core\RunResultEnvelope;
use ExtraChillNewsletter\Tasks\DelegatedCampaignTask;

require_once dirname( __DIR__ ) . '/support/NewsletterSiteFixtures.php';

final class DelegatedCampaignDataMachineTest extends WP_UnitTestCase {
	use NewsletterSiteFixtures {
		set_up as private set_up_newsletter_sites;
		tear_down as private tear_down_newsletter_sites;
	}

	private int $first_actor;
	private int $second_actor;
	private int $owner_user;
	private int $events_blog;
	private int $source_post;
	private bool $authorized = true;

	public function set_up(): void {
		$this->set_up_newsletter_sites();
		$this->sendy_responses['/api/campaigns/create.php'] = '501';
		datamachine_activate_full_runtime( 'newsletter-integration-test' );
		extrachill_newsletter_register_delegated_campaign_task();
		$this->first_actor     = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->second_actor    = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->owner_user      = $this->registered_agent_owner() ?: self::factory()->user->create( array( 'role' => 'administrator' ) );
		grant_super_admin( $this->owner_user );
		$this->events_blog     = (int) ec_get_blog_id( 'events' );
		switch_to_blog( $this->events_blog );
		$this->source_post = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_title'   => 'Canonical event',
				'post_content' => '<p>Approved canonical details.</p>',
			)
		);
		restore_current_blog();
		add_filter( 'extrachill_newsletter_authorize_delegated_campaign', array( $this, 'authorize' ), 10, 3 );
		add_filter( 'extrachill_newsletter_delegated_campaign_owner_user_id', array( $this, 'owner_user_id' ) );
	}

	public function tear_down(): void {
		remove_filter( 'extrachill_newsletter_authorize_delegated_campaign', array( $this, 'authorize' ), 10 );
		remove_filter( 'extrachill_newsletter_delegated_campaign_owner_user_id', array( $this, 'owner_user_id' ) );
		$this->tear_down_newsletter_sites();
	}

	/**
	 * Data Machine records the agent owner when the agent is first registered,
	 * and later runs require the resolved owner to match it. Reuse that owner
	 * so the filtered owner below stays consistent with the registered agent.
	 */
	private function registered_agent_owner(): int {
		if ( ! class_exists( \DataMachine\Core\Agents\AgentIdentityResolver::class ) ) {
			return 0;
		}
		try {
			$identity = ( new \DataMachine\Core\Agents\AgentIdentityResolver() )->resolve_agent_identity( EXTRACHILL_NEWSLETTER_DELEGATED_CAMPAIGN_AGENT );
		} catch ( \Throwable $exception ) {
			unset( $exception );
			return 0;
		}
		$owner = (int) $identity->owner_id;
		return $owner > 0 && get_user_by( 'id', $owner ) ? $owner : 0;
	}

	public function owner_user_id(): int {
		return $this->owner_user;
	}

	public function authorize( $authorized, array $source, array $context ) {
		unset( $authorized );
		return $this->authorized
			&& $this->events_blog === $source['site_id']
			&& $this->source_post === $source['post_id']
			&& in_array( (int) ( $context['actor']['user_id'] ?? 0 ), array( $this->first_actor, $this->second_actor ), true );
	}

	public function test_real_submit_replay_drift_and_reconcile_contract(): void {
		$service   = new DelegatedOperationService();
		$timestamp = time() + HOUR_IN_SECONDS;
		wp_set_current_user( $this->first_actor );
		$first = $service->submit( $this->submission( 'campaign-replay', $timestamp ) );
		wp_set_current_user( $this->second_actor );
		$second = $service->submit( $this->submission( 'campaign-replay', $timestamp ) );

		$this->assertTrue( $first['success'], wp_json_encode( $first ) );
		$this->assertSame( $first['operation_ref'], $second['operation_ref'] );
		$this->assertTrue( $second['replayed'] );
		$this->assertSame( 'submitted', $second['status'] );
		$this->assertSame( 'submitted', $second['projection']['classification'] );

		$drift = $this->submission( 'campaign-replay', $timestamp + 1 );
		$conflict = $service->submit( $drift );
		$this->assertFalse( $conflict['success'] );
		$this->assertSame( 'delegated_operation_conflict', $conflict['error_code'] );

		$reconciled = $service->reconcile( array( 'action' => EXTRACHILL_NEWSLETTER_DELEGATED_CAMPAIGN_ACTION, 'operation_ref' => $first['operation_ref'] ) );
		$this->assertSame( 'submitted', $reconciled['status'] );
	}

	public function test_terminal_parent_and_child_envelopes_drive_exact_no_op_projection(): void {
		$service = new DelegatedOperationService();
		wp_set_current_user( $this->first_actor );
		$submitted = $service->submit( $this->submission( 'terminal-no-op', time() + HOUR_IN_SECONDS ) );
		$job       = $this->job( 'terminal-no-op' );
		$jobs      = new Jobs();
		$child_id  = $jobs->create_job(
			array(
				'pipeline_id'  => 'direct',
				'flow_id'      => 'direct',
				'source'       => 'pipeline_system_task',
				'label'        => 'Newsletter delegated campaign child',
				'parent_job_id' => (int) $job['job_id'],
			)
		);
		$child_result = RunResultEnvelope::fromSteps( array(), array( 'status' => 'completed_no_items', 'outputs' => array( 'effect_count' => 0 ) ) );
		$this->assertTrue( $jobs->store_engine_data( $child_id, array( 'run_result' => $child_result ) ) );
		$this->assertTrue( $jobs->complete_job( $child_id, 'completed_no_items' ) );
		$this->assertTrue( extrachill_newsletter_record_delegated_campaign_outcome( $submitted['operation_ref'], extrachill_newsletter_delegated_campaign_result( 'no-op', null, null, 'newsletter_campaign_empty_source' ) ) );
		$this->assertTrue( $jobs->complete_job( (int) $job['job_id'], 'completed_no_items' ) );

		$result = $service->reconcile( array( 'action' => EXTRACHILL_NEWSLETTER_DELEGATED_CAMPAIGN_ACTION, 'operation_ref' => $submitted['operation_ref'] ) );
		$this->assertSame( 'no-op', $result['status'] );
		$this->assertSame( 'no-op', $result['projection']['classification'] );
		$terminal = $this->job( 'terminal-no-op' )['operation_envelope']['run_result'];
		// The run envelope normalizes `status` to the canonical vocabulary and
		// preserves the raw job status verbatim in `status_detail`.
		$this->assertSame( 'completed', $terminal['status'] );
		$this->assertSame( 'completed_no_items', $terminal['status_detail'] );
		// Parents carry bounded child summaries, not inlined child envelopes.
		$child_summary = $terminal['metadata']['datamachine']['child_job_summaries'][0];
		$this->assertSame( $child_id, $child_summary['job_id'] );
		$this->assertSame( 'completed_no_items', $child_summary['status'] );
		$this->assertSame( 'completed_no_items', $terminal['child_run_refs'][0]['status'] );
	}

	public function test_real_task_executes_frozen_owner_workflow_and_reconciles(): void {
		$tasks = apply_filters( 'datamachine_tasks', array() );
		$this->assertSame( DelegatedCampaignTask::class, $tasks[ EXTRACHILL_NEWSLETTER_DELEGATED_CAMPAIGN_TASK ] ?? null );
		wp_set_current_user( $this->first_actor );
		$service   = new DelegatedOperationService();
		$submitted = $service->submit( $this->submission( 'real-owner-task', time() + HOUR_IN_SECONDS ) );
		$this->assertTrue( $submitted['success'] );

		$context = array(
			'phase'         => 'submit',
			'action'        => EXTRACHILL_NEWSLETTER_DELEGATED_CAMPAIGN_ACTION,
			'operation_id'  => 'real-owner-task',
			'operation_ref' => $submitted['operation_ref'],
			'actor'         => array( 'user_id' => $this->first_actor, 'agent_id' => 0, 'token_id' => 0 ),
			'input'         => $this->submission( 'real-owner-task', 0 )['input'],
		);
		$prepared = extrachill_newsletter_prepare_delegated_campaign( $context['input'], $context );
		$this->assertIsArray( $prepared );
		$this->assertSame( $this->owner_user, $prepared['owner_user_id'] );
		$params = $prepared['workflow']['steps'][0]['flow_step_settings']['params'];
		// Data Machine runs system tasks as the workflow owner.
		wp_set_current_user( $this->owner_user );
		( new DelegatedCampaignTask() )->executeTask( (int) $this->job( 'real-owner-task' )['job_id'], $params );
		wp_set_current_user( $this->first_actor );

		$reconciled = $service->reconcile( array( 'action' => EXTRACHILL_NEWSLETTER_DELEGATED_CAMPAIGN_ACTION, 'operation_ref' => $submitted['operation_ref'] ) );
		$this->assertSame( 'executed', $reconciled['status'] );
		$this->assertSame( 1, $reconciled['projection']['effect_count'] );
		$this->assertCount( 1, $this->sendy_requests );
		$this->assertArrayNotHasKey( 'newsletter_campaign', $reconciled );
	}

	public function test_provider_success_without_persisted_reference_fails_closed(): void {
		wp_set_current_user( $this->owner_user );
		$this->enter_newsletter_site();
		$block_receipt = static function ( $check, $object_id, $meta_key ) {
			unset( $object_id );
			return '_sendy_campaign_id' === $meta_key ? false : $check;
		};
		add_filter( 'update_post_metadata', $block_receipt, 10, 3 );
		$result = extrachill_newsletter_execute_delegated_campaign( $this->submission( 'provider-receipt', 0 )['input'] );
		remove_filter( 'update_post_metadata', $block_receipt, 10 );

		$this->assertSame( 'newsletter_campaign_reference_missing', $result['error_code'] );
		$this->assertCount( 1, $this->sendy_requests );
		$replayed = extrachill_newsletter_execute_delegated_campaign( $this->submission( 'provider-receipt', 0 )['input'] );
		$this->assertSame( 'newsletter_campaign_reconciliation_required', $replayed['error_code'] );
		$this->assertCount( 1, $this->sendy_requests );
	}

	private function submission( string $operation_id, int $timestamp ): array {
		return array(
			'action'       => EXTRACHILL_NEWSLETTER_DELEGATED_CAMPAIGN_ACTION,
			'operation_id' => $operation_id,
			'input'        => array(
				'source' => array( 'site_id' => $this->events_blog, 'post_id' => $this->source_post ),
				'policy' => EXTRACHILL_NEWSLETTER_DELEGATED_CAMPAIGN_POLICY,
			),
			'timestamp'    => $timestamp,
		);
	}

	private function job( string $operation_id ): array {
		$key = 'delegated:' . hash( 'sha256', "delegated-idempotency\0" . EXTRACHILL_NEWSLETTER_DELEGATED_CAMPAIGN_ACTION . "\0" . $operation_id );
		$job = ( new Jobs() )->get_job_by_idempotency_key( $key );
		$this->assertIsArray( $job );
		return $job;
	}
}
