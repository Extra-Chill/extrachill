<?php
/**
 * Newsletter's side of delegated campaigns: authorization, execution, receipts and replay.
 *
 * Operations start on the Events site, as they do in production, and run on
 * the Newsletter site through the owner's real REST route.
 *
 * @package ExtraChillNewsletter\Tests\Integration
 */

use DataMachine\Core\DelegatedOperations\DelegatedOperationRegistry;

require_once dirname( __DIR__ ) . '/support/NewsletterSiteFixtures.php';

final class DelegatedCampaignOwnerTest extends WP_UnitTestCase {
	use NewsletterSiteFixtures {
		set_up as private set_up_newsletter_sites;
	}

	private const CREATE_PATH = '/api/campaigns/create.php';
	private const META        = '_extrachill_newsletter_';

	private int $owner;
	private int $first_actor;
	private int $second_actor;
	private bool $domain_authorized = true;

	/** @var array Input for the main canonical event. */
	private array $input;

	public function set_up(): void {
		$this->set_up_newsletter_sites();
		$this->domain_authorized = true;
		$this->first_actor       = self::factory()->user->create();
		$this->second_actor      = self::factory()->user->create();
		$this->owner             = $this->sign_in_admin();
		add_filter( 'extrachill_newsletter_delegated_campaign_owner_user_id', fn (): int => $this->owner );

		// Campaign IDs count up from 501, so a repeated push is visible.
		$this->sendy_responses[ self::CREATE_PATH ] = fn (): string => (string) ( 500 + $this->pushes() );

		switch_to_blog( (int) ec_get_blog_id( 'events' ) );
		$this->input = $this->event( 'Test Band at The Room', '<p>Canonical event details.</p>' );
	}

	// Fixtures.

	/** Publish an event and return the campaign input that names it. */
	private function event( string $title, string $content = '<p>Identity test.</p>' ): array {
		return $this->input_for(
			self::factory()->post->create(
				array(
					'post_title'   => $title,
					'post_content' => $content,
					'post_excerpt' => 'One night only.',
				)
			)
		);
	}

	private function input_for( int $post_id ): array {
		return array(
			'source' => array(
				'site_id' => (int) ec_get_blog_id( 'events' ),
				'post_id' => $post_id,
			),
			'policy' => EXTRACHILL_NEWSLETTER_DELEGATED_CAMPAIGN_POLICY,
		);
	}

	/** Let the Events domain approve the two actors for its own sources. */
	private function authorize_actors(): void {
		add_filter(
			'extrachill_newsletter_authorize_delegated_campaign',
			fn ( $authorized, array $source, array $context ): bool => $this->domain_authorized
				&& (int) ec_get_blog_id( 'events' ) === $source['site_id']
				&& in_array( $context['actor']['user_id'] ?? 0, array( $this->first_actor, $this->second_actor ), true ),
			10,
			3
		);
	}

	private function ref( string $digit ): string {
		return 'dop_' . str_repeat( $digit, 64 );
	}

	private function context( string $ref, $user_id = null ): array {
		return array(
			'action'        => EXTRACHILL_NEWSLETTER_DELEGATED_CAMPAIGN_ACTION,
			'operation_ref' => $ref,
			'input'         => $this->input,
			'actor'         => array( 'user_id' => $user_id ?? $this->first_actor ),
		);
	}

	/** Canonical Agents API run result. */
	private function run_result( string $status, array $outputs = array(), string $detail = '' ): array {
		return array(
			'schema'        => 'agents-api/run-result/v1',
			'version'       => 1,
			'status'        => $status,
			'status_detail' => $detail,
			'outputs'       => $outputs,
		);
	}

	private function project( array $run_result, string $ref ) {
		return extrachill_newsletter_project_delegated_campaign( $run_result, $this->context( $ref ) );
	}

	private function retry( array $run_result, string $ref ) {
		return extrachill_newsletter_retry_delegated_campaign( $run_result, $this->context( $ref ) );
	}

	private function record_outcome( string $ref, string $status, ?string $error_code = null, ?int $post_id = null, ?string $campaign_id = null ): bool {
		return extrachill_newsletter_record_delegated_campaign_outcome(
			$ref,
			extrachill_newsletter_delegated_campaign_result( $status, $post_id, $campaign_id, $error_code )
		);
	}

