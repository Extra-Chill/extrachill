<?php
/**
 * Tests for the Events Bot's review of pending public submissions.
 *
 * @package ExtraChillEvents\Tests\Unit\Abilities
 */

use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\Database\Agents\Agents;
use DataMachine\Core\Database\Jobs\Jobs;
use DataMachine\Core\EngineData;
use DataMachineEvents\Core\EventDatesTable;
use DataMachineEvents\Core\Venue_Taxonomy;
use DataMachineEvents\Steps\Upsert\Events\EventTaxonomyAssigner;
use ExtraChillEvents\Abilities\EventSubmissionAbilities;
use ExtraChillEvents\Abilities\EventSubmissionApproval as Approval;
use ExtraChillEvents\Abilities\EventSubmissionAutoReview as Bot;
use ExtraChillEvents\Abilities\EventSubmissionCorrection as Correction;
use ExtraChillEvents\Abilities\SubmissionTrustPolicy as Trust;
use ExtraChillEvents\Tests\Support\EventSubmissionReviewFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventSubmissionReviewFixtures.php';

/** @covers \ExtraChillEvents\Abilities\EventSubmissionAutoReview */
final class EventSubmissionAutoReviewTest extends WP_UnitTestCase {
	use EventSubmissionReviewFixtures {
		set_up as private enter_review;
	}

	private const INFO_URL = 'https://tickets.example.test/ernest-aines';

	/** @var array[] Decisions the bot sent to the pending-action resolver. */
	private array $resolutions = array();
	/** @var array[] Escalations sent to the reviewer. */
	private array $notified = array();
	private string $date;
	private int $bot_id;
	private int $baltimore;
	/** @var int The pre-existing same-named venue the motivating submission was attached to (#2044). */
	private int $athens;
	private int $event_id;

	public function set_up(): void {
		$this->enter_review();
		$this->resolutions = array();
		$this->notified    = array();
		$this->date        = gmdate( 'Y-m-d', strtotime( '+20 days' ) );
		$this->bot_id      = $this->create_events_bot();
		$this->baltimore   = $this->create_venue(
			'Cathedral Street Hall',
			array(
				'address' => '811 Cathedral St',
				'city'    => 'Baltimore',
				'state'   => 'MD',
			)
		);
		$this->athens      = $this->create_venue(
			'Cathedral Street Hall',
			array(
				'city'  => 'Athens',
				'state' => 'GA',
			)
		);
		$this->event_id    = $this->submission( $this->baltimore );
	}

	/** Create a venue term; same-named venues get distinct slugs. */
	private function create_venue( string $name, array $meta ): int {
		$term_id = self::factory()->term->create(
			array(
				'taxonomy' => 'venue',
				'name'     => $name,
				'slug'     => sanitize_title( $name . ' ' . wp_unique_id() ),
			)
		);
		foreach ( $meta + array( 'timezone' => 'America/New_York' ) as $key => $value ) {
			update_term_meta( $term_id, '_venue_' . $key, $value );
		}
		return $term_id;
	}

	/** Post 790345 shape: "Ernest Aines - Live in Baltimore", typed city Baltimore. */
	private function submission( int $venue_id, array $facts = array(), array $attrs = array() ): int {
		$facts   += array(
			'title'     => 'Ernest Aines - Live in Baltimore',
			'performer' => 'Ernest Aines',
			'venue'     => 'Cathedral Street Hall',
			'city'      => 'Baltimore',
			'state'     => '',
			'date'      => $this->date,
			'time'      => '19:00',
			'info_url'  => self::INFO_URL,
		);
		$event_id = $this->create_submission(
			$facts['title'],
			$attrs + array(
				'startDate' => $this->date,
				'startTime' => '19:00:00',
			),
			array( 'venue' => $venue_id ),
			'guest@example.test'
		);
		$this->assertTrue( EventDatesTable::upsert( $event_id, $this->date . ' 19:00:00' ) );
		update_post_meta( $event_id, Bot::FACTS_META, wp_slash( $facts ) );
		$this->assertNotWPError( Approval::stageAction( $event_id ) );
		return $event_id;
	}

	/** Change what the submitter typed. */
	private function change_facts( array $facts ): void {
		update_post_meta( $this->event_id, Bot::FACTS_META, array_merge( get_post_meta( $this->event_id, Bot::FACTS_META, true ), $facts ) );
	}

	/** The bot with its real resolver recorded, and escalations captured instead of emailed. */
	private function bot( ?callable $resolver = null ): Bot {
		if ( ! $resolver ) {
			$this->approvals();
			$resolver = static fn( array $input ) => \AgentsAPI\AI\Approvals\agents_resolve_pending_action( $input );
		}
		return new Bot(
			function ( string $action_id, string $decision, array $payload ) use ( $resolver ) {
				$this->resolutions[] = compact( 'action_id', 'decision', 'payload' );
				return $resolver( compact( 'action_id', 'decision', 'payload' ) );
			},
			function ( int $post_id, array $review ): void {
				$this->notified[] = array( $post_id, $review );
			}
		);
	}

	/** Decide as the bot's own Data Machine job does. */
	private function decide( int $post_id, string $decision, array $checks, string $rationale = 'Evidence gathered.' ) {
		$input = compact( 'post_id', 'decision', 'checks', 'rationale' );
		return $this->as_agent( $this->bot_id, fn() => $this->bot()->decide( $input ) );
	}

	private function review( int $post_id ): array {
		return get_post_meta( $post_id, Bot::REVIEW_META, true );
	}

	private function message( int $post_id ): string {
		return Bot::buildWorkflow( Bot::facts( $post_id ) )['steps'][0]['user_message'];
	}

	public function test_workflow_is_one_ai_step_with_policy_tools_and_submission_facts(): void {
		$workflow = Bot::buildWorkflow( Bot::facts( $this->event_id ) );
		$this->assertCount( 1, $workflow['steps'] );
		$step = $workflow['steps'][0];
		$this->assertSame( 'ai', $step['step_type'] );
		$this->assertSame( Bot::POLICY, $step['system_prompt'] );
		$this->assertSame(
			array( 'web_fetch', 'events_get_event', 'events_get_venue', 'events_get_venue_events', 'events_query_events', 'events_bot_correct_submission', 'events_bot_review_decision' ),
			$step['enabled_tools']
		);
		foreach ( array( 'APPROVE only', 'REJECT only clear junk', 'ESCALATE', 'web_fetch', 'events_bot_review_decision' ) as $policy ) {
			$this->assertStringContainsString( $policy, $step['system_prompt'] );
		}
		foreach ( array( 'post_id: ' . $this->event_id, 'Ernest Aines - Live in Baltimore', 'Performer(s): Ernest Aines', $this->date . ' 19:00:00', self::INFO_URL, 'Submitted city: Baltimore', "Cathedral Street Hall (term_id {$this->baltimore})", 'Baltimore, MD' ) as $fact ) {
			$this->assertStringContainsString( $fact, $step['user_message'] );
		}
	}

