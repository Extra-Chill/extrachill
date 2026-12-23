<?php
/**
 * Show sales report, door list downloads (spreadsheet and printable) and
 * Buy tickets QR tests (extrachill#1746, #2185).
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Abilities\ShowTicketReportAbilities;
use ExtraChillEvents\Abilities\TicketAbilities;
use ExtraChillEvents\Core\GuestListPartiesTable;
use ExtraChillEvents\Core\RsvpPassesTable;
use ExtraChillEvents\Tests\Support\GuestListFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';
require_once dirname( __DIR__, 2 ) . '/Support/GuestListFixtures.php';

/** Reports real passes and exports a real door list. */
final class ShowTicketReportTest extends WP_UnitTestCase {
	use GuestListFixtures {
		set_up as set_up_events_site;
	}

	/** Runs the show through its venue. */
	private int $manager;
	private int $venue;
	private int $event;

	public function set_up(): void {
		$this->set_up_events_site();
		update_option( 'timezone_string', 'America/New_York' );
		$this->venue   = $this->create_term( 'venue', 'Lo-Fi Brewing' );
		$this->manager = $this->create_user();
		$this->add_team_member( 'venue', $this->venue, $this->manager, false );
		$this->event = $this->create_event( array( 'post_title' => 'Night Show' ), '', array( 'venue' => $this->venue ) );
		wp_set_current_user( $this->manager );
		$this->answer_site_requests( static fn() => array( 'orders' => array() ) );
	}

	private function tiered(): array {
		return array(
			'tickets_enabled'    => true,
			'ticket_price_minor' => 1500,
			'ticket_currency'    => 'usd',
			'ticket_quantity'    => 100,
			'ticket_types'       => array(
				array( 'id' => 'ga', 'name' => 'GA', 'price_minor' => 1500, 'quantity' => 0, 'hidden' => false ),
				array( 'id' => 'vip', 'name' => 'VIP', 'price_minor' => 4000, 'quantity' => 20, 'hidden' => false ),
			),
			'ticket_codes'       => array(
				array( 'code' => 'FRIENDS', 'percent_off' => 20, 'amount_off_minor' => 0, 'max_uses' => 10, 'ticket_types' => array() ),
				array( 'code' => 'BAND', 'percent_off' => 0, 'amount_off_minor' => 0, 'max_uses' => 0, 'ticket_types' => array( 'vip' ) ),
			),
		);
	}

	private function order( string $reference, string $type, int $quantity, int $subtotal, array $extra = array() ): array {
		return $extra + array(
			'order_reference' => $reference,
			'email'           => $reference . '@example.com',
			'ticket_type'     => $type,
			'code'            => '',
			'quantity'        => $quantity,
			'subtotal_minor'  => $subtotal,
			'discount_minor'  => 0,
			'total_minor'     => $subtotal + 100 * $quantity,
			'fees_minor'      => 100 * $quantity,
			'refunded_minor'  => 0,
			'state'           => 'issued',
		);
	}

	private function pass( string $status, string $type = '' ): array {
		return array( 'status' => $status, 'ticket_type' => $type );
	}

	public function test_totals_break_down_by_type() {
		$report = ShowTicketReportAbilities::build(
			$this->tiered(),
			array( 'ga' => 3, 'vip' => 2 ),
			array(),
			array(
				$this->order( 'cs_ga', 'ga', 3, 4500 ),
				$this->order( 'cs_vip', 'vip', 2, 8000 ),
			)
		);

		$this->assertSame( 5, $report['sold'] );
		$this->assertTrue( $report['money_available'] );
		$types = array_column( $report['ticket_types'], null, 'id' );
		$this->assertSame( array( 'ga', 'vip' ), array_keys( $types ) );
		$this->assertSame( array( 'id' => 'ga', 'name' => 'GA', 'sold' => 3, 'quantity' => 0, 'revenue_minor' => 4500 ), $types['ga'] );
		$this->assertSame( array( 'id' => 'vip', 'name' => 'VIP', 'sold' => 2, 'quantity' => 20, 'revenue_minor' => 8000 ), $types['vip'] );
		$this->assertSame( 13000, $report['gross_minor'] );
		$this->assertSame( 500, $report['fees_minor'] );
		$this->assertSame( 12500, $report['net_minor'] );
	}

