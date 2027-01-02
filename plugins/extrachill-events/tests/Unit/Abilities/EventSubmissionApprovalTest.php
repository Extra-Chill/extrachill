<?php
/**
 * Tests for reviewing persisted public submissions through pending actions.
 *
 * @package ExtraChillEvents\Tests\Unit\Abilities
 */

use AgentsAPI\AI\Approvals\WP_Agent_Approval_Decision as Decision;
use AgentsAPI\AI\Approvals\WP_Agent_Default_Pending_Action_Resolver as Resolver;
use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action as Action;
use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action_Receipt as Receipt;
use AgentsAPI\AI\Approvals\WP_Agent_Resolution_Actor as Actor;
use AgentsAPI\AI\Approvals\WP_Agent_Table_Pending_Action_Store as Store;
use AgentsAPI\AI\WP_Agent_Execution_Principal as Principal;
use ExtraChillEvents\Abilities\EventSubmissionApproval as Review;
use ExtraChillEvents\Abilities\EventSubmissionAutoReview as Bot;
use ExtraChillEvents\Abilities\EventSubmissionReviewReportAbility as Report;
use ExtraChillEvents\Abilities\EventSubmissionReviewTelemetry as Telemetry;
use ExtraChillEvents\Tests\Support\EventSubmissionReviewFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventSubmissionReviewFixtures.php';

/** @covers \ExtraChillEvents\Abilities\EventSubmissionApproval */
final class EventSubmissionApprovalTest extends WP_UnitTestCase {
	use EventSubmissionReviewFixtures {
		set_up as private enter_review;
		wpSetUpBeforeClass as private install_review_tables;
	}

	private int $event_id;
	private string $date;
	/** @var int[] */
	private array $artists;

	public static function wpSetUpBeforeClass(): void {
		self::install_review_tables();
		// The email hold records server analytics even when run in isolation.
		require_once WP_PLUGIN_DIR . '/extrachill-analytics/inc/core/event-types.php';
		require_once WP_PLUGIN_DIR . '/extrachill-analytics/inc/database/events-db.php';
		require_once WP_PLUGIN_DIR . '/extrachill-analytics/inc/core/events.php';
		extrachill_analytics_events_create_table();
	}

	public function set_up(): void {
		$this->enter_review();
		$venue_id = $this->create_term( 'venue', 'Test Venue' );
		update_term_meta( $venue_id, '_venue_timezone', 'America/New_York' );
		$this->date     = gmdate( 'Y-m-d', strtotime( '+20 days' ) );
		$this->artists  = array( $this->create_term( 'artist', 'First Act' ), $this->create_term( 'artist', 'Second Act' ) );
		$this->event_id = $this->create_submission(
			'A & B',
			$this->attrs(),
			array(
				'venue'  => $venue_id,
				'artist' => $this->artists,
			)
		);
	}

	/** Event Details attributes, optionally with another performer. */
	private function attrs( string $performer = 'Original Lineup' ): array {
		return array(
			'startDate' => $this->date,
			'startTime' => '19:00:00',
			'performer' => $performer,
		);
	}

	/** Log in a reviewer and record every status change of the submitted event. */
	private function review_as( string $role ): ArrayObject {
		$changes = new ArrayObject();
		wp_set_current_user( $this->create_user( $role ) );
		add_action(
			'transition_post_status',
			function ( $new_status, $old_status, $post ) use ( $changes ): void {
				if ( $this->event_id === $post->ID ) {
					$changes->append( array( $old_status, $new_status, count( $this->telemetry( 'resolved' ) ) ) );
				}
			},
			10,
			3
		);
		return $changes;
	}

	public function test_stages_after_persistence_and_sends_one_actionable_email(): void {
		add_filter( 'extrachill_pending_event_submissions_recipient', static fn() => 'founder@example.test' );
		$this->finish_upsert( $this->event_id );
		$this->finish_upsert( $this->event_id );
		$this->assertCount( 1, $this->team_notices() );
		$this->assertSame( array(), $this->emails, 'The email is only the fallback.' );
		$this->deliver_team_notices();

		$actions = $this->staged_actions();
		$this->assertCount( 1, $actions );
		$this->assertSame( get_post_meta( $this->event_id, Review::ACTION_META, true ), $actions[0]->get_action_id() );
		$this->assertSame( array( 'post_id' => $this->event_id ), $actions[0]->get_apply_input() );
		$this->assertSame( WEEK_IN_SECONDS, strtotime( $actions[0]->get_expires_at() ) - strtotime( $actions[0]->get_created_at() ) );
		$this->assertSame( array(), $actions[0]->get_metadata()['datamachine']['resolver_grants'] );
		$this->assertNull( $actions[0]->get_agent() );

		$this->assertCount( 1, $this->analytics );
		$this->assertSame( 'events_bot_not_queued', $this->analytics[0]['event_data']['refusal_code'] );
		$this->assertCount( 1, $this->emails );
		$this->assertSame( array( 'founder@example.test' ), (array) $this->emails[0]['to'] );
		$body = $this->emails[0]['message'];
		foreach ( array( 'A &amp; B', 'Date: ' . $this->date . ' 19:00:00', 'Test Venue', 'fan@example.test', 'View event', 'Edit event', '>Approve<', '>Reject<', 'Links expire ' . gmdate( 'Y-m-d', strtotime( $actions[0]->get_expires_at() ) ) ) as $text ) {
			$this->assertStringContainsString( $text, $body );
		}
		$this->assertStringContainsString( esc_url( admin_url( 'edit.php?post_status=pending&post_type=data_machine_events' ) ), $body );
	}

