<?php
/**
 * WordPress team capability bridge regression tests.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChill\Users\Teams\TeamMembershipRepository;
use ExtraChillEvents\Core\TeamAuthorization;
use ExtraChillEvents\Core\TeamCapabilities;

require_once __DIR__ . '/VenueMembershipAuthorizationTest.php';
require_once __DIR__ . '/PromoterAuthorityTest.php';
require_once __DIR__ . '/../../extrachill-users/inc/teams/TeamMembershipRepository.php';
require_once dirname( __DIR__ ) . '/inc/core/TeamCapabilities.php';
require_once dirname( __DIR__ ) . '/inc/core/PromoterAuthorityRepository.php';

/** Exercises the public WordPress boundary, not just the policy wrapper. */
final class TeamAuthorizationTest extends \PHPUnit\Framework\TestCase {
	protected function setUp(): void {
		unset( $GLOBALS['promoter_link_page_fixture']['principal_user_id'], $GLOBALS['promoter_link_page_fixture']['principal_capabilities'] );
		$GLOBALS['wpdb']                  = new VenueMembershipWpdb();
		$GLOBALS['venue_membership_test'] = array(
			'current_blog_id'   => 7,
			'term_meta'         => array(),
			'term_history'      => array(),
			'options'           => array(

			),
			'terms'             => array(
				55 => (object) array(
					'term_id'  => 55,
					'taxonomy' => 'venue',
				),
				56 => (object) array(
					'term_id'  => 56,
					'taxonomy' => 'venue',
				),
			),
			'users'             => array(
				1 => new WP_User( 1 ),
				2 => new WP_User( 2 ),
				3 => new WP_User( 3 ),
				4 => new WP_User( 4 ),
			),
			'administrators'    => array( 1 => true ),
			'team_access'       => array(),
			'feature_available' => true,
		);
		TeamCapabilities::register();
		$memberships = new TeamMembershipRepository();
		foreach ( array(
			2 => true,
			3 => false,
		) as $user => $owner ) {
			$result = $memberships->insert( 'venue', $memberships->new_row( 'venue', 55, $user, $owner, 1 ) );
			$this->assertIsInt( $result );
		}
	}

	protected function tearDown(): void {
		remove_filter( 'map_meta_cap', array( TeamCapabilities::class, 'map_meta_cap' ), 10 );
		unset( $GLOBALS['wpdb'], $GLOBALS['venue_membership_test'], $GLOBALS['promoter_link_page_fixture']['principal_user_id'], $GLOBALS['promoter_link_page_fixture']['principal_capabilities'] );
	}

	public function test_owner_member_outsider_and_admin(): void {
		foreach ( array(
			2 => true,
			3 => true,
			4 => false,
		) as $user => $allowed ) {
			$this->assertSame( 2 === $user, user_can( $user, 'ec_manage_venue_members', 55 ) );
			$GLOBALS['venue_membership_test']['team_access'][ $user ] = true;
			$this->assertSame( $allowed, user_can( $user, 'ec_access_venue', 55 ) );
			$this->assertSame( 2 === $user, user_can( $user, 'ec_manage_venue_finances', 55 ) );
			$this->assertFalse( user_can( $user, 'ec_access_promoter', 55 ) );
			$this->assertFalse( user_can( $user, 'ec_manage_promoter_members', 55 ) );
		}
		$this->assertTrue( user_can( 1, 'ec_manage_venue_members', 55 ) );
		$GLOBALS['venue_membership_test']['team_access'][3] = false;
		$this->assertFalse( user_can( 3, 'ec_access_venue', 55 ) );
		$GLOBALS['venue_membership_test']['team_access'][3]    = true;
		$GLOBALS['venue_membership_test']['feature_available'] = false;
		$this->assertFalse( user_can( 3, 'ec_access_venue', 55 ) );
	}

	/** The staff override is limited to member management, for both authorization paths. */
	public function test_events_staff_without_venue_membership_can_only_manage_members(): void {
		$authorization = new TeamAuthorization();
		foreach ( array( false, true ) as $staff ) {
			$GLOBALS['venue_membership_test']['team_access'][4] = $staff;
			foreach ( TeamAuthorization::actions( 'venue' ) as $action ) {
				foreach ( array( $authorization->authorize( 4, 'venue', 55, $action ), $authorization->authorize_locked( 4, 'venue', 55, $action, array() ) ) as $result ) {
					if ( $staff && TeamAuthorization::ACTION_MANAGE_MEMBERS === $action ) {
						$this->assertTrue( $result );
					} else {
						$this->assertInstanceOf( WP_Error::class, $result );
						$this->assertSame( 'venue_action_forbidden', $result->get_error_code() );
					}
				}
			}
		}
	}