	public function test_homepage_and_blocked_sources_prompt_an_event_specific_fallback(): void {
		$primary = 'https://boychoir.example.test/';
		$listing = 'https://box-office.example.test/boychoir-concert';
		$this->change_facts( array( 'info_url' => $primary ) );
		wp_update_post(
			array(
				'ID'           => $this->event_id,
				'post_content' => "<p>$primary $listing</p>",
			)
		);
		update_term_meta( $this->baltimore, '_venue_website', 'https://venue.example.test/calendar' );

		$step = Bot::buildWorkflow( Bot::facts( $this->event_id ) )['steps'][0];
		$this->assertStringContainsString( 'blocked or only a homepage', $step['system_prompt'] );
		$this->assertStringContainsString( 'Venue website (look for the official calendar): https://venue.example.test/calendar', $step['user_message'] );
		$this->assertStringContainsString( 'Other URLs in submission (unverified): ' . $listing, $step['user_message'] );
		$this->assertSame( 1, substr_count( $step['user_message'], $primary ) );

		$refusal = $this->decide( $this->event_id, 'approve', $this->checks( 'pass', array( 'source_date' => array( 'status' => 'unknown' ) ) ) );
		$this->assertSame( 'events_bot_checks_incomplete', $refusal->get_error_code() );
		$this->assertSame( array(), $this->resolutions );
	}

	public function test_resale_ticket_link_must_be_corrected_before_approval(): void {
		$resale         = 'https://shows.ticketsmarter.com/ernest-aines';
		$official       = 'https://www.axs.com/events/ernest-aines';
		$this->event_id = $this->submission( $this->baltimore, array( 'info_url' => $resale ), array( 'ticketUrl' => $resale ) );
		// The intake snapshot can be stale. The Event Details block controls approval.
		$this->change_facts( array( 'info_url' => $official ) );

		$step = Bot::buildWorkflow( Bot::facts( $this->event_id ) )['steps'][0];
		$this->assertStringContainsString( 'Current ticket link is on a resale host: shows.ticketsmarter.com', $step['user_message'] );
		$this->assertStringContainsString( 'official venue, event, artist or official ticket seller page', $step['system_prompt'] );
		$this->assertStringContainsString( 'verify that it matches the artist (or presenter for organizer-only events), date and city', $step['system_prompt'] );
		$this->assertStringContainsString( 'Use events_bot_correct_submission to set ticket_url', $step['system_prompt'] );
		$this->assertStringContainsString( 'escalate and say in the rationale that no matching official page was found', $step['system_prompt'] );

		$refusal = $this->decide( $this->event_id, 'approve', $this->checks() );
		$this->assertWPError( $refusal );
		$this->assertSame( 'events_bot_resale_ticket_url', $refusal->get_error_code() );
		$this->assertStringContainsString( 'shows.ticketsmarter.com', $refusal->get_error_message() );
		$this->assertSame( array(), $this->resolutions );
		$this->assertSame( 'pending', get_post_status( $this->event_id ) );

		$rationale = 'No matching official page was found.';
		$this->assertTrue( $this->decide( $this->event_id, 'escalate', $this->checks(), $rationale )['success'] );
		$this->assertSame( $rationale, $this->review( $this->event_id )['rationale'] );

		$refusal = $this->correct( 'ticket_url', 'https://vividseats.com/ernest-aines' );
		$this->assertWPError( $refusal );
		$this->assertSame( 'events_bot_resale_ticket_url', $refusal->get_error_code() );
		$this->assertSame( array(), Correction::history( $this->event_id ) );
		$this->assertSame( $resale, Bot::facts( $this->event_id )['ticket_url'] );

		$this->change_facts( array( 'info_url' => $resale ) );
		$this->assertSame( array( 'ticket_url' ), $this->correct( 'ticket_url', $official, $official )['corrected_fields'] );
		$this->assertSame( $official, Bot::facts( $this->event_id )['info_url'] );
		$this->assertStringNotContainsString( 'Current ticket link is on a resale host', $this->message( $this->event_id ) );
		$this->assertTrue( $this->decide( $this->event_id, 'approve', $this->checks() )['success'] );
		$this->assertSame( 'publish', get_post_status( $this->event_id ) );
	}

	public function test_missing_ticket_link_does_not_block_approval(): void {
		$this->change_facts( array( 'info_url' => '' ) );
		$this->assertTrue( $this->decide( $this->event_id, 'approve', $this->checks() )['success'] );
	}

	public function test_presenter_must_be_named_in_passing_source_evidence(): void {
		$this->change_facts(
			array(
				'performer' => '',
				'organizer' => 'Rising Frequency',
			)
		);
		$this->assertStringContainsString( 'Organizer: Rising Frequency', $this->message( $this->event_id ) );

		$refusal = $this->decide( $this->event_id, 'approve', $this->checks() );
		$this->assertSame( 'events_bot_presenter_uncorroborated', $refusal->get_error_code() );
		$this->assertSame( array(), $this->resolutions );

		$checks = $this->checks(
			'pass',
			array(
				'source_artist' => array(
					'status' => 'pass',
					'detail' => 'Eventbrite lists Rising Frequency as the presenter.',
				),
			)
		);
		$this->assertTrue( $this->decide( $this->event_id, 'approve', $checks )['success'] );
	}

	public function test_tools_project_data_machine_events_read_abilities_and_decision_ability(): void {
		$tools = apply_filters( 'datamachine_ability_tool_projections', array( 'web_fetch_other' => array( 'ability' => 'x/y' ) ) );
		$this->assertArrayHasKey( 'web_fetch_other', $tools );
		foreach ( Bot::READ_TOOLS + array(
			'events_bot_review_decision'    => Bot::DECISION_ABILITY,
			'events_bot_correct_submission' => Bot::CORRECT_ABILITY,
		) as $tool => $ability ) {
			$this->assertSame( $ability, $tools[ $tool ]['ability'] );
			$this->assertSame( array( 'pipeline' ), $tools[ $tool ]['modes'] );
			// The Data Machine Events release the sandbox mounts (0.78.0) predates get-event; current releases register it.
			if ( 'events_get_event' !== $tool ) {
				$this->assertNotNull( wp_get_ability( $ability ), "$ability must exist." );
			}
		}
		$decide  = wp_get_ability( Bot::DECISION_ABILITY );
		$correct = wp_get_ability( Bot::CORRECT_ABILITY );
		$this->assertSame( array( 'post_id', 'decision', 'rationale', 'checks' ), $decide->get_input_schema()['required'] );
		$this->assertSame( array( 'post_id', 'field', 'value', 'evidence' ), $correct->get_input_schema()['required'] );
		$this->assertFalse( $correct->get_meta()['show_in_rest'] );
	}

	/** @dataProvider bot_abilities */
	public function test_bot_abilities_are_limited_to_the_bot_agent( string $name, array $input ): void {
		$input = array( 'post_id' => $this->event_id ) + $input;
		$other = $this->create_agent( 'other-agent', 'author' );
		$can   = static fn() => true === wp_get_ability( $name )->check_permissions( $input );
		$this->assertFalse( Bot::canDecide() );
		$this->assertFalse( $can() );
		$this->assertTrue( $this->as_agent( $this->bot_id, array( Bot::class, 'canDecide' ) ) );
		$this->assertTrue( $this->as_agent( $this->bot_id, $can ) );
		$this->assertFalse( $this->as_agent( $other, array( Bot::class, 'canDecide' ) ) );
		$this->assertFalse( $this->as_agent( $other, $can ) );
	}