	private function execute( ?array $input = null, string $ref = '' ): array {
		return extrachill_newsletter_execute_delegated_campaign( $input ?? $this->input, $ref );
	}

	/** Execute the main event and return its Newsletter post ID. */
	private function executed_post( string $ref = '' ): int {
		$result = $this->execute( null, $ref );
		$this->assertSame( 'executed', $result['status'], (string) $result['error_code'] );
		return $result['record']['newsletter_post_id'];
	}

	/** Campaign requests that reached Sendy. */
	private function pushes(): int {
		return count( $this->sendy_bodies( self::CREATE_PATH ) );
	}

	/** Run a callback on the Newsletter site with its post type, as its own request would. */
	private function on_newsletter( callable $callback ) {
		return $this->on_site(
			'newsletter',
			static function () use ( $callback ) {
				create_newsletter_post_type();
				try {
					return $callback();
				} finally {
					unregister_post_type( 'newsletter' );
				}
			}
		);
	}

	private function newsletter_ids(): array {
		return $this->on_site(
			'newsletter',
			static function (): array {
				global $wpdb;
				return array_map( 'intval', $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'newsletter' ORDER BY ID" ) );
			}
		);
	}

	/** Change stored post fields without the normalization wp_update_post() applies. */
	private function mutate_newsletter( int $post_id, array $fields ): void {
		$this->on_site(
			'newsletter',
			static function () use ( $post_id, $fields ): void {
				global $wpdb;
				$wpdb->update( $wpdb->posts, $fields, array( 'ID' => $post_id ) );
				clean_post_cache( $post_id );
			}
		);
	}

	private function mutate_meta( int $post_id, array $values ): void {
		$this->on_site(
			'newsletter',
			static function () use ( $post_id, $values ): void {
				foreach ( $values as $key => $value ) {
					null === $value ? delete_post_meta( $post_id, $key ) : update_post_meta( $post_id, $key, $value );
				}
			}
		);
	}

	private function newsletter_meta( int $post_id, string $key ): string {
		return (string) $this->on_site( 'newsletter', static fn () => get_post_meta( $post_id, $key, true ) );
	}

	/** Leave a post's external effect in a state, as an interrupted push would. */
	private function interrupt_effect( int $post_id ): void {
		$option          = 'extrachill_newsletter_delegated_effect_' . ec_get_blog_id( 'newsletter' ) . '_' . $post_id;
		$effect          = get_site_option( $option );
		$effect['state'] = 'indeterminate';
		update_site_option( $option, $effect );
		$this->mutate_meta( $post_id, array( self::META . 'delegated_campaign_state' => 'indeterminate' ) );
	}

	/** Create the Newsletter draft for an event without pushing it. */
	private function draft_for( array $input ): int {
		$source = extrachill_newsletter_get_delegated_campaign_source( $input['source'] );
		return $this->on_newsletter( static fn (): int => extrachill_newsletter_get_or_create_delegated_draft( $source, $input ) );
	}

	/** Insert a Newsletter post that claims an event's identity some other way. */
	private function rival( array $fields, array $meta ): int {
		return $this->on_newsletter( fn (): int => $this->create_newsletter( $fields + array( 'post_status' => 'draft', 'meta_input' => $meta ) ) );
	}

	private function source_slug( array $input ): string {
		return 'delegated-' . hash( 'sha256', "{$input['source']['site_id']}:{$input['source']['post_id']}:{$input['policy']}" );
	}

	private function assert_error( string $code, $result ): void {
		$this->assertWPError( $result );
		$this->assertSame( $code, $result->get_error_code() );
	}

	/** The campaign failed with a code and never reached Sendy. */
	private function assert_conflict( array $input, int $pushes_before ): void {
		$this->assertSame( 'newsletter_campaign_draft_identity_conflict', $this->execute( $input )['error_code'] );
		$this->assertSame( $pushes_before, $this->pushes() );
	}

	// Input, registration and authorization.

	public function test_input_accepts_only_a_canonical_source_and_policy(): void {
		$this->assertSame( $this->input, extrachill_newsletter_normalize_delegated_campaign_input( $this->input ) );

		foreach ( array( array( '7', 901 ), array( 7, '901' ), array( 0, 901 ), array( 7, 0 ), array( -7, 901 ), array( 7, -901 ) ) as list( $site_id, $post_id ) ) {
			$input = array(
				'source' => array(
					'site_id' => $site_id,
					'post_id' => $post_id,
				),
			) + $this->input;
			$this->assert_error( 'newsletter_campaign_invalid_source', extrachill_newsletter_normalize_delegated_campaign_input( $input ) );
		}
		foreach (
			array(
				'html'       => '<p>no</p>',
				'ability'    => 'arbitrary/run',
				'recipients' => array( 'person@extrachill.com' ),
			) as $key => $value
		) {
			$this->assert_error( 'newsletter_campaign_invalid_input', extrachill_newsletter_normalize_delegated_campaign_input( $this->input + array( $key => $value ) ) );
		}
		$this->assert_error( 'newsletter_campaign_unsupported_policy', extrachill_newsletter_normalize_delegated_campaign_input( array( 'policy' => 'custom' ) + $this->input ) );
	}

	public function test_public_record_ids_are_rejected_rather_than_coerced(): void {
		foreach ( array( -1, '1001' ) as $post_id ) {
			$this->assertNull(
				extrachill_newsletter_sanitize_delegated_campaign_result(
					array(
						'schema'     => 'extrachill-newsletter.delegated-campaign-result.v1',
						'status'     => 'executed',
						'record'     => array(
							'newsletter_post_id' => $post_id,
							'campaign_id'        => 'campaign',
						),
						'error_code' => null,
					)
				)
			);
		}
	}

	public function test_data_machine_accepts_the_owner_action_and_agent(): void {
		$action = ( new DelegatedOperationRegistry() )->get( EXTRACHILL_NEWSLETTER_DELEGATED_CAMPAIGN_ACTION );
		$this->assertNotWPError( $action );
		$this->assertSame( '1', $action['version'] );
		foreach ( array( 'normalize_input', 'authorize', 'prepare', 'project', 'retry' ) as $callback ) {
			$this->assertIsCallable( $action[ $callback ] );
		}
		$this->assertNotNull( wp_get_agent( EXTRACHILL_NEWSLETTER_DELEGATED_CAMPAIGN_AGENT ) );
	}

	public function test_only_the_source_domain_authorizes_an_actor(): void {
		// Newsletter administration alone never authorizes another domain's source.
		$this->assert_error( 'newsletter_campaign_forbidden', extrachill_newsletter_authorize_delegated_campaign( $this->context( $this->ref( 'a' ), $this->owner ) ) );

		$this->authorize_actors();
		$this->assertTrue( extrachill_newsletter_authorize_delegated_campaign( $this->context( $this->ref( 'a' ), $this->first_actor ) ) );
		$this->assertTrue( extrachill_newsletter_authorize_delegated_campaign( $this->context( $this->ref( 'a' ), $this->second_actor ) ) );
		$this->assert_error( 'newsletter_campaign_forbidden', extrachill_newsletter_authorize_delegated_campaign( $this->context( $this->ref( 'a' ), $this->owner ) ) );

		add_filter( 'extrachill_newsletter_authorize_delegated_campaign', static fn () => new WP_Error( 'provider_secret_diagnostic' ), 20 );
		$this->assert_error( 'newsletter_campaign_forbidden', extrachill_newsletter_authorize_delegated_campaign( $this->context( $this->ref( 'a' ) ) ) );
	}

	public function test_invalid_actor_ids_cannot_be_frozen(): void {
		foreach ( array( (string) $this->first_actor, -$this->first_actor ) as $user_id ) {
			$this->assert_error( 'newsletter_campaign_actor_invalid', extrachill_newsletter_prepare_delegated_campaign( $this->input, $this->context( $this->ref( '7' ), $user_id ) ) );
		}
	}

	public function test_prepared_workflow_is_actor_neutral_and_reauthorized_at_effect_time(): void {
		$this->authorize_actors();
		$ref      = $this->ref( 'a' );
		$prepared = extrachill_newsletter_prepare_delegated_campaign( $this->input, $this->context( $ref, $this->first_actor ) );

		$this->assertSame( $prepared, extrachill_newsletter_prepare_delegated_campaign( $this->input, $this->context( $ref, $this->second_actor ) ) );
		$this->assertSame( $this->owner, $prepared['owner_user_id'] );
		$this->assertSame( EXTRACHILL_NEWSLETTER_DELEGATED_CAMPAIGN_AGENT, $prepared['agent_slug'] );

		$this->assertTrue( extrachill_newsletter_authorize_delegated_campaign_effect( $ref, $this->input ) );
		$this->domain_authorized = false;
		$this->assert_error( 'newsletter_campaign_forbidden', extrachill_newsletter_authorize_delegated_campaign_effect( $ref, $this->input ) );
	}

	public function test_task_attestation_cannot_be_forged(): void {
		$prepared = extrachill_newsletter_prepare_delegated_campaign( $this->input, $this->context( $this->ref( 'a' ) ) );
		$params   = $prepared['workflow']['steps'][0]['flow_step_settings']['params'];

		// Data Machine adds its own envelope fields at run time.
		$this->assertSame(
			$this->input,
			extrachill_newsletter_verify_delegated_campaign_task(
				$params + array(
					'task_type'       => EXTRACHILL_NEWSLETTER_DELEGATED_CAMPAIGN_TASK,
					'pipeline_job_id' => 81,
				)
			)
		);

		$forged                                 = $params;
		$forged['owner_context']['attestation'] = str_repeat( '0', 64 );
		$this->assert_error( 'newsletter_campaign_task_forbidden', extrachill_newsletter_verify_delegated_campaign_task( $forged ) );

		// A secret that failed to persist must not authenticate an empty attestation.
		update_site_option( 'extrachill_newsletter_delegated_campaign_secret', '' );
		$forged['owner_context']['attestation'] = '';
		$this->assert_error( 'newsletter_campaign_task_forbidden', extrachill_newsletter_verify_delegated_campaign_task( $forged ) );
	}

	// Execution across sites.

	public function test_event_campaign_runs_on_the_newsletter_site(): void {
		$filter_blog = 0;
		add_filter(
			'the_content',
			static function ( $content ) use ( &$filter_blog ) {
				$filter_blog = get_current_blog_id();
				return $content . '-filtered';
			}
		);

		$result = $this->execute();

		$post_id = $result['record']['newsletter_post_id'];
		$this->assertSame(
			array(
				'schema'     => 'extrachill-newsletter.delegated-campaign-result.v1',
				'status'     => 'executed',
				'record'     => array(
					'newsletter_post_id' => $post_id,
					'campaign_id'        => '501',
				),
				'error_code' => null,
			),
			$result
		);
		$this->assertSame( array( $post_id ), $this->newsletter_ids() );
		$this->assertSame( (int) ec_get_blog_id( 'newsletter' ), $filter_blog );
		$this->assertSame( (int) ec_get_blog_id( 'events' ), get_current_blog_id() );
		$this->assertFalse( post_type_exists( 'newsletter' ) );

		$this->assertSame( 1, $this->pushes() );
		$campaign = $this->sendy_bodies( self::CREATE_PATH )[0];
		$this->assertSame( 'Test Band at The Room', $campaign['subject'] );
		$this->assertStringContainsString( 'Canonical event details.', $campaign['html_text'] );
		$this->assertStringContainsString( '-filtered', $campaign['html_text'] );
		$permalink = $this->on_newsletter( static fn () => (string) get_permalink( $post_id ) );
		$this->assertStringStartsWith( ec_get_site_url( 'newsletter' ), $permalink );
		$this->assertStringContainsString( $permalink, html_entity_decode( $campaign['html_text'], ENT_QUOTES ) );
	}

	public function test_community_sources_are_read_from_the_community_site(): void {
		$post_id = $this->input['source']['post_id'];
		$this->on_site(
			'community',
			static fn () => self::factory()->post->create(
				array(
					'import_id'    => $post_id,
					'post_content' => 'Approved Community content',
				)
			)
		);

		$source = extrachill_newsletter_get_delegated_campaign_source(
			array(
				'site_id' => (int) ec_get_blog_id( 'community' ),
				'post_id' => $post_id,
			)
		);

		$this->assertSame( 'Approved Community content', $source['content'] );
		$this->assertSame( (int) ec_get_blog_id( 'events' ), get_current_blog_id() );
	}

	public function test_owner_route_requires_a_signed_token(): void {
		foreach ( array( array(), array( 'token' => 'untrusted' ), array( 'token' => array( 'untrusted' ) ) ) as $body ) {
			$request = new WP_REST_Request( 'POST', EXTRACHILL_NEWSLETTER_EXECUTE_ROUTE );
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );
			$this->assertNull( extrachill_newsletter_delegated_dispatch_claims( $request ) );
			$this->assert_error( 'newsletter_campaign_forbidden', $this->on_newsletter( static fn () => extrachill_newsletter_receive_delegated_campaign( $request ) ) );
		}
		$this->assertSame( array(), $this->newsletter_ids() );
	}