	public function test_only_successful_pending_public_submissions_are_staged(): void {
		$published = $this->create_submission( 'Published', $this->attrs() );
		wp_publish_post( $published );
		$this->finish_upsert( $published );

		$imported = $this->create_submission( 'Imported', $this->attrs() );
		delete_post_meta( $imported, '_datamachine_submitter_email' );
		$this->finish_upsert( $imported );

		$this->finish_upsert( $this->event_id, array(), new WP_Error( 'failed', 'Failed' ) );
		$this->assertCount( 0, $this->staged_actions() );
	}

	public function test_approval_publishes_through_normal_transition(): void {
		$changes = $this->review_as( 'administrator' );
		$this->finish_upsert( $this->event_id );

		$result = $this->resolve_as_person( $this->event_id, 'accepted' );

		$this->assertNotWPError( $result );
		$this->assertSame( 'publish', get_post_status( $this->event_id ) );
		$this->assertSame( array( array( 'pending', 'publish', 0 ) ), $changes->getArrayCopy() );
	}

	public function test_approval_is_a_noop_once_the_event_was_published_by_hand(): void {
		$changes = $this->review_as( 'administrator' );
		$this->finish_upsert( $this->event_id );
		wp_publish_post( $this->event_id );

		$this->assertNotWPError( $this->resolve_as_person( $this->event_id, 'accepted' ) );

		$this->assertTrue( $this->staged_actions()[0]->get_resolution_result()['noop'] );
		$this->assertCount( 1, $changes );
		$this->assertSame( array(), $this->telemetry( 'resolved' ) );
	}

	public function test_committed_approval_records_only_corrected_field_names(): void {
		$changes = $this->review_as( 'administrator' );
		$this->finish_upsert( $this->event_id, array( 'title' => 'Original form title' ) );
		wp_update_post(
			array(
				'ID'           => $this->event_id,
				'post_title'   => 'Corrected title',
				'post_content' => wp_slash( $this->event_details( $this->attrs( 'Corrected Lineup' ) ) ),
			)
		);
		wp_set_object_terms( $this->event_id, array_reverse( $this->artists ), 'artist' );
		$this->finish_upsert( $this->event_id, array( 'title' => 'Repeat upsert' ) );
		update_post_meta( $this->event_id, Bot::REVIEW_META, array( 'would_decide' => 'reject' ) );

		$this->assertNotWPError( $this->resolve_as_person( $this->event_id, 'accepted' ) );

		$this->assertSame( array( 'pending', 'publish', 0 ), $changes[ count( $changes ) - 1 ], 'Telemetry must wait until the approval is committed.' );
		$resolved = $this->telemetry( 'resolved' );
		$this->assertCount( 1, $resolved );
		$this->assertSame( 'event_submission_review', $this->analytics[ count( $this->analytics ) - 1 ]['event_type'] );
		$this->assertSame( 'accepted', $resolved[0]['decision'] );
		$this->assertSame( 'human', $resolved[0]['resolver_type'] );
		$this->assertSame( get_current_user_id(), $resolved[0]['resolver_user_id'] );
		$this->assertFalse( $resolved[0]['matched_would_decide'] );
		$this->assertSame( array( 'performer', 'title' ), $resolved[0]['corrected_fields'] );
		$this->assertGreaterThanOrEqual( 0, $resolved[0]['seconds_to_resolution'] );
	}

	public function test_corrected_field_diff_ignores_unknown_and_non_reportable_fields(): void {
		$baseline = array(
			'venue_name'    => 'Old venue',
			'venue_address' => '',
			'venue_city'    => 'Original City',
			'venue_state'   => 'SC',
			'artist_terms'  => array( 1 ),
			'date'          => '2030-01-01',
			'time'          => '19:00:00',
			'ticket_url'    => 'https://example.test/old',
			'other'         => 'Not reportable',
		);
		$resolved = array(
			'venue_name'    => 'New venue',
			'venue_address' => 'New address',
			'venue_city'    => 'New City',
			'venue_state'   => 'NC',
			'artist_terms'  => array( 1, 2 ),
			'date'          => '2030-01-02',
			'time'          => '20:00:00',
			'ticket_url'    => '',
			'performer'     => 'Not captured',
			'other'         => 'Not reported',
		);
		$this->assertSame( array( 'venue_name', 'venue_address', 'venue_city', 'venue_state', 'artist_terms', 'date', 'time', 'ticket_url' ), Telemetry::correctedFields( $baseline, $resolved ) );
		$this->assertSame( array(), Telemetry::correctedFields( array(), $resolved ) );
	}

