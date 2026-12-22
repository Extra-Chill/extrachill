<?php
/**
 * Managed event abilities: which events a venue or promoter team member can list and edit.
 *
 * @package ExtraChillEvents\Tests
 */

use AgentsAPI\AI\WP_Agent_Execution_Principal;
use DataMachineEvents\Core\EventDatesTable;
use DataMachineEvents\Core\EventOwnership;
use ExtraChillEvents\Abilities\ManagedEventAbilities;
use ExtraChillEvents\Core\BookingSchema;
use ExtraChillEvents\Core\ManagedEventFinder;
use ExtraChillEvents\Tests\Support\GuestListFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';
require_once dirname( __DIR__, 2 ) . '/Support/GuestListFixtures.php';

final class ManagedEventAbilitiesTest extends WP_UnitTestCase {
	use GuestListFixtures {
		set_up as set_up_events_site;
		wpSetUpBeforeClass as install_guest_list_schema;
		wpTearDownAfterClass as drop_guest_list_schema;
	}

	private ManagedEventAbilities $ability;
	private int $venue_a;
	private int $venue_b;
	private int $promoter;
	private int $venue_member;
	private int $promoter_member;
	private int $author;
	private int $admin;

	/** @var int Event at venue A. */
	private int $at_a;

	/** @var int Event at venue B tagged with the promoter. */
	private int $at_b;

	/** @var int Event at venue B written by the author. */
	private int $authored;

	/** @var int Draft event at venue A. */
	private int $draft;

	/** Install the booking schema too: an event update checks it for conflicts and is refused when it cannot. */
	public static function wpSetUpBeforeClass(): void {
		self::install_guest_list_schema();
		switch_to_blog( (int) ec_get_blog_id( 'events' ) );
		BookingSchema::install();
		restore_current_blog();
	}