	public function test_owner_route_answers_unsigned_and_malformed_handoffs(): void {
		$answer = function ( string $token ): array {
			$response = $this->answer_owner_dispatch(
				array(
					'headers' => array( 'Host' => wp_parse_url( ec_get_site_url( 'newsletter' ), PHP_URL_HOST ) ),
					'body'    => (string) wp_json_encode( array( 'token' => $token ) ),
				)
			);
			return array( $response['response']['code'], json_decode( $response['body'], true )['code'] );
		};
		$claims = array(
			'input'         => $this->input,
			'operation_ref' => 'not-an-operation',
		);

		wp_set_current_user( 0 );
		$this->assertSame( array( 401, 'rest_forbidden' ), $answer( 'untrusted' ) );
		$this->assertSame( array( 401, 'rest_forbidden' ), $answer( extrachill_sign( 'another.purpose', $claims, 60 ) ) );
		$this->assertSame( array( 403, 'newsletter_campaign_forbidden' ), $answer( extrachill_sign( EXTRACHILL_NEWSLETTER_EXECUTE_PURPOSE, $claims, 60 ) ) );
		$this->assertSame( array(), $this->newsletter_ids() );
	}

	public function test_lost_owner_response_is_not_safe_to_retry(): void {
		$this->owner_dispatch_response = new WP_Error( 'http_request_failed', 'Connection reset.' );
		$this->assertSame( 'newsletter_campaign_reconciliation_required', $this->execute()['error_code'] );
	}

