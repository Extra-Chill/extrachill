<?php
/**
 * WordPress team capability bridge regression tests.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChill\Users\Teams\TeamMembershipRepository;
use ExtraChillEvents\Core\PromoterAuthorityRepository;
use ExtraChillEvents\Core\TeamAuthorization;
use ExtraChillEvents\Core\TeamCapabilities;
use ExtraChillEvents\Tests\Support\GuestListFixtures;

require_once __DIR__ . '/Support/EventsSiteFixtures.php';
require_once __DIR__ . '/Support/GuestListFixtures.php';

/** Exercises the public WordPress boundary, not just the policy wrapper. */
final class TeamAuthorizationTest extends WP_UnitTestCase {
	use GuestListFixtures {
		set_up as set_up_events_site;
	}

	private int $venue;
	private int $second_venue;

	/** Site administrator with no team membership. */
	private int $admin;

	/** Active owner of the venue. */
	private int $owner;

	/** Active non-owner member of the venue. */
	private int $member;

	/** User on no team. */
	private int $outsider;

	public function set_up(): void {
		$this->set_up_events_site();
		$this->venue        = $this->create_term( 'venue', 'The Royal American' );
		$this->second_venue = $this->create_term( 'venue', 'Tin Roof' );
		$this->admin        = $this->create_user( 'administrator' );
		$this->owner        = $this->create_user();
		$this->member       = $this->create_user();
		$this->outsider     = $this->create_user();
		$this->assertNotWPError( ec_feature_set_tier( TeamAuthorization::FEATURE, 'team' ) );
		$this->add_team_member( 'venue', $this->venue, $this->owner, true );
		$this->add_team_member( 'venue', $this->venue, $this->member, false );
	}

	/** Turn the booking rollout off for everyone below administrator. */
	private function close_rollout(): void {
		$this->assertNotWPError( ec_feature_set_tier( TeamAuthorization::FEATURE, 'admin' ) );
	}

	/** The venue's rows as the locking callers pass them to the policy. */
	private function locked_rows(): array {
		return ( new TeamMembershipRepository() )->lock_team( 'venue', $this->venue );
	}

	private function assertVenueForbidden( $result ): void {
		$this->assertWPError( $result );
		$this->assertSame( 'venue_action_forbidden', $result->get_error_code() );
		$this->assertSame( array( 'status' => 403 ), $result->get_error_data() );
	}

	public function test_owner_member_outsider_and_admin(): void {
		foreach ( array(
			$this->owner    => true,
			$this->member   => true,
			$this->outsider => false,
		) as $user => $allowed ) {
			$this->assertSame( $this->owner === $user, user_can( $user, 'ec_manage_venue_members', $this->venue ) );
			$this->set_staff( $user );
			$this->assertSame( $allowed, user_can( $user, 'ec_access_venue', $this->venue ) );
			$this->assertSame( $this->owner === $user, user_can( $user, 'ec_manage_venue_finances', $this->venue ) );
			$this->assertFalse( user_can( $user, 'ec_access_promoter', $this->venue ) );
			$this->assertFalse( user_can( $user, 'ec_manage_promoter_members', $this->venue ) );
		}
		$this->assertTrue( user_can( $this->admin, 'ec_manage_venue_members', $this->venue ) );
		$this->set_staff( $this->member, false );
		$this->assertFalse( user_can( $this->member, 'ec_access_venue', $this->venue ) );
		$this->set_staff( $this->member );
		$this->assertTrue( user_can( $this->member, 'ec_access_venue', $this->venue ) );
		$this->close_rollout();
		$this->assertFalse( user_can( $this->member, 'ec_access_venue', $this->venue ) );
	}

	/** The staff override is limited to member management, for both authorization paths. */
	public function test_events_staff_without_venue_membership_can_only_manage_members(): void {
		$authorization = new TeamAuthorization();
		foreach ( array( false, true ) as $staff ) {
			$this->set_staff( $this->outsider, $staff );
			foreach ( TeamAuthorization::actions( 'venue' ) as $action ) {
				foreach ( array( $authorization->authorize( $this->outsider, 'venue', $this->venue, $action ), $authorization->authorize_locked( $this->outsider, 'venue', $this->venue, $action, array() ) ) as $result ) {
					if ( $staff && TeamAuthorization::ACTION_MANAGE_MEMBERS === $action ) {
						$this->assertTrue( $result );
					} else {
						$this->assertVenueForbidden( $result );
					}
				}
			}
		}
	}

