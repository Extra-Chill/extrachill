<?php
/**
 * Door access grant tests (extrachill#1244).
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Core\DoorAccessService;
use ExtraChillEvents\Core\PromoterAuthorityRepository;
use ExtraChillEvents\Core\VenueMembershipRepository;
use ExtraChillEvents\Tests\Support\GuestListFixtures;

require_once __DIR__ . '/Support/EventsSiteFixtures.php';
require_once __DIR__ . '/Support/GuestListFixtures.php';

/** Exercises who may grant door access and what a grant may change. */
final class DoorAccessTest extends WP_UnitTestCase {
	use GuestListFixtures {
		set_up as set_up_events_site;
	}

	private int $venue;
	private int $event;

	/** Site administrator with no team membership. */
	private int $admin;

	/** Active owner of the venue. */
	private int $owner;

	/** Active non-owner member of the venue. */
	private int $member;

	/** User on no team. */
	private int $outsider;

	/** Extra Chill team user on no venue team. */
	private int $staff;

	/** Person who registered as eargle@ two days ago. */
	private int $eargle;

	/** Long-standing account on no team. */
	private int $existing;

	public function set_up(): void {
		$this->set_up_events_site();
		$this->venue    = $this->create_term( 'venue', 'The Royal American' );
		$this->event    = $this->create_event( array(), '+3 days', array( 'venue' => $this->venue ) );
		$this->admin    = $this->create_user( 'administrator', 'admin.door@example.com' );
		$this->owner    = $this->create_user( 'subscriber', 'owner@example.com' );
		$this->member   = $this->create_user( 'subscriber', 'member@example.com' );
		$this->outsider = $this->create_user( 'subscriber', 'outsider@example.com' );
		$this->staff    = $this->create_staff_user( 'staff@extrachill.test' );
		$this->eargle   = $this->create_registered_user( 'eargle@example.com', 2 );
		$this->existing = $this->create_registered_user( 'existing@example.com', 900 );
		foreach ( array(
			$this->owner  => true,
			$this->member => false,
		) as $user => $is_owner ) {
			$this->assertIsArray(
				( new VenueMembershipRepository() )->create(
					array(
						'venue_term_id'      => $this->venue,
						'user_id'            => $user,
						'is_owner'           => $is_owner,
						'status'             => 'active',
						'created_by_user_id' => $this->admin,
					)
				)
			);
		}
	}

	/** Create a user who registered some days ago. */
	private function create_registered_user( string $email, int $days_ago ): int {
		return self::factory()->user->create(
			array(
				'user_email'      => $email,
				'user_registered' => gmdate( 'Y-m-d H:i:s', time() - $days_ago * DAY_IN_SECONDS ),
			)
		);
	}

	private function grant( int $actor, array $input ) {
		return ( new DoorAccessService() )->grant( $actor, $input );
	}

	private function can_grant( int $actor, array $input ) {
		return ( new DoorAccessService() )->can_grant( $actor, $input );
	}

	private function membership( int $user_id ) {
		return ( new VenueMembershipRepository() )->get( $this->venue, $user_id );
	}

	private function assertErrorCode( string $code, $result ): void {
		$this->assertWPError( $result );
		$this->assertSame( $code, $result->get_error_code() );
	}

	public function test_team_user_grants_new_account_by_event(): void {
		$result = $this->grant(
			$this->staff,
			array(
				'email'    => 'door@example.com',
				'event_id' => $this->event,
			)
		);

		$this->assertIsArray( $result );
		$this->assertTrue( $result['created_account'] );
		$this->assertSame( 'door@example.com', $result['email'] );
		$account = get_user_by( 'email', 'door@example.com' );
		$this->assertSame( $account->ID, $result['user_id'] );
		$this->assertSame( $account->user_login, $result['user_login'] );
		$this->assertStringStartsWith( 'http', $result['claim_url'] );
		$this->assertFalse( $result['claim_throttled'] );
		$this->assertSame( 'venue', $result['team_type'] );
		$this->assertSame( $this->venue, $result['team_term_id'] );
		$this->assertSame( array(), $result['near_matches'] );
		$this->assertSame(
			array(
				'status'             => 'active',
				'is_owner'           => false,
				'created'            => true,
				'version'            => 1,
				'created_by_user_id' => $this->staff,
			),
			$result['membership']
		);
		$stored = $this->membership( $result['user_id'] );
		$this->assertFalse( $stored['is_owner'] );
		$this->assertSame( $this->staff, $stored['created_by_user_id'] );
		$this->assertSame( DoorAccessService::REGISTRATION_SOURCE, get_user_meta( $result['user_id'], 'registration_source', true ) );
	}

