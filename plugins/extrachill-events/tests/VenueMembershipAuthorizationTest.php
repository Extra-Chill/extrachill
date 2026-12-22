<?php
/**
 * Venue membership authorization tests.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChill\Users\Teams\TeamMembershipRepository;
use ExtraChill\Users\Teams\TeamOnboardingAdapters;
use ExtraChillEvents\Abilities\VenueMembershipAbilities;
use ExtraChillEvents\Core\TeamAuthorization;
use ExtraChillEvents\Core\VenueMembershipRepository;
use ExtraChillEvents\Tests\Support\GuestListFixtures;

require_once __DIR__ . '/Support/EventsSiteFixtures.php';
require_once __DIR__ . '/Support/GuestListFixtures.php';

/** Covers who can see, manage, pause and list one venue's members. */
final class VenueMembershipAuthorizationTest extends WP_UnitTestCase {
	use GuestListFixtures {
		set_up as set_up_guest_list;
	}

	/** @var int Site administrator with no venue membership. */
	private int $admin;

	/** @var int Account that owns the first venue once seeded. */
	private int $owner;

	/** @var int First venue term ID. */
	private int $venue;

	/** @var int Second venue term ID. */
	private int $other_venue;

	/** Create two venues, an administrator and an account with no role beyond subscriber. */
	public function set_up(): void {
		$this->set_up_guest_list();
		$this->admin       = $this->create_user( 'administrator' );
		$this->owner       = $this->create_user();
		$this->venue       = $this->create_term( 'venue', 'The Royal American' );
		$this->other_venue = $this->create_term( 'venue', 'Music Farm' );
	}

	/** Store one relationship and return its account. */
	private function member( int $venue, bool $is_owner, string $status = 'active', bool $staff = false ): int {
		$user_id = $staff ? $this->create_staff_user() : $this->create_user();
		$this->add_team_member( 'venue', $venue, $user_id, $is_owner, $status );
		return $user_id;
	}

	/** Run one venue membership operation as a signed-in user. */
	private function act( int $actor, string $operation, array $input ) {
		wp_set_current_user( $actor );
		return ( new VenueMembershipAbilities() )->$operation( $input );
	}

	/** Add a member through the ability as the given actor. */
	private function add( int $actor, int $venue, int $user, bool $is_owner ) {
		return $this->act(
			$actor,
			'create_membership',
			array(
				'venue_term_id' => $venue,
				'user_id'       => $user,
				'is_owner'      => $is_owner,
			)
		);
	}

	/** Store a relationship through the repository as the administrator. */
	private function create( int $venue, int $user, bool $is_owner ) {
		return ( new VenueMembershipRepository() )->create(
			array(
				'venue_term_id'      => $venue,
				'user_id'            => $user,
				'is_owner'           => $is_owner,
				'created_by_user_id' => $this->admin,
			)
		);
	}

	/** Assert a stable error code. */
	private function assert_error( string $code, $result, string $message = '' ): void {
		$this->assertWPError( $result, $message );
		$this->assertSame( $code, $result->get_error_code(), $message );
	}