	public function test_report_aggregates_verdicts_and_resolutions_by_stage(): void {
		$refusal = array(
			'stage'              => 'bot_verdict',
			'decision'           => 'escalate',
			'refusal_code'       => 'events_bot_checks_incomplete',
			'non_passing_checks' => array( array( 'check' => 'source_city', 'status' => 'unknown' ) ),
		);
		$report = Report::aggregate(
			array(
				$refusal,
				$refusal,
				array( 'stage' => 'bot_verdict', 'decision' => 'reject', 'non_passing_checks' => array( array( 'check' => 'source_city', 'status' => 'fail' ) ) ),
				array( 'stage' => 'resolved', 'decision' => 'rejected', 'resolver_type' => 'bot', 'matched_would_decide' => true, 'seconds_to_resolution' => 4 ),
				array( 'stage' => 'resolved', 'decision' => 'accepted', 'resolver_type' => 'human', 'matched_would_decide' => true, 'seconds_to_resolution' => 21, 'corrected_fields' => array( 'venue_city', 'artist_terms' ) ),
				array( 'stage' => 'resolved', 'decision' => 'rejected', 'resolver_type' => 'human', 'matched_would_decide' => false, 'seconds_to_resolution' => 10, 'corrected_fields' => array( 'title' ) ),
				array( 'stage' => 'resolved', 'decision' => 'accepted', 'resolver_type' => 'human', 'matched_would_decide' => null, 'seconds_to_resolution' => 41, 'corrected_fields' => array( 'venue_city' ) ),
			)
		);
		$this->assertSame( array( 'approve' => 0, 'reject' => 1, 'escalate' => 2 ), $report['bot_decisions'] );
		$this->assertSame( 4, $report['resolutions'] );
		$this->assertSame( 0.25, $report['autonomous_resolution_rate'] );
		$this->assertSame( 0.5, $report['human_agreement_rate'] );
		$this->assertSame( array( 'source_city:unknown' => 2, 'source_city:fail' => 1 ), $report['top_non_passing_checks'] );
		$this->assertSame( array( 'events_bot_checks_incomplete' => 2 ), $report['top_refusal_codes'] );
		$this->assertSame( array( 'venue_city' => 2, 'artist_terms' => 1 ), $report['top_corrected_fields'] );
		$this->assertSame( 15.5, $report['median_seconds_to_resolution'] );
		$empty = Report::aggregate( array() );
		$this->assertNull( $empty['human_agreement_rate'] );
		$this->assertNull( $empty['autonomous_resolution_rate'] );
		$this->assertNull( $empty['median_seconds_to_resolution'] );
	}

	/** Decide an action raised by a visitor, in the Agents API store and with its resolver. */
	private function decide( string $decision, Actor $actor ) {
		$store = new Store();
		if ( null === $store->get( 'submission', true ) ) {
			$this->assertTrue( $store->store( $this->action() ) );
		}
		return ( new Resolver( $store ) )->resolve_pending_action( 'submission', Decision::from_string( $decision ), $actor );
	}

	/** A pending review of the submitted event. */
	private function action(): Action {
		return Action::from_array(
			array(
				'action_id'   => 'submission',
				'kind'        => Review::KIND,
				'summary'     => 'Review an event.',
				'preview'     => array(),
				'apply_input' => array( 'post_id' => $this->event_id ),
				'creator'     => 'user:0',
				'status'      => 'pending',
				'created_at'  => gmdate( 'c' ),
				'expires_at'  => gmdate( 'c', time() + HOUR_IN_SECONDS ),
			)
		);
	}

	/** A signed-in person. */
	private function person( int $user_id ): Actor {
		wp_set_current_user( $user_id );
		return Actor::from_principal( Principal::user_session( $user_id, Actor::WORDPRESS_USER_AGENT_ID ) );
	}

	public function test_accepting_publishes_once(): void {
		$reviewer = $this->person( $this->create_user( 'administrator' ) );

		$this->assertSame( 'publish', $this->decide( 'accepted', $reviewer )['status'] );
		$this->assertSame( 'publish', get_post_status( $this->event_id ) );
		$this->assertCount( 1, $this->telemetry( 'resolved' ) );

		wp_update_post(
			array(
				'ID'          => $this->event_id,
				'post_status' => 'pending',
			)
		);
		$this->assertSame( 'agents_pending_action_already_resolved', $this->decide( 'accepted', $reviewer )->get_error_code() );
		$this->assertSame( 'pending', get_post_status( $this->event_id ) );
	}

	public function test_rejecting_trashes_without_publishing(): void {
		$changes = $this->review_as( 'administrator' );
		$this->assertNotWPError( $this->decide( 'rejected', $this->person( get_current_user_id() ) ) );
		$this->assertSame( 'trash', get_post_status( $this->event_id ) );
		$this->assertSame( array( array( 'pending', 'trash', 0 ) ), $changes->getArrayCopy() );
	}

	public function test_approval_that_fails_to_apply_is_not_treated_as_accepted(): void {
		$reviewer = $this->person( $this->create_user( 'administrator' ) );
		add_filter( 'wp_insert_post_empty_content', '__return_true' );
		$this->assertWPError( $this->decide( 'accepted', $reviewer ) );
		$this->assertSame( 'failed', ( new Store() )->get( 'submission', true )->get_status() );
		$this->assertSame( 'pending', get_post_status( $this->event_id ) );
		$this->assertSame( array(), $this->telemetry( 'resolved' ) );
	}