	public static function bot_abilities(): array {
		return array(
			'decision'   => array(
				Bot::DECISION_ABILITY,
				array(
					'decision'  => 'escalate',
					'rationale' => 'Unsure.',
					'checks'    => array( 'not_junk' => array( 'status' => 'pass' ) ),
				),
			),
			'correction' => array(
				Bot::CORRECT_ABILITY,
				array(
					'field'    => 'venue_city',
					'value'    => 'Baltimore',
					'evidence' => 'Listing.',
				),
			),
		);
	}

	public function test_queue_runs_execute_workflow_owned_by_events_bot(): void {
		// Another agent's context is active at queue time (the submission's own job, #2496).
		$other  = $this->create_agent( 'submitting-agent' );
		$queued = $this->as_agent( $other, fn() => array( Bot::queue( $this->event_id ), Bot::queue( $this->event_id ), PermissionHelper::get_acting_agent_id() ) );
		$this->assertSame( array( true, true, $other ), $queued );

		// Data Machine pins job ownership to the scope's acting agent: it must be the reviewer.
		$rows = ( new Jobs() )->get_jobs_for_list_table( array( 'source' => Bot::JOB_SOURCE ) );
		$this->assertCount( 1, $rows, 'Queueing the same review twice must reuse its job.' );
		$job = ( new Jobs() )->get_job( (int) $rows[0]['job_id'] );
		$this->assertSame( $this->bot_id, (int) $job['agent_id'] );
		$this->assertSame( Bot::JOB_SOURCE, $job['source'] );
		$this->assertSame(
			array(
				'post_id'   => $this->event_id,
				'action_id' => get_post_meta( $this->event_id, Approval::ACTION_META, true ),
			),
			$job['engine_data']['events_bot_review']
		);
		$this->assertSame( array( 'ai' ), array_column( array_values( $job['engine_data']['flow_config'] ), 'step_type' ) );
		$this->assertSame( (int) $job['job_id'], (int) get_post_meta( $this->event_id, Bot::JOB_META, true ) );

		$this->assertTrue( Bot::isBotResolver( 'agent:' . $job['agent_id'] ) );
		$this->assertTrue( Bot::isBotResolver( 'system_task:' . $job['agent_id'] ) );
		$this->assertFalse( Bot::isBotResolver( 'agent:' . $other ) );
	}

	/** @dataProvider reviewer_tool_policies */
	public function test_issue_3334_queue_logs_policy_tool_drops_without_blocking_review( array $missing ): void {
		$this->assertTrue(
			( new Agents() )->update_agent(
				$this->bot_id,
				array( 'agent_config' => array( 'tool_policy' => array( 'mode' => 'allow', 'tools' => array_values( array_diff( Bot::enabledTools(), $missing ) ) ) ) )
			)
		);
		$errors = array();
		add_action(
			'datamachine_log',
			static function ( $level, $message, $context ) use ( &$errors ): void {
				if ( 'error' === $level && str_contains( $message, 'Events Bot review agent tool policy' ) ) {
					$errors[] = array( $message, $context );
				}
			},
			10,
			3
		);

		$this->assertTrue( Bot::queue( $this->event_id ) );
		$this->assertGreaterThan( 0, (int) get_post_meta( $this->event_id, Bot::JOB_META, true ) );
		$this->assertCount( $missing ? 1 : 0, $errors );
		if ( $missing ) {
			$this->assertStringContainsString( Bot::CORRECT_TOOL, $errors[0][0] );
			$this->assertSame( $missing, $errors[0][1]['missing_tools'] );
			$this->assertSame( $this->event_id, $errors[0][1]['post_id'] );
		}
	}

	public static function reviewer_tool_policies(): array {
		return array(
			'missing correction tool' => array( array( Bot::CORRECT_TOOL ) ),
			'complete'                => array( array() ),
		);
	}

	public function test_queue_fails_without_agent(): void {
		add_filter( 'extrachill_events_bot_agent', static fn() => array( 'agent_id' => 0 ) );
		Bot::resetAgent();
		$this->assertFalse( Bot::queue( $this->event_id ) );
		$this->assertSame( '', get_post_meta( $this->event_id, Bot::JOB_META, true ) );
	}

	public function test_queue_fails_when_data_machine_refuses_the_workflow(): void {
		$ability  = wp_get_ability( 'datamachine/execute-workflow' );
		$property = new ReflectionProperty( WP_Ability::class, 'execute_callback' );
		$property->setValue(
			$ability,
			static fn() => array(
				'success' => false,
				'error'   => 'Unavailable.',
			)
		);
		$this->assertFalse( Bot::queue( $this->event_id ) );
		$this->assertSame( '', get_post_meta( $this->event_id, Bot::JOB_META, true ) );
	}

	public function test_grant_shape_is_unchanged(): void {
		$this->assertSame(
			array(
				array(
					'types'                   => array( 'system_task', 'agent' ),
					'resolvers'               => array( 'system_task:' . $this->bot_id, 'agent:' . $this->bot_id ),
					'kinds'                   => array( Approval::KIND ),
					'decisions'               => array( 'accepted', 'rejected' ),
					'required_payload_fields' => array( 'rationale', 'checks', 'decision' ),
				),
			),
			Bot::resolverGrants()
		);
	}

	public function test_approve_resolves_pending_action_with_evidence(): void {
		update_post_meta( $this->event_id, Bot::JOB_META, 42 );
		$result = $this->decide( $this->event_id, 'approve', $this->checks() );
		$this->assertTrue( $result['success'] );
		$this->assertSame( 'publish', get_post_status( $this->event_id ) );
		$this->assertSame(
			array(
				'event_type' => 'event_submission_review',
				'event_data' => array(
					'stage'              => 'bot_verdict',
					'post_id'            => $this->event_id,
					'decision'           => 'approve',
					'would_decide'       => 'approve',
					'refusal_code'       => null,
					'non_passing_checks' => array(),
					'agent_slug'         => 'events-bot',
					'review_job_id'      => 42,
				),
			),
			$this->analytics[ count( $this->analytics ) - 1 ]
		);
		$this->assertCount( 1, $this->resolutions );
		$this->assertSame( get_post_meta( $this->event_id, Approval::ACTION_META, true ), $this->resolutions[0]['action_id'] );
		$this->assertSame( 'accepted', $this->resolutions[0]['decision'] );
		$this->assertSame( array( 'rationale', 'checks', 'decision' ), array_keys( $this->resolutions[0]['payload'] ) );
		$this->assertSame( 'approve', $this->review( $this->event_id )['decision'] );
	}

	public function test_synchronous_bot_resolution_matches_the_in_flight_verdict(): void {
		$this->change_facts( array( 'submitted_at' => time() - 30 ) );
		update_post_meta( $this->event_id, Bot::REVIEW_META, array( 'would_decide' => 'reject' ) );
		$this->decide( $this->event_id, 'approve', $this->checks(), 'All checks pass.' );
		$this->assertSame( array( 'resolved', 'bot_verdict' ), array_column( array_column( $this->analytics->getArrayCopy(), 'event_data' ), 'stage' ) );
		$this->assertTrue( $this->telemetry( 'resolved' )[0]['matched_would_decide'] );
		$this->assertNull( Bot::inFlightDecision( $this->event_id ) );
	}

