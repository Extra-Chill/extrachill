<?php
/**
 * What a public event submission hands to Data Machine, and as whom.
 *
 * `datamachine/execute-workflow` is limited to operators, but anyone may
 * submit an event. The submission runs that one call as the system agent's
 * owner (#910, #914) with a workflow Data Machine's validator accepts (#912).
 *
 * @package ExtraChillEvents\Tests\Unit\Abilities
 */

namespace ExtraChillEvents\Tests\Unit\Abilities;

use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\Database\Agents\Agents;
use DataMachine\Core\Database\Jobs\Jobs;
use DataMachine\Core\FilesRepository\DirectoryManager;
use DataMachine\Core\PluginSettings;
use DataMachine\Core\Steps\WorkflowSpecValidator;
use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';

/** Submits through the registered ability; only mail, HTTP and PHP's uploaded-file check are intercepted. */
final class EventSubmissionWorkflowTest extends \WP_UnitTestCase {
	use EventsSiteFixtures {
		set_up as private enter_events_site;
		tear_down as private leave_events_site;
	}

	private const EMAIL = 'fan@example.test';

	/** A 1x1 PNG. */
	private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

	private int $owner_id;
	private int $agent_id;

	/** @var array<int,array> Each datamachine/execute-workflow call that passed its permission check. */
	private array $calls = array();

	/** @var array<int,array{level:string,message:string,context:array}> */
	private array $logs = array();

	/** @var string[] Files to delete. */
	private array $files = array();

	/** Install the analytics table outside the per-test transaction. */
	public static function wpSetUpBeforeClass(): void {
		// The sandbox mounts extrachill-analytics without activating it; load only its event log.
		require_once WP_PLUGIN_DIR . '/extrachill-analytics/inc/core/event-types.php';
		require_once WP_PLUGIN_DIR . '/extrachill-analytics/inc/database/events-db.php';
		require_once WP_PLUGIN_DIR . '/extrachill-analytics/inc/core/events.php';
		extrachill_analytics_events_create_table();
	}

	public function set_up(): void {
		$this->enter_events_site();
		$this->bind_workflow_abilities( array( 'datamachine/execute-workflow' ) );
		$this->calls    = array();
		$this->logs     = array();
		$this->files    = array();
		$this->owner_id = $this->create_user( 'administrator' );
		$this->agent_id = (int) ( new Agents() )->create_if_missing( 'submissions-agent', 'Submissions agent', $this->owner_id );
		$this->set_system_agent( 'submissions-agent' );
		wp_set_current_user( 0 );

		add_filter( 'pre_http_request', static fn() => new \WP_Error( 'http_blocked', 'Network disabled.' ) );
		add_filter( 'pre_wp_mail', '__return_true' );
		add_action(
			'wp_before_execute_ability',
			function ( $name, $input ): void {
				if ( 'datamachine/execute-workflow' === $name ) {
					$this->calls[] = $input + array(
						'acting_user_id' => PermissionHelper::acting_user_id(),
						'authenticated'  => PermissionHelper::is_authenticated_context(),
					);
				}
			},
			10,
			2
		);
		add_action(
			'datamachine_log',
			function ( $level, $message, $context = array() ): void {
				$this->logs[] = compact( 'level', 'message', 'context' );
			},
			10,
			3
		);
	}

	public function tear_down(): void {
		array_map( 'wp_delete_file', $this->files );
		$this->default_owner()->setValue( null, null );
		$this->leave_events_site();
		PluginSettings::clearCache();
	}

	/** Choose the agent Data Machine runs system work as. */
	private function set_system_agent( string $slug ): void {
		update_option( 'datamachine_settings', array( 'system_agent_slug' => $slug ) );
		PluginSettings::clearCache();
	}

	/** Data Machine's per-request memory of the site's default agent owner. */
	private function default_owner(): \ReflectionProperty {
		return new \ReflectionProperty( DirectoryManager::class, 'default_agent_user_id' );
	}

	/** Submit the public form through the registered ability. */
	private function submit( array $input = array() ) {
		return wp_get_ability( 'extrachill/submit-event' )->execute(
			$input + array(
				'contact_name'  => 'Anonymous Submitter',
				'contact_email' => self::EMAIL,
				'event_title'   => 'DIY Basement Show',
				'event_date'    => '2026-08-01',
				'event_time'    => '20:00',
				'venue_name'    => 'The Venue',
				'event_city'    => 'Oakland',
				'event_lineup'  => 'Band A, Band B',
				'event_link'    => 'https://example.test/tickets',
				'notes'         => 'BYOB',
			)
		);
	}