	/** A staff actor without membership cannot bypass a restricted principal ceiling. */
	public function test_venue_staff_override_enforces_principal_ceiling(): void {
		$authorization = new TeamAuthorization();
		$action        = TeamAuthorization::ACTION_MANAGE_MEMBERS;
		$this->set_staff( $this->outsider );
		$this->as_principal( $this->outsider, array( 'read' ) );
		$this->assertVenueForbidden( $authorization->authorize( $this->outsider, 'venue', $this->venue, $action ) );
		$this->assertVenueForbidden( $authorization->authorize_locked( $this->outsider, 'venue', $this->venue, $action, array() ) );

		$this->as_principal( $this->outsider, array( TeamAuthorization::ACCESS_CAPABILITY ) );
		$this->assertTrue( $authorization->authorize( $this->outsider, 'venue', $this->venue, $action ) );
		$this->assertTrue( $authorization->authorize_locked( $this->outsider, 'venue', $this->venue, $action, array() ) );
	}

	/** Venue owner actions enforce the same ceiling for ordinary and locked reads. */
	public function test_venue_owner_actions_enforce_principal_ceiling(): void {
		$authorization = new TeamAuthorization();
		$locked        = $this->locked_rows();
		$this->set_staff( $this->owner );
		foreach ( array( array(), array( TeamAuthorization::ACCESS_CAPABILITY ) ) as $ceiling ) {
			$this->as_principal( $this->owner, $ceiling );
			foreach ( TeamAuthorization::actions( 'venue' ) as $action ) {
				$results = array(
					$authorization->authorize( $this->owner, 'venue', $this->venue, $action ),
					$authorization->authorize_locked( $this->owner, 'venue', $this->venue, $action, $locked ),
				);
				foreach ( $results as $result ) {
					if ( $ceiling ) {
						$this->assertTrue( $result );
					} else {
						$this->assertVenueForbidden( $result );
					}
				}
			}
		}
	}

	/** An administrator override requires manage_options in the active ceiling. */
	public function test_venue_admin_override_enforces_principal_ceiling(): void {
		$authorization = new TeamAuthorization();
		$this->as_principal( $this->admin, array( TeamAuthorization::ACCESS_CAPABILITY ) );
		$this->assertVenueForbidden( $authorization->authorize( $this->admin, 'venue', $this->venue, TeamAuthorization::ACTION_MANAGE_MEMBERS ) );
		$this->as_principal( $this->admin, array( 'manage_options' ) );
		$this->assertTrue( $authorization->authorize( $this->admin, 'venue', $this->venue, TeamAuthorization::ACTION_MANAGE_MEMBERS ) );
	}