	/** A staff actor without membership cannot bypass a restricted principal ceiling. */
	public function test_venue_staff_override_enforces_principal_ceiling(): void {
		$authorization = new TeamAuthorization();
		$action        = TeamAuthorization::ACTION_MANAGE_MEMBERS;
		$GLOBALS['venue_membership_test']['team_access'][4]            = true;
		$GLOBALS['promoter_link_page_fixture']['principal_user_id']      = 4;
		$GLOBALS['promoter_link_page_fixture']['principal_capabilities'] = array( 'read' );
		$this->assertSame( 'venue_action_forbidden', $authorization->authorize( 4, 'venue', 55, $action )->get_error_code() );
		$this->assertSame( 'venue_action_forbidden', $authorization->authorize_locked( 4, 'venue', 55, $action, array() )->get_error_code() );

		$GLOBALS['promoter_link_page_fixture']['principal_capabilities'] = array( TeamAuthorization::ACCESS_CAPABILITY );
		$this->assertTrue( $authorization->authorize( 4, 'venue', 55, $action ) );
		$this->assertTrue( $authorization->authorize_locked( 4, 'venue', 55, $action, array() ) );
	}

	/** Venue owner actions enforce the same ceiling for ordinary and locked reads. */
	public function test_venue_owner_actions_enforce_principal_ceiling(): void {
		$authorization = new TeamAuthorization();
		$locked        = array_values( $GLOBALS['wpdb']->rows['wp_7_ec_venue_members'] );
		$GLOBALS['venue_membership_test']['team_access'][2]        = true;
		$GLOBALS['promoter_link_page_fixture']['principal_user_id'] = 2;
		foreach ( array( array(), array( TeamAuthorization::ACCESS_CAPABILITY ) ) as $ceiling ) {
			$GLOBALS['promoter_link_page_fixture']['principal_capabilities'] = $ceiling;
			foreach ( TeamAuthorization::actions( 'venue' ) as $action ) {
				$results = array(
					$authorization->authorize( 2, 'venue', 55, $action ),
					$authorization->authorize_locked( 2, 'venue', 55, $action, $locked ),
				);
				foreach ( $results as $result ) {
					if ( $ceiling ) {
						$this->assertTrue( $result );
					} else {
						$this->assertInstanceOf( WP_Error::class, $result );
						$this->assertSame( 'venue_action_forbidden', $result->get_error_code() );
						$this->assertSame( array( 'status' => 403 ), $result->get_error_data() );
					}
				}
			}
		}
	}

	/** An administrator override requires manage_options in the active ceiling. */
	public function test_venue_admin_override_enforces_principal_ceiling(): void {
		$authorization = new TeamAuthorization();
		$GLOBALS['promoter_link_page_fixture']['principal_user_id']      = 1;
		$GLOBALS['promoter_link_page_fixture']['principal_capabilities'] = array( TeamAuthorization::ACCESS_CAPABILITY );
		$this->assertSame( 'venue_action_forbidden', $authorization->authorize( 1, 'venue', 55, TeamAuthorization::ACTION_MANAGE_MEMBERS )->get_error_code() );
		$GLOBALS['promoter_link_page_fixture']['principal_capabilities'] = array( 'manage_options' );
		$this->assertTrue( $authorization->authorize( 1, 'venue', 55, TeamAuthorization::ACTION_MANAGE_MEMBERS ) );
	}

