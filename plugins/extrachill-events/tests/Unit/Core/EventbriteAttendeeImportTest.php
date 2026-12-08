<?php
/**
 * Eventbrite attendee import tests.
 *
 * @package ExtraChillEvents\Tests
 */

// phpcs:disable -- Test doubles and WordPress stubs.

namespace {
	// Every double is guarded: the default suite also loads the real
	// inc/core/local-scene-digest.php (extrachill_events_digest_scope) and
	// other suites' WordPress stubs, so an unguarded redeclare is fatal.
	foreach ( array(
		'extrachill_events_perk_enabled'                     => static fn( $id ) => ! empty( $GLOBALS['eb_perk'] ),
		'extrachill_cache_purge_post'                        => static function ( $id ) { $GLOBALS['eb_purged'][] = $id; },
		'wp_get_post_terms'                                  => static fn( $id, $taxonomy ) => array( (object) array( 'slug' => 'lofi', 'name' => 'LO-Fi Brewing' ) ),
		'is_email'                                           => static fn( $email ) => filter_var( $email, FILTER_VALIDATE_EMAIL ),
		'get_user_by'                                        => static fn( $field, $email ) => 'already@example.com' === $email ? (object) array( 'ID' => 8 ) : false,
		'extrachill_events_digest_scope'                     => static fn( $scope ) => array( 'entity' => 'venue_show_updates', 'taxonomy' => 'venue' ),
		'extrachill_users_entity_subscription_status'        => static fn( ...$args ) => array( 'subscribed' => true ),
		'extrachill_events_guest_subscribe_local_scene_digest' => static function ( ...$args ) { $GLOBALS['eb_requests'][] = $args; return array( 'status' => 'check_inbox' ); },
	) as $name => $impl ) {
		if ( ! function_exists( $name ) ) {
			$GLOBALS['eb_impl'][ $name ] = $impl;
			eval( "function {$name}( ...\$a ) { return ( \$GLOBALS['eb_impl']['{$name}'] )( ...\$a ); }" );
		}
	}

	/** Pass-table fake: answers the existing-key lookup and records inserts. */
	final class EventbriteImportWpdb {
		public $prefix = 'wp_';
		public $rows   = array();
		public function prepare( $sql, ...$args ) {
			return array( $sql, $args );
		}
		/**
		 * Existing-pass lookups: OR'd `( col = %x AND ... )` groups over
		 * event_id, idempotency_key, guest_name and vendor_barcode.
		 */
		public function get_var( $query ) {
			list( $sql, $args ) = $query;
			preg_match( '/WHERE (.+?) LIMIT/', $sql, $where );
			$groups = array();
			foreach ( explode( ' OR ', $where[1] ) as $group ) {
				preg_match_all( '/(\w+) = %[ds]/', $group, $columns );
				$criteria = array();
				foreach ( $columns[1] as $column ) {
					$criteria[ $column ] = array_shift( $args );
				}
				$groups[] = $criteria;
			}
			foreach ( $this->rows as $index => $row ) {
				foreach ( $groups as $criteria ) {
					foreach ( $criteria as $column => $value ) {
						if ( ( $row[ $column ] ?? null ) !== $value ) {
							continue 2;
						}
					}
					return $index + 1;
				}
			}
			return null;
		}
		public function insert( $table, $data ) {
			$this->rows[] = $data;
			return 1;
		}
		/** Row IDs are positions + 1; a null in WHERE means IS NULL, as in wpdb. */
		public function update( $table, $data, $where ) {
			$count = 0;
			foreach ( $this->rows as $index => $row ) {
				foreach ( $where as $column => $value ) {
					$current = 'id' === $column ? $index + 1 : ( $row[ $column ] ?? null );
					if ( null === $value ? null !== $current : $current !== $value ) {
						continue 2;
					}
				}
				$this->rows[ $index ] = array_merge( $row, $data );
				++$count;
			}
			return $count;
		}
	}