	public function test_unusable_sources_are_no_ops(): void {
		// Core refuses to insert an empty post, so blank a published one.
		$blank = $this->event( 'Blank' );
		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array_fill_keys( array( 'post_title', 'post_content', 'post_excerpt' ), '' ), array( 'ID' => $blank['source']['post_id'] ) );
		clean_post_cache( $blank['source']['post_id'] );
		$empty = $this->execute( $blank );
		$this->assertSame( array( 'no-op', null, 'newsletter_campaign_empty_source' ), array( $empty['status'], $empty['record'], $empty['error_code'] ) );

		$missing = $this->execute( $this->input_for( 999999 ) );
		$this->assertSame( array( 'no-op', null, 'newsletter_campaign_source_unavailable' ), array( $missing['status'], $missing['record'], $missing['error_code'] ) );

		$this->assertSame( 0, $this->pushes() );
		$this->assertSame( array(), $this->newsletter_ids() );
	}

	// Outcomes, projection and retry.

	public function test_terminal_outcomes_are_monotonic_and_project_the_record(): void {
		$ref    = $this->ref( 'a' );
		$result = $this->execute();
		$this->assertTrue( extrachill_newsletter_record_delegated_campaign_outcome( $ref, $result ) );
		$this->assertTrue( $this->record_outcome( $ref, 'failed', 'newsletter_campaign_forbidden' ) );
		$this->assertSame( 'executed', extrachill_newsletter_get_delegated_campaign_outcome( $ref )['status'] );

		$this->assertSame(
			array(
				'classification' => 'executed',
				'record'         => $result['record'],
				'error_code'     => null,
				'effect_count'   => 1,
			),
			$this->project( $this->run_result( 'completed' ), $ref )
		);
	}

	public function test_no_op_and_failed_operations_do_not_inherit_a_campaign(): void {
		$this->executed_post();
		$this->record_outcome( $this->ref( 'b' ), 'no-op', 'newsletter_campaign_empty_source' );

		foreach (
			array(
				array( $this->run_result( 'completed', array( 'effect_count' => 0 ) ), 'b' ),
				array( $this->run_result( 'completed_no_items', array( 'effect_count' => 0 ) ), '2' ),
				array( $this->run_result( 'skipped', array(), 'agent_skipped' ), '3' ),
			) as list( $run_result, $digit )
		) {
			$projected = $this->project( $run_result, $this->ref( $digit ) );
			$this->assertSame( array( 'no-op', null, 0 ), array( $projected['classification'], $projected['record'], $projected['effect_count'] ) );
		}

		$failed = $this->project( $this->run_result( 'failed: second-operation' ), $this->ref( '1' ) );
		$this->assertSame( array( 'failed', null ), array( $failed['classification'], $failed['record'] ) );
	}

	public function test_lifecycle_statuses_pass_through(): void {
		foreach ( array( 'submitted', 'executing', 'retrying', 'cancelled' ) as $status ) {
			$projected = $this->project( $this->run_result( $status ), $this->ref( 'c' ) );
			$this->assertSame( $status, $projected['classification'] );
			$this->assertArrayNotHasKey( 'effect_count', $projected );
		}
	}

	public function test_only_canonical_run_results_are_accepted(): void {
		foreach ( array( 'legacy', 'datamachine.run_result.v1' ) as $schema ) {
			foreach ( array( 'completed', 'failed' ) as $status ) {
				$run_result = array(
					'schema_version' => $schema,
					'status'         => $status,
				);
				$this->assertWPError( $this->project( $run_result, $this->ref( 'a' ) ) );
				$this->assertWPError( $this->retry( $run_result, $this->ref( 'a' ) ) );
			}
		}
	}

	public function test_retry_is_allowed_only_before_an_external_effect(): void {
		$safe   = $this->ref( 'd' );
		$unsafe = $this->ref( 'e' );
		$this->record_outcome( $safe, 'failed', 'newsletter_campaign_busy' );
		$this->record_outcome( $unsafe, 'failed', 'newsletter_campaign_reconciliation_required', 1001 );

		// The raw status arrives in either field.
		$this->assertTrue( $this->retry( $this->run_result( 'failed: newsletter_campaign_busy' ), $safe ) );
		$this->assertTrue( $this->retry( $this->run_result( 'failed', array(), 'failed: newsletter_campaign_busy' ), $safe ) );
		$this->assertWPError( $this->retry( $this->run_result( 'completed' ), $safe ) );
		$this->assertWPError( $this->retry( $this->run_result( 'failed: newsletter_campaign_reconciliation_required' ), $unsafe ) );
		$this->assertWPError( $this->retry( $this->run_result( 'failed', array(), 'failed: newsletter_campaign_reconciliation_required' ), $unsafe ) );
	}

	public function test_raw_provider_codes_are_redacted(): void {
		$ref = $this->ref( 'f' );
		$this->assertTrue(
			extrachill_newsletter_record_delegated_campaign_outcome(
				$ref,
				array(
					'schema'     => 'extrachill-newsletter.delegated-campaign-result.v1',
					'status'     => 'failed',
					'record'     => null,
					'error_code' => 'provider_secret_token',
				)
			)
		);
		$this->assertSame( 'newsletter_campaign_failed', extrachill_newsletter_get_delegated_campaign_outcome( $ref )['error_code'] );
	}

	// Replay.

	public function test_replay_reuses_one_record_through_mutations(): void {
		$post_id = $this->executed_post();
		register_post_status( 'custom-review' );
		$mutations = array(
			'unchanged'     => static fn () => null,
			'slug and date' => fn () => $this->mutate_newsletter( $post_id, array( 'post_name' => 'mutated', 'post_status' => 'future' ) ),
			'custom status' => fn () => $this->mutate_newsletter( $post_id, array( 'post_status' => 'custom-review' ) ),
			'lost metadata' => fn () => $this->mutate_meta( $post_id, array( self::META . 'source_post_id' => null ) ),
			'trashed'       => fn () => $this->on_newsletter( static fn () => wp_trash_post( $post_id ) ),
		);

		foreach ( $mutations as $name => $mutate ) {
			$mutate();
			$this->assertSame( $post_id, $this->executed_post(), $name );
			$this->assertSame( array( $post_id ), $this->newsletter_ids(), $name );
			$this->assertSame( 1, $this->pushes(), $name );
		}
		unset( $GLOBALS['wp_post_statuses']['custom-review'] );

		$this->assertSame( (string) $this->input['source']['post_id'], $this->newsletter_meta( $post_id, self::META . 'source_post_id' ) );
		$this->assertSame( 'draft', $this->on_site( 'newsletter', static fn () => get_post_status( $post_id ) ) );
	}

	public function test_effect_receipt_belongs_to_one_operation_and_ends_once(): void {
		$first = $this->ref( '3' );
		$later = $this->ref( '5' );
		$this->on_newsletter(
			function () use ( $first, $later ): void {
				$post_id = $this->create_newsletter( array( 'post_status' => 'draft' ) );
				$this->assertTrue( extrachill_newsletter_claim_delegated_campaign_effect( $post_id, $first ) );
				$this->assertFalse( extrachill_newsletter_claim_delegated_campaign_effect( $post_id, $later ) );
				$this->assertSame( $first, extrachill_newsletter_get_delegated_campaign_effect_owner( $post_id ) );

				$this->assertFalse( extrachill_newsletter_record_delegated_campaign_effect_state( $post_id, $first, 'completed' ) );
				$this->assertFalse( extrachill_newsletter_record_delegated_campaign_effect_state( $post_id, $later, 'creating' ) );
				$this->assertTrue( extrachill_newsletter_record_delegated_campaign_effect_state( $post_id, $first, 'creating' ) );
				$this->assertTrue( extrachill_newsletter_record_delegated_campaign_effect_state( $post_id, $first, 'completed' ) );
				$this->assertFalse( extrachill_newsletter_record_delegated_campaign_effect_state( $post_id, $first, 'creating' ) );
			}
		);
	}

	public function test_missing_outcome_reconciles_through_the_operations_own_record(): void {
		$ref     = $this->ref( '3' );
		$post_id = $this->executed_post( $ref );

		$projected = $this->project( $this->run_result( 'completed' ), $ref );
		$this->assertSame( 'executed', $projected['classification'] );
		$this->assertSame(
			array(
				'newsletter_post_id' => $post_id,
				'campaign_id'        => '501',
			),
			$projected['record']
		);
		$this->assertTrue( $this->retry( $this->run_result( 'failed: outcome-write' ), $ref ) );
	}

	public function test_later_operation_cannot_claim_an_existing_campaign(): void {
		$later   = $this->ref( '5' );
		$post_id = $this->executed_post( $this->ref( '3' ) );
		$this->mutate_meta( $post_id, array( self::META . 'delegated_campaign_operation_ref' => $later ) );

		$result = $this->execute( null, $later );
		$this->assertSame( array( 'no-op', null ), array( $result['status'], $result['record'] ) );
		$this->assertSame( 1, $this->pushes() );

		$projected = $this->project( $this->run_result( 'completed' ), $later );
		$this->assertNotSame( 'executed', $projected['classification'] );
		$this->assertNull( $projected['record'] );
	}

	public function test_indeterminate_effect_outranks_every_other_signal(): void {
		$ref     = $this->ref( '3' );
		$later   = $this->ref( '5' );
		$post_id = $this->executed_post( $ref );
		$this->execute( null, $later );
		$this->interrupt_effect( $post_id );
		$this->mutate_meta( $post_id, array( self::META . 'source_post_id' => null ) );
		$source_id = $this->input['source']['post_id'];
		wp_update_post(
			array(
				'ID'          => $source_id,
				'post_status' => 'draft',
			)
		);

		$this->assertSame( 'newsletter_campaign_reconciliation_required', $this->execute( null, $ref )['error_code'] );
		$this->assertTrue( $this->record_outcome( $ref, 'executed', null, $post_id, '501' ) );
		foreach (
			array(
				$this->run_result( 'completed' ),
				$this->run_result( 'completed_no_items', array( 'effect_count' => 0 ) ),
				$this->run_result( 'cancelled' ),
			) as $run_result
		) {
			$projected = $this->project( $run_result, $ref );
			$this->assertSame( array( 'failed', null ), array( $projected['classification'], $projected['record'] ) );
		}
		$this->assertWPError( $this->retry( $this->run_result( 'failed: outcome-write' ), $ref ) );

		// Another operation stays a no-op, with or without a readable source.
		$this->assertSame( 'no-op', $this->execute( null, $later )['status'] );
		wp_publish_post( $source_id );
		$this->assertSame( 'no-op', $this->execute( null, $later )['status'] );
		$this->assertSame( 1, $this->pushes() );
	}

	public function test_unbounded_stored_campaign_reference_is_redacted(): void {
		$ref     = $this->ref( '4' );
		$post_id = $this->executed_post( $ref );
		$this->mutate_meta( $post_id, array( '_sendy_campaign_id' => 'raw provider diagnostic with spaces' ) );

		$projected = $this->project( $this->run_result( 'completed' ), $ref );
		$this->assertSame( array( 'failed', null ), array( $projected['classification'], $projected['record'] ) );
		$this->assertStringNotContainsString( 'provider diagnostic', (string) wp_json_encode( $projected ) );
	}

	// Draft identity.

	public function test_rewritten_metadata_cannot_move_a_campaign_to_another_source(): void {
		$post_id = $this->executed_post();
		$other   = $this->event( 'Mutated identity source' );
		$this->mutate_meta( $post_id, array( self::META . 'source_post_id' => $other['source']['post_id'] ) );
		$this->assert_conflict( $other, 1 );
	}

	public function test_unpushed_draft_cannot_be_rebound_to_another_source(): void {
		$other = $this->event( 'Another event' );
		$this->mutate_meta(
			$this->draft_for( $this->input ),
			array(
				self::META . 'source_post_id'              => $other['source']['post_id'],
				self::META . 'delegated_campaign_identity' => null,
			)
		);
		$this->assert_conflict( $other, 0 );
	}

	public function test_slug_and_metadata_claims_are_combined(): void {
		$this->mutate_newsletter( $this->draft_for( $this->input ), array( 'post_name' => 'mutated' ) );
		$this->rival(
			array( 'post_name' => $this->source_slug( $this->input ) ),
			array( self::META . 'source_site_id' => 99 )
		);
		$this->assert_conflict( $this->input, 0 );
	}

	public function test_duplicate_metadata_identity_fails_closed(): void {
		$this->executed_post();
		$this->rival(
			array( 'post_name' => 'duplicate' ),
			array(
				self::META . 'source_site_id'           => $this->input['source']['site_id'],
				self::META . 'source_post_id'           => $this->input['source']['post_id'],
				self::META . 'campaign_policy'          => $this->input['policy'],
				self::META . 'delegated_campaign_state' => 'indeterminate',
			)
		);
		$this->assert_conflict( $this->input, 1 );
	}

	public function test_predictable_slug_collision_fails_closed(): void {
		$this->rival(
			array( 'post_name' => $this->source_slug( $this->input ) ),
			array(
				self::META . 'source_site_id' => 99,
				'_sendy_campaign_id'          => 'unrelated-campaign',
			)
		);
		$this->assert_conflict( $this->input, 0 );
	}

	public function test_identity_must_be_durable_before_the_push(): void {
		$block = static fn ( $check, $post_id, $key ) => self::META . 'source_post_id' === $key ? false : $check;
		add_filter( 'update_post_metadata', $block, 10, 3 );
		add_filter( 'add_post_metadata', $block, 10, 3 );
		$failed = $this->execute();
		remove_filter( 'update_post_metadata', $block );
		remove_filter( 'add_post_metadata', $block );

		$this->assertSame( 'newsletter_campaign_draft_identity_failed', $failed['error_code'] );
		$this->assertSame( 0, $this->pushes() );

		$post_id = $this->executed_post();
		$this->assertSame( 1, $this->pushes() );
		$this->assertSame( array( $post_id ), $this->newsletter_ids() );
	}
}