	public function test_capability_scope_and_inactive_statuses_fail_closed(): void {
		$authorization = new TeamAuthorization();
		$owner         = $this->member( $this->venue, true );
		$member        = $this->member( $this->venue, false );
		$invited       = $this->member( $this->other_venue, true, 'invited' );
		$revoked       = $this->member( $this->other_venue, true, 'revoked' );
		$other_owner   = $this->member( $this->other_venue, true );

		$this->assertFalse( $authorization->can( $member, 'venue', $this->venue, TeamAuthorization::ACTION_MANAGE_MEMBERS ) );
		$this->assertFalse( $authorization->can( $member, 'venue', $this->venue, TeamAuthorization::ACTION_ACCESS_VENUE ) );
		$this->assertTrue( $authorization->can( $owner, 'venue', $this->venue, TeamAuthorization::ACTION_MANAGE_MEMBERS ) );

		foreach ( array( $owner, $member, $invited, $revoked, $other_owner ) as $user ) {
			$this->set_staff( $user );
		}
		$this->assertTrue( $authorization->can( $member, 'venue', $this->venue, TeamAuthorization::ACTION_ACCESS_VENUE ) );
		$this->assertFalse( $authorization->can( $member, 'venue', $this->venue, TeamAuthorization::ACTION_MANAGE_FINANCES ) );
		$this->assertTrue( $authorization->can( $owner, 'venue', $this->venue, TeamAuthorization::ACTION_MANAGE_FINANCES ) );
		$this->assertFalse( $authorization->can( $other_owner, 'venue', $this->venue, TeamAuthorization::ACTION_MANAGE_FINANCES ) );

		$locked = array_merge( ( new VenueMembershipRepository() )->lock_for_venue( $this->venue ), ( new VenueMembershipRepository() )->lock_for_venue( $this->other_venue ) );
		$this->assertCount( 5, $locked );
		foreach ( array( $invited, $revoked ) as $user ) {
			$this->assertFalse( $authorization->can( $user, 'venue', $this->other_venue, TeamAuthorization::ACTION_ACCESS_VENUE ) );
			$this->assert_error( 'venue_action_forbidden', $authorization->authorize_locked( $user, 'venue', $this->other_venue, TeamAuthorization::ACTION_ACCESS_VENUE, $locked ) );
		}
		$this->assertTrue( $authorization->can( $other_owner, 'venue', $this->other_venue, TeamAuthorization::ACTION_ACCESS_VENUE ) );

		foreach ( array( $invited, $revoked, $other_owner ) as $user ) {
			$this->set_staff( $user, false );
		}
		foreach ( array( $invited, $revoked ) as $user ) {
			$this->assert_error( 'venue_action_forbidden', $authorization->authorize_locked( $user, 'venue', $this->other_venue, TeamAuthorization::ACTION_MANAGE_MEMBERS, $locked ) );
		}
		$this->assertTrue( $authorization->authorize_locked( $other_owner, 'venue', $this->other_venue, TeamAuthorization::ACTION_MANAGE_MEMBERS, $locked ) );
		$this->assertTrue( $authorization->can( $other_owner, 'venue', $this->other_venue, TeamAuthorization::ACTION_ACCESS_VENUE ) );
		$this->assertTrue( $authorization->can( $other_owner, 'venue', $this->other_venue, TeamAuthorization::ACTION_MANAGE_MEMBERS ) );

		$this->assertNotWPError( ec_feature_set_tier( 'venue_booking', 'admin' ) );
		$this->assertFalse( $authorization->can( $member, 'venue', $this->venue, TeamAuthorization::ACTION_ACCESS_VENUE ) );
		$this->assertFalse( $authorization->can( $member, 'venue', $this->venue, TeamAuthorization::ACTION_MANAGE_FINANCES ) );
		// #2603: the active owner is not held behind the staff rollout.
		$this->assertTrue( $authorization->can( $owner, 'venue', $this->venue, TeamAuthorization::ACTION_ACCESS_VENUE ) );
		$this->assertTrue( $authorization->can( $owner, 'venue', $this->venue, TeamAuthorization::ACTION_MANAGE_FINANCES ) );
		$this->set_staff( $owner, false );
		$this->assertTrue( $authorization->can( $owner, 'venue', $this->venue, TeamAuthorization::ACTION_MANAGE_MEMBERS ) );
		$this->assertTrue( $authorization->can( $owner, 'venue', $this->venue, TeamAuthorization::ACTION_MANAGE_FINANCES ) );
	}

