<?php
/**
 * Ticket vendor spreadsheet imports: parsing, the door list, the host
 * screen's panel, and consent-filtered venue show-updates requests.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Core\RsvpPassesTable;
use ExtraChillEvents\Tests\Support\GuestListFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';
require_once dirname( __DIR__, 2 ) . '/Support/GuestListFixtures.php';

/** Imports real buyer files into real passes and subscriptions. */
final class EventbriteAttendeeImportTest extends WP_UnitTestCase {
	use GuestListFixtures {
		set_up as set_up_events_site;
		wpSetUpBeforeClass as set_up_guest_list_class;
	}

	const SUMMARY = "\xEF\xBB\xBFOrder #,Order Date,First Name,Last Name,Email,Quantity,Ticket Type,Attendee #,Attendee Status\r\n"
		. "111,2026-11-01,Ada,Lovelace,ada@example.com,1,GA,9001,Attending\r\n"
		. "111,2026-11-01,Grace,Hopper,ada@example.com,1,GA,9002,Attending\r\n"
		. "222,2026-11-02,Cy,Refund,cy@example.com,1,GA,9003,Not Attending\r\n"
		. "333,2026-11-03,\"Smith, Jr.\",Bo,bo@example.com,1,GA,9004,Checked In\r\n"
		. ",,,,,,,,\r\n";

	const WHOLLY = "Order ID,Buyer Name,Buyer Email,Buyer Phone,Quantity,Status\n"
		. "WT-1,Jo March,jo@example.com,843-555-0101,2,Paid\n"
		. "WT-2,Beth March,beth@example.com,843-555-0102,1,Paid\n"
		. "WT-3,Laurie,laurie@example.com,843-555-0103,1,Refunded\n"
		. "WT-4,Amy Lawrence,amy@example.com,843-555-0104,3,Paid\n";

	private int $event;
	private int $other;
	private int $host;
	private WP_Term $venue;

	/** Add the subscription table venue show-updates imports read. */
	public static function wpSetUpBeforeClass(): void {
		self::set_up_guest_list_class();
		extrachill_users_install_entity_subscriptions_table();
	}