	public function test_receipt_publishes_only_the_approved_event_once(): void {
		$input = array( 'post_id' => $this->event_id );
		foreach (
			array(
				'no receipt'    => null,
				'other kind'    => new Receipt( 'submission', 'other_kind', $input, 'user:1' ),
				'changed input' => new Receipt( 'submission', Review::KIND, array( 'post_id' => $this->event_id + 1 ), 'user:1' ),
			) as $case => $receipt
		) {
			$this->assertWPError( Review::approve( $input, $receipt ), $case );
			$this->assertSame( 'pending', get_post_status( $this->event_id ), $case );
		}

		$receipt = new Receipt( 'submission', Review::KIND, $input, 'user:1' );
		$this->assertNotWPError( Review::approve( $input, $receipt ) );
		$this->assertSame( 'publish', get_post_status( $this->event_id ) );
		$this->assertSame( 'event_review_not_approved', Review::approve( $input, $receipt )->get_error_code() );
	}

	/** @dataProvider bot_rejections */
	public function test_bot_rejection_trashes_only_a_pending_event( bool $published_first, string $status, int $recorded ): void {
		$bot_id = $this->create_events_bot();
		$this->finish_upsert( $this->event_id );
		if ( $published_first ) {
			wp_publish_post( $this->event_id );
		}

		$result = $this->as_agent(
			$bot_id,
			fn() => $this->resolve_submission(
				$this->event_id,
				'rejected',
				array(
					'rationale' => 'Spam.',
					'checks'    => $this->checks( 'fail' ),
					'decision'  => 'reject',
				)
			)
		);

		$this->assertNotWPError( $result );
		$this->assertSame( $status, get_post_status( $this->event_id ) );
		$this->assertSame( '1', get_option( '_extrachill_events_rejected_' . hash_hmac( 'sha256', 'fan@example.test', wp_salt( 'auth' ) ) ) );
		$resolved = $this->telemetry( 'resolved' );
		$this->assertCount( $recorded, $resolved );
		foreach ( $resolved as $data ) {
			$this->assertSame( 'rejected', $data['decision'] );
			$this->assertSame( 'bot', $data['resolver_type'] );
			$this->assertNull( $data['resolver_user_id'] );
			$this->assertNull( $data['matched_would_decide'] );
		}
	}

	public static function bot_rejections(): array {
		return array(
			'still pending'     => array( false, 'trash', 1 ),
			'already published' => array( true, 'publish', 0 ),
		);
	}

	/** Whether an actor that earlier callbacks allowed or refused may accept the submission. */
	private function may_accept( bool $allowed, Actor $actor ): bool {
		return Review::canResolve( $allowed, $this->action(), Decision::accepted(), $actor );
	}

	public function test_only_people_who_can_edit_and_publish_the_event_may_decide(): void {
		$editor = $this->create_user( 'editor' );
		$this->assertTrue( $this->may_accept( true, $this->person( $editor ) ) );
		$this->assertFalse( $this->may_accept( false, $this->person( $editor ) ), 'A refusal is never turned into approval.' );

		$cannot_publish = $this->create_user( 'contributor' );
		wp_update_post(
			array(
				'ID'          => $this->event_id,
				'post_author' => $cannot_publish,
			)
		);
		$this->assertTrue( user_can( $cannot_publish, 'edit_post', $this->event_id ) );
		$this->assertFalse( $this->may_accept( true, $this->person( $cannot_publish ) ) );
		$this->assertSame( 'agents_pending_action_not_found', $this->decide( 'accepted', $this->person( $cannot_publish ) )->get_error_code() );
		$this->assertSame( 'pending', get_post_status( $this->event_id ) );
	}

	public function test_signed_review_link_works_signed_out_once(): void {
		$this->finish_upsert( $this->event_id );
		$this->approvals();
		wp_set_current_user( 0 );
		parse_str( (string) wp_parse_url( Review::approvalLinks( $this->event_id )['approve_url'], PHP_URL_QUERY ), $query );

		$this->assertTrue( \DataMachine\Engine\AI\Actions\SignPendingActionResolutionAbility::resolve_token( $query['t'] )['success'] );
		$this->assertSame( 'publish', get_post_status( $this->event_id ) );
		$this->assertCount( 1, $this->telemetry( 'resolved' ) );
	}

	public function test_expiry_leaves_manual_review_available(): void {
		$this->finish_upsert( $this->event_id );
		$this->assertSame( 1, $this->approvals()->expire( gmdate( 'Y-m-d H:i:s', time() + 2 * WEEK_IN_SECONDS ) ) );
		$this->assertSame( 'expired', $this->staged_actions()[0]->get_status() );
		$this->assertSame( 'pending', get_post_status( $this->event_id ) );
	}

	public function test_failed_signing_keeps_manual_review_links_and_reuses_action(): void {
		$action_id = Review::stageAction( $this->event_id );
		$this->approvals()->expire( gmdate( 'Y-m-d H:i:s', time() + 2 * WEEK_IN_SECONDS ) );

		$this->finish_upsert( $this->event_id );
		$this->deliver_team_notices();

		$this->assertCount( 1, $this->emails );
		$this->assertStringContainsString( 'Signed review links are unavailable', $this->emails[0]['message'] );
		$this->assertStringContainsString( 'Edit event', $this->emails[0]['message'] );
		$this->assertSame( array(), Review::approvalLinks( $this->event_id ) );
		$this->assertSame( array( $action_id ), array_map( static fn( Action $action ): string => $action->get_action_id(), $this->staged_actions() ) );
	}

