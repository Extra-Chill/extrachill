<?php
/**
 * Seller ticket sales (Tickets tab) tests.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Abilities\TicketAbilities;
use ExtraChillEvents\Abilities\TicketSalesAbilities;
use ExtraChillEvents\Tests\Support\GuestListFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';
require_once dirname( __DIR__, 2 ) . '/Support/GuestListFixtures.php';

/** Groups sales by order, and gates and cancels them with the seller's real finance team. */
final class TicketSalesAbilitiesTest extends WP_UnitTestCase {
	use GuestListFixtures {
		set_up as set_up_events_site;
	}

	private int $venue;

	/** Manages the venue's money. */
	private int $owner;

	/** Works the venue without managing its money. */
	private int $staff;

	/** @var array<int,array> Event updates, with how many Shop requests came before each. */
	private array $updates = array();

	/** @var array|WP_Error What the event update answers. */
	private $update_result;

	public function set_up(): void {
		$this->set_up_events_site();
		$this->venue = $this->create_term( 'venue', 'Lo-Fi Brewing' );
		$this->owner = $this->create_user();
		$this->staff = $this->create_user();
		$this->add_team_member( 'venue', $this->venue, $this->owner, true );
		$this->add_team_member( 'venue', $this->venue, $this->staff, false );
		wp_set_current_user( $this->owner );
		$this->update_result = array( 'results' => array( array( 'status' => 'updated' ) ) );
		$this->answer_site_requests(
			static fn() => array(
				'refunded'   => 3,
				'checked_in' => 1,
				'failed'     => 0,
			)
		);
	}

	private function pass( $reference, $status, $issued = '2026-11-08 12:00:00', $name = 'Ada' ) {
		return array(
			'event_id'        => 9,
			'order_reference' => $reference,
			'guest_name'      => $name,
			'status'          => $status,
			'issued_at'       => $issued,
		);
	}

	private function settings() {
		return array(
			'tickets_enabled'    => true,
			'ticket_price_minor' => 1500,
			'ticket_currency'    => 'usd',
			'ticket_quantity'    => 100,
		);
	}

	public function test_orders_group_passes_and_refund_stops_at_check_in() {
		$summary = TicketSalesAbilities::summarize_event(
			array( 'event_id' => 9 ),
			$this->settings(),
			array(
				$this->pass( 'cs_paid', 'active' ),
				$this->pass( 'cs_paid', 'active', '2026-11-08 11:00:00' ),
				$this->pass( 'cs_mixed', 'redeemed', '2026-11-08 13:00:00', 'Bo' ),
				$this->pass( 'cs_mixed', 'active', '2026-11-08 13:00:00', 'Bo' ),
				$this->pass( 'cs_gone', 'revoked', '2026-11-08 14:00:00', 'Cy' ),
			)
		);

		$this->assertSame( 4, $summary['sold'] );
		$this->assertSame( 1, $summary['checked_in'] );
		$this->assertSame( 1, $summary['refunded'] );
		$this->assertSame( 1500, $summary['price_minor'] );
		$this->assertSame( 100, $summary['quantity'] );

		$orders = array_column( $summary['orders'], null, 'order_reference' );
		$this->assertSame( 2, $orders['cs_paid']['quantity'] );
		$this->assertSame( '2026-11-08 11:00:00', $orders['cs_paid']['bought_at'] );
		$this->assertSame( 'paid', $orders['cs_paid']['status'] );
		$this->assertTrue( $orders['cs_paid']['refundable'] );
		$this->assertSame( 'checked_in', $orders['cs_mixed']['status'] );
		$this->assertFalse( $orders['cs_mixed']['refundable'] );
		$this->assertSame( 'refunded', $orders['cs_gone']['status'] );
		$this->assertFalse( $orders['cs_gone']['refundable'] );
		$this->assertArrayNotHasKey( 'revoked', $orders['cs_paid'] );
	}

	public function test_sales_break_down_by_ticket_type() {
		$settings                 = $this->settings();
		$settings['ticket_types'] = array(
			array( 'id' => 'ga', 'name' => 'GA', 'price_minor' => 1500, 'quantity' => 0, 'hidden' => false ),
			array( 'id' => 'vip', 'name' => 'VIP', 'price_minor' => 4000, 'quantity' => 20, 'hidden' => false ),
		);
		$vip                      = $this->pass( 'cs_vip', 'active' ) + array( 'ticket_type' => 'vip' );
		$summary                  = TicketSalesAbilities::summarize_event(
			array( 'event_id' => 9 ),
			$settings,
			array(
				$vip,
				array( 'status' => 'redeemed' ) + $vip,
				$this->pass( 'cs_ga', 'active' ) + array( 'ticket_type' => 'ga' ),
				$this->pass( 'cs_gone', 'revoked' ) + array( 'ticket_type' => 'ga' ),
				// Sold before ticket types existed.
				$this->pass( 'cs_old', 'active' ),
			)
		);

		$types = array_column( $summary['ticket_types'], null, 'id' );
		$this->assertSame( array( 'ga', 'vip', 'general' ), array_keys( $types ) );
		$this->assertSame( 1, $types['ga']['sold'], 'Refunded passes are not sold.' );
		$this->assertSame( 2, $types['vip']['sold'] );
		$this->assertSame( 20, $types['vip']['quantity'] );
		$this->assertSame( 1, $types['general']['sold'], 'A removed or legacy type still reports by ID.' );
		$orders = array_column( $summary['orders'], 'ticket_type', 'order_reference' );
		$this->assertSame( 'VIP', $orders['cs_vip'] );
		$this->assertSame( 'general', $orders['cs_old'] );
	}