	public function test_codes_count_tickets_and_discount_on_orders_that_kept_their_money() {
		$report = ShowTicketReportAbilities::build(
			$this->tiered(),
			array( 'ga' => 3 ),
			array(),
			array(
				$this->order( 'cs_one', 'ga', 2, 2400, array( 'code' => 'FRIENDS', 'discount_minor' => 600 ) ),
				$this->order( 'cs_two', 'ga', 1, 1200, array( 'code' => 'FRIENDS', 'discount_minor' => 300 ) ),
				$this->order( 'cs_gone', 'ga', 4, 4800, array( 'code' => 'FRIENDS', 'discount_minor' => 1200, 'state' => 'refunded', 'fees_minor' => 0, 'refunded_minor' => 5200 ) ),
				// A code the host has since deleted still shows.
				$this->order( 'cs_old', 'ga', 1, 1000, array( 'code' => 'OLDCODE', 'discount_minor' => 500 ) ),
			)
		);

		$codes = array_column( $report['codes'], null, 'code' );
		$this->assertSame( array( 'FRIENDS', 'BAND', 'OLDCODE' ), array_keys( $codes ) );
		$this->assertSame( array( 'code' => 'FRIENDS', 'uses' => 3, 'max_uses' => 10, 'discount_minor' => 900 ), $codes['FRIENDS'], 'Refunded orders give their uses back.' );
		$this->assertSame( 0, $codes['BAND']['uses'] );
		$this->assertSame( array( 'code' => 'OLDCODE', 'uses' => 1, 'max_uses' => 0, 'discount_minor' => 500 ), $codes['OLDCODE'] );
	}

	public function test_refunds_come_off_gross_and_return_their_fees() {
		$report = ShowTicketReportAbilities::build(
			$this->tiered(),
			array( 'ga' => 2 ),
			array( $this->pass( 'active', 'ga' ), $this->pass( 'active', 'ga' ), $this->pass( 'revoked', 'ga' ), $this->pass( 'revoked', 'ga' ) ),
			array(
				$this->order( 'cs_paid', 'ga', 2, 3000 ),
				$this->order( 'cs_gone', 'ga', 2, 3000, array( 'state' => 'refunded', 'fees_minor' => 0, 'refunded_minor' => 3200 ) ),
				// A partial refund from the payout dashboard keeps its tickets and fee.
				$this->order( 'cs_part', 'vip', 1, 4000, array( 'refunded_minor' => 1000 ) ),
			)
		);

		$this->assertSame( 2, $report['refunded'] );
		$this->assertSame( 3200 + 3200 + 4100, $report['gross_minor'] );
		$this->assertSame( 4200, $report['refunds_minor'] );
		$this->assertSame( 300, $report['fees_minor'] );
		$this->assertSame( 10500 - 4200 - 300, $report['net_minor'] );
		$types = array_column( $report['ticket_types'], 'revenue_minor', 'id' );
		$this->assertSame( 3000, $types['ga'], 'A refunded order earns its type nothing.' );
		$this->assertSame( 4000, $types['vip'] );
	}

	public function test_legacy_single_price_show_reports_one_general_type() {
		$report = ShowTicketReportAbilities::build(
			array( 'tickets_enabled' => true, 'ticket_price_minor' => 1500, 'ticket_currency' => 'usd', 'ticket_quantity' => 50 ),
			array( 'general' => 2 ),
			array( $this->pass( 'active' ), $this->pass( 'redeemed' ) ),
			array( $this->order( 'cs_old', '', 2, 3000 ) )
		);

		$this->assertSame( array( array( 'id' => 'general', 'name' => 'General admission', 'sold' => 2, 'quantity' => 0, 'revenue_minor' => 3000 ) ), $report['ticket_types'] );
		$this->assertSame( array(), $report['codes'] );
		$this->assertSame( 'usd', $report['currency'] );
	}