	/** An uploaded flyer. PHP only accepts files from a real POST, so store it where WordPress would have moved it. */
	private function upload_flyer(): array {
		$path          = (string) tempnam( sys_get_temp_dir(), 'ec-flyer' );
		$this->files[] = $path;
		file_put_contents( $path, base64_decode( self::PNG ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents,WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Test fixture.
		add_filter(
			'wp_handle_upload_overrides',
			static function ( $overrides ) {
				$overrides['upload_error_handler'] = static function ( $file ) {
					$stored = wp_upload_bits( $file['name'], null, file_get_contents( $file['tmp_name'] ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local test file.
					return array(
						'file' => $stored['file'],
						'url'  => $stored['url'],
						'type' => $stored['type'],
					);
				};
				return $overrides;
			}
		);
		return array(
			'tmp_name' => $path,
			'name'     => 'flyer.png',
			'type'     => 'image/png',
			'size'     => (int) filesize( $path ),
			'error'    => UPLOAD_ERR_OK,
		);
	}

	/** Data of the one result analytics stored, without the bot verdict it adds to every event. */
	private function tracked_result(): array {
		$events = extrachill_get_analytics_events( array( 'event_type' => 'event_submission_result' ) );
		$this->assertCount( 1, $events );
		$data = is_array( $events[0]->event_data ) ? $events[0]->event_data : json_decode( $events[0]->event_data, true );
		unset( $data['is_bot'], $data['bot_reason'] );
		return $data;
	}

	/** A validation failure records one result without contact or flyer metadata. */
	public function test_missing_contact_records_one_result(): void {
		$result = wp_get_ability( 'extrachill/submit-event' )->execute(
			array(
				'contact_name' => 'Private Name',
				'flyer'        => array( 'tmp_name' => '/tmp/private-flyer' ),
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'missing_contact', $result->get_error_code() );
		$data = $this->tracked_result();
		$this->assertSame(
			array(
				'outcome'       => 'missing_contact',
				'authenticated' => false,
				'has_flyer'     => true,
				'published'     => false,
			),
			$data
		);
	}

	/** An anonymous submitter gets a job, run and owned by the system agent rather than the visitor (#910, #914). */
	public function test_anonymous_submission_executes_workflow_under_authenticated_context(): void {
		$this->assertFalse( PermissionHelper::is_authenticated_context(), 'Precondition: no ambient authenticated context before the call.' );

		$result = $this->submit();

		$this->assertIsArray( $result );
		$this->assertGreaterThan( 0, $result['job_id'] );
		$this->assertCount( 1, $this->calls, 'The workflow ability must be executed exactly once.' );
		$call = $this->calls[0];
		$this->assertTrue( $call['authenticated'] );
		$this->assertSame( $this->owner_id, $call['acting_user_id'], 'The workflow runs as the system agent\'s owner, never as the anonymous visitor.' );
		$this->assertSame( $this->agent_id, $call['initial_data']['agent_id'], 'The job is owned by the system agent (#914).' );
		$this->assertSame( 'event_submission', $call['initial_data']['job_source'] );
		$this->assertSame( 'pending', $call['workflow']['steps'][1]['handler_configs']['upsert_event']['post_status'], 'The event waits for review.' );

		$job = ( new Jobs() )->get_job( $result['job_id'] );
		$this->assertSame( $this->owner_id, (int) $job['user_id'] );
		$this->assertSame( $this->agent_id, (int) $job['agent_id'] );
		$this->assertSame( 'event_submission', $job['source'] );

		// The event is still credited to the submitter's own account.
		$submitter = get_user_by( 'email', self::EMAIL );
		$this->assertSame( $submitter ? $submitter->ID : 0, $call['initial_data']['submission']['user_id'] );

		$this->assertFalse( PermissionHelper::is_authenticated_context(), 'The elevated context must not leak.' );
		$this->assertSame( 0, get_current_user_id() );

		$data = $this->tracked_result();
		$this->assertSame( 'ok', $data['outcome'] );
		$this->assertFalse( $data['published'] );
	}

	public function test_emailed_new_show_still_starts_a_guest_review_workflow(): void {
		$mail = array();
		add_filter( 'pre_wp_mail', static function ( $sent, array $atts ) use ( &$mail ): bool {
			$mail[] = $atts;
			return true;
		}, 10, 2 );
		add_filter( 'extrachill_rate_limit_store', static fn() => static fn() => 1 );
		$input = array(
			'contact_name'  => 'Anonymous Submitter',
			'contact_email' => self::EMAIL,
			'event_title'   => 'DIY Basement Show',
			'event_date'    => gmdate( 'Y-m-d', strtotime( '+20 days' ) ),
			'event_time'    => '20:00',
			'venue_name'    => 'The Venue',
			'event_city'    => 'Oakland',
		);
		$this->assertSame( array( 'sent' => true ), extrachill_events_hold_submission( $input, null ) );
		$this->assertCount( 1, $mail );
		$this->assertSame( array(), $this->calls );
		$this->assertSame( 1, preg_match( '/ec_confirm_show=([A-Za-z0-9_.-]+)/', $mail[0]['message'], $matches ) );

		$result = extrachill_events_confirm_held_submission( $matches[1], true );
		$this->assertIsArray( $result );
		$this->assertGreaterThan( 0, $result['job_id'] );
		$this->assertCount( 1, $this->calls );
		$call = $this->calls[0];
		$this->assertSame( self::EMAIL, $call['initial_data']['submission']['contact_email'] );
		$this->assertSame( 'pending', $call['workflow']['steps'][1]['handler_configs']['upsert_event']['post_status'] );
		$this->assertSame( 0, get_current_user_id() );
	}

	/** A logged-in member without operator capabilities is elevated the same way. */
	public function test_member_submission_runs_as_the_system_agent_owner(): void {
		$member_id = $this->create_user();
		wp_set_current_user( $member_id );

		$this->assertIsArray( $this->submit() );

		$this->assertSame( $this->owner_id, $this->calls[0]['acting_user_id'] );
		$this->assertSame( $member_id, $this->calls[0]['initial_data']['submission']['user_id'] );
		$this->assertSame( $member_id, get_current_user_id() );
		$this->assertFalse( PermissionHelper::is_authenticated_context() );
	}

	/** Negative control: the submission above succeeds because of the elevation, not because anyone may run workflows. */
	public function test_workflow_ability_rejects_execution_outside_authenticated_context(): void {
		$this->assertIsArray( $this->submit() );
		$workflow = $this->calls[0]['workflow'];

		foreach ( array( 0, $this->create_user() ) as $user_id ) {
			wp_set_current_user( $user_id );
			$result = wp_get_ability( 'datamachine/execute-workflow' )->execute(
				array(
					'workflow'     => $workflow,
					'initial_data' => array( 'agent_id' => $this->agent_id ),
				)
			);
			$this->assertWPError( $result );
			$this->assertSame( 'ability_invalid_permissions', $result->get_error_code() );
		}
		$this->assertCount( 1, $this->calls );
	}

	/** A throwing mail layer is logged, never propagated to the submission. */
	public function test_notification_failure_never_throws(): void {
		add_filter(
			'wp_pre_execute_ability',
			static function ( $pre, $name ) {
				if ( 'datamachine/send-email' === $name ) {
					throw new \Error( 'Cannot use object of type WP_Error as array' );
				}
				return $pre;
			},
			10,
			2
		);

		$result = $this->submit();

		$this->assertIsArray( $result );
		$this->assertGreaterThan( 0, $result['job_id'] );
		$failures = array_values( array_filter( $this->logs, static fn( array $log ): bool => 'EventSubmission: submitter notification failed to send' === $log['message'] ) );
		$this->assertCount( 1, $failures );
		$this->assertSame( 'Error: Cannot use object of type WP_Error as array', $failures[0]['context']['result']['error'] );
	}

	/** Without a resolvable system agent the submission fails clearly, not with an ownership error. */
	public function test_missing_system_agent_returns_owner_unavailable(): void {
		// The site's default agent owner no longer has an account.
		$former_owner = $this->create_user( 'administrator' );
		wpmu_delete_user( $former_owner );
		$this->default_owner()->setValue( null, $former_owner );
		$this->set_system_agent( '' );

		$result = $this->submit();

		$this->assertWPError( $result );
		$this->assertSame( 'workflow_owner_unavailable', $result->get_error_code() );
		$this->assertSame( array(), $this->calls );
	}

	public function test_missing_execute_workflow_ability_returns_dm_unavailable(): void {
		// Restored before teardown rebinds the ability's provider.
		$this->setExpectedIncorrectUsage( 'WP_Abilities_Registry::get_registered' );
		$this->remove_ability( 'datamachine/execute-workflow' );
		try {
			$result = $this->submit();
		} finally {
			$this->restore_abilities();
		}

		$this->assertWPError( $result );
		$this->assertSame( 'dm_unavailable', $result->get_error_code() );
		$this->assertSame( array(), $this->calls );
	}

	/** Assert Data Machine accepts the workflow, and that each handler has a config under its own slug. */
	private function assert_valid_workflow( array $workflow ): void {
		$this->assertSame( array( 'valid' => true ), WorkflowSpecValidator::validate( $workflow ) );
		foreach ( $workflow['steps'] as $index => $step ) {
			foreach ( array( 'type', 'handler', 'handler_slug', 'handler_config' ) as $legacy_key ) {
				$this->assertArrayNotHasKey( $legacy_key, $step, "Step $index uses a legacy field." );
			}
			$this->assertSame( $step['handler_slugs'] ?? array(), array_keys( $step['handler_configs'] ?? array() ) );
		}
	}

	/** Without a flyer the workflow is exactly [ai, upsert] (#912). */
	public function test_workflow_without_flyer_is_validator_compliant(): void {
		$result = $this->submit();

		$this->assertIsArray( $result );
		$this->assertCount( 1, $this->calls );
		$workflow = $this->calls[0]['workflow'];
		$this->assert_valid_workflow( $workflow );
		$steps = $workflow['steps'];
		$this->assertSame( array( 'ai', 'upsert' ), array_column( $steps, 'step_type' ) );

		$this->assertArrayHasKey( 'system_prompt', $steps[0] );
		$this->assertArrayHasKey( 'user_message', $steps[0] );
		$this->assertSame( array( 'upsert_event' ), $steps[0]['enabled_tools'] );
		// The ephemeral workflow factory doesn't consume provider/model.
		$this->assertArrayNotHasKey( 'provider', $steps[0] );
		$this->assertArrayNotHasKey( 'model', $steps[0] );

		$this->assertSame( array( 'upsert_event' ), $steps[1]['handler_slugs'] );
		$this->assertSame( 'pending', $steps[1]['handler_configs']['upsert_event']['post_status'] );
		$this->assertFalse( $steps[1]['handler_configs']['upsert_event']['include_images'] );
		$this->assertArrayNotHasKey( 'image_file_path', $this->calls[0]['initial_data'] );

		$stored = ( new Jobs() )->get_job( $result['job_id'] )['engine_data']['flow_config'];
		$this->assertSame( array( 'ai', 'upsert' ), array_column( array_values( $stored ), 'step_type' ) );
	}

	/** A stored flyer adds a leading event_import step and travels with the job. */
	public function test_workflow_with_flyer_is_validator_compliant_and_includes_event_import(): void {
		$flyer  = $this->upload_flyer();
		$result = $this->submit( array( 'flyer' => $flyer ) );

		$this->assertIsArray( $result );
		$this->assertCount( 1, $this->calls );
		$call          = $this->calls[0];
		$stored_path   = $call['initial_data']['image_file_path'];
		$this->files[] = $stored_path;

		$this->assert_valid_workflow( $call['workflow'] );
		$steps = $call['workflow']['steps'];
		$this->assertSame( array( 'event_import', 'ai', 'upsert' ), array_column( $steps, 'step_type' ) );

		$this->assertSame( array( 'event_flyer' ), $steps[0]['handler_slugs'] );
		$this->assertSame( 'DIY Basement Show', $steps[0]['handler_configs']['event_flyer']['title'] );
		$this->assertSame( array( 'upsert_event' ), $steps[2]['handler_slugs'] );
		$this->assertSame( 'pending', $steps[2]['handler_configs']['upsert_event']['post_status'] );
		// A stored flyer flips include_images to true.
		$this->assertTrue( $steps[2]['handler_configs']['upsert_event']['include_images'] );

		$this->assertSame( 'flyer.png', basename( $stored_path ) );
		$this->assertFileEquals( $flyer['tmp_name'], $stored_path );
		$this->assertSame( hash_file( 'sha256', $flyer['tmp_name'] ), $call['initial_data']['submission']['flyer_hash'] );
		$this->assertSame( $stored_path, ( new Jobs() )->get_job( $result['job_id'] )['engine_data']['image_file_path'] );
	}
}
