<?php
/**
 * Promoter authority domain tests.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Abilities\PromoterAuthorityAbilities;
use ExtraChillEvents\Core\PromoterAuthorityRepository;
use ExtraChillEvents\Core\PromoterWorkspace;
use ExtraChillEvents\Core\TeamAuthorization;
use ExtraChillEvents\Core\TeamCapabilities;
use ExtraChillEvents\Core\VenueMembershipRepository;
use ExtraChillEvents\Tests\Support\GuestListFixtures;

require_once __DIR__ . '/Support/EventsSiteFixtures.php';
require_once __DIR__ . '/Support/GuestListFixtures.php';

/** Covers verified promoter organization authority. */
final class PromoterAuthorityTest extends WP_UnitTestCase {
	use GuestListFixtures {
		set_up as set_up_events_site;
	}

	private const MANAGE = 'ec_manage_promoter_members';
	private const ACCESS = 'ec_access_promoter';

	private int $promoter;
	private int $second_promoter;
	private int $venue;

	/** Site administrator with no team membership. */
	private int $admin;

	/** Staff user verified as the promoter's first owner. */
	private int $owner;

	/** Staff user added as a plain member. */
	private int $member;

	/** Staff user on no promoter team. */
	private int $outsider;

	/** @var array<int,array> Reported database failures. */
	private array $database_errors = array();

	public function set_up(): void {
		$this->set_up_events_site();
		$this->promoter        = $this->create_term( 'promoter', 'Extra Chill' );
		$this->second_promoter = $this->create_term( 'promoter', 'Second Promoter' );
		$this->venue           = $this->create_term( 'venue', 'The Royal American' );
		$this->admin           = $this->create_user( 'administrator' );
		$this->owner           = $this->create_staff_user();
		$this->member          = $this->create_staff_user();
		$this->outsider        = $this->create_staff_user();
		$this->database_errors = array();
		add_action(
			'extrachill_events_promoter_authority_database_error',
			function ( array $context ): void {
				$this->database_errors[] = $context;
			}
		);
	}

	/** Run one promoter ability method as a signed-in user, for the main promoter unless told otherwise. */
	private function act( int $actor, string $operation, array $input = array() ) {
		$previous = get_current_user_id();
		wp_set_current_user( $actor );
		try {
			return ( new PromoterAuthorityAbilities() )->$operation( $input + array( 'promoter_term_id' => $this->promoter ) );
		} finally {
			wp_set_current_user( $previous );
		}
	}

	private function verify( ?int $owner = null, ?int $promoter = null ) {
		$input = array( 'promoter_term_id' => $promoter ?? $this->promoter );
		if ( null !== $owner ) {
			$input['owner_user_id'] = $owner;
		}
		return $this->act( $this->admin, 'verify', $input );
	}

	private function add( int $actor, int $user, bool $is_owner = false ) {
		return $this->act(
			$actor,
			'create_membership',
			array(
				'user_id'  => $user,
				'is_owner' => $is_owner,
			)
		);
	}

	private function set_owner( int $actor, int $user, bool $is_owner, int $version ) {
		return $this->act(
			$actor,
			'update_membership',
			array(
				'user_id'          => $user,
				'is_owner'         => $is_owner,
				'expected_version' => $version,
			)
		);
	}

	private function revoke( int $actor, int $user, int $version ) {
		return $this->act(
			$actor,
			'revoke_membership',
			array(
				'user_id'          => $user,
				'expected_version' => $version,
			)
		);
	}

	private function switch_access( int $actor, int $user, bool $enabled, int $version ) {
		return $this->act(
			$actor,
			'set_membership_access',
			array(
				'user_id'          => $user,
				'enabled'          => $enabled,
				'expected_version' => $version,
			)
		);
	}

	private function revoke_organization( ?int $promoter = null ) {
		return $this->act(
			$this->admin,
			'revoke_organization',
			array(
				'promoter_term_id' => $promoter ?? $this->promoter,
				'expected_version' => 1,
			)
		);
	}

	/** Verify the promoter with an owner and one plain member. */
	private function verified_team(): void {
		$this->assertIsArray( $this->verify( $this->owner ) );
		$this->assertIsArray( $this->add( $this->owner, $this->member ) );
	}

	private function assertErrorCode( string $code, $result ): void {
		$this->assertWPError( $result );
		$this->assertSame( $code, $result->get_error_code() );
	}

	private function assertForbidden( $result ): void {
		$this->assertErrorCode( 'promoter_authority_forbidden', $result );
	}

	/** Organizations live only in term metadata; a term without it is unverified. */
	public function test_organization_reads_only_term_metadata(): void {
		$repository = new PromoterAuthorityRepository();
		$this->assertNull( $repository->get_organization( $this->promoter ) );
		update_term_meta( $this->promoter, '_ec_promoter_verification', array( 'version' => 2 ) );
		update_term_meta( $this->promoter, '_ec_promoter_status', 'active' );
		$this->assertSame( 2, $repository->get_organization( $this->promoter )['version'] );
		$this->assertSame( 'active', $repository->get_organization( $this->promoter )['status'] );
	}