	public function test_check_in_rate_is_redeemed_over_live_passes() {
		$rows   = array( $this->pass( 'redeemed', 'ga' ), $this->pass( 'redeemed', 'vip' ), $this->pass( 'redeemed', 'ga' ), $this->pass( 'active', 'ga' ), $this->pass( 'active', 'ga' ), $this->pass( 'active', 'vip' ), $this->pass( 'revoked', 'ga' ) );
		$report = ShowTicketReportAbilities::build( $this->tiered(), array( 'ga' => 4, 'vip' => 2 ), $rows, array() );
		$this->assertSame( 3, $report['checked_in'] );
		$this->assertSame( 6, $report['sold'] );
		$this->assertSame( 50, $report['check_in_rate'], 'Refunded passes are not counted as issued.' );

		$empty = ShowTicketReportAbilities::build( $this->tiered(), array(), array(), array() );
		$this->assertSame( 0, $empty['check_in_rate'] );
	}

	public function test_money_is_unavailable_without_shop_orders() {
		$report = ShowTicketReportAbilities::build( $this->tiered(), array( 'ga' => 1 ), array( $this->pass( 'active', 'ga' ) ), null );
		$this->assertFalse( $report['money_available'] );
		$this->assertSame( 0, $report['gross_minor'] );
		$this->assertSame( 1, $report['sold'] );
	}

	public function test_permission_matches_the_door_list(): void {
		$ability = new ShowTicketReportAbilities( false );
		$this->assertTrue( $ability->permission( array( 'event_id' => $this->event ) ) );
		$this->assertSame( 'event_not_found', $ability->permission( array( 'event_id' => self::factory()->post->create() ) )->get_error_code() );
		wp_set_current_user( $this->create_user() );
		$this->assertSame( 403, $ability->permission( array( 'event_id' => $this->event ) )->get_error_data()['status'] );
	}

	public function test_shop_orders_are_read_as_the_user_and_null_when_refused(): void {
		$this->answer_site_requests( fn() => array( 'orders' => array( $this->order( 'cs_a', 'ga', 1, 1500 ) ) ) );
		$this->assertCount( 1, ShowTicketReportAbilities::shop_orders( $this->event ) );
		$request = $this->site_requests[0];
		$this->assertSame( 'GET', $request['method'] );
		$this->assertSame( '/wp-abilities/v1/abilities/extrachill/get-event-ticket-order-report/run', $request['path'] );
		$this->assertSame( $this->manager, $request['user'] );
		$this->assertSame( array( 'event_id' => (string) $this->event ), $request['input'] );

		$this->answer_site_requests( static fn() => new WP_Error( 'rest_forbidden', 'No' ) );
		$this->assertNull( ShowTicketReportAbilities::shop_orders( $this->event ) );
	}

	private function door_rows(): array {
		return array(
			array( 'kind' => 'guest', 'guest_name' => 'Ada', 'source_kind' => 'ticket', 'order_reference' => 'cs_vip', 'ticket_type' => 'vip', 'email' => '', 'status' => 'redeemed', 'checked_in_at' => '2026-11-08 03:15:00' ),
			array( 'kind' => 'guest', 'guest_name' => 'Bo', 'source_kind' => 'eventbrite', 'source' => 'Eventbrite', 'status' => 'active' ),
			array( 'kind' => 'guest', 'guest_name' => 'Cy', 'source_kind' => 'band', 'source' => 'The Rips', 'status' => 'active' ),
			array( 'kind' => 'guest', 'guest_name' => '=HYPERLINK("x")', 'source_kind' => 'guest_list', 'email' => 'comp@example.com', 'status' => 'active' ),
			array( 'kind' => 'guest', 'guest_name' => 'Di', 'source_kind' => 'owner_list', 'source' => 'Venue list', 'status' => 'active' ),
			array( 'kind' => 'attendee', 'user_id' => 12, 'display_name' => 'Ed, Jr.', 'pass_status' => 'active' ),
			// Revoked and pending names are not on the door, so not in the export.
			array( 'kind' => 'guest', 'guest_name' => 'Gone', 'source_kind' => 'guest_list', 'status' => 'revoked' ),
		);
	}

