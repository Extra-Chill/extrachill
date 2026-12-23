<?php
/**
 * The delegated campaign task against real Data Machine jobs.
 *
 * @package ExtraChillNewsletter\Tests\Integration
 */

use DataMachine\Core\Database\Jobs\Jobs;
use ExtraChillNewsletter\Tasks\DelegatedCampaignTask;

require_once dirname( __DIR__ ) . '/support/NewsletterSiteFixtures.php';

final class DelegatedCampaignTaskTest extends WP_UnitTestCase {
	use NewsletterSiteFixtures {
		set_up as private set_up_newsletter_sites;
	}

	private const CREATE_PATH = '/api/campaigns/create.php';

	private int $actor;
	private bool $domain_authorized = true;
	private array $input;

	public function set_up(): void {
		$this->set_up_newsletter_sites();
		$this->domain_authorized = true;
		datamachine_activate_full_runtime( 'newsletter-integration-test' );
		extrachill_newsletter_register_delegated_campaign_task();

		$this->actor = self::factory()->user->create();
		// Data Machine runs system tasks as the workflow owner.
		$owner = $this->sign_in_admin();
		add_filter( 'extrachill_newsletter_delegated_campaign_owner_user_id', static fn (): int => $owner );
		add_filter( 'extrachill_newsletter_authorize_delegated_campaign', fn () => $this->domain_authorized ? true : new WP_Error( 'provider_secret_diagnostic' ) );
		$this->sendy_responses[ self::CREATE_PATH ] = '501';

		$events      = (int) ec_get_blog_id( 'events' );
		$this->input = array(
			'source' => array(
				'site_id' => $events,
				'post_id' => $this->on_site( 'events', static fn (): int => self::factory()->post->create( array( 'post_content' => '<p>Event details.</p>' ) ) ),
			),
			'policy' => EXTRACHILL_NEWSLETTER_DELEGATED_CAMPAIGN_POLICY,
		);
	}

	private function ref( string $digit ): string {
		return 'dop_' . str_repeat( $digit, 64 );
	}

	/** The attested parameters Data Machine stores with an accepted operation. */
	private function params( string $ref ): array {
		$prepared = extrachill_newsletter_prepare_delegated_campaign(
			$this->input,
			array(
				'action'        => EXTRACHILL_NEWSLETTER_DELEGATED_CAMPAIGN_ACTION,
				'operation_ref' => $ref,
				'input'         => $this->input,
				'actor'         => array( 'user_id' => $this->actor ),
			)
		);
		$this->assertIsArray( $prepared );
		return $prepared['workflow']['steps'][0]['flow_step_settings']['params'];
	}

	/** Run the task on a new job and return the stored job. */
	private function run_task( array $params ): array {
		$jobs   = new Jobs();
		$job_id = $jobs->create_job(
			array(
				'pipeline_id' => 'direct',
				'flow_id'     => 'direct',
				'source'      => 'pipeline_system_task',
				'label'       => 'Newsletter delegated campaign',
			)
		);
		$this->assertIsInt( $job_id );
		( new DelegatedCampaignTask() )->executeTask( $job_id, $params );
		return array( 'engine_data' => datamachine_get_engine_data( $job_id ) ) + $jobs->get_job( $job_id );
	}

	private function assert_completed( int $effect_count, array $job ): void {
		$this->assertStringStartsWith( 'completed', $job['status'] );
		$this->assertSame( $effect_count, $job['engine_data']['effect_count'] );
	}

	/** The job failed with only the bounded owner code. */
	private function assert_failed( string $code, array $job ): void {
		$this->assertStringStartsWith( 'failed', $job['status'] );
		$this->assertSame( $code, $job['engine_data']['error_reason'] );
		$this->assertArrayNotHasKey( 'effect_count', $job['engine_data'] );
	}

	/** Leave the operation's external effect unresolved. */
	private function interrupt_effect( int $post_id ): void {
		$option          = 'extrachill_newsletter_delegated_effect_' . ec_get_blog_id( 'newsletter' ) . '_' . $post_id;
		$effect          = get_site_option( $option );
		$effect['state'] = 'indeterminate';
		update_site_option( $option, $effect );
	}

