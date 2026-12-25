<?php
/**
 * Booking approvals decided through the Agents API store and resolver.
 *
 * @package ExtraChillEvents\Tests\MySQLIntegration
 */

require_once __DIR__ . '/BookingMySQLIntegrationTestCase.php';

use AgentsAPI\AI\Approvals\WP_Agent_Approval_Decision;
use AgentsAPI\AI\Approvals\WP_Agent_Default_Pending_Action_Resolver;
use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action;
use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action_Receipt;
use AgentsAPI\AI\Approvals\WP_Agent_Resolution_Actor;
use AgentsAPI\AI\Approvals\WP_Agent_Table_Pending_Action_Store;
use AgentsAPI\AI\WP_Agent_Execution_Principal;
use ExtraChill\Users\Teams\TeamMembershipRepository;
use ExtraChillEvents\Abilities\VenueBookingApprovalHandler;
use ExtraChillEvents\Abilities\VenueBookingCommunicationAbilities;
use ExtraChillEvents\Abilities\VenueBookingMarketingAbilities;
use ExtraChillEvents\Core\BookingActivityRepository;
use ExtraChillEvents\Core\BookingMarketingService;
use ExtraChillEvents\Core\BookingRepository;
use ExtraChillEvents\Core\TeamCapabilities;

/** Real store, resolver, booking and venue team; only the approved operation is recorded instead of run. */
final class BookingApprovalTest extends BookingMySQLIntegrationTestCase {
	private const MARKETING = 'extrachill_run_booking_marketing';

	/** @var array[] Inputs and user IDs the approved operation ran with. */
	private array $applied = array();
	/** @var mixed What the approved operation returns. */
	private $outcome = array( 'success' => true );
	private int $booking_id;

	/** Agents API creates its table on the first write, which fails once a test turns new tables into temporary ones. */
	public static function wpSetUpBeforeClass(): void {
		if ( class_exists( WP_Agent_Table_Pending_Action_Store::class ) ) {
			( new WP_Agent_Table_Pending_Action_Store() )->maybe_install_schema();
		}
	}

	public function set_up(): void {
		// Skip after the parent set-up: tear_down() still runs, and drops the real tables unless WordPress has made drops temporary.
		parent::set_up();
		if ( ! class_exists( WP_Agent_Default_Pending_Action_Resolver::class ) ) {
			$this->markTestSkipped( 'Needs the Agents API approval store.' );
		}
		$booking = ( new BookingRepository() )->create(
			array(
				'venue_term_id' => $this->venue_id,
				'artist_name'   => 'Test Artist',
				'intake'        => array(),
			)
		);
		$this->assertIsArray( $booking );
		$this->booking_id = $booking['id'];
		$this->applied    = array();
		$this->outcome    = array( 'success' => true );
		require_once dirname( __DIR__, 2 ) . '/inc/Abilities/VenueBookingApprovalHandler.php';
		BookingMarketingService::register();
		add_filter(
			'wp_agent_pending_action_handlers',
			fn( array $handlers ): array => array( self::MARKETING => $this->handler() ) + $handlers,
			PHP_INT_MAX
		);
	}

	private function handler(): VenueBookingApprovalHandler {
		return new VenueBookingApprovalHandler(
			self::MARKETING,
			new BookingRepository(),
			array( TeamCapabilities::class, 'authorize' ),
			function ( array $input, int $user_id ) {
				$this->applied[] = array( $input, $user_id );
				return $this->outcome;
			}
		);
	}

	private function input(): array {
		return array(
			'booking_id'  => $this->booking_id,
			'channel_key' => 'newsletter',
		);
	}

	private function action(): WP_Agent_Pending_Action {
		return WP_Agent_Pending_Action::from_array(
			array(
				'action_id'   => 'marketing',
				'kind'        => self::MARKETING,
				'summary'     => 'Approve marketing.',
				'preview'     => array(),
				'apply_input' => $this->input(),
				'creator'     => 'user:' . $this->actor_id,
				'created_at'  => gmdate( 'c' ),
				'expires_at'  => gmdate( 'c', time() + HOUR_IN_SECONDS ),
			)
		);
	}