	/** The bounded venue existence predicate requires active membership and a current venue term. */
	public function test_active_venue_existence_predicate_uses_canonical_status_and_term(): void {
		$repository = new VenueMembershipRepository();
		$owner      = $this->member( $this->venue, true );
		$invited    = $this->member( $this->other_venue, true, 'invited' );
		$revoked    = $this->member( $this->other_venue, true, 'revoked' );

		$this->assertTrue( $repository->has_active_venue_for_user( $owner ) );
		$this->assertFalse( $repository->has_active_venue_for_user( $invited ) );
		$this->assertFalse( $repository->has_active_venue_for_user( $revoked ) );

		$this->fail_query( '/^SELECT 1 FROM .*ec_team_members.* LIMIT 1$/' );
		$this->assert_error( 'venue_membership_read_failed', $repository->has_active_venue_for_user( $owner ) );

		$this->assertTrue( wp_delete_term( $this->venue, 'venue' ) );
		$this->assertFalse( $repository->has_active_venue_for_user( $owner ) );
	}

	public function test_administrator_override_validates_venue_and_cross_venue_access_is_denied(): void {
		$authorization = new TeamAuthorization();
		$this->assertTrue( $authorization->can( $this->admin, 'venue', $this->venue, TeamAuthorization::ACTION_MANAGE_MEMBERS ) );
		$this->assertFalse( $authorization->can( $this->admin, 'venue', $this->venue, TeamAuthorization::ACTION_ACCESS_VENUE ) );
		$this->assertFalse( $authorization->can( $this->admin, 'venue', $this->venue, TeamAuthorization::ACTION_MANAGE_FINANCES ) );
		foreach ( array( PHP_INT_MAX, $this->create_term( 'artist', 'Test Artist' ) ) as $not_a_venue ) {
			$this->assert_error( 'invalid_venue_membership_venue', $authorization->authorize( $this->admin, 'venue', $not_a_venue, TeamAuthorization::ACTION_MANAGE_MEMBERS ) );
		}

		$owner = $this->member( $this->venue, true );
		$this->assertTrue( $authorization->can( $owner, 'venue', $this->venue, TeamAuthorization::ACTION_MANAGE_MEMBERS ) );
		$this->assertFalse( $authorization->can( $owner, 'venue', $this->other_venue, TeamAuthorization::ACTION_MANAGE_MEMBERS ) );
	}

	public function test_active_platform_venue_listing_excludes_catalog_only_terms(): void {
		$this->member( $this->venue, true );
		$this->member( $this->venue, false );
		$this->member( $this->other_venue, true, 'invited' );
		$this->create_term( 'venue', 'Catalog Only' );

		$this->assertSame( array( $this->venue ), ( new VenueMembershipRepository() )->list_active_venue_ids() );
	}

	public function test_admin_bootstraps_owner_and_only_owner_can_manage_exact_venue(): void {
		$user   = $this->create_user();
		$target = $this->create_user();
		$this->assert_error( 'venue_membership_owner_required', $this->add( $this->admin, $this->venue, $user, false ) );
		$owner = $this->add( $this->admin, $this->venue, $this->owner, true );
		$this->assertTrue( $owner['is_owner'] );
		$this->assertSame( $this->admin, $owner['created_by_user_id'] );

		$member = $this->add( $this->owner, $this->venue, $user, false );
		$this->assertFalse( $member['is_owner'] );
		$this->assert_error( 'venue_action_forbidden', $this->add( $user, $this->venue, $target, false ) );
		$this->assert_error( 'venue_action_forbidden', $this->add( $this->owner, $this->other_venue, $target, false ) );
		$this->assert_error( 'venue_action_forbidden', $this->add( $target, $this->other_venue, $target, true ) );
		$this->assert_error( 'venue_action_forbidden', $this->add( 0, $this->venue, $target, false ) );
		$this->assertNull( ( new VenueMembershipRepository() )->get( $this->venue, $target ) );
	}

	public function test_unique_relationship_and_concurrent_create_conflicts_are_explicit(): void {
		$repository = new VenueMembershipRepository();
		$first      = $this->create( $this->venue, $this->owner, true );
		$duplicate  = $this->create( $this->venue, $this->owner, false );
		$this->assert_error( 'venue_membership_exists', $duplicate );
		$this->assertSame( $first['version'], $duplicate->get_error_data()['current_version'] );
		$this->assertSame( $this->other_venue, $this->create( $this->other_venue, $this->owner, true )['venue_term_id'] );

		// Another request stores the same relationship just before this one writes it.
		$user = $this->create_user();
		$GLOBALS['wpdb']->suppress_errors( true );
		$this->before_query( '/^INSERT INTO .*ec_team_members/', fn() => $this->add_team_member( 'venue', $this->venue, $user, false ) );
		$this->assert_error( 'venue_membership_exists', $this->create( $this->venue, $user, true ) );
	}