	/** Web requests keep non-owner and administrator boundaries; only owners skip the staff gate. */
	public function test_web_venue_authority_for_non_owners_is_unchanged(): void {
		$authorization = new TeamAuthorization();
		foreach ( TeamAuthorization::actions( 'venue' ) as $action ) {
			$booking_action = TeamAuthorization::ACTION_MANAGE_MEMBERS !== $action;
			$this->set_staff( $this->owner, $booking_action );
			$this->set_staff( $this->member, $booking_action );
			$this->assertTrue( $authorization->authorize( $this->owner, 'venue', $this->venue, $action ) );
			$this->assertSame( in_array( $action, array( TeamAuthorization::ACTION_ACCESS_VENUE, TeamAuthorization::ACTION_WORK_DOOR ), true ), $authorization->can( $this->member, 'venue', $this->venue, $action ) );
			$this->assertSame( ! $booking_action, $authorization->can( $this->admin, 'venue', $this->venue, $action ) );
		}
		$this->set_staff( $this->owner, false );
		$this->set_staff( $this->member );
		$this->close_rollout();
		$this->assertTrue( $authorization->authorize( $this->owner, 'venue', $this->venue, TeamAuthorization::ACTION_MANAGE_MEMBERS ) );
		// #2603: an active owner manages finances without the staff rollout.
		$this->assertTrue( $authorization->can( $this->owner, 'venue', $this->venue, TeamAuthorization::ACTION_MANAGE_FINANCES ) );
		$this->assertFalse( $authorization->can( $this->member, 'venue', $this->venue, TeamAuthorization::ACTION_ACCESS_VENUE ) );
		$this->assertFalse( $authorization->can( $this->member, 'venue', $this->venue, TeamAuthorization::ACTION_MANAGE_FINANCES ) );
		$this->assertTrue( $authorization->authorize( $this->admin, 'venue', $this->venue, TeamAuthorization::ACTION_MANAGE_MEMBERS ) );
		$this->assertFalse( $authorization->can( $this->admin, 'venue', $this->venue, TeamAuthorization::ACTION_ACCESS_VENUE ) );
		$this->assertFalse( $authorization->can( $this->admin, 'venue', $this->venue, TeamAuthorization::ACTION_MANAGE_FINANCES ) );
	}

	public function test_active_owner_can_operate_only_their_venue_without_staff_access(): void {
		$authorization = new TeamAuthorization();
		$locked        = $this->locked_rows();
		$this->close_rollout();

		$this->assertFalse( user_can( $this->owner, TeamAuthorization::ACCESS_CAPABILITY ) );
		$this->assertFalse( $authorization->can_manage_venue_members_without_membership( $this->owner ) );
		foreach ( array(
			'ec_access_venue'          => TeamAuthorization::ACTION_ACCESS_VENUE,
			'ec_manage_venue_finances' => TeamAuthorization::ACTION_MANAGE_FINANCES,
		) as $capability => $action ) {
			$this->assertTrue( user_can( $this->owner, $capability, $this->venue ) );
			$this->assertTrue( $authorization->authorize_locked( $this->owner, 'venue', $this->venue, $action, $locked ) );
			$this->assertFalse( user_can( $this->member, $capability, $this->venue ) );
			$this->assertFalse( user_can( $this->admin, $capability, $this->venue ) );
			$this->assertFalse( user_can( $this->owner, $capability, $this->second_venue ) );

			$this->as_principal( $this->owner, array( 'read' ) );
			$this->assertFalse( user_can( $this->owner, $capability, $this->venue ) );
			$this->assertVenueForbidden( $authorization->authorize_locked( $this->owner, 'venue', $this->venue, $action, $locked ) );
			$this->as_web_request();
		}
	}

	/** #2398: door staff are plain members; they work this venue's door and nothing else. */
	public function test_door_staff_work_only_their_venue_door_without_staff_access(): void {
		$authorization = new TeamAuthorization();
		$locked        = $this->locked_rows();
		$this->close_rollout();

		$this->assertFalse( user_can( $this->member, TeamAuthorization::ACCESS_CAPABILITY ) );
		$this->assertTrue( user_can( $this->member, 'ec_work_venue_door', $this->venue ) );
		$this->assertTrue( $authorization->authorize_locked( $this->member, 'venue', $this->venue, TeamAuthorization::ACTION_WORK_DOOR, $locked ) );
		foreach ( array( 'ec_access_venue', 'ec_manage_venue_members', 'ec_manage_venue_finances' ) as $capability ) {
			$this->assertFalse( user_can( $this->member, $capability, $this->venue ), $capability );
		}
		$this->assertFalse( user_can( $this->member, 'ec_work_venue_door', $this->second_venue ) );
		$this->assertTrue( user_can( $this->owner, 'ec_work_venue_door', $this->venue ) );
		$this->assertFalse( user_can( $this->outsider, 'ec_work_venue_door', $this->venue ) );

		// Staff status is not door access: it still comes from membership.
		$this->set_staff( $this->outsider );
		$this->assertFalse( user_can( $this->outsider, 'ec_work_venue_door', $this->venue ) );

		$this->as_principal( $this->member, array( 'read' ) );
		$this->assertFalse( user_can( $this->member, 'ec_work_venue_door', $this->venue ) );
		$this->assertVenueForbidden( $authorization->authorize_locked( $this->member, 'venue', $this->venue, TeamAuthorization::ACTION_WORK_DOOR, $locked ) );
		$this->set_staff( $this->member );
		$this->as_principal( $this->member, array( TeamAuthorization::ACCESS_CAPABILITY ) );
		$this->assertTrue( $authorization->authorize( $this->member, 'venue', $this->venue, TeamAuthorization::ACTION_WORK_DOOR ) );
	}