	require_once dirname( __DIR__, 3 ) . '/inc/core/RsvpPassesTable.php';
	require_once dirname( __DIR__, 3 ) . '/inc/core/guest-list-sort.php';
	require_once dirname( __DIR__, 3 ) . '/inc/core/eventbrite-attendee-import.php';
	require_once dirname( __DIR__, 2 ) . '/fixtures/eventbrite-import-panel.php';
}

namespace ExtraChillEvents\Tests\Unit\Core {
	use PHPUnit\Framework\TestCase;

	final class EventbriteAttendeeImportTest extends TestCase {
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

		protected function setUp(): void {
			$GLOBALS['wpdb']      = new \EventbriteImportWpdb();
			$GLOBALS['eb_perk']   = true;
			$GLOBALS['eb_purged'] = array();
		}

		/** Add a file on the setup screen detects the vendor (extrachill#2231). */
		public function test_add_a_file_detects_the_ticket_vendor() {
			$this->assertSame( 'eventbrite', extrachill_events_detect_ticket_import_vendor( self::SUMMARY ), 'Eventbrite attendee summary columns.' );
			$this->assertSame( 'wholly_ticket', extrachill_events_detect_ticket_import_vendor( "Wholly Ticket Order,Buyer Name,Quantity\nWT-1,Jo,2\n" ) );
			$this->assertSame( 'spreadsheet', extrachill_events_detect_ticket_import_vendor( self::WHOLLY ), 'Any buyer spreadsheet with a name and an order column.' );
			$this->assertSame( 'spreadsheet', extrachill_events_detect_ticket_import_vendor( "Name;Tickets\nJo;2\n" ), 'Semicolon separated.' );
			$this->assertSame( '', extrachill_events_detect_ticket_import_vendor( "Name\nJo March\nBeth March\n" ), 'A plain list of names stays a list of names.' );
			$this->assertSame( '', extrachill_events_detect_ticket_import_vendor( "Jo March\nBeth March\n" ) );
			$this->assertSame( '', extrachill_events_detect_ticket_import_vendor( '' ) );
		}