	public function test_venue_non_owner_member_may_grant(): void {
		$result = $this->grant(
			$this->member,
			array(
				'email'         => 'existing@example.com',
				'venue_term_id' => $this->venue,
			)
		);

		$this->assertIsArray( $result );
		$this->assertFalse( $result['created_account'] );
		$this->assertNull( $result['claim_url'] );
		$this->assertSame( $this->existing, $result['user_id'] );
		$this->assertSame( $this->member, $this->membership( $this->existing )['created_by_user_id'] );
	}

	public function test_site_admin_may_grant(): void {
		$this->assertTrue( $this->can_grant( $this->admin, array( 'venue_term_id' => $this->venue ) ) );
	}

	public function test_random_user_is_denied_and_nothing_is_created(): void {
		$result = $this->grant(
			$this->outsider,
			array(
				'email'    => 'door@example.com',
				'event_id' => $this->event,
			)
		);

		$this->assertErrorCode( 'door_access_forbidden', $result );
		$this->assertFalse( get_user_by( 'email', 'door@example.com' ) );
		$this->assertCount( 2, ( new VenueMembershipRepository() )->list_for_venue( $this->venue ) );
	}

	public function test_never_grants_owner_even_when_asked(): void {
		$result = $this->grant(
			$this->admin,
			array(
				'email'         => 'existing@example.com',
				'venue_term_id' => $this->venue,
				'is_owner'      => true,
			)
		);

		$this->assertIsArray( $result );
		$this->assertFalse( $result['membership']['is_owner'] );
		$this->assertFalse( $this->membership( $this->existing )['is_owner'] );
	}

	public function test_regrant_is_idempotent_and_never_changes_ownership(): void {
		$input  = array(
			'email'         => 'existing@example.com',
			'venue_term_id' => $this->venue,
		);
		$first  = $this->grant( $this->staff, $input );
		$second = $this->grant( $this->staff, $input );
		$this->assertTrue( $first['membership']['created'] );
		$this->assertFalse( $second['membership']['created'] );
		$this->assertSame( $first['membership']['version'], $second['membership']['version'] );

		// The owner stays an owner when someone re-grants them door access.
		$owner = $this->grant(
			$this->member,
			array(
				'email'         => 'owner@example.com',
				'venue_term_id' => $this->venue,
			)
		);
		$this->assertFalse( $owner['membership']['created'] );
		$this->assertTrue( $owner['membership']['is_owner'] );
		$this->assertTrue( $this->membership( $this->owner )['is_owner'] );
	}

	public function test_revoked_member_is_not_silently_restored(): void {
		$this->add_team_member( 'venue', $this->venue, $this->existing, false, 'revoked' );

		$result = $this->grant(
			$this->staff,
			array(
				'email'         => 'existing@example.com',
				'venue_term_id' => $this->venue,
			)
		);

		$this->assertErrorCode( 'door_access_membership_revoked', $result );
		$this->assertSame( 'revoked', $this->membership( $this->existing )['status'] );
	}

	public function test_near_match_is_hinted_but_never_used(): void {
		// The real person registered as eargle@ two days ago; the host typed eagle@.
		$this->create_registered_user( 'eagles@example.com', 40 );
		$this->create_registered_user( 'eargle@elsewhere.test', 1 );

		$result = $this->grant(
			$this->staff,
			array(
				'email'    => 'eagle@example.com',
				'event_id' => $this->event,
			)
		);

		$this->assertIsArray( $result );
		$this->assertTrue( $result['created_account'] );
		$this->assertSame( 'eagle@example.com', $result['email'] );
		$this->assertCount( 1, $result['near_matches'] );
		$this->assertSame( $this->eargle, $result['near_matches'][0]['user_id'] );
		$this->assertSame( 'eargle@example.com', $result['near_matches'][0]['email'] );
		$this->assertSame( 1, $result['near_matches'][0]['distance'] );
		$this->assertNull( $this->membership( $this->eargle ) );

		// An exact account produces no hints.
		$exact = $this->grant(
			$this->staff,
			array(
				'email'    => 'eargle@example.com',
				'event_id' => $this->event,
			)
		);
		$this->assertSame( array(), $exact['near_matches'] );
	}