	public function test_stages_events_bot_grant_requiring_evidence(): void {
		$bot_id = $this->create_events_bot();
		$this->finish_upsert( $this->event_id );

		$grants = $this->staged_actions()[0]->get_metadata()['datamachine']['resolver_grants'];
		$this->assertCount( 1, $grants );
		$this->assertSame( array( 'system_task:' . $bot_id, 'agent:' . $bot_id ), $grants[0]['resolvers'] );
		$this->assertSame( array( Review::KIND ), $grants[0]['kinds'] );
		$this->assertSame( array( 'accepted', 'rejected' ), $grants[0]['decisions'] );
		$this->assertSame( array( 'rationale', 'checks', 'decision' ), $grants[0]['required_payload_fields'] );

		// Data Machine enforces the evidence the grant asks for.
		$this->assertWPError( $this->as_agent( $bot_id, fn() => $this->resolve_submission( $this->event_id, 'accepted', array( 'rationale' => 'Trust me.' ) ) ) );
		$this->assertSame( 'pending', get_post_status( $this->event_id ) );
	}

	public function test_bot_needs_its_grant_and_the_kill_switch_on(): void {
		$bot_id = $this->create_events_bot();
		$bot    = $this->as_agent( $bot_id, fn() => Actor::from_principal( \DataMachine\Abilities\PermissionHelper::get_execution_principal() ) );
		$this->assertTrue( $this->may_accept( true, $bot ) );
		$this->assertFalse( $this->may_accept( false, $bot ) );
		update_option( Bot::ENABLED_OPTION, '0' );
		$this->assertFalse( $this->may_accept( true, $bot ) );
	}

	public function test_queued_review_defers_email_until_bot_escalates(): void {
		$bot_id = $this->create_events_bot();
		$event  = array(
			'title'     => 'Ernest Aines - Live in Baltimore',
			'venueCity' => 'Baltimore',
			'ticketUrl' => 'https://tickets.example.test/ea',
		);
		$this->finish_upsert( $this->event_id, $event );
		$this->finish_upsert( $this->event_id, $event );

		// One Data Machine job, owned by the events-bot agent; no WP-Cron.
		$jobs = ( new \DataMachine\Core\Database\Jobs\Jobs() )->get_jobs_for_list_table( array( 'source' => Bot::JOB_SOURCE ) );
		$this->assertCount( 1, $jobs );
		$this->assertSame( $bot_id, (int) $jobs[0]['agent_id'] );
		$this->assertSame( (int) $jobs[0]['job_id'], (int) get_post_meta( $this->event_id, Bot::JOB_META, true ) );
		$this->assertCount( 1, $this->staged_actions() );
		$this->assertSame( array(), $this->emails );
		$this->assertSame( 'Baltimore', get_post_meta( $this->event_id, Bot::FACTS_META, true )['city'] );

		Review::notifyReviewer(
			$this->event_id,
			array(
				'rationale' => 'Needs a human: venue_city did not pass.',
				'checks'    => array(
					'venue_city'  => array(
						'status' => 'fail',
						'detail' => 'Submitted city "Baltimore" but venue is in Athens, GA.',
					),
					'future_date' => array(
						'status' => 'pass',
						'detail' => 'ok',
					),
				),
			)
		);
		$notice = array_values( $this->team_notices() )[0];
		$this->assert_notify_only_and_private( $notice );
		foreach ( array( 'Events Bot escalated this submission. Needs a human: venue_city did not pass.', 'venue_city (fail): Submitted city', 'Athens, GA' ) as $text ) {
			$this->assertStringContainsString( $text, $notice['notice_message'] );
		}
		$this->assertStringNotContainsString( 'future_date', $notice['notice_message'] );

		$this->deliver_team_notices();
		$body = $this->emails[0]['message'];
		$this->assertStringContainsString( '<p><strong>Events Bot escalated', $body );
		$this->assertLessThan( strpos( $body, 'A public event submission is ready for review.' ), strpos( $body, 'Events Bot escalated' ) );
		$this->assertStringContainsString( 'Athens, GA', $body );
		$this->assertStringNotContainsString( 'future_date', $body );
		$this->assertStringContainsString( '>Approve<', $body );
	}