	public function set_up(): void {
		$this->set_up_events_site();
		$venue       = $this->create_term( 'venue', 'LO-Fi Brewing' );
		$this->venue = get_term( $venue, 'venue' );
		$this->event = $this->create_event( array(), '+3 days', array( 'venue' => $venue ) );
		$this->other = $this->create_event( array(), '+4 days' );
		foreach ( array( $this->event, $this->other ) as $event ) {
			update_post_meta( $event, EXTRACHILL_EVENTS_PERK_ENABLED_META, '1' );
		}
		$this->host = $this->create_user( 'editor' );
		wp_set_current_user( $this->host );
		$this->capture_queued_mail();
		add_filter(
			'wp_die_handler',
			static fn() => static function ( $message, $title, $args ) {
				throw new WPDieException( $message, $args['response'] ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Read by the test.
			}
		);
	}

	/** Names on an event's list, in the order they were added. */
	private function listed_names( int $event ): array {
		return array_column( $this->pass_rows( $event ), 'guest_name' );
	}

	/** Buyers with every consent answer, one of whom already gets this venue's updates. */
	private function venue_list_csv(): string {
		$subscriber = $this->create_user( 'subscriber', 'already@example.com' );
		$this->assertNotWPError( extrachill_users_subscribe_to_entity( $subscriber, 'venue_show_updates', 'venue', $this->venue->slug ) );
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/eventbrite-venue-list.csv' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local fixture.
	}

	/** Add a file on the setup screen detects the vendor (extrachill#2231). */
	public function test_add_a_file_detects_the_ticket_vendor(): void {
		$this->assertSame( 'eventbrite', extrachill_events_detect_ticket_import_vendor( self::SUMMARY ), 'Eventbrite attendee summary columns.' );
		$this->assertSame( 'wholly_ticket', extrachill_events_detect_ticket_import_vendor( "Wholly Ticket Order,Buyer Name,Quantity\nWT-1,Jo,2\n" ) );
		$this->assertSame( 'spreadsheet', extrachill_events_detect_ticket_import_vendor( self::WHOLLY ), 'Any buyer spreadsheet with a name and an order column.' );
		$this->assertSame( 'spreadsheet', extrachill_events_detect_ticket_import_vendor( "Name;Tickets\nJo;2\n" ), 'Semicolon separated.' );
		$this->assertSame( '', extrachill_events_detect_ticket_import_vendor( "Name\nJo March\nBeth March\n" ), 'A plain list of names stays a list of names.' );
		$this->assertSame( '', extrachill_events_detect_ticket_import_vendor( "Jo March\nBeth March\n" ) );
		$this->assertSame( '', extrachill_events_detect_ticket_import_vendor( '' ) );
	}

	public function test_attendee_summary_yields_one_ticket_per_attending_row(): void {
		$parsed = extrachill_events_parse_eventbrite_attendees( self::SUMMARY );

		$this->assertSame(
			array(
				array( 'key' => 'attendee:9001', 'name' => 'Ada Lovelace', 'barcode' => '9001' ),
				array( 'key' => 'attendee:9002', 'name' => 'Grace Hopper', 'barcode' => '9002' ),
				array( 'key' => 'attendee:9004', 'name' => 'Smith, Jr. Bo', 'barcode' => '9004' ),
			),
			$parsed['tickets']
		);
		$this->assertSame( 1, $parsed['skipped'] );
	}

	/** @dataProvider barcode_header_variants */
	public function test_vendor_barcode_column_is_kept_on_each_ticket( string $csv, array $keys, array $barcodes ): void {
		$parsed = extrachill_events_parse_ticket_spreadsheet( $csv );
		$this->assertSame( $keys, array_column( $parsed['tickets'], 'key' ), 'Idempotency keys are exactly what they were before barcodes were stored.' );
		$this->assertSame( $barcodes, array_column( $parsed['tickets'], 'barcode' ) );
	}

	public static function barcode_header_variants(): array {
		return array(
			'wholly ticket barcode'          => array( "Order ID,Buyer Name,Barcode\nWT-1,Jo March, wt-0001-ab \n", array( 'attendee:wt-0001-ab' ), array( 'WT-0001-AB' ) ),
			'eventbrite attendee + barcode #' => array( "Order #,First Name,Last Name,Attendee #,Barcode #,Attendee Status\n111,Ada,Lovelace,9001,1234567890001,Attending\n", array( 'attendee:9001' ), array( '1234567890001' ) ),
			'barcode number (order keyed)'   => array( "Order #,Buyer Name,Quantity,Barcode Number\n555,Dee Dee,2,BC-555\n", array( 'order:555:1', 'order:555:2' ), array( 'BC-555', '' ) ),
			'ticket barcode'                 => array( "Name,Ticket Barcode\nMike,TB-1\n", array( 'row:' . md5( 'mike' ) . ':1' ), array( 'TB-1' ) ),
			'qr code'                        => array( "Name,QR Code\nMike,QR-9\n", array( 'row:' . md5( 'mike' ) . ':1' ), array( 'QR-9' ) ),
			'qr'                             => array( "Name,QR\nMike,qr-10\n", array( 'row:' . md5( 'mike' ) . ':1' ), array( 'QR-10' ) ),
			'ticket number'                  => array( "Name,Ticket Number\nMike,T-77\n", array( 'attendee:T-77' ), array( 'T-77' ) ),
			'ticket id'                      => array( "Name,Ticket ID\nMike,88\n", array( 'attendee:88' ), array( '88' ) ),
			'no barcode column'              => array( "Order #,Buyer Name,Quantity\n555,Dee Dee,1\n", array( 'order:555:1' ), array( '' ) ),
		);
	}

	/** Re-importing a file imported before barcodes were stored backfills them, and never duplicates (extrachill#2355). */
	public function test_reimport_backfills_barcodes_without_duplicating_passes(): void {
		$csv = "Order ID,Buyer Name,Barcode\nWT-1,Jo March,WT-0001\nWT-2,Beth March,WT-0002\n";
		// The passes as an import before this change left them: same keys, no barcode.
		RsvpPassesTable::import_external_pass( $this->event, 'Jo March', "wholly_ticket:{$this->event}:attendee:WT-0001", $this->host );
		RsvpPassesTable::import_external_pass( $this->event, 'Beth March', "wholly_ticket:{$this->event}:attendee:WT-0002", $this->host, '', 'KEEP-ME' );

		$result = extrachill_events_import_ticket_spreadsheet( $this->event, $csv, $this->host, 'wholly_ticket' );

		$this->assertSame( array( 'added' => 0, 'already_listed' => 2, 'skipped' => 0 ), $result );
		$this->assertCount( 2, $this->pass_rows( $this->event ) );
		$this->assertSame( 'WT-0001', $this->pass_rows( $this->event )[0]['vendor_barcode'] );
		$this->assertSame( 'KEEP-ME', $this->pass_rows( $this->event )[1]['vendor_barcode'], 'A stored barcode is never overwritten.' );

		// A fresh import stores the barcode on the new pass.
		extrachill_events_import_ticket_spreadsheet( $this->other, $csv, $this->host, 'wholly_ticket' );
		$this->assertSame( array( 'WT-0001', 'WT-0002' ), array_column( $this->pass_rows( $this->other ), 'vendor_barcode' ) );
	}

	/** The same buyer file uploaded under two vendor labels lists each buyer once (extrachill#2370). */
	public function test_same_file_imported_under_two_vendor_labels_adds_nothing_the_second_time(): void {
		$first = extrachill_events_import_ticket_spreadsheet( $this->event, self::WHOLLY, $this->host, 'wholly_ticket' );
		$this->assertSame( array( 'added' => 6, 'already_listed' => 0, 'skipped' => 1 ), $first );

		$second = extrachill_events_import_ticket_spreadsheet( $this->event, self::WHOLLY, $this->host, 'spreadsheet' );
		$this->assertSame( array( 'added' => 0, 'already_listed' => 6, 'skipped' => 1 ), $second );
		$this->assertCount( 6, $this->pass_rows( $this->event ) );

		// And the other way round, and again: still idempotent.
		$this->assertSame( 0, extrachill_events_import_ticket_spreadsheet( $this->event, self::WHOLLY, $this->host, 'eventbrite' )['added'] );
		$this->assertSame( 0, extrachill_events_import_ticket_spreadsheet( $this->event, self::WHOLLY, $this->host, 'wholly_ticket' )['added'] );
		$this->assertCount( 6, $this->pass_rows( $this->event ) );

		// Another show is its own list.
		$this->assertSame( 6, extrachill_events_import_ticket_spreadsheet( $this->other, self::WHOLLY, $this->host, 'spreadsheet' )['added'] );
	}

	/** Barcoded tickets dedupe by barcode within the event, whatever the label or key (extrachill#2370). */
	public function test_barcoded_tickets_dedupe_by_barcode_across_vendor_labels(): void {
		$csv = "Order ID,Buyer Name,Quantity,Barcode\nWT-1,Jo March,1,WT-0001\nWT-2,Beth March,1,WT-0002\nWT-3,Amy March,1,WT-0003\nWT-4,Meg March,1,WT-0004\n";
		$this->assertSame( array( 'added' => 4, 'already_listed' => 0, 'skipped' => 0 ), extrachill_events_import_ticket_spreadsheet( $this->event, $csv, $this->host, 'wholly_ticket' ) );
		$this->assertSame( array( 'added' => 0, 'already_listed' => 4, 'skipped' => 0 ), extrachill_events_import_ticket_spreadsheet( $this->event, $csv, $this->host, 'spreadsheet' ) );

		// A different export of the same tickets (other key column, other name spelling) still matches on the barcode.
		$other = "Name,Ticket Barcode\nJO MARCH,wt-0001\nBeth M.,WT-0002\n";
		$this->assertSame( array( 'added' => 0, 'already_listed' => 2, 'skipped' => 0 ), extrachill_events_import_ticket_spreadsheet( $this->event, $other, $this->host, 'spreadsheet' ) );
		$this->assertCount( 4, $this->pass_rows( $this->event ) );
	}

	/** A different vendor's unrelated buyer on the same order number is not taken for a re-upload (extrachill#2370). */
	public function test_cross_label_order_keys_only_match_the_same_buyer(): void {
		extrachill_events_import_ticket_spreadsheet( $this->event, "Order #,Buyer Name,Quantity\n1001,Dee Dee,1\n", $this->host, 'wholly_ticket' );
		$result = extrachill_events_import_ticket_spreadsheet( $this->event, "Order #,Buyer Name,Quantity\n1001,Joey Ramone,1\n", $this->host, 'eventbrite' );
		$this->assertSame( array( 'added' => 1, 'already_listed' => 0, 'skipped' => 0 ), $result );
		$this->assertSame( array( 'Dee Dee', 'Joey Ramone' ), $this->listed_names( $this->event ) );
	}

	/** A barcode row with Quantity 2 is the barcode ticket and a "+1" companion (extrachill#2370). */
	public function test_barcode_row_with_quantity_adds_plus_n_companions(): void {
		$parsed = extrachill_events_parse_ticket_spreadsheet( "Order ID,Buyer Name,Quantity,Barcode\nWT-1,Jo March,2,WT-0001\nWT-2,Beth March,1,WT-0002\n" );
		$this->assertSame(
			array(
				array( 'key' => 'attendee:WT-0001', 'name' => 'Jo March', 'barcode' => 'WT-0001' ),
				array( 'key' => 'attendee:WT-0001:+1', 'name' => 'Jo March +1', 'barcode' => '' ),
				array( 'key' => 'attendee:WT-0002', 'name' => 'Beth March', 'barcode' => 'WT-0002' ),
			),
			$parsed['tickets']
		);

		// No order column: the row's own quantity.
		$this->assertSame( array( 'attendee:T-1', 'attendee:T-1:+1', 'attendee:T-1:+2' ), array_column( extrachill_events_parse_ticket_spreadsheet( "Name,Ticket #,Qty\nMike,T-1,3\n" )['tickets'], 'key' ) );

		// Capped like any other row.
		$this->assertCount( EXTRACHILL_EVENTS_TICKET_IMPORT_MAX_QUANTITY, extrachill_events_parse_ticket_spreadsheet( "Name,Ticket #,Qty\nMike,T-1,999\n" )['tickets'] );
	}

	/** A vendor listing one row per ticket with the order quantity repeated yields one pass per ticket (extrachill#2370). */
	public function test_one_row_per_ticket_with_repeated_order_quantity_does_not_double_count(): void {
		$csv    = "Order ID,Buyer Name,Quantity,Barcode\nWT-1,Jo March,2,WT-0001\nWT-1,Jo March,2,WT-0002\n";
		$parsed = extrachill_events_parse_ticket_spreadsheet( $csv );
		$this->assertSame( array( 'attendee:WT-0001', 'attendee:WT-0002' ), array_column( $parsed['tickets'], 'key' ) );
		$this->assertSame( array( 'WT-0001', 'WT-0002' ), array_column( $parsed['tickets'], 'barcode' ) );

		// Three tickets on the order, two rows exported: one companion, on the first row.
		$short = extrachill_events_parse_ticket_spreadsheet( "Order ID,Buyer Name,Quantity,Barcode\nWT-1,Jo March,3,WT-0001\nWT-1,Amy March,3,WT-0002\n" );
		$this->assertSame( array( 'attendee:WT-0001', 'attendee:WT-0001:+1', 'attendee:WT-0002' ), array_column( $short['tickets'], 'key' ) );
		$this->assertSame( array( 'Jo March', 'Jo March +1', 'Amy March' ), array_column( $short['tickets'], 'name' ) );

		// A refunded ticket row of the order still counts as that ticket's row.
		$refund = extrachill_events_parse_ticket_spreadsheet( "Order ID,Buyer Name,Quantity,Barcode,Status\nWT-1,Jo March,2,WT-0001,Paid\nWT-1,Jo March,2,WT-0002,Refunded\n" );
		$this->assertSame( array( 'attendee:WT-0001' ), array_column( $refund['tickets'], 'key' ) );
		$this->assertSame( 1, $refund['skipped'] );
	}

	public function test_barcode_rows_with_companions_reimport_idempotently(): void {
		$csv = "Order ID,Buyer Name,Quantity,Barcode\nWT-1,Jo March,2,WT-0001\nWT-2,Beth March,2,WT-0002\nWT-2,Beth March,2,WT-0003\n";
		$this->assertSame( array( 'added' => 4, 'already_listed' => 0, 'skipped' => 0 ), extrachill_events_import_ticket_spreadsheet( $this->event, $csv, $this->host, 'wholly_ticket' ) );
		$rows = $this->pass_rows( $this->event );
		$this->assertSame( array( 'Jo March', 'Jo March +1', 'Beth March', 'Beth March' ), array_column( $rows, 'guest_name' ) );
		$this->assertSame( "wholly_ticket:{$this->event}:attendee:WT-0001:+1", $rows[1]['idempotency_key'] );
		$this->assertNull( $rows[1]['vendor_barcode'], 'The companion carries no barcode.' );

		$this->assertSame( array( 'added' => 0, 'already_listed' => 4, 'skipped' => 0 ), extrachill_events_import_ticket_spreadsheet( $this->event, $csv, $this->host, 'wholly_ticket' ) );
		$this->assertSame( array( 'added' => 0, 'already_listed' => 4, 'skipped' => 0 ), extrachill_events_import_ticket_spreadsheet( $this->event, $csv, $this->host, 'spreadsheet' ) );
		$this->assertCount( 4, $this->pass_rows( $this->event ) );
	}

	public function test_order_report_without_attendee_ids_expands_quantity_into_plus_n_companions(): void {
		$parsed = extrachill_events_parse_eventbrite_attendees( "Order #,Buyer Name,Quantity\n555,Dee Dee,3\n" );

		$this->assertSame( array( 'order:555:1', 'order:555:2', 'order:555:3' ), array_column( $parsed['tickets'], 'key' ) );
		$this->assertSame( array( 'Dee Dee', 'Dee Dee +1', 'Dee Dee +2' ), array_column( $parsed['tickets'], 'name' ) );
	}

	public function test_unrecognized_or_empty_files_are_refused(): void {
		$error = extrachill_events_parse_eventbrite_attendees( "foo,bar\n1,2\n" );
		$this->assertSame( 'ticket_import_name_column_required', $error->get_error_code() );
		$this->assertSame( array( 'foo', 'bar' ), $error->get_error_data()['columns'] );
		$this->assertStringContainsString( 'Columns in this file: foo, bar', $error->get_error_message() );
		$this->assertSame( 'ticket_import_empty', extrachill_events_parse_eventbrite_attendees( "  \n" )->get_error_code() );
	}

	/** @dataProvider header_variants */
	public function test_header_detection_finds_name_and_quantity( string $csv, array $names ): void {
		$parsed = extrachill_events_parse_ticket_spreadsheet( $csv );
		$this->assertSame( $names, array_column( $parsed['tickets'], 'name' ) );
	}

	public static function header_variants(): array {
		return array(
			'wholly ticket buyers' => array( self::WHOLLY, array( 'Jo March', 'Jo March +1', 'Beth March', 'Amy Lawrence', 'Amy Lawrence +1', 'Amy Lawrence +2' ) ),
			'buyer + tickets'      => array( "Buyer,Tickets\nMike,2\n", array( 'Mike', 'Mike +1' ) ),
			'purchaser + qty'      => array( "Purchaser Name,Qty,Phone\nSam Cooke,1,555-1234\n", array( 'Sam Cooke' ) ),
			'first + last, semicolon' => array( "First Name;Last Name;Number of Tickets\nNina;Simone;2\n", array( 'Nina Simone', 'Nina Simone +1' ) ),
			'customer, tab'        => array( "Customer\t# of Tickets\nEtta James\t1\n", array( 'Etta James' ) ),
		);
	}

	/** A report title or blank lines above the header row are preamble (extrachill#2360). */
	public function test_title_row_and_blank_lines_above_the_header_import_buyers_with_barcodes(): void {
		$csv = "\xEF\xBB\xBFWholly Ticket Order Report\r\n\r\n,,,\r\nOrder ID,Buyer Name,Quantity,Barcode\r\nWT-1,Jo March,1,WT-0001-AB\r\nWT-2,Beth March,1,wt-0002-cd\r\n";

		$parsed = extrachill_events_parse_ticket_spreadsheet( $csv );
		$this->assertIsArray( $parsed );
		$this->assertSame( array( 'Jo March', 'Beth March' ), array_column( $parsed['tickets'], 'name' ) );
		$this->assertSame( array( 'WT-0001-AB', 'WT-0002-CD' ), array_column( $parsed['tickets'], 'barcode' ) );
		$this->assertSame( 'wholly_ticket', extrachill_events_detect_ticket_import_vendor( $csv ) );

		$result = extrachill_events_import_ticket_spreadsheet( $this->event, $csv, $this->host, 'wholly_ticket' );
		$this->assertSame( array( 'added' => 2, 'already_listed' => 0, 'skipped' => 0 ), $result );
		$this->assertSame( array( 'WT-0001-AB', 'WT-0002-CD' ), array_column( $this->pass_rows( $this->event ), 'vendor_barcode' ) );

		// Blank lines alone, semicolon separated, and a title naming no vendor.
		$this->assertSame( array( 'Nina Simone' ), array_column( extrachill_events_parse_ticket_spreadsheet( "\n\n\nFirst Name;Last Name\nNina;Simone\n" )['tickets'], 'name' ) );
		$this->assertSame( 'spreadsheet', extrachill_events_detect_ticket_import_vendor( "Box Office Export\nName,Tickets\nJo,2\n" ) );

		// A host-named column is found below a title too.
		$this->assertSame( array( 'Otis Redding' ), array_column( extrachill_events_parse_ticket_spreadsheet( "Report\nPatron,Seats\nOtis Redding,2\n", 'Patron' )['tickets'], 'name' ) );
	}

	public function test_a_file_with_a_title_but_no_recognizable_header_still_asks_for_the_name_column(): void {
		$error = extrachill_events_parse_ticket_spreadsheet( "Wholly Ticket Order Report\n\nfoo,bar\n1,2\n" );
		$this->assertInstanceOf( WP_Error::class, $error );
		$this->assertSame( 'ticket_import_name_column_required', $error->get_error_code() );
		$this->assertStringContainsString( "We couldn't tell which column has the buyer names", $error->get_error_message() );

		// A name header below the scanned lines is not taken for the header.
		$deep = str_repeat( "note\n", 12 ) . "Name\nJo\n";
		$this->assertSame( 'ticket_import_name_column_required', extrachill_events_parse_ticket_spreadsheet( $deep )->get_error_code() );
	}

	public function test_host_picks_the_name_column_when_detection_fails(): void {
		$csv = "Patron,Seats\nOtis Redding,2\n";
		$this->assertSame( 'ticket_import_name_column_required', extrachill_events_parse_ticket_spreadsheet( $csv )->get_error_code() );

		$parsed = extrachill_events_parse_ticket_spreadsheet( $csv, 'patron' );
		$this->assertSame( array( 'Otis Redding' ), array_column( $parsed['tickets'], 'name' ) );

		$missing = extrachill_events_parse_ticket_spreadsheet( $csv, 'Holder' );
		$this->assertSame( 'ticket_import_name_column_required', $missing->get_error_code() );
		$this->assertStringContainsString( 'There is no "Holder" column', $missing->get_error_message() );
	}

	public function test_wholly_ticket_import_labels_source_groups_quantity_and_reimport_adds_only_new_buyers(): void {
		$first = extrachill_events_import_ticket_spreadsheet( $this->event, self::WHOLLY, $this->host, 'wholly_ticket' );

		$this->assertSame( array( 'added' => 6, 'already_listed' => 0, 'skipped' => 1 ), $first );
		$rows = $this->pass_rows( $this->event );
		$this->assertSame( array( 'Jo March', 'Jo March +1', 'Beth March', 'Amy Lawrence', 'Amy Lawrence +1', 'Amy Lawrence +2' ), array_column( $rows, 'guest_name' ) );
		$this->assertSame( "wholly_ticket:{$this->event}:order:WT-1:1", $rows[0]['idempotency_key'] );
		$this->assertSame( "wholly_ticket:{$this->event}:order:WT-1:2", $rows[1]['idempotency_key'] );
		$this->assertSame( 'wholly_ticket', extrachill_events_pass_import_vendor( $rows[0] ) );
		$this->assertSame( 'Wholly Ticket', extrachill_events_pass_import_source_label( $rows[0] ) );
		$this->assertFalse( extrachill_events_pass_is_eventbrite_import( $rows[0] ) );
		$encoded = wp_json_encode( $rows );
		$this->assertStringNotContainsString( '@', $encoded, 'No emails stored.' );
		$this->assertDoesNotMatchRegularExpression( '/843\W*555/', $encoded, 'No phone numbers stored.' );
		$this->assertNull( $rows[0]['order_reference'] );

		// A newer export with a buyer inserted mid-file adds only the new buyer.
		$newer  = str_replace( "WT-2,", "WT-9,Meg March,meg@example.com,843-555-0199,1,Paid\nWT-2,", self::WHOLLY );
		$second = extrachill_events_import_ticket_spreadsheet( $this->event, $newer, $this->host, 'wholly_ticket' );
		$this->assertSame( array( 'added' => 1, 'already_listed' => 6, 'skipped' => 1 ), $second );
		$this->assertSame( 'Meg March', $this->listed_names( $this->event )[6] );
	}

	/**
	 * Vendor buyers go on their own named list, like add-guest-list-names
	 * with `list`, so the host screen shows "Wholly Ticket" as its own
	 * section after the guest list (extrachill#2221).
	 */
	public function test_vendor_import_puts_buyers_on_the_vendors_named_list(): void {
		extrachill_events_import_ticket_spreadsheet( $this->event, self::WHOLLY, $this->host, 'wholly_ticket' );

		$rows = $this->pass_rows( $this->event );
		$this->assertSame( array_fill( 0, 6, 'Wholly Ticket' ), array_column( $rows, 'door_list' ) );
		$this->assertSame( 'Wholly Ticket', extrachill_events_ticket_import_door_list( 'wholly_ticket' ) );
		$this->assertSame( 'Imported', extrachill_events_ticket_import_door_list( 'spreadsheet' ) );
		$this->assertSame( '', extrachill_events_ticket_import_door_list( 'ticketmaster' ) );

		// The host screen: the guest list first, then the vendor's own A to Z section.
		$door_rows   = array_map(
			static fn( array $row, int $i ) => array(
				'kind'        => 'guest',
				'pass_id'     => $i + 1,
				'guest_name'  => $row['guest_name'],
				'label'       => $row['guest_name'],
				'source_kind' => 'wholly_ticket',
				'door_list'   => $row['door_list'],
			),
			$rows,
			array_keys( $rows )
		);
		$door_rows[] = array( 'kind' => 'guest', 'pass_id' => 99, 'guest_name' => 'Zoe Comp', 'label' => 'Zoe Comp', 'source_kind' => 'guest_list', 'door_list' => '' );
		$sections    = extrachill_events_door_list_sections( $door_rows );

		$this->assertSame( array( 'guest_list', 'list' ), array_column( $sections, 'kind' ) );
		$this->assertSame( 'Wholly Ticket', $sections[1]['name'] );
		$this->assertSame( array( 'Zoe Comp' ), array_column( $sections[0]['rows'], 'guest_name' ) );
		$this->assertSame( array( 'Amy Lawrence', 'Amy Lawrence +1', 'Amy Lawrence +2', 'Beth March', 'Jo March', 'Jo March +1' ), array_column( $sections[1]['rows'], 'guest_name' ) );

		// Eventbrite imports keep their own Eventbrite section.
		extrachill_events_import_eventbrite_attendees( $this->other, self::SUMMARY, $this->host );
		$this->assertSame( 'Eventbrite', $this->pass_rows( $this->other )[0]['door_list'] );
	}

	public function test_orderless_rows_reimport_idempotently_when_rows_shift(): void {
		$csv = "Name,Qty\nMike,2\nAnn,1\n";
		$this->assertSame( 3, extrachill_events_import_ticket_spreadsheet( $this->event, $csv, $this->host, 'spreadsheet' )['added'] );
		$again = extrachill_events_import_ticket_spreadsheet( $this->event, "Name,Qty\nZed,1\nMike,2\nAnn,1\n", $this->host, 'spreadsheet' );
		$this->assertSame( array( 'added' => 1, 'already_listed' => 3, 'skipped' => 0 ), $again );
		$this->assertSame( 'Imported', extrachill_events_pass_import_source_label( $this->pass_rows( $this->event )[0] ) );
	}

	public function test_unknown_vendor_is_refused(): void {
		$this->assertSame( 'invalid_import_vendor', extrachill_events_import_ticket_spreadsheet( $this->event, self::WHOLLY, $this->host, 'ticketmaster' )->get_error_code() );
		$this->assertSame( array(), $this->pass_rows( $this->event ) );
	}

	public function test_panel_imports_a_wholly_ticket_spreadsheet(): void {
		$query = extrachill_events_eventbrite_import_summary( $this->event, self::WHOLLY, 'door_list', 'wholly_ticket' );
		$this->assertSame( array( 'ec_eventbrite_imported' => '6.0.1' ), $query );
		$this->assertStringStartsWith( "wholly_ticket:{$this->event}:", $this->pass_rows( $this->event )[0]['idempotency_key'] );
		$html = $this->render_panel( $query );
		$this->assertStringContainsString( 'value="wholly_ticket"', $html );
		$this->assertStringContainsString( 'name="name_column"', $html );
	}

	public function test_import_adds_passes_without_emails_and_reimport_only_adds_new(): void {
		$this->record_purges();
		$first = extrachill_events_import_eventbrite_attendees( $this->event, self::SUMMARY, $this->host );

		$this->assertSame( array( 'added' => 3, 'already_listed' => 0, 'skipped' => 1 ), $first );
		$rows = $this->pass_rows( $this->event );
		$this->assertSame( "eventbrite:{$this->event}:attendee:9001", $rows[0]['idempotency_key'] );
		$this->assertSame( 'Ada Lovelace', $rows[0]['guest_name'] );
		$this->assertSame( 'active', $rows[0]['status'] );
		$this->assertSame( $this->host, $rows[0]['issued_by_user_id'] );
		$this->assertNull( $rows[0]['order_reference'], 'Imported passes must not look like Extra Chill ticket sales.' );
		$this->assertStringNotContainsString( '@', wp_json_encode( $rows ) );
		$this->assertTrue( extrachill_events_pass_is_eventbrite_import( $rows[0] ) );
		$this->assertSame( array( $this->event ), $this->purged );

		$newer  = self::SUMMARY . "444,2026-11-04,Dot,New,d@example.com,1,GA,9005,Attending\r\n";
		$second = extrachill_events_import_eventbrite_attendees( $this->event, $newer, $this->host );
		$this->assertSame( array( 'added' => 1, 'already_listed' => 3, 'skipped' => 1 ), $second );
		$this->assertCount( 4, $this->pass_rows( $this->event ) );
	}

	public function test_venue_list_requires_explicit_consent_columns(): void {
		$result = extrachill_events_import_eventbrite_attendees( $this->event, self::SUMMARY, $this->host, 'venue_list' );
		$this->assertSame( 'eventbrite_consent_columns_required', $result->get_error_code() );
		$this->assertSame( array(), $this->queued_mail );
		$this->assertSame( array(), $this->pass_rows( $this->event ) );
	}

	public function test_venue_list_filters_consent_and_only_requests_confirmation(): void {
		delete_post_meta( $this->event, EXTRACHILL_EVENTS_PERK_ENABLED_META ); // List import does not require door-list perks.
		$csv = $this->venue_list_csv();
		$result = extrachill_events_import_eventbrite_attendees( $this->event, $csv, $this->host, 'venue_list' );
		$this->assertSame( array( 'imported' => 1, 'skipped_no_consent' => 2, 'skipped_unsubscribed' => 1, 'already_subscribed' => 1, 'skipped_duplicate' => 1, 'failed' => 0 ), $result );
		$this->assertSame( array( 'ada@example.com' ), $this->mail_recipients() );
		$this->assertSame( 'Confirm to get LO-Fi Brewing show updates', $this->queued_mail[0]['subject'] );
		$this->assertStringContainsString( 'Eventbrite', $this->queued_mail[0]['context']['body_html'] );
		$ada = get_user_by( 'email', 'ada@example.com' );
		$this->assertFalse( extrachill_users_entity_subscription_status( $ada->ID, 'venue_show_updates', 'venue', $this->venue->slug )['subscribed'], 'Nobody joins the list until they confirm.' );
		$this->assertSame( array(), $this->pass_rows( $this->event ) );
	}

	public function test_panel_routes_venue_list_and_displays_all_six_counts_without_a_door_list(): void {
		delete_post_meta( $this->event, EXTRACHILL_EVENTS_PERK_ENABLED_META );
		$csv = $this->venue_list_csv();
		$csv .= "invalid,Yes,No\nother-invalid,Yes,No\n";

		$query = $this->panel_import( $csv, 'venue_list' );

		$this->assertSame( array( 'ec_eventbrite_imported' => '1.2.1.1.1.2' ), $query );
		$this->assertSame( array( 'ada@example.com' ), $this->mail_recipients() );
		$this->assertSame( array(), $this->pass_rows( $this->event ) );
		$html = $this->render_panel( $query );
		$this->assertStringContainsString( 'confirmation requests: 1; skipped without consent: 2; skipped as unsubscribed: 1; already subscribed: 1; skipped as duplicates: 1; failed: 2', $html );
		$this->assertStringContainsString( 'value="venue_list"', $html );
		$this->assertStringNotContainsString( 'value="door_list"', $html );
	}

	public function test_panel_preserves_the_door_list_summary(): void {
		$query = $this->panel_import( self::SUMMARY, 'door_list' );

		$this->assertSame( array( 'ec_eventbrite_imported' => '3.0.1' ), $query );
		$html = $this->render_panel( $query );
		$this->assertStringContainsString( '3 added to the door list, 0 already there, 1 skipped', $html );
		$this->assertStringContainsString( 'value="door_list"', $html );
		$this->assertStringContainsString( 'value="venue_list"', $html );
	}

	public function test_panel_refuses_venue_list_import_without_door_list_permission(): void {
		$this->expectException( WPDieException::class );
		$this->expectExceptionCode( 403 );
		$this->expectExceptionMessage( 'You are not authorized to manage this event' );

		try {
			$this->panel_import( $this->venue_list_csv(), 'venue_list', false );
		} finally {
			$this->assertSame( array(), $this->queued_mail );
		}
	}

	public function test_panel_shows_the_backend_missing_consent_message(): void {
		$this->expectException( WPDieException::class );
		$this->expectExceptionCode( 400 );
		$this->expectExceptionMessage( 'Nobody imported: venue-list import requires Email, Wants Organizer Email (or Email Opt-In), and Unsubscribed columns.' );
		$this->panel_import( self::SUMMARY, 'venue_list' );
	}

	public function test_eventbrite_template_uses_only_allowed_theme_classes(): void {
		$html = $this->render_panel( array( 'ec_eventbrite_imported' => '1.2.3.4.5.6' ) ) . $this->render_panel( array( 'ec_eventbrite_imported' => '1.2.3' ) );
		preg_match_all( '/\bclass="([^"]+)"/', $html, $matches );
		$classes = preg_split( '/\s+/', implode( ' ', $matches[1] ) );

		// The submit matches the host screen's other primary buttons (extrachill#2221).
		$this->assertContains( 'button-primary', $classes );
		$this->assertSame( array(), array_values( array_diff( $classes, array( 'button-primary', 'button-medium', 'notice', 'notice-info', 'notice-success' ) ) ) );
	}

	/** Import through the host screen's form handler, as the host or a member with no say over the show. */
	private function panel_import( string $csv, string $mode, bool $authorized = true ): array {
		wp_set_current_user( $authorized ? $this->host : $this->create_user() );
		return extrachill_events_eventbrite_import_summary( $this->event, $csv, $mode );
	}

	private function render_panel( array $query ): string {
		$event_id = $this->event;
		$previous = $_GET;
		$_GET     = $query;
		ob_start();
		try {
			include EXTRACHILL_EVENTS_PLUGIN_DIR . 'templates/eventbrite-import.php';
			return ob_get_contents();
		} finally {
			ob_end_clean();
			$_GET = $previous;
		}
	}

	public function test_import_needs_a_door_list(): void {
		delete_post_meta( $this->event, EXTRACHILL_EVENTS_PERK_ENABLED_META );
		$this->assertSame( 'guest_list_unavailable', extrachill_events_import_eventbrite_attendees( $this->event, self::SUMMARY, $this->host )->get_error_code() );
		$this->assertSame( array(), $this->pass_rows( $this->event ) );
	}
}
