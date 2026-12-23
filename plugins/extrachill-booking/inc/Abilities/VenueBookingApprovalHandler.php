<?php
/**
 * Pending-action handler shared by the booking kinds. Loaded only when Agents API asks for handlers.
 *
 * @package ExtraChillEvents\Abilities
 */

namespace ExtraChillEvents\Abilities;

use AgentsAPI\AI\Approvals\WP_Agent_Approval_Decision;
use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action;
use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action_Handler;
use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action_Receipt;
use ExtraChillEvents\Core\BookingRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Applies an approved booking operation once, for someone with access to the booking's venue. */
final class VenueBookingApprovalHandler implements WP_Agent_Pending_Action_Handler {
	/**
	 * Venue authority.
	 *
	 * @var callable
	 */
	private $authorization;
	/**
	 * Approved operation, called with the stored input and the current user ID.
	 *
	 * @var callable
	 */
	private $apply;

	/**
	 * Build the handler for one kind.
	 *
	 * @param string            $kind          Pending-action kind.
	 * @param BookingRepository $bookings      Booking persistence.
	 * @param callable          $authorization Venue authority.
	 * @param callable          $apply         Approved operation.
	 */
	public function __construct( private string $kind, private BookingRepository $bookings, callable $authorization, callable $apply ) {
		$this->authorization = $authorization;
		$this->apply         = $apply;
	}

	/**
	 * Check that the current person can still access the booking's venue.
	 *
	 * @param WP_Agent_Pending_Action    $action   Stored action.
	 * @param WP_Agent_Approval_Decision $decision Decision.
	 * @param array                      $payload  Untrusted decision payload.
	 * @param array                      $context  Caller context.
	 */
	public function can_resolve_pending_action( WP_Agent_Pending_Action $action, WP_Agent_Approval_Decision $decision, array $payload = array(), array $context = array() ): bool {
		$input   = (array) $action->get_apply_input();
		$user_id = get_current_user_id();
		$booking = $user_id > 0 ? $this->bookings->get( absint( $input['booking_id'] ?? 0 ) ) : null;
		return is_array( $booking ) && true === ( $this->authorization )( 'ec_access_venue', $booking['venue_term_id'], $user_id );
	}

	/**
	 * Run the approved operation once. Rejecting applies nothing.
	 *
	 * @param WP_Agent_Pending_Action    $action   Stored action.
	 * @param WP_Agent_Approval_Decision $decision Decision.
	 * @param array                      $payload  Untrusted decision payload.
	 * @param array                      $context  Caller context, with the one-time receipt.
	 */
	public function handle_pending_action( WP_Agent_Pending_Action $action, WP_Agent_Approval_Decision $decision, array $payload = array(), array $context = array() ): mixed {
		if ( ! $decision->is_accepted() ) {
			return null;
		}
		$input   = $action->get_apply_input();
		$receipt = $context['receipt'] ?? null;
		if ( ! $receipt instanceof WP_Agent_Pending_Action_Receipt || ! $receipt->consume( $this->kind, $input ) ) {
			return new \WP_Error( 'booking_operation_not_approved', __( 'This booking operation was not approved.', 'extrachill-booking' ), array( 'status' => 403 ) );
		}
		return ( $this->apply )( $input, get_current_user_id() );
	}
}
