<?php
/**
 * One Guest / Attendee Check-In button on the event page; host tools on
 * /guest-list (extrachill#1702) and the top of the host screen from
 * Gardner's phone review (extrachill#2185).
 *
 * Covers: the event page carries none of the three manager panels (host
 * guest list panel, owner's lists, door list), pinned or not; managers get
 * exactly one red "Guest / Attendee Check-In" button in the action row and everyone
 * else gets nothing; managers can open /guest-list with the guest list
 * perk off and no tickets while guests keep the existing rule; and the
 * host screen opens with Back to event, the date and time, the title and
 * flyer and the action row (guest list switch, Import list, Manage
 * staffing), then the check-in list, then closed collapsibles: Import
 * list (with the ticket vendor import), Manage staffing (with the guest
 * list settings and owner's lists), Buy tickets, Going no pass and the
 * sales report. No Host tools disclosure (extrachill#2221).
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Core\GuestListPartiesTable;
use ExtraChillEvents\Core\RsvpPassesTable;
use ExtraChillEvents\Tests\Support\GuestListFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';
require_once dirname( __DIR__, 2 ) . '/Support/GuestListFixtures.php';

final class GuestCheckInTest extends WP_UnitTestCase {
	use GuestListFixtures {
		set_up as set_up_events_site;
		tear_down as tear_down_events_site;
	}

	private int $event;
	private int $host;
	private int $admin;
	private int $guest;
	private int $venue;
	private int $door_staff;
	private int $owner;

	/** @var array<string,int> The venue's team besides the host. */
	private array $team = array();

	public function set_up(): void {
		$this->set_up_events_site();
		$this->capture_queued_mail();
		$this->admin = $this->create_user( 'administrator' );
		$this->host  = $this->create_named_user( 'Host Person', 'editor' );
		$this->guest = $this->create_user();
		// Guest list perk off and no tickets.
		$this->event = $this->create_event(
			array(
				'post_title'  => 'Boogie Man',
				'post_author' => $this->host,
			),
			'+3 days'
		);
	}

	public function tear_down(): void {
		unset( $_GET['ec_host_tools'], $_GET['ec_open'], $_GET['ec_staff'], $_GET['ec_tickets_saved'], $_GET['ec_guest_list_saved'] );
		$this->tear_down_events_site();
	}

	private function create_named_user( string $name, string $role = 'subscriber' ): int {
		return self::factory()->user->create(
			array(
				'role'         => $role,
				'display_name' => $name,
			)
		);
	}

	/** Mark an account Going, with a pass when it holds one. */
	private function attend( string $name, string $pass_status = '' ): void {
		$user_id = $this->create_named_user( $name );
		if ( '' === $pass_status ) {
			// Going while the list asked for a password earns no pass.
			extrachill_events_set_perk_password( $this->event, 'secret' );
		}
		$this->assertNotWPError( ec_users_mark_event( $user_id, $this->event, get_current_blog_id() ) );
		extrachill_events_set_perk_password( $this->event, '' );
		if ( '' !== $pass_status ) {
			$this->seed_pass( $this->event, $user_id, $pass_status );
		}
	}

	/** Put a name on the list under a known pass code. */
	private function add_name( string $name, string $code, array $fields = array(), string $door_list = '' ): void {
		$pass = RsvpPassesTable::issue_anonymous( $this->event, 0, $name, 0, 0, 0, $door_list );
		$this->assertIsArray( $pass );
		$this->update_pass( $pass['code'], array( 'code' => $code ) + $fields );
	}

	/** Sell one order of tickets under known pass codes. */
	private function add_tickets( string $buyer, array $codes ): void {
		$issued = RsvpPassesTable::issue_tickets( $this->event, count( $codes ), 0, 0, $buyer, 'key-' . $buyer, 'order-' . $buyer, 'payment-' . $buyer );
		$this->assertNotWPError( $issued );
		foreach ( $this->pass_rows( $this->event ) as $row ) {
			if ( 'order-' . $buyer === $row['order_reference'] ) {
				$this->update_pass( $row['code'], array( 'code' => array_shift( $codes ) ) );
			}
		}
	}

	/** Invite a band with a number of spots. */
	private function add_band( string $name, int $spots ): int {
		update_post_meta( $this->event, EXTRACHILL_EVENTS_GUEST_LIST_ALLOTMENTS_META, '1' );
		return (int) GuestListPartiesTable::create( $this->event, $name, 'band@example.com', $spots, $this->host )['party']['id'];
	}

	private function source( string $relative ): string {
		return (string) file_get_contents( dirname( __DIR__, 3 ) . '/' . $relative ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Source-level read.
	}

	private function button_html(): string {
		ob_start();
		extrachill_events_render_guest_check_in_button( $this->event, '', 'upcoming' );
		return (string) ob_get_clean();
	}

	private function host_screen_html(): string {
		ob_start();
		extrachill_events_render_guest_list_door( $this->event );
		return (string) ob_get_clean();
	}

	private function setup_screen_html(): string {
		ob_start();
		extrachill_events_render_guest_list_setup( $this->event );
		return (string) ob_get_clean();
	}

	private function ticket_setup_html(): string {
		ob_start();
		extrachill_events_render_ticket_setup( $this->event );
		return (string) ob_get_clean();
	}

	/** The markup of one setup collapsible, `<details id="ec-{$id}"` to its close. */
	private function setup_section( string $html, string $id ): string {
		$start = strpos( $html, '<details id="ec-' . $id . '"' );
		$this->assertNotFalse( $start, "Setup has a {$id} section." );
		$depth = 0;
		$pos   = (int) $start;
		// Walk nested <details> so an inner one does not end the section.
		while ( preg_match( '#<details\b|</details>#', $html, $match, PREG_OFFSET_CAPTURE, $pos ) ) {
			$depth += '</details>' === $match[0][0] ? -1 : 1;
			$pos    = $match[0][1] + strlen( $match[0][0] );
			if ( 0 === $depth ) {
				break;
			}
		}
		return substr( $html, (int) $start, $pos - (int) $start );
	}

	private function enable_guest_list(): void {
		update_post_meta( $this->event, EXTRACHILL_EVENTS_PERK_ENABLED_META, '1' );
	}

	// Event page.

	public function test_event_page_renders_no_manager_panels(): void {
		foreach ( array( 'inc/core/guest-list-management.php', 'inc/core/owner-guest-list-management.php', 'inc/core/rsvp-pass-integration.php', 'inc/core/guest-list-door.php' ) as $file ) {
			$source = $this->source( $file );
			$this->assertStringNotContainsString( "'the_content'", $source, "{$file} adds nothing to the event content." );
		}

		$management = $this->source( 'inc/core/guest-list-management.php' );
		foreach ( array( 'extrachill_events_append_guest_list_management', 'extrachill_events_should_pin_guest_list', 'extrachill_events_is_event_show_day' ) as $removed ) {
			$this->assertStringNotContainsString( $removed, $management, 'No show-day pinning either.' );
		}
		$this->assertStringNotContainsString( 'extrachill_events_append_owner_guest_lists', $this->source( 'inc/core/owner-guest-list-management.php' ) );
		$this->assertStringNotContainsString( 'extrachill_events_append_door_list', $this->source( 'inc/core/rsvp-pass-integration.php' ) );
		$this->assertFileDoesNotExist( EXTRACHILL_EVENTS_PLUGIN_DIR . 'templates/door-list.php' );

		// Nothing else in the plugin puts host tools into the event content.
		$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc', FilesystemIterator::SKIP_DOTS ) );
		foreach ( $files as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}
			$this->assertDoesNotMatchRegularExpression(
				"/add_filter\\(\\s*'the_content',\\s*'[a-z_]*(guest_list|door_list|owner_guest)/",
				(string) file_get_contents( $file->getPathname() ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Source-level read.
				$file->getPathname() . ' adds a host panel to the event content.'
			);
		}
	}

	public function test_manager_gets_one_guest_check_in_button(): void {
		foreach ( array( $this->host, $this->admin ) as $manager ) {
			wp_set_current_user( $manager );
			$html = $this->button_html();

			$this->assertSame( 1, substr_count( $html, '<a ' ), 'Exactly one control.' );
			$this->assertStringContainsString( 'class="button-danger button-medium"', $html );
			$this->assertStringContainsString( 'href="' . extrachill_events_guest_list_url( $this->event ) . '"', $html );
			$this->assertStringContainsString( 'Guest / Attendee Check-In', $html, 'Renamed (extrachill#2185).' );
			$this->assertStringContainsString( '<span class="ec-guest-check-in__hint">Only organizers see this</span>', $html, 'Managers are told visitors do not see the button (extrachill#2091).' );
			$this->assertMatchesRegularExpression( '#^<div class="ec-guest-check-in">\s*<a [^>]*>Guest / Attendee Check-In</a>\s*<span class="ec-guest-check-in__hint">#', trim( $html ), 'Button and hint share one container.' );
		}
	}

	public function test_organizer_hint_is_translatable_and_styled(): void {
		$this->assertStringContainsString(
			"esc_html_e( 'Only organizers see this', 'extrachill-events' )",
			$this->source( 'inc/core/guest-list-door.php' )
		);
		$css = $this->source( 'assets/css/single-event.css' );
		$this->assertStringContainsString( '.event-action-buttons > .ec-guest-check-in {', $css );
		$this->assertStringContainsString( '.ec-guest-check-in__hint {', $css );
	}

	public function test_button_shows_with_the_guest_list_off_and_on(): void {
		wp_set_current_user( $this->host );
		$this->assertNotSame( '', $this->button_html(), 'Perk off, no tickets: still the way in to turn it on.' );
		$this->enable_guest_list();
		$this->assertNotSame( '', $this->button_html() );
	}

	public function test_non_managers_see_no_button(): void {
		$this->enable_guest_list();

		wp_set_current_user( $this->guest );
		$this->assertSame( '', trim( $this->button_html() ), 'A logged-in non-manager sees nothing.' );
		$this->assertStringNotContainsString( 'Only organizers see this', $this->button_html(), 'No hint for non-managers.' );

		wp_set_current_user( 0 );
		$this->assertSame( '', trim( $this->button_html() ), 'Logged out sees nothing.' );
		$this->assertStringNotContainsString( 'Only organizers see this', $this->button_html(), 'No hint when logged out.' );

		wp_set_current_user( $this->host );
		switch_to_blog( (int) ec_get_blog_id( 'main' ) );
		$elsewhere = $this->button_html();
		restore_current_blog();
		$this->assertSame( '', trim( $elsewhere ), 'Only on the events site.' );
	}

	public function test_button_is_in_the_event_action_row(): void {
		$this->assertStringContainsString(
			"add_action( 'data_machine_events_action_buttons', 'extrachill_events_render_guest_check_in_button', 4, 3 );",
			$this->source( 'inc/core/guest-list-door.php' )
		);
	}

	// Who can open /guest-list.

	public function test_host_screen_is_reachable_for_a_manager_with_the_perk_off(): void {
		$this->assertFalse( extrachill_events_has_guest_list_page( $this->event ), 'Perk off and no tickets: no guest page.' );

		$this->assertTrue( extrachill_events_user_can_reach_guest_list_page( $this->event, $this->host ) );
		$this->assertTrue( extrachill_events_user_can_reach_guest_list_page( $this->event, $this->admin ) );
		$this->assertSame( 'door', extrachill_events_guest_list_page_view( $this->event, $this->host ) );
	}

	public function test_non_manager_access_is_unchanged(): void {
		// Perk off, no tickets: 404 for guests, logged in or not.
		$this->assertFalse( extrachill_events_user_can_reach_guest_list_page( $this->event, $this->guest ) );
		$this->assertFalse( extrachill_events_user_can_reach_guest_list_page( $this->event, 0 ) );
		$this->assertFalse( extrachill_events_user_can_reach_guest_list_page( 0, $this->host ) );

		// Tickets only: pass links still open.
		update_post_meta( $this->event, '_extrachill_ticket_offer', array( 'ticket_seller' => array( 'id' => 5 ) ) );
		$this->assertTrue( extrachill_events_user_can_reach_guest_list_page( $this->event, 0 ) );
		$this->assertSame( 'pass_only', extrachill_events_guest_list_page_view( $this->event, $this->guest ) );

		// Perk on: the page is open to everyone, as before.
		delete_post_meta( $this->event, '_extrachill_ticket_offer' );
		$this->enable_guest_list();
		$this->assertTrue( extrachill_events_user_can_reach_guest_list_page( $this->event, $this->guest ) );
		$this->assertTrue( extrachill_events_user_can_reach_guest_list_page( $this->event, 0 ) );
	}

	public function test_guest_rule_is_unchanged_and_the_endpoint_uses_the_reach_check(): void {
		$page = $this->source( 'inc/core/guest-list-page.php' );

		$this->assertStringContainsString( '( $has_tickets || extrachill_events_perk_enabled( $event_id ) )', $page, 'Guests keep the existing rule.' );
		$this->assertSame( 2, substr_count( $page, 'extrachill_events_user_can_reach_guest_list_page( (int) get_queried_object_id(), (int) get_current_user_id(), extrachill_events_guest_list_subview() )' ), 'template_redirect and template_include both gate on it.' );
	}

	// The host screen.

	public function test_door_view_is_check_in_only_and_setup_holds_settings_and_owner_lists(): void {
		$this->enable_guest_list();
		wp_set_current_user( $this->host );
		$this->seed_venue_team();
		$this->attend( 'Amy', 'active' );
		$this->attend( 'Going Only' );
		$this->add_tickets( 'Pat', array( 'TICKETCODE' ) );

		$door = $this->host_screen_html();
		$this->assertStringContainsString( 'ec-door-list__redeem', $door, 'Check-in list.' );
		$this->assertStringContainsString( 'Ticket · Pat', $door, 'Ticket buyers are on the check-in list.' );
		$this->assertStringContainsString( 'data-pass-code="TICKETCODE"', $door );
		$this->assertStringContainsString( 'data-door-list-filter', $door, 'Find a name.' );
		$this->assertStringContainsString( 'placeholder="Find a name"', $door );
		foreach ( array( 'ec_guest_list_bulk_add', 'ec_settings_form', 'ec_owner_list_add', 'ec-going-no-pass', 'Going Only', 'ec-manage-staffing', 'ec-host-tools', 'Host tools' ) as $setup_only ) {
			$this->assertStringNotContainsString( $setup_only, $door, "The door view has no {$setup_only} (extrachill#2231)." );
		}

		$setup = $this->setup_screen_html();
		$this->assertStringContainsString( 'name="ec_settings_form" value="guest_list"', $this->setup_section( $setup, 'guest-list-settings' ), 'Guest list settings form.' );
		$this->assertStringContainsString( 'value="ec_owner_list_add"', $this->setup_section( $setup, 'owners-list' ), 'Owner\'s list has its own section.' );
		$this->assertStringContainsString( 'ec_guest_list_bulk_add', $this->setup_section( $setup, 'import-list' ) );
		$going = strpos( $setup, '<details id="ec-going-no-pass"' );
		$this->assertNotFalse( $going, 'Going without a pass has its own collapsible.' );
		$this->assertStringContainsString( 'Going Only', substr( $setup, $going ) );
		$this->assertStringNotContainsString( 'ec-door-list__redeem', $setup, 'Checking in is the door view\'s job.' );
		$this->assertDoesNotMatchRegularExpression( '/<details id="ec-[a-z-]+"[^>]*\bopen\b/', $setup, 'Every setup section starts closed.' );
	}

	public function test_host_screen_shows_each_list_as_its_own_a_to_z_section(): void {
		$this->enable_guest_list();
		wp_set_current_user( $this->host );
		$this->add_name( 'Zed', 'ZED', array(), 'WholyTickets' );
		$this->add_tickets( 'Pat', array( 'PAT' ) );
		$this->add_name( 'Amy', 'AMY', array(), 'WholyTickets' );
		$this->add_name( 'Bo', 'BO', array( 'status' => 'redeemed' ) );

		$html = $this->host_screen_html();

		$guest_list = strpos( $html, '<span class="ec-door-section__name">Guest list</span>' );
		$wholy      = strpos( $html, '<span class="ec-door-section__name">WholyTickets</span>' );
		$tickets    = strpos( $html, '<span class="ec-door-section__name">Extra Chill tickets</span>' );
		$this->assertNotFalse( $guest_list, 'The guest list has its own section.' );
		$this->assertNotFalse( $wholy, 'A named list has its own section.' );
		$this->assertNotFalse( $tickets, 'Ticket buyers have their own section.' );
		$this->assertLessThan( $wholy, $guest_list, 'The guest list comes first.' );
		$this->assertLessThan( $tickets, $wholy );
		$this->assertMatchesRegularExpression( '#Guest list</span>\s*<span class="ec-door-section__count" data-door-count="section" data-in="1" data-total="1">1 of 1 in</span>#', $html, 'Each section counts its people in.' );
		$this->assertMatchesRegularExpression( '#WholyTickets</span>\s*<span class="ec-door-section__count" data-door-count="section" data-in="0" data-total="2">0 of 2 in</span>#', $html );
		$this->assertStringContainsString( 'data-door-count="all" data-in="1" data-total="4">1 of 4 in</strong>', $html, 'The header counts everyone.' );
		$this->assertLessThan( strpos( $html, 'data-pass-code="ZED"' ), strpos( $html, 'data-pass-code="AMY"' ), 'A to Z inside a list.' );
		$this->assertSame( 3, substr_count( $html, '<details open class="ec-door-section" data-door-section=' ), 'Each list is a collapsible section, open to start.' );
		$this->assertSame( 1, substr_count( $html, 'data-door-list-filter ' ), 'One find-a-name box searches every list.' );
		$this->assertStringContainsString( '<li class="ec-door-list__row" data-door-in', $html, 'Checked-in rows are dimmed.' );

		$import = $this->setup_section( $this->setup_screen_html(), 'import-list' );
		$this->assertStringContainsString( 'name="list"', $import, 'Names can go on a chosen list.' );
		$this->assertStringContainsString( '<option value="WholyTickets">', $import, 'Existing lists are suggested.' );
	}

	// ALREADY IN and Not on the list read at arm's length (extrachill#2387).

	public function test_checked_in_rows_read_already_in_with_time_and_source(): void {
		$this->enable_guest_list();
		wp_set_current_user( $this->host );
		RsvpPassesTable::import_external_pass( $this->event, 'Avery', 'wholly_ticket:1', $this->host );
		$this->update_pass(
			$this->pass_rows( $this->event )[0]['code'],
			array(
				'code'        => 'AVERY',
				'status'      => 'redeemed',
				'redeemed_at' => '2026-12-18 04:42:00',
			)
		);
		$this->add_name( 'Bo', 'BO', array( 'status' => 'redeemed' ) );
		$this->add_name( 'Pat', 'PAT', array( 'party_id' => $this->add_band( 'Door Test Band', 8 ) ) );

		$html = $this->host_screen_html();

		$this->assertMatchesRegularExpression( '#<p class="notice notice-success" data-door-already-in data-wp-style--display="context.checkedDisplay"><strong>ALREADY IN</strong> <span>Checked in [^<]+ · Wholly Ticket</span></p>#', $html, 'A checked-in name reads ALREADY IN with its time and source.' );
		$this->assertStringContainsString( '<strong>ALREADY IN</strong> <span>Checked in · Guest list</span>', $html, 'Without a time the section names the source.' );
		$this->assertSame( 2, substr_count( $html, 'data-door-already-in data-wp-style--display="context.checkedDisplay"' ), 'Undo hides the load-time ALREADY IN with the Checked in state (extrachill#2391).' );
		$this->assertStringNotContainsString( 'ec-door-list__checked-in" disabled>', $html, 'No muted Checked in button on a name that was already in at load.' );
		$this->assertSame( 2, substr_count( $html, '<li class="ec-door-list__row" data-door-in' ), 'Checked-in rows stay marked for sorting.' );

		// Pat is still out: Check in, plus a hidden ALREADY IN for a tap that
		// finds another phone already checked her in.
		$this->assertStringContainsString( 'data-pass-code="PAT"', $html );
		$this->assertStringContainsString( '"doorSource":"Door Test Band"', $html, 'The row knows its source for a late ALREADY IN.' );
		$this->assertStringContainsString( 'hidden data-door-already-in data-wp-bind--hidden="!context.alreadyIn"><strong>ALREADY IN</strong> <span data-wp-text="context.alreadyInText"></span>', $html );

		// No match: a large notice, not small grey text.
		$this->assertStringContainsString( 'data-no-match="Not on the list"', $html );
		$this->assertStringContainsString( '<p class="notice notice-error" role="status" aria-live="polite" hidden data-door-list-filter-status', $html );
		$this->assertStringNotContainsString( 'No names match.', $html );
	}

	public function test_already_in_line_names_time_and_source(): void {
		$this->assertSame( 'Checked in 10:42 pm · Wholly Ticket', extrachill_events_door_checked_in_text( '10:42 pm', 'Wholly Ticket' ) );
		$this->assertSame( 'Checked in 10:42 pm', extrachill_events_door_checked_in_text( '10:42 pm', '' ) );
		$this->assertSame( 'Checked in · Door Test Band', extrachill_events_door_checked_in_text( '', 'Door Test Band' ) );
		$this->assertSame( 'Checked in', extrachill_events_door_checked_in_text( '', '' ) );
		$this->assertSame( '', extrachill_events_door_time( '' ) );

		$this->assertSame( 'Wholly Ticket', extrachill_events_door_row_source( array( 'source' => 'Wholly Ticket' ), 'Guest list' ), 'The vendor or band wins.' );
		$this->assertSame( 'Guest list', extrachill_events_door_row_source( array( 'kind' => 'attendee' ), 'Guest list' ), 'Else the section the row sits in.' );
		$this->assertSame( 'Extra Chill tickets', extrachill_events_door_row_source( array( 'source_kind' => 'ticket' ), 'Extra Chill tickets' ) );
	}

	public function test_door_answers_keep_full_contrast_in_the_dark(): void {
		$css = $this->source( 'assets/css/single-event.css' );
		$this->assertDoesNotMatchRegularExpression( '#\[data-door-in\][^{]*\{[^}]*opacity#', $css, 'Checked-in rows are not faded below 4.5:1.' );
		$this->assertMatchesRegularExpression( '#\[data-door-already-in\] > strong\s*\{[^}]*font-size:\s*var\(--font-size-xl[^}]*color:\s*var\(--text-color\)#', $css, 'ALREADY IN is large, in the theme text color.' );
		$this->assertMatchesRegularExpression( '#\[data-door-list-filter-status\]\s*\{[^}]*color:\s*var\(--text-color\)[^}]*font-size:\s*var\(--font-size-xl#', $css, 'Not on the list is large, in the theme text color.' );
	}

	public function test_host_screen_enqueues_check_in_copy_qr_and_filter_scripts(): void {
		// Interactivity pieces on the `extrachill/events` store (extrachill#2030).
		$door = $this->source( 'inc/core/guest-list-door.php' );
		$this->assertStringContainsString( 'extrachill_events_rsvp_pass_interactivity();', $door, 'Check in.' );
		$this->assertStringContainsString( 'extrachill_events_guest_list_management_interactivity(', $door, 'Copy, confirm, and find a name.' );
		$this->assertStringContainsString( 'extrachill_events_interactivity_render(', $door, 'Directives are processed for the first paint.' );

		$template = $this->source( 'templates/guest-list-door.php' );
		$this->assertStringContainsString( 'class="ec-guest-list-door ec-door-list', $template );
		$this->assertStringContainsString( 'data-wp-on--click="actions.redeemDoorRow"', $template );
		$this->assertStringContainsString( 'data-wp-on--input="actions.filterDoorList"', $template );
	}

	// One name, several passes (extrachill#2178).

	/** Mike holds three passes; one is in. Pat is on her own. */
	private function seed_party_rows(): void {
		$this->add_name( 'Mike', 'MIKE', array( 'status' => 'redeemed' ) );
		$this->add_name( 'Mike +1', 'MIKE1' );
		$this->seed_venue();
		$owner_pass = RsvpPassesTable::issue_owner_pass( 'venue', $this->venue, 'Mike +2', '', $this->host );
		$this->update_pass( $owner_pass['code'], array( 'code' => 'MIKE2' ) );
		$this->add_name( 'Pat', 'PAT' );
	}

	public function test_door_groups_collapse_a_party_into_one_entry(): void {
		$this->seed_party_rows();
		$rows   = extrachill_events_guest_list_door_rows( extrachill_events_get_door_list_rows( $this->event )['door_rows'] );
		$groups = extrachill_events_guest_list_door_groups( $rows );

		$this->assertCount( 2, $groups );
		$this->assertSame( array( 'MIKE', 'MIKE1', 'MIKE2' ), array_column( $groups[0], 'code' ) );
		$this->assertSame( array( 'PAT' ), array_column( $groups[1], 'code' ) );
		$this->assertCount( 2, extrachill_events_guest_list_door_groups( array( array( 'code' => 'A' ), array( 'code' => 'B' ) ) ), 'Rows without a party stay apart.' );

		$context = extrachill_events_door_group_context( $groups[0], 0 );
		$this->assertSame( '0', $context['doorGroup'] );
		$this->assertSame( 3, $context['groupTotal'] );
		$this->assertSame( 1, $context['groupCheckedIn'] );
		$this->assertSame( '1 of 3 in', $context['groupStatus'] );
		$this->assertSame(
			array(
				array(
					'userId'   => 0,
					'passCode' => 'MIKE1',
				),
				array(
					'userId'   => 0,
					'passCode' => 'MIKE2',
				),
			),
			$context['groupQueue'],
			'Check in one more takes the passes still out, in list order.'
		);
		$this->assertFalse( $context['checkedIn'] );
		$this->assertFalse( $context['rowError'], 'No "Didn\'t save" error before a tap (extrachill#2390).' );
		$this->assertSame( '', $context['rowMessage'] );

		$this->assertSame( array( 'MIKE1' ), array_column( extrachill_events_door_group_renamable_rows( $groups[0] ), 'code' ), 'Only account-less, unchecked companions can be named; a standing owner\'s list pass cannot.' );
	}

	/**
	 * A tap with no network (extrachill#2390): every unchecked door row carries
	 * a hidden, role=alert inline error the script fills in, and the copy says
	 * nothing saved and to tap again.
	 */
	public function test_door_rows_carry_a_hidden_inline_check_in_error(): void {
		$row = extrachill_events_door_row_context(
			array(
				'kind'       => 'guest',
				'code'       => 'NINA',
				'checked_in' => false,
			),
			0
		);
		$this->assertFalse( $row['rowError'] );
		$this->assertSame( '', $row['rowMessage'] );

		$door = $this->source( 'templates/guest-list-door.php' );
		$this->assertSame(
			2,
			substr_count( $door, '<p class="notice notice-error" role="alert" hidden data-door-row-error data-wp-bind--hidden="!context.rowError" data-wp-text="context.rowMessage"></p>' ),
			'Single rows and party rows both show the error inline.'
		);
		$this->assertStringContainsString( '.ec-door-list__row > .notice-error {', $this->source( 'assets/css/single-event.css' ) );

		$text = extrachill_events_rsvp_pass_default_state()['text'];
		$this->assertSame( "Didn't save, no connection. Tap to try again.", $text['doorOffline'] );
		$this->assertSame( "Didn't save. Tap to try again.", $text['doorRetry'] );
		$this->assertStringContainsString( '%s', $text['doorRefused'] );
	}

	public function test_a_party_whose_passes_are_all_in_shows_all_checked_in(): void {
		$rows    = array(
			array(
				'kind'       => 'attendee',
				'user_id'    => 7,
				'checked_in' => true,
				'door_group' => 2,
			),
			array(
				'kind'       => 'guest',
				'code'       => 'X',
				'checked_in' => true,
				'door_group' => 2,
			),
		);
		$context = extrachill_events_door_group_context( $rows, 5 );

		$this->assertSame( array(), $context['groupQueue'] );
		$this->assertTrue( $context['checkedIn'] );
		$this->assertSame( 'none', $context['redeemDisplay'] );
		$this->assertNull( $context['checkedDisplay'] );
		$this->assertSame( '2 of 2 in', $context['groupStatus'] );
		$this->assertSame( array(), extrachill_events_door_group_renamable_rows( $rows ) );
	}

	public function test_host_screen_shows_a_party_as_one_row_with_check_in_one_more_and_name_the_rest(): void {
		$this->enable_guest_list();
		wp_set_current_user( $this->host );
		$this->seed_party_rows();

		$html = $this->host_screen_html();

		// The venue's standing list is its own section (extrachill#1143), so
		// Mike +2 from that list is a row there, apart from Mike's party.
		$this->assertSame( 3, substr_count( $html, '<li class="ec-door-list__row"' ), 'Mike and Mike +1 are one row; the venue list pass and Pat have their own.' );
		$this->assertStringContainsString( '1 of 2 in', $html );
		$this->assertStringContainsString( 'data-wp-on--click="actions.redeemDoorGroupNext"', $html );
		$this->assertStringContainsString( 'Check in one more', $html );
		$this->assertStringContainsString( 'data-pass-code="PAT"', $html, 'A single name keeps its own Check in.' );
		$this->assertStringContainsString( 'Name the rest', $html );
		$this->assertStringContainsString( 'name="action" value="ec_guest_list_name_rest"', $html );
		$this->assertStringContainsString( 'name="names[MIKE1]"', $html );
		$this->assertStringNotContainsString( 'name="names[MIKE2]"', $html, 'A standing owner\'s list pass is not renamed here.' );
		$this->assertStringNotContainsString( 'name="names[MIKE]"', $html, 'The primary keeps the name.' );
		$this->assertStringContainsString( "wp_create_nonce( 'ec_guest_list_name_rest_' . \$event_id )", $this->source( 'templates/guest-list-door.php' ) );
	}

	public function test_name_the_rest_posts_through_the_rename_ability(): void {
		$management = $this->source( 'inc/core/guest-list-management.php' );
		$this->assertStringContainsString( "add_action( 'admin_post_ec_guest_list_name_rest', 'extrachill_events_name_rest_of_group_from_door_list' );", $management );
		$this->assertStringContainsString( "check_admin_referer( 'ec_guest_list_name_rest_' . \$event_id );", $management );
		$this->assertStringContainsString( "'extrachill/rename-guest-list-passes'", $management );
		$this->assertStringContainsString( "'extrachill/rename-guest-list-passes'", $this->source( 'inc/Abilities/RsvpPassAbilities.php' ) );
	}

	public function test_host_screen_with_the_perk_off_shows_status_and_setup_has_the_switch(): void {
		wp_set_current_user( $this->host );

		$door = $this->host_screen_html();
		$this->assertStringContainsString( '<span class="ec-door-header__status" data-guest-list-status>Guest list closed to new names</span>', $door, 'Off only closes the list to new names (extrachill#2231, #2386).' );
		$this->assertStringNotContainsString( 'ec_guest_list_toggle', $door, 'The switch lives in Setup.' );

		$setup    = $this->setup_screen_html();
		$settings = $this->setup_section( $setup, 'guest-list-settings' );
		$this->assertStringContainsString( '<input type="hidden" name="action" value="ec_guest_list_toggle">', $settings );
		$this->assertStringContainsString( '<input type="hidden" name="enabled" value="1">', $settings, 'Tapping turns it on.' );
		$this->assertMatchesRegularExpression( '#<button type="submit" class="button-primary button-small" role="switch" aria-checked="false">Turn on</button>#', $settings );
		$this->assertStringContainsString( 'name="ec_settings_form" value="guest_list"', $settings );
		$this->assertStringNotContainsString( 'ec_guest_list_bulk_add', $setup, 'Adding names waits until the list is on.' );
		$this->assertStringContainsString( 'Turn the guest list on in Guest list settings to add names.', $setup );
	}

	/** Put the show at The Royal American. */
	private function seed_venue(): void {
		$this->venue = $this->create_term( 'venue', 'The Royal American' );
		wp_set_object_terms( $this->event, $this->venue, 'venue' );
	}

	/** The show plays one venue whose team the host manages. */
	private function seed_venue_team(): void {
		$this->seed_venue();
		$this->add_team_member( 'venue', $this->venue, $this->host, true );
		foreach ( array(
			'zed'  => array( 'zed Door', 'active' ),
			'amy'  => array( 'Amy Paused', 'paused' ),
			'gone' => array( 'Gone Revoked', 'revoked' ),
			'ivy'  => array( 'Ivy Invited', 'invited' ),
		) as $key => $member ) {
			$this->team[ $key ] = $this->create_named_user( $member[0] );
			$this->add_team_member( 'venue', $this->venue, $this->team[ $key ], false, $member[1] );
		}
	}

	public function test_door_view_top_is_back_to_event_then_a_sticky_header(): void {
		wp_set_current_user( $this->host );
		$this->enable_guest_list();
		$this->attend( 'Amy', 'active' );
		$this->attend( 'Bea', 'active' );

		$html = $this->host_screen_html();

		$back   = strpos( $html, '<a class="button-secondary button-small" href="' . esc_url( get_permalink( $this->event ) ) . '">Back to event</a>' );
		$header = strpos( $html, '<header class="ec-door-header" data-door-header>' );
		$title  = strpos( $html, '<h1 class="ec-door-header__title">Boogie Man</h1>' );
		$search = strpos( $html, 'data-door-list-filter ' );
		$list   = strpos( $html, 'id="ec-guest-list-door-rows"' );
		$this->assertNotFalse( $back, 'One compact, secondary Back to event (extrachill#2231).' );
		$this->assertSame( 1, substr_count( $html, 'Back to event' ) );
		$this->assertNotFalse( $header );
		$this->assertNotFalse( $title, 'The header shows the show\'s name.' );
		$this->assertNotFalse( $search );
		$this->assertLessThan( $header, $back );
		$this->assertLessThan( $title, $header );
		$this->assertLessThan( $search, $title );
		$this->assertLessThan( $list, $search, 'Find a name sits above the check-in list.' );
		$this->assertStringContainsString( 'data-door-count="all" data-in="0" data-total="2">0 of 2 in</strong>', $html );
		$this->assertStringContainsString( 'data-guest-list-status>Guest list on</span>', $html );
		$this->assertStringNotContainsString( 'Add team member', $html );
		$this->assertStringNotContainsString( 'button-danger button-medium', $html, 'No red buttons for navigation.' );
		$this->assertStringContainsString( 'ec-fields-success', $html, 'Entry fields get the green outline.' );
		$this->assertStringContainsString( '.ec-door-header {', $this->source( 'assets/css/single-event.css' ) );
		$this->assertMatchesRegularExpression( '/\.ec-door-header \{[^}]*position: sticky;/', $this->source( 'assets/css/single-event.css' ), 'The header stays put while scrolling.' );
	}

	public function test_every_setup_section_starts_closed_until_a_form_returns_to_it(): void {
		wp_set_current_user( $this->host );
		$this->enable_guest_list();
		$this->seed_venue_team();

		$html = $this->setup_screen_html();

		foreach ( array( 'import-list', 'team', 'bands', 'guest-list-settings', 'share-link', 'owners-list' ) as $section ) {
			$this->assertStringContainsString( '<details id="ec-' . $section . '"', $html, "Setup has {$section}." );
		}
		$this->assertLessThan( strpos( $html, '<details id="ec-team"' ), strpos( $html, '<details id="ec-import-list"' ), 'Import list · Team · Bands · Guest list settings · Share · Owner\'s list.' );
		$this->assertLessThan( strpos( $html, '<details id="ec-bands"' ), strpos( $html, '<details id="ec-team"' ) );
		$this->assertLessThan( strpos( $html, '<details id="ec-guest-list-settings"' ), strpos( $html, '<details id="ec-bands"' ) );
		$this->assertLessThan( strpos( $html, '<details id="ec-share-link"' ), strpos( $html, '<details id="ec-guest-list-settings"' ) );
		$this->assertLessThan( strpos( $html, '<details id="ec-owners-list"' ), strpos( $html, '<details id="ec-share-link"' ) );
		$this->assertDoesNotMatchRegularExpression( '/<details id="ec-[a-z-]+"[^>]*\bopen\b/', $html );
		$this->assertStringNotContainsString( 'ec-manage-staffing', $html, 'No Manage staffing catch-all.' );

		$_GET['ec_open'] = 'team';
		$html            = $this->setup_screen_html();
		$this->assertMatchesRegularExpression( '/<details id="ec-team"[^>]*\bopen\b/', $html, 'A Team form returns with its section open.' );
		$this->assertDoesNotMatchRegularExpression( '/<details id="ec-import-list"[^>]*\bopen\b/', $html );

		$_GET['ec_open'] = 'manage-staffing';
		$this->assertMatchesRegularExpression( '/<details id="ec-team"[^>]*\bopen\b/', $this->setup_screen_html(), 'Old manage-staffing links open Team.' );
	}

	public function test_import_list_has_one_box_one_file_input_and_the_vendor_options_behind_a_line(): void {
		wp_set_current_user( $this->host );
		$this->enable_guest_list();

		$html    = $this->setup_screen_html();
		$section = $this->setup_section( $html, 'import-list' );

		$this->assertSame( 1, substr_count( $section, '<textarea' ), 'One box to type or paste.' );
		$this->assertStringContainsString( 'name="names"', $section );
		$this->assertSame( 1, substr_count( $section, 'type="file"' ) - substr_count( $this->setup_section( $html, 'eventbrite-options' ), 'type="file"' ), 'One Add a file input outside the vendor options.' );
		$this->assertStringContainsString( 'name="names_file"', $section, 'Photos and spreadsheets share one input.' );
		$this->assertStringContainsString( 'Add a file', $section );
		$this->assertStringContainsString( 'image/jpeg', $section, 'Photos go to the photo flow (extrachill#2204).' );
		$this->assertStringContainsString( 'text/csv', $section, 'Spreadsheets go to the ticket list import (extrachill#2207).' );
		$this->assertStringNotContainsString( 'name="names_image"', $html, 'No second upload field.' );
		$this->assertStringContainsString( 'name="list"', $section, 'Add to list stays.' );
		$this->assertStringContainsString( 'value="ec_guest_list_bulk_add"', $section );
		$this->assertStringNotContainsString( 'CSV', $html, 'Hosts never see "CSV".' );
		$options = $this->setup_section( $html, 'eventbrite-options' );
		$this->assertStringContainsString( 'name="vendor"', $options, 'The Eventbrite options sit behind one line.' );
		$this->assertStringContainsString( 'Wholly Ticket', $options );
		$this->assertStringNotContainsString( 'WholyTickets', $html );
	}

	public function test_bands_section_shows_a_small_bands_line(): void {
		wp_set_current_user( $this->host );
		$this->enable_guest_list();
		$this->add_band( 'Door Test Band', 8 );
		$this->assertIsArray( GuestListPartiesTable::create( $this->event, 'Asked Only', 'asked@example.com', null, 0, array( 'requested_spots' => 4 ) ) );

		$section = $this->setup_section( $this->setup_screen_html(), 'bands' );

		$this->assertStringContainsString( 'data-host-screen-bands', $section );
		$this->assertStringContainsString( 'Door Test Band — 0 of 8 spots', $section );
		$this->assertStringNotContainsString( 'Asked Only —', $section, 'Pending requests are not bands yet.' );
		$this->assertStringContainsString( 'value="ec_guest_party_invite"', $section, 'Pending requests and Invite a band.' );
		$this->assertStringNotContainsString( 'data-host-screen-bands', $this->host_screen_html(), 'Not on the door.' );
	}

	public function test_host_screen_drops_the_community_widget_and_back_to_calendar(): void {
		$template = $this->source( 'inc/templates/guest-list.php' );
		add_action( 'extrachill_above_footer', 'extrachill_display_back_to_home_link', 20 ); // The theme's hook; this suite runs without the theme.
		$this->assertNotFalse( has_action( 'extrachill_before_footer', 'extrachill_users_maybe_display_online_stats' ), 'Extra Chill Users adds the widget.' );

		extrachill_events_host_screen_drop_site_chrome();

		$this->assertFalse( has_action( 'extrachill_before_footer', 'extrachill_users_maybe_display_online_stats' ) );
		$this->assertFalse( has_action( 'extrachill_above_footer', 'extrachill_display_back_to_home_link' ) );
		$door_view = substr( $template, (int) strpos( $template, "if ( 'door' === \$view )" ) );
		$this->assertLessThan( strpos( $door_view, 'get_footer();' ), strpos( $door_view, 'extrachill_events_host_screen_drop_site_chrome();' ), 'Only the host screen view drops them, before the footer runs.' );
	}

	public function test_team_section_lists_the_team_with_access_switches(): void {
		wp_set_current_user( $this->host );
		$this->enable_guest_list();
		$this->seed_venue_team();

		$staffing = $this->setup_section( $this->setup_screen_html(), 'team' );
		$this->assertStringContainsString( 'The Royal American', $staffing );
		$this->assertStringNotContainsString( 'Gone Revoked', $staffing );
		$this->assertLessThan( strpos( $staffing, 'zed Door' ), strpos( $staffing, 'Amy Paused' ), 'A to Z.' );
		$this->assertMatchesRegularExpression( '#data-team-member="' . $this->team['zed'] . '".*?aria-checked="true"[^>]*>Access: On</button>#s', $staffing );
		$this->assertMatchesRegularExpression( '#data-team-member="' . $this->team['amy'] . '".*?aria-checked="false"[^>]*>Access: Off</button>#s', $staffing );
		$this->assertDoesNotMatchRegularExpression( '#data-team-member="' . $this->host . '"[^<]*<span[^>]*>Host Person</span>\s*<span[^>]*>Owner</span>\s*<form#', $staffing, 'Owners have no switch.' );
		$this->assertStringContainsString( 'value="ec_team_member_access"', $staffing );
		$this->assertStringContainsString( 'value="ec_team_member_add"', $staffing );
		$this->assertStringContainsString( 'Add team member', $staffing );
		$this->assertStringNotContainsString( 'ec_team_member', $this->host_screen_html(), 'No team controls at the door.' );
	}

	public function test_member_access_goes_through_the_venue_access_ability(): void {
		wp_set_current_user( $this->host );
		$this->seed_venue_team();

		$this->record_ability( 'extrachill/set-venue-membership-access' );
		$result = extrachill_events_host_screen_set_member_access( $this->event, $this->team['amy'], true, 1 );

		$this->assertIsArray( $result );
		$this->assertSame( 'active', $result['status'] );
		$this->assertSame(
			array(
				array(
					'user_id'          => $this->team['amy'],
					'enabled'          => true,
					'expected_version' => 1,
					'venue_term_id'    => $this->venue,
				),
			),
			$this->ability_inputs
		);
		$this->assertTrue( extrachill_events_user_can_manage_event( $this->team['amy'], $this->event ), 'Switched on, they work the door.' );

		foreach ( array( $this->host, $this->team['gone'], $this->team['ivy'], $this->guest ) as $locked ) {
			$error = extrachill_events_host_screen_set_member_access( $this->event, $locked, false, 1 );
			$this->assertInstanceOf( WP_Error::class, $error, "User {$locked} can't be switched here." );
		}
	}

	public function test_add_team_member_goes_through_grant_door_access(): void {
		wp_set_current_user( $this->host );
		$this->seed_venue_team();
		$this->record_ability( 'extrachill/grant-door-access' );
		$new = $this->create_user( 'subscriber', 'new@example.com' );

		$this->assertIsArray( extrachill_events_host_screen_add_member( $this->event, ' new@example.com ' ) );

		$this->assertSame(
			array(
				array(
					'email'         => 'new@example.com',
					'team_type'     => 'venue',
					'venue_term_id' => $this->venue,
				),
			),
			$this->ability_inputs
		);
		$this->assertTrue( extrachill_events_user_can_manage_event( $new, $this->event ), 'Added, they work the door.' );
		$this->assertInstanceOf( WP_Error::class, extrachill_events_host_screen_add_member( $this->event, '' ) );
	}

	public function test_no_team_or_a_refused_list_means_no_manage_staffing(): void {
		wp_set_current_user( $this->host );
		$this->assertNull( extrachill_events_host_screen_team( $this->event ), 'No venue or promoter.' );

		wp_set_object_terms( $this->event, $this->create_promoter( 'Night Shift' ), 'promoter' );
		$this->setExpectedIncorrectUsage( 'WP_Ability::execute' );
		$this->assertNull( extrachill_events_host_screen_team( $this->event ), 'The list ability refuses non-managers.' );
		$this->assertInstanceOf( WP_Error::class, extrachill_events_host_screen_add_member( $this->event, 'a@example.com' ) );
	}

	public function test_guest_list_switch_sends_only_enabled(): void {
		wp_set_current_user( $this->host );
		$this->record_ability( 'extrachill/set-event-perk' );

		$this->assertIsArray( extrachill_events_host_screen_set_guest_list( $this->event, true ) );

		$this->assertSame(
			array(
				array(
					'event'   => (string) $this->event,
					'enabled' => true,
				),
			),
			$this->ability_inputs
		);
		$this->assertTrue( extrachill_events_perk_enabled( $this->event ) );
	}

	public function test_host_screen_url_reopens_a_setup_section(): void {
		$url = extrachill_events_host_screen_url( $this->event, 'team', array( 'ec_staff' => 'added' ) );
		$this->assertStringContainsString( '/guest-list/setup/', rawurldecode( $url ) );
		$this->assertStringContainsString( 'ec_open=team', $url );
		$this->assertStringContainsString( 'ec_staff=added', $url );
		$this->assertStringEndsWith( '#ec-team', $url );
		$this->assertSame( $url, extrachill_events_host_screen_url( $this->event, 'manage-staffing', array( 'ec_staff' => 'added' ) ), 'manage-staffing is an alias of team.' );
		$this->assertSame( extrachill_events_guest_list_url( $this->event ) . '#ec-guest-list-door', extrachill_events_host_screen_url( $this->event, 'not-a-section' ), 'Anything else goes to the door view.' );
		$this->assertSame( extrachill_events_guest_list_url( $this->event ) . 'tickets/#ec-ticket-setup', extrachill_events_ticket_setup_url( $this->event ) );
	}

	public function test_the_handlers_are_nonced_and_registered(): void {
		$source = $this->source( 'inc/core/guest-list-host-screen.php' );
		foreach ( array( 'ec_guest_list_toggle', 'ec_team_member_access', 'ec_team_member_add' ) as $action ) {
			$this->assertStringContainsString( "add_action( 'admin_post_{$action}'", $source );
			$this->assertStringContainsString( "check_admin_referer( '{$action}_' . \$event_id )", $source );
		}
	}

	public function test_settings_and_import_forms_reopen_their_section(): void {
		$this->enable_guest_list();
		wp_set_current_user( $this->host );

		$page = $this->source( 'inc/core/guest-list-page.php' );
		foreach ( array( "'ec-eventbrite-import'   => 'import-list'", "'ec-guest-list-add'      => 'import-list'", "'ec-guest-list-parties'  => 'bands'", "'ec-owner-guest-list'    => 'owners-list'", "'ec-guest-list-share'    => 'share-link'", "\$sections[ \$anchor ] ?? 'guest-list-settings'" ) as $map ) {
			$this->assertStringContainsString( $map, $page, 'Each form reopens its own setup section.' );
		}
		$this->assertStringContainsString( 'extrachill_events_guest_list_setup_url( $event_id, $section, $args, $anchor )', $page );

		$_GET['ec_open'] = 'guest-list-settings';
		$this->assertMatchesRegularExpression( '/<details id="ec-guest-list-settings"[^>]*\bopen\b/', $this->setup_screen_html() );
		$_GET['ec_open'] = 'import-list';
		$this->assertMatchesRegularExpression( '/<details id="ec-import-list"[^>]*\bopen\b/', $this->setup_screen_html() );
	}

	public function test_settings_save_says_save_when_on_and_comes_back_with_a_saved_notice(): void {
		// extrachill#2393: "Save and enable" only while the list is off.
		$this->assertSame( 'Save guest list settings', extrachill_events_guest_list_settings_save_label( true ) );
		$this->assertSame( 'Save and enable guest list', extrachill_events_guest_list_settings_save_label( false ) );
		$panel = $this->source( 'templates/guest-list-management.php' );
		$this->assertStringContainsString( 'extrachill_events_guest_list_settings_save_label( extrachill_events_perk_enabled( $event_id ) )', $panel );
		$this->assertStringNotContainsString( "esc_html_e( 'Save and enable guest list'", $panel, 'No fixed Save and enable label.' );

		// The save handler comes back to Guest list settings with the saved flag.
		$this->assertStringContainsString( "extrachill_events_guest_list_host_tools_url( \$event_id, 'ec-guest-list-management', array( 'ec_guest_list_saved' => '1' ) )", $this->source( 'inc/core/guest-list-management.php' ) );

		$this->enable_guest_list();
		wp_set_current_user( $this->host );
		$this->assertStringNotContainsString( 'Guest list settings saved.', $this->setup_screen_html(), 'No notice before a save.' );

		$_GET['ec_open']             = 'guest-list-settings';
		$_GET['ec_guest_list_saved'] = '1';
		$html                        = $this->setup_screen_html();
		$settings                    = $this->setup_section( $html, 'guest-list-settings' );
		$this->assertMatchesRegularExpression( '/<details id="ec-guest-list-settings"[^>]*\bopen\b/', $html, 'The saved section comes back open.' );
		$this->assertStringContainsString( '<p class="notice notice-success" role="status">Guest list settings saved.</p>', $settings );
		$this->assertSame( 1, substr_count( $html, 'Guest list settings saved.' ) );

		unset( $_GET['ec_open'] );
		$this->assertMatchesRegularExpression( '/<details id="ec-guest-list-settings"[^>]*\bopen\b/', $this->setup_screen_html(), 'The saved flag alone reopens the section.' );
	}

	// Door view and setup split (extrachill#2231).

	/** The show's promoter team: a door-staff member and the team owner. */
	private function seed_promoter_team(): void {
		$promoter = $this->create_promoter( 'Night Shift' );
		wp_set_object_terms( $this->event, $promoter, 'promoter' );
		$this->door_staff = $this->create_promoter_member( $promoter );
		$this->owner      = $this->create_promoter_member( $promoter, true );
	}

	public function test_only_people_who_may_set_the_show_up_get_setup(): void {
		$this->enable_guest_list();
		$this->seed_promoter_team();

		$this->assertTrue( extrachill_events_user_can_manage_event( $this->door_staff, $this->event ), 'Door staff work the door.' );
		$this->assertFalse( extrachill_events_user_can_set_up_event( $this->door_staff, $this->event ), 'Door staff do not set the show up.' );
		foreach ( array( $this->host, $this->admin, $this->owner ) as $manager ) {
			$this->assertTrue( extrachill_events_user_can_set_up_event( $manager, $this->event ), "User {$manager} may set the show up." );
		}
		$this->assertFalse( extrachill_events_user_can_set_up_event( $this->guest, $this->event ) );
		$this->assertFalse( extrachill_events_user_can_set_up_event( 0, $this->event ) );

		$this->assertSame( 'setup', extrachill_events_guest_list_page_view( $this->event, $this->owner, 'setup' ) );
		$this->assertSame( 'tickets', extrachill_events_guest_list_page_view( $this->event, $this->host, 'tickets' ) );
		$this->assertSame( 'door', extrachill_events_guest_list_page_view( $this->event, $this->door_staff, 'setup' ), 'Door staff asking for setup get the door.' );
		$this->assertSame( 'door', extrachill_events_guest_list_page_view( $this->event, $this->door_staff, 'tickets' ) );
		$this->assertSame( 'going', extrachill_events_guest_list_page_view( $this->event, $this->guest, 'setup' ), 'Guests never get setup.' );

		wp_set_current_user( $this->door_staff );
		$this->assertSame( '', $this->setup_screen_html(), 'Setup renders nothing for door staff.' );
		$this->assertSame( '', $this->ticket_setup_html(), 'Ticket setup renders nothing for door staff.' );
	}

	public function test_door_staff_see_no_setup_link_and_a_manager_does(): void {
		$this->enable_guest_list();
		$this->seed_promoter_team();

		wp_set_current_user( $this->door_staff );
		$door = $this->host_screen_html();
		$this->assertStringContainsString( 'data-door-header', $door, 'Door staff get the door view.' );
		$this->assertStringNotContainsString( 'data-door-setup-link', $door, 'Door staff never see Setup.' );
		$this->assertStringNotContainsString( '/guest-list/setup/', $door );

		foreach ( array( $this->owner, $this->host ) as $manager ) {
			wp_set_current_user( $manager );
			$door = $this->host_screen_html();
			$this->assertSame( 1, substr_count( $door, 'data-door-setup-link' ), "User {$manager} sees one Setup link." );
			$this->assertStringContainsString( '<a class="button-secondary button-small" href="' . esc_url( extrachill_events_guest_list_setup_url( $this->event ) ) . '" data-door-setup-link>Setup</a>', $door );
		}
	}

	/**
	 * Owners and managers add a walk-up from the no-match state, in one
	 * tap, without Setup (extrachill#2392). Door staff get only "Not on the
	 * list": no add button in the markup, and `canWalkUp` false in the root
	 * context (extrachill#2408).
	 */
	public function test_only_owners_and_managers_get_the_one_tap_walk_up_add(): void {
		$this->enable_guest_list();
		$this->seed_promoter_team();
		$this->add_name( 'Amy', 'AMY' );

		wp_set_current_user( $this->door_staff );
		$door = $this->host_screen_html();
		$this->assertStringContainsString( 'data-door-header', $door, 'Door staff get the door view.' );
		$this->assertSame( 1, substr_count( $door, 'data-door-list-filter ' ), 'Door staff still get Find a name.' );
		$this->assertStringContainsString( 'data-door-list-filter-status', $door, 'And the big red Not on the list.' );
		$this->assertStringContainsString( 'data-no-match="Not on the list"', $door );
		$this->assertStringNotContainsString( 'data-door-walk-up', $door, 'No walk-up button or result notices for door staff.' );
		$this->assertStringContainsString( '"canWalkUp":false', $door, 'The root context never offers a walk-up to door staff.' );

		foreach ( array( $this->owner, $this->host ) as $manager ) {
			wp_set_current_user( $manager );
			$door = $this->host_screen_html();
			$this->assertSame( 1, substr_count( $door, 'data-door-list-filter ' ), 'One Find a name, even on a one-name list.' );
			$this->assertSame( 1, substr_count( $door, 'data-door-walk-up ' ), "User {$manager} gets one walk-up button." );
			$this->assertStringContainsString( '"canWalkUp":true', $door );
			$this->assertStringContainsString( 'data-walk-up-label="Add &quot;%s&quot; and check in"', $door );
			$this->assertStringContainsString( 'data-wp-bind--hidden="!context.doorWalkUpName"', $door, 'Shown only once Find a name matches nobody.' );
			$this->assertStringContainsString( 'data-wp-on--click="actions.addDoorWalkUp"', $door );
			$this->assertMatchesRegularExpression( '#<button type="button" class="button-success button-large" hidden data-door-walk-up #', $door, 'A big green theme button, hidden until a no-match.' );
			$this->assertStringContainsString( '"doorWalkUpName":""', $door, 'The door root starts with no walk-up offered.' );
			$this->assertStringNotContainsString( 'window.confirm', $door );

			$header_end = strpos( $door, '</header>' );
			$this->assertLessThan( $header_end, strpos( $door, 'data-door-walk-up ' ), 'The add sits under Find a name in the sticky header.' );
			$this->assertLessThan( strpos( $door, 'data-door-walk-up ' ), strpos( $door, 'data-door-list-filter-status' ), 'Right under "No names match."' );
		}
	}

	/**
	 * The server refuses a walk-up from door staff with a 403 even when they
	 * post straight to the ability (extrachill#2408).
	 */
	public function test_door_staff_get_a_403_adding_a_walk_up(): void {
		$this->enable_guest_list();
		$this->seed_promoter_team();

		$this->assertTrue( extrachill_events_user_can_manage_event( $this->door_staff, $this->event ), 'Door staff work the door.' );
		$this->assertFalse( extrachill_events_user_can_add_walk_up( $this->door_staff, $this->event ) );
		$this->assertTrue( extrachill_events_user_can_add_walk_up( $this->owner, $this->event ) );
		$this->assertTrue( extrachill_events_user_can_add_walk_up( $this->host, $this->event ) );

		$result = extrachill_events_add_door_walk_up( $this->event, 'Talked Their Way In', $this->door_staff );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'walk_up_forbidden', $result->get_error_code() );
		$this->assertSame( 403, $result->get_error_data()['status'] );
	}

	/** An empty list still has Find a name, so the first walk-up can be added. */
	public function test_an_empty_door_list_still_offers_find_a_name_and_the_walk_up_add(): void {
		$this->enable_guest_list();
		wp_set_current_user( $this->host );

		$door = $this->host_screen_html();

		$this->assertStringContainsString( 'data-door-list-filter ', $door );
		$this->assertStringContainsString( 'data-door-walk-up ', $door );
		$this->assertStringContainsString( '<div id="ec-guest-list-door-rows"></div>', $door, 'Find a name controls an (empty) list, so a typed name offers the add.' );
	}

	/** A walk-up's source line says so and names who added them, for the owner's audit (extrachill#2408). */
	public function test_walk_up_source_line_names_who_added_it(): void {
		$walk_up = array(
			'kind'     => 'guest',
			'walk_up'  => true,
			'added_by' => 'Sam',
		);
		$this->assertSame( 'Walk-up, added by Sam', extrachill_events_door_row_meta( $walk_up ) );
		$this->assertSame( 'Checked in · Walk-up, added by Sam', extrachill_events_door_checked_in_text( '', extrachill_events_door_row_source( $walk_up ) ), 'ALREADY IN reads the same.' );
		$this->assertStringNotContainsString( ' · ', extrachill_events_door_row_meta( $walk_up ) );
		unset( $walk_up['added_by'] );
		$this->assertSame( 'Walk-up', extrachill_events_door_row_meta( $walk_up ) );
	}

	/**
	 * The add writes through the existing ability. Its door permission check
	 * keeps plain adds open to the door; the walk-up service itself refuses
	 * anyone who may not set the show up (extrachill#2408).
	 */
	public function test_walk_up_writes_through_the_add_guest_list_name_ability(): void {
		$ability = $this->source( 'inc/Abilities/RsvpPassAbilities.php' );
		$this->assertStringContainsString( "'walk_up'   => array(", $ability, 'add-guest-list-name takes walk_up.' );
		$this->assertStringContainsString( 'extrachill_events_add_door_walk_up(', $ability );
		$this->assertMatchesRegularExpression( "#'extrachill/add-guest-list-name'.*?'permission_callback' => array\\( \\\$this, 'can_manage_door_list' \\)#s", $ability, 'Plain adds: active door staff, owners and managers.' );
		$this->assertStringContainsString( 'extrachill_events_user_can_add_walk_up( $staff_user_id, $event_id )', $this->source( 'inc/core/rsvp-guest-service.php' ), 'Every path to a walk-up is gated in the service.' );

		$js = $this->source( 'assets/js/interactivity/guest-list-management.js' );
		$this->assertStringContainsString( "runAbility( 'add-guest-list-name', {", $js );
		$this->assertStringContainsString( 'walk_up: true', $js );
	}

	/**
	 * A mis-tapped check-in is one tap from undone on the phone
	 * (extrachill#2391): Undo sits on the checked-in row, no dialog, for
	 * whoever made it, anyone at the door within the window, and managers.
	 */
	public function test_a_checked_in_row_offers_undo_to_the_people_who_may_undo_it(): void {
		$this->enable_guest_list();
		$this->seed_promoter_team();
		$long_ago = gmdate( 'Y-m-d H:i:s', time() - 3600 );

		$this->add_name(
			'Mistap Morgan',
			'MORGAN',
			array(
				'status'              => 'redeemed',
				'redeemed_at'         => $long_ago,
				'redeemed_by_user_id' => $this->owner,
			)
		);
		$this->add_name( 'Mistap Morgana', 'MORGANA' );

		$undo_button = '<button type="button" class="button-secondary button-medium" data-door-undo data-wp-on--click="actions.undoDoorRow"';

		// A manager may undo any check-in.
		wp_set_current_user( $this->owner );
		$this->assertSame( 1, substr_count( $this->host_screen_html(), $undo_button ), 'Undo shows on the one checked-in row.' );

		// Door staff an hour later, someone else's check-in: no Undo.
		wp_set_current_user( $this->door_staff );
		$door = $this->host_screen_html();
		$this->assertSame( 0, substr_count( $door, $undo_button ) );
		$this->assertStringContainsString( 'data-door-undo style="display:none;"', $door, 'Undo is still bound, hidden, for a check-in made from this phone.' );

		// The staffer who made it, or anyone inside the window, gets Undo.
		$this->update_pass( 'MORGAN', array( 'redeemed_by_user_id' => $this->door_staff ) );
		$this->assertSame( 1, substr_count( $this->host_screen_html(), $undo_button ) );
		$this->update_pass(
			'MORGAN',
			array(
				'redeemed_by_user_id' => $this->owner,
				'redeemed_at'         => gmdate( 'Y-m-d H:i:s', time() - 30 ),
			)
		);
		$this->assertSame( 1, substr_count( $this->host_screen_html(), $undo_button ) );

		// Every row can check in again after an undo, and Morgana's Check in is there.
		$door = $this->host_screen_html();
		$this->assertStringContainsString( 'data-pass-code="MORGAN" style="display:none;" data-wp-on--click="actions.redeemDoorRow"', $door );
		$this->assertStringContainsString( 'data-pass-code="MORGANA" data-wp-on--click="actions.redeemDoorRow"', $door );

		$template = $this->source( 'templates/guest-list-door.php' );
		$this->assertStringContainsString( 'data-wp-on--click="actions.undoDoorGroupLast"', $template, 'A party row undoes its last check-in.' );
		foreach ( preg_grep( '/data-door-undo/', explode( "\n", $template ) ) as $line ) {
			$this->assertStringNotContainsString( 'data-confirm', $line, 'Undo is one tap, no dialog.' );
		}

		$context = extrachill_events_door_row_context(
			array(
				'kind'       => 'guest',
				'code'       => 'MORGAN',
				'checked_in' => true,
				'can_undo'   => true,
			),
			0
		);
		$this->assertNull( $context['undoDisplay'] );
		$this->assertSame( 'none', extrachill_events_door_row_context( array( 'checked_in' => true ), 0 )['undoDisplay'] );
		$this->assertSame( 'none', extrachill_events_door_row_context( array( 'can_undo' => true ), 0 )['undoDisplay'], 'Nothing to undo before a check-in.' );

		$group = extrachill_events_door_group_context(
			array(
				array(
					'kind'       => 'guest',
					'code'       => 'JAKE',
					'checked_in' => true,
					'can_undo'   => true,
				),
				array(
					'kind'       => 'guest',
					'code'       => 'JAKE1',
					'checked_in' => true,
				),
				array(
					'kind' => 'guest',
					'code' => 'JAKE2',
				),
			),
			0
		);
		$this->assertSame(
			array(
				array(
					'userId'   => 0,
					'passCode' => 'JAKE',
				),
			),
			$group['groupUndo']
		);
		$this->assertNull( $group['undoDisplay'] );
	}

	/** One buyer with four tickets (one in) and a guest +2. */
	private function seed_headcount_rows(): void {
		$this->add_tickets( 'Dana', array( 'BUY1', 'BUY2', 'BUY3', 'BUY4' ) );
		$this->update_pass( 'BUY1', array( 'status' => 'redeemed' ) );
		$this->add_name( 'Jake', 'JAKE' );
		$this->add_name( 'Jake +1', 'JAKE1' );
		$this->add_name( 'Jake +2', 'JAKE2' );
	}

	public function test_headcount_counts_every_ticket_and_plus_one_as_a_person(): void {
		$this->seed_headcount_rows();
		$rows = extrachill_events_guest_list_door_rows( extrachill_events_get_door_list_rows( $this->event )['door_rows'] );

		$this->assertSame(
			array(
				'in'    => 1,
				'total' => 7,
			),
			extrachill_events_door_headcount( $rows ),
			'Four tickets plus a guest +2 is seven people; one is in.'
		);
		$this->assertSame( '1 of 7 in', extrachill_events_door_headcount_text( extrachill_events_door_headcount( $rows ) ) );
		$this->assertSame(
			array(
				'in'    => 0,
				'total' => 0,
			),
			extrachill_events_door_headcount( array() )
		);

		$this->enable_guest_list();
		wp_set_current_user( $this->host );
		$html = $this->host_screen_html();
		$this->assertStringContainsString( 'data-door-count="all" data-in="1" data-total="7">1 of 7 in</strong>', $html, 'The sticky header counts people.' );
		$this->assertMatchesRegularExpression( '#Guest list</span>\s*<span class="ec-door-section__count" data-door-count="section" data-in="0" data-total="3">0 of 3 in</span>#', $html );
		$this->assertMatchesRegularExpression( '#Extra Chill tickets</span>\s*<span class="ec-door-section__count" data-door-count="section" data-in="1" data-total="4">1 of 4 in</span>#', $html );
		$this->assertStringContainsString( '1 of 4 in', $html, 'The buyer\'s row shows their own count.' );
	}

	/** Door Test Band (4 members x 2 spots): three names, one in; a +1 party; a host comp. */
	private function seed_band_rows(): void {
		$band = array( 'party_id' => $this->add_band( 'Door Test Band', 8 ) );
		$this->add_name( 'Amy Drums', 'AMY', $band + array( 'status' => 'redeemed' ) );
		$this->add_name( 'Jake', 'JAKE', $band );
		$this->add_name( 'Jake +1', 'JAKE1', $band );
		$this->add_name( 'Pat Comp', 'PAT', array( 'issued_by_user_id' => $this->create_named_user( 'Door Test Band' ) ) );
	}

	public function test_band_counts_say_people_in_out_of_the_bands_spots(): void {
		$this->seed_band_rows();
		$rows = extrachill_events_guest_list_door_rows( extrachill_events_get_door_list_rows( $this->event )['door_rows'] );

		$this->assertSame(
			array(
				'door test band' => array(
					'name'  => 'Door Test Band',
					'in'    => 1,
					'total' => 8,
				),
			),
			extrachill_events_door_band_counts( $rows ),
			'Three names, one in, out of 4 x 2 spots; a host comp is not the band\'s.'
		);
		$this->assertSame( 'door test band', extrachill_events_door_row_band( $rows[0] ) );
		$this->assertSame( '', extrachill_events_door_row_band( $rows[3] ), '"Added by" is not a band.' );

		// Allotments off (no cap) or more names than spots: count the names.
		$uncapped = array_map(
			static function ( $row ) {
				unset( $row['party_spots'] );
				return $row;
			},
			$rows
		);
		$this->assertSame( 3, extrachill_events_door_band_counts( $uncapped )['door test band']['total'] );
		$rows[0]['party_spots'] = 2;
		$rows[1]['party_spots'] = 2;
		$rows[2]['party_spots'] = 2;
		$this->assertSame( 3, extrachill_events_door_band_counts( $rows )['door test band']['total'], 'Never "3 of 2".' );
		$this->assertSame( array(), extrachill_events_door_band_counts( array() ) );
	}

	public function test_door_rows_carry_their_band_and_show_its_usage(): void {
		$this->seed_band_rows();
		$this->enable_guest_list();
		wp_set_current_user( $this->host );

		$html = $this->host_screen_html();

		$this->assertSame( 2, substr_count( $html, ' data-door-band="door test band" data-door-group=' ), 'Amy and the Jake party carry the band for Find a name.' );
		$this->assertStringContainsString( '<li class="ec-door-list__row" data-door-in data-door-band="door test band"', $html, 'A band guest already in keeps the band.' );
		$this->assertSame( 2, substr_count( $html, 'Door Test Band · <span data-door-count="band" data-door-band="door test band" data-in="1" data-total="8">1 of 8 in</span>' ), 'Each band row reads "Door Test Band · 1 of 8 in".' );
		$this->assertStringContainsString( '0 of 2 in</span>', $html, 'The Jake party keeps its own count.' );
		$this->assertStringContainsString( 'Added by Door Test Band</span>', $html );
		$this->assertStringNotContainsString( '<li class="ec-door-list__row" data-door-band=""', $html );
	}

	public function test_checked_in_names_sort_to_the_end_of_their_section(): void {
		// Rows arrive A to Z (extrachill_events_door_list_sections()).
		$rows   = extrachill_events_guest_list_door_rows(
			array(
				array( 'kind' => 'guest', 'label' => 'Amy', 'code' => 'AMY', 'status' => 'redeemed' ),
				array( 'kind' => 'guest', 'label' => 'Bo', 'code' => 'BO', 'status' => 'active' ),
				array( 'kind' => 'guest', 'label' => 'Zed', 'code' => 'ZED', 'status' => 'active' ),
			)
		);
		$groups = extrachill_events_door_section_groups( $rows );

		$this->assertSame( array( 'BO', 'ZED', 'AMY' ), array_map( static fn( $group ) => $group[0]['code'], $groups ), 'A to Z, then whoever is in.' );
		$this->assertTrue( extrachill_events_door_group_is_in( end( $groups ) ) );
		$this->assertFalse( extrachill_events_door_group_is_in( $groups[0] ) );
	}

	public function test_source_line_shows_one_source(): void {
		$this->assertSame( 'Eventbrite', extrachill_events_door_row_meta( array( 'kind' => 'guest', 'source' => 'Eventbrite', 'door_list' => 'Eventbrite', 'source_kind' => 'eventbrite', 'added_by' => 'Gardner' ) ), 'Imported rows show the vendor.' );
		$this->assertSame( 'Slim S.O.U.L.', extrachill_events_door_row_meta( array( 'kind' => 'guest', 'source' => 'Slim S.O.U.L.', 'added_by' => 'Gardner' ) ), 'Band rows show the band.' );
		$this->assertSame( 'Photo import', extrachill_events_door_row_meta( array( 'kind' => 'guest', 'photo_import' => true, 'added_by' => 'Gardner' ) ), 'Names read from a photo say so.' );
		$this->assertSame( 'Added by Gardner', extrachill_events_door_row_meta( array( 'kind' => 'guest', 'added_by' => 'Gardner' ) ), 'Only hand-added names say who added them.' );
		$this->assertSame( '', extrachill_events_door_row_meta( array( 'kind' => 'guest', 'source_kind' => 'ticket', 'added_by' => 'Gardner' ) ), 'Ticket buyers sit under Extra Chill tickets.' );
		$this->assertSame( '', extrachill_events_door_row_meta( array( 'kind' => 'attendee', 'added_by' => 'Gardner' ) ) );
		$this->assertSame( '', extrachill_events_door_row_meta( array( 'kind' => 'guest', 'owner_list' => true, 'source' => 'Venue list' ) ) );
		foreach ( array( 'Eventbrite', 'Slim S.O.U.L.', 'Photo import', 'Added by Gardner' ) as $line ) {
			$this->assertStringNotContainsString( ' · ', $line );
		}
	}

	public function test_door_view_renders_no_setup_or_ticket_inputs(): void {
		$this->enable_guest_list();
		wp_set_current_user( $this->host );
		$this->seed_headcount_rows();
		$this->add_name( 'Solo Guest', 'SOLO' );
		$this->seed_venue_team();

		$door = $this->host_screen_html();
		foreach ( array( 'name="ticket', 'name="price', 'ticket_types', 'name="codes', 'discount', 'name="names"', 'names_file', 'names_image', 'type="file"', '<textarea', 'name="email"', 'name="capacity"', 'name="password"', 'name="vendor"', 'ec_team_member', 'ec_guest_list_toggle', 'ec_guest_list_bulk_add', 'ec_guest_list_settings', 'ec_settings_form' ) as $setup_only ) {
			$this->assertStringNotContainsString( $setup_only, $door, "The door view has no {$setup_only}." );
		}
		$this->assertStringContainsString( 'Check in one more', $door, 'Door actions stay.' );
		$this->assertStringContainsString( 'Name the rest', $door );
		$this->assertStringContainsString( 'value="ec_guest_list_remove"', $door, 'Remove stays, inside More.' );
		// Scan a ticket (extrachill#2355): a pass code or vendor barcode, theme classes only.
		$this->assertStringContainsString( '<form class="ec-door-scan" data-door-scan', $door );
		$this->assertStringContainsString( 'data-wp-on--submit="actions.scanDoorTicket"', $door );
		$this->assertStringContainsString( 'name="scan_code"', $door );
		$this->assertStringContainsString( 'class="notice notice-error" role="alert"', $door );
		// Scan with camera (extrachill#2360): inline video, Stop camera, error notice.
		$this->assertStringContainsString( 'data-wp-on--click="actions.startDoorCamera"', $door );
		$this->assertStringContainsString( 'Scan with camera', $door );
		$this->assertMatchesRegularExpression( '/<video class="ec-door-camera__video" data-door-camera-video playsinline muted/', $door );
		$this->assertStringContainsString( 'data-wp-on--click="actions.stopDoorCamera"', $door );
		$this->assertStringContainsString( 'data-door-camera-error', $door );
		// The scan result stays in view with the camera open (extrachill#2370):
		// one success and one error live region, both before the video.
		$this->assertStringContainsString( 'data-wp-class--ec-door-camera--on="context.cameraOn"', $door );
		$this->assertSame( 2, substr_count( $door, 'data-door-scan-result' ) );
		$this->assertSame( 2, substr_count( $door, 'data-wp-text="context.scanMessage"' ), 'Each result is announced by one live region only.' );
		$camera = strpos( $door, '<div class="ec-door-camera"' );
		$this->assertNotFalse( $camera );
		$this->assertLessThan( $camera, strpos( $door, 'class="notice notice-success ec-door-camera__result" role="status"' ) );
		$this->assertLessThan( $camera, strpos( $door, 'class="notice notice-error ec-door-camera__result" role="alert"' ) );
		$this->assertLessThan( strpos( $door, 'data-door-camera-stop' ), $camera );
		// One Scan button beside Find a name; closed, no scan field or Check in
		// ticket sits between the search box and the rows (extrachill#2409).
		$search = strpos( $door, 'class="ec-door-header__search"' );
		$toggle = strpos( $door, 'data-door-scan-toggle' );
		$panel  = strpos( $door, 'data-door-scan-panel' );
		$rows   = strpos( $door, 'id="ec-guest-list-door-rows"' );
		$this->assertSame( 1, substr_count( $door, 'data-door-scan-toggle' ) );
		$this->assertLessThan( $toggle, $search );
		$this->assertLessThan( $panel, $toggle );
		$this->assertLessThan( $rows, strpos( $door, '</header>' ) );
		$this->assertMatchesRegularExpression( '/<div id="ec-door-scan-panel" class="[^"]*" hidden[\s=>]/', $door, 'The panel renders closed.' );
		$between = substr( $door, $search, $rows - $search );
		$visible = (string) preg_replace( '#<div id="ec-door-scan-panel".*?</form>#s', '', $between );
		$this->assertStringNotContainsString( 'name="scan_code"', $visible, 'No scan field outside the closed panel.' );
		$this->assertStringNotContainsString( 'Check in ticket', $visible, 'No Check in ticket outside the closed panel.' );
		$this->assertStringContainsString( 'name="scan_code"', $between );
	}

	public function test_ticket_fields_render_on_neither_guest_list_screen(): void {
		$this->enable_guest_list();
		wp_set_current_user( $this->host );

		$this->assertStringNotContainsString( 'name="ec_settings_form" value="tickets"', $this->host_screen_html() );
		$setup = $this->setup_screen_html();
		$this->assertStringNotContainsString( 'name="ec_settings_form" value="tickets"', $setup, 'Setup never renders the ticket part.' );
		foreach ( array( 'name="ec_settings_form" value="guest_list"', 'Guest list share QR code', 'value="ec_guest_party_invite"', 'value="ec_guest_list_add"' ) as $part ) {
			$this->assertStringContainsString( $part, $setup );
		}
		$this->assertStringContainsString( 'href="' . esc_url( extrachill_events_ticket_setup_url( $this->event ) ) . '" data-ticket-setup-link', $setup, 'One link to ticket setup.' );

		$_GET['ec_tickets_saved'] = '1';
		$tickets                  = $this->ticket_setup_html();
		$this->assertStringContainsString( 'name="ec_settings_form" value="tickets"', $tickets, 'Ticket setup has its own page.' );
		$this->assertStringContainsString( 'Tickets saved.', $tickets );
		$this->assertStringContainsString( 'href="' . esc_url( extrachill_events_guest_list_setup_url( $this->event ) ) . '">Back to setup</a>', $tickets );
	}

	public function test_import_file_kind_routes_photos_and_spreadsheets(): void {
		$management = $this->source( 'inc/core/guest-list-management.php' );
		$this->assertStringContainsString( "function extrachill_events_guest_list_import_file_kind( string \$filename ): string", $management );
		$this->assertStringContainsString( "extrachill_events_detect_ticket_import_vendor(", $management, 'Spreadsheets detect their vendor (extrachill#2207).' );
		$this->assertStringContainsString( "'photo' === sanitize_key( wp_unslash( \$_POST['names_source'] ) ) ? 'photo' : ''", $management, 'Names checked after a photo are marked as a photo import.' );
		$this->assertStringContainsString( "\$_FILES['names_file']", $management, 'One Add a file input.' );
	}

	public function test_minimal_door_document_keeps_wp_head_and_footer_without_theme_chrome(): void {
		$door = $this->source( 'inc/core/guest-list-door.php' );
		$fn   = substr( $door, (int) strpos( $door, 'function extrachill_events_render_door_document(' ) );
		$fn   = substr( $fn, 0, (int) strpos( $fn, "\n}\n" ) );
		foreach ( array( 'wp_head();', 'wp_footer();', 'wp_body_open();', 'extrachill_events_door_view_hide_admin_bar();' ) as $required ) {
			$this->assertStringContainsString( $required, $fn, "The door document keeps {$required}" );
		}
		$this->assertStringContainsString( 'show_admin_bar( false );', $door, 'No admin bar over the sticky header.' );
		$this->assertStringNotContainsString( 'get_header(', $fn, 'No theme header on the door.' );
		$this->assertStringNotContainsString( 'get_footer(', $fn );

		$template = $this->source( 'inc/templates/guest-list.php' );
		$this->assertStringContainsString( 'extrachill_events_guest_list_subview()', $template );
		$this->assertStringContainsString( 'extrachill_events_render_guest_list_setup( $event_id );', $template );
	}

	public function test_non_managers_never_get_the_host_screen(): void {
		$this->enable_guest_list();

		wp_set_current_user( $this->guest );
		$this->assertSame( '', $this->host_screen_html() );
		wp_set_current_user( 0 );
		$this->assertSame( '', $this->host_screen_html() );
	}

	public function test_host_tools_forms_return_to_the_host_screen(): void {
		$management = $this->source( 'inc/core/guest-list-management.php' );
		$owner      = $this->source( 'inc/core/owner-guest-list-management.php' );

		$this->assertStringNotContainsString( 'get_permalink(', $management, 'No handler sends the host back to the event page.' );
		$this->assertStringNotContainsString( 'get_permalink(', $owner );
		$this->assertGreaterThanOrEqual( 6, substr_count( $management, 'extrachill_events_guest_list_host_tools_url(' ) );
		$this->assertStringContainsString( "extrachill_events_guest_list_setup_url( \$event_id, 'import-list'", $management, 'Import list forms return to Import list.' );
		$this->assertStringContainsString( "extrachill_events_guest_list_host_tools_url( \$event_id, 'ec-owner-guest-list', \$args )", $owner );
	}
}
