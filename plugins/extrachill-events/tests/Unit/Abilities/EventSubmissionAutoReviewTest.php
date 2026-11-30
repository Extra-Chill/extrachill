<?php
namespace DataMachineEvents\Core {
	class EventDatesTable {
		public static function get( int $id ) {
			return isset( $GLOBALS['bot_dates'][ $id ] ) ? (object) array( 'start_datetime' => $GLOBALS['bot_dates'][ $id ] ) : null;
		}
	}
	class Venue_Taxonomy {
		public static function get_venue_data( $term_id ) {
			return $GLOBALS['bot_venues'][ $term_id ] ?? array();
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
		public function get_error_code() {
			return $this->code;
		}
	}
	function is_wp_error( $v ) {
		return $v instanceof WP_Error;
	}
	function add_action( ...$args ) {}
	function add_filter( ...$args ) {}
	function apply_filters( $name, $value ) {
		return array_key_exists( $name, $GLOBALS['bot_filters'] ) ? $GLOBALS['bot_filters'][ $name ] : $value;
	}
	function get_option( $name, $default = false ) {
		return $GLOBALS['bot_options'][ $name ] ?? $default;
	}
	function update_option( $name, $value, $autoload = null ) {
		$GLOBALS['bot_options'][ $name ] = $value;
		return true;
	}
	function get_post( $id ) {
		return $GLOBALS['bot_posts'][ $id ] ?? null;
	}
	function get_post_meta( $id, $key, $single ) {
		return $GLOBALS['bot_meta'][ $id ][ $key ] ?? '';
	}
	function update_post_meta( $id, $key, $value ) {
		$GLOBALS['bot_meta'][ $id ][ $key ] = $value;
	}
	function wp_get_post_terms( $id, $taxonomy, $args ) {
		return $GLOBALS['bot_terms'][ $id ] ?? array();
	}
	require_once dirname( __DIR__, 3 ) . '/inc/Abilities/EventSubmissionApproval.php';

	use ExtraChillEvents\Abilities\EventSubmissionAutoReview as Bot;
	use ExtraChillEvents\Abilities\EventSubmissionJudge;

	final class EventSubmissionAutoReviewTest extends \PHPUnit\Framework\TestCase {
		private array $resolutions = array();
		private array $notified    = array();
		private string $date;

		protected function setUp(): void {
			$this->date             = gmdate( 'Y-m-d', strtotime( '+20 days' ) );
			$this->resolutions      = array();
			$this->notified         = array();
			$GLOBALS['bot_filters'] = array(
				'extrachill_events_bot_agent' => array(
					'agent_id' => 6,
					'owner_id' => 1,
				),
			);
			$GLOBALS['bot_options'] = array();
			$GLOBALS['bot_venues']  = array(
				10 => array(
					'name'  => 'Cathedral Street Hall',
					'city'  => 'Baltimore',
					'state' => 'MD',
				),
				// The pre-existing same-named venue the motivating submission was attached to (#2044).
				20 => array(
					'name'  => 'Cathedral Street Hall',
					'city'  => 'Athens',
					'state' => 'GA',
				),
			);
			$this->submission( 1, 10, $this->date );
			Bot::resetAgent();
		}

		/** Post 790345 shape: "Ernest Aines - Live in Baltimore", typed city Baltimore. */
		private function submission( int $id, int $venue_term, string $date ): void {
			$GLOBALS['bot_posts'][ $id ] = (object) array(
				'ID'          => $id,
				'post_type'   => 'data_machine_events',
				'post_status' => 'pending',
				'post_title'  => 'Ernest Aines - Live in Baltimore',
			);
			$GLOBALS['bot_meta'][ $id ]  = array(
				'_extrachill_submission_action_id'    => 'act_' . $id,
				'_extrachill_submission_review_facts' => array(
					'title'     => 'Ernest Aines - Live in Baltimore',
					'performer' => 'Ernest Aines',
					'venue'     => 'Cathedral Street Hall',
					'city'      => 'Baltimore',
					'state'     => '',
					'date'      => $date,
					'time'      => '19:00',
					'info_url'  => 'https://tickets.example.test/ernest-aines',
				),
			);
			$GLOBALS['bot_terms'][ $id ] = array( $venue_term );
			$GLOBALS['bot_dates'][ $id ] = $date . ' 19:00:00';
		}

		private function page(): string {
			$html = (string) file_get_contents( dirname( __DIR__, 2 ) . '/Fixtures/events-bot/ernest-aines-790345.html' );
			return str_replace( '{{DATE}}', gmdate( 'F j, Y', strtotime( $this->date ) ), $html );
		}

		private function judge( ?bool $music = true, string $junk = '' ): EventSubmissionJudge {
			return new class( $music, $junk ) implements EventSubmissionJudge {
				public function __construct( private ?bool $music, private string $junk ) {}
				public function judge( array $facts, string $source_text ): array {
					return array(
						'music_event' => $this->music,
						'junk'        => $this->junk,
						'rationale'   => '',
					);
				}
			};
		}

		private function bot( ?EventSubmissionJudge $judge, $resolver = null, array $duplicates = array() ): Bot {
			return new Bot(
				$judge,
				fn() => $this->page(),
				$resolver ?? function ( $action_id, $decision, $payload ) {
					$this->resolutions[] = compact( 'action_id', 'decision', 'payload' );
					return array( 'success' => true );
				},
				fn() => $duplicates,
				function ( $id, $review ) {
					$this->notified[] = array( $id, $review );
				}
			);
		}