	public function test_single_price_show_reports_one_type() {
		$summary = TicketSalesAbilities::summarize_event( array( 'event_id' => 9 ), $this->settings(), array( $this->pass( 'cs_paid', 'active' ) ) );
		$this->assertSame( array( array( 'id' => 'general', 'name' => 'General admission', 'price_minor' => 1500, 'quantity' => 0, 'sold' => 1 ) ), $summary['ticket_types'] );
		$this->assertSame( 'General admission', $summary['orders'][0]['ticket_type'] );
	}

	public function test_upcoming_shows_first_then_recent_past_then_undated() {
		$sorted = TicketSalesAbilities::sort_events(
			array(
				array( 'event_id' => 1, 'start' => '2026-10-01 20:00:00', 'timing' => 'past' ),
				array( 'event_id' => 2, 'start' => '', 'timing' => 'past' ),
				array( 'event_id' => 3, 'start' => '2026-12-01 20:00:00', 'timing' => 'upcoming' ),
				array( 'event_id' => 4, 'start' => '2026-11-10 20:00:00', 'timing' => 'ongoing' ),
				array( 'event_id' => 5, 'start' => '2026-10-20 20:00:00', 'timing' => 'past' ),
			)
		);
		$this->assertSame( array( 4, 3, 5, 1, 2 ), array_column( $sorted, 'event_id' ) );
	}

	public function test_permission_requires_login_and_finance_authority(): void {
		$ability = new TicketSalesAbilities( null, false );
		$input   = array(
			'type' => 'venue',
			'id'   => $this->venue,
		);

		wp_set_current_user( 0 );
		$this->assertSame( 401, $ability->permission( $input )->get_error_data()['status'] );

		wp_set_current_user( $this->staff );
		$this->assertSame( 'cannot_manage_seller_finances', $ability->permission( $input )->get_error_code() );

		wp_set_current_user( $this->owner );
		$this->assertSame( 'commerce_seller_not_found', $ability->permission( array( 'id' => 999999 ) + $input )->get_error_code() );
		$this->assertTrue( $ability->permission( $input ) );
	}

	/**
	 * Create a show with a ticket offer.
	 *
	 * @param string $type  Seller type.
	 * @param int    $id    Seller ID.
	 */
	private function ticketed_show( string $type, int $id ): int {
		$event_id = $this->create_event();
		update_post_meta(
			$event_id,
			TicketAbilities::META_KEY,
			$this->settings() + array(
				'ticket_seller' => array(
					'type' => $type,
					'id'   => $id,
				),
			)
		);
		return $event_id;
	}

	/** Ability whose event update is recorded instead of rewriting the event block. */
	private function cancel_ability(): TicketSalesAbilities {
		return new TicketSalesAbilities(
			null,
			false,
			function ( array $update ) {
				$this->updates[] = array(
					'update'     => $update,
					'shop_calls' => count( $this->site_requests ),
				);
				return $this->update_result;
			}
		);
	}

	public function test_artist_seller_uses_artist_payout_authority_not_the_venue_resolver(): void {
		ec_feature_set_tier( 'shop', 'public' );
		$ability  = new TicketSalesAbilities( null, false );
		$artist   = $this->create_artist( 'The Rips' );
		$event_id = $this->ticketed_show( 'artist', $artist );
		$seller   = array(
			'type' => 'artist',
			'id'   => $artist,
		);

		// Managing a venue's money must not grant an artist's.
		$this->assertSame( 'cannot_manage_seller_finances', $ability->permission( $seller )->get_error_code() );
		$this->assertSame( 'cannot_manage_seller_finances', $ability->cancel_permission( array( 'event_id' => $event_id ) )->get_error_code() );

		$this->create_artist( 'Another Band', $this->owner );
		$this->assertSame( 'cannot_manage_seller_finances', $ability->cancel_permission( array( 'event_id' => $event_id ) )->get_error_code() );

		$this->add_team_member( 'artist', $artist, $this->owner, true );
		$this->assertTrue( $ability->permission( $seller ) );
		$this->assertTrue( $ability->cancel_permission( array( 'event_id' => $event_id ) ) );
	}