	public function test_door_list_csv_rows_carry_source_type_code_and_check_in() {
		$rows = ShowTicketReportAbilities::door_list_csv_rows(
			extrachill_events_guest_list_door_rows( $this->door_rows() ),
			array( $this->order( 'cs_vip', 'vip', 1, 4000, array( 'code' => 'BAND', 'email' => 'ada@example.com' ) ) ),
			array( 'ga' => 'GA', 'vip' => 'VIP' ),
			static fn( $gmt ) => 'local ' . $gmt
		);

		$this->assertSame( ShowTicketReportAbilities::CSV_HEADER, $rows[0] );
		$this->assertSame( array( 'Ada', 'ada@example.com', 'Ticket', 'VIP', 'BAND', 'cs_vip', 'local 2026-11-08 03:15:00' ), $rows[1] );
		$this->assertSame( array( 'Bo', '', 'Eventbrite', '', '', '', '' ), $rows[2] );
		$this->assertSame( 'Band: The Rips', $rows[3][2] );
		$this->assertSame( array( '\'=HYPERLINK("x")', 'comp@example.com', 'Guest list' ), array_slice( $rows[4], 0, 3 ), 'Formulas are neutralized.' );
		$this->assertSame( 'Venue list', $rows[5][2] );
		$this->assertSame( array( 'Ed, Jr.', '', 'Guest list' ), array_slice( $rows[6], 0, 3 ) );
		$this->assertCount( 7, $rows );

		$csv = ShowTicketReportAbilities::to_csv( array( array( 'Ed, Jr.', 'say "hi"', 'plain' ) ) );
		$this->assertSame( "\"Ed, Jr.\",\"say \"\"hi\"\"\",plain\r\n", $csv );
	}

	/** Put one name of every kind on the show's real door. */
	private function fill_door(): void {
		$this->capture_queued_mail();
		update_post_meta( $this->event, '_extrachill_event_perk_enabled', '1' );
		update_post_meta( $this->event, TicketAbilities::META_KEY, $this->tiered() );

		$ticket = RsvpPassesTable::issue_tickets( $this->event, 1, 0, 0, 'Ada', 'key-vip', 'cs_vip', 'pi_vip', 'vip' )[0];
		$this->update_pass(
			$ticket['code'],
			array(
				'status'      => 'redeemed',
				'redeemed_at' => '2026-11-08 03:15:00',
			)
		);
		extrachill_events_import_eventbrite_attendees( $this->event, "Order #,First Name,Last Name,Attendee #\n1,Bo,Eventbrite,11\n", $this->manager );
		$party = GuestListPartiesTable::create( $this->event, 'The Rips', 'rips@example.com', 5, $this->manager )['party'];
		RsvpPassesTable::issue_anonymous( $this->event, 0, 'Cy', 0, (int) $party['id'] );
		$comp = RsvpPassesTable::issue_anonymous( $this->event, 0, '=HYPERLINK("x")', $this->manager );
		$this->update_pass( $comp['code'], array( 'email' => 'comp@example.com' ) );
		RsvpPassesTable::issue_owner_pass( 'venue', $this->venue, 'Di', '', $this->manager );

		$rsvp = self::factory()->user->create(
			array(
				'display_name' => 'Ed, Jr.',
				'user_email'   => 'rsvp@example.com',
			)
		);
		$this->assertNotWPError( ec_users_mark_event( $rsvp, $this->event, get_current_blog_id() ) );

		// Revoked and pending names are not on the door, so not in the export.
		$gone = RsvpPassesTable::issue_anonymous( $this->event, 0, 'Gone' );
		RsvpPassesTable::revoke_by_code( $this->event, $gone['code'] );
		RsvpPassesTable::issue_pending( $this->event, 'Waiting', (int) $party['id'] );
	}

	public function test_export_is_denied_to_people_who_do_not_run_the_show(): void {
		$this->fill_door();

		$denied = extrachill_events_door_list_export( $this->event, $this->create_user() );
		$this->assertWPError( $denied );
		$this->assertSame( 'cannot_export_door_list', $denied->get_error_code() );
		$this->assertSame( 403, $denied->get_error_data()['status'] );
		$this->assertSame( 'cannot_export_door_list', extrachill_events_door_list_export( $this->event, 0 )->get_error_code(), 'Logged out.' );
		$this->assertSame( 'cannot_export_door_list', extrachill_events_door_list_export( self::factory()->post->create(), $this->manager )->get_error_code(), 'Not an event.' );
		$this->assertSame( array(), $this->site_requests, 'Nothing is read for a denied export.' );
	}