	public static function wpTearDownAfterClass(): void {
		global $wpdb;
		self::drop_guest_list_schema();
		switch_to_blog( (int) ec_get_blog_id( 'events' ) );
		foreach ( $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( str_replace( 'bookings', '', BookingSchema::bookings_table() ) ) . '%' ) ) as $table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Disposable integration schema.
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Disposable integration schema.
		}
		delete_option( BookingSchema::VERSION_OPTION );
		restore_current_blog();
	}

	public function set_up(): void {
		$this->set_up_events_site();
		$this->venue_a         = $this->create_term( 'venue', 'The A Room' );
		$this->venue_b         = $this->create_term( 'venue', 'B & Sons Hall' );
		foreach ( array( $this->venue_a, $this->venue_b ) as $venue ) {
			update_term_meta( $venue, '_venue_timezone', 'America/New_York' );
		}
		$this->promoter        = $this->create_promoter( 'X Presents' );
		$this->venue_member    = $this->create_user();
		$this->promoter_member = $this->create_promoter_member( $this->promoter );
		$this->author          = $this->create_user( 'author' );
		$this->admin           = $this->create_user( 'administrator' );
		$this->add_team_member( 'venue', $this->venue_a, $this->venue_member, false );

		$this->at_a     = $this->managed_event( '+3 days', array( 'venue' => $this->venue_a ) );
		$this->at_b     = $this->managed_event(
			'+4 days',
			array(
				'venue'    => $this->venue_b,
				'promoter' => $this->promoter,
			)
		);
		$this->authored = $this->managed_event( '+5 days', array( 'venue' => $this->venue_b ), array( 'post_author' => $this->author ) );
		$this->draft    = $this->managed_event( '+6 days', array( 'venue' => $this->venue_a ), array( 'post_status' => 'draft' ) );
		$this->ability  = new ManagedEventAbilities( null, null, null, false );
		wp_set_current_user( $this->venue_member );
	}

	/** Create a dated event with a real event details block. */
	private function managed_event( string $start, array $terms, array $args = array() ): int {
		$block = array(
			'startDate' => substr( $this->event_start( $start ), 0, 10 ),
			'startTime' => '18:00',
			'price'     => '$10',
		);
		return $this->create_event(
			$args + array(
				'post_author'  => $this->admin,
				'post_content' => '<!-- wp:data-machine-events/event-details ' . wp_json_encode( $block ) . ' --><div class="wp-block-data-machine-events-event-details"></div><!-- /wp:data-machine-events/event-details -->',
			),
			$start,
			$terms
		);
	}

	/** Read the event details block an update stored. */
	private function stored_block( int $event_id ): array {
		return parse_blocks( get_post( $event_id )->post_content )[0];
	}

	private function list_ids( array $input = array() ): array {
		$result = $this->ability->list_events( $input );
		$this->assertIsArray( $result );
		return array_column( $result['events'], 'id' );
	}

	/** Run as an agent acting for a user, optionally limited to some capabilities. */
	private function as_principal( int $user_id, ?array $ceiling ): void {
		remove_all_filters( 'agents_api_execution_principal', 99 );
		$principal = WP_Agent_Execution_Principal::user_session(
			$user_id,
			'test-agent',
			WP_Agent_Execution_Principal::REQUEST_CONTEXT_REST,
			array(),
			null,
			null,
			null === $ceiling ? null : new WP_Agent_Capability_Ceiling( $user_id, $ceiling )
		);
		add_filter( 'agents_api_execution_principal', static fn() => $principal, 99 );
	}

	/** Assert that no update reached any event. */
	private function assertNothingUpdated(): void {
		foreach ( array( $this->at_a, $this->at_b, $this->authored, $this->draft ) as $event_id ) {
			$this->assertSame( '$10', $this->stored_block( $event_id )['attrs']['price'] );
			$this->assertOwner( 0, $event_id );
		}
	}

	/** Assert who took ownership of an event, or 0 for nobody. Older Data Machine Events releases do not record it. */
	private function assertOwner( int $user_id, int $event_id ): void {
		if ( class_exists( EventOwnership::class ) ) {
			$this->assertSame( $user_id > 0 ? EventOwnership::OWNER_HUMAN : '', EventOwnership::explicitOwnership( $event_id ) );
			$this->assertSame( $user_id, (int) get_post_meta( $event_id, EventOwnership::OWNERSHIP_BY_META_KEY, true ) );
		}
	}

	public function test_venue_member_lists_only_their_venues_published_events(): void {
		$past = $this->managed_event( '-3 days', array( 'venue' => $this->venue_a ) );

		$this->assertTrue( $this->ability->can_list( array() ) );
		$result = $this->ability->list_events( array() );
		$this->assertSame( array( $this->at_a ), array_column( $result['events'], 'id' ), 'Upcoming by default.' );
		$this->assertSame(
			array(
				'all'       => false,
				'venues'    => array(
					array(
						'id'   => $this->venue_a,
						'name' => 'The A Room',
					),
				),
				'promoters' => array(),
			),
			$result['managed']
		);
		$this->assertSame( array( $past ), $this->list_ids( array( 'when' => 'past' ) ) );
	}

	public function test_promoter_member_lists_promoter_events_with_projection(): void {
		$start = $this->event_start( '+4 days' );
		$end   = substr( $start, 0, 10 ) . ' 23:30:00';
		$this->assertTrue( EventDatesTable::upsert( $this->at_b, $start, $end ) );
		update_post_meta( $this->at_b, '_extrachill_event_perk_enabled', '1' );
		extrachill_events_set_perk_password( $this->at_b, 'secret' );
		wp_set_current_user( $this->promoter_member );

		$result = $this->ability->list_events( array() );
		$this->assertSame(
			array(
				array(
					'id'         => $this->at_b,
					'title'      => get_post( $this->at_b )->post_title,
					'start'      => $start,
					'end'        => $end,
					'venue'      => array(
						'id'   => $this->venue_b,
						'name' => 'B & Sons Hall',
					),
					'promoters'  => array(
						array(
							'id'   => $this->promoter,
							'name' => 'X Presents',
						),
					),
					'permalink'  => get_permalink( $this->at_b ),
					'guest_list' => array(
						'enabled'           => true,
						'mode'              => 'password',
						'password_required' => true,
					),
				),
			),
			$result['events']
		);
		$this->assertSame( 1, $result['total'] );
	}

	public function test_random_user_lists_nothing_and_cannot_update(): void {
		wp_set_current_user( $this->create_user() );
		$this->assertSame( array(), $this->list_ids() );
		foreach ( array( $this->at_a, $this->at_b, $this->authored ) as $id ) {
			$this->assertSame( 'managed_event_forbidden', $this->ability->can_update( array( 'event' => $id ) )->get_error_code() );
		}
		$this->assertSame( 'managed_events_scope_forbidden', $this->ability->can_list( array( 'scope' => 'all' ) )->get_error_code() );
	}

	public function test_signed_out_is_denied(): void {
		wp_set_current_user( 0 );
		$error = $this->ability->can_list( array() );
		$this->assertSame( 'managed_events_authentication_required', $error->get_error_code() );
		$this->assertSame( 401, $error->get_error_data()['status'] );
		$this->assertSame( 'managed_events_authentication_required', $this->ability->update_event( array( 'event' => $this->at_a ) )->get_error_code() );
	}

	public function test_filters_and_paging_pass_through(): void {
		$past = array();
		foreach ( array( '-10 days', '-9 days', '-8 days', '-2 days' ) as $start ) {
			$past[ $start ] = $this->managed_event( $start, array( 'venue' => $this->venue_a ) );
		}
		wp_set_current_user( $this->admin );
		$this->assertSame(
			array( $this->at_b, $this->authored ),
			$this->list_ids(
				array(
					'scope'         => 'all',
					'venue_term_id' => $this->venue_b,
				)
			)
		);
		$this->assertSame(
			array( $this->at_b ),
			$this->list_ids(
				array(
					'scope'            => 'all',
					'promoter_term_id' => $this->promoter,
				)
			)
		);
		$page = $this->ability->list_events(
			array(
				'scope'     => 'all',
				'limit'     => 2,
				'page'      => 2,
				'when'      => 'past',
				'date_from' => substr( $this->event_start( '-10 days' ), 0, 10 ),
				'date_to'   => substr( $this->event_start( '-8 days' ), 0, 10 ),
			)
		);
		$this->assertSame( array( $past['-10 days'] ), array_column( $page['events'], 'id' ), 'Most recent first, second page.' );
		$this->assertSame( array( 3, 2, 2 ), array( $page['total'], $page['page'], $page['limit'] ) );
		$this->assertSame( 'managed_events_invalid_date', $this->ability->list_events( array( 'date_from' => '2026-02-30' ) )->get_error_code() );
	}

	public function test_venue_member_filter_cannot_widen_scope(): void {
		$this->assertSame( array(), $this->list_ids( array( 'venue_term_id' => $this->venue_b ) ) );
		$this->assertSame( 'managed_events_scope_forbidden', $this->ability->list_events( array( 'scope' => 'all' ) )->get_error_code() );
	}

	public function test_manager_updates_own_event_and_takes_ownership(): void {
		$this->assertTrue( $this->ability->can_update( array( 'event' => $this->at_a ) ) );
		$result = $this->ability->update_event(
			array(
				'event'       => $this->at_a,
				'startTime'   => '9pm',
				'description' => 'Doors at 8.',
				'ticketUrl'   => 'https://tickets.example/101',
			)
		);
		$this->assertSame( true, $result['success'] );
		$this->assertSame( 'updated', $result['status'] );
		$this->assertEqualsCanonicalizing( array( 'startTime', 'description', 'ticketUrl' ), $result['updated_fields'] );
		$block = $this->stored_block( $this->at_a );
		$this->assertSame( array( '21:00', 'https://tickets.example/101', '$10' ), array( $block['attrs']['startTime'], $block['attrs']['ticketUrl'], $block['attrs']['price'] ) );
		$this->assertStringContainsString( 'Doors at 8.', serialize_block( $block ) );
		$this->assertOwner( $this->venue_member, $this->at_a );

		wp_set_current_user( $this->promoter_member );
		$this->assertSame(
			true,
			$this->ability->update_event(
				array(
					'event'       => $this->at_b,
					'eventStatus' => 'EventPostponed',
				)
			)['success']
		);
		$this->assertSame( 'EventPostponed', $this->stored_block( $this->at_b )['attrs']['eventStatus'] );
	}

	public function test_manager_denied_on_other_venues_event(): void {
		$error = $this->ability->update_event(
			array(
				'event' => $this->authored,
				'price' => 'Free',
			)
		);
		$this->assertSame( 'managed_event_forbidden', $error->get_error_code() );
		$this->assertSame( 403, $error->get_error_data()['status'] );
		$this->assertNothingUpdated();
		$this->assertSame( 'managed_event_not_found', $this->ability->can_update( array( 'event' => 999999 ) )->get_error_code() );
	}

	public function test_event_author_outside_team_scope_updates_own_event(): void {
		wp_set_current_user( $this->author );
		$this->assertTrue( $this->ability->can_update( array( 'event' => $this->authored ) ) );
		$result = $this->ability->update_event(
			array(
				'event'       => $this->authored,
				'description' => 'Flyer attached.',
			)
		);
		$this->assertSame( true, $result['success'] );
		$this->assertOwner( $this->author, $this->authored );

		foreach ( array( $this->at_a, $this->at_b ) as $id ) {
			$this->assertSame( 'managed_event_forbidden', $this->ability->can_update( array( 'event' => $id ) )->get_error_code() );
		}
	}

	public function test_event_author_grant_respects_principal_ceiling(): void {
		wp_set_current_user( $this->author );
		$this->as_principal( $this->author, array( 'read' ) );
		$this->assertSame( 'managed_event_forbidden', $this->ability->can_update( array( 'event' => $this->authored ) )->get_error_code() );

		$this->as_principal( $this->author, array( 'read', 'edit_published_posts' ) );
		$this->assertTrue( $this->ability->can_update( array( 'event' => $this->authored ) ) );

		$this->as_principal( $this->author, null );
		$this->assertTrue( $this->ability->can_update( array( 'event' => $this->authored ) ) );
	}

	public function test_manager_cannot_edit_unpublished_event(): void {
		$this->assertSame(
			'managed_event_not_editable',
			$this->ability->update_event(
				array(
					'event' => $this->draft,
					'price' => 'Free',
				)
			)->get_error_code()
		);
		$this->assertNothingUpdated();
	}

	public function test_cannot_reassign_venue_or_promoter_to_escape_scope(): void {
		foreach ( array(
			array( 'venue' => $this->venue_b ),
			array( 'promoter' => $this->promoter ),
			array( 'organizer' => 'Someone Else' ),
			array( 'title' => 'Renamed' ),
			array( 'post_status' => 'publish' ),
			array(
				'events' => array(
					array(
						'event' => $this->authored,
						'price' => 'Free',
					),
				),
			),
		) as $smuggled ) {
			$error = $this->ability->update_event(
				array(
					'event' => $this->at_a,
					'price' => 'Free',
				) + $smuggled
			);
			$this->assertSame( 'managed_event_field_not_allowed', $error->get_error_code() );
			$this->assertSame( array_keys( $smuggled ), $error->get_error_data()['fields'] );
		}
		$this->assertNothingUpdated();
		$this->assertSame( array( $this->venue_a ), wp_get_post_terms( $this->at_a, 'venue', array( 'fields' => 'ids' ) ) );

		$schema = wp_get_ability( ManagedEventAbilities::UPDATE_ABILITY )->get_input_schema();
		$this->assertFalse( $schema['additionalProperties'] );
		$this->assertSame( array_merge( array( 'event' ), ManagedEventAbilities::UPDATABLE_FIELDS ), array_keys( $schema['properties'] ) );
	}

	public function test_update_needs_a_field_and_surfaces_update_failures(): void {
		$this->assertSame( 'managed_event_no_fields', $this->ability->update_event( array( 'event' => $this->at_a ) )->get_error_code() );

		add_filter( 'datamachine_events_before_event_update_persistence', static fn() => new WP_Error( 'invalid_event_date', 'Bad date.', array( 'status' => 400 ) ) );
		$error = $this->ability->update_event(
			array(
				'event' => $this->at_a,
				'price' => 'Free',
			)
		);
		$this->assertSame( 'invalid_event_date', $error->get_error_code() );
		$this->assertSame( 400, $error->get_error_data()['status'] );
		$this->assertNothingUpdated();
	}

	public function test_admin_lists_all_and_updates_any_event_on_the_web(): void {
		wp_set_current_user( $this->admin );
		$this->assertSame( array(), $this->list_ids() );
		$this->assertSame( array( $this->at_a, $this->at_b, $this->authored ), $this->list_ids( array( 'scope' => 'all' ) ) );
		$this->assertTrue( $this->ability->can_update( array( 'event' => $this->authored ) ) );
		$this->assertTrue( $this->ability->can_update( array( 'event' => $this->draft ) ) );
	}

	public function test_admin_under_restricted_principal_falls_back_to_team_scope(): void {
		wp_set_current_user( $this->admin );
		$this->as_principal( $this->admin, array( 'read' ) );
		$this->assertSame( 'managed_events_scope_forbidden', $this->ability->can_list( array( 'scope' => 'all' ) )->get_error_code() );
		$this->assertSame( array(), $this->list_ids() );
		$this->assertSame(
			'managed_event_forbidden',
			$this->ability->update_event(
				array(
					'event' => $this->authored,
					'price' => 'Free',
				)
			)->get_error_code()
		);

		$this->as_principal( $this->admin, array( 'read', 'edit_others_posts' ) );
		$this->assertSame( array( $this->at_a, $this->at_b, $this->authored ), $this->list_ids( array( 'scope' => 'all' ) ) );
		$this->assertTrue( $this->ability->can_update( array( 'event' => $this->authored ) ) );
	}

	public function test_member_principal_needs_read_and_must_represent_the_user(): void {
		$this->as_principal( $this->venue_member, null );
		$this->assertSame( array( $this->at_a ), $this->list_ids() );
		$this->assertTrue( $this->ability->can_update( array( 'event' => $this->at_a ) ) );

		$this->as_principal( $this->venue_member, array() );
		$this->assertSame( 'managed_events_principal_forbidden', $this->ability->can_list( array() )->get_error_code() );
		$this->assertSame(
			'managed_events_principal_forbidden',
			$this->ability->update_event(
				array(
					'event' => $this->at_a,
					'price' => 'Free',
				)
			)->get_error_code()
		);

		$this->as_principal( $this->promoter_member, array( 'read' ) );
		$this->assertSame( 'managed_events_principal_forbidden', $this->ability->can_list( array() )->get_error_code() );
		$this->assertNothingUpdated();
	}

	public function test_finder_scopes_events_to_team_terms(): void {
		$finder = new ManagedEventFinder();
		$now    = current_time( 'mysql' );
		$this->assertSame(
			array(
				'ids'   => array(),
				'total' => 0,
			),
			$finder->find(
				array(
					'venue_ids'    => array(),
					'promoter_ids' => array(),
				)
			),
			'No teams means no events, not every event.'
		);

		$other = $this->managed_event( '+2 days', array( 'venue' => $this->create_term( 'venue', 'Elsewhere' ) ) );
		$scope = array(
			'venue_ids'    => array( $this->venue_a ),
			'promoter_ids' => array( $this->promoter ),
			'when'         => 'upcoming',
			'now'          => $now,
		);
		$this->assertSame(
			array(
				'ids'   => array( $this->at_a, $this->at_b ),
				'total' => 2,
			),
			$finder->find( $scope ),
			'Either team scope matches; soonest first.'
		);
		$this->assertSame( array( $this->at_b ), $finder->find( $scope + array( 'venue_term_id' => $this->venue_b ) )['ids'] );
		$this->assertSame( array( $this->at_a ), $finder->find( $scope + array( 'date_to' => substr( $this->event_start( '+3 days' ), 0, 10 ) ) )['ids'] );
		$this->assertSame(
			array(
				'ids'   => array( $this->at_a ),
				'total' => 2,
			),
			$finder->find( $scope + array( 'limit' => 1 ) ),
			'The total counts every page.'
		);

		// Still running: started an hour ago, ends later.
		$running = $this->managed_event( '+1 day', array( 'venue' => $this->venue_a ) );
		$this->assertTrue( EventDatesTable::upsert( $running, current_datetime()->modify( '-1 hour' )->format( 'Y-m-d H:i:s' ), current_datetime()->modify( '+2 hours' )->format( 'Y-m-d H:i:s' ) ) );
		$this->assertContains( $running, $finder->find( $scope )['ids'] );

		$older = $this->managed_event( '-9 days', array() );
		$newer = $this->managed_event( '-8 days', array( 'venue' => $this->venue_b ) );
		$past  = $finder->find(
			array(
				'unrestricted' => true,
				'when'         => 'past',
				'now'          => $now,
			)
		);
		$this->assertSame( array( $newer, $older ), $past['ids'], 'Unrestricted ignores teams; most recent first.' );
		$this->assertNotContains( $other, $finder->find( $scope )['ids'] );
	}

	public function test_both_abilities_are_rest_exposed_with_per_user_permission(): void {
		foreach ( array(
			ManagedEventAbilities::LIST_ABILITY   => array( true, array() ),
			ManagedEventAbilities::UPDATE_ABILITY => array(
				false,
				array(
					'event' => $this->at_a,
					'price' => 'Free',
				),
			),
		) as $name => list( $readonly, $input ) ) {
			$ability = wp_get_ability( $name );
			$this->assertTrue( $ability->get_meta()['show_in_rest'] );
			$this->assertSame( $readonly, $ability->get_meta()['annotations']['readonly'] );

			wp_set_current_user( 0 );
			$this->assertWPError( $ability->check_permissions( $input ) );
			wp_set_current_user( $this->venue_member );
			$this->assertNotWPError( $ability->execute( $input ) );
		}
		$this->assertSame( 'Free', $this->stored_block( $this->at_a )['attrs']['price'] );
	}
}
