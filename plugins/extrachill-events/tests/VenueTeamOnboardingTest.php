<?php
/**
 * Venue claim and invitation tests.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChill\Users\Teams\TeamInvitationDeliveryWorker;
use ExtraChill\Users\Teams\TeamMembershipRepository;
use ExtraChill\Users\Teams\TeamOnboardingRepository;
use ExtraChill\Users\Teams\TeamOnboardingService;
use ExtraChillEvents\Core\TeamAuthorization;
use ExtraChillEvents\Core\TeamCapabilities;
use ExtraChillEvents\Core\VenueMembershipRepository;
use ExtraChillEvents\Core\VenueOnboardingAdapter;
use ExtraChillEvents\Tests\Support\GuestListFixtures;

require_once __DIR__ . '/Support/EventsSiteFixtures.php';
require_once __DIR__ . '/Support/GuestListFixtures.php';

/** Covers how people join a venue team: claims, invitations, delivery and the accounts invitations create. */
final class VenueTeamOnboardingTest extends WP_UnitTestCase {
	use GuestListFixtures {
		set_up as set_up_guest_list;
	}

	private const ACCEPTED = TeamOnboardingRepository::INVITE_ACCEPTED;
	private const REJECTED = TeamOnboardingRepository::INVITE_REJECTED;

	/** @var int Site administrator with no venue membership. */
	private int $admin;

	/** @var int Active owner of the first venue. */
	private int $owner;

	/** @var int Existing account that gets invited or claims. */
	private int $invitee;

	/** @var int First venue term ID. */
	private int $venue;

	/** @var int Second venue term ID. */
	private int $other_venue;

	/** @var TeamOnboardingRepository Real venue onboarding storage. */
	private TeamOnboardingRepository $onboarding;

	/** @var TeamOnboardingService Real venue onboarding policy. */
	private TeamOnboardingService $service;

	/** @var array<int,array> Deliveries handed to Action Scheduler. */
	private array $scheduled = array();

	/** @var array<int,array> Emails handed to wp_mail(). */
	private array $mail = array();

	/** @var int Password reset keys requested. */
	private int $reset_keys = 0;

	/** Create the venues and accounts, and record deliveries, mail and reset keys at their edges. */
	public function set_up(): void {
		$this->set_up_guest_list();
		$this->admin       = $this->create_user( 'administrator' );
		$this->owner       = $this->create_user();
		$this->invitee     = $this->create_user( 'subscriber', 'existing@example.com' );
		$this->venue       = $this->create_term( 'venue', 'The Royal American' );
		$this->other_venue = $this->create_term( 'venue', 'Music Farm' );
		$this->onboarding  = new TeamOnboardingRepository( new VenueOnboardingAdapter() );
		$this->service     = new TeamOnboardingService( new VenueOnboardingAdapter() );
		$this->scheduled   = array();
		$this->mail        = array();
		$this->reset_keys  = 0;

		add_filter(
			'pre_as_enqueue_async_action',
			function ( $pre, $hook, $args, $group, $priority, $unique ) {
				if ( TeamInvitationDeliveryWorker::HOOK !== $hook ) {
					return $pre;
				}
				$this->scheduled[] = compact( 'hook', 'args', 'group', 'unique' );
				return 1;
			},
			10,
			6
		);
		add_filter(
			'pre_wp_mail',
			function ( $pre, array $mail ) {
				unset( $pre );
				$this->mail[] = $mail;
				return true;
			},
			10,
			2
		);
		add_action(
			'retrieve_password',
			function (): void {
				++$this->reset_keys;
			}
		);
	}

	/** Make the owner the first venue's active owner. */
	private function own_venue(): void {
		$this->add_team_member( 'venue', $this->venue, $this->owner, true );
	}

	/** Create another venue's active owner. */
	private function own_other_venue(): int {
		$user_id = $this->create_user();
		$this->add_team_member( 'venue', $this->other_venue, $user_id, true );
		return $user_id;
	}

	/** Email binding the way the invitation service derives it. */
	private function email_hash( int $user_id ): string {
		return hash_hmac( 'sha256', strtolower( get_userdata( $user_id )->user_email ), wp_salt( 'auth' ) );
	}

	/** Store an invitation for an existing account. */
	private function create_invitation( int $actor, int $venue, int $user, bool $is_owner, bool $account_created = false ) {
		return $this->onboarding->create_invitation( $actor, $venue, $user, $is_owner, $this->email_hash( $user ), $account_created );
	}

	/** Store an invitation and mint its token, as the delivery worker does. */
	private function create_prepared_invitation( int $actor, int $venue, int $user, bool $is_owner, bool $account_created = false ): array {
		$created = $this->create_invitation( $actor, $venue, $user, $is_owner, $account_created );
		$this->assertNotWPError( $created );
		return $this->onboarding->prepare_delivery( $created['_delivery_id'], HOUR_IN_SECONDS );
	}