	public function test_optimistic_updates_and_last_owner_invariant(): void {
		$repository = new VenueMembershipRepository();
		$members    = new TeamMembershipRepository();
		$adapter    = TeamOnboardingAdapters::get( 'venue' );
		$owner      = $this->create( $this->venue, $this->owner, true );
		$this->assert_error( 'venue_membership_last_owner', $members->change_member( $adapter, $this->venue, $this->owner, $owner['version'], false, false, $this->admin ) );
		$this->assert_error( 'venue_membership_last_owner', $members->change_member( $adapter, $this->venue, $this->owner, $owner['version'], null, true, $this->admin ) );

		$second = $this->member( $this->venue, true );
		$member = $members->change_member( $adapter, $this->venue, $this->owner, $owner['version'], false, false, $this->admin );
		$this->assertFalse( $member['is_owner'] );
		$this->assertSame( 2, $member['version'] );
		$this->assert_error( 'venue_membership_version_conflict', $members->change_member( $adapter, $this->venue, $this->owner, 1, true, false, $this->admin ) );

		$this->member( $this->venue, true );
		$revoked = $members->change_member( $adapter, $this->venue, $second, 1, null, true, $this->admin );
		$this->assertSame( TeamAuthorization::STATUS_REVOKED, $revoked['status'] );
		$this->assertNotNull( $revoked['revoked_at'] );
		$this->set_staff( $second );
		$this->assertFalse( ( new TeamAuthorization( $repository ) )->can( $second, 'venue', $this->venue, TeamAuthorization::ACTION_ACCESS_VENUE ) );
	}

	/** The access switch pauses a rostered member everywhere and restores them without an invitation. */
	public function test_access_switch_pauses_and_restores_members_without_invitation(): void {
		$repository    = new VenueMembershipRepository();
		$members       = new TeamMembershipRepository();
		$adapter       = TeamOnboardingAdapters::get( 'venue' );
		$authorization = new TeamAuthorization( $repository );
		$owner         = $this->member( $this->venue, true, 'active', true );
		$staff         = $this->member( $this->venue, false, 'active', true );
		$this->assertTrue( $authorization->can( $staff, 'venue', $this->venue, TeamAuthorization::ACTION_ACCESS_VENUE ) );

		$paused = $members->set_member_access( $adapter, $this->venue, $staff, 1, false, $owner );
		$this->assertSame( TeamAuthorization::STATUS_PAUSED, $paused['status'] );
		$this->assertSame( 2, $paused['version'] );
		$this->assertSame( $owner, $paused['access_changed_by_user_id'] );
		$this->assertNotNull( $paused['access_changed_at'] );
		$this->assertCount( 2, $repository->list_for_venue( $this->venue ), 'A paused member stays on the roster.' );

		// Every venue surface resolves through these active-only predicates.
		$this->assertFalse( $authorization->can( $staff, 'venue', $this->venue, TeamAuthorization::ACTION_ACCESS_VENUE ) );
		$this->assert_error( 'venue_action_forbidden', $authorization->authorize_locked( $staff, 'venue', $this->venue, TeamAuthorization::ACTION_ACCESS_VENUE, $repository->lock_for_venue( $this->venue ) ) );
		$this->assertNull( $repository->get_active( $this->venue, $staff ) );
		$this->assertSame( array(), $repository->list_active_venue_ids_for_user( $staff ) );
		$this->assertFalse( $repository->has_active_venue_for_user( $staff ) );
		$this->assertCount( 1, $repository->list_for_venue( $this->venue, array( 'status' => TeamAuthorization::STATUS_ACTIVE ) ) );

		$this->assert_error( 'venue_membership_self_access', $members->set_member_access( $adapter, $this->venue, $staff, 2, true, $staff ) );
		$this->assert_error( 'venue_membership_owner_access', $members->set_member_access( $adapter, $this->venue, $owner, 1, false, $this->admin ) );
		$this->assert_error( 'venue_membership_self_access', $members->set_member_access( $adapter, $this->venue, $owner, 1, false, $owner ) );
		$this->assert_error( 'venue_membership_version_conflict', $members->set_member_access( $adapter, $this->venue, $staff, 1, true, $owner ) );
		$this->assert_error( 'venue_membership_paused_owner', $members->change_member( $adapter, $this->venue, $staff, 2, true, false, $owner ) );

		$restored = $members->set_member_access( $adapter, $this->venue, $staff, 2, true, $owner );
		$this->assertSame( TeamAuthorization::STATUS_ACTIVE, $restored['status'] );
		$this->assertSame( 3, $restored['version'] );
		$this->assertTrue( $authorization->can( $staff, 'venue', $this->venue, TeamAuthorization::ACTION_ACCESS_VENUE ) );
		$this->assertSame( $restored, $members->set_member_access( $adapter, $this->venue, $staff, 3, true, $owner ), 'Repeating the current state is a no-op.' );

		$invited = $this->member( $this->venue, false, 'invited' );
		$this->assert_error( 'venue_membership_access_unavailable', $members->set_member_access( $adapter, $this->venue, $invited, 1, false, $owner ) );
		$this->set_staff( $staff, false );
		$this->assert_error( 'venue_action_forbidden', $members->set_member_access( $adapter, $this->venue, $owner, 1, false, $staff ), 'Non-owner members cannot flip switches.' );
	}