	public function test_user_login_attaches_existing_account(): void {
		$result = $this->grant(
			$this->staff,
			array(
				'email'      => 'eagle@example.com',
				'event_id'   => $this->event,
				'user_login' => get_userdata( $this->eargle )->user_login,
			)
		);

		$this->assertIsArray( $result );
		$this->assertSame( $this->eargle, $result['user_id'] );
		$this->assertSame( 'eargle@example.com', $result['email'] );
		$this->assertFalse( $result['created_account'] );
		$this->assertFalse( get_user_by( 'email', 'eagle@example.com' ) );
		$this->assertSame( 'active', $this->membership( $this->eargle )['status'] );

		$missing = $this->grant(
			$this->staff,
			array(
				'email'      => 'eagle@example.com',
				'event_id'   => $this->event,
				'user_login' => 'nobody',
			)
		);
		$this->assertErrorCode( 'door_access_user_not_found', $missing );
	}

	public function test_admin_and_staff_under_restricted_principal_are_denied(): void {
		$target = array( 'venue_term_id' => $this->venue );
		foreach ( array( $this->admin, $this->staff, $this->member ) as $user ) {
			$this->as_principal( $user, array( 'read' ) );
			$this->assertErrorCode( 'door_access_forbidden', $this->can_grant( $user, $target ) );
		}

		// A principal acting for someone else never inherits the admin's authority.
		$this->as_principal( $this->outsider );
		$this->assertErrorCode( 'door_access_forbidden', $this->can_grant( $this->admin, $target ) );

		$this->as_principal( $this->admin, array( 'manage_options' ) );
		$this->assertTrue( $this->can_grant( $this->admin, $target ) );
	}

	public function test_target_validation(): void {
		$this->assertErrorCode( 'door_access_target_required', $this->can_grant( $this->staff, array() ) );
		$this->assertErrorCode(
			'door_access_target_required',
			$this->can_grant(
				$this->staff,
				array(
					'event_id'      => $this->event,
					'venue_term_id' => $this->venue,
				)
			)
		);
		$this->assertErrorCode( 'event_not_found', $this->can_grant( $this->staff, array( 'event_id' => 999999 ) ) );
		$this->assertErrorCode(
			'door_access_event_has_no_team',
			$this->can_grant(
				$this->staff,
				array(
					'event_id'  => $this->event,
					'team_type' => 'promoter',
				)
			)
		);
		$this->assertErrorCode(
			'door_access_team_type_mismatch',
			$this->can_grant(
				$this->staff,
				array(
					'venue_term_id' => $this->venue,
					'team_type'     => 'promoter',
				)
			)
		);
	}

	public function test_promoter_team_by_event_hint(): void {
		$promoter = $this->create_term( 'promoter', 'Extra Chill' );
		wp_set_object_terms( $this->event, array( $promoter ), 'promoter' );
		$repository = new PromoterAuthorityRepository();
		$input      = array(
			'email'     => 'existing@example.com',
			'event_id'  => $this->event,
			'team_type' => 'promoter',
		);
		$this->assertErrorCode( 'door_access_promoter_unverified', $this->grant( $this->staff, $input ) );

		$this->assertIsArray( $repository->verify( $promoter, null, $this->admin ) );
		$this->assertIsArray( $repository->create_membership( $promoter, $this->owner, true, $this->admin ) );
		$this->assertIsArray( $repository->create_membership( $promoter, $this->member, false, $this->admin ) );

		$this->assertErrorCode( 'door_access_forbidden', $this->grant( $this->outsider, $input ) );
		$result = $this->grant( $this->member, $input );
		$this->assertIsArray( $result );
		$this->assertSame( 'promoter', $result['team_type'] );
		$this->assertSame( $promoter, $result['team_term_id'] );
		$membership = $repository->get_active_membership( $promoter, $this->existing );
		$this->assertFalse( $membership['is_owner'] );
		$this->assertSame( $this->member, $membership['created_by_user_id'] );
		$this->assertNull( $this->membership( $this->existing ) );
	}

	public function test_ability_is_exposed_and_authorizes_the_current_user(): void {
		$ability = wp_get_ability( 'extrachill/grant-door-access' );
		$this->assertTrue( $ability->get_meta()['show_in_rest'] );
		$this->assertSame( array( 'email' ), $ability->get_input_schema()['required'] );
		$this->assertArrayNotHasKey( 'is_owner', $ability->get_input_schema()['properties'] );

		$input = array(
			'email'         => 'existing@example.com',
			'venue_term_id' => $this->venue,
		);
		wp_set_current_user( $this->outsider );
		$this->assertWPError( $ability->check_permissions( $input ) );
		$this->setExpectedIncorrectUsage( 'WP_Ability::execute' );
		$this->assertWPError( $ability->execute( $input ) );
		$this->assertNull( $this->membership( $this->existing ) );

		wp_set_current_user( $this->member );
		$this->assertTrue( $ability->check_permissions( $input ) );
		$this->assertSame( $this->member, $ability->execute( $input )['membership']['created_by_user_id'] );
	}
}
