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
 * Shims share global keys with sibling files in the rsvp-perks-unit suite
 * (`event_management_test` posts/caps, `event_perk_test` meta, and the
 * current-user keys of OwnerGuestListTest and GuestListModeTest), so load
 * order doesn't matter.
 *
 * @package ExtraChillEvents\Tests
 */

// phpcs:disable Generic.Files.OneObjectStructurePerFile,Universal.Files.SeparateFunctionsFromOO -- File intentionally pairs WP function shims with the test case class.

if ( ! defined( 'EXTRACHILL_EVENTS_PLUGIN_DIR' ) ) {
	define( 'EXTRACHILL_EVENTS_PLUGIN_DIR', dirname( __DIR__, 3 ) . '/' );
}
if ( ! defined( 'EXTRACHILL_EVENTS_PLUGIN_URL' ) ) {
	define( 'EXTRACHILL_EVENTS_PLUGIN_URL', 'https://events.example/wp-content/plugins/extrachill-events/' );
}
if ( ! defined( 'EXTRACHILL_EVENTS_VERSION' ) ) {
	define( 'EXTRACHILL_EVENTS_VERSION', 'tests' );
}

if ( ! function_exists( 'ec_is_events_site' ) ) {
	function ec_is_events_site() {
		return (bool) ( $GLOBALS['guest_check_in_test']['events_site'] ?? true );
	}
}

if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id() {
		// Same key as OwnerGuestListTest's shim, which loads later in the suite.
		return (int) ( $GLOBALS['owner_list_test']['current_user'] ?? 0 );
	}
}

if ( ! function_exists( 'user_can' ) ) {
	function user_can( $user_id, $capability, ...$args ) {
		if ( 'edit_post' === $capability ) {
			return in_array( (int) ( $args[0] ?? 0 ), $GLOBALS['event_management_test']['editable_posts'][ $user_id ] ?? array(), true );
		}
		return in_array( $capability, $GLOBALS['event_management_test']['caps'][ $user_id ] ?? array(), true );
	}
}

if ( ! function_exists( 'get_post' ) ) {
	function get_post( $post_id ) {
		return $GLOBALS['event_management_test']['posts'][ $post_id ] ?? null;
	}
}

if ( ! function_exists( 'wp_get_post_terms' ) ) {
	function wp_get_post_terms( $post_id, $taxonomy ) {
		return $GLOBALS['event_management_test']['terms'][ $post_id ][ $taxonomy ] ?? array();
	}
}

if ( ! function_exists( 'get_post_meta' ) ) {
	function get_post_meta( $post_id, $key, $single = false ) {
		unset( $single );
		return $GLOBALS['event_perk_test']['meta'][ $post_id ][ $key ] ?? '';
	}
}

if ( ! function_exists( 'get_option' ) ) {
	function get_option( $key, $default_value = false ) {
		return $GLOBALS['event_management_test']['options'][ $key ] ?? $default_value;
	}
}

if ( ! function_exists( 'get_the_title' ) ) {
	function get_the_title( $post = 0 ) {
		return 'Event ' . (int) $post;
	}
}

if ( ! function_exists( 'get_post_thumbnail_id' ) ) {
	function get_post_thumbnail_id( $post = null ) {
		unset( $post );
		return 0;
	}
}

if ( ! function_exists( 'wp_attachment_is_image' ) ) {
	function wp_attachment_is_image( $post_id ) {
		unset( $post_id );
		return false;
	}
}

if ( ! function_exists( 'wp_unslash' ) ) {
	function wp_unslash( $value ) {
		return $value;
	}
}

if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES );
	}
}

if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES );
	}
}

if ( ! function_exists( 'esc_url' ) ) {
	function esc_url( $url ) {
		return (string) $url;
	}
}

if ( ! function_exists( 'esc_html__' ) ) {
	function esc_html__( $text, $domain = null ) {
		unset( $domain );
		return htmlspecialchars( (string) $text, ENT_QUOTES );
	}
}