	public function test_resolve_tool_refuses_without_rationale_or_checks(): void {
		foreach ( array( $this->decide( $this->event_id, 'approve', $this->checks(), '' ), $this->decide( $this->event_id, 'approve', array() ) ) as $result ) {
			$this->assertWPError( $result );
			$this->assertSame( 'events_bot_missing_evidence', $result->get_error_code() );
		}
		$this->assertSame( array(), $this->resolutions );
	}

	public function test_kill_switch_off_blocks_bot_accept_and_reject(): void {
		update_option( Bot::ENABLED_OPTION, '0' );
		$approve = $this->decide( $this->event_id, 'approve', $this->checks() );
		$reject  = $this->decide( $this->event_id, 'reject', $this->checks( 'pass', array( 'not_junk' => array( 'status' => 'fail' ) ) ) );
		foreach ( array( $approve, $reject ) as $result ) {
			$this->assertWPError( $result );
			$this->assertSame( 'events_bot_auto_decisions_off', $result->get_error_code() );
		}
		$this->assertSame( array(), $this->resolutions );
		$review = $this->review( $this->event_id );
		$this->assertSame( 'escalate', $review['decision'] );
		$this->assertSame( 'reject', $review['would_decide'] );
		$this->assertStringContainsString( 'Auto-decisions are off', $review['rationale'] );
		$refusal = $this->telemetry( 'bot_verdict' )[1];
		$this->assertSame( 'events_bot_auto_decisions_off', $refusal['refusal_code'] );
		$this->assertSame( 'escalate', $refusal['decision'] );
		$this->assertSame( 'reject', $refusal['would_decide'] );
		$this->assertSame(
			array(
				'check'  => 'not_junk',
				'status' => 'fail',
			),
			$refusal['non_passing_checks'][0]
		);
		$this->assertArrayNotHasKey( 'rationale', $refusal );
		$this->assertTrue( $this->decide( $this->event_id, 'escalate', $this->checks() )['success'] );
		$this->assertSame( 'reject', $this->telemetry( 'bot_verdict' )[2]['would_decide'] );

		// Grant path: the pending-action handler refuses the bot resolver while the switch is off.
		$resolve = fn() => $this->as_agent(
			$this->bot_id,
			fn() => $this->resolve_submission(
				$this->event_id,
				'accepted',
				array(
					'rationale' => 'All good.',
					'checks'    => $this->checks(),
					'decision'  => 'approve',
				)
			)
		);
		$this->assertWPError( $resolve() );
		$this->assertSame( 'pending', get_post_status( $this->event_id ) );
		update_option( Bot::ENABLED_OPTION, '1' );
		$this->assertNotWPError( $resolve() );
		$this->assertSame( 'publish', get_post_status( $this->event_id ) );
	}

	public function test_reject_requires_clear_junk_or_past_date(): void {
		$result = $this->decide( $this->event_id, 'reject', $this->checks() );
		$this->assertSame( 'events_bot_reject_unjustified', $result->get_error_code() );
		$result = $this->decide( $this->event_id, 'reject', $this->checks( 'pass', array( 'future_date' => array( 'status' => 'fail' ) ) ) );
		$this->assertTrue( $result['success'] );
		$this->assertSame( 'rejected', $this->resolutions[0]['decision'] );
		$this->assertSame( 'trash', get_post_status( $this->event_id ) );
	}

	public function test_post_790345_venue_mismatch_is_explicit_and_cannot_be_approved(): void {
		$event_id = $this->submission( $this->athens );
		$html     = (string) file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/events-bot/ernest-aines-790345.html' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local fixture.
		$this->assertStringContainsString( '811 Cathedral St, Baltimore, MD', $html );

		$city = Bot::venueCity( Bot::facts( $event_id ) );
		$this->assertSame( 'mismatch', $city['status'] );
		$this->assertSame( 'MISMATCH: submitted city "Baltimore" but venue term "Cathedral Street Hall" is in Athens, GA.', $city['detail'] );
		$message = $this->message( $event_id );
		$this->assertStringContainsString( 'Venue term city/state: Athens, GA', $message );
		$this->assertStringContainsString( 'Venue city check: MISMATCH', $message );
		$this->assertStringContainsString( self::INFO_URL, $message );

		// Agent claims a venue_city failure: refused as incomplete.
		$result = $this->decide( $event_id, 'approve', $this->checks( 'pass', array( 'venue_city' => array( 'status' => 'fail' ) ) ) );
		$this->assertSame( 'events_bot_checks_incomplete', $result->get_error_code() );
		// Agent wrongly claims every check passed: the server-side venue fact still refuses it.
		$result = $this->decide( $event_id, 'approve', $this->checks() );
		$this->assertSame( 'events_bot_venue_city_mismatch', $result->get_error_code() );
		$this->assertStringContainsString( 'Athens, GA', $result->get_error_message() );
		$this->assertSame( array(), $this->resolutions );
		$this->assertSame( 'escalate', $this->review( $event_id )['decision'] );
	}

	/** Issue #2495: post 869463, Shakedown Citi at Miami Beach Bandshell, submitted with a blank city. */
	public function test_blank_submitted_city_with_venue_city_is_a_match_and_can_be_approved(): void {
		$venue_id = $this->create_venue(
			'Miami Beach Bandshell',
			array(
				'city'  => 'Miami Beach',
				'state' => 'FL',
			)
		);
		$event_id = $this->submission( $venue_id, array( 'city' => '' ) );

		$city = Bot::venueCity( Bot::facts( $event_id ) );
		$this->assertSame( 'match', $city['status'] );
		$this->assertSame( 'No city submitted; venue term "Miami Beach Bandshell" is in Miami Beach, FL (source_city must corroborate).', $city['detail'] );

		$this->assertTrue( $this->decide( $event_id, 'approve', $this->checks() )['success'] );
		$this->assertSame( 'accepted', $this->resolutions[0]['decision'] );
	}

	public function test_blank_submitted_city_and_blank_venue_city_stays_unknown(): void {
		$event_id = $this->submission( $this->create_venue( 'Nowhere Room', array() ), array( 'city' => '' ) );

		$this->assertSame( 'unknown', Bot::venueCity( Bot::facts( $event_id ) )['status'] );
		$result = $this->decide( $event_id, 'approve', $this->checks() );
		$this->assertSame( 'events_bot_venue_city_mismatch', $result->get_error_code() );
		$this->assertSame( array(), $this->resolutions );
	}

	public function test_submitted_city_with_state_suffix_matches_full_state_name(): void {
		$facts = array(
			'venue_name'      => 'Pauhaus',
			'venue_city'      => 'Los Angeles',
			'venue_state'     => 'California',
			'submitted_city'  => 'Los Angeles, CA',
			'submitted_state' => '',
		);
		$this->assertSame( 'match', Bot::venueCity( $facts )['status'] );

		$facts['submitted_city'] = 'Los Angeles, GA';
		$this->assertSame( 'mismatch', Bot::venueCity( $facts )['status'] );

		$facts['submitted_city'] = 'San Diego, CA';
		$this->assertSame( 'mismatch', Bot::venueCity( $facts )['status'] );
	}