		public function test_attendee_summary_yields_one_ticket_per_attending_row() {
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
		public function test_vendor_barcode_column_is_kept_on_each_ticket( string $csv, array $keys, array $barcodes ) {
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
		public function test_reimport_backfills_barcodes_without_duplicating_passes() {
			$csv = "Order ID,Buyer Name,Barcode\nWT-1,Jo March,WT-0001\nWT-2,Beth March,WT-0002\n";
			// The passes as an import before this change left them: same keys, no barcode.
			$GLOBALS['wpdb']->rows = array(
				array( 'event_id' => 42, 'guest_name' => 'Jo March', 'idempotency_key' => 'wholly_ticket:42:attendee:WT-0001' ),
				array( 'event_id' => 42, 'guest_name' => 'Beth March', 'idempotency_key' => 'wholly_ticket:42:attendee:WT-0002', 'vendor_barcode' => 'KEEP-ME' ),
			);

			$result = extrachill_events_import_ticket_spreadsheet( 42, $csv, 7, 'wholly_ticket' );

			$this->assertSame( array( 'added' => 0, 'already_listed' => 2, 'skipped' => 0 ), $result );
			$this->assertCount( 2, $GLOBALS['wpdb']->rows );
			$this->assertSame( 'WT-0001', $GLOBALS['wpdb']->rows[0]['vendor_barcode'] );
			$this->assertSame( 'KEEP-ME', $GLOBALS['wpdb']->rows[1]['vendor_barcode'], 'A stored barcode is never overwritten.' );

			// A fresh import stores the barcode on the new pass.
			$GLOBALS['wpdb']->rows = array();
			extrachill_events_import_ticket_spreadsheet( 42, $csv, 7, 'wholly_ticket' );
			$this->assertSame( array( 'WT-0001', 'WT-0002' ), array_column( $GLOBALS['wpdb']->rows, 'vendor_barcode' ) );
		}

		/** The same buyer file uploaded under two vendor labels lists each buyer once (extrachill#2370). */
		public function test_same_file_imported_under_two_vendor_labels_adds_nothing_the_second_time() {
			$first = extrachill_events_import_ticket_spreadsheet( 42, self::WHOLLY, 7, 'wholly_ticket' );
			$this->assertSame( array( 'added' => 6, 'already_listed' => 0, 'skipped' => 1 ), $first );

			$second = extrachill_events_import_ticket_spreadsheet( 42, self::WHOLLY, 7, 'spreadsheet' );
			$this->assertSame( array( 'added' => 0, 'already_listed' => 6, 'skipped' => 1 ), $second );
			$this->assertCount( 6, $GLOBALS['wpdb']->rows );

			// And the other way round, and again: still idempotent.
			$this->assertSame( 0, extrachill_events_import_ticket_spreadsheet( 42, self::WHOLLY, 7, 'eventbrite' )['added'] );
			$this->assertSame( 0, extrachill_events_import_ticket_spreadsheet( 42, self::WHOLLY, 7, 'wholly_ticket' )['added'] );
			$this->assertCount( 6, $GLOBALS['wpdb']->rows );

			// Another show is its own list.
			$this->assertSame( 6, extrachill_events_import_ticket_spreadsheet( 43, self::WHOLLY, 7, 'spreadsheet' )['added'] );
		}

		/** Barcoded tickets dedupe by barcode within the event, whatever the label or key (extrachill#2370). */
		public function test_barcoded_tickets_dedupe_by_barcode_across_vendor_labels() {
			$csv = "Order ID,Buyer Name,Quantity,Barcode\nWT-1,Jo March,1,WT-0001\nWT-2,Beth March,1,WT-0002\nWT-3,Amy March,1,WT-0003\nWT-4,Meg March,1,WT-0004\n";
			$this->assertSame( array( 'added' => 4, 'already_listed' => 0, 'skipped' => 0 ), extrachill_events_import_ticket_spreadsheet( 42, $csv, 7, 'wholly_ticket' ) );
			$this->assertSame( array( 'added' => 0, 'already_listed' => 4, 'skipped' => 0 ), extrachill_events_import_ticket_spreadsheet( 42, $csv, 7, 'spreadsheet' ) );

			// A different export of the same tickets (other key column, other name spelling) still matches on the barcode.
			$other = "Name,Ticket Barcode\nJO MARCH,wt-0001\nBeth M.,WT-0002\n";
			$this->assertSame( array( 'added' => 0, 'already_listed' => 2, 'skipped' => 0 ), extrachill_events_import_ticket_spreadsheet( 42, $other, 7, 'spreadsheet' ) );
			$this->assertCount( 4, $GLOBALS['wpdb']->rows );
		}

		/** A different vendor's unrelated buyer on the same order number is not taken for a re-upload (extrachill#2370). */
		public function test_cross_label_order_keys_only_match_the_same_buyer() {
			extrachill_events_import_ticket_spreadsheet( 42, "Order #,Buyer Name,Quantity\n1001,Dee Dee,1\n", 7, 'wholly_ticket' );
			$result = extrachill_events_import_ticket_spreadsheet( 42, "Order #,Buyer Name,Quantity\n1001,Joey Ramone,1\n", 7, 'eventbrite' );
			$this->assertSame( array( 'added' => 1, 'already_listed' => 0, 'skipped' => 0 ), $result );
			$this->assertSame( array( 'Dee Dee', 'Joey Ramone' ), array_column( $GLOBALS['wpdb']->rows, 'guest_name' ) );
		}

		/** A barcode row with Quantity 2 is the barcode ticket and a "+1" companion (extrachill#2370). */
		public function test_barcode_row_with_quantity_adds_plus_n_companions() {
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
		public function test_one_row_per_ticket_with_repeated_order_quantity_does_not_double_count() {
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

		public function test_barcode_rows_with_companions_reimport_idempotently() {
			$csv = "Order ID,Buyer Name,Quantity,Barcode\nWT-1,Jo March,2,WT-0001\nWT-2,Beth March,2,WT-0002\nWT-2,Beth March,2,WT-0003\n";
			$this->assertSame( array( 'added' => 4, 'already_listed' => 0, 'skipped' => 0 ), extrachill_events_import_ticket_spreadsheet( 42, $csv, 7, 'wholly_ticket' ) );
			$rows = $GLOBALS['wpdb']->rows;
			$this->assertSame( array( 'Jo March', 'Jo March +1', 'Beth March', 'Beth March' ), array_column( $rows, 'guest_name' ) );
			$this->assertSame( 'wholly_ticket:42:attendee:WT-0001:+1', $rows[1]['idempotency_key'] );
			$this->assertArrayNotHasKey( 'vendor_barcode', $rows[1], 'The companion carries no barcode.' );

			$this->assertSame( array( 'added' => 0, 'already_listed' => 4, 'skipped' => 0 ), extrachill_events_import_ticket_spreadsheet( 42, $csv, 7, 'wholly_ticket' ) );
			$this->assertSame( array( 'added' => 0, 'already_listed' => 4, 'skipped' => 0 ), extrachill_events_import_ticket_spreadsheet( 42, $csv, 7, 'spreadsheet' ) );
			$this->assertCount( 4, $GLOBALS['wpdb']->rows );
		}

		public function test_order_report_without_attendee_ids_expands_quantity_into_plus_n_companions() {
			$parsed = extrachill_events_parse_eventbrite_attendees( "Order #,Buyer Name,Quantity\n555,Dee Dee,3\n" );

			$this->assertSame( array( 'order:555:1', 'order:555:2', 'order:555:3' ), array_column( $parsed['tickets'], 'key' ) );
			$this->assertSame( array( 'Dee Dee', 'Dee Dee +1', 'Dee Dee +2' ), array_column( $parsed['tickets'], 'name' ) );
		}

		public function test_unrecognized_or_empty_files_are_refused() {
			$error = extrachill_events_parse_eventbrite_attendees( "foo,bar\n1,2\n" );
			$this->assertSame( 'ticket_import_name_column_required', $error->get_error_code() );
			$this->assertSame( array( 'foo', 'bar' ), $error->get_error_data()['columns'] );
			$this->assertStringContainsString( 'Columns in this file: foo, bar', $error->get_error_message() );
			$this->assertSame( 'ticket_import_empty', extrachill_events_parse_eventbrite_attendees( "  \n" )->get_error_code() );
		}

		/** @dataProvider header_variants */
		public function test_header_detection_finds_name_and_quantity( string $csv, array $names ) {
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
		public function test_title_row_and_blank_lines_above_the_header_import_buyers_with_barcodes() {
			$csv = "\xEF\xBB\xBFWholly Ticket Order Report\r\n\r\n,,,\r\nOrder ID,Buyer Name,Quantity,Barcode\r\nWT-1,Jo March,1,WT-0001-AB\r\nWT-2,Beth March,1,wt-0002-cd\r\n";

			$parsed = extrachill_events_parse_ticket_spreadsheet( $csv );
			$this->assertIsArray( $parsed );
			$this->assertSame( array( 'Jo March', 'Beth March' ), array_column( $parsed['tickets'], 'name' ) );
			$this->assertSame( array( 'WT-0001-AB', 'WT-0002-CD' ), array_column( $parsed['tickets'], 'barcode' ) );
			$this->assertSame( 'wholly_ticket', extrachill_events_detect_ticket_import_vendor( $csv ) );

			$result = extrachill_events_import_ticket_spreadsheet( 42, $csv, 7, 'wholly_ticket' );
			$this->assertSame( array( 'added' => 2, 'already_listed' => 0, 'skipped' => 0 ), $result );
			$this->assertSame( array( 'WT-0001-AB', 'WT-0002-CD' ), array_column( $GLOBALS['wpdb']->rows, 'vendor_barcode' ) );

			// Blank lines alone, semicolon separated, and a title naming no vendor.
			$this->assertSame( array( 'Nina Simone' ), array_column( extrachill_events_parse_ticket_spreadsheet( "\n\n\nFirst Name;Last Name\nNina;Simone\n" )['tickets'], 'name' ) );
			$this->assertSame( 'spreadsheet', extrachill_events_detect_ticket_import_vendor( "Box Office Export\nName,Tickets\nJo,2\n" ) );

			// A host-named column is found below a title too.
			$this->assertSame( array( 'Otis Redding' ), array_column( extrachill_events_parse_ticket_spreadsheet( "Report\nPatron,Seats\nOtis Redding,2\n", 'Patron' )['tickets'], 'name' ) );
		}

		public function test_a_file_with_a_title_but_no_recognizable_header_still_asks_for_the_name_column() {
			$error = extrachill_events_parse_ticket_spreadsheet( "Wholly Ticket Order Report\n\nfoo,bar\n1,2\n" );
			$this->assertInstanceOf( \WP_Error::class, $error );
			$this->assertSame( 'ticket_import_name_column_required', $error->get_error_code() );
			$this->assertStringContainsString( "We couldn't tell which column has the buyer names", $error->get_error_message() );

			// A name header below the scanned lines is not taken for the header.
			$deep = str_repeat( "note\n", 12 ) . "Name\nJo\n";
			$this->assertSame( 'ticket_import_name_column_required', extrachill_events_parse_ticket_spreadsheet( $deep )->get_error_code() );
		}

		public function test_host_picks_the_name_column_when_detection_fails() {
			$csv = "Patron,Seats\nOtis Redding,2\n";
			$this->assertSame( 'ticket_import_name_column_required', extrachill_events_parse_ticket_spreadsheet( $csv )->get_error_code() );

			$parsed = extrachill_events_parse_ticket_spreadsheet( $csv, 'patron' );
			$this->assertSame( array( 'Otis Redding' ), array_column( $parsed['tickets'], 'name' ) );

			$missing = extrachill_events_parse_ticket_spreadsheet( $csv, 'Holder' );
			$this->assertSame( 'ticket_import_name_column_required', $missing->get_error_code() );
			$this->assertStringContainsString( 'There is no "Holder" column', $missing->get_error_message() );
		}

		public function test_wholly_ticket_import_labels_source_groups_quantity_and_reimport_adds_only_new_buyers() {
			$first = extrachill_events_import_ticket_spreadsheet( 42, self::WHOLLY, 7, 'wholly_ticket' );

			$this->assertSame( array( 'added' => 6, 'already_listed' => 0, 'skipped' => 1 ), $first );
			$rows = $GLOBALS['wpdb']->rows;
			$this->assertSame( array( 'Jo March', 'Jo March +1', 'Beth March', 'Amy Lawrence', 'Amy Lawrence +1', 'Amy Lawrence +2' ), array_column( $rows, 'guest_name' ) );
			$this->assertSame( 'wholly_ticket:42:order:WT-1:1', $rows[0]['idempotency_key'] );
			$this->assertSame( 'wholly_ticket:42:order:WT-1:2', $rows[1]['idempotency_key'] );
			$this->assertSame( 'wholly_ticket', extrachill_events_pass_import_vendor( $rows[0] ) );
			$this->assertSame( 'Wholly Ticket', extrachill_events_pass_import_source_label( $rows[0] ) );
			$this->assertFalse( extrachill_events_pass_is_eventbrite_import( $rows[0] ) );
			$encoded = wp_json_encode( $rows );
			$this->assertStringNotContainsString( '@', $encoded, 'No emails stored.' );
			$this->assertStringNotContainsString( '843', $encoded, 'No phone numbers stored.' );
			$this->assertArrayNotHasKey( 'order_reference', $rows[0] );

			// A newer export with a buyer inserted mid-file adds only the new buyer.
			$newer  = str_replace( "WT-2,", "WT-9,Meg March,meg@example.com,843-555-0199,1,Paid\nWT-2,", self::WHOLLY );
			$second = extrachill_events_import_ticket_spreadsheet( 42, $newer, 7, 'wholly_ticket' );
			$this->assertSame( array( 'added' => 1, 'already_listed' => 6, 'skipped' => 1 ), $second );
			$this->assertSame( 'Meg March', end( $GLOBALS['wpdb']->rows )['guest_name'] );
		}

		/**
		 * Vendor buyers go on their own named list, like add-guest-list-names
		 * with `list`, so the host screen shows "Wholly Ticket" as its own
		 * section after the guest list (extrachill#2221).
		 */
		public function test_vendor_import_puts_buyers_on_the_vendors_named_list() {
			extrachill_events_import_ticket_spreadsheet( 42, self::WHOLLY, 7, 'wholly_ticket' );

			$rows = $GLOBALS['wpdb']->rows;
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
			$GLOBALS['wpdb']->rows = array();
			extrachill_events_import_eventbrite_attendees( 42, self::SUMMARY, 7 );
			$this->assertSame( 'Eventbrite', $GLOBALS['wpdb']->rows[0]['door_list'] );
		}

		public function test_orderless_rows_reimport_idempotently_when_rows_shift() {
			$csv = "Name,Qty\nMike,2\nAnn,1\n";
			$this->assertSame( 3, extrachill_events_import_ticket_spreadsheet( 42, $csv, 7, 'spreadsheet' )['added'] );
			$again = extrachill_events_import_ticket_spreadsheet( 42, "Name,Qty\nZed,1\nMike,2\nAnn,1\n", 7, 'spreadsheet' );
			$this->assertSame( array( 'added' => 1, 'already_listed' => 3, 'skipped' => 0 ), $again );
			$this->assertSame( 'Imported', extrachill_events_pass_import_source_label( $GLOBALS['wpdb']->rows[0] ) );
		}

		public function test_unknown_vendor_is_refused() {
			$this->assertSame( 'invalid_import_vendor', extrachill_events_import_ticket_spreadsheet( 42, self::WHOLLY, 7, 'ticketmaster' )->get_error_code() );
			$this->assertSame( array(), $GLOBALS['wpdb']->rows );
		}

		public function test_panel_imports_a_wholly_ticket_spreadsheet(): void {
			$GLOBALS['eb_panel_authorized']      = true;
			$GLOBALS['ec_test_ability_resolver'] = static fn( $name ) => new \EventbritePanelAbility( $GLOBALS['eb_panel_abilities'][ $name ] );
			try {
				$query = extrachill_events_eventbrite_import_summary( 42, self::WHOLLY, 'door_list', 'wholly_ticket' );
			} finally {
				unset( $GLOBALS['eb_panel_authorized'], $GLOBALS['ec_test_ability_resolver'] );
			}
			$this->assertSame( array( 'ec_eventbrite_imported' => '6.0.1' ), $query );
			$this->assertStringStartsWith( 'wholly_ticket:42:', $GLOBALS['wpdb']->rows[0]['idempotency_key'] );
			$html = $this->render_panel( $query );
			$this->assertStringContainsString( 'value="wholly_ticket"', $html );
			$this->assertStringContainsString( 'name="name_column"', $html );
		}

		public function test_import_adds_passes_without_emails_and_reimport_only_adds_new() {
			$first = extrachill_events_import_eventbrite_attendees( 42, self::SUMMARY, 7 );

			$this->assertSame( array( 'added' => 3, 'already_listed' => 0, 'skipped' => 1 ), $first );
			$rows = $GLOBALS['wpdb']->rows;
			$this->assertSame( 'eventbrite:42:attendee:9001', $rows[0]['idempotency_key'] );
			$this->assertSame( 'Ada Lovelace', $rows[0]['guest_name'] );
			$this->assertSame( 'active', $rows[0]['status'] );
			$this->assertSame( 7, $rows[0]['issued_by_user_id'] );
			$this->assertArrayNotHasKey( 'order_reference', $rows[0], 'Imported passes must not look like Extra Chill ticket sales.' );
			$this->assertStringNotContainsString( '@', wp_json_encode( $rows ) );
			$this->assertTrue( extrachill_events_pass_is_eventbrite_import( $rows[0] ) );
			$this->assertSame( array( 42 ), $GLOBALS['eb_purged'] );

			$newer  = self::SUMMARY . "444,2026-11-04,Dot,New,d@example.com,1,GA,9005,Attending\r\n";
			$second = extrachill_events_import_eventbrite_attendees( 42, $newer, 7 );
			$this->assertSame( array( 'added' => 1, 'already_listed' => 3, 'skipped' => 1 ), $second );
			$this->assertCount( 4, $GLOBALS['wpdb']->rows );
		}

		public function test_venue_list_requires_explicit_consent_columns() {
			$GLOBALS['eb_requests'] = array();
			$result = extrachill_events_import_eventbrite_attendees( 42, self::SUMMARY, 7, 'venue_list' );
			$this->assertSame( 'eventbrite_consent_columns_required', $result->get_error_code() );
			$this->assertSame( array(), $GLOBALS['eb_requests'] );
			$this->assertSame( array(), $GLOBALS['wpdb']->rows );
		}

		public function test_venue_list_filters_consent_and_only_requests_confirmation() {
			$GLOBALS['eb_perk'] = false; // List import does not require door-list perks.
			$GLOBALS['eb_requests'] = array();
			$csv = file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/eventbrite-venue-list.csv' );
			$result = extrachill_events_import_eventbrite_attendees( 42, $csv, 7, 'venue_list' );
			$this->assertSame( array( 'imported' => 1, 'skipped_no_consent' => 2, 'skipped_unsubscribed' => 1, 'already_subscribed' => 1, 'skipped_duplicate' => 1, 'failed' => 0 ), $result );
			$this->assertSame( array( array( 'lofi', 'ada@example.com', array( 'eventbrite_import' => true ), 'venue' ) ), $GLOBALS['eb_requests'] );
			$this->assertSame( array(), $GLOBALS['wpdb']->rows );
		}

		public function test_panel_routes_venue_list_and_displays_all_six_counts_without_a_door_list(): void {
			$GLOBALS['eb_perk']     = false;
			$GLOBALS['eb_requests'] = array();
			$csv = file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/eventbrite-venue-list.csv' );
			$csv .= "invalid,Yes,No\nother-invalid,Yes,No\n";

			$query = $this->panel_import( $csv, 'venue_list' );

			$this->assertSame( array( 'ec_eventbrite_imported' => '1.2.1.1.1.2' ), $query );
			$this->assertCount( 1, $GLOBALS['eb_requests'] );
			$this->assertSame( array(), $GLOBALS['wpdb']->rows );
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
			$GLOBALS['eb_requests'] = array();
			$this->expectException( \EventbritePanelDie::class );
			$this->expectExceptionCode( 403 );
			$this->expectExceptionMessage( 'You are not authorized to manage this event' );

			try {
				$this->panel_import( file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/eventbrite-venue-list.csv' ), 'venue_list', false );
			} finally {
				$this->assertSame( array(), $GLOBALS['eb_requests'] );
			}
		}

		public function test_panel_shows_the_backend_missing_consent_message(): void {
			$this->expectException( \EventbritePanelDie::class );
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

		private function panel_import( string $csv, string $mode, bool $authorized = true ): array {
			$GLOBALS['eb_panel_authorized']     = $authorized;
			$GLOBALS['ec_test_ability_resolver'] = static fn( $name ) => new \EventbritePanelAbility( $GLOBALS['eb_panel_abilities'][ $name ] );
			try {
				return extrachill_events_eventbrite_import_summary( 42, $csv, $mode );
			} finally {
				unset( $GLOBALS['eb_panel_authorized'], $GLOBALS['ec_test_ability_resolver'] );
			}
		}

		private function render_panel( array $query ): string {
			$event_id = 42;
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

		public function test_import_needs_a_door_list() {
			$GLOBALS['eb_perk'] = false;
			$this->assertSame( 'guest_list_unavailable', extrachill_events_import_eventbrite_attendees( 42, self::SUMMARY, 7 )->get_error_code() );
			$this->assertSame( array(), $GLOBALS['wpdb']->rows );
		}
	}
}