	/** Revocation retains members but removes all promoter-derived event authority. */
	public function test_organization_revocation_removes_event_and_guest_list_authority(): void {
		$this->verified_team();
		$event = $this->create_event( array( 'post_author' => $this->admin ), '+3 days', array( 'promoter' => $this->promoter ) );

		$this->assertTrue( extrachill_events_user_can_manage_event( $this->member, $event ) );
		$this->assertTrue( extrachill_events_user_can_manage_owner_list( $this->member, 'promoter', $this->promoter ) );
		$this->assertSame( array( $this->admin, $this->owner, $this->member ), extrachill_events_event_manager_user_ids( $event ) );

		$this->assertIsArray( $this->revoke_organization() );
		$this->assertIsArray( ( new PromoterAuthorityRepository() )->get_active_membership( $this->promoter, $this->member ) );
		$this->assertFalse( extrachill_events_user_can_manage_event( $this->member, $event ) );
		$this->assertFalse( extrachill_events_user_can_manage_owner_list( $this->member, 'promoter', $this->promoter ) );
		$this->assertSame( array( $this->admin ), extrachill_events_event_manager_user_ids( $event ) );

		delete_term_meta( $this->promoter, '_ec_promoter_status' );
		delete_term_meta( $this->promoter, '_ec_promoter_verification' );
		$this->assertFalse( extrachill_events_user_can_manage_event( $this->member, $event ) );
		$this->assertFalse( extrachill_events_user_can_manage_owner_list( $this->member, 'promoter', $this->promoter ) );
		$this->assertSame( array( $this->admin ), extrachill_events_event_manager_user_ids( $event ) );
	}