	/** Web requests keep non-owner and administrator boundaries; only owners skip the staff gate. */
	public function test_web_venue_authority_for_non_owners_is_unchanged(): void {
		$authorization = new TeamAuthorization();
		foreach ( TeamAuthorization::actions( 'venue' ) as $action ) {
			$booking_action                                 = TeamAuthorization::ACTION_MANAGE_MEMBERS !== $action;
			$GLOBALS['venue_membership_test']['team_access'] = $booking_action ? array( 2 => true, 3 => true ) : array();
			$this->assertTrue( $authorization->authorize( 2, 'venue', 55, $action ) );
			$this->assertSame( in_array( $action, array( TeamAuthorization::ACTION_ACCESS_VENUE, TeamAuthorization::ACTION_WORK_DOOR ), true ), $authorization->can( 3, 'venue', 55, $action ) );
			$this->assertSame( ! $booking_action, $authorization->can( 1, 'venue', 55, $action ) );
		}
		$GLOBALS['venue_membership_test']['team_access']       = array( 3 => true );
		$GLOBALS['venue_membership_test']['feature_available'] = false;
		$this->assertTrue( $authorization->authorize( 2, 'venue', 55, TeamAuthorization::ACTION_MANAGE_MEMBERS ) );
		// #2603: an active owner manages finances without the staff rollout.
		$this->assertTrue( $authorization->can( 2, 'venue', 55, TeamAuthorization::ACTION_MANAGE_FINANCES ) );
		$this->assertFalse( $authorization->can( 3, 'venue', 55, TeamAuthorization::ACTION_ACCESS_VENUE ) );
		$this->assertFalse( $authorization->can( 3, 'venue', 55, TeamAuthorization::ACTION_MANAGE_FINANCES ) );
		$this->assertTrue( $authorization->authorize( 1, 'venue', 55, TeamAuthorization::ACTION_MANAGE_MEMBERS ) );
		$this->assertFalse( $authorization->can( 1, 'venue', 55, TeamAuthorization::ACTION_ACCESS_VENUE ) );
		$this->assertFalse( $authorization->can( 1, 'venue', 55, TeamAuthorization::ACTION_MANAGE_FINANCES ) );
	}

	public function test_active_owner_can_operate_only_their_venue_without_staff_access(): void {
		$authorization = new TeamAuthorization();
		$locked        = array_values( $GLOBALS['wpdb']->rows['wp_7_ec_venue_members'] );
		$GLOBALS['venue_membership_test']['feature_available'] = false;

		$this->assertFalse( user_can( 2, TeamAuthorization::ACCESS_CAPABILITY ) );
		$this->assertFalse( $authorization->can_manage_venue_members_without_membership( 2 ) );
		foreach ( array(
			'ec_access_venue'          => TeamAuthorization::ACTION_ACCESS_VENUE,
			'ec_manage_venue_finances' => TeamAuthorization::ACTION_MANAGE_FINANCES,
		) as $capability => $action ) {
			$this->assertTrue( user_can( 2, $capability, 55 ) );
			$this->assertTrue( $authorization->authorize_locked( 2, 'venue', 55, $action, $locked ) );
			$this->assertFalse( user_can( 3, $capability, 55 ) );
			$this->assertFalse( user_can( 1, $capability, 55 ) );
			$this->assertFalse( user_can( 2, $capability, 56 ) );

			$GLOBALS['promoter_link_page_fixture']['principal_user_id']      = 2;
			$GLOBALS['promoter_link_page_fixture']['principal_capabilities'] = array( 'read' );
			$this->assertFalse( user_can( 2, $capability, 55 ) );
			$this->assertSame( 'venue_action_forbidden', $authorization->authorize_locked( 2, 'venue', 55, $action, $locked )->get_error_code() );
			unset( $GLOBALS['promoter_link_page_fixture']['principal_user_id'], $GLOBALS['promoter_link_page_fixture']['principal_capabilities'] );
		}
	}

	/** #2398: door staff are plain members; they work this venue's door and nothing else. */
	public function test_door_staff_work_only_their_venue_door_without_staff_access(): void {
		$authorization = new TeamAuthorization();
		$locked        = array_values( $GLOBALS['wpdb']->rows['wp_7_ec_venue_members'] );
		$GLOBALS['venue_membership_test']['feature_available'] = false;

		$this->assertFalse( user_can( 3, TeamAuthorization::ACCESS_CAPABILITY ) );
		$this->assertTrue( user_can( 3, 'ec_work_venue_door', 55 ) );
		$this->assertTrue( $authorization->authorize_locked( 3, 'venue', 55, TeamAuthorization::ACTION_WORK_DOOR, $locked ) );
		foreach ( array( 'ec_access_venue', 'ec_manage_venue_members', 'ec_manage_venue_finances' ) as $capability ) {
			$this->assertFalse( user_can( 3, $capability, 55 ), $capability );
		}
		$this->assertFalse( user_can( 3, 'ec_work_venue_door', 56 ) );
		$this->assertTrue( user_can( 2, 'ec_work_venue_door', 55 ) );
		$this->assertFalse( user_can( 4, 'ec_work_venue_door', 55 ) );

		// Staff status is not door access: it still comes from membership.
		$GLOBALS['venue_membership_test']['team_access'][4] = true;
		$this->assertFalse( user_can( 4, 'ec_work_venue_door', 55 ) );

		$GLOBALS['promoter_link_page_fixture']['principal_user_id']      = 3;
		$GLOBALS['promoter_link_page_fixture']['principal_capabilities'] = array( 'read' );
		$this->assertFalse( user_can( 3, 'ec_work_venue_door', 55 ) );
		$this->assertSame( 'venue_action_forbidden', $authorization->authorize_locked( 3, 'venue', 55, TeamAuthorization::ACTION_WORK_DOOR, $locked )->get_error_code() );
		$GLOBALS['venue_membership_test']['team_access'][3]             = true;
		$GLOBALS['promoter_link_page_fixture']['principal_capabilities'] = array( TeamAuthorization::ACCESS_CAPABILITY );
		$this->assertTrue( $authorization->authorize( 3, 'venue', 55, TeamAuthorization::ACTION_WORK_DOOR ) );
	}

