<?php
namespace DataMachine\Engine\AI\Actions {
	class PendingActionHelper {
		public static function stage( array $args ): array {
			$GLOBALS['review_stages'][] = $args;
			return array(
				'staged'    => true,
				'action_id' => 'act_test',
			);
		}
	}
	class SignPendingActionResolutionAbility {
		public static function execute( array $args ): array {
			$GLOBALS['review_signs'][] = $args;
			return $GLOBALS['review_sign_result'];
		}
	}
	class PendingActionAuthorizationReceipt {
		public static function consume( ...$args ) {
			return $GLOBALS['review_receipt_valid'] ? true : new \WP_Error( 'invalid_receipt', 'Invalid receipt' );
		}
	}
}

namespace DataMachine\Abilities {
	class PermissionHelper {
		public static function run_as_authenticated( callable $callback, int $user_id = 0 ) {
			return $callback();
		}
		public static function run_as_agent_context( int $agent_id, int $owner_id, callable $callback ) {
			return $callback();
		}
	}
}

namespace ExtraChillEvents\Abilities {
	class EventSubmissionAbilities {
		public static function dispatchEmail( array $args, string $audience ): void {
			$GLOBALS['review_emails'][] = $args;
		}
	}
}

namespace {
	define( 'ABSPATH', __DIR__ );
	class WP_Error {
		public function __construct( public $code, public $message ) {}
		public function get_error_message() {
			return $this->message;
		}
	}
	function is_wp_error( $v ) {
		return $v instanceof WP_Error;
	}
	function add_action( ...$args ) {
		$GLOBALS['review_hooks'][ $args[0] ] = $args[1];
	}
	function add_filter( ...$args ) {
		add_action( ...$args );
	}
	function do_action( $name, ...$args ) {
		if ( isset( $GLOBALS['review_hooks'][ $name ] ) ) {
			call_user_func_array( $GLOBALS['review_hooks'][ $name ], $args );
		}
	}
	function apply_filters( $name, $value ) {
		if ( 'extrachill_pending_event_submissions_recipient' === $name ) {
			return $GLOBALS['review_recipient'] ?? $value;
		}
		return array_key_exists( $name, $GLOBALS['review_filters'] ?? array() ) ? $GLOBALS['review_filters'][ $name ] : $value;
	}
	function wp_get_ability( $name ) {
		if ( 'extrachill/track-analytics-event' === $name ) {
			return new class() {
				public function execute( array $input ): int {
					$GLOBALS['review_analytics'][] = $input;
					return 1;
				}
			};
		}
		if ( empty( $GLOBALS['review_dm'] ) || 'datamachine/execute-workflow' !== $name ) {
			return null;
		}
		return new class() {
			public function execute( array $input ) {
				$GLOBALS['review_scheduled'][] = $input;
				return array(
					'success' => true,
					'job_id'  => 42,
				);
			}
		};
	}
	function get_post( $id ) {
		return $GLOBALS['review_posts'][ $id ] ?? null;
	}
	function get_post_meta( $id, $key, $single ) {
		return $GLOBALS['review_meta'][ $id ][ $key ] ?? '';
	}
	function wp_slash( $value ) {
		return $value;
	}
	function update_post_meta( $id, $key, $value ) {
		$GLOBALS['review_meta'][ $id ][ $key ] = $value;
	}
	function add_post_meta( $id, $key, $value, $unique ) {
		if ( isset( $GLOBALS['review_meta'][ $id ][ $key ] ) ) {
			return false;
		}
		update_post_meta( $id, $key, $value );
		return true;
	}
	function delete_post_meta( $id, $key ) {
		unset( $GLOBALS['review_meta'][ $id ][ $key ] );
	}
	function get_the_title( $id ) {
		return get_post( $id )->post_title;
	}
	function get_site_option( $name, $default = false ) {
		return $default;
	}
	function wp_salt( $scheme ) {
		return 'unit-test-salt';
	}
	function add_option( $name, $value, $deprecated, $autoload ) {
		$GLOBALS['review_options'][ $name ] ??= $value;
	}
	function wp_slash( $value ) {
		return $value;
	}
	function get_option( $name, $default = false ) {
		return 'admin_email' === $name ? 'admin@example.test' : ( $GLOBALS['review_options'][ $name ] ?? $default );
	}
	function get_bloginfo( $name ) {
		return 'Test';
	}
	function is_email( $email ) {
		return filter_var( $email, FILTER_VALIDATE_EMAIL );
	}
	function wp_get_post_terms( $id, $taxonomy, $args = array() ) {
		return 'artist' === $taxonomy ? $GLOBALS['review_artists'] : array( 'Test Venue' );
	}
	function get_post_time( $format, $gmt, $id ) {
		return time() - 60;
	}
	function data_machine_events_parse_event_data( $post ) {
		return $GLOBALS['review_event_data'];
	}
	function admin_url( $path ) {
		return 'https://example.test/wp-admin/' . $path;
	}
	function get_permalink( $id ) {
		return 'https://example.test/event/' . $id;
	}
	function esc_html( $value ) {
		return htmlspecialchars( $value, ENT_QUOTES );
	}
	function esc_url( $value ) {
		return htmlspecialchars( $value, ENT_QUOTES );
	}
	function user_can( $id, $cap, ...$args ) {
		return in_array( $cap, $GLOBALS['review_caps'], true );
	}
	function get_post_type_object( $type ) {
		return (object) array( 'cap' => (object) array( 'publish_posts' => 'publish_events' ) );
	}
	function wp_update_post( $args, $error ) {
		$post              = get_post( $args['ID'] );
		$old               = $post->post_status;
		$post->post_status = $args['post_status'];
		do_action( 'transition_post_status', $post->post_status, $old, $post );
		return $post->ID;
	}
	function wp_trash_post( $id ) {
		return wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'trash',
			),
			true
		);
	}
	require_once dirname( __DIR__, 3 ) . '/inc/Abilities/EventSubmissionApproval.php';
	require_once dirname( __DIR__, 3 ) . '/inc/Abilities/EventSubmissionReviewReportAbility.php';

	use ExtraChillEvents\Abilities\EventSubmissionApproval as Review;
	use ExtraChillEvents\Abilities\EventSubmissionReviewReportAbility as Report;
	use ExtraChillEvents\Abilities\EventSubmissionReviewTelemetry as Telemetry;

	final class EventSubmissionApprovalTest extends \PHPUnit\Framework\TestCase {
		protected function setUp(): void {
			$GLOBALS['review_posts']         = array(
				1 => (object) array(
					'ID'          => 1,
					'post_type'   => 'data_machine_events',
					'post_status' => 'pending',
					'post_title'  => 'A & B',
				),
			);
			$GLOBALS['review_meta']          = array(
				1 => array(
					'_datamachine_submitter_email' => 'fan@example.test',
					'_datamachine_submitter_name'  => 'Fan',
				),
			);
			$GLOBALS['review_analytics']     = array();
			$GLOBALS['review_artists']       = array( 3, 2 );
			$GLOBALS['review_event_data']    = array( 'performer' => 'Original Lineup', 'startTime' => '19:00:00' );
			$GLOBALS['review_emails']        = array();
			$GLOBALS['review_stages']        = array();
			$GLOBALS['review_signs']         = array();
			$GLOBALS['review_caps']          = array();
			$GLOBALS['review_receipt_valid'] = true;
			$GLOBALS['review_sign_result']   = array(
				'success'     => true,
				'approve_url' => 'https://example.test/approve',
				'reject_url'  => 'https://example.test/reject',
				'expires_at'  => '2030-01-08T00:00:00Z',
			);
			$GLOBALS['review_filters']       = array();
			$GLOBALS['review_options']       = array();
			$GLOBALS['review_dm']            = false;
			$GLOBALS['review_scheduled']     = array();
			unset( $GLOBALS['review_recipient'], $GLOBALS['review_hooks']['transition_post_status'] );
			\ExtraChillEvents\Abilities\EventSubmissionAutoReview::resetAgent();
			Review::register();
		}

		private function upsert(): void {
			do_action( 'datamachine_events_after_event_upsert_persistence', array(), 1, array( 'success' => true ) );
		}

		public function test_stages_after_persistence_and_sends_one_actionable_email(): void {
			$GLOBALS['review_recipient'] = 'founder@example.test';
			$this->upsert();
			$this->upsert();
			$this->assertCount( 1, $GLOBALS['review_stages'] );
			$stage = $GLOBALS['review_stages'][0];
			$this->assertSame( Review::KIND, $stage['kind'] );
			$this->assertSame( array( 'post_id' => 1 ), $stage['apply_input'] );
			$this->assertSame( 604800, $stage['ttl'] );
			$this->assertSame( array(), $stage['resolver_grants'] );
			$this->assertSame( 0, $stage['agent_id'] );
			$this->assertSame( 604800, $GLOBALS['review_signs'][0]['lifetime'] );
			$this->assertCount( 1, $GLOBALS['review_emails'] );
			$this->assertCount( 1, $GLOBALS['review_analytics'] );
			$this->assertSame( 'events_bot_not_queued', $GLOBALS['review_analytics'][0]['event_data']['refusal_code'] );
			$mail = $GLOBALS['review_emails'][0];
			$this->assertSame( 'founder@example.test', $mail['to'] );
			foreach ( array( 'A &amp; B', 'Date:', 'Test Venue', 'fan@example.test', 'View event', 'Edit event', '>Approve<', '>Reject<', '2030-01-08' ) as $text ) {
				$this->assertStringContainsString( $text, $mail['context']['body_html'] );
			}
			$this->assertSame( 'https://example.test/wp-admin/edit.php?post_status=pending&post_type=data_machine_events', $mail['context']['cta_url'] );
		}

		public function test_only_successful_pending_public_submissions_are_staged(): void {
			get_post( 1 )->post_status = 'publish';
			$this->upsert();
			get_post( 1 )->post_status = 'pending';
			unset( $GLOBALS['review_meta'][1]['_datamachine_submitter_email'] );
			$this->upsert();
			$GLOBALS['review_meta'][1]['_datamachine_submitter_email'] = 'fan@example.test';
			Review::afterUpsert( array(), 1, new WP_Error( 'failed', 'Failed' ) );
			$this->assertCount( 0, $GLOBALS['review_stages'] );
		}

		public function test_approval_publishes_through_normal_transition_and_is_noop_afterwards(): void {
			$transitions = array();
			add_action(
				'transition_post_status',
				function ( $new, $old ) use ( &$transitions ) {
					$transitions[] = array( $old, $new );
				}
			);
			$handler = Review::handlers( array() )[ Review::KIND ];
			$result  = call_user_func( $handler['apply'], array( 'post_id' => 1 ), array(), array() );
			$this->assertTrue( $result['success'] );
			$this->assertSame( array( array( 'pending', 'publish' ) ), $transitions );
			$this->assertTrue( Review::approve( array( 'post_id' => 1 ), array(), array() )['noop'] );
			$this->assertCount( 1, $transitions );
		}

		public function test_committed_approval_records_only_corrected_field_names(): void {
			$bot = \ExtraChillEvents\Abilities\EventSubmissionAutoReview::class;
			$bot::captureFacts( 1, array( 'event' => array( 'title' => 'Original form title' ) ) );
			get_post( 1 )->post_title                 = 'Corrected title';
			$GLOBALS['review_artists']                 = array( '2', '3' );
			$GLOBALS['review_event_data']['performer'] = 'Corrected Lineup';
			$bot::captureFacts( 1, array( 'event' => array( 'title' => 'Repeat upsert' ) ) );
			$GLOBALS['review_meta'][1][ $bot::REVIEW_META ] = array( 'would_decide' => 'reject' );
			$result = Review::approve( array( 'post_id' => 1 ), array(), array() );
			$this->assertSame( array(), $GLOBALS['review_analytics'] );
			$action = new class( $result ) {
				public function __construct( private array $result ) {}
				public function get_kind() {
					return Review::KIND;
				}
				public function get_apply_input() {
					return array( 'post_id' => 1 );
				}
				public function get_resolution_result() {
					return $this->result;
				}
			};
			$decision = new class() {
				public function is_rejected() {
					return false;
				}
				public function is_accepted() {
					return true;
				}
			};
			do_action( 'datamachine_pending_action_resolved', $action, $decision, 'user:5' );
			$this->assertCount( 1, $GLOBALS['review_analytics'] );
			$event = $GLOBALS['review_analytics'][0];
			$this->assertSame( 'event_submission_review', $event['event_type'] );
			$data = $event['event_data'];
			$this->assertSame( 'resolved', $data['stage'] );
			$this->assertSame( 'accepted', $data['decision'] );
			$this->assertSame( 'human', $data['resolver_type'] );
			$this->assertSame( 5, $data['resolver_user_id'] );
			$this->assertFalse( $data['matched_would_decide'] );
			$this->assertSame( array( 'performer', 'title' ), $data['corrected_fields'] );
			$this->assertGreaterThanOrEqual( 0, $data['seconds_to_resolution'] );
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

		public function test_invalid_receipt_cannot_publish(): void {
			$GLOBALS['review_receipt_valid'] = false;
			$this->assertInstanceOf( WP_Error::class, Review::approve( array( 'post_id' => 1 ), array(), array() ) );
			$this->assertSame( 'pending', get_post( 1 )->post_status );
		}

		public function test_rejection_trashes_but_does_not_touch_an_already_resolved_event(): void {
			$action   = new class() {
				public function get_kind() {
					return Review::KIND;
				}
				public function get_apply_input() {
					return array( 'post_id' => 1 );
				}
			};
			$decision = new class() {
				public function is_rejected() {
					return true;
				}
			};
			$GLOBALS['review_meta'][1]['_datamachine_event_source'] = 'event_submission';
			$this->configureBot();
			do_action( 'datamachine_pending_action_resolved', $action, $decision, 'system_task:6' );
			$this->assertSame( 'trash', get_post( 1 )->post_status );
			$key = '_extrachill_events_rejected_' . hash_hmac( 'sha256', 'fan@example.test', 'unit-test-salt' );
			$this->assertSame( 1, get_option( $key ) );
			get_post( 1 )->post_status = 'publish';
			do_action( 'datamachine_pending_action_resolved', $action, $decision, 'system_task:6' );
			$this->assertSame( 'publish', get_post( 1 )->post_status );
			$this->assertCount( 1, $GLOBALS['review_analytics'] );
			$data = $GLOBALS['review_analytics'][0]['event_data'];
			$this->assertSame( 'rejected', $data['decision'] );
			$this->assertSame( 'bot', $data['resolver_type'] );
			$this->assertNull( $data['resolver_user_id'] );
			$this->assertNull( $data['matched_would_decide'] );
		}

		public function test_permissions_and_expiry_leave_manual_review_available(): void {
			$this->assertTrue( Review::canResolve( array(), 'accepted', 0, array( 'resolution_transport' => 'signed_url' ) ) );
			$this->assertInstanceOf( WP_Error::class, Review::canResolve( array(), 'accepted', 0 ) );
			$payload                = array( 'apply_input' => array( 'post_id' => 1 ) );
			$GLOBALS['review_caps'] = array( 'edit_post', 'publish_events' );
			$this->assertTrue( Review::canResolve( $payload, 'accepted', 5 ) );
			$GLOBALS['review_caps'] = array( 'edit_post' );
			$this->assertInstanceOf( WP_Error::class, Review::canResolve( $payload, 'accepted', 5 ) );
			do_action( 'datamachine_pending_action_expired', array() );
			$this->assertSame( 'pending', get_post( 1 )->post_status );
		}

		public function test_failed_signing_keeps_manual_review_links_and_reuses_action(): void {
			$GLOBALS['review_sign_result'] = array( 'success' => false );
			$this->upsert();
			$this->assertCount( 1, $GLOBALS['review_emails'] );
			$body = $GLOBALS['review_emails'][0]['context']['body_html'];
			$this->assertStringContainsString( 'Signed review links are unavailable', $body );
			$this->assertStringContainsString( 'Edit event', $body );
			Review::approvalLinks( 1 );
			$this->assertCount( 1, $GLOBALS['review_stages'] );
		}

		private function configureBot(): void {
			$GLOBALS['review_filters']['extrachill_events_bot_agent'] = array(
				'agent_id' => 6,
				'owner_id' => 1,
			);
		}

		public function test_stages_events_bot_grant_requiring_evidence(): void {
			$this->configureBot();
			$this->upsert();
			$grants = $GLOBALS['review_stages'][0]['resolver_grants'];
			$this->assertCount( 1, $grants );
			$this->assertSame( array( 'system_task:6', 'agent:6' ), $grants[0]['resolvers'] );
			$this->assertSame( array( Review::KIND ), $grants[0]['kinds'] );
			$this->assertSame( array( 'accepted', 'rejected' ), $grants[0]['decisions'] );
			$this->assertSame( array( 'rationale', 'checks', 'decision' ), $grants[0]['required_payload_fields'] );
		}

		public function test_bot_resolver_can_resolve_but_other_machines_cannot(): void {
			$this->configureBot();
			$payload = array( 'apply_input' => array( 'post_id' => 1 ) );
			$this->assertTrue( Review::canResolve( $payload, 'accepted', 1, array( 'resolver' => 'system_task:6' ) ) );
			$this->assertInstanceOf( WP_Error::class, Review::canResolve( $payload, 'accepted', 0, array( 'resolver' => 'system_task:7' ) ) );
		}

		public function test_queued_review_defers_email_until_bot_escalates(): void {
			$this->configureBot();
			$GLOBALS['review_dm'] = true;
			$context              = array(
				'event' => array(
					'title'     => 'Ernest Aines - Live in Baltimore',
					'venueCity' => 'Baltimore',
					'ticketUrl' => 'https://tickets.example.test/ea',
				),
			);
			do_action( 'datamachine_events_after_event_upsert_persistence', $context, 1, array( 'success' => true ) );
			do_action( 'datamachine_events_after_event_upsert_persistence', $context, 1, array( 'success' => true ) );
			// One Data Machine job, owned by the events-bot agent; no WP-Cron.
			$this->assertCount( 1, $GLOBALS['review_scheduled'] );
			$this->assertSame( 6, $GLOBALS['review_scheduled'][0]['initial_data']['agent_id'] );
			$this->assertSame( 'events_bot_review', $GLOBALS['review_scheduled'][0]['initial_data']['job_source'] );
			$this->assertSame( 42, $GLOBALS['review_meta'][1]['_extrachill_events_bot_review_job'] );
			$this->assertCount( 1, $GLOBALS['review_stages'] );
			$this->assertCount( 0, $GLOBALS['review_emails'] );
			$this->assertSame( 'Baltimore', $GLOBALS['review_meta'][1]['_extrachill_submission_review_facts']['city'] );

			Review::notifyReviewer(
				1,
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
			$body = $GLOBALS['review_emails'][0]['context']['body_html'];
			$this->assertStringStartsWith( '<p><strong>Events Bot escalated', $body );
			$this->assertStringContainsString( 'Athens, GA', $body );
			$this->assertStringNotContainsString( 'future_date', $body );
			$this->assertStringContainsString( '>Approve<', $body );
		}

		public function test_queueing_no_longer_sends_processing_email_and_legacy_cta_is_events(): void {
			$source = file_get_contents( dirname( __DIR__, 3 ) . '/inc/Abilities/EventSubmissionAbilities.php' );
			$this->assertStringNotContainsString( '$this->notifyAdmin( $submission, $job_id )', $source );
			$this->assertStringNotContainsString( 'post_status=pending&post_type=post', $source );
		}
	}
}