	/** The bounded promoter predicate requires active membership, organization, and taxonomy identity. */
	public function test_active_promoter_existence_predicate_uses_canonical_authority_state(): void {
		global $wpdb;
		$repository = new PromoterAuthorityRepository();
		$this->verified_team();

		$this->assertTrue( $repository->has_active_organization_for_user( $this->owner ) );
		$this->assertTrue( $repository->has_active_organization_for_user( $this->member ) );
		$this->assertFalse( $repository->has_active_organization_for_user( $this->outsider ) );
		$this->revoke( $this->owner, $this->member, 1 );
		$this->assertFalse( $repository->has_active_organization_for_user( $this->member ) );

		// A term that is no longer a promoter grants nothing.
		$wpdb->update( $wpdb->term_taxonomy, array( 'taxonomy' => 'category' ), array( 'term_id' => $this->promoter ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Simulates a retyped term.
		$this->assertFalse( $repository->has_active_organization_for_user( $this->owner ) );
		$wpdb->update( $wpdb->term_taxonomy, array( 'taxonomy' => 'promoter' ), array( 'term_id' => $this->promoter ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Restores the term.
		$this->assertTrue( $repository->has_active_organization_for_user( $this->owner ) );

		update_term_meta( $this->promoter, '_ec_promoter_status', PromoterAuthorityRepository::STATUS_REVOKED );
		$this->assertFalse( $repository->has_active_organization_for_user( $this->owner ) );
		$this->fail_query( '/^SELECT 1 FROM/' );
		$this->assertErrorCode( 'promoter_membership_list_failed', $repository->has_active_organization_for_user( $this->owner ) );
	}

	public function test_verification_requires_exact_term_and_users_and_does_not_enroll_admin(): void {
		$repository = new PromoterAuthorityRepository();
		$this->assertErrorCode( 'invalid_promoter_authority_term', $repository->verify( $this->venue, $this->owner, $this->admin ) );
		$this->assertErrorCode( 'invalid_promoter_authority_user', $this->verify( 999999 ) );
		$this->assertForbidden( $this->act( $this->owner, 'verify', array( 'owner_user_id' => $this->owner ) ) );
		$this->assertNull( $repository->get_organization( $this->promoter ) );

		$result = $this->verify( $this->owner );
		$this->assertSame( $this->promoter, $result['organization']['promoter_term_id'] );
		$this->assertTrue( $result['membership']['is_owner'] );
		$this->assertSame( $this->owner, $result['membership']['user_id'] );
		$this->assertNull( $repository->get_membership( $this->promoter, $this->admin ) );
		$this->assertErrorCode( 'promoter_organization_exists', $this->verify( $this->member ) );
	}

	/** Our write fails, and the winning request's organization is there by the time we look again. */
	public function test_concurrent_verification_loser_returns_exact_winner_conflict(): void {
		$table = $GLOBALS['wpdb']->termmeta;
		$this->before_query(
			"/^INSERT INTO `$table`/",
			fn() => $this->before_query(
				"/^SELECT .* FROM $table /",
				function (): void {
					add_term_meta( $this->promoter, '_ec_promoter_verification', array( 'version' => 1 ) );
					add_term_meta( $this->promoter, '_ec_promoter_status', 'active' );
				}
			)
		);
		$this->fail_query( "/^INSERT INTO `$table`/" );

		$error = $this->verify( $this->owner );
		$this->assertErrorCode( 'promoter_organization_exists', $error );
		$this->assertSame(
			array(
				'status'          => 409,
				'current_version' => 1,
			),
			$error->get_error_data()
		);
		$this->assertSame( 'promoter_organization_create_race_lost', $this->database_errors[0]['code'] );
		$this->assertStringContainsString( 'ec_simulated_failure', $this->database_errors[0]['database_error'] );
		$this->assertNull( ( new PromoterAuthorityRepository() )->get_membership( $this->promoter, $this->owner ) );
	}

	public function test_unrelated_organization_insert_failure_remains_safe_500(): void {
		$this->fail_query( "/^INSERT INTO `{$GLOBALS['wpdb']->termmeta}`/" );

		$error = $this->verify( $this->owner );
		$this->assertErrorCode( 'promoter_organization_create_failed', $error );
		$this->assertSame( array( 'status' => 500 ), $error->get_error_data() );
		$this->assertStringNotContainsString( 'ec_simulated_failure', $error->get_error_message() );
		$this->assertStringContainsString( 'ec_simulated_failure', $this->database_errors[0]['database_error'] );
		$this->assertNull( ( new PromoterAuthorityRepository() )->get_organization( $this->promoter ) );
	}

	public function test_only_owner_manages_members_with_versions_and_final_owner_protection(): void {
		$this->verify( $this->owner );
		$this->assertFalse( $this->add( $this->owner, $this->member )['is_owner'] );
		$this->assertForbidden( $this->add( $this->member, $this->outsider ) );

		$this->assertSame( 2, $this->set_owner( $this->owner, $this->member, true, 1 )['version'] );
		$conflict = $this->set_owner( $this->owner, $this->member, false, 1 );
		$this->assertErrorCode( 'promoter_membership_version_conflict', $conflict );
		$this->assertSame( 2, $conflict->get_error_data()['current_version'] );

		$this->assertFalse( $this->set_owner( $this->owner, $this->owner, false, 1 )['is_owner'] );
		$this->assertErrorCode( 'promoter_membership_last_owner', $this->revoke( $this->member, $this->member, 2 ) );
	}

	/** Active non-owner members may manage promoter product surfaces only with current access. */
	public function test_promoter_product_access_requires_exact_active_member_and_current_feature_access(): void {
		$this->verified_team();

		$this->assertTrue( TeamCapabilities::authorize( self::ACCESS, $this->promoter, $this->owner ) );
		$this->assertTrue( TeamCapabilities::authorize( self::ACCESS, $this->promoter, $this->member ) );
		$this->assertForbidden( TeamCapabilities::authorize( self::ACCESS, $this->promoter, $this->admin ) );
		$this->assertForbidden( TeamCapabilities::authorize( self::ACCESS, $this->promoter, $this->outsider ) );

		$this->assertNotWPError( ec_feature_set_tier( 'venue_booking', 'admin' ) );
		$this->assertForbidden( TeamCapabilities::authorize( self::ACCESS, $this->promoter, $this->member ) );
		$this->assertNotWPError( ec_feature_set_tier( 'venue_booking', 'team' ) );
		$this->assertTrue( TeamCapabilities::authorize( self::ACCESS, $this->promoter, $this->member ) );

		$this->revoke( $this->owner, $this->member, 1 );
		$this->assertForbidden( TeamCapabilities::authorize( self::ACCESS, $this->promoter, $this->member ) );
	}

	/** Promoter teams share the venue access switch through the same membership primitive. */
	public function test_promoter_access_switch_matches_venue_parity(): void {
		$this->verified_team();
		$this->assertTrue( TeamCapabilities::authorize( self::ACCESS, $this->promoter, $this->member ) );

		$this->assertForbidden( $this->switch_access( $this->member, $this->owner, false, 1 ) );
		$paused = $this->switch_access( $this->owner, $this->member, false, 1 );
		$this->assertSame( TeamAuthorization::STATUS_PAUSED, $paused['status'] );
		$this->assertSame( $this->owner, $paused['access_changed_by_user_id'] );
		$this->assertForbidden( TeamCapabilities::authorize( self::ACCESS, $this->promoter, $this->member ) );
		$this->assertCount( 2, $this->act( $this->owner, 'list_memberships' ) );

		$this->assertForbidden( $this->switch_access( $this->member, $this->member, true, $paused['version'] ) );
		$this->assertErrorCode( 'promoter_membership_self_access', ( new PromoterAuthorityRepository() )->set_membership_access( $this->promoter, $this->member, true, $paused['version'], $this->member ) );
		$this->assertErrorCode( 'promoter_membership_owner_access', $this->switch_access( $this->admin, $this->owner, false, 1 ) );

		$restored = $this->switch_access( $this->owner, $this->member, true, $paused['version'] );
		$this->assertSame( TeamAuthorization::STATUS_ACTIVE, $restored['status'] );
		$this->assertTrue( TeamCapabilities::authorize( self::ACCESS, $this->promoter, $this->member ) );
	}

	public function test_normal_owner_membership_management_survives_feature_rollout_loss(): void {
		$this->verify( $this->owner );
		$this->assertNotWPError( ec_feature_set_tier( 'venue_booking', 'admin' ) );

		$this->assertTrue( TeamCapabilities::authorize( self::MANAGE, $this->promoter, $this->owner ) );
		$this->assertForbidden( TeamCapabilities::authorize( self::ACCESS, $this->promoter, $this->owner ) );
		$this->assertSame( $this->outsider, $this->add( $this->owner, $this->outsider )['user_id'] );
	}

	/** Approved discovery is active-only, bounded, deterministic, and fails closed. */
	public function test_approved_organization_listing_fails_closed_on_database_error_and_overflow(): void {
		$repository = new PromoterAuthorityRepository();
		$this->verify( $this->owner );
		$this->verify( $this->member, $this->second_promoter );
		$this->revoke_organization( $this->second_promoter );
		$this->assertSame( array( $this->promoter ), array_column( $repository->list_active_organizations(), 'promoter_term_id' ) );

		$this->fail_query( '/^SELECT DISTINCT term_id/' );
		$this->assertErrorCode( 'approved_promoter_list_failed', $repository->list_active_organizations() );

		for ( $index = 1; $index <= PromoterAuthorityRepository::MAX_ORGANIZATIONS; ++$index ) {
			add_metadata( 'term', 100000 + $index, '_ec_promoter_status', 'active' );
		}
		$this->assertErrorCode( 'approved_promoter_limit_exceeded', $repository->list_active_organizations() );
	}

	/** Domain change hooks contain no user identifiers and fire only after commits. */
	public function test_authority_mutations_emit_privacy_safe_post_commit_changes(): void {
		$changes = array();
		add_action(
			'extrachill_events_promoter_authority_changed',
			static function ( ...$args ) use ( &$changes ): void {
				$changes[] = $args;
			},
			10,
			5
		);
		$this->verified_team();
		$this->revoke( $this->owner, $this->member, 1 );
		$this->revoke_organization();

		$this->assertSame(
			array(
				array( $this->promoter, 'organization_verified' ),
				array( $this->promoter, 'membership_created' ),
				array( $this->promoter, 'membership_revoked' ),
				array( $this->promoter, 'organization_revoked' ),
			),
			$changes
		);
	}

	/**
	 * Draft a public page as part of revocation, then answer the precommit filter.
	 *
	 * @param true|WP_Error $answer Filter result.
	 * @return array{0:int,1:ArrayObject} Page ID and recorded runs.
	 */
	private function withdraw_page_on_revocation( $answer ): array {
		$page = self::factory()->post->create();
		$runs = new ArrayObject();
		add_filter(
			'extrachill_events_promoter_authority_precommit',
			function ( $allowed, $promoter, $change ) use ( $page, $answer, $runs ) {
				if ( true !== $allowed || $this->promoter !== $promoter || 'organization_revoked' !== $change ) {
					return $allowed;
				}
				$runs->append( $change );
				wp_update_post(
					array(
						'ID'          => $page,
						'post_status' => 'draft',
					)
				);
				return $answer;
			},
			10,
			3
		);
		return array( $page, $runs );
	}

	/** Revocation rolls authority and its domain withdrawal back together. */
	public function test_revocation_precommit_failure_rolls_back_authority_and_public_state(): void {
		$this->verify( $this->owner );
		list( $page ) = $this->withdraw_page_on_revocation( new WP_Error( 'simulated_withdrawal_failure', 'Withdrawal failed.' ) );

		$this->assertErrorCode( 'simulated_withdrawal_failure', $this->revoke_organization() );
		clean_post_cache( $page );
		$this->assertSame( 'publish', get_post_status( $page ) );
		$organization = ( new PromoterAuthorityRepository() )->get_organization( $this->promoter );
		$this->assertSame( PromoterAuthorityRepository::STATUS_ACTIVE, $organization['status'] );
		$this->assertSame( 1, $organization['version'] );
	}

	/** Successful revocation invokes the public withdrawal callback. */
	public function test_revocation_invokes_public_withdrawal(): void {
		$this->verify( $this->owner );
		list( $page, $runs ) = $this->withdraw_page_on_revocation( true );

		$this->assertIsArray( $this->revoke_organization() );
		$this->assertCount( 1, $runs );
		clean_post_cache( $page );
		$this->assertSame( 'draft', get_post_status( $page ) );
		$organization = ( new PromoterAuthorityRepository() )->get_organization( $this->promoter );
		$this->assertSame( PromoterAuthorityRepository::STATUS_REVOKED, $organization['status'] );
		$this->assertSame( 2, $organization['version'] );
	}

	/** Throwing post-commit listeners are observable but cannot obscure success. */
	public function test_throwing_post_commit_notification_cannot_ambiguate_committed_mutation(): void {
		$failures = array();
		add_action(
			'extrachill_events_promoter_authority_changed',
			static function (): void {
				throw new RuntimeException( 'Listener failed.' );
			},
			1
		);
		add_action(
			'extrachill_events_promoter_authority_notification_failed',
			static function ( $promoter, $change, $throwable ) use ( &$failures ): void {
				$failures[] = array( $promoter, $change, get_class( $throwable ) );
			},
			10,
			3
		);
		$result = $this->verify( $this->owner );

		$this->assertIsArray( $result );
		$this->assertSame( PromoterAuthorityRepository::STATUS_ACTIVE, $result['organization']['status'] );
		$this->assertSame( array( array( $this->promoter, 'organization_verified', RuntimeException::class ) ), $failures );
	}

	/** Lock-current mutation callbacks reject authority revoked before acquisition. */
	public function test_locked_promoter_mutation_revalidates_current_authority(): void {
		$repository = new PromoterAuthorityRepository();
		$this->verify( $this->owner );
		$calls  = 0;
		$mutate = static function () use ( &$calls ) {
			++$calls;
			return 'mutated';
		};
		$this->assertSame( 'mutated', $repository->with_active_membership_lock( $this->promoter, $this->owner, $mutate ) );
		$this->assertForbidden( $repository->with_active_membership_lock( $this->promoter, $this->outsider, $mutate ) );
		$this->assertSame( 1, $calls );

		$this->revoke_organization();
		$this->assertForbidden( $repository->with_active_membership_lock( $this->promoter, $this->owner, $mutate ) );
		$this->assertSame( 1, $calls );
	}

	public function test_revocation_is_preserved_and_corrupt_values_fail_closed(): void {
		$this->verified_team();
		$revoked = $this->revoke( $this->owner, $this->member, 1 );
		$this->assertSame( PromoterAuthorityRepository::STATUS_REVOKED, $revoked['status'] );
		$this->assertSame( $this->owner, $revoked['revoked_by_user_id'] );
		$this->assertCount( 2, $this->act( $this->owner, 'list_memberships' ) );

		$repository = new PromoterAuthorityRepository();
		$this->set_team_member( 'promoter', $this->promoter, $this->member, array( 'status' => 'trusted' ) );
		$this->assertErrorCode( 'promoter_membership_corrupt_status', $repository->get_membership( $this->promoter, $this->member ) );
		$this->assertErrorCode( 'promoter_membership_corrupt_status', $repository->list_memberships( $this->promoter ) );
		$this->set_team_member(
			'promoter',
			$this->promoter,
			$this->member,
			array(
				'status'   => 'active',
				'is_owner' => 2,
			)
		);
		$this->assertErrorCode( 'promoter_membership_corrupt_owner', $repository->get_membership( $this->promoter, $this->member ) );
		$this->assertNotTrue( TeamCapabilities::authorize( self::MANAGE, $this->promoter, $this->member ) );
		update_term_meta( $this->promoter, '_ec_promoter_status', 'verified' );
		$this->assertErrorCode( 'promoter_organization_corrupt_status', $repository->get_organization( $this->promoter ) );
	}

	public function test_membership_listing_fails_when_hard_organization_cap_is_exceeded(): void {
		$this->verify( $this->owner );
		$this->add_team_rows( 'promoter', array_fill( 0, 100, $this->promoter ), range( 900001, 900100 ) );
		$this->assertErrorCode( 'promoter_membership_limit_exceeded', $this->act( $this->owner, 'list_memberships' ) );
	}

	public function test_administrator_revokes_organization_and_loses_member_management_after_revocation(): void {
		$this->verify( $this->owner );
		$organization = $this->revoke_organization();
		$this->assertSame( PromoterAuthorityRepository::STATUS_REVOKED, $organization['status'] );
		$this->assertSame( 2, $organization['version'] );
		$this->assertForbidden( $this->act( $this->owner, 'list_memberships' ) );
		$this->assertForbidden( $this->act( $this->admin, 'list_memberships' ) );
		$this->assertForbidden( $this->add( $this->admin, $this->member ) );
	}

	/** Issue #1181: a site administrator adds members without being a member or owner. */
	public function test_site_administrator_can_add_member_without_membership(): void {
		$this->verify( $this->owner );

		$this->assertTrue( TeamCapabilities::authorize( self::MANAGE, $this->promoter, $this->admin ) );
		$created = $this->add( $this->admin, $this->member );
		$this->assertSame( $this->member, $created['user_id'] );
		$this->assertFalse( $created['is_owner'] );
		$this->assertSame( $this->admin, $created['created_by_user_id'] );
		$this->assertNull( ( new PromoterAuthorityRepository() )->get_membership( $this->promoter, $this->admin ) );
		$this->assertCount( 2, $this->act( $this->admin, 'list_memberships' ) );

		wp_set_current_user( $this->admin );
		$added = wp_get_ability( 'extrachill/create-promoter-membership' )->execute(
			array(
				'promoter_term_id' => $this->promoter,
				'user_id'          => $this->outsider,
				'is_owner'         => false,
			)
		);
		$this->assertNotWPError( $added );
		$this->assertSame( $this->outsider, $added['user_id'] );
	}

	/** Site administrators may grant and remove ownership, including the final owner. */
	public function test_site_administrator_can_change_ownership_and_leave_organization_ownerless(): void {
		$this->verified_team();

		$promoted = $this->set_owner( $this->admin, $this->member, true, 1 );
		$this->assertTrue( $promoted['is_owner'] );
		$this->assertSame( 2, $promoted['version'] );
		$this->assertFalse( $this->set_owner( $this->admin, $this->owner, false, 1 )['is_owner'] );

		// Owners still cannot remove the final owner, but administrators can.
		$this->assertErrorCode( 'promoter_membership_last_owner', $this->set_owner( $this->member, $this->member, false, 2 ) );
		$this->assertFalse( $this->set_owner( $this->admin, $this->member, false, 2 )['is_owner'] );
		$this->assertNotContains( true, array_column( $this->act( $this->admin, 'list_memberships' ), 'is_owner' ) );

		// Former owners are now ordinary members and cannot manage the team.
		$this->assertForbidden( $this->add( $this->owner, $this->outsider ) );
		$this->assertSame( $this->outsider, $this->add( $this->admin, $this->outsider, true )['user_id'] );
		$this->assertSame( PromoterAuthorityRepository::STATUS_REVOKED, $this->revoke( $this->admin, $this->outsider, 1 )['status'] );
	}

	/** Owner promotion remains the only member path; non-owner members are still denied. */
	public function test_non_owner_member_still_cannot_manage_members(): void {
		$this->verified_team();

		$this->assertForbidden( TeamCapabilities::authorize( self::MANAGE, $this->promoter, $this->member ) );
		$this->assertForbidden( $this->add( $this->member, $this->outsider ) );
		$this->assertForbidden( $this->set_owner( $this->member, $this->member, true, 1 ) );
		$this->assertForbidden( $this->revoke( $this->member, $this->owner, 1 ) );
		$this->assertForbidden( $this->act( $this->member, 'list_memberships' ) );
		$this->assertTrue( TeamCapabilities::authorize( self::MANAGE, $this->promoter, $this->owner ) );
	}

	/** The admin member-management branch honors the execution-principal ceiling like verify/revoke. */
	public function test_site_administrator_under_restricted_principal_cannot_manage_members(): void {
		$repository = new PromoterAuthorityRepository();
		$this->verify( $this->owner );
		$this->as_principal( $this->admin, array( TeamAuthorization::ACCESS_CAPABILITY ) );

		$this->assertForbidden( TeamCapabilities::authorize( self::MANAGE, $this->promoter, $this->admin ) );
		$this->assertForbidden( $this->add( $this->admin, $this->member ) );
		$this->assertForbidden( $repository->create_membership( $this->promoter, $this->member, false, $this->admin ) );
		$this->assertForbidden( $repository->update_owner( $this->promoter, $this->owner, false, 1, $this->admin ) );
		$this->assertNull( $repository->get_membership( $this->promoter, $this->member ) );

		$this->as_principal( $this->admin, array( 'manage_options' ) );
		$this->assertSame( $this->member, $this->add( $this->admin, $this->member )['user_id'] );
	}

	/** Verification without an owner creates a verified organization with no memberships. */
	public function test_verify_without_owner_creates_ownerless_organization(): void {
		$result = $this->verify();
		$this->assertSame( PromoterAuthorityRepository::STATUS_ACTIVE, $result['organization']['status'] );
		$this->assertNull( $result['membership'] );
		$this->assertSame( array(), $this->act( $this->admin, 'list_memberships' ) );
		$this->assertForbidden( TeamCapabilities::authorize( self::MANAGE, $this->promoter, $this->owner ) );
		$this->assertErrorCode( 'promoter_membership_owner_required', $this->add( $this->admin, $this->owner ) );
		$this->assertSame( $this->owner, $this->add( $this->admin, $this->owner, true )['user_id'] );

		$ability = wp_get_ability( 'extrachill/verify-promoter-organization' );
		$this->assertSame( array( 'promoter_term_id' ), $ability->get_input_schema()['required'] );
		$this->assertSame( array( 'object', 'null' ), $ability->get_output_schema()['properties']['membership']['type'] );
		wp_set_current_user( $this->admin );
		$via_ability = $ability->execute( array( 'promoter_term_id' => $this->second_promoter ) );
		$this->assertNotWPError( $via_ability );
		$this->assertNull( $via_ability['membership'] );
		$this->assertSame( $this->second_promoter, $via_ability['organization']['promoter_term_id'] );
		$this->assertErrorCode( 'promoter_organization_exists', $this->verify( null, $this->second_promoter ) );
	}

	/** Verification with an owner keeps the established bootstrap behavior. */
	public function test_verify_with_owner_is_unchanged(): void {
		$input   = array(
			'promoter_term_id' => $this->promoter,
			'owner_user_id'    => $this->owner,
		);
		$ability = wp_get_ability( 'extrachill/verify-promoter-organization' );
		wp_set_current_user( $this->admin );
		$result = $ability->execute( $input );
		$this->assertNotWPError( $result );
		$this->assertTrue( $result['membership']['is_owner'] );
		$this->assertSame( $this->owner, $result['membership']['user_id'] );
		$this->assertTrue( TeamCapabilities::authorize( self::MANAGE, $this->promoter, $this->owner ) );
	}

	public function test_ability_object_schemas_are_closed(): void {
		$names = array(
			'verify-promoter-organization',
			'revoke-promoter-organization',
			'create-promoter-membership',
			'update-promoter-membership',
			'revoke-promoter-membership',
			'set-promoter-membership-access',
			'list-promoter-memberships',
			'invite-promoter-member',
			'resend-promoter-invitation',
			'cancel-promoter-invitation',
			'list-promoter-invitations',
			'respond-promoter-invitation',
		);
		foreach ( $names as $name ) {
			$ability = wp_get_ability( "extrachill/$name" );
			$this->assertNotNull( $ability, $name );
			$this->assertFalse( $ability->get_input_schema()['additionalProperties'], $name );
			$this->assertClosedSchema( $ability->get_output_schema() );
		}
		$this->assertSame( PromoterAuthorityRepository::MAX_MEMBERS, wp_get_ability( 'extrachill/list-promoter-memberships' )->get_output_schema()['maxItems'] );
	}

	/**
	 * Give both promoters teams and two venues owners.
	 *
	 * @return array{0:int,1:int} Owner of the main venue, and a second venue owned by someone else.
	 */
	private function seed_workspace(): array {
		$this->verified_team();
		$this->assertIsArray( $this->verify( $this->outsider, $this->second_promoter ) );
		$venue_owner  = $this->create_user();
		$second_venue = $this->create_term( 'venue', 'Second Venue' );
		$this->add_team_member( 'venue', $this->venue, $venue_owner, true );
		$this->add_team_member( 'venue', $second_venue, $this->create_staff_user(), true );
		return array( $venue_owner, $second_venue );
	}

	public function test_workspace_honors_effective_principal_without_treating_selection_as_authority(): void {
		$this->seed_workspace();
		wp_set_current_user( $this->admin );
		$this->as_principal( $this->member );
		$workspace = new PromoterWorkspace();

		$allowed = $workspace->resolve( "promoter:$this->promoter" );
		$this->assertSame( $this->member, $allowed['actor']['id'] );
		$this->assertSame( 'active', $allowed['selection']['state'] );
		$this->assertSame( array(), $allowed['granted_venues'] );

		$denied = $workspace->resolve( "promoter:$this->second_promoter" );
		$this->assertSame( 'denied', $denied['selection']['state'] );
		$this->assertNull( $denied['promoter'] );
		$this->assertSame( array(), $denied['granted_venues'] );
	}

	public function test_restricted_principal_cannot_exceed_administrator_or_owner_capability_ceiling(): void {
		$this->seed_workspace();
		$this->as_principal( $this->admin, array() );
		$this->assertForbidden( TeamCapabilities::authorize( 'ec_revoke_promoter', $this->promoter, $this->admin ) );
		$this->assertForbidden( ( new PromoterAuthorityRepository() )->revoke_organization( $this->promoter, 1, $this->admin ) );
		$this->assertSame( array(), ( new PromoterWorkspace() )->identities()['identities'] );

		$this->as_principal( $this->owner, array() );
		$this->assertForbidden( TeamCapabilities::authorize( self::ACCESS, $this->promoter, $this->owner ) );
		$this->assertForbidden( TeamCapabilities::authorize( self::MANAGE, $this->promoter, $this->owner ) );
		$this->assertForbidden( $this->add( $this->owner, $this->outsider ) );
	}

	public function test_browser_workspace_uses_explicit_current_user_when_principal_differs(): void {
		$this->seed_workspace();
		$this->as_principal( $this->member, array() );
		$browser = ( new PromoterWorkspace( null, null, false ) )->resolve_for_user( $this->owner, "promoter:$this->promoter" );

		$this->assertSame( $this->owner, $browser['actor']['id'] );
		$this->assertSame( 'active', $browser['selection']['state'] );
		$this->assertSame( array(), $browser['granted_venues'] );
	}

	public function test_administrator_typed_venues_preserve_management_without_synthetic_access(): void {
		list( , $second_venue ) = $this->seed_workspace();
		wp_set_current_user( $this->admin );
		$workspace = new PromoterWorkspace();
		$venues    = array_values( array_filter( $workspace->identities()['identities'], static fn( $identity ) => 'venue' === $identity['type'] ) );

		$this->assertSame( array( "venue:$this->venue", "venue:$second_venue" ), array_column( $venues, 'reference' ) );
		foreach ( $venues as $venue ) {
			$this->assertFalse( $venue['is_owner'] );
			$this->assertSame( array( TeamAuthorization::ACTION_MANAGE_MEMBERS ), $venue['permissions'] );
		}
		$this->assertSame( array(), $workspace->resolve( "venue:$this->venue" )['promoter_relationships'] );
	}

	public function test_workspace_members_resolve_only_their_current_organization(): void {
		$this->seed_workspace();
		$workspace = new PromoterWorkspace();

		foreach ( array( $this->owner, $this->member ) as $member_id ) {
			wp_set_current_user( $member_id );
			$result = $workspace->resolve( "promoter:$this->promoter" );
			$this->assertSame( 'active', $result['selection']['state'] );
			$this->assertSame( array(), $result['granted_venues'] );
			$this->assertSame( array( "promoter:$this->promoter" ), array_column( $result['identities'], 'reference' ) );
		}

		wp_set_current_user( $this->outsider );
		$result = $workspace->resolve( "promoter:$this->second_promoter" );
		$this->assertSame( array( "promoter:$this->second_promoter" ), array_column( $result['identities'], 'reference' ) );
		$this->assertSame( array(), $result['granted_venues'] );
		$this->assertSame( 'denied', $workspace->resolve( "promoter:$this->promoter" )['selection']['state'] );
	}

	public function test_workspace_direct_venue_owner_has_empty_legacy_relationships(): void {
		list( $venue_owner ) = $this->seed_workspace();
		$this->assertFalse( user_can( $venue_owner, TeamAuthorization::ACCESS_CAPABILITY ) );
		$result = ( new PromoterWorkspace( null, null, false ) )->resolve_for_user( $venue_owner, "venue:$this->venue" );

		$this->assertSame( 'active', $result['selection']['state'] );
		$this->assertTrue( $result['venue']['is_owner'] );
		$this->assertSame( TeamAuthorization::actions( 'venue' ), $result['venue']['permissions'] );
		$this->assertSame( array(), $result['promoter_relationships'] );
	}

	public function test_workspace_stale_cross_promoter_and_revoked_selections_fail_without_fallback(): void {
		$this->seed_workspace();
		wp_set_current_user( $this->member );
		$workspace = new PromoterWorkspace();
		$this->assertSame( 'denied', $workspace->resolve( "promoter:$this->second_promoter" )['selection']['state'] );
		$this->assertSame( 'stale', $workspace->resolve( 'promoter:999999' )['selection']['state'] );

		$this->assertIsArray( $this->revoke( $this->owner, $this->member, 1 ) );
		$revoked = $workspace->resolve( "promoter:$this->promoter" );
		$this->assertSame( 'stale', $revoked['selection']['state'] );
		$this->assertNull( $revoked['promoter'] );
		$this->assertSame( array(), $revoked['granted_venues'] );
	}

	public function test_workspace_abilities_are_self_scoped_closed_and_rest_visible(): void {
		foreach ( array( 'extrachill/list-managed-workspace-identities', 'extrachill/resolve-managed-workspace-context' ) as $name ) {
			$ability = wp_get_ability( $name );
			$this->assertNotNull( $ability, $name );
			$this->assertFalse( $ability->get_input_schema()['additionalProperties'] );
			$this->assertTrue( $ability->get_meta_item( 'show_in_rest' ) );
			$this->assertTrue( $ability->get_meta_item( 'annotations' )['readonly'] );
			$this->assertClosedSchema( $ability->get_output_schema() );
			$this->assertArrayNotHasKey( 'user_id', $ability->get_input_schema()['properties'] );
		}
		$this->assertSame( array( 'selected_reference' ), wp_get_ability( 'extrachill/resolve-managed-workspace-context' )->get_input_schema()['required'] );
	}

	/** The real table rejects an unknown ORDER BY column, so ordered rows prove the query is valid. */
	public function test_user_membership_read_orders_by_promoter(): void {
		$this->add_team_rows( 'promoter', array( $this->second_promoter, $this->promoter ), array( $this->member, $this->member ) );
		$memberships = ( new PromoterAuthorityRepository() )->list_active_memberships_for_user( $this->member );
		$this->assertSame( array( $this->promoter, $this->second_promoter ), array_column( $memberships, 'promoter_term_id' ) );
	}

	public function test_workspace_repository_reads_fail_explicitly_at_their_hard_bounds(): void {
		$terms = range( 900001, 900001 + PromoterAuthorityRepository::MAX_ORGANIZATIONS );
		$this->add_team_rows( 'promoter', $terms, array_fill( 0, count( $terms ), $this->owner ) );
		$this->assertErrorCode( 'promoter_membership_user_limit_exceeded', ( new PromoterAuthorityRepository() )->list_active_memberships_for_user( $this->owner ) );

		$terms = range( 900001, 900001 + VenueMembershipRepository::MAX_USER_VENUES );
		$this->add_team_rows( 'venue', $terms, array_fill( 0, count( $terms ), $this->owner ) );
		$this->assertErrorCode( 'venue_membership_user_limit_exceeded', ( new VenueMembershipRepository() )->list_active_venue_ids_for_user( $this->owner ) );
	}

	/** Every object in an ability schema rejects undeclared properties. */
	private function assertClosedSchema( array $schema ): void {
		if ( 'array' === ( $schema['type'] ?? '' ) ) {
			$this->assertClosedSchema( $schema['items'] );
			return;
		}
		$this->assertContains( 'object', (array) $schema['type'] );
		$this->assertFalse( $schema['additionalProperties'] );
		foreach ( $schema['properties'] as $property ) {
			if ( in_array( 'object', (array) ( $property['type'] ?? '' ), true ) ) {
				$this->assertClosedSchema( $property );
			}
		}
	}
}