	public function test_artist_sales_link_payouts_to_the_artists_shop_manager(): void {
		ec_feature_set_tier( 'shop', 'public' );
		$manage  = trailingslashit( ec_get_site_url( 'shop' ) ) . 'manage/?seller=';
		$ability = new TicketSalesAbilities( null, false );
		$artist  = $this->create_artist( 'The Rips', $this->owner );
		foreach ( array(
			'artist' => $artist,
			'venue'  => $this->venue,
		) as $type => $id ) {
			$event_id = $this->ticketed_show( $type, $id );
			$sales    = $ability->execute(
				array(
					'type' => $type,
					'id'   => $id,
				)
			);
			$this->assertSame( $manage . $type . ':' . $id, $sales['shop_manager_url'] );
			$this->assertSame( array( $event_id ), array_column( $sales['events'], 'event_id' ) );
		}
	}

	public function test_cancel_permission_checks_the_shows_seller(): void {
		$ability  = $this->cancel_ability();
		$event_id = $this->ticketed_show( 'venue', $this->venue );
		$this->assertTrue( $ability->cancel_permission( array( 'event_id' => $event_id ) ) );
		$this->assertSame( 'event_not_found', $ability->cancel_permission( array( 'event_id' => self::factory()->post->create() ) )->get_error_code() );
		wp_set_current_user( $this->staff );
		$this->assertSame( 'cannot_manage_seller_finances', $ability->cancel_permission( array( 'event_id' => $event_id ) )->get_error_code() );
	}

	/** Assert the show is off sale for good. */
	private function assert_sales_cancelled( int $event_id ): void {
		$this->assertSame( '1', get_post_meta( $event_id, TicketAbilities::CANCELLED_META, true ) );
		$this->assertFalse( TicketAbilities::settings( $event_id )['tickets_enabled'] );
	}

	public function test_cancel_stops_sales_then_asks_shop_to_refund_as_the_user(): void {
		$event_id = $this->ticketed_show( 'venue', $this->venue );
		$this->assertSame(
			array(
				'refunded'   => 3,
				'checked_in' => 1,
				'failed'     => 0,
			),
			$this->cancel_ability()->cancel_show( array( 'event_id' => $event_id ) )
		);
		$this->assert_sales_cancelled( $event_id );
		$this->assertSame( 1500, TicketAbilities::settings( $event_id )['ticket_price_minor'] );
		$this->assertSame(
			array(
				array(
					'path'   => '/wp-abilities/v1/abilities/extrachill/refund-event-ticket-orders/run',
					'method' => 'POST',
					'user'   => $this->owner,
					'input'  => array( 'event_id' => $event_id ),
				),
			),
			$this->site_requests
		);
	}

	public function test_cancel_marks_the_show_cancelled_before_refunds(): void {
		$event_id = $this->ticketed_show( 'venue', $this->venue );
		$this->cancel_ability()->cancel_show( array( 'event_id' => $event_id ) );
		$this->assertSame(
			array(
				array(
					'update'     => array(
						'event'       => $event_id,
						'eventStatus' => 'EventCancelled',
					),
					'shop_calls' => 0,
				),
			),
			$this->updates
		);
	}

	public function test_cancel_again_accepts_an_already_cancelled_status(): void {
		$event_id            = $this->ticketed_show( 'venue', $this->venue );
		$this->update_result = array( 'results' => array( array( 'status' => 'no_change' ) ) );
		foreach ( array( 1, 2 ) as $attempt ) {
			$this->assertSame( 3, $this->cancel_ability()->cancel_show( array( 'event_id' => $event_id ) )['refunded'], "Cancel $attempt." );
		}
	}

	public function test_cancel_reports_a_failed_status_write_and_keeps_sales_off(): void {
		foreach ( array( new WP_Error( 'managed_event_update_unavailable', 'Down' ), array( 'results' => array( array( 'status' => 'failed' ) ) ) ) as $result ) {
			$event_id            = $this->ticketed_show( 'venue', $this->venue );
			$this->update_result = $result;
			$this->assertSame( 'event_cancel_status_failed', $this->cancel_ability()->cancel_show( array( 'event_id' => $event_id ) )->get_error_code() );
			$this->assert_sales_cancelled( $event_id );
			$this->assertSame( array(), $this->site_requests, 'Refunds wait until the show is marked cancelled; a retry picks them up.' );
		}
	}

	public function test_cancel_keeps_sales_off_when_shop_fails(): void {
		$this->answer_site_requests( static fn() => new WP_Error( 'owner_runtime_unavailable', 'Down' ) );
		$event_id = $this->ticketed_show( 'venue', $this->venue );
		$this->assertSame( 'owner_runtime_unavailable', $this->cancel_ability()->cancel_show( array( 'event_id' => $event_id ) )->get_error_code() );
		$this->assert_sales_cancelled( $event_id );
	}
}