	/** @dataProvider venue_places */
	public function test_city_country_and_state_suffixes_are_compared_alike( array $submitted, array $venue, string $status ): void {
		$facts = array( 'venue_name' => 'Fuzz Club' );
		foreach ( compact( 'submitted', 'venue' ) as $side => $place ) {
			$place                         += array( '', '', '' );
			$facts[ $side . '_city' ]    = $place[0];
			$facts[ $side . '_state' ]   = $place[1];
			$facts[ $side . '_country' ] = $place[2];
		}
		$this->assertSame( $status, Bot::venueCity( $facts )['status'] );
	}

	/** Places are city, state, country. Issue #3163. */
	public static function venue_places(): array {
		return array(
			'Athens on both sides'          => array( array( 'Athens, Greece' ), array( 'Athens, Greece' ), 'match' ),
			'Wrocław with a state'          => array( array( 'Wrocław, Poland', 'dolnośląskie' ), array( 'Wrocław, Poland', 'dolnośląskie' ), 'match' ),
			'Warsaw without a state'        => array( array( 'Warsaw, Poland' ), array( 'Warsaw, Poland' ), 'match' ),
			'bare city, unrepaired venue'   => array( array( 'Athens', '', 'Greece' ), array( 'Athens, Greece' ), 'match' ),
			'suffix, repaired venue'        => array( array( 'Athens, Greece' ), array( 'Athens', '', 'GR' ), 'match' ),
			'state suffix on both sides'    => array( array( 'Los Angeles, CA' ), array( 'Los Angeles, California' ), 'match' ),
			'US state suffix, US venue'     => array( array( 'Los Angeles, CA' ), array( 'Los Angeles', '', 'US' ), 'match' ),
			'country code read as a state'  => array( array( 'Berlin, DE' ), array( 'Berlin', '', 'DE' ), 'match' ),
			'region named two ways'         => array( array( 'Kraków, Poland', 'małopolskie' ), array( 'Kraków', 'Lesser Poland', 'PL' ), 'match' ),
			'unlisted country'              => array( array( 'Pristina, Kosovo' ), array( 'Pristina, Kosovo' ), 'match' ),
			'Athens, Georgia by suffix'     => array( array( 'Athens, Greece' ), array( 'Athens, Georgia' ), 'mismatch' ),
			'Athens, Georgia by state'      => array( array( 'Athens, Greece' ), array( 'Athens', 'GA' ), 'mismatch' ),
			'Athens, Georgia by country'    => array( array( 'Athens', '', 'GR' ), array( 'Athens', 'GA', 'US' ), 'mismatch' ),
			'Athens, Georgia was submitted' => array( array( 'Athens, GA' ), array( 'Athens, Greece' ), 'mismatch' ),
			'different city'                => array( array( 'Gliwice, Poland' ), array( 'Warsaw, Poland' ), 'mismatch' ),
			'different city and suffix'     => array( array( 'Gliwice, Poland' ), array( 'Warsaw', '', 'PL' ), 'mismatch' ),
		);
	}

	public function test_international_submission_is_approved_only_in_the_same_country(): void {
		$event = array(
			'title'        => 'Night in Athens',
			'venueCity'    => 'Athens',
			'venueCountry' => 'GR',
		);
		foreach ( array( 'Athens, Greece' => true, 'Athens, Georgia' => false ) as $venue_city => $approved ) {
			$event_id = $this->submission( $this->create_venue( 'Fuzz Club', array( 'city' => $venue_city ) ) );
			delete_post_meta( $event_id, Bot::FACTS_META );
			Bot::captureFacts( $event_id, array( 'event' => $event ) );

			$result = $this->decide( $event_id, 'approve', $this->checks() );
			if ( $approved ) {
				$this->assertTrue( $result['success'] );
			} else {
				$this->assertSame( 'events_bot_venue_city_mismatch', $result->get_error_code() );
				$this->assertStringContainsString( 'submitted city "Athens, GR"', $result->get_error_message() );
			}
		}
	}

	/**
	 * Issue #2493: Pauhaus split across two venue terms with one physical address.
	 *
	 * @return array{int,int,int,int} Submission, its venue, the published Dice import on the other term, that term.
	 */
	private function pauhaus( string $published_title = "New Year's Rave 2027 | Shadowbeats", array $location = array( 'coordinates' => '34.0835860,-118.3148541' ) ): array {
		$location += array(
			'city'     => 'Los Angeles',
			'state'    => 'CA',
			'timezone' => 'America/Los_Angeles',
		);
		$venue_id  = $this->create_venue( 'Pauhaus', array( 'address' => '5239 Melrose Ave' ) + $location );
		$twin_id   = $this->create_venue( 'PAUHAUS', array( 'address' => '5239 Melrose Avenue' ) + $location );
		$event_id  = $this->submission(
			$venue_id,
			array(
				'title'     => "NEW YEAR'S RAVE 2027 | SHADOWBEATS",
				'performer' => 'Shadowbeats',
				'venue'     => 'Pauhaus',
				'city'      => 'Los Angeles',
				'state'     => 'CA',
			)
		);
		return array( $event_id, $venue_id, $this->event_at( $twin_id, $published_title, $this->date ), $twin_id );
	}

	private function event_at( int $venue_id, string $title, string $date, string $status = 'publish' ): int {
		$event_id = $this->create_event(
			array(
				'post_title'  => $title,
				'post_status' => $status,
			),
			'',
			array( 'venue' => $venue_id )
		);
		$this->assertTrue( EventDatesTable::upsert( $event_id, $date . ' 21:00:00' ) );
		return $event_id;
	}

	public function test_colocated_same_day_event_on_another_venue_term_is_listed_and_blocks_approval(): void {
		list( $event_id, $venue_id, $twin_event_id, $twin_id ) = $this->pauhaus();
		$this->event_at( $twin_id, 'Shadowbeats next day', gmdate( 'Y-m-d', strtotime( '+21 days' ) ) );
		$this->event_at( $twin_id, 'Shadowbeats draft', $this->date, 'draft' );

		$facts = Bot::facts( $event_id );
		$this->assertSame( array( $twin_id ), Bot::colocatedVenueIds( $venue_id, Venue_Taxonomy::get_venue_data( $venue_id ) ) );
		$this->assertCount( 1, $facts['colocated'], 'Only same-day published or pending events count.' );
		$this->assertSame( $twin_event_id, $facts['colocated'][0]['post_id'] );
		$this->assertSame( $twin_id, $facts['colocated'][0]['venue_term_id'] );

		$message = $this->message( $event_id );
		$this->assertStringContainsString( 'Same-day events at co-located venue terms', $message );
		$this->assertStringContainsString( "post $twin_event_id \"New Year's Rave 2027 | Shadowbeats\" at PAUHAUS (term_id $twin_id), start {$this->date} 21:00:00, status publish", $message );
		$this->assertStringContainsString( 'co-located venue term', Bot::POLICY );

		$result = $this->decide( $event_id, 'approve', $this->checks() );
		$this->assertWPError( $result );
		$this->assertSame( 'events_bot_colocated_duplicate', $result->get_error_code() );
		$this->assertStringContainsString( 'post ' . $twin_event_id, $result->get_error_message() );
		$this->assertSame( array(), $this->resolutions );
		$this->assertSame( 'escalate', $this->review( $event_id )['decision'] );
	}

