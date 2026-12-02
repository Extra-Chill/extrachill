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
		public function get_var( $query ) {
			list( , $args ) = $query;
			foreach ( $this->rows as $row ) {
				if ( $row['event_id'] === $args[0] && $row['idempotency_key'] === $args[1] ) {
					return 1;
				}
			}
			return null;
		}
		public function insert( $table, $data ) {
			$this->rows[] = $data;
			return 1;
		}
	}

	require_once dirname( __DIR__, 3 ) . '/inc/core/RsvpPassesTable.php';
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

		protected function setUp(): void {
			$GLOBALS['wpdb']      = new \EventbriteImportWpdb();
			$GLOBALS['eb_perk']   = true;
			$GLOBALS['eb_purged'] = array();
		}

		public function test_attendee_summary_yields_one_ticket_per_attending_row() {
			$parsed = extrachill_events_parse_eventbrite_attendees( self::SUMMARY );

			$this->assertSame(
				array(
					array( 'key' => 'attendee:9001', 'name' => 'Ada Lovelace' ),
					array( 'key' => 'attendee:9002', 'name' => 'Grace Hopper' ),
					array( 'key' => 'attendee:9004', 'name' => 'Smith, Jr. Bo' ),
				),
				$parsed['tickets']
			);
			$this->assertSame( 1, $parsed['skipped'] );
		}

		public function test_order_report_without_attendee_ids_expands_quantity() {
			$parsed = extrachill_events_parse_eventbrite_attendees( "Order #,Buyer Name,Quantity\n555,Dee Dee,3\n" );

			$this->assertSame( array( 'order:555:1', 'order:555:2', 'order:555:3' ), array_column( $parsed['tickets'], 'key' ) );
			$this->assertSame( array( 'Dee Dee' ), array_values( array_unique( array_column( $parsed['tickets'], 'name' ) ) ) );
		}

		public function test_unrecognized_or_empty_files_are_refused() {
			$this->assertSame( 'eventbrite_import_unrecognized', extrachill_events_parse_eventbrite_attendees( "foo,bar\n1,2\n" )->get_error_code() );
			$this->assertSame( 'eventbrite_import_empty', extrachill_events_parse_eventbrite_attendees( "  \n" )->get_error_code() );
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

			$this->assertContains( 'button-2', $classes );
			$this->assertSame( array(), array_values( array_diff( $classes, array( 'button-2', 'notice', 'notice-info', 'notice-success' ) ) ) );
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