	public function test_export_downloads_every_name_with_shop_emails_and_codes(): void {
		$this->fill_door();
		$order = $this->order(
			'cs_vip',
			'vip',
			1,
			4000,
			array(
				'code'  => 'BAND',
				'email' => 'ada@example.com',
			)
		);
		$this->answer_site_requests( static fn() => array( 'orders' => array( $order ) ) );

		$export = extrachill_events_door_list_export( $this->event, $this->manager );
		$this->assertSame( 'door-list-' . $this->event . '.csv', $export['filename'] );
		$lines = explode( "\r\n", trim( $export['csv'] ) );
		$this->assertSame( 'Name,Email,Source,Ticket type,Code,Order reference,Checked in', $lines[0] );
		$this->assertContains( 'Ada,ada@example.com,Ticket,VIP,BAND,cs_vip,2026-11-07 22:15', $lines );
		$this->assertContains( '"Ed, Jr.",rsvp@example.com,Guest list,,,,', $lines, 'Accounts get their account email.' );
		$this->assertContains( 'Cy,,Band: The Rips,,,,', $lines );
		$this->assertContains( 'Di,,Venue list,,,,', $lines );
		$this->assertCount( 7, $lines );
		$this->assertStringNotContainsString( 'Gone', $export['csv'] );
		$this->assertStringNotContainsString( 'Waiting', $export['csv'] );
	}

	public function test_printable_door_list_opens_offline_with_a_box_per_name(): void {
		$this->fill_door();

		$print = extrachill_events_door_list_print( $this->event, $this->manager );

		$this->assertSame( 'door-list-' . $this->event . '.html', $print['filename'] );
		$html = $print['html'];
		$this->assertStringContainsString( '<h1>Night Show</h1>', $html );
		$this->assertStringContainsString( '6 names on the door list.', $html, 'Revoked names are not on the door.' );
		$this->assertStringContainsString( '<td>Checked in</td>', $html, 'Ada is already in.' );
		$this->assertSame( 5, substr_count( $html, '[&nbsp;&nbsp;]' ), 'A box to tick for everyone not in yet.' );
		$this->assertStringContainsString( '=HYPERLINK(&quot;x&quot;)', $html, 'Names are escaped.' );
		$this->assertDoesNotMatchRegularExpression( '#<(link|script|style|img)\b#i', $html, 'Standalone: nothing to fetch, so it opens with no signal.' );
		$this->assertStringNotContainsString( 'CSV', $html );
	}

	public function test_printable_door_list_is_denied_to_people_who_do_not_run_the_show(): void {
		$this->assertSame( 'cannot_export_door_list', extrachill_events_door_list_print( $this->event, $this->create_user() )->get_error_code() );
		$this->assertSame( 'cannot_export_door_list', extrachill_events_door_list_print( $this->event, 0 )->get_error_code() );
		$this->assertSame( 'cannot_export_door_list', extrachill_events_door_list_print( self::factory()->post->create(), $this->manager )->get_error_code() );
	}

	public function test_buy_tickets_qr_only_while_the_sale_is_open() {
		$offer = array( 'enabled' => true, 'sale_open' => true, 'url' => 'https://events.extrachill.com/events/show/' );
		$this->assertSame( 'https://events.extrachill.com/events/show/', extrachill_events_buy_tickets_qr_target( $offer ) );
		$this->assertSame( '', extrachill_events_buy_tickets_qr_target( array( 'sale_open' => false ) + $offer ), 'Sold out or over.' );
		$this->assertSame( '', extrachill_events_buy_tickets_qr_target( array( 'enabled' => false ) + $offer ), 'Tickets off.' );
		$this->assertSame( '', extrachill_events_buy_tickets_qr_target( new WP_Error( 'event_not_found', 'Missing' ) ) );
		$this->assertSame( '', extrachill_events_buy_tickets_qr_target( null ) );

		$door = (string) file_get_contents( EXTRACHILL_EVENTS_PLUGIN_DIR . 'templates/guest-list-setup.php' );
		$this->assertMatchesRegularExpression( "/if \\( '' !== \\\$buy_tickets_qr \\) :.*ec-door-buy-tickets/s", $door, 'Setup (Share link & QR) renders the QR only when there is one (extrachill#2231).' );
	}
}