	public function test_colocated_venue_matches_by_address_without_coordinates(): void {
		list( , $venue_id, , $twin_id ) = $this->pauhaus( 'Twin', array() );
		$this->assertSame( array( $twin_id ), Bot::colocatedVenueIds( $venue_id, Venue_Taxonomy::get_venue_data( $venue_id ) ) );
	}

	public function test_colocated_venue_matches_a_city_stored_with_its_country(): void {
		$old = $this->create_venue( 'Fuzz Club', array( 'address' => '209 Pireos St', 'city' => 'Athens, Greece' ) );
		$new = $this->create_venue( 'Fuzz', array( 'address' => '209 Pireos Street', 'city' => 'Athens', 'country' => 'GR' ) );
		$this->assertSame( array( $old ), Bot::colocatedVenueIds( $new, Venue_Taxonomy::get_venue_data( $new ) ) );
	}

	public function test_colocated_event_with_different_headliner_is_listed_but_does_not_block(): void {
		list( $event_id ) = $this->pauhaus( 'Matinee Jazz Brunch' );
		$facts            = Bot::facts( $event_id );
		$this->assertCount( 1, $facts['colocated'] );
		$this->assertSame( array(), Bot::colocatedDuplicates( $facts ) );
		$this->assertTrue( $this->decide( $event_id, 'approve', $this->checks() )['success'] );
	}

	public function test_no_colocated_events_is_stated_in_message(): void {
		$this->assertStringContainsString( 'co-located venue terms (same address or coordinates, different term): none found.', $this->message( $this->event_id ) );
	}

	public function test_refused_resolution_is_recorded_as_escalation(): void {
		$refuses = fn() => new WP_Error( 'missing_resolver_evidence', 'Resolver grant requires checks.' );
		$result  = $this->as_agent(
			$this->bot_id,
			fn() => $this->bot( $refuses )->decide(
				array(
					'post_id'   => $this->event_id,
					'decision'  => 'approve',
					'rationale' => 'All good.',
					'checks'    => $this->checks(),
				)
			)
		);
		$this->assertWPError( $result );
		$this->assertStringContainsString( 'grant requires checks', $result->get_error_message() );
		$review = $this->review( $this->event_id );
		$this->assertSame( 'escalate', $review['decision'] );
		$this->assertSame( 'fail', $review['checks']['events_bot_decision']['status'] );
	}

	public function test_resolver_permission_refusal_is_recorded_as_configuration_error(): void {
		// The review job ran as the wrong agent, so it has no grant.
		$result = $this->as_agent(
			$this->create_agent( 'wrong-agent' ),
			fn() => $this->bot()->decide(
				array(
					'post_id'   => $this->event_id,
					'decision'  => 'approve',
					'rationale' => 'All good.',
					'checks'    => $this->checks(),
				)
			)
		);
		$this->assertWPError( $result );
		$this->assertSame( 'events_bot_resolver_not_granted', $result->get_error_code() );
		$review = $this->review( $this->event_id );
		$this->assertSame( 'escalate', $review['decision'] );
		$this->assertStringContainsString( 'Configuration error', $review['checks']['events_bot_decision']['detail'] );
		$this->assertStringContainsString( 'agent:' . $this->bot_id, $review['checks']['events_bot_decision']['detail'] );
		$this->assertStringNotContainsString( 'Resolution was refused', $review['rationale'] );
	}

	public function test_escalation_sends_reviewer_email_with_agent_notes(): void {
		$checks = $this->checks(
			'pass',
			array(
				'source_city' => array(
					'status' => 'fail',
					'detail' => 'Page says Baltimore.',
				),
			)
		);
		$this->decide( $this->event_id, 'escalate', $checks, 'Venue looks wrong.' );
		$this->assertTrue( $this->bot()->escalateIfUnresolved( $this->event_id, 'completed' ) );
		$this->assertCount( 1, $this->notified );
		$this->assertSame( 'Venue looks wrong.', $this->notified[0][1]['rationale'] );
		$this->assertSame( 'fail', $this->notified[0][1]['checks']['source_city']['status'] );
	}

	public function test_failed_or_silent_job_sends_reviewer_email(): void {
		$this->assertTrue( $this->bot()->escalateIfUnresolved( $this->event_id, 'failed' ) );
		$this->assertStringContainsString( 'failed', $this->notified[0][1]['rationale'] );
		$this->assertSame( 'fail', $this->notified[0][1]['checks']['events_bot_job']['status'] );

		// Approved by the bot but still pending (apply failed): still escalates.
		update_post_meta(
			$this->event_id,
			Bot::REVIEW_META,
			array(
				'decision'  => 'approve',
				'rationale' => 'Looked fine.',
				'checks'    => $this->checks(),
			)
		);
		$this->assertTrue( $this->bot()->escalateIfUnresolved( $this->event_id, 'completed' ) );
		$this->assertSame( 'escalate', $this->notified[1][1]['decision'] );

		// Resolved (published or trashed): no email.
		wp_publish_post( $this->event_id );
		$this->assertFalse( $this->bot()->escalateIfUnresolved( $this->event_id, 'completed' ) );
		$this->assertCount( 2, $this->notified );
	}

	public function test_job_complete_hook_only_handles_review_jobs(): void {
		$jobs  = new Jobs();
		$other = $jobs->create_job(
			array(
				'pipeline_id' => 'direct',
				'flow_id'     => 'direct',
				'source'      => 'event_submission',
			)
		);
		$jobs->store_engine_data( $other, array( 'events_bot_review' => array( 'post_id' => $this->event_id ) ) );
		$this->assertTrue( $jobs->complete_job( $other, 'failed' ) );
		$this->assertSame( array(), $this->emails );

		// A failed review job reaches the team, or the reviewer email without a channel.
		$this->assertTrue( Bot::queue( $this->event_id ) );
		$job_id = (int) get_post_meta( $this->event_id, Bot::JOB_META, true );
		$this->assertTrue( $jobs->complete_job( $job_id, 'failed' ) );
		$this->assertSame( array( 'event-submission' ), array_column( $this->team_notices(), 'kind' ) );
		$this->deliver_team_notices();
		$this->assertCount( 1, $this->emails );
		$this->assertSame( array( get_option( 'admin_email' ) ), (array) $this->emails[0]['to'] );
		$verdicts = $this->telemetry( 'bot_verdict' );
		$this->assertCount( 1, $verdicts );
		$this->assertSame( 'events_bot_job_no_verdict', $verdicts[0]['refusal_code'] );
		$this->assertSame( 'escalate', $verdicts[0]['decision'] );
		$this->assertSame( $job_id, $verdicts[0]['review_job_id'] );
	}