	/** Invited, paused and revoked members are refused every venue capability, door included. */
	public function test_inactive_members_cannot_work_the_door(): void {
		$memberships = new TeamMembershipRepository();
		$statuses    = array(
			5 => TeamAuthorization::STATUS_INVITED,
			6 => TeamAuthorization::STATUS_PAUSED,
			7 => TeamAuthorization::STATUS_REVOKED,
		);
		foreach ( $statuses as $user => $status ) {
			$GLOBALS['venue_membership_test']['users'][ $user ] = new WP_User( $user );
			$this->assertIsInt( $memberships->insert( 'venue', $memberships->new_row( 'venue', 55, $user, false, 1, $status ) ) );
		}
		$authorization = new TeamAuthorization();
		$locked        = array_values( $GLOBALS['wpdb']->rows['wp_7_ec_venue_members'] );
		foreach ( $statuses as $user => $status ) {
			foreach ( array_keys( array_filter( TeamCapabilities::CAPABILITIES, static fn( $entry ) => 'venue' === $entry[0] ) ) as $capability ) {
				$this->assertFalse( user_can( $user, $capability, 55 ), "{$status} {$capability}" );
			}
			$this->assertSame( 'venue_action_forbidden', $authorization->authorize_locked( $user, 'venue', 55, TeamAuthorization::ACTION_WORK_DOOR, $locked )->get_error_code() );
		}
	}

	public function test_promoter_capabilities_do_not_inherit_venue_membership(): void {
		$GLOBALS['venue_membership_test']['team_access'] = array( 2 => true, 3 => true, 4 => true );
		$GLOBALS['wpdb'] = new PromoterAuthorityWpdb();
		$GLOBALS['venue_membership_test']['terms'][55]->taxonomy = 'promoter';
		$GLOBALS['promoter_test']['terms'] = $GLOBALS['venue_membership_test']['terms'];
		$repository = new \ExtraChillEvents\Core\PromoterAuthorityRepository();
		$this->assertIsArray( $repository->verify( 55, null, 1 ) );
		$memberships = new TeamMembershipRepository();
		foreach ( array(
			2 => true,
			3 => false,
		) as $user => $owner ) {
			$this->assertIsInt( $memberships->insert( 'promoter', $memberships->new_row( 'promoter', 55, $user, $owner, 1 ) ) );
		}
		$this->assertTrue( user_can( 2, 'ec_access_promoter', 55 ) );
		$this->assertTrue( user_can( 3, 'ec_access_promoter', 55 ) );
		$this->assertFalse( user_can( 4, 'ec_access_promoter', 55 ) );
		$this->assertTrue( user_can( 2, 'ec_manage_promoter_members', 55 ) );
		$this->assertFalse( user_can( 3, 'ec_manage_promoter_members', 55 ) );
		$this->assertFalse( user_can( 4, 'ec_manage_promoter_members', 55 ) );
		$this->assertTrue( user_can( 1, 'ec_manage_promoter_members', 55 ) );
		$this->assertFalse( user_can( 2, 'ec_access_venue', 55 ) );
	}

	public function test_invalid_terms_and_unrelated_capabilities(): void {
		foreach ( array( 'ec_access_venue', 'ec_manage_venue_members', 'ec_manage_venue_finances', 'ec_work_venue_door', 'ec_access_promoter', 'ec_manage_promoter_members' ) as $cap ) {
			$this->assertFalse( user_can( 2, $cap ) );
			$this->assertFalse( user_can( 2, $cap, -1 ) );
			$this->assertFalse( user_can( 2, $cap, 999 ) );
		}
		$this->assertSame( array( 'custom_primitive' ), apply_filters( 'map_meta_cap', array( 'custom_primitive' ), 'unrelated', 2, array() ) );
	}
}