	/** Invited, paused and revoked members are refused every venue capability, door included. */
	public function test_inactive_members_cannot_work_the_door(): void {
		$statuses = array();
		foreach ( array( TeamAuthorization::STATUS_INVITED, TeamAuthorization::STATUS_PAUSED, TeamAuthorization::STATUS_REVOKED ) as $status ) {
			$user = $this->create_user();
			$this->add_team_member( 'venue', $this->venue, $user, false, $status );
			$statuses[ $user ] = $status;
		}
		$authorization = new TeamAuthorization();
		$locked        = $this->locked_rows();
		$this->assertCount( 5, $locked );
		foreach ( $statuses as $user => $status ) {
			foreach ( array_keys( array_filter( TeamCapabilities::CAPABILITIES, static fn( $entry ) => 'venue' === $entry[0] ) ) as $capability ) {
				$this->assertFalse( user_can( $user, $capability, $this->venue ), "{$status} {$capability}" );
			}
			$this->assertVenueForbidden( $authorization->authorize_locked( $user, 'venue', $this->venue, TeamAuthorization::ACTION_WORK_DOOR, $locked ) );
		}
	}

	public function test_promoter_capabilities_do_not_inherit_venue_membership(): void {
		foreach ( array( $this->owner, $this->member, $this->outsider ) as $user ) {
			$this->set_staff( $user );
		}
		$promoter = $this->create_term( 'promoter', 'Extra Chill' );
		$this->assertIsArray( ( new PromoterAuthorityRepository() )->verify( $promoter, null, $this->admin ) );
		$this->assertFalse( user_can( $this->owner, 'ec_access_promoter', $promoter ) );
		$this->assertFalse( user_can( $this->owner, 'ec_manage_promoter_members', $promoter ) );

		$this->add_team_member( 'promoter', $promoter, $this->owner, true );
		$this->add_team_member( 'promoter', $promoter, $this->member, false );
		$this->assertTrue( user_can( $this->owner, 'ec_access_promoter', $promoter ) );
		$this->assertTrue( user_can( $this->member, 'ec_access_promoter', $promoter ) );
		$this->assertFalse( user_can( $this->outsider, 'ec_access_promoter', $promoter ) );
		$this->assertTrue( user_can( $this->owner, 'ec_manage_promoter_members', $promoter ) );
		$this->assertFalse( user_can( $this->member, 'ec_manage_promoter_members', $promoter ) );
		$this->assertFalse( user_can( $this->outsider, 'ec_manage_promoter_members', $promoter ) );
		$this->assertTrue( user_can( $this->admin, 'ec_manage_promoter_members', $promoter ) );
		$this->assertFalse( user_can( $this->owner, 'ec_access_venue', $promoter ) );
	}

	public function test_invalid_terms_and_unrelated_capabilities(): void {
		foreach ( array( 'ec_access_venue', 'ec_manage_venue_members', 'ec_manage_venue_finances', 'ec_work_venue_door', 'ec_access_promoter', 'ec_manage_promoter_members' ) as $cap ) {
			$this->assertFalse( user_can( $this->owner, $cap ) );
			$this->assertFalse( user_can( $this->owner, $cap, -1 ) );
			$this->assertFalse( user_can( $this->owner, $cap, 999999 ) );
		}
		$this->assertSame( array( 'custom_primitive' ), apply_filters( 'map_meta_cap', array( 'custom_primitive' ), 'unrelated', $this->owner, array() ) );
	}
}