	/** The access switch ability reauthorizes the actor and is idempotent, not destructive. */
	public function test_access_switch_ability_reauthorizes_managers(): void {
		$owner   = $this->member( $this->venue, true );
		$staff   = $this->member( $this->venue, false );
		$ability = wp_get_ability( 'extrachill/set-venue-membership-access' );
		$this->assertSame( array( 'venue_term_id', 'user_id', 'enabled', 'expected_version' ), $ability->get_input_schema()['required'] );
		$this->assertTrue( $ability->get_meta_item( 'annotations' )['idempotent'] );
		$this->assertFalse( $ability->get_meta_item( 'annotations' )['destructive'] );
		$this->assertContains( TeamAuthorization::STATUS_PAUSED, $ability->get_output_schema()['properties']['status']['enum'] );

		$input = array(
			'venue_term_id'    => $this->venue,
			'user_id'          => $staff,
			'enabled'          => false,
			'expected_version' => 1,
		);
		$this->assert_error( 'venue_action_forbidden', $this->act( $staff, 'set_membership_access', $input ) );
		wp_set_current_user( $owner );
		$this->assertSame( TeamAuthorization::STATUS_PAUSED, $ability->execute( $input )['status'] );
	}

	public function test_actor_authority_is_rechecked_under_the_venue_lock(): void {
		$this->assertSame( TeamAuthorization::STATUS_ACTIVE, $this->add( $this->admin, $this->venue, $this->owner, true )['status'] );
		$target = $this->create_user();
		$this->before_query( '/^START TRANSACTION$/', fn() => $this->set_team_member( 'venue', $this->venue, $this->owner, array( 'status' => 'revoked' ) ) );

		$this->assert_error( 'venue_action_forbidden', $this->add( $this->owner, $this->venue, $target, false ) );
		$this->assertSame( TeamAuthorization::STATUS_REVOKED, ( new VenueMembershipRepository() )->get( $this->venue, $this->owner )['status'] );
		$this->assertNull( ( new VenueMembershipRepository() )->get( $this->venue, $target ) );
	}