	/** Raise the action once and decide it as a signed-in person. */
	private function decide( string $decision, int $user_id ) {
		$store = new WP_Agent_Table_Pending_Action_Store();
		if ( null === $store->get( 'marketing', true ) ) {
			$this->assertTrue( $store->store( $this->action() ) );
		}
		wp_set_current_user( $user_id );
		return ( new WP_Agent_Default_Pending_Action_Resolver( $store ) )->resolve_pending_action(
			'marketing',
			WP_Agent_Approval_Decision::from_string( $decision ),
			WP_Agent_Resolution_Actor::from_principal( WP_Agent_Execution_Principal::user_session( $user_id, WP_Agent_Resolution_Actor::WORDPRESS_USER_AGENT_ID ) )
		);
	}

	private function denials(): array {
		return array_values( array_filter( ( new BookingActivityRepository() )->list_for_booking( $this->booking_id ), static fn( array $activity ): bool => 'marketing_operation_denied' === $activity['kind'] ) );
	}

	public function test_accepting_runs_the_operation_once_as_the_person_who_approved(): void {
		$this->assertTrue( $this->decide( 'accepted', $this->actor_id )['success'] );
		$this->assertSame( 'agents_pending_action_already_resolved', $this->decide( 'accepted', $this->actor_id )->get_error_code() );
		$this->assertSame( array( array( $this->input(), $this->actor_id ) ), $this->applied );
		$this->assertSame( array(), $this->denials() );
	}

	public function test_rejecting_runs_nothing_and_records_one_denial(): void {
		$this->assertNotWPError( $this->decide( 'rejected', $this->actor_id ) );
		$this->assertSame( array(), $this->applied );
		$denials = $this->denials();
		$this->assertCount( 1, $denials );
		$this->assertSame( array( 'approval_id' => 'marketing' ), $denials[0]['payload']['data'] );
	}

	public function test_an_approval_that_fails_to_apply_is_not_a_denial(): void {
		$this->outcome = new WP_Error( 'booking_marketing_binding_stale', 'Changed after approval.' );
		$this->assertWPError( $this->decide( 'accepted', $this->actor_id ) );
		$this->assertSame( 'failed', ( new WP_Agent_Table_Pending_Action_Store() )->get( 'marketing', true )->get_status() );
		$this->assertSame( array(), $this->denials() );
	}

	public function test_people_without_access_to_the_venue_cannot_decide(): void {
		global $wpdb;
		$outsider = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->assertSame( 'agents_pending_action_forbidden', $this->decide( 'accepted', $outsider )->get_error_code() );

		// The person who raised it loses that right with their venue access.
		$wpdb->update(
			TeamMembershipRepository::table(),
			array( 'status' => 'revoked' ),
			array(
				'team_id' => $this->venue_id,
				'user_id' => $this->actor_id,
			)
		);
		foreach ( array( 'accepted', 'rejected' ) as $decision ) {
			$this->assertSame( 'agents_pending_action_forbidden', $this->decide( $decision, $this->actor_id )->get_error_code() );
		}
		$this->assertSame( array(), $this->applied );
		$this->assertSame( 'pending', ( new WP_Agent_Table_Pending_Action_Store() )->get( 'marketing' )->get_status() );
	}

	public function test_receipt_must_match_the_approved_operation(): void {
		$changed = array( 'channel_key' => 'social' ) + $this->input();
		foreach (
			array(
				null,
				new WP_Agent_Pending_Action_Receipt( 'marketing', 'extrachill_send_booking_message', $this->input(), 'user:1' ),
				new WP_Agent_Pending_Action_Receipt( 'marketing', self::MARKETING, $changed, 'user:1' ),
			) as $receipt
		) {
			$result = $this->handler()->handle_pending_action( $this->action(), WP_Agent_Approval_Decision::accepted(), array(), array( 'receipt' => $receipt ) );
			$this->assertSame( 'booking_operation_not_approved', $result->get_error_code() );
		}
		$this->assertSame( array(), $this->applied );
	}

	public function test_both_booking_kinds_have_a_handler(): void {
		$handlers = ( new VenueBookingMarketingAbilities() )->pending_action_handlers( array() );
		$handlers = ( new VenueBookingCommunicationAbilities() )->pending_action_handlers( $handlers );
		$this->assertSame( array( self::MARKETING, 'extrachill_send_booking_message' ), array_keys( $handlers ) );
		$this->assertContainsOnlyInstancesOf( VenueBookingApprovalHandler::class, $handlers );
	}
}