		public function test_corroborated_submission_is_approved_through_pending_action_with_evidence(): void {
			$verdict = $this->bot( $this->judge() )->review( 1 );
			$this->assertSame( 'approve', $verdict['decision'] );
			$this->assertSame( array(), $verdict['failed'] );
			$this->assertCount( 1, $this->resolutions );
			$this->assertSame( 'act_1', $this->resolutions[0]['action_id'] );
			$this->assertSame( 'accepted', $this->resolutions[0]['decision'] );
			$this->assertNotSame( '', $this->resolutions[0]['payload']['rationale'] );
			$this->assertSame( 'pass', $this->resolutions[0]['payload']['checks']['source_city']['status'] );
			$this->assertSame( array(), $this->notified );
			$this->assertSame( 'approve', $GLOBALS['bot_meta'][1]['_extrachill_events_bot_review']['decision'] );
			$log = Bot::takeLoggedDecisions();
			$this->assertSame( 1, $log[0]['post_id'] );
			$this->assertSame( 'approve', $log[0]['decision'] );
			$this->assertSame( array(), Bot::takeLoggedDecisions() );
		}

		public function test_post_790345_venue_in_athens_is_escalated_never_approved(): void {
			$this->submission( 790345, 20, $this->date );
			$verdict = $this->bot( $this->judge() )->review( 790345 );
			$this->assertSame( 'escalate', $verdict['decision'] );
			$this->assertSame( array(), $this->resolutions );
			$this->assertSame( 'fail', $verdict['checks']['venue_city']['status'] );
			$this->assertStringContainsString( 'Athens, GA', $verdict['checks']['venue_city']['detail'] );
			// The ticket page says Baltimore, MD, not Athens.
			$this->assertSame( 'fail', $verdict['checks']['source_city']['status'] );
			$this->assertCount( 1, $this->notified );
			$this->assertSame( 790345, $this->notified[0][0] );
			$this->assertStringContainsString( 'venue_city', $this->notified[0][1]['rationale'] );
			$this->assertSame( 'escalate', $GLOBALS['bot_meta'][790345]['_extrachill_events_bot_review']['decision'] );
		}

		public function test_past_date_and_spam_are_rejected(): void {
			$this->submission( 2, 10, gmdate( 'Y-m-d', strtotime( '-3 days' ) ) );
			$verdict = $this->bot( $this->judge() )->review( 2 );
			$this->assertSame( 'reject', $verdict['decision'] );
			$this->assertStringContainsString( 'past_date', $verdict['rationale'] );
			$this->assertSame( 'rejected', $this->resolutions[0]['decision'] );

			$verdict = $this->bot( $this->judge( false, 'spam' ) )->review( 1 );
			$this->assertSame( 'reject', $verdict['decision'] );
			$this->assertSame( 'rejected', $this->resolutions[1]['decision'] );
			$this->assertSame( array(), $this->notified );
		}

		public function test_kill_switch_off_escalates_everything_with_notes(): void {
			$GLOBALS['bot_options'][ Bot::ENABLED_OPTION ] = '0';
			$verdict                                       = $this->bot( $this->judge() )->review( 1 );
			$this->assertSame( 'escalate', $verdict['decision'] );
			$this->assertSame( 'approve', $verdict['would_decide'] );
			$this->assertStringContainsString( 'Auto-decisions are off', $verdict['rationale'] );
			$this->assertSame( array(), $this->resolutions );
			$this->assertCount( 1, $this->notified );

			$this->submission( 2, 10, gmdate( 'Y-m-d', strtotime( '-3 days' ) ) );
			$this->assertSame( 'escalate', $this->bot( $this->judge() )->review( 2 )['decision'] );
			$this->assertSame( array(), $this->resolutions );
		}

		public function test_resolution_without_rationale_is_refused(): void {
			$bot    = $this->bot( $this->judge() );
			$result = $bot->resolve(
				1,
				array(
					'decision'  => 'approve',
					'rationale' => '',
					'checks'    => array( 'future_date' => array( 'status' => 'pass' ) ),
				)
			);
			$this->assertInstanceOf( WP_Error::class, $result );
			$this->assertSame( 'events_bot_missing_evidence', $result->get_error_code() );
			$this->assertSame( array(), $this->resolutions );
		}

		public function test_refused_resolution_escalates_instead(): void {
			$refuse  = fn() => new WP_Error( 'missing_resolver_evidence', 'Resolver grant requires payload.rationale.' );
			$verdict = $this->bot( $this->judge(), $refuse )->review( 1 );
			$this->assertSame( 'escalate', $verdict['decision'] );
			$this->assertSame( 'fail', $verdict['checks']['resolution']['status'] );
			$this->assertCount( 1, $this->notified );
		}

		public function test_unjudged_or_duplicate_submissions_escalate(): void {
			$this->assertSame( 'escalate', $this->bot( null )->review( 1 )['decision'] );
			$verdict = $this->bot( $this->judge(), null, array( 55 ) )->review( 1 );
			$this->assertSame( 'escalate', $verdict['decision'] );
			$this->assertSame( 'fail', $verdict['checks']['not_duplicate']['status'] );
			$this->assertSame( array(), $this->resolutions );
		}

		public function test_no_grant_without_configured_bot(): void {
			$GLOBALS['bot_filters']['extrachill_events_bot_agent'] = array( 'agent_id' => 0 );
			Bot::resetAgent();
			$this->assertSame( array(), Bot::resolverGrants() );
			$this->assertFalse( Bot::isBotResolver( 'system_task:0' ) );
			$GLOBALS['bot_options'][ Bot::AGENT_OPTION ] = 'custom-bot';
			$this->assertSame( 'custom-bot', Bot::agentSlug() );
		}

		public function test_non_pending_posts_are_left_alone(): void {
			$GLOBALS['bot_posts'][1]->post_status = 'publish';
			$this->assertSame( 'noop', $this->bot( $this->judge() )->review( 1 )['decision'] );
			$this->assertSame( array(), $this->notified );
		}
	}
}