	public function test_member_listing_rechecks_actor_in_the_same_query(): void {
		$owner  = $this->member( $this->venue, true );
		$member = $this->member( $this->venue, false );
		$input  = array( 'venue_term_id' => $this->venue );
		$listed = $this->act( $owner, 'list_memberships', $input );
		$this->assertSame( array( $owner, $member ), array_column( $listed, 'user_id' ) );
		$this->assertSame( get_userdata( $member )->display_name, $listed[1]['display_name'] );
		$this->assertSame( get_userdata( $member )->user_email, $listed[1]['email'] );
		$this->assertSame( $listed, $this->act( $this->create_staff_user(), 'list_memberships', $input ) );
		$this->assert_error( 'venue_action_forbidden', $this->act( $member, 'list_memberships', $input ) );

		$this->before_query( '/ INNER JOIN .*ec_team_members AS actor /', fn() => $this->set_team_member( 'venue', $this->venue, $owner, array( 'status' => 'revoked' ) ) );
		$this->assertSame( array(), $this->act( $owner, 'list_memberships', $input ) );
	}

	public function test_list_filters_and_corrupt_rows_fail_closed(): void {
		$repository = new VenueMembershipRepository();
		$owner      = $this->member( $this->venue, true );
		$this->member( $this->venue, false );
		$this->member( $this->venue, false, 'invited' );
		$this->member( $this->other_venue, true );

		$this->assertCount( 3, $repository->list_for_venue( $this->venue ) );
		$this->assertCount( 2, $repository->list_for_venue( $this->venue, array( 'status' => TeamAuthorization::STATUS_ACTIVE ) ) );
		$this->assertSame( $owner, $repository->list_for_venue( $this->venue, array( 'is_owner' => true ) )[0]['user_id'] );
		$this->assertCount( 2, $repository->list_for_venue( $this->venue, array( 'is_owner' => false ) ) );

		$this->set_team_member( 'venue', $this->venue, $owner, array( 'is_owner' => 2 ) );
		$this->assert_error( 'venue_membership_corrupt_owner', $repository->get( $this->venue, $owner ) );
		$this->set_team_member(
			'venue',
			$this->venue,
			$owner,
			array(
				'is_owner' => 1,
				'status'   => 'suspended',
			)
		);
		$this->assert_error( 'venue_membership_corrupt_status', $repository->get( $this->venue, $owner ) );
		$this->assert_error( 'venue_membership_corrupt_status', $repository->list_for_venue( $this->venue ) );
	}

	public function test_abilities_share_authorization_and_execution_rechecks_it(): void {
		$owner = $this->member( $this->venue, true );
		$names = array( 'create-venue-membership', 'update-venue-membership', 'revoke-venue-membership', 'set-venue-membership-access', 'list-venue-memberships' );
		wp_set_current_user( $owner );
		foreach ( $names as $name ) {
			$ability = wp_get_ability( 'extrachill/' . $name );
			$input   = array(
				'venue_term_id'    => $this->venue,
				'user_id'          => $owner,
				'is_owner'         => true,
				'enabled'          => true,
				'expected_version' => 1,
			);
			$input   = array_intersect_key( $input, array_flip( $ability->get_input_schema()['required'] ) );
			$this->assertSame( 'extrachill-events', $ability->get_category() );
			$this->assertTrue( $ability->get_meta_item( 'show_in_rest' ) );
			$this->assertTrue( $ability->check_permissions( $input ), $name );
			$this->assert_error( 'venue_action_forbidden', $ability->check_permissions( array_replace( $input, array( 'venue_term_id' => $this->other_venue ) ) ), $name );
			$this->assertStringNotContainsString( '"role"', (string) wp_json_encode( array( $ability->get_input_schema(), $ability->get_output_schema() ) ) );
		}
		$this->assertTrue( wp_get_ability( 'extrachill/update-venue-membership' )->get_meta_item( 'annotations' )['destructive'] );

		$user    = $this->create_user();
		$created = wp_get_ability( 'extrachill/create-venue-membership' )->execute(
			array(
				'venue_term_id' => $this->venue,
				'user_id'       => $user,
				'is_owner'      => false,
			)
		);
		$this->assertSame( $user, $created['user_id'] );
		$this->assert_error( 'venue_action_forbidden', $this->add( $user, $this->venue, $this->create_user(), false ) );
	}
}