	public function test_correction_reaches_the_submission_queue_and_only_editor_changes_survive_reimport(): void {
		$reviewer = $this->create_user( 'administrator' );
		wp_set_current_user( $reviewer );
		$venue_id = $this->create_term( 'venue', 'Imported workshop space' );
		update_term_meta( $venue_id, '_venue_timezone', 'America/New_York' );
		$upsert  = new \DataMachineEvents\Abilities\EventUpsertAbilities();
		$import  = array(
			'source'    => 'test_calendar',
			'source_id' => 'correction-test',
			'event'     => array(
				'title'         => 'Imported workshop',
				'venue_term_id' => $venue_id,
				'startDate'     => $this->date,
				'startTime'     => '19:00',
				'ticketUrl'     => 'https://tickets.example.test/wrong',
				'description'   => 'Instructor: Original Instructor',
			),
		);
		$created = $upsert->executeUpsertEvent( $import );
		$this->assertNotWPError( $created );
		$id       = $created['event_id'];
		$original = get_post_field( 'post_content', $id );
		$this->assertFalse( data_machine_events_is_human_owned_event( $id ) );

		update_site_option( 'extrachill_team_event_submissions_conversation', 'standing' );
		wp_set_current_user( 0 );
		$ability = wp_get_ability( 'extrachill/submit-event' );
		$input   = array(
			'correction_event_id' => $id,
			'correction_problem'  => 'Wrong ticket link and instructor. Contact fan@example.test.',
			'correction_detail'   => 'Use the correct ticket link and list Updated Instructor.',
			'correction_source'   => 'https://tickets.example.test/correct',
		);
		$this->assertNotWPError( $ability->execute( $input ) );
		$this->assertSame( $original, get_post_field( 'post_content', $id ) );
		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertFalse( data_machine_events_is_human_owned_event( $id ) );
		$this->assertCount( 0, $this->staged_actions() );

		$notices = array_values( $this->team_notices() );
		$this->assertCount( 1, $notices );
		$this->assertSame( 'event-correction', $notices[0]['kind'] );
		$this->assertSame( 'standing', $notices[0]['conversation_id'] );
		$this->assertSame( array( 'agent', 'notify', 'email' ), $notices[0]['routes'] );
		$this->assertStringContainsString( 'https://tickets.example.test/correct', $notices[0]['notice_message'] );
		$this->assertStringContainsString( 'Updated Instructor', $notices[0]['email']['message'] );
		$this->assertStringContainsString( 'Never contact the reporter or change the listing', $notices[0]['agent_message'] );
		$this->assertStringNotContainsString( 'fan@example.test', $notices[0]['agent_message'] );

		// Edit the structured URL attribute as the block editor does. Imported
		// block comments can contain JSON-escaped slashes, unlike the prose.
		$blocks = parse_blocks( $original );
		$this->assertSame( $import['event']['ticketUrl'], $blocks[0]['attrs']['ticketUrl'] );
		$approved_ticket_url            = 'https://tickets.example.test/correct';
		$blocks[0]['attrs']['ticketUrl'] = $approved_ticket_url;
		$approved                       = str_replace( 'Original Instructor', 'Updated Instructor', serialize_blocks( $blocks ) );
		wp_set_current_user( $reviewer );
		$request = new WP_REST_Request( 'POST', '/wp/v2/data_machine_events/' . $id );
		$request->set_body_params( array( 'content' => $approved ) );
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$saved_blocks = parse_blocks( get_post_field( 'post_content', $id ) );
		$this->assertSame( $approved_ticket_url, $saved_blocks[0]['attrs']['ticketUrl'], 'The editor must persist the approved URL before reimport.' );
		$this->assertTrue( data_machine_events_is_human_owned_event( $id ) );

		$reimport = $upsert->executeUpsertEvent( $import );
		$this->assertNotWPError( $reimport );
		$this->assertSame( $id, $reimport['event_id'] );
		$content           = get_post_field( 'post_content', $id );
		$reimported_blocks = parse_blocks( $content );
		$this->assertSame( $approved_ticket_url, $reimported_blocks[0]['attrs']['ticketUrl'] );
		$this->assertStringContainsString( 'Updated Instructor', $content );
		$this->assertStringNotContainsString( 'Original Instructor', $content );
	}

	public function test_emailed_correction_reaches_the_team_only_on_first_confirmation_post(): void {
		// A published listing without submitter metadata cannot send a publication email.
		$id = $this->create_event( array(
			'post_title'   => 'Published workshop',
			'post_status'  => 'publish',
			'post_content' => wp_slash( $this->event_details( $this->attrs() ) ),
		) );
		$original = get_post_field( 'post_content', $id );
		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertSame( array(), $this->emails );
		add_filter( 'extrachill_rate_limit_store', static fn() => static fn() => 1 );
		add_filter( 'extrachill_pending_event_submissions_recipient', static fn() => 'team@example.test' );
		wp_set_current_user( 0 );
		$request = new WP_REST_Request( 'POST', '/extrachill/v1/event-submissions/email' );
		extrachill_api_set_route_affinity_context( $request, array(
			'client'      => str_repeat( 'a', 64 ),
			'remote_addr' => '198.51.100.12',
		) );
		$request->set_body_params( array(
			'correction_event_id' => (string) $id,
			'correction_problem'  => 'Wrong ticket link.',
			'correction_detail'   => 'Use the venue ticket link.',
			'correction_source'   => 'https://tickets.example.test/correct',
			'contact_email'       => 'reporter@example.test',
		) );
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( 'sent' => true ), $response->get_data() );
		$this->assertCount( 1, $this->emails );
		$this->assertSame( array( 'reporter@example.test' ), (array) $this->emails[0]['to'] );
		$this->assertSame( array(), $this->team_notices() );
		$this->assertSame( 1, preg_match( '/ec_confirm_show=([A-Za-z0-9_.-]+)/', $this->emails[0]['message'], $matches ) );
		$token = $matches[1];
		$this->assertTrue( extrachill_events_confirm_held_submission( $token, false ) );
		$this->assertCount( 1, $this->emails );
		$this->assertSame( array(), $this->team_notices() );