	public function test_digest_leaves_out_bot_decisions(): void {
		update_site_option( 'extrachill_team_event_submissions_conversation', 'standing' );
		$waiting = $this->submission( $this->athens, array( 'title' => 'Still waiting' ) );
		$this->assertNotWPError( $this->decide( $this->event_id, 'approve', $this->checks(), 'Corroborated.' ) );
		$digest = new \ExtraChillEvents\Abilities\PendingEventSubmissionsAbility();

		$this->assertSame( 1, $digest->sendDigest()['count'] );
		$notices = array_values( $this->team_notices() );
		$this->assertCount( 1, $notices );
		$this->assertStringContainsString( "#{$waiting}:", $notices[0]['agent_message'] );
		foreach ( array( $notices[0]['agent_message'], $notices[0]['notice_message'], $notices[0]['email']['message'] ) as $text ) {
			$this->assertStringNotContainsString( 'Corroborated.', $text );
			$this->assertStringNotContainsString( 'post=' . $this->event_id . '&', html_entity_decode( $text ) );
		}

		// With only a bot decision left, there is nothing for anyone to do.
		wp_trash_post( $waiting );
		$emails = count( $this->emails );
		$this->assertSame(
			array(
				'sent'  => false,
				'count' => 0,
			),
			$digest->sendDigest()
		);
		$this->assertCount( 1, $this->team_notices() );
		$this->assertCount( $emails, $this->emails );
	}

	public function test_unprocessed_review_wakes_the_agent_in_the_standing_conversation(): void {
		update_site_option( 'extrachill_team_event_submissions_conversation', 'standing' );
		$this->assertTrue( Bot::queue( $this->event_id ) );
		$this->assertTrue( ( new Jobs() )->complete_job( (int) get_post_meta( $this->event_id, Bot::JOB_META, true ), 'failed' ) );

		$notices = array_values( $this->team_notices() );
		$this->assertCount( 1, $notices );
		$this->assertSame( 'event-submission', $notices[0]['kind'] );
		$this->assertSame( 'standing', $notices[0]['conversation_id'] );
		$this->assertStringContainsString( 'without a decision', $notices[0]['agent_message'] );
	}

	public function test_no_grant_without_configured_bot(): void {
		add_filter( 'extrachill_events_bot_agent', static fn() => array( 'agent_id' => 0 ) );
		Bot::resetAgent();
		$this->assertSame( array(), Bot::resolverGrants() );
		$this->assertFalse( Bot::isBotResolver( 'system_task:0' ) );
		update_option( Bot::AGENT_OPTION, 'custom-bot' );
		$this->assertSame( 'custom-bot', Bot::agentSlug() );
	}

	private function correct( string $field, string $value, string $evidence = 'Official listing: Cathedral Street Hall, Baltimore, MD.' ) {
		return $this->as_agent( $this->bot_id, fn() => $this->correct_as_current_user( $field, $value, $evidence ) );
	}

	private function correct_as_current_user( string $field, string $value, string $evidence ) {
		return Correction::apply( compact( 'field', 'value', 'evidence' ) + array( 'post_id' => $this->event_id ) );
	}

	public function test_issue_3334_bot_can_fill_blank_city_on_new_venue_and_approve(): void {
		add_filter( 'query', array( $this, 'hide_test_transaction' ) );
		$name           = 'Issue 3334 New Venue';
		$this->event_id = $this->submission( $this->baltimore, array( 'venue' => $name, 'city' => '', 'state' => 'TN' ) );
		$reflection    = new ReflectionClass( EventSubmissionAbilities::class );
		$ability       = $reflection->newInstanceWithoutConstructor();
		$submission    = $reflection->getMethod( 'splitTypedVenueLocation' )->invoke( $ability, array( 'venue_name' => $name, 'event_city' => 'Tennessee' ) );
		$engine        = $reflection->getMethod( 'buildVenueSourceEvidence' )->invoke( $ability, $submission );
		$assigner      = ( new ReflectionClass( EventTaxonomyAssigner::class ) )->newInstanceWithoutConstructor();
		$engine         = new EngineData( $engine );
		$resolution     = $assigner->resolveVenue( array(), $engine );
		$result         = $assigner->processVenue( $this->event_id, array(), $engine, array(), $resolution );
		$venue_id       = $resolution['term_id'];

		$this->assertTrue( $result['success'] );
		$this->assertGreaterThan( 0, $venue_id );
		$this->assertSame( 'TN', get_term_meta( $venue_id, '_venue_state', true ) );
		$this->assertSame( '', get_term_meta( $venue_id, '_venue_city', true ) );
		$this->assertSame( 'unknown', Bot::venueCity( Bot::facts( $this->event_id ) )['status'] );

		$corrected = $this->as_agent(
			$this->bot_id,
			fn() => wp_get_ability( Bot::CORRECT_ABILITY )->execute( array( 'post_id' => $this->event_id, 'field' => 'venue_city', 'value' => 'Nashville', 'evidence' => 'Official listing: Issue 3334 New Venue, Nashville, TN.' ) )
		);
		$this->assertNotWPError( $corrected );
		$this->assertSame( array( 'venue_city' ), $corrected['corrected_fields'] );
		$this->assertSame( 'Nashville', get_term_meta( $venue_id, '_venue_city', true ) );
		$this->assertSame( 'match', Bot::venueCity( Bot::facts( $this->event_id ) )['status'] );
		$this->assertTrue( $this->decide( $this->event_id, 'approve', $this->checks() )['success'] );
	}

	public function test_venue_corrections_are_applied_before_approval_and_audited(): void {
		update_term_meta( $this->baltimore, '_venue_city', '811 Cathedral St' );
		update_term_meta( $this->baltimore, '_venue_state', '' );
		$this->change_facts( array( 'city' => '811 Cathedral St' ) );
		foreach ( array(
			'venue_city'    => 'Baltimore',
			'venue_state'   => 'MD',
			'venue_address' => '815 Cathedral St',
		) as $field => $value ) {
			$this->assertSame( array( $field ), $this->correct( $field, $value, '815 Cathedral St, Baltimore, MD' )['corrected_fields'] );
		}
		$this->assertSame( '815 Cathedral St', Bot::facts( $this->event_id )['venue_address'] );
		$this->assertSame( 'MD', Bot::facts( $this->event_id )['venue_state'] );
		$this->assertTrue( $this->decide( $this->event_id, 'approve', $this->checks() )['success'] );
		$corrections = $this->review( $this->event_id )['corrections'];
		$this->assertSame( array( 'venue_city', 'venue_state', 'venue_address' ), array_column( $corrections, 'field' ) );
		$this->assertSame( '811 Cathedral St', $corrections[0]['old_value'] );
		$this->assertSame( 'Baltimore', $corrections[0]['new_value'] );
		$this->assertSame( '815 Cathedral St, Baltimore, MD', $corrections[0]['evidence'] );
		$this->assertGreaterThan( 0, $corrections[0]['time'] );
	}