	private function pushes(): int {
		return count( $this->sendy_bodies( self::CREATE_PATH ) );
	}

	public function test_task_contract(): void {
		$task = new DelegatedCampaignTask();
		$this->assertSame( 'extrachill_newsletter_delegated_campaign', $task->getTaskType() );
		$this->assertFalse( $task->requiresAgentContext() );
	}

	public function test_executed_campaign_records_one_effect_and_is_not_sent_twice(): void {
		$ref = $this->ref( 'a' );
		$this->assert_completed( 1, $this->run_task( $this->params( $ref ) ) );
		$this->assertSame( 'executed', extrachill_newsletter_get_delegated_campaign_outcome( $ref )['status'] );

		$this->assert_completed( 1, $this->run_task( $this->params( $ref ) ) );
		$this->assertSame( 1, $this->pushes() );
	}

	public function test_no_op_completes_with_zero_effects_and_stays_terminal(): void {
		$ref     = $this->ref( 'c' );
		$post_id = $this->input['source']['post_id'];
		$this->on_site( 'events', static fn () => wp_update_post( array( 'ID' => $post_id, 'post_status' => 'draft' ) ) );
		$this->assert_completed( 0, $this->run_task( $this->params( $ref ) ) );

		// Duplicate delivery must not send, even once the source is readable.
		$this->on_site( 'events', static fn () => wp_publish_post( $post_id ) );
		$this->assert_completed( 0, $this->run_task( $this->params( $ref ) ) );
		$this->assertSame( 0, $this->pushes() );
	}

	public function test_provider_failure_exposes_only_the_owner_code(): void {
		$this->sendy_responses[ self::CREATE_PATH ] = 'secret provider diagnostic';
		$job  = $this->run_task( $this->params( $this->ref( 'f' ) ) );
		$code = extrachill_newsletter_get_delegated_campaign_outcome( $this->ref( 'f' ) )['error_code'];

		$this->assertStringStartsWith( 'newsletter_campaign_', $code );
		$this->assert_failed( $code, $job );
		$this->assertStringNotContainsString( 'secret provider diagnostic', (string) wp_json_encode( $job ) );
	}

	public function test_direct_invocation_without_attestation_never_executes(): void {
		$this->assert_failed( 'newsletter_campaign_task_forbidden', $this->run_task( $this->input ) );
		$this->assertSame( 0, $this->pushes() );
	}

	public function test_authorization_revoked_after_enqueue_applies_no_effect(): void {
		$ref    = $this->ref( 'b' );
		$params = $this->params( $ref );
		$this->domain_authorized = false;

		$this->assert_failed( 'newsletter_campaign_forbidden', $this->run_task( $params ) );
		$this->assertSame( 'failed', extrachill_newsletter_get_delegated_campaign_outcome( $ref )['status'] );
		$this->assertSame( 0, $this->pushes() );
	}

	/** @dataProvider terminal_statuses */
	public function test_recorded_outcome_cannot_bypass_an_indeterminate_effect( string $status ): void {
		$ref    = $this->ref( 'd' );
		$params = $this->params( $ref );
		$result = extrachill_newsletter_execute_delegated_campaign( $this->input, $ref );
		$this->assertSame( 'executed', $result['status'] );
		$recorded = 'executed' === $status ? $result : extrachill_newsletter_delegated_campaign_result( 'no-op', null, null, null );
		$this->assertTrue( extrachill_newsletter_record_delegated_campaign_outcome( $ref, $recorded ) );
		$this->interrupt_effect( $result['record']['newsletter_post_id'] );

		$this->assert_failed( 'newsletter_campaign_reconciliation_required', $this->run_task( $params ) );
		$this->assertSame( 1, $this->pushes() );
	}

	public static function terminal_statuses(): array {
		return array(
			'executed' => array( 'executed' ),
			'no-op'    => array( 'no-op' ),
		);
	}
}