	/** Answer the first venue's invitation. */
	private function respond( int $user, array $invite, string $decision, array $changes = array() ) {
		$input = array_merge(
			array(
				'token'    => $invite['_delivery_token'],
				'team'     => $invite['venue_term_id'],
				'is_owner' => $invite['is_owner'],
				'version'  => $invite['version'],
			),
			$changes
		);
		return $this->onboarding->respond_to_invitation( $user, $invite['public_id'], $input['token'], $input['team'], $input['is_owner'], $input['version'], $decision );
	}

	/** Read an account's stored venue relationship. */
	private function membership( int $venue, int $user ) {
		return ( new VenueMembershipRepository() )->get( $venue, $user );
	}

	/** Read one stored invitation row. */
	private function invitation_row( int $venue, int $user ): array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE team_type = 'venue' AND team_id = %d AND user_id = %d", TeamMembershipRepository::invitations_table(), $venue, $user ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Reads stored state.
		$this->assertIsArray( $row );
		return $row;
	}

	/** Move an invitation's expiry into the past. */
	private function expire( array $invite ): void {
		global $wpdb;
		$this->assertSame( 1, $wpdb->update( TeamMembershipRepository::invitations_table(), array( 'expires_at' => '2000-01-01 00:00:00' ), array( 'id' => $invite['id'] ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Seeds stored state.
	}

	/** Deliver one queued invitation from inside the Action Scheduler queue, with nobody signed in. */
	private function deliver( int $index ) {
		wp_set_current_user( 0 );
		$result = null;
		remove_all_actions( 'action_scheduler_run_queue' );
		add_action(
			'action_scheduler_run_queue',
			function () use ( &$result, $index ): void {
				$result = ( new TeamInvitationDeliveryWorker( new VenueOnboardingAdapter() ) )->deliver( $this->scheduled[ $index ]['args'][0] );
			}
		);
		do_action( 'action_scheduler_run_queue', 'Test' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Action Scheduler's own hook.
		return $result;
	}

	/** Whether an account with this email exists. */
	private function account_exists( string $email ): bool {
		return get_user_by( 'email', $email ) instanceof WP_User;
	}

	/** Make Action Scheduler refuse the delivery, optionally changing something first. */
	private function refuse_delivery( ?callable $before = null ): void {
		add_filter(
			'pre_as_enqueue_async_action',
			static function ( $pre, $hook ) use ( $before ) {
				if ( TeamInvitationDeliveryWorker::HOOK === $hook ) {
					$before && $before();
					return 0;
				}
				return $pre;
			},
			20,
			2
		);
	}

	/** Assert a stable error code. */
	private function assert_error( string $code, $result, string $message = '' ): void {
		$this->assertWPError( $result, $message );
		$this->assertSame( $code, $result->get_error_code(), $message );
	}

	/** A venue and a promoter that share a term ID keep separate teams and invitations. */
	public function test_promoter_email_invitation_acceptance_and_team_isolation(): void {
		global $wpdb;
		$this->own_venue();
		$venue_invite = $this->service->invite( $this->owner, $this->venue, 'existing@example.com', false );
		$this->assertIsArray( $venue_invite );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- WordPress no longer creates shared terms, but old sites have them.
		$wpdb->insert(
			$wpdb->term_taxonomy,
			array(
				'term_id'     => $this->venue,
				'taxonomy'    => 'promoter',
				'description' => '',
			)
		);
		clean_term_cache( $this->venue, 'promoter' );
		update_term_meta( $this->venue, '_ec_promoter_status', 'active' );
		update_term_meta(
			$this->venue,
			'_ec_promoter_verification',
			array(
				'version'             => 1,
				'verified_by_user_id' => $this->admin,
			)
		);
		$member = $this->create_staff_user();
		$this->set_staff( $this->owner );
		$this->add_team_member( 'promoter', $this->venue, $this->owner, true );
		$this->add_team_member( 'promoter', $this->venue, $member, false );

		$service = new TeamOnboardingService( new VenueOnboardingAdapter( 'promoter' ) );
		$this->assert_error( 'promoter_authority_forbidden', $service->invite( $member, $this->venue, 'existing@example.com', false ) );
		$invite = $service->invite( $this->owner, $this->venue, 'existing@example.com', false );
		$this->assertIsArray( $invite );
		$this->assertSame( 'promoter', $invite['team_type'] );

		$repository = new TeamOnboardingRepository( new VenueOnboardingAdapter( 'promoter' ) );
		$listed     = $repository->list_invitations( $this->owner, $this->venue );
		$this->assertCount( 1, $listed );
		$prepared = $repository->prepare_delivery( $listed[0]['_delivery_id'], HOUR_IN_SECONDS );
		$this->assertIsArray( $prepared );
		$answer = array( $this->invitee, $prepared['public_id'], $prepared['_delivery_token'], $this->venue, false, $prepared['version'], self::ACCEPTED );
		$this->assert_error( 'invalid_venue_invitation', $this->onboarding->respond_to_invitation( ...$answer ) );
		$this->assertSame( self::ACCEPTED, $service->respond( ...$answer )['status'] );

		$members = new TeamMembershipRepository();
		$this->assertSame( 'active', $members->get( 'promoter', $this->venue, $this->invitee )['status'] );
		$this->assertSame( 'invited', $members->get( 'venue', $this->venue, $this->invitee )['status'] );
		$venue_list = $this->service->list_invitations( $this->owner, $this->venue );
		$this->assertCount( 1, $venue_list );
		$this->assertSame( $venue_invite['public_id'], $venue_list[0]['public_id'] );
		$this->assertSame( 'pending', $venue_list[0]['status'] );
		$this->assert_error( 'team_claims_unsupported', $repository->submit_claim( $this->invitee, $this->venue ) );
	}

	public function test_claim_submission_is_idempotent_and_approval_bootstraps_exact_owner(): void {
		$first     = $this->onboarding->submit_claim( $this->invitee, $this->venue );
		$duplicate = $this->onboarding->submit_claim( $this->invitee, $this->venue );

		$this->assertSame( $first['id'], $duplicate['id'] );
		$this->assertSame( TeamOnboardingRepository::CLAIM_PENDING, $first['status'] );
		$this->assertFalse( user_can( $this->invitee, TeamAuthorization::ACCESS_CAPABILITY ) );
		$this->assertNotWPError( ec_feature_set_tier( 'venue_booking', 'admin' ) );
		$this->assertWPError( TeamCapabilities::authorize( 'ec_access_venue', $this->venue, $this->invitee ) );
		$this->assertWPError( TeamCapabilities::authorize( 'ec_manage_venue_finances', $this->venue, $this->invitee ) );

		$reviewer = $this->create_staff_user();
		$this->assertNotWPError( ec_feature_set_tier( 'venue_booking', 'admin' ) );
		$approved = $this->onboarding->review_claim( $reviewer, $first['id'], TeamOnboardingRepository::CLAIM_APPROVED, 1 );
		$this->assertSame( TeamOnboardingRepository::CLAIM_APPROVED, $approved['status'] );
		$owner = $this->membership( $this->venue, $this->invitee );
		$this->assertSame( TeamAuthorization::STATUS_ACTIVE, $owner['status'] );
		$this->assertTrue( $owner['is_owner'] );

		$this->assertTrue( TeamCapabilities::authorize( 'ec_access_venue', $this->venue, $this->invitee ) );
		$this->assertTrue( TeamCapabilities::authorize( 'ec_manage_venue_finances', $this->venue, $this->invitee ) );
		$this->assertFalse( user_can( $this->invitee, TeamAuthorization::ACCESS_CAPABILITY ) );
		$this->assertWPError( TeamCapabilities::authorize( 'ec_access_venue', $this->other_venue, $this->invitee ) );

		$this->assertSame( $approved, $this->onboarding->review_claim( $reviewer, $first['id'], TeamOnboardingRepository::CLAIM_APPROVED, 1 ) );
	}

	public function test_claim_cancellation_resubmission_and_review_conflicts_are_optimistic(): void {
		$claim     = $this->onboarding->submit_claim( $this->invitee, $this->venue );
		$cancelled = $this->onboarding->cancel_claim( $this->invitee, $claim['id'], 1 );

		$this->assertSame( TeamOnboardingRepository::CLAIM_CANCELLED, $cancelled['status'] );
		$this->assertSame( $cancelled, $this->onboarding->cancel_claim( $this->invitee, $claim['id'], 1 ) );
		$this->assertSame( 3, $this->onboarding->submit_claim( $this->invitee, $this->venue )['version'] );
		$this->assert_error( 'venue_claim_version_conflict', $this->onboarding->review_claim( $this->create_staff_user(), $claim['id'], TeamOnboardingRepository::CLAIM_REJECTED, 1 ) );
	}

	/** Approval lists the venue tools; rejection copy carries nothing new. */
	public function test_claim_decision_email_lists_venue_tools_only_on_approval(): void {
		$adapter  = new VenueOnboardingAdapter();
		$claim    = array(
			'id'               => 1,
			'team_id'          => 987654,
			'claimant_user_id' => $this->invitee,
			'status'           => TeamOnboardingRepository::CLAIM_APPROVED,
		);
		$approved = $adapter->claim_decision_email( $claim, '' );
		$this->assertSame(
			array( 'List and manage your events', 'Booking portal', 'Door check-in', 'Ticketing' ),
			array_column( $approved['sections'], 'heading' )
		);
		foreach ( $approved['sections'] as $section ) {
			$this->assertNotSame( '', $section['text'] );
		}
		$this->assertSame( 'You now manage your venue on Extra Chill. Here is what you can do:', $approved['intro'] );
		$this->assertSame( 'Manage your venue', $approved['cta_label'] );

		$claim['status'] = TeamOnboardingRepository::CLAIM_REJECTED;
		$this->assertSame(
			array(
				'subject'   => 'Your claim on your venue was not approved',
				'intro'     => 'We reviewed your claim on your venue and could not approve it.',
				'cta_url'   => '',
				'cta_label' => '',
				'from_name' => 'Extra Chill Events',
			),
			$adapter->claim_decision_email( $claim, 'No.' )
		);
	}

	/** Claim review keys on review_team_claims, not manage_options, and stores the reason. */
	public function test_claim_review_requires_the_team_claims_capability_and_stores_the_reason(): void {
		$reviewer = $this->create_staff_user();
		$claim    = $this->onboarding->submit_claim( $this->invitee, $this->venue );

		$this->assertTrue( user_can( $this->admin, 'manage_options' ) );
		$this->assert_error( 'venue_action_forbidden', $this->onboarding->review_claim( $this->admin, $claim['id'], TeamOnboardingRepository::CLAIM_REJECTED, $claim['version'], 'No.' ), 'manage_options alone no longer reviews claims.' );
		$this->assert_error( 'venue_action_forbidden', $this->onboarding->list_claims( $this->admin ) );

		$rejected = $this->onboarding->review_claim( $reviewer, $claim['id'], TeamOnboardingRepository::CLAIM_REJECTED, $claim['version'], "  Not the venue's owner.  " );
		$this->assertSame( TeamOnboardingRepository::CLAIM_REJECTED, $rejected['status'] );
		$this->assertSame( "Not the venue's owner.", $rejected['review_reason'] );
		$this->assertSame( "Not the venue's owner.", $this->onboarding->list_claims( $reviewer )[0]['review_reason'] );
		$this->assertNull( $this->membership( $this->venue, $this->invitee ) );

		$resubmitted = $this->onboarding->submit_claim( $this->invitee, $this->venue );
		$this->assertSame( '', $resubmitted['review_reason'], 'A resubmitted claim starts without the old reason.' );
	}

	/** The list and review abilities use the shared permission and accept a reason. */
	public function test_claim_review_abilities_use_the_shared_permission_and_accept_a_reason(): void {
		$review   = wp_get_ability( 'extrachill/review-venue-claim' );
		$list     = wp_get_ability( 'extrachill/list-venue-claims' );
		$reviewer = $this->create_staff_user();
		$claim    = $this->onboarding->submit_claim( $this->invitee, $this->venue );
		$input    = array(
			'claim_id'         => $claim['id'],
			'decision'         => TeamOnboardingRepository::CLAIM_REJECTED,
			'expected_version' => $claim['version'],
			'reason'           => 'Evidence did not match.',
		);

		$this->assertArrayHasKey( 'reason', $review->get_input_schema()['properties'] );
		$this->assertNotContains( 'reason', $review->get_input_schema()['required'] );
		wp_set_current_user( $this->admin );
		$this->assert_error( 'venue_action_forbidden', $review->check_permissions( $input ) );
		$this->assert_error( 'venue_action_forbidden', $list->check_permissions( array() ) );

		wp_set_current_user( $reviewer );
		$this->assertTrue( $review->check_permissions( $input ) );
		$this->assertTrue( $list->check_permissions( array() ) );
		$this->capture_queued_mail();
		$this->assertSame( 'Evidence did not match.', $review->execute( $input )['review_reason'] );
	}

	public function test_claims_and_invitations_are_reciprocally_exclusive_under_the_venue_lock(): void {
		$this->own_venue();
		$claimant = $this->create_user();
		$this->assertSame( TeamOnboardingRepository::INVITE_PENDING, $this->create_invitation( $this->owner, $this->venue, $this->invitee, false )['status'] );
		$this->assert_error( 'venue_claim_invitation_exists', $this->onboarding->submit_claim( $this->invitee, $this->venue ) );

		$this->assertSame( TeamOnboardingRepository::CLAIM_PENDING, $this->onboarding->submit_claim( $claimant, $this->venue )['status'] );
		$this->assert_error( 'venue_invitation_claim_exists', $this->create_invitation( $this->owner, $this->venue, $claimant, false ) );
	}

	public function test_invitation_acceptance_is_single_use_and_exactly_bound(): void {
		$this->own_venue();
		$invite = $this->create_prepared_invitation( $this->admin, $this->venue, $this->invitee, false );

		$this->assertArrayNotHasKey( 'token_hash', $invite );
		$this->assertArrayNotHasKey( 'email_hash', $invite );
		$this->assertArrayNotHasKey( '_email_hash', $this->onboarding->public_invitation( $invite ) );
		$this->assert_error( 'invalid_venue_invitation', $this->respond( $this->invitee, $invite, self::ACCEPTED, array( 'team' => $this->other_venue ) ) );
		$this->assert_error( 'invalid_venue_invitation', $this->respond( $this->invitee, $invite, self::ACCEPTED, array( 'is_owner' => true ) ) );
		$this->assert_error( 'invalid_venue_invitation', $this->respond( $this->create_user(), $invite, self::ACCEPTED ) );
		$this->assertSame( TeamAuthorization::STATUS_INVITED, $this->membership( $this->venue, $this->invitee )['status'] );

		$this->assertSame( self::ACCEPTED, $this->respond( $this->invitee, $invite, self::ACCEPTED )['status'] );
		$this->assertSame( TeamAuthorization::STATUS_ACTIVE, $this->membership( $this->venue, $this->invitee )['status'] );
		$this->assert_error( 'invalid_venue_invitation', $this->respond( $this->invitee, $invite, self::ACCEPTED ) );
	}

	public function test_invitation_acceptance_rechecks_current_account_email_binding(): void {
		global $wpdb;
		$this->own_venue();
		$invite = $this->create_prepared_invitation( $this->owner, $this->venue, $this->invitee, false );

		$wpdb->update( $wpdb->users, array( 'user_email' => 'changed@example.com' ), array( 'ID' => $this->invitee ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Changes the stored address without mailing a notice.
		clean_user_cache( $this->invitee );

		$this->assert_error( 'invalid_venue_invitation', $this->respond( $this->invitee, $invite, self::ACCEPTED ) );
		$this->assertSame( TeamAuthorization::STATUS_INVITED, $this->membership( $this->venue, $this->invitee )['status'] );
	}

	public function test_first_active_invitation_must_bootstrap_an_owner(): void {
		$invite = $this->create_prepared_invitation( $this->admin, $this->venue, $this->invitee, false );

		$this->assert_error( 'venue_membership_owner_required', $this->respond( $this->invitee, $invite, self::ACCEPTED ) );
		$this->assertSame( TeamAuthorization::STATUS_INVITED, $this->membership( $this->venue, $this->invitee )['status'] );
	}

	public function test_resend_rotates_token_and_revoked_inviter_fails_closed(): void {
		$this->own_venue();
		$invite   = $this->create_prepared_invitation( $this->owner, $this->venue, $this->invitee, true );
		$rotated  = $this->onboarding->resend_invitation( $this->owner, $invite['id'], 2 );
		$prepared = $this->onboarding->prepare_delivery( $rotated['_delivery_id'], HOUR_IN_SECONDS );

		$this->assertSame( 3, $rotated['version'] );
		$this->assert_error( 'invalid_venue_invitation', $this->respond( $this->invitee, $invite, self::ACCEPTED, array( 'version' => 4 ) ) );
		$this->set_team_member( 'venue', $this->venue, $this->owner, array( 'status' => 'revoked' ) );
		$this->assert_error( 'venue_invitation_inviter_revoked', $this->respond( $this->invitee, $prepared, self::ACCEPTED ) );
		$this->assertSame( TeamAuthorization::STATUS_INVITED, $this->membership( $this->venue, $this->invitee )['status'] );
	}

	public function test_rejection_cancellation_and_expiry_revoke_membership(): void {
		$invite = $this->create_prepared_invitation( $this->admin, $this->venue, $this->invitee, false );
		$this->assertSame( self::REJECTED, $this->respond( $this->invitee, $invite, self::REJECTED )['status'] );
		$this->assertSame( TeamAuthorization::STATUS_REVOKED, $this->membership( $this->venue, $this->invitee )['status'] );

		$owner     = $this->own_other_venue();
		$second    = $this->create_invitation( $owner, $this->other_venue, $this->create_user(), false );
		$cancelled = $this->onboarding->cancel_invitation( $owner, $second['id'], 1 );
		$this->assertSame( TeamOnboardingRepository::INVITE_CANCELLED, $cancelled['status'] );
		$this->assertSame( TeamAuthorization::STATUS_REVOKED, $this->membership( $this->other_venue, $second['user_id'] )['status'] );
		$this->assertSame( $cancelled, $this->onboarding->cancel_invitation( $owner, $second['id'], 1 ), 'Repeating a cancellation is a no-op.' );

		$late  = $this->create_user();
		$third = $this->create_prepared_invitation( $owner, $this->other_venue, $late, false );
		$this->expire( $third );
		$this->assert_error( 'venue_invitation_expired', $this->respond( $late, $third, self::ACCEPTED ) );
		$this->assertSame( TeamAuthorization::STATUS_REVOKED, $this->membership( $this->other_venue, $late )['status'] );
	}

	public static function terminal_invitation_status_provider(): array {
		return array(
			'cancelled' => array( TeamOnboardingRepository::INVITE_CANCELLED ),
			'rejected'  => array( TeamOnboardingRepository::INVITE_REJECTED ),
			'expired'   => array( TeamOnboardingRepository::INVITE_EXPIRED ),
		);
	}

	/** @dataProvider terminal_invitation_status_provider */
	public function test_terminal_invitation_can_be_reactivated_with_rotated_bindings( string $terminal_status ): void {
		$this->own_venue();
		$first = $this->create_prepared_invitation( $this->owner, $this->venue, $this->invitee, false );

		if ( TeamOnboardingRepository::INVITE_CANCELLED === $terminal_status ) {
			$this->assertNotWPError( $this->onboarding->cancel_invitation( $this->owner, $first['id'], 2 ) );
		} elseif ( self::REJECTED === $terminal_status ) {
			$this->assertNotWPError( $this->respond( $this->invitee, $first, self::REJECTED ) );
		} else {
			$this->expire( $first );
			$this->assert_error( 'venue_invitation_expired', $this->respond( $this->invitee, $first, self::ACCEPTED ) );
		}
		$this->assertSame( $terminal_status, $this->invitation_row( $this->venue, $this->invitee )['status'] );

		$prepared = $this->create_prepared_invitation( $this->owner, $this->venue, $this->invitee, true );
		$this->assertSame( TeamOnboardingRepository::INVITE_PENDING, $prepared['status'] );
		$this->assertSame( TeamAuthorization::STATUS_INVITED, $this->membership( $this->venue, $this->invitee )['status'] );
		$this->assertTrue( $prepared['is_owner'] );
		$this->assertNotSame( $first['public_id'], $prepared['public_id'] );
		$this->assertNotSame( $first['_delivery_id'], $prepared['_delivery_id'] );
		$this->assertNotSame( $first['_delivery_token'], $prepared['_delivery_token'] );
		$this->assert_error( 'invalid_venue_invitation', $this->respond( $this->invitee, $first, self::ACCEPTED, array( 'version' => 5 ) ) );
	}

	public function test_cancelled_invitation_is_not_disclosed_to_another_venue_owner(): void {
		$this->own_venue();
		$stranger = $this->own_other_venue();
		$invite   = $this->create_invitation( $this->owner, $this->venue, $this->invitee, false );

		$this->assert_error( 'venue_action_forbidden', $this->onboarding->cancel_invitation( $stranger, $invite['id'], 1 ) );
		$this->assertSame( TeamOnboardingRepository::INVITE_CANCELLED, $this->onboarding->cancel_invitation( $this->owner, $invite['id'], 1 )['status'] );
		$this->assert_error( 'venue_action_forbidden', $this->onboarding->cancel_invitation( $stranger, $invite['id'], 2 ) );
	}

	public function test_invitation_listing_rechecks_owner_authority_under_the_venue_lock(): void {
		$this->own_venue();
		$this->create_invitation( $this->owner, $this->venue, $this->invitee, false );
		$this->assertCount( 1, $this->onboarding->list_invitations( $this->owner, $this->venue ) );

		$this->before_query( '/^START TRANSACTION$/', fn() => $this->set_team_member( 'venue', $this->venue, $this->owner, array( 'status' => 'revoked' ) ) );
		$this->assert_error( 'venue_action_forbidden', $this->onboarding->list_invitations( $this->owner, $this->venue ) );
	}

	public function test_queue_persists_only_opaque_delivery_id_and_worker_sends_synchronously(): void {
		$this->own_venue();
		$existing = $this->service->invite( $this->owner, $this->venue, 'existing@example.com', false );
		$listed   = $this->service->list_invitations( $this->owner, $this->venue );

		$this->assertFalse( $existing['account_created'] );
		$this->assertTrue( $existing['delivery_queued'] );
		$this->assertSame( get_userdata( $this->invitee )->display_name, $listed[0]['display_name'] );
		$this->assertSame( 'existing@example.com', $listed[0]['email'] );
		$this->assertSame( 0, $this->reset_keys );
		$this->assertSame( array(), $this->mail );
		$this->assertCount( 1, $this->scheduled );
		$scheduled = $this->scheduled[0];
		$this->assertSame( TeamInvitationDeliveryWorker::GROUP, $scheduled['group'] );
		$this->assertTrue( $scheduled['unique'] );
		$this->assertCount( 1, $scheduled['args'] );
		$this->assertMatchesRegularExpression( '/^[0-9a-f-]{36}$/', $scheduled['args'][0] );

		$this->assertNotWPError( $this->deliver( 0 ) );
		$this->assertCount( 1, $this->mail );
		$headers = implode( "\n", (array) $this->mail[0]['headers'] );
		$this->assertSame( array( 'existing@example.com' ), (array) $this->mail[0]['to'] );
		$this->assertStringContainsString( 'From: Extra Chill Events <', $headers );
		$this->assertStringNotContainsStringIgnoringCase( "\ncc:", "\n" . $headers );
		$this->assertStringContainsString( 'Powered by Extra Chill', $this->mail[0]['message'] );
		$this->assertStringNotContainsString( 'Extra Chill Bot', $this->mail[0]['message'] );
		$this->assertStringNotContainsString( 'Chris', $this->mail[0]['message'] );
		$this->assertSame( 0, $this->reset_keys, 'A claimed account needs no password link.' );

		$new = $this->service->invite( $this->admin, $this->other_venue, 'brand-new@example.com', true );
		$this->assertTrue( $new['account_created'] );
		$this->assertTrue( $new['delivery_queued'] );
		$this->assertSame( '1', get_user_meta( $new['user_id'], 'ec_unclaimed', true ) );
		$this->assertSame( 'venue_invitation', get_user_meta( $new['user_id'], 'registration_source', true ) );
		$this->assertSame( 0, $this->reset_keys );
		$this->assertNotWPError( $this->deliver( 1 ) );
		$this->assertSame( 1, $this->reset_keys );
		$this->assertCount( 2, $this->mail );
		$this->assertStringContainsString( '/reset-password?action=reset', $this->mail[1]['message'] );
	}

	public function test_events_staff_can_invite_the_first_venue_owner(): void {
		$invite = $this->service->invite( $this->create_staff_user(), $this->venue, 'existing@example.com', true );

		$this->assertIsArray( $invite );
		$this->assertTrue( $invite['delivery_queued'] );
		$membership = $this->membership( $this->venue, $this->invitee );
		$this->assertTrue( $membership['is_owner'] );
		$this->assertSame( TeamAuthorization::STATUS_INVITED, $membership['status'] );
	}

	public function test_account_creation_requires_fresh_membership_authority_but_not_booking_rollout(): void {
		$this->own_venue();
		$this->assertNotWPError( ec_feature_set_tier( 'venue_booking', 'admin' ) );

		$this->assertTrue( $this->service->invite( $this->owner, $this->venue, 'authorized-new@example.com', false )['account_created'] );
		$this->assertTrue( $this->account_exists( 'authorized-new@example.com' ) );
		$this->assertTrue( ( new TeamAuthorization() )->can( $this->owner, 'venue', $this->venue, TeamAuthorization::ACTION_ACCESS_VENUE ) );

		$this->assert_error( 'venue_action_forbidden', $this->service->invite( $this->invitee, $this->venue, 'unauthorized-new@example.com', false ) );
		$this->assertFalse( $this->account_exists( 'unauthorized-new@example.com' ) );
	}

	public function test_failed_existing_unclaimed_invitation_preserves_prior_reset_handoff(): void {
		$this->own_venue();
		update_user_meta( $this->invitee, 'ec_unclaimed', '1' );
		$this->fail_query( '/^INSERT INTO `?\w*ec_team_invitations/' );

		$this->assert_error( 'venue_invitation_create_failed', $this->service->invite( $this->owner, $this->venue, 'existing@example.com', false ) );
		$this->assertSame( 0, $this->reset_keys );
		$this->assertSame( array(), $this->scheduled );
		$this->assertTrue( $this->account_exists( 'existing@example.com' ) );
		$this->assertNull( $this->membership( $this->venue, $this->invitee ), 'The invited membership is rolled back.' );
	}

	public function test_reset_key_is_deferred_until_persisted_worker_delivery(): void {
		$this->own_venue();
		add_filter( 'allow_password_reset', '__return_false' );

		$result = $this->service->invite( $this->owner, $this->venue, 'reset-failure@example.com', false );
		$this->assertNotWPError( $result );
		$this->assertSame( 0, $this->reset_keys );

		$this->assert_error( 'venue_invitation_reset_key_failed', $this->deliver( 0 ) );
		$this->assertSame( 1, $this->reset_keys );
		$this->assertTrue( $this->account_exists( 'reset-failure@example.com' ) );
		$this->assertSame( array(), $this->mail );
		$invitation = $this->invitation_row( $this->venue, $result['user_id'] );
		$this->assertSame( TeamOnboardingRepository::DELIVERY_FAILED, $invitation['delivery_status'] );
		$this->assertSame( str_repeat( '0', 64 ), $invitation['token_hash'] );
	}

	public function test_authority_race_and_invitation_write_failure_compensate_new_accounts(): void {
		$this->own_venue();
		$this->before_query( '/^START TRANSACTION$/', fn() => $this->set_team_member( 'venue', $this->venue, $this->owner, array( 'status' => 'revoked' ) ) );
		$this->assert_error( 'venue_action_forbidden', $this->service->invite( $this->owner, $this->venue, 'authority-race@example.com', false ) );
		$this->assertFalse( $this->account_exists( 'authority-race@example.com' ) );

		$this->set_team_member( 'venue', $this->venue, $this->owner, array( 'status' => 'active' ) );
		$this->fail_query( '/^INSERT INTO `?\w*ec_team_invitations/' );
		$this->assert_error( 'venue_invitation_create_failed', $this->service->invite( $this->owner, $this->venue, 'write-failure@example.com', false ) );
		$this->assertFalse( $this->account_exists( 'write-failure@example.com' ) );
	}

	public function test_compensation_locks_and_preserves_concurrently_adopted_account(): void {
		$this->own_venue();
		$this->refuse_delivery();
		$this->before_query(
			'/^SELECT ID FROM \w+ WHERE ID = \d+ FOR UPDATE$/',
			fn() => $this->add_team_member( 'venue', $this->other_venue, get_user_by( 'email', 'adopted-race@example.com' )->ID, false )
		);

		$this->assert_error( 'venue_invitation_delivery_failed', $this->service->invite( $this->owner, $this->venue, 'adopted-race@example.com', false ) );
		$account = get_user_by( 'email', 'adopted-race@example.com' );
		$this->assertInstanceOf( WP_User::class, $account );
		$this->assertSame( TeamAuthorization::STATUS_ACTIVE, $this->membership( $this->other_venue, $account->ID )['status'] );
	}

	public function test_schedule_failure_cancels_state_and_compensates_provenanced_account(): void {
		$this->own_venue();
		$user_id = 0;
		$this->refuse_delivery(
			static function () use ( &$user_id ): void {
				$user_id = get_user_by( 'email', 'delivery-failure@example.com' )->ID;
			}
		);

		$this->assert_error( 'venue_invitation_delivery_failed', $this->service->invite( $this->owner, $this->venue, 'delivery-failure@example.com', false ) );
		$this->assertFalse( $this->account_exists( 'delivery-failure@example.com' ) );
		$invitation = $this->invitation_row( $this->venue, $user_id );
		$this->assertSame( TeamOnboardingRepository::INVITE_CANCELLED, $invitation['status'] );
		$this->assertSame( '1', $invitation['account_created'] );
		$this->assertSame( TeamAuthorization::STATUS_REVOKED, $this->membership( $this->venue, $user_id )['status'] );
	}

	public function test_provenance_failure_cancels_invitation_and_rolls_back_created_account(): void {
		$this->own_venue();
		$user_id = 0;
		add_filter(
			'update_user_metadata',
			static function ( $check, $object_id, $key ) use ( &$user_id ) {
				if ( 'ec_team_invitation_account' !== $key ) {
					return $check;
				}
				$user_id = (int) $object_id;
				return false;
			},
			10,
			3
		);

		$this->assert_error( 'venue_invitation_provenance_failed', $this->service->invite( $this->owner, $this->venue, 'provenance-failure@example.com', false ) );
		$this->assertFalse( $this->account_exists( 'provenance-failure@example.com' ) );
		$this->assertSame( TeamOnboardingRepository::INVITE_CANCELLED, $this->invitation_row( $this->venue, $user_id )['status'] );
		$this->assertSame( array(), $this->scheduled );
	}

	public function test_terminal_cleanup_deletes_only_unused_provenanced_accounts(): void {
		$this->own_venue();
		$created = $this->service->invite( $this->owner, $this->venue, 'cancel-created@example.com', false );
		$this->assertTrue( $this->account_exists( 'cancel-created@example.com' ) );
		$this->assertSame( TeamOnboardingRepository::INVITE_CANCELLED, $this->service->cancel_invitation( $this->owner, $created['id'], 1 )['status'] );
		$this->assertFalse( $this->account_exists( 'cancel-created@example.com' ) );

		$existing = $this->service->invite( $this->owner, $this->venue, 'existing@example.com', false );
		$this->assertSame( TeamOnboardingRepository::INVITE_CANCELLED, $this->service->cancel_invitation( $this->owner, $existing['id'], 1 )['status'] );
		$this->assertTrue( $this->account_exists( 'existing@example.com' ) );
	}

	public function test_claimed_or_shared_provenanced_accounts_are_preserved_on_terminal_transition(): void {
		$this->own_venue();
		$other_owner = $this->own_other_venue();
		$claimed     = $this->service->invite( $this->owner, $this->venue, 'claimed-before-cancel@example.com', false );
		delete_user_meta( $claimed['user_id'], 'ec_unclaimed' );
		$this->assertSame( TeamOnboardingRepository::INVITE_CANCELLED, $this->service->cancel_invitation( $this->owner, $claimed['id'], 1 )['status'] );
		$this->assertTrue( $this->account_exists( 'claimed-before-cancel@example.com' ) );

		$shared = $this->service->invite( $other_owner, $this->other_venue, 'shared-before-reject@example.com', false );
		$this->assertSame( $this->other_venue, $shared['venue_term_id'] );
		$this->add_team_member( 'venue', $this->venue, $shared['user_id'], false );
		$this->assertSame( TeamOnboardingRepository::INVITE_CANCELLED, $this->service->cancel_invitation( $other_owner, $shared['id'], 1 )['status'] );
		$this->assertTrue( $this->account_exists( 'shared-before-reject@example.com' ) );
	}

	public function test_rejection_and_expiry_cleanup_created_account_provenance(): void {
		$this->own_venue();
		$prepared = array();
		foreach ( array( 'reject-created@example.com', 'expire-created@example.com' ) as $index => $email ) {
			$this->assertTrue( $this->service->invite( $this->owner, $this->venue, $email, false )['account_created'] );
			$prepared[] = $this->onboarding->prepare_delivery( $this->scheduled[ $index ]['args'][0], HOUR_IN_SECONDS );
		}
		$respond = fn( array $invite, string $decision ) => $this->service->respond( $invite['user_id'], $invite['public_id'], $invite['_delivery_token'], $this->venue, false, $invite['version'], $decision );

		$this->assertSame( self::REJECTED, $respond( $prepared[0], self::REJECTED )['status'] );
		$this->assertFalse( $this->account_exists( 'reject-created@example.com' ) );

		$this->expire( $prepared[1] );
		$this->assert_error( 'venue_invitation_expired', $respond( $prepared[1], self::ACCEPTED ) );
		$this->assertFalse( $this->account_exists( 'expire-created@example.com' ) );
	}
}
