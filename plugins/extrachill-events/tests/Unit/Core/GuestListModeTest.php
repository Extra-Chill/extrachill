<?php
/**
 * Guest list access modes and set-event-perk field handling (extrachill#1246).
 *
 * Covers: the legacy migration mapping (password → password, otherwise
 * going), that it is read-time and idempotent; extrachill_events_apply_perk_access()
 * mode/password rules; set-event-perk treating empty or omitted fields as
 * unchanged, with explicit clear_password and clear_text; the /guest-list
 * view each viewer gets; and CSV/TXT name parsing.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChill\Users\Teams\TeamMembershipRepository;
use ExtraChillEvents\Abilities\EventPerkAbilities;
use ExtraChillEvents\Abilities\TicketAbilities;
use ExtraChillEvents\Tests\Support\GuestListFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';
require_once dirname( __DIR__, 2 ) . '/Support/GuestListFixtures.php';

final class GuestListModeTest extends WP_UnitTestCase {
	use GuestListFixtures {
		set_up as set_up_events_site;
	}

	private EventPerkAbilities $abilities;
	private int $event;

	/** Edits the show, so hosts it. */
	private int $host_id;

	/** A logged-in guest. */
	private int $guest_id;

	public function set_up(): void {
		$this->set_up_events_site();
		$this->host_id   = $this->create_user( 'editor' );
		$this->guest_id  = $this->create_user();
		$this->event     = $this->create_event(
			array(
				'post_title'  => 'Mode Show',
				'post_author' => $this->host_id,
			)
		);
		$this->abilities = new EventPerkAbilities();
	}

	private function meta( string $key ) {
		return metadata_exists( 'post', $this->event, $key ) ? get_post_meta( $this->event, $key, true ) : null;
	}

	private function set( array $input ) {
		return $this->abilities->set_event_perk( array( 'event' => (string) $this->event ) + $input );
	}

	/** A submitter can reach ticket setup and save only ticket fields without door or guest list access. */
	public function test_artist_submitter_gets_ticket_setup_only(): void {
		ec_feature_set_tier( 'shop', 'public' );
		$artist = $this->create_artist( 'Slim', $this->guest_id );
		wp_update_post(
			array(
				'ID'          => $this->event,
				'post_author' => $this->guest_id,
			)
		);
		update_post_meta( $this->event, '_datamachine_submitted_by', $this->guest_id );
		wp_set_current_user( $this->guest_id );
		$input = array(
			'event'         => (string) $this->event,
			'ticket_seller' => array(
				'type' => 'artist',
				'id'   => $artist,
			),
		);

		$this->assertTrue( extrachill_events_user_can_reach_guest_list_page( $this->event, $this->guest_id, 'tickets' ) );
		$this->assertSame( 'pass_only', extrachill_events_guest_list_page_view( $this->event, $this->guest_id, 'setup' ) );
		$this->assertSame( 'tickets', extrachill_events_guest_list_page_view( $this->event, $this->guest_id, 'tickets' ) );
		$this->assertFalse( extrachill_events_user_can_manage_event( $this->guest_id, $this->event ) );
		$this->assertFalse( extrachill_events_user_can_set_up_event( $this->guest_id, $this->event ) );
		$this->assertSame( 'event_perk_forbidden', $this->abilities->can_manage_event_perk( $input + array( 'enabled' => true ) )->get_error_code() );
		$this->assertTrue( $this->abilities->can_manage_event_perk( $input ) );
		$this->assertTrue( $this->abilities->set_event_perk( $input )['success'] );
		$this->assertSame( $input['ticket_seller'], $this->meta( TicketAbilities::META_KEY )['ticket_seller'] );
		$this->assertFalse( extrachill_events_perk_enabled( $this->event ) );

		// Now the artist sells the show, so they work its door (extrachill#2671),
		// but setup and the guest list stay with the show's hosts.
		$this->assertTrue( extrachill_events_user_can_manage_event( $this->guest_id, $this->event ) );
		$this->assertFalse( extrachill_events_user_hosts_event( $this->guest_id, $this->event ) );
		$this->assertFalse( extrachill_events_user_can_set_up_event( $this->guest_id, $this->event ) );
		$this->assertSame( 'door', extrachill_events_guest_list_page_view( $this->event, $this->guest_id, 'setup' ) );
		$this->assertSame( 'event_perk_forbidden', $this->abilities->can_manage_event_perk( $input + array( 'enabled' => true ) )->get_error_code() );

		// A bandmate without finance access is not the seller.
		$repository = new TeamMembershipRepository();
		$this->assertSame( 1, $repository->mutate( 'artist', $artist, $this->guest_id, 1, false, false, $this->host_id ) );
		$this->assertFalse( extrachill_events_user_can_manage_event( $this->guest_id, $this->event ) );
		$this->assertSame( 'pass_only', extrachill_events_guest_list_page_view( $this->event, $this->guest_id, '' ) );
	}

	// Migration mapping.

	public function test_legacy_password_list_reads_as_password_mode(): void {
		extrachill_events_set_perk_password( $this->event, 'spooky' );

		$this->assertSame( 'password', extrachill_events_get_perk_mode( $this->event ) );
		$this->assertNull( $this->meta( EXTRACHILL_EVENTS_PERK_MODE_META ), 'The mapping is derived on read; nothing is written.' );
	}

	public function test_legacy_open_perk_reads_as_going_mode(): void {
		$this->assertSame( 'going', extrachill_events_get_perk_mode( $this->event ) );
		$this->assertFalse( extrachill_events_guest_list_is_gated( $this->event ) );
	}

	public function test_migration_is_idempotent_and_a_stored_mode_wins(): void {
		extrachill_events_set_perk_password( $this->event, 'spooky' );
		$first  = extrachill_events_get_perk_mode( $this->event );
		$second = extrachill_events_get_perk_mode( $this->event );
		$this->assertSame( $first, $second );

		// A save with nothing access-related changed stores the same mode.
		$this->assertSame( 'password', extrachill_events_apply_perk_access( $this->event, null, null, false ) );
		$this->assertSame( 'password', extrachill_events_get_perk_mode( $this->event ) );

		extrachill_events_set_perk_mode( $this->event, 'host_list' );
		$this->assertSame( 'host_list', extrachill_events_get_perk_mode( $this->event ), 'A stored mode beats the derived one.' );
	}

	public function test_an_unknown_stored_mode_falls_back_to_the_mapping(): void {
		update_post_meta( $this->event, EXTRACHILL_EVENTS_PERK_MODE_META, 'bogus' );

		$this->assertSame( 'going', extrachill_events_get_perk_mode( $this->event ) );
		$this->assertFalse( extrachill_events_set_perk_mode( $this->event, 'bogus' ) );
	}

	// apply_perk_access rules.

	public function test_host_list_needs_no_password_and_refuses_claims(): void {
		$this->assertSame( 'host_list', extrachill_events_apply_perk_access( $this->event, 'host_list', null, false ) );

		$this->assertTrue( extrachill_events_guest_list_is_gated( $this->event ) );
		$this->assertFalse( extrachill_events_guest_list_accepts_claims( $this->event ) );
		$this->assertSame( 'guest_list_host_managed', extrachill_events_guest_list_claim_error( $this->event, '' )->get_error_code() );
	}

	public function test_password_mode_without_a_password_is_refused_before_writing(): void {
		$result = extrachill_events_apply_perk_access( $this->event, 'password', null, false );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'perk_password_required', $result->get_error_code() );
		$this->assertNull( $this->meta( EXTRACHILL_EVENTS_PERK_MODE_META ) );
	}

	public function test_setting_a_password_on_an_open_list_makes_it_a_password_list(): void {
		$this->assertSame( 'password', extrachill_events_apply_perk_access( $this->event, null, 'spooky', false ) );
		$this->assertTrue( extrachill_events_guest_list_accepts_claims( $this->event ) );
		$this->assertNull( extrachill_events_guest_list_claim_error( $this->event, 'spooky' ) );
		$this->assertNotNull( extrachill_events_guest_list_claim_error( $this->event, 'nope' ) );
	}

	public function test_clearing_the_password_reopens_a_password_list_but_keeps_a_host_list(): void {
		extrachill_events_apply_perk_access( $this->event, null, 'spooky', false );
		$this->assertSame( 'going', extrachill_events_apply_perk_access( $this->event, null, null, true ) );

		extrachill_events_apply_perk_access( $this->event, 'host_list', 'spooky', false );
		$this->assertSame( 'host_list', extrachill_events_apply_perk_access( $this->event, null, null, true ) );
		$this->assertFalse( extrachill_events_perk_password_required( $this->event ) );
	}

	public function test_an_invalid_mode_is_refused(): void {
		$this->assertSame( 'invalid_perk_mode', extrachill_events_apply_perk_access( $this->event, 'vip', null, false )->get_error_code() );
	}

	// set-event-perk field handling.

	public function test_set_event_perk_outputs_the_mode(): void {
		$result = $this->set(
			array(
				'enabled' => true,
				'text'    => 'Extra Chill guest list',
				'mode'    => 'host_list',
			)
		);

		$this->assertSame( 'host_list', $result['event']['mode'] );
		$this->assertTrue( $result['event']['enabled'] );
		$source = (string) file_get_contents( dirname( __DIR__, 3 ) . '/inc/Abilities/EventPerkAbilities.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- get-event-perk needs the pass table; check its output source-level.
		$this->assertSame( 2, substr_count( $source, "'mode'               => extrachill_events_get_perk_mode( \$post->ID )," ), 'set- and get-event-perk both output the mode.' );
	}

	public function test_empty_password_keeps_the_text_and_the_password(): void {
		$this->set(
			array(
				'enabled'  => true,
				'text'     => 'Extra Chill guest list',
				'password' => 'spooky',
			)
		);
		$hash = $this->meta( EXTRACHILL_EVENTS_PERK_PASSWORD_META );

		$result = $this->set( array( 'password' => '' ) );

		$this->assertSame( 'Extra Chill guest list', $result['event']['text'] );
		$this->assertTrue( $result['event']['enabled'], 'Omitting enabled keeps the perk on.' );
		$this->assertTrue( $result['event']['password_required'] );
		$this->assertSame( $hash, $this->meta( EXTRACHILL_EVENTS_PERK_PASSWORD_META ) );
		$this->assertSame( 'password', $result['event']['mode'] );
	}

	public function test_empty_text_keeps_the_text_and_clear_text_removes_it(): void {
		$this->set(
			array(
				'enabled' => true,
				'text'    => 'Extra Chill guest list',
			)
		);

		$this->assertSame( 'Extra Chill guest list', $this->set( array( 'text' => '' ) )['event']['text'] );
		$this->assertSame( '', $this->set( array( 'clear_text' => true ) )['event']['text'] );
	}

	public function test_clear_password_removes_only_the_password(): void {
		$this->set(
			array(
				'enabled'  => true,
				'text'     => 'Extra Chill guest list',
				'password' => 'spooky',
			)
		);

		$result = $this->set( array( 'clear_password' => true ) );

		$this->assertFalse( $result['event']['password_required'] );
		$this->assertNull( $this->meta( EXTRACHILL_EVENTS_PERK_PASSWORD_META ) );
		$this->assertSame( 'Extra Chill guest list', $result['event']['text'] );
		$this->assertSame( 'going', $result['event']['mode'] );
	}

	public function test_password_mode_without_a_password_writes_nothing(): void {
		$result = $this->set(
			array(
				'enabled' => true,
				'mode'    => 'password',
			)
		);

		$this->assertSame( 'perk_password_required', $result->get_error_code() );
		$this->assertNull( $this->meta( EXTRACHILL_EVENTS_PERK_ENABLED_META ) );
		$this->assertNull( $this->meta( '_extrachill_ticket_offer' ) );
	}

	public function test_set_event_perk_schema_exposes_mode_and_clear_password(): void {
		$source = (string) file_get_contents( dirname( __DIR__, 3 ) . '/inc/Abilities/EventPerkAbilities.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Source-level read.
		foreach ( array( "'mode'", "'clear_password'", "'clear_text'" ) as $field ) {
			$this->assertStringContainsString( $field, $source );
		}
	}

	// /guest-list views.

	public function test_a_host_gets_the_door_view_in_every_mode(): void {
		foreach ( array( 'host_list', 'going' ) as $mode ) {
			extrachill_events_set_perk_mode( $this->event, $mode );
			$this->assertSame( 'door', extrachill_events_guest_list_page_view( $this->event, $this->host_id ) );
		}
	}

	public function test_guests_get_the_view_for_the_mode(): void {
		$this->assertSame( 'pass_only', extrachill_events_guest_list_page_view( $this->event, 0 ), 'No perk (a ticket-only page): pass links only.' );
		update_post_meta( $this->event, EXTRACHILL_EVENTS_PERK_ENABLED_META, true );

		extrachill_events_apply_perk_access( $this->event, 'host_list', null, false );
		$this->assertSame( 'host_managed', extrachill_events_guest_list_page_view( $this->event, 0 ) );
		$this->assertSame( 'host_managed', extrachill_events_guest_list_page_view( $this->event, $this->guest_id ), 'A logged-in non-host is still a guest.' );

		extrachill_events_apply_perk_access( $this->event, 'password', 'spooky', false );
		$this->assertSame( 'claim', extrachill_events_guest_list_page_view( $this->event, 0 ) );

		extrachill_events_apply_perk_access( $this->event, 'going', null, true );
		$this->assertSame( 'going', extrachill_events_guest_list_page_view( $this->event, 0 ) );
	}

	public function test_every_enabled_perk_has_a_guest_list_page(): void {
		$source = (string) file_get_contents( dirname( __DIR__, 3 ) . '/inc/core/guest-list-page.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Source-level read; the file's URL helpers collide with sibling stubs.

		$this->assertStringContainsString( '( $has_tickets || extrachill_events_perk_enabled( $event_id ) )', $source, 'Pass links open in every mode, not only password mode.' );
		$this->assertStringNotContainsString( 'perk_password_required', $source );
	}

	public function test_guest_template_has_no_password_prompt_outside_password_mode(): void {
		$source = (string) file_get_contents( dirname( __DIR__, 3 ) . '/inc/templates/guest-list.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Source-level read.

		$door     = strpos( $source, "'door' === \$view" );
		$managed  = strpos( $source, "'host_managed' === \$view" );
		$going    = strpos( $source, "'going' === \$view" );
		$password = strpos( $source, 'name="password"' );
		$this->assertNotFalse( $door );
		$this->assertNotFalse( $managed );
		$this->assertNotFalse( $going );
		$this->assertGreaterThan( $going, $password, 'The password field only renders in the claim (password mode) branch.' );
		$this->assertStringContainsString( 'managed by the host', $source );
		$this->assertStringContainsString( 'extrachill_events_render_door_document', $source, 'The door view is its own minimal document (extrachill#2231).' );
		$this->assertStringContainsString( 'extrachill_events_render_guest_list_door', (string) file_get_contents( dirname( __DIR__, 3 ) . '/inc/core/guest-list-door.php' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Source-level read.
	}

	public function test_door_view_lists_checked_in_and_active_passes_only(): void {
		$rows = extrachill_events_guest_list_door_rows(
			array(
				array(
					'kind'         => 'attendee',
					'user_id'      => 7,
					'display_name' => 'Amy',
					'pass_status'  => 'redeemed',
				),
				array(
					'kind'         => 'attendee',
					'user_id'      => 8,
					'display_name' => 'Going Only',
					'pass_status'  => '',
				),
				array(
					'kind'   => 'guest',
					'label'  => 'Jake',
					'code'   => 'AAAA',
					'status' => 'active',
				),
				array(
					'kind'   => 'guest',
					'label'  => 'Gone',
					'code'   => 'BBBB',
					'status' => 'revoked',
				),
			)
		);

		$this->assertSame( array( 'Amy', 'Jake' ), array_column( $rows, 'name' ) );
		$this->assertSame( array( true, false ), array_column( $rows, 'checked_in' ) );
	}

	// Upload parsing.

	public function test_text_parsing_skips_blank_lines_and_trims(): void {
		$this->assertSame(
			array( 'Jane Doe', 'Smith, John', 'Al +1' ),
			extrachill_events_parse_guest_list_names( "\xEF\xBB\xBF  Jane Doe \r\n\r\n   \nSmith, John\n\tAl  +1\n" )
		);
	}

	public function test_csv_parsing_takes_the_first_cell_and_skips_a_header(): void {
		$csv = "Name,Email\n\"Doe, Jane\",jane@example.com\nJake,\n,orphan@example.com\n\n";

		$this->assertSame( array( 'Doe, Jane', 'Jake' ), extrachill_events_parse_guest_list_names( $csv, 'csv' ) );
	}

	public function test_csv_without_a_header_keeps_the_first_row(): void {
		$this->assertSame( array( 'Jane', 'Jake' ), extrachill_events_parse_guest_list_names( "Jane\nJake", 'csv' ) );
	}

	public function test_name_keys_ignore_case_and_spacing(): void {
		$this->assertSame( extrachill_events_guest_list_name_key( 'Jane  Doe' ), extrachill_events_guest_list_name_key( ' jane doe ' ) );
	}
}