if ( ! function_exists( 'esc_html_e' ) ) {
	function esc_html_e( $text, $domain = null ) {
		unset( $domain );
		echo htmlspecialchars( (string) $text, ENT_QUOTES ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Test stub.
	}
}

if ( ! function_exists( 'esc_attr_e' ) ) {
	function esc_attr_e( $text, $domain = null ) {
		unset( $domain );
		echo htmlspecialchars( (string) $text, ENT_QUOTES ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Test stub.
	}
}

if ( ! function_exists( 'admin_url' ) ) {
	function admin_url( string $path = '' ): string {
		return 'https://events.extrachill.com/wp-admin/' . $path;
	}
}

if ( ! function_exists( 'wp_create_nonce' ) ) {
	function wp_create_nonce( $action = -1 ) {
		return 'nonce-' . md5( (string) $action );
	}
}

if ( ! function_exists( 'wp_nonce_field' ) ) {
	function wp_nonce_field( $action = -1, $name = '_wpnonce', $referer = true ) {
		unset( $referer );
		echo '<input type="hidden" name="' . htmlspecialchars( (string) $name, ENT_QUOTES ) . '" value="' . htmlspecialchars( wp_create_nonce( $action ), ENT_QUOTES ) . '">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Test stub.
	}
}

if ( ! function_exists( 'wp_enqueue_script' ) ) {
	function wp_enqueue_script( ...$args ) {
		unset( $args );
	}
}

if ( ! function_exists( 'wp_localize_script' ) ) {
	function wp_localize_script( ...$args ) {
		unset( $args );
		return true;
	}
}

if ( ! function_exists( '__' ) ) {
	function __( $text, $domain = null ) {
		unset( $domain );
		return $text;
	}
}

if ( ! function_exists( 'extrachill_events_guest_list_url' ) ) {
	function extrachill_events_guest_list_url( int $event_id ): string {
		return 'https://events.extrachill.com/events/' . $event_id . '/guest-list';
	}
}

// guest-list-page.php also defines helpers sibling files shim, so mirror its
// guest rule here instead of loading it; test_guest_rule_is_unchanged()
// pins the real source.
if ( ! function_exists( 'extrachill_events_has_guest_list_page' ) ) {
	function extrachill_events_has_guest_list_page( int $event_id ): bool {
		$ticket_offer = get_post_meta( $event_id, '_extrachill_ticket_offer', true );
		$has_tickets  = is_array( $ticket_offer ) && ! empty( $ticket_offer['ticket_seller']['id'] );
		return $event_id > 0 && ( $has_tickets || extrachill_events_perk_enabled( $event_id ) );
	}
}

// The door rows and host panels have their own suites; here they are
// fixtures so the host screen's composition is what is under test.
if ( ! function_exists( 'extrachill_events_get_door_list_rows' ) ) {
	function extrachill_events_get_door_list_rows( int $event_id ): array {
		unset( $event_id );
		return array( 'door_rows' => $GLOBALS['guest_check_in_test']['door_rows'] ?? array() );
	}
}

if ( ! function_exists( 'extrachill_events_render_guest_list_management' ) ) {
	function extrachill_events_render_guest_list_management( int $event_id, bool $settings = false, string $part = '' ): void {
		echo '<section id="ec-guest-list-management-' . htmlspecialchars( $part, ENT_QUOTES ) . '">settings:' . (int) $event_id . ':' . ( $settings ? 'form' : 'summary' ) . ':' . htmlspecialchars( $part, ENT_QUOTES ) . '</section>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Test fixture.
	}
}

if ( ! function_exists( 'extrachill_events_render_owner_guest_lists' ) ) {
	function extrachill_events_render_owner_guest_lists( int $event_id ): void {
		echo '<section id="ec-owner-guest-list">owner-lists:' . (int) $event_id . '</section>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Test fixture.
	}
}

if ( ! function_exists( 'get_permalink' ) ) {
	function get_permalink( $post ) {
		return 'https://events.extrachill.com/events/' . ( is_object( $post ) ? (int) $post->ID : (int) $post );
	}
}

if ( ! function_exists( 'add_query_arg' ) ) {
	function add_query_arg( ...$args ): string {
		$params = is_array( $args[0] ) ? $args[0] : array( $args[0] => $args[1] );
		$url    = (string) ( is_array( $args[0] ) ? ( $args[1] ?? '' ) : ( $args[2] ?? '' ) );
		return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . http_build_query( $params );
	}
}

if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( $key ) {
		return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
	}
}

require_once dirname( __DIR__, 3 ) . '/inc/admin/event-perks.php';
require_once dirname( __DIR__, 3 ) . '/inc/core/event-management-authority.php';
require_once __DIR__ . '/Stubs/wp-stubs.php';
require_once dirname( __DIR__, 3 ) . '/inc/core/docs-links.php';
require_once dirname( __DIR__, 3 ) . '/inc/core/guest-list-door.php';
require_once dirname( __DIR__, 3 ) . '/inc/core/rsvp-guest-service.php';

final class GuestCheckInTest extends PHPUnit\Framework\TestCase {

	private const EVENT_ID = 714188;
	private const HOST_ID  = 41;
	private const ADMIN_ID = 42;
	private const GUEST_ID = 43;

	/** @var array<string, mixed> */
	private array $saved_current_user = array();

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['event_management_test']['posts'][ self::EVENT_ID ]         = (object) array(
			'ID'          => self::EVENT_ID,
			'post_type'   => 'data_machine_events',
			'post_status' => 'publish',
		);
		$GLOBALS['event_management_test']['editable_posts'][ self::HOST_ID ] = array( self::EVENT_ID );
		$GLOBALS['event_management_test']['caps'][ self::ADMIN_ID ]          = array( 'manage_options' );
		// Guest list perk off and no tickets.
		$GLOBALS['event_perk_test']['meta'][ self::EVENT_ID ] = array();
		$GLOBALS['guest_check_in_test']                       = array(
			'events_site' => true,
			'door_rows'   => array(),
		);
		$this->saved_current_user                             = array(
			'owner_list_test'      => $GLOBALS['owner_list_test'] ?? null,
			'guest_list_mode_test' => $GLOBALS['guest_list_mode_test'] ?? null,
		);
		$this->as_user( 0 );
	}

	protected function tearDown(): void {
		unset(
			$GLOBALS['event_management_test']['posts'][ self::EVENT_ID ],
			$GLOBALS['event_management_test']['editable_posts'][ self::HOST_ID ],
			$GLOBALS['event_management_test']['caps'][ self::ADMIN_ID ],
			$GLOBALS['event_perk_test']['meta'][ self::EVENT_ID ],
			$GLOBALS['event_management_test']['terms'][ self::EVENT_ID ],
			$GLOBALS['guest_check_in_test'],
			$GLOBALS['ec_test_ability_resolver']
		);
		foreach ( $this->saved_current_user as $key => $value ) {
			if ( null === $value ) {
				unset( $GLOBALS[ $key ] );
			} else {
				$GLOBALS[ $key ] = $value;
			}
		}
		unset( $_GET['ec_host_tools'], $_GET['ec_open'], $_GET['ec_staff'], $_GET['ec_tickets_saved'], $_GET['ec_guest_list_saved'] );
		parent::tearDown();
	}

	/** Set the viewer for whichever get_current_user_id() shim loaded first. */
	private function as_user( int $user_id ): void {
		$GLOBALS['owner_list_test']['current_user'] = $user_id;
		$GLOBALS['guest_list_mode_test']['user_id'] = $user_id;
	}

	private function source( string $relative ): string {
		return (string) file_get_contents( dirname( __DIR__, 3 ) . '/' . $relative ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Source-level read.
	}

	private function button_html( int $event_id = self::EVENT_ID ): string {
		ob_start();
		extrachill_events_render_guest_check_in_button( $event_id, '', 'upcoming' );
		return (string) ob_get_clean();
	}

	private function host_screen_html(): string {
		ob_start();
		extrachill_events_render_guest_list_door( self::EVENT_ID );
		return (string) ob_get_clean();
	}

	private function setup_screen_html(): string {
		ob_start();
		extrachill_events_render_guest_list_setup( self::EVENT_ID );
		return (string) ob_get_clean();
	}

	private function ticket_setup_html(): string {
		ob_start();
		extrachill_events_render_ticket_setup( self::EVENT_ID );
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
		$GLOBALS['event_perk_test']['meta'][ self::EVENT_ID ][ EXTRACHILL_EVENTS_PERK_ENABLED_META ] = '1';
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
		foreach ( array( self::HOST_ID, self::ADMIN_ID ) as $manager ) {
			$this->as_user( $manager );
			$html = $this->button_html();

			$this->assertSame( 1, substr_count( $html, '<a ' ), 'Exactly one control.' );
			$this->assertStringContainsString( 'class="button-danger button-medium"', $html );
			$this->assertStringContainsString( 'href="' . extrachill_events_guest_list_url( self::EVENT_ID ) . '"', $html );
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
		$this->as_user( self::HOST_ID );
		$this->assertNotSame( '', $this->button_html(), 'Perk off, no tickets: still the way in to turn it on.' );
		$this->enable_guest_list();
		$this->assertNotSame( '', $this->button_html() );
	}

	public function test_non_managers_see_no_button(): void {
		$this->enable_guest_list();

		$this->as_user( self::GUEST_ID );
		$this->assertSame( '', trim( $this->button_html() ), 'A logged-in non-manager sees nothing.' );
		$this->assertStringNotContainsString( 'Only organizers see this', $this->button_html(), 'No hint for non-managers.' );

		$this->as_user( 0 );
		$this->assertSame( '', trim( $this->button_html() ), 'Logged out sees nothing.' );
		$this->assertStringNotContainsString( 'Only organizers see this', $this->button_html(), 'No hint when logged out.' );

		$this->as_user( self::HOST_ID );
		$GLOBALS['guest_check_in_test']['events_site'] = false;
		$this->assertSame( '', trim( $this->button_html() ), 'Only on the events site.' );
	}

	public function test_button_is_in_the_event_action_row(): void {
		$this->assertStringContainsString(
			"add_action( 'data_machine_events_action_buttons', 'extrachill_events_render_guest_check_in_button', 4, 3 );",
			$this->source( 'inc/core/guest-list-door.php' )
		);
	}

	// Who can open /guest-list.

	public function test_host_screen_is_reachable_for_a_manager_with_the_perk_off(): void {
		$this->assertFalse( extrachill_events_has_guest_list_page( self::EVENT_ID ), 'Perk off and no tickets: no guest page.' );

		$this->assertTrue( extrachill_events_user_can_reach_guest_list_page( self::EVENT_ID, self::HOST_ID ) );
		$this->assertTrue( extrachill_events_user_can_reach_guest_list_page( self::EVENT_ID, self::ADMIN_ID ) );
		$this->assertSame( 'door', extrachill_events_guest_list_page_view( self::EVENT_ID, self::HOST_ID ) );
	}

	public function test_non_manager_access_is_unchanged(): void {
		// Perk off, no tickets: 404 for guests, logged in or not.
		$this->assertFalse( extrachill_events_user_can_reach_guest_list_page( self::EVENT_ID, self::GUEST_ID ) );
		$this->assertFalse( extrachill_events_user_can_reach_guest_list_page( self::EVENT_ID, 0 ) );
		$this->assertFalse( extrachill_events_user_can_reach_guest_list_page( 0, self::HOST_ID ) );

		// Tickets only: pass links still open.
		$GLOBALS['event_perk_test']['meta'][ self::EVENT_ID ]['_extrachill_ticket_offer'] = array( 'ticket_seller' => array( 'id' => 5 ) );
		$this->assertTrue( extrachill_events_user_can_reach_guest_list_page( self::EVENT_ID, 0 ) );
		$this->assertSame( 'pass_only', extrachill_events_guest_list_page_view( self::EVENT_ID, self::GUEST_ID ) );

		// Perk on: the page is open to everyone, as before.
		unset( $GLOBALS['event_perk_test']['meta'][ self::EVENT_ID ]['_extrachill_ticket_offer'] );
		$this->enable_guest_list();
		$this->assertTrue( extrachill_events_user_can_reach_guest_list_page( self::EVENT_ID, self::GUEST_ID ) );
		$this->assertTrue( extrachill_events_user_can_reach_guest_list_page( self::EVENT_ID, 0 ) );
	}

	public function test_guest_rule_is_unchanged_and_the_endpoint_uses_the_reach_check(): void {
		$page = $this->source( 'inc/core/guest-list-page.php' );

		$this->assertStringContainsString( '( $has_tickets || extrachill_events_perk_enabled( $event_id ) )', $page, 'Guests keep the existing rule.' );
		$this->assertSame( 2, substr_count( $page, 'extrachill_events_user_can_reach_guest_list_page( (int) get_queried_object_id(), (int) get_current_user_id(), extrachill_events_guest_list_subview() )' ), 'template_redirect and template_include both gate on it.' );
	}

	// The host screen.

	public function test_door_view_is_check_in_only_and_setup_holds_settings_and_owner_lists(): void {
		$this->enable_guest_list();
		$this->as_user( self::HOST_ID );
		$GLOBALS['guest_check_in_test']['door_rows'] = array(
			array(
				'kind'         => 'attendee',
				'user_id'      => 7,
				'display_name' => 'Amy',
				'pass_status'  => 'active',
			),
			array(
				'kind'     => 'guest',
				'label'    => 'Ticket · Pat',
				'code'     => 'TICKETCODE',
				'status'   => 'active',
				'added_by' => '',
			),
			array(
				'kind'         => 'attendee',
				'user_id'      => 8,
				'display_name' => 'Going Only',
				'pass_status'  => '',
				'marked_at'    => 'Nov 5',
			),
		);

		$door = $this->host_screen_html();
		$this->assertStringContainsString( 'ec-door-list__redeem', $door, 'Check-in list.' );
		$this->assertStringContainsString( 'Ticket · Pat', $door, 'Ticket buyers are on the check-in list.' );
		$this->assertStringContainsString( 'data-pass-code="TICKETCODE"', $door );
		$this->assertStringContainsString( 'data-door-list-filter', $door, 'Find a name.' );
		$this->assertStringContainsString( 'placeholder="Find a name"', $door );
		foreach ( array( 'ec_guest_list_bulk_add', 'settings:', 'owner-lists:', 'ec-going-no-pass', 'Going Only', 'ec-manage-staffing', 'ec-host-tools', 'Host tools' ) as $setup_only ) {
			$this->assertStringNotContainsString( $setup_only, $door, "The door view has no {$setup_only} (extrachill#2231)." );
		}

		$setup = $this->setup_screen_html();
		$this->assertStringContainsString( 'settings:' . self::EVENT_ID . ':form:settings', $this->setup_section( $setup, 'guest-list-settings' ), 'Guest list settings form.' );
		$this->assertStringContainsString( 'owner-lists:' . self::EVENT_ID, $this->setup_section( $setup, 'owners-list' ), 'Owner\'s list has its own section.' );
		$this->assertStringContainsString( 'ec_guest_list_bulk_add', $this->setup_section( $setup, 'import-list' ) );
		$going = strpos( $setup, '<details id="ec-going-no-pass"' );
		$this->assertNotFalse( $going, 'Going without a pass has its own collapsible.' );
		$this->assertStringContainsString( 'Going Only', substr( $setup, $going ) );
		$this->assertStringNotContainsString( 'ec-door-list__redeem', $setup, 'Checking in is the door view\'s job.' );
		$this->assertDoesNotMatchRegularExpression( '/<details id="ec-[a-z-]+"[^>]*\bopen\b/', $setup, 'Every setup section starts closed.' );
	}

	public function test_host_screen_shows_each_list_as_its_own_a_to_z_section(): void {
		$this->enable_guest_list();
		$this->as_user( self::HOST_ID );
		$GLOBALS['guest_check_in_test']['door_rows'] = array(
			array(
				'kind'        => 'guest',
				'label'       => 'Zed',
				'guest_name'  => 'Zed',
				'code'        => 'ZED',
				'status'      => 'active',
				'source_kind' => 'guest_list',
				'door_list'   => 'WholyTickets',
			),
			array(
				'kind'        => 'guest',
				'label'       => 'Ticket · Pat',
				'guest_name'  => 'Pat',
				'code'        => 'PAT',
				'status'      => 'active',
				'source_kind' => 'ticket',
			),
			array(
				'kind'        => 'guest',
				'label'       => 'Amy',
				'guest_name'  => 'Amy',
				'code'        => 'AMY',
				'status'      => 'active',
				'source_kind' => 'guest_list',
				'door_list'   => 'WholyTickets',
			),
			array(
				'kind'        => 'guest',
				'label'       => 'Bo',
				'guest_name'  => 'Bo',
				'code'        => 'BO',
				'status'      => 'redeemed',
				'source_kind' => 'guest_list',
			),
		);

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
		$this->as_user( self::HOST_ID );
		$GLOBALS['guest_check_in_test']['door_rows'] = array(
			array(
				'kind'          => 'guest',
				'label'         => 'Avery',
				'guest_name'    => 'Avery',
				'code'          => 'AVERY',
				'status'        => 'redeemed',
				'source'        => 'Wholly Ticket',
				'source_kind'   => 'guest_list',
				'checked_in_at' => '2026-12-18 04:42:00',
			),
			array(
				'kind'        => 'guest',
				'label'       => 'Bo',
				'guest_name'  => 'Bo',
				'code'        => 'BO',
				'status'      => 'redeemed',
				'source_kind' => 'guest_list',
			),
			array(
				'kind'        => 'guest',
				'label'       => 'Pat',
				'guest_name'  => 'Pat',
				'code'        => 'PAT',
				'status'      => 'active',
				'source_kind' => 'guest_list',
				'source'      => 'Door Test Band',
			),
		);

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
		$GLOBALS['guest_check_in_test']['door_rows'] = array(
			array(
				'kind'       => 'guest',
				'label'      => 'Mike',
				'guest_name' => 'Mike',
				'code'       => 'MIKE',
				'status'     => 'redeemed',
				'door_group' => 0,
			),
			array(
				'kind'       => 'guest',
				'label'      => 'Mike +1',
				'guest_name' => 'Mike +1',
				'code'       => 'MIKE1',
				'status'     => 'active',
				'door_group' => 0,
			),
			array(
				'kind'       => 'guest',
				'label'      => 'Mike +2 (Venue list)',
				'guest_name' => 'Mike +2',
				'code'       => 'MIKE2',
				'status'     => 'active',
				'owner_list' => true,
				'door_group' => 0,
			),
			array(
				'kind'       => 'guest',
				'label'      => 'Pat',
				'guest_name' => 'Pat',
				'code'       => 'PAT',
				'status'     => 'active',
				'door_group' => 3,
			),
		);
	}

	public function test_door_groups_collapse_a_party_into_one_entry(): void {
		$this->seed_party_rows();
		$rows   = extrachill_events_guest_list_door_rows( $GLOBALS['guest_check_in_test']['door_rows'] );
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
		$this->as_user( self::HOST_ID );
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
		$this->as_user( self::HOST_ID );

		$door = $this->host_screen_html();
		$this->assertStringContainsString( '<span class="ec-door-header__status" data-guest-list-status>Guest list closed to new names</span>', $door, 'Off only closes the list to new names (extrachill#2231, #2386).' );
		$this->assertStringNotContainsString( 'ec_guest_list_toggle', $door, 'The switch lives in Setup.' );

		$setup    = $this->setup_screen_html();
		$settings = $this->setup_section( $setup, 'guest-list-settings' );
		$this->assertStringContainsString( '<input type="hidden" name="action" value="ec_guest_list_toggle">', $settings );
		$this->assertStringContainsString( '<input type="hidden" name="enabled" value="1">', $settings, 'Tapping turns it on.' );
		$this->assertMatchesRegularExpression( '#<button type="submit" class="button-primary button-small" role="switch" aria-checked="false">Turn on</button>#', $settings );
		$this->assertStringContainsString( 'settings:' . self::EVENT_ID . ':form:settings', $settings );
		$this->assertStringNotContainsString( 'ec_guest_list_bulk_add', $setup, 'Adding names waits until the list is on.' );
		$this->assertStringContainsString( 'Turn the guest list on in Guest list settings to add names.', $setup );
	}

	/**
	 * Stub abilities: each name maps to a callable( $input ) result; calls
	 * are recorded in guest_check_in_test.ability_calls.
	 *
	 * @param array<string, callable> $results Ability name => result maker.
	 */
	private function stub_abilities( array $results ): void {
		$GLOBALS['ec_test_ability_resolver'] = static function ( $name ) use ( $results ) {
			if ( ! isset( $results[ $name ] ) ) {
				return null;
			}
			$result = $results[ $name ];
			return new class( $name, $result ) {
				private string $name;
				/** @var callable */
				private $result;
				public function __construct( string $name, callable $result ) {
					$this->name   = $name;
					$this->result = $result;
				}
				public function execute( $input ) {
					$GLOBALS['guest_check_in_test']['ability_calls'][] = array( $this->name, $input );
					return ( $this->result )( $input );
				}
			};
		};
	}

	/** The show plays one venue whose team the host manages. */
	private function seed_venue_team(): void {
		$GLOBALS['event_management_test']['terms'][ self::EVENT_ID ]['venue'] = array(
			(object) array(
				'term_id' => 88,
				'name'    => 'The Royal American',
			),
		);
		$this->stub_abilities(
			array(
				'extrachill/list-venue-memberships'       => static function () {
					return array(
						array( 'user_id' => self::HOST_ID, 'display_name' => 'Host Person', 'email' => 'host@example.com', 'status' => 'active', 'is_owner' => true, 'version' => 1 ),
						array( 'user_id' => 501, 'display_name' => 'zed Door', 'email' => 'zed@example.com', 'status' => 'active', 'version' => 4 ),
						array( 'user_id' => 502, 'display_name' => 'Amy Paused', 'email' => 'amy@example.com', 'status' => 'paused', 'version' => 7 ),
						array( 'user_id' => 503, 'display_name' => 'Gone Revoked', 'email' => 'gone@example.com', 'status' => 'revoked', 'version' => 2 ),
						array( 'user_id' => 504, 'display_name' => 'Ivy Invited', 'email' => 'ivy@example.com', 'status' => 'invited', 'version' => 1 ),
					);
				},
				'extrachill/set-venue-membership-access'  => static function ( $input ) {
					return array( 'ok' => true, 'input' => $input );
				},
				'extrachill/grant-door-access'            => static function ( $input ) {
					return array( 'ok' => true, 'input' => $input );
				},
				'extrachill/set-event-perk'               => static function ( $input ) {
					return array( 'ok' => true, 'input' => $input );
				},
			)
		);
	}

	public function test_door_view_top_is_back_to_event_then_a_sticky_header(): void {
		$this->as_user( self::HOST_ID );
		$this->enable_guest_list();
		$GLOBALS['guest_check_in_test']['door_rows'] = array(
			array(
				'kind'         => 'attendee',
				'user_id'      => 7,
				'display_name' => 'Amy',
				'pass_status'  => 'active',
			),
			array(
				'kind'         => 'attendee',
				'user_id'      => 9,
				'display_name' => 'Bea',
				'pass_status'  => 'active',
			),
		);

		$html = $this->host_screen_html();

		$back   = strpos( $html, '<a class="button-secondary button-small" href="https://events.extrachill.com/events/' . self::EVENT_ID . '">Back to event</a>' );
		$header = strpos( $html, '<header class="ec-door-header" data-door-header>' );
		$title  = strpos( $html, '<h1 class="ec-door-header__title">Event ' . self::EVENT_ID . '</h1>' );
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
		$this->as_user( self::HOST_ID );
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
		$this->as_user( self::HOST_ID );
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
		$this->as_user( self::HOST_ID );
		$this->enable_guest_list();
		$this->stub_abilities(
			array(
				'extrachill/list-guest-list-parties' => static function () {
					return array(
						'allotments_enabled' => true,
						'parties'            => array(
							array(
								'name'      => 'Door Test Band',
								'status'    => 'active',
								'allotment' => 8,
								'used'      => 0,
							),
							array(
								'name'      => 'Asked Only',
								'status'    => 'pending',
								'allotment' => 4,
								'used'      => 0,
							),
						),
					);
				},
			)
		);

		$section = $this->setup_section( $this->setup_screen_html(), 'bands' );

		$this->assertStringContainsString( 'data-host-screen-bands', $section );
		$this->assertStringContainsString( 'Door Test Band — 0 of 8 spots', $section );
		$this->assertStringNotContainsString( 'Asked Only', $section, 'Pending requests are not bands yet.' );
		$this->assertStringContainsString( 'settings:' . self::EVENT_ID . ':form:bands', $section, 'Pending requests and Invite a band.' );
		$this->assertStringNotContainsString( 'data-host-screen-bands', $this->host_screen_html(), 'Not on the door.' );
	}

	public function test_host_screen_drops_the_community_widget_and_back_to_calendar(): void {
		$template = $this->source( 'inc/templates/guest-list.php' );
		$door     = $this->source( 'inc/core/guest-list-door.php' );

		$this->assertStringContainsString( "remove_action( 'extrachill_before_footer', 'extrachill_users_display_online_stats' );", $door );
		$this->assertStringContainsString( "remove_action( 'extrachill_above_footer', 'extrachill_display_back_to_home_link', 20 );", $door );
		$door_view = substr( $template, (int) strpos( $template, "if ( 'door' === \$view )" ) );
		$this->assertLessThan( strpos( $door_view, 'get_footer();' ), strpos( $door_view, 'extrachill_events_host_screen_drop_site_chrome();' ), 'Only the host screen view drops them, before the footer runs.' );
	}

	public function test_team_section_lists_the_team_with_access_switches(): void {
		$this->as_user( self::HOST_ID );
		$this->enable_guest_list();
		$this->seed_venue_team();

		$staffing = $this->setup_section( $this->setup_screen_html(), 'team' );
		$this->assertStringContainsString( 'The Royal American', $staffing );
		$this->assertStringNotContainsString( 'Gone Revoked', $staffing );
		$this->assertLessThan( strpos( $staffing, 'zed Door' ), strpos( $staffing, 'Amy Paused' ), 'A to Z.' );
		$this->assertMatchesRegularExpression( '#data-team-member="501".*?aria-checked="true"[^>]*>Access: On</button>#s', $staffing );
		$this->assertMatchesRegularExpression( '#data-team-member="502".*?aria-checked="false"[^>]*>Access: Off</button>#s', $staffing );
		$this->assertDoesNotMatchRegularExpression( '#data-team-member="' . self::HOST_ID . '"[^<]*<span[^>]*>Host Person</span>\s*<span[^>]*>Owner</span>\s*<form#', $staffing, 'Owners have no switch.' );
		$this->assertStringContainsString( 'value="ec_team_member_access"', $staffing );
		$this->assertStringContainsString( 'value="ec_team_member_add"', $staffing );
		$this->assertStringContainsString( 'Add team member', $staffing );
		$this->assertStringNotContainsString( 'ec_team_member', $this->host_screen_html(), 'No team controls at the door.' );
	}

	public function test_member_access_goes_through_the_venue_access_ability(): void {
		$this->as_user( self::HOST_ID );
		$this->seed_venue_team();

		$result = extrachill_events_host_screen_set_member_access( self::EVENT_ID, 502, true, 7 );

		$this->assertSame( true, $result['ok'] );
		$last = end( $GLOBALS['guest_check_in_test']['ability_calls'] );
		$this->assertSame( 'extrachill/set-venue-membership-access', $last[0] );
		$this->assertSame(
			array(
				'user_id'          => 502,
				'enabled'          => true,
				'expected_version' => 7,
				'venue_term_id'    => 88,
			),
			$last[1]
		);

		foreach ( array( self::HOST_ID, 503, 504, 999 ) as $locked ) {
			$error = extrachill_events_host_screen_set_member_access( self::EVENT_ID, $locked, false, 1 );
			$this->assertInstanceOf( WP_Error::class, $error, "User {$locked} can't be switched here." );
		}
	}

	public function test_add_team_member_goes_through_grant_door_access(): void {
		$this->as_user( self::HOST_ID );
		$this->seed_venue_team();

		extrachill_events_host_screen_add_member( self::EVENT_ID, ' new@example.com ' );

		$last = end( $GLOBALS['guest_check_in_test']['ability_calls'] );
		$this->assertSame( 'extrachill/grant-door-access', $last[0] );
		$this->assertSame(
			array(
				'email'         => 'new@example.com',
				'team_type'     => 'venue',
				'venue_term_id' => 88,
			),
			$last[1]
		);
		$this->assertInstanceOf( WP_Error::class, extrachill_events_host_screen_add_member( self::EVENT_ID, '' ) );
	}

	public function test_no_team_or_a_refused_list_means_no_manage_staffing(): void {
		$this->as_user( self::HOST_ID );
		$this->assertNull( extrachill_events_host_screen_team( self::EVENT_ID ), 'No venue or promoter.' );

		$GLOBALS['event_management_test']['terms'][ self::EVENT_ID ]['promoter'] = array(
			(object) array(
				'term_id' => 12,
				'name'    => 'Night Shift',
			),
		);
		$this->stub_abilities(
			array(
				'extrachill/list-promoter-memberships' => static function () {
					return new WP_Error( 'forbidden', 'No.' );
				},
			)
		);
		$this->assertNull( extrachill_events_host_screen_team( self::EVENT_ID ), 'The list ability refuses non-managers.' );
		$this->assertInstanceOf( WP_Error::class, extrachill_events_host_screen_add_member( self::EVENT_ID, 'a@example.com' ) );
	}

	public function test_guest_list_switch_sends_only_enabled(): void {
		$this->seed_venue_team();

		extrachill_events_host_screen_set_guest_list( self::EVENT_ID, true );

		$last = end( $GLOBALS['guest_check_in_test']['ability_calls'] );
		$this->assertSame( array( 'extrachill/set-event-perk', array( 'event' => (string) self::EVENT_ID, 'enabled' => true ) ), $last );
	}

	public function test_host_screen_url_reopens_a_setup_section(): void {
		$url = extrachill_events_host_screen_url( self::EVENT_ID, 'team', array( 'ec_staff' => 'added' ) );
		$this->assertStringStartsWith( 'https://events.extrachill.com/events/' . self::EVENT_ID . '/guest-list/setup/?', $url );
		$this->assertStringContainsString( 'ec_open=team', $url );
		$this->assertStringContainsString( 'ec_staff=added', $url );
		$this->assertStringEndsWith( '#ec-team', $url );
		$this->assertSame( $url, extrachill_events_host_screen_url( self::EVENT_ID, 'manage-staffing', array( 'ec_staff' => 'added' ) ), 'manage-staffing is an alias of team.' );
		$this->assertSame( 'https://events.extrachill.com/events/' . self::EVENT_ID . '/guest-list#ec-guest-list-door', extrachill_events_host_screen_url( self::EVENT_ID, 'not-a-section' ), 'Anything else goes to the door view.' );
		$this->assertSame( 'https://events.extrachill.com/events/' . self::EVENT_ID . '/guest-list/tickets/#ec-ticket-setup', extrachill_events_ticket_setup_url( self::EVENT_ID ) );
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
		$this->as_user( self::HOST_ID );

		// guest-list-page.php isn't loaded here (see the shims above), so pin its source.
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
		$this->as_user( self::HOST_ID );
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

	private const DOOR_STAFF_ID = 44;
	private const OWNER_ID      = 45;

	/** @var mixed $wpdb before seed_promoter_team(). */
	private $saved_wpdb = null;

	/**
	 * The show's promoter team: a door-staff member and the team owner.
	 *
	 * Whichever user_can() shim loaded first answers `ec_access_promoter`:
	 * this file's reads the caps list; EventManagementAuthorityTest's reads
	 * promoter memberships through its fake $wpdb, so seed both.
	 */
	private function seed_promoter_team(): void {
		$GLOBALS['event_management_test']['terms'][ self::EVENT_ID ]['promoter'] = array(
			(object) array(
				'term_id' => 12,
				'name'    => 'Night Shift',
			),
		);
		$GLOBALS['event_management_test']['caps'][ self::DOOR_STAFF_ID ] = array( 'ec_access_promoter' );
		$GLOBALS['event_management_test']['caps'][ self::OWNER_ID ]      = array( 'ec_access_promoter', 'ec_manage_promoter_members' );

		$this->saved_wpdb = $GLOBALS['wpdb'] ?? null;
		if ( class_exists( 'EventManagementTestWpdb' ) && function_exists( 'ec_team_fake_partition' ) ) {
			$GLOBALS['event_management_test']['options'][ \ExtraChillEvents\Core\BookingSchema::VERSION_OPTION ] = \ExtraChillEvents\Core\BookingSchema::SCHEMA_VERSION;
			$GLOBALS['wpdb'] = new EventManagementTestWpdb();
			foreach ( array( self::DOOR_STAFF_ID, self::OWNER_ID ) as $i => $user_id ) {
				$GLOBALS['wpdb']->rows[ ec_team_fake_partition( 'promoter', 'wp_' ) ][] = array(
					'id'                 => $i + 1,
					'promoter_term_id'   => 12,
					'user_id'            => $user_id,
					'is_owner'           => (int) ( self::OWNER_ID === $user_id ),
					'status'             => 'active',
					'version'            => 1,
					'created_by_user_id' => 1,
					'created_at'         => '2026-01-01 00:00:00',
					'updated_at'         => '2026-01-01 00:00:00',
					'revoked_by_user_id' => null,
					'revoked_at'         => null,
				);
			}
		}
	}

	private function forget_promoter_team(): void {
		unset( $GLOBALS['event_management_test']['caps'][ self::DOOR_STAFF_ID ], $GLOBALS['event_management_test']['caps'][ self::OWNER_ID ] );
		$GLOBALS['wpdb'] = $this->saved_wpdb;
	}

	public function test_only_people_who_may_set_the_show_up_get_setup(): void {
		$this->enable_guest_list();
		$this->seed_promoter_team();

		try {
			$this->assertTrue( extrachill_events_user_can_manage_event( self::DOOR_STAFF_ID, self::EVENT_ID ), 'Door staff work the door.' );
			$this->assertFalse( extrachill_events_user_can_set_up_event( self::DOOR_STAFF_ID, self::EVENT_ID ), 'Door staff do not set the show up.' );
			foreach ( array( self::HOST_ID, self::ADMIN_ID, self::OWNER_ID ) as $manager ) {
				$this->assertTrue( extrachill_events_user_can_set_up_event( $manager, self::EVENT_ID ), "User {$manager} may set the show up." );
			}
			$this->assertFalse( extrachill_events_user_can_set_up_event( self::GUEST_ID, self::EVENT_ID ) );
			$this->assertFalse( extrachill_events_user_can_set_up_event( 0, self::EVENT_ID ) );

			$this->assertSame( 'setup', extrachill_events_guest_list_page_view( self::EVENT_ID, self::OWNER_ID, 'setup' ) );
			$this->assertSame( 'tickets', extrachill_events_guest_list_page_view( self::EVENT_ID, self::HOST_ID, 'tickets' ) );
			$this->assertSame( 'door', extrachill_events_guest_list_page_view( self::EVENT_ID, self::DOOR_STAFF_ID, 'setup' ), 'Door staff asking for setup get the door.' );
			$this->assertSame( 'door', extrachill_events_guest_list_page_view( self::EVENT_ID, self::DOOR_STAFF_ID, 'tickets' ) );
			$this->assertSame( 'going', extrachill_events_guest_list_page_view( self::EVENT_ID, self::GUEST_ID, 'setup' ), 'Guests never get setup.' );

			$this->as_user( self::DOOR_STAFF_ID );
			$this->assertSame( '', $this->setup_screen_html(), 'Setup renders nothing for door staff.' );
			$this->assertSame( '', $this->ticket_setup_html(), 'Ticket setup renders nothing for door staff.' );
		} finally {
			$this->forget_promoter_team();
		}
	}

	public function test_door_staff_see_no_setup_link_and_a_manager_does(): void {
		$this->enable_guest_list();
		$this->seed_promoter_team();

		try {
			$this->as_user( self::DOOR_STAFF_ID );
			$door = $this->host_screen_html();
			$this->assertStringContainsString( 'data-door-header', $door, 'Door staff get the door view.' );
			$this->assertStringNotContainsString( 'data-door-setup-link', $door, 'Door staff never see Setup.' );
			$this->assertStringNotContainsString( '/guest-list/setup/', $door );

			foreach ( array( self::OWNER_ID, self::HOST_ID ) as $manager ) {
				$this->as_user( $manager );
				$door = $this->host_screen_html();
				$this->assertSame( 1, substr_count( $door, 'data-door-setup-link' ), "User {$manager} sees one Setup link." );
				$this->assertStringContainsString( '<a class="button-secondary button-small" href="https://events.extrachill.com/events/' . self::EVENT_ID . '/guest-list/setup/" data-door-setup-link>Setup</a>', $door );
			}
		} finally {
			$this->forget_promoter_team();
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
		$GLOBALS['guest_check_in_test']['door_rows'] = array(
			array(
				'kind'   => 'guest',
				'label'  => 'Amy',
				'code'   => 'AMY',
				'status' => 'active',
			),
		);

		try {
			$this->as_user( self::DOOR_STAFF_ID );
			$door = $this->host_screen_html();
			$this->assertStringContainsString( 'data-door-header', $door, 'Door staff get the door view.' );
			$this->assertSame( 1, substr_count( $door, 'data-door-list-filter ' ), 'Door staff still get Find a name.' );
			$this->assertStringContainsString( 'data-door-list-filter-status', $door, 'And the big red Not on the list.' );
			$this->assertStringContainsString( 'data-no-match="Not on the list"', $door );
			$this->assertStringNotContainsString( 'data-door-walk-up', $door, 'No walk-up button or result notices for door staff.' );
			$this->assertStringContainsString( '"canWalkUp":false', $door, 'The root context never offers a walk-up to door staff.' );

			foreach ( array( self::OWNER_ID, self::HOST_ID ) as $manager ) {
				$this->as_user( $manager );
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
		} finally {
			$this->forget_promoter_team();
		}
	}

	/**
	 * The server refuses a walk-up from door staff with a 403 even when they
	 * post straight to the ability (extrachill#2408).
	 */
	public function test_door_staff_get_a_403_adding_a_walk_up(): void {
		$this->enable_guest_list();
		$this->seed_promoter_team();

		try {
			$this->assertTrue( extrachill_events_user_can_manage_event( self::DOOR_STAFF_ID, self::EVENT_ID ), 'Door staff work the door.' );
			$this->assertFalse( extrachill_events_user_can_add_walk_up( self::DOOR_STAFF_ID, self::EVENT_ID ) );
			$this->assertTrue( extrachill_events_user_can_add_walk_up( self::OWNER_ID, self::EVENT_ID ) );
			$this->assertTrue( extrachill_events_user_can_add_walk_up( self::HOST_ID, self::EVENT_ID ) );

			$result = extrachill_events_add_door_walk_up( self::EVENT_ID, 'Talked Their Way In', self::DOOR_STAFF_ID );
			$this->assertInstanceOf( WP_Error::class, $result );
			$this->assertSame( 'walk_up_forbidden', $result->get_error_code() );
			$this->assertSame( 403, $result->get_error_data()['status'] );
		} finally {
			$this->forget_promoter_team();
		}
	}

	/** An empty list still has Find a name, so the first walk-up can be added. */
	public function test_an_empty_door_list_still_offers_find_a_name_and_the_walk_up_add(): void {
		$this->enable_guest_list();
		$this->as_user( self::HOST_ID );
		$GLOBALS['guest_check_in_test']['door_rows'] = array();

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

		$GLOBALS['guest_check_in_test']['door_rows'] = array(
			array(
				'kind'          => 'guest',
				'label'         => 'Mistap Morgan',
				'guest_name'    => 'Mistap Morgan',
				'code'          => 'MORGAN',
				'status'        => 'redeemed',
				'checked_in_at' => $long_ago,
				'checked_in_by' => self::OWNER_ID,
			),
			array(
				'kind'       => 'guest',
				'label'      => 'Mistap Morgana',
				'guest_name' => 'Mistap Morgana',
				'code'       => 'MORGANA',
				'status'     => 'active',
			),
		);

		$undo_button = '<button type="button" class="button-secondary button-medium" data-door-undo data-wp-on--click="actions.undoDoorRow"';

		try {
			// A manager may undo any check-in.
			$this->as_user( self::OWNER_ID );
			$this->assertSame( 1, substr_count( $this->host_screen_html(), $undo_button ), 'Undo shows on the one checked-in row.' );

			// Door staff an hour later, someone else's check-in: no Undo.
			$this->as_user( self::DOOR_STAFF_ID );
			$door = $this->host_screen_html();
			$this->assertSame( 0, substr_count( $door, $undo_button ) );
			$this->assertStringContainsString( 'data-door-undo style="display:none"', $door, 'Undo is still bound, hidden, for a check-in made from this phone.' );

			// The staffer who made it, or anyone inside the window, gets Undo.
			$GLOBALS['guest_check_in_test']['door_rows'][0]['checked_in_by'] = self::DOOR_STAFF_ID;

			$this->assertSame( 1, substr_count( $this->host_screen_html(), $undo_button ) );
			$GLOBALS['guest_check_in_test']['door_rows'][0]['checked_in_by'] = self::OWNER_ID;
			$GLOBALS['guest_check_in_test']['door_rows'][0]['checked_in_at'] = gmdate( 'Y-m-d H:i:s', time() - 30 );
			$this->assertSame( 1, substr_count( $this->host_screen_html(), $undo_button ) );

			// Every row can check in again after an undo, and Morgana's Check in is there.
			$door = $this->host_screen_html();
			$this->assertStringContainsString( 'data-pass-code="MORGAN" style="display:none" data-wp-on--click="actions.redeemDoorRow"', $door );
			$this->assertStringContainsString( 'data-pass-code="MORGANA" data-wp-on--click="actions.redeemDoorRow"', $door );
		} finally {
			$this->forget_promoter_team();
		}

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
		$rows = array();
		foreach ( array( 'BUY1', 'BUY2', 'BUY3', 'BUY4' ) as $i => $code ) {
			$rows[] = array(
				'kind'        => 'guest',
				'label'       => 'Ticket · Dana' . ( $i ? ' +' . $i : '' ),
				'guest_name'  => 'Dana',
				'code'        => $code,
				'status'      => 0 === $i ? 'redeemed' : 'active',
				'source_kind' => 'ticket',
				'door_group'  => 1,
			);
		}
		foreach ( array( 'JAKE', 'JAKE1', 'JAKE2' ) as $i => $code ) {
			$rows[] = array(
				'kind'        => 'guest',
				'label'       => 'Jake' . ( $i ? ' +' . $i : '' ),
				'guest_name'  => 'Jake' . ( $i ? ' +' . $i : '' ),
				'code'        => $code,
				'status'      => 'active',
				'source_kind' => 'guest_list',
				'added_by'    => 'Gardner',
				'door_group'  => 2,
			);
		}
		$GLOBALS['guest_check_in_test']['door_rows'] = $rows;
	}

	public function test_headcount_counts_every_ticket_and_plus_one_as_a_person(): void {
		$this->seed_headcount_rows();
		$rows = extrachill_events_guest_list_door_rows( $GLOBALS['guest_check_in_test']['door_rows'] );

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
		$this->as_user( self::HOST_ID );
		$html = $this->host_screen_html();
		$this->assertStringContainsString( 'data-door-count="all" data-in="1" data-total="7">1 of 7 in</strong>', $html, 'The sticky header counts people.' );
		$this->assertMatchesRegularExpression( '#Guest list</span>\s*<span class="ec-door-section__count" data-door-count="section" data-in="0" data-total="3">0 of 3 in</span>#', $html );
		$this->assertMatchesRegularExpression( '#Extra Chill tickets</span>\s*<span class="ec-door-section__count" data-door-count="section" data-in="1" data-total="4">1 of 4 in</span>#', $html );
		$this->assertStringContainsString( '1 of 4 in', $html, 'The buyer\'s row shows their own count.' );
	}

	/** Door Test Band (4 members x 2 spots): three names, one in; a +1 party; a host comp. */
	private function seed_band_rows(): void {
		$band = static function ( string $name, string $code, string $status, int $group ): array {
			return array(
				'kind'        => 'guest',
				'label'       => $name . ' (Door Test Band)',
				'door_name'   => $name,
				'guest_name'  => $name,
				'code'        => $code,
				'status'      => $status,
				'source'      => 'Door Test Band',
				'source_kind' => 'band',
				'party_spots' => 8,
				'door_group'  => $group,
			);
		};
		$GLOBALS['guest_check_in_test']['door_rows'] = array(
			$band( 'Amy Drums', 'AMY', 'redeemed', 0 ),
			$band( 'Jake', 'JAKE', 'active', 1 ),
			$band( 'Jake +1', 'JAKE1', 'active', 1 ),
			array(
				'kind'        => 'guest',
				'label'       => 'Pat Comp',
				'guest_name'  => 'Pat Comp',
				'code'        => 'PAT',
				'status'      => 'active',
				'source_kind' => 'guest_list',
				'added_by'    => 'Door Test Band',
				'door_group'  => 3,
			),
		);
	}

	public function test_band_counts_say_people_in_out_of_the_bands_spots(): void {
		$this->seed_band_rows();
		$rows = extrachill_events_guest_list_door_rows( $GLOBALS['guest_check_in_test']['door_rows'] );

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
		$this->as_user( self::HOST_ID );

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
		$this->as_user( self::HOST_ID );
		$this->seed_headcount_rows();
		$this->seed_venue_team();

		$door = $this->host_screen_html();
		foreach ( array( 'name="ticket', 'name="price', 'ticket_types', 'name="codes', 'discount', 'name="names"', 'names_file', 'names_image', 'type="file"', '<textarea', 'name="email"', 'name="capacity"', 'name="password"', 'name="vendor"', 'ec_team_member', 'ec_guest_list_toggle', 'ec_guest_list_bulk_add', 'ec_guest_list_settings', 'settings:' ) as $setup_only ) {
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
		$this->as_user( self::HOST_ID );

		$this->assertStringNotContainsString( ':tickets', $this->host_screen_html() );
		$setup = $this->setup_screen_html();
		$this->assertStringNotContainsString( ':tickets', $setup, 'Setup never renders the ticket part.' );
		foreach ( array( 'settings', 'share', 'bands', 'add' ) as $part ) {
			$this->assertStringContainsString( 'settings:' . self::EVENT_ID . ':form:' . $part, $setup );
		}
		$this->assertStringContainsString( 'href="https://events.extrachill.com/events/' . self::EVENT_ID . '/guest-list/tickets/#ec-ticket-setup" data-ticket-setup-link', $setup, 'One link to ticket setup.' );

		$_GET['ec_tickets_saved'] = '1';
		$tickets                  = $this->ticket_setup_html();
		$this->assertStringContainsString( 'settings:' . self::EVENT_ID . ':form:tickets', $tickets, 'Ticket setup has its own page.' );
		$this->assertStringContainsString( 'Tickets saved.', $tickets );
		$this->assertStringContainsString( 'href="https://events.extrachill.com/events/' . self::EVENT_ID . '/guest-list/setup/">Back to setup</a>', $tickets );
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

		$this->as_user( self::GUEST_ID );
		$this->assertSame( '', $this->host_screen_html() );
		$this->as_user( 0 );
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