		$this->assertNotWPError( extrachill_events_confirm_held_submission( $token, true ) );
		$this->assertSame( 'invalid_submission_link', extrachill_events_confirm_held_submission( $token, true )->get_error_code() );
		$this->assertCount( 1, $this->emails );
		$notices = array_values( $this->team_notices() );
		$this->assertCount( 1, $notices );
		$this->assertSame( 'event-correction', $notices[0]['kind'] );
		$this->assertSame( array(), $this->staged_actions() );
		$this->assertSame( $original, get_post_field( 'post_content', $id ) );
		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertFalse( email_exists( 'reporter@example.test' ) );

		$this->deliver_team_notices();
		$this->assertCount( 2, $this->emails );
		$this->assertSame( array( 'team@example.test' ), (array) $this->emails[1]['to'] );
		$this->assertStringContainsString( 'Review event correction #' . $id, $this->emails[1]['subject'] );
		foreach ( array( 'Wrong ticket link.', 'Use the venue ticket link.', 'https://tickets.example.test/correct' ) as $text ) {
			$this->assertStringContainsString( $text, $this->emails[1]['message'] );
		}
		$this->assertStringNotContainsString( 'reporter@example.test', $this->emails[1]['message'] );
	}

	public function test_invalid_corrections_never_reach_review(): void {
		$ability = wp_get_ability( 'extrachill/submit-event' );
		$input   = array(
			'correction_event_id' => $this->event_id,
			'correction_problem'  => 'Wrong link',
			'correction_detail'   => 'Use the venue link',
		);
		$this->assertSame( 'correction_event_not_found', $ability->execute( $input )->get_error_code() );
		wp_update_post( array(
			'ID'          => $this->event_id,
			'post_status' => 'publish',
		) );
		$this->assertSame( 'invalid_correction_source', $ability->execute( $input + array( 'correction_source' => 'javascript:alert(1)' ) )->get_error_code() );
		$input['correction_detail'] = '   ';
		$this->assertSame( 'invalid_correction_details', $ability->execute( $input )->get_error_code() );
		$this->assertSame( array(), $this->team_notices() );
	}

	public function test_team_notice_has_the_event_and_leaves_out_private_details(): void {
		update_site_option( 'extrachill_team_review_recipient', 'review-room' );
		update_post_meta( $this->event_id, '_datamachine_submitter_name', 'Fan @everyone fan@example.test' );
		$this->finish_upsert( $this->event_id );

		$notice = array_values( $this->team_notices() )[0];
		$this->assertSame( 'event-submission', $notice['kind'] );
		$this->assertSame( 'review-room', $notice['recipient'] );
		$this->assert_notify_only_and_private( $notice );
		$this->assertSame( '', $notice['conversation_id'] );
		$this->assertSame( array( 'notify', 'email' ), $notice['routes'] );
		$text = $notice['notice_message'];
		foreach ( array( 'Event: A & B', 'Date: ' . $this->date . ' 19:00:00', 'Venue: Test Venue', 'Submitter: Fan', 'View event: ' . get_permalink( $this->event_id ), 'Edit event: ' . admin_url( 'post.php?post=' . $this->event_id . '&action=edit' ) ) as $expected ) {
			$this->assertStringContainsString( $expected, $text );
		}
		$this->assertStringNotContainsString( '@everyone', $text );

		// The signed links are only in the fallback email.
		$this->assertSame( 2, preg_match_all( '/href="([^"]+)"[^>]*>(?:Approve|Reject)</', $notice['email']['message'], $signed ) );
		foreach ( $signed[1] as $link ) {
			$this->assertStringNotContainsString( html_entity_decode( $link ), $text );
		}
		$this->assertStringNotContainsString( (string) get_post_meta( $this->event_id, Review::ACTION_META, true ), $text );
		$this->assertStringNotContainsString( 'Approve', $text );
	}

	public function test_configured_conversation_wakes_the_agent_for_an_escalation(): void {
		update_site_option( 'extrachill_team_event_submissions_conversation', 'standing' );
		update_post_meta( $this->event_id, '_datamachine_submitter_name', 'Fan @everyone fan@example.test' );
		$action_id = Review::stageAction( $this->event_id );
		$this->assertNotSame( '', $action_id );
		$review = array(
			'rationale' => "Wrong city. Ask fan@example.test. Could not resolve {$action_id}.",
			'checks'    => $this->checks( 'pass', array( 'venue_city' => array( 'status' => 'fail', 'detail' => 'Venue is in Athens, GA.' ) ) ),
		);
		Review::notifyReviewer( $this->event_id, $review );
		Review::notifyReviewer( $this->event_id, $review );

		$notices = array_values( $this->team_notices() );
		$this->assertCount( 1, $notices );
		$this->assertSame( 'event-submission', $notices[0]['kind'] );
		$this->assertSame( 'standing', $notices[0]['conversation_id'] );
		$this->assertSame( array( 'agent', 'notify', 'email' ), $notices[0]['routes'] );

		$prompt = $notices[0]['agent_message'];
		$this->assertSame( 1, preg_match( '/^(.*)--- BEGIN SUBMISSIONS (\w+) ---\n(.*)\n--- END SUBMISSIONS \2 ---$/s', $prompt, $parts ) );
		list( , $trusted, , $public ) = $parts;
		$this->assertStringContainsString( "- #{$this->event_id}: event date {$this->date} 19:00:00. Edit: " . admin_url( "post.php?post={$this->event_id}&action=edit" ), $trusted );
		foreach ( array( 'A & B', 'Test Venue', 'Fan', 'Wrong city.', 'Athens, GA' ) as $text ) {
			$this->assertStringContainsString( $text, $public );
			$this->assertStringNotContainsString( $text, $trusted, 'Public input stays in the untrusted block.' );
		}
		$this->assertStringNotContainsString( '@everyone', $prompt );
		$this->assertDoesNotMatchRegularExpression( '/[\w.+-]+@[\w-]+\.\w+/', $prompt, 'No email address reaches the agent.' );
		$this->assertStringNotContainsString( $action_id, $prompt );
		$this->assertSame( 2, preg_match_all( '/href="([^"]+)"[^>]*>(?:Approve|Reject)</', $notices[0]['email']['message'], $signed ) );
		foreach ( $signed[1] as $link ) {
			$this->assertStringNotContainsString( html_entity_decode( $link ), $prompt );
		}

		// The digest gives the agent the same rules.
		( new \ExtraChillEvents\Abilities\PendingEventSubmissionsAbility() )->sendDigest();
		$digest = array_values( $this->team_notices() )[1]['agent_message'];
		$rules  = '/^\d\. .+$/m';
		$this->assertSame( 6, preg_match_all( $rules, $trusted, $escalation_rules ) );
		preg_match_all( $rules, $digest, $digest_rules );
		$this->assertSame( $escalation_rules, $digest_rules );
	}

	/** @dataProvider failing_routes */
	public function test_agent_notice_falls_back_to_the_channel_then_email( array $working, array $tried, int $emails ): void {
		update_site_option( 'extrachill_team_event_submissions_conversation', 'standing' );
		update_site_option( 'extrachill_team_dispatch_channel', 'agent-channel' );
		update_site_option( 'extrachill_team_dispatch_notify_channel', 'notify-channel' );
		update_site_option( 'extrachill_team_dispatch_recipient', 'team' );
		Review::notifyReviewer( $this->event_id );
		$notices = $this->team_notices();
		$this->assertCount( 1, $notices );
		$dispatcher = new class( $working ) {
			public array $sent = array();
			public function __construct( private array $working ) {}
			public function execute( array $input ): array {
				$this->sent[] = $input;
				return array( 'sent' => in_array( $input['connector'], $this->working, true ) );
			}
		};

		$job_id = (string) array_key_first( $notices );
		$this->assertSame( 'delivered', ec_with_blog( (int) ec_get_blog_id( 'main' ), static fn() => ec_users_team_dispatch_deliver( $job_id, $dispatcher ) ) );

		$this->assertSame( $tried, array_column( $dispatcher->sent, 'connector' ) );
		$this->assertSame( 'standing', $dispatcher->sent[0]['conversation_id'] );
		$this->assertSame( $notices[ $job_id ]['agent_message'], $dispatcher->sent[0]['message'] );
		if ( isset( $dispatcher->sent[1] ) ) {
			$this->assertArrayNotHasKey( 'conversation_id', $dispatcher->sent[1] );
			$this->assertStringContainsString( '**Event submission ready for review**', $dispatcher->sent[1]['message'] );
		}
		$this->assertCount( $emails, $this->emails );
	}

	public static function failing_routes(): array {
		return array(
			'agent works' => array( array( 'agent-channel' ), array( 'agent-channel' ), 0 ),
			'agent fails' => array( array( 'notify-channel' ), array( 'agent-channel', 'notify-channel' ), 0 ),
			'both fail'   => array( array(), array( 'agent-channel', 'notify-channel' ), 1 ),
		);
	}

	public function test_submission_is_emailed_when_the_notice_cannot_be_queued(): void {
		add_filter( 'pre_schedule_event', '__return_false' );
		Review::notifyReviewer( $this->event_id );
		Review::notifyReviewer( $this->event_id );

		$this->assertSame( array(), $this->team_notices() );
		$this->assertCount( 1, $this->emails );
		$this->assertStringContainsString( '>Approve<', $this->emails[0]['message'] );
		$this->assertStringContainsString( 'fan@example.test', $this->emails[0]['message'] );
	}

	public function test_submission_is_not_marked_notified_until_something_is_sent(): void {
		add_filter( 'pre_schedule_event', '__return_false' );
		$fail = static fn() => false;
		add_filter( 'pre_wp_mail', $fail, 99 );
		Review::notifyReviewer( $this->event_id );
		$this->assertSame( '', get_post_meta( $this->event_id, '_extrachill_submission_review_notified', true ) );
		$this->assertSame( '', get_post_meta( $this->event_id, '_extrachill_submission_review_lock', true ) );

		remove_filter( 'pre_wp_mail', $fail, 99 );
		remove_filter( 'pre_schedule_event', '__return_false' );
		Review::notifyReviewer( $this->event_id );
		$this->assertCount( 1, $this->team_notices() );
		$this->assertNotSame( '', get_post_meta( $this->event_id, '_extrachill_submission_review_notified', true ) );
	}
}