	public function test_ticket_and_organizer_corrections_update_the_canonical_block(): void {
		// A Data Machine manager may correct submissions too.
		wp_set_current_user( $this->create_user( 'administrator' ) );
		$other          = $this->create_term( 'artist', 'Other Act' );
		$this->event_id = $this->submission(
			$this->create_venue( 'Second Hall', array( 'city' => 'Baltimore' ) ),
			array(),
			array(
				'performer' => 'Ernest Aines',
				'ticketUrl' => 'https://example.test/old',
			)
		);
		wp_set_object_terms( $this->event_id, array( $this->create_term( 'artist', 'Ernest Aines' ), $other ), 'artist' );

		$this->assertSame( 'events_bot_performer_not_organizer', $this->correct_as_current_user( 'performer', 'Other Act', 'Listing.' )->get_error_code() );
		$ticket = 'https://example.test/tickets?ref=S%26B';
		$this->assertSame( array( 'ticket_url' ), $this->correct_as_current_user( 'ticket_url', $ticket, $ticket )['corrected_fields'] );
		$this->assertSame( array( 'performer', 'artist_terms', 'organizer' ), $this->correct_as_current_user( 'performer', 'Ernest Aines', 'Presented by Ernest Aines' )['corrected_fields'] );
		$attrs = parse_blocks( get_post( $this->event_id )->post_content )[0]['attrs'];
		$this->assertSame( $ticket, $attrs['ticketUrl'] );
		$this->assertSame( '', $attrs['performer'] );
		$this->assertSame( 'Ernest Aines', $attrs['organizer'] );
		$this->assertSame( array( $other ), wp_get_object_terms( $this->event_id, 'artist', array( 'fields' => 'ids' ) ) );
		$this->assertSame( 'events_bot_presenter_uncorroborated', $this->decide( $this->event_id, 'approve', $this->checks() )->get_error_code() );
	}

	public function test_correction_permissions_and_bounds(): void {
		$this->assertSame( 'events_bot_correction_forbidden', $this->correct_as_current_user( 'venue_city', 'Baltimore', 'Listing.' )->get_error_code() );
		$this->assertSame( 'events_bot_invalid_correction_field', $this->correct( 'title', 'New title' )->get_error_code() );
		$this->assertSame( 'events_bot_missing_correction_evidence', $this->correct( 'venue_city', 'Baltimore', '' )->get_error_code() );
		$this->assertSame( 'events_bot_invalid_ticket_url', $this->correct( 'ticket_url', 'javascript:alert(1)' )->get_error_code() );
		wp_publish_post( $this->event_id );
		$this->assertSame( 'events_bot_not_pending', $this->correct( 'venue_city', 'Baltimore' )->get_error_code() );
		$this->assertSame( array(), Correction::history( $this->event_id ) );
	}

	public function test_shared_venue_is_not_changed_and_requires_escalation(): void {
		$this->submission( $this->baltimore );
		$this->assertSame( 'events_bot_shared_venue', $this->correct( 'venue_city', 'Annapolis' )->get_error_code() );
		$this->assertSame( 'Baltimore', get_term_meta( $this->baltimore, '_venue_city', true ) );
		$this->assertSame( 'events_bot_correction_requires_escalation', $this->decide( $this->event_id, 'approve', $this->checks() )->get_error_code() );
		$this->assertSame( 'escalate', $this->review( $this->event_id )['decision'] );
		$this->assertSame( array(), $this->resolutions );
	}

	/** @return int[] Published earlier submissions from the same email. */
	private function repeat_history( int $approvals ): array {
		$ids = array();
		while ( count( $ids ) < $approvals ) {
			$id = $this->submission( $this->athens );
			wp_publish_post( $id );
			$ids[] = $id;
		}
		return $ids;
	}

	private function unreadable_checks(): array {
		return $this->checks(
			'pass',
			array(
				'source_date' => array(
					'status' => 'unknown',
					'reason' => 'source_unreadable',
					'detail' => 'Ticket page denied access; no readable alternate listing.',
				),
			)
		);
	}

	private function assert_not_trusted(): void {
		$this->assertSame( 'events_bot_checks_incomplete', $this->decide( $this->event_id, 'approve', $this->unreadable_checks() )->get_error_code() );
	}

	public function test_repeat_trust_is_off_by_default(): void {
		$this->repeat_history( 3 );
		$this->assert_not_trusted();
	}

	public function test_repeat_trust_requires_enough_approved_submissions_from_the_same_email(): void {
		update_site_option(
			Trust::REPEAT_OPTION,
			array(
				'enabled'           => true,
				'minimum_approvals' => 4,
			)
		);
		$history = $this->repeat_history( 6 );
		update_post_meta( $history[3], '_datamachine_submitter_email', 'other@example.test' );
		update_post_meta( $history[4], '_datamachine_event_source', 'venue_import' );
		wp_update_post(
			array(
				'ID'          => $history[5],
				'post_status' => 'pending',
			)
		);
		$this->assert_not_trusted();
	}

	public function test_repeat_trust_refuses_a_submitter_with_prior_rejection(): void {
		update_site_option( Trust::REPEAT_OPTION, array( 'enabled' => true ) );
		$rejected = $this->repeat_history( 4 )[3];
		wp_trash_post( $rejected );
		$this->assert_not_trusted();
		Trust::recordRejection( $rejected );
		wp_delete_post( $rejected, true );
		$this->assert_not_trusted();
	}

	public function test_eligible_repeat_submitter_can_only_waive_unreadable_source_checks(): void {
		update_site_option( Trust::REPEAT_OPTION, array( 'enabled' => true ) );
		$this->repeat_history( 3 );
		$checks = $this->unreadable_checks();
		foreach ( array(
			'source_city'   => array( 'status' => 'fail' ),
			'source_artist' => array( 'status' => 'unknown' ),
			'not_duplicate' => $checks['source_date'],
		) as $name => $check ) {
			$this->assertSame( 'events_bot_checks_incomplete', $this->decide( $this->event_id, 'approve', array_merge( $checks, array( $name => $check ) ) )->get_error_code() );
		}
		$this->assertTrue( $this->decide( $this->event_id, 'approve', $checks )['success'] );
	}

	public function test_resale_ticket_link_blocks_even_a_trusted_repeat_submitter(): void {
		update_site_option( Trust::REPEAT_OPTION, array( 'enabled' => true ) );
		$this->repeat_history( 3 );
		$event_id = $this->submission( $this->baltimore, array(), array( 'ticketUrl' => 'https://stubhub.com/ernest-aines' ) );
		$this->assertTrue( Trust::trustsRepeatSubmitter( $event_id ) );
		$refusal = $this->decide( $event_id, 'approve', $this->unreadable_checks() );
		$this->assertWPError( $refusal );
		$this->assertSame( 'events_bot_resale_ticket_url', $refusal->get_error_code() );
		$this->assertStringContainsString( 'stubhub.com', $refusal->get_error_message() );
		$this->assertSame( array(), $this->resolutions );
	}

	public function test_non_pending_posts_are_left_alone(): void {
		wp_publish_post( $this->event_id );
		$this->assertSame( 'events_bot_not_pending', $this->decide( $this->event_id, 'approve', $this->checks() )->get_error_code() );
		$this->assertSame( array(), $this->resolutions );
	}
}
