<?php
/**
 * Pending public submissions, the Events Bot agent and the review edges for managed tests.
 *
 * @package ExtraChillEvents\Tests\Support
 */

namespace ExtraChillEvents\Tests\Support;

use AgentsAPI\AI\Approvals\WP_Agent_Resolution_Actor;
use AgentsAPI\AI\WP_Agent_Execution_Principal;
use ArrayObject;
use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\Auth\UserSessionAgentContext;
use DataMachine\Core\Database\Agents\Agents;
use DataMachine\Engine\AI\Actions\PendingActionStore;
use DataMachine\Engine\AI\Actions\ResolvePendingActionAbility;
use ExtraChillEvents\Abilities\EventSubmissionApproval;
use ExtraChillEvents\Abilities\EventSubmissionAutoReview;

require_once __DIR__ . '/EventsSiteFixtures.php';

/** Stages real Data Machine pending actions; only mail, HTTP and the analytics ability are intercepted. */
trait EventSubmissionReviewFixtures {
	use EventsSiteFixtures {
		set_up as private enter_events_site;
		tear_down as private leave_events_site;
	}

	public static function wpSetUpBeforeClass(): void {
		self::install_booking_tables();
	}

	public static function wpTearDownAfterClass(): void {
		self::drop_booking_tables();
	}

	/** @var ArrayObject Inputs sent to extrachill/track-analytics-event, which this sandbox does not run. */
	private ArrayObject $analytics;

	/** @var array[] Emails handed to wp_mail(). */
	private array $emails = array();

	public function set_up(): void {
		$this->enter_events_site();
		$this->bind_workflow_abilities( array( 'datamachine/execute-workflow' ) );
		$this->analytics = $this->record_ability( 'extrachill/track-analytics-event' );
		$this->emails    = array();
		add_filter( 'pre_http_request', static fn() => new \WP_Error( 'http_blocked', 'Network disabled.' ) );
		add_filter(
			'pre_wp_mail',
			function ( $sent, array $atts ): bool {
				$this->emails[] = $atts;
				return true;
			},
			10,
			2
		);
		EventSubmissionAutoReview::resetAgent();
	}

	public function tear_down(): void {
		wp_unregister_ability( 'extrachill/track-analytics-event' );
		EventSubmissionAutoReview::resetAgent();
		$this->leave_events_site();
	}

	/** Create the agent production looks up by slug and return its ID. */
	private function create_events_bot(): int {
		$agent_id = $this->create_agent( EventSubmissionAutoReview::DEFAULT_AGENT );
		EventSubmissionAutoReview::resetAgent();
		return $agent_id;
	}

	/** Create a Data Machine agent owned by an administrator. */
	private function create_agent( string $slug, string $owner_role = 'administrator' ): int {
		$agent_id = ( new Agents() )->create_if_missing( $slug, $slug, $this->create_user( $owner_role ) );
		$this->assertGreaterThan( 0, $agent_id );
		return $agent_id;
	}

	/** Run a callback the way Data Machine runs that agent's job. */
	private function as_agent( int $agent_id, callable $callback ) {
		PermissionHelper::set_system_agent_context( $agent_id, (int) ( new Agents() )->get_agent( $agent_id )['owner_id'] );
		try {
			return $callback();
		} finally {
			PermissionHelper::clear_agent_context();
		}
	}

	/** Serialize an Event Details block. */
	private function event_details( array $attrs ): string {
		return serialize_block(
			array(
				'blockName'    => 'data-machine-events/event-details',
				'attrs'        => $attrs,
				'innerBlocks'  => array(),
				'innerContent' => array(),
			)
		);
	}

	/** Create a pending event sent through the public form. */
	private function create_submission( string $title, array $attrs, array $terms = array(), string $email = 'fan@example.test' ): int {
		$event_id = $this->create_event(
			array(
				'post_title'   => $title,
				'post_status'  => 'pending',
				'post_content' => wp_slash( $this->event_details( $attrs ) ),
			),
			'',
			$terms
		);
		update_post_meta( $event_id, '_datamachine_event_source', 'event_submission' );
		update_post_meta( $event_id, '_datamachine_submitter_name', 'Fan' );
		update_post_meta( $event_id, '_datamachine_submitter_email', $email );
		return $event_id;
	}

	/** Fire the hook Data Machine Events fires once an upsert has stored everything. */
	private function finish_upsert( int $event_id, array $event = array(), $result = array( 'success' => true ) ): void {
		do_action( 'datamachine_events_after_event_upsert_persistence', $event ? array( 'event' => $event ) : array(), $event_id, $result );
	}

	/** Resolve a submission's pending action with Data Machine's resolver. */
	private function resolve_submission( int $event_id, string $decision, array $payload = array(), array $context = array() ) {
		return ResolvePendingActionAbility::execute(
			array(
				'action_id' => (string) get_post_meta( $event_id, EventSubmissionApproval::ACTION_META, true ),
				'decision'  => $decision,
				'payload'   => $payload,
				'context'   => $context,
			)
		);
	}

	/** Resolve a submission as the logged-in Data Machine operator. */
	private function resolve_as_operator( int $event_id, string $decision ) {
		return UserSessionAgentContext::with_principal(
			WP_Agent_Execution_Principal::user_session( get_current_user_id(), WP_Agent_Resolution_Actor::WORDPRESS_USER_AGENT_ID, WP_Agent_Execution_Principal::REQUEST_CONTEXT_REST ),
			fn() => $this->resolve_submission( $event_id, $decision, array(), array( 'operator_wide' => true ) )
		);
	}

	/** Every staged submission review, resolved or not. */
	private function staged_actions(): array {
		return PendingActionStore::list( array( 'kind' => EventSubmissionApproval::KIND ) );
	}

	/** Telemetry recorded for one review stage. */
	private function telemetry( string $stage ): array {
		return array_values( array_filter( array_column( $this->analytics->getArrayCopy(), 'event_data' ), static fn( array $data ): bool => $stage === $data['stage'] ) );
	}

	/** Report every approval check with one status. */
	private function checks( string $status = 'pass', array $overrides = array() ): array {
		return array_merge(
			array_fill_keys(
				EventSubmissionAutoReview::APPROVAL_CHECKS,
				array(
					'status' => $status,
					'detail' => 'checked',
				)
			),
			$overrides
		);
	}
}
