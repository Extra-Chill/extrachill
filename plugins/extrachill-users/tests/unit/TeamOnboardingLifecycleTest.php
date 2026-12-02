<?php
/**
 * Generic team onboarding lifecycle driven through a fake adapter.
 *
 * @package ExtraChill\Users
 */

use ExtraChill\Users\Teams\TeamInvitationDeliveryWorker;
use ExtraChill\Users\Teams\TeamMembershipRepository;
use ExtraChill\Users\Teams\TeamOnboardingAdapter;
use ExtraChill\Users\Teams\TeamOnboardingAdapters;
use ExtraChill\Users\Teams\TeamOnboardingRepository;
use ExtraChill\Users\Teams\TeamOnboardingService;

require_once dirname( __DIR__ ) . '/support/fixtures.php';

/** Prove the users-layer lifecycle needs nothing from a team-owning plugin but its adapter. */
class Test_Team_Onboarding_Lifecycle extends WP_UnitTestCase {
	// phpcs:disable Squiz.Commenting.FunctionComment.Missing

	private const TEAM_ID = 909090;

	/** Team type the fake adapter stands in for; it must be a stored team type. */
	private const TYPE = 'artist';

	private $adapter;
	private $repository;
	private $owner;
	private $service;
	private $mail = array();
	private $displaced_mail;

	public static function wpSetUpBeforeClass( $factory ): void {
		ec_users_tests_ensure_site( (int) ec_get_blog_id( 'community' ) );
	}

	protected function setUp(): void {
		parent::setUp();
		extrachill_users_install_teams_table();
		$this->adapter    = new class( self::TYPE ) implements TeamOnboardingAdapter {
			public $locks = array();
			private $type;
			public function __construct( string $type ) {
				$this->type = $type;
			}
			public function team_type(): string {
				return $this->type;
			}
			public function operations(): array {
				return array( 'invitations', 'claims' );
			}
			public function check_team( int $team_id, bool $lock ) {
				$this->locks[] = array( $team_id, $lock );
				return $team_id > 0 ? true : new WP_Error( 'fake_team_missing', 'Missing.' );
			}
			public function authorize( int $actor_user_id, int $team_id ) {
				return true;
			}
			public function authorize_locked( int $actor_user_id, int $team_id, array $members ) {
				foreach ( $members as $member ) {
					if ( (int) $member['user_id'] === $actor_user_id && 'active' === $member['status'] && $member['is_owner'] ) {
						return true;
					}
				}
				return new WP_Error( 'fake_forbidden', 'Forbidden.' );
			}
			public function error_code( string $code ): string {
				return str_replace( 'team', 'fake', $code );
			}
			public function public_record( array $record ): array {
				return $record;
			}
			public function accepted_url( int $team_id, bool $accepted ): string {
				return '';
			}
			public function registration_source(): string {
				return 'fake_invitation';
			}
			public function invitation_email( array $invitation, string $token ) {
				return array(
					'subject'      => 'Join',
					'intro'        => 'Join the fake team.',
					'accept_label' => 'Accept',
					'from_name'    => 'Fake',
					'accept_url'   => 'https://example.test/accept?token=' . $token,
				);
			}
		};
		$this->repository = new TeamOnboardingRepository( $this->adapter );
		$this->owner      = self::factory()->user->create();
		$memberships      = new TeamMembershipRepository();
		$memberships->insert( self::TYPE, $memberships->new_row( self::TYPE, self::TEAM_ID, $this->owner, true, $this->owner ) );
		$this->service        = new TeamOnboardingService( $this->adapter, $this->repository );
		$this->displaced_mail = ec_users_tests_swap_ability(
			'datamachine/send-email',
			array(
				'label'               => 'Test mail',
				'description'         => 'Captures outgoing notification emails.',
				'category'            => 'extrachill-users',
				'input_schema'        => array( 'type' => 'object' ),
				'output_schema'       => array( 'type' => 'object' ),
				'permission_callback' => '__return_true',
				'execute_callback'    => function ( $input ) {
					$this->mail[] = $input;
					return array( 'success' => true );
				},
			)
		);
		add_filter( 'pre_wp_mail', array( $this, 'capture_fallback_mail' ), 10, 2 );
	}

	protected function tearDown(): void {
		global $wpdb;
		// The repository commits its transitions, so the test rollback cannot remove these rows.
		foreach ( array( TeamMembershipRepository::invitations_table(), TeamMembershipRepository::claims_table(), TeamMembershipRepository::table() ) as $table ) {
			$wpdb->delete( $table, array( 'team_type' => self::TYPE, 'team_id' => self::TEAM_ID ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Remove committed fixture rows.
		}

		remove_filter( 'pre_wp_mail', array( $this, 'capture_fallback_mail' ), 10 );
		ec_users_tests_restore_ability( 'datamachine/send-email', $this->displaced_mail );
		parent::tearDown();
	}

	public function capture_fallback_mail( $pre, array $input ): bool {
		$this->mail[] = $input;
		return true;
	}

	public function test_invited_account_provisioning_does_not_announce_a_signup(): void {
		$registrations = did_action( 'extrachill_new_user_registered' );
		$intercept     = static fn( $pre, $hook ) => TeamInvitationDeliveryWorker::HOOK === $hook ? 1 : $pre;
		add_filter( 'pre_as_enqueue_async_action', $intercept, 10, 2 );
		try {
			$invitation = $this->service->invite( $this->owner, self::TEAM_ID, 'provisioned-invitee@example.org', false );
		} finally {
			remove_filter( 'pre_as_enqueue_async_action', $intercept, 10 );
		}

		$this->assertIsArray( $invitation, is_wp_error( $invitation ) ? $invitation->get_error_code() : '' );
		$this->assertTrue( $invitation['account_created'] );
		$this->assertSame( TeamOnboardingRepository::INVITE_PENDING, $invitation['status'] );
		$this->assertSame( '1', get_user_meta( $invitation['user_id'], 'ec_unclaimed', true ) );
		$this->assertSame( 'fake_invitation', get_user_meta( $invitation['user_id'], 'registration_source', true ) );
		$this->assertSame( $registrations, did_action( 'extrachill_new_user_registered' ) );
		$this->assertSame( array(), $this->mail );
	}

	public function test_welcome_email_waits_until_the_account_is_claimed(): void {
		$user_id = self::factory()->user->create( array( 'user_registered' => gmdate( 'Y-m-d H:i:s', time() - 2 * HOUR_IN_SECONDS ) ) );
		update_user_meta( $user_id, 'ec_unclaimed', '1' );
		update_user_meta( $user_id, 'onboarding_completed', '0' );
		update_user_meta( $user_id, 'welcome_email_sent', '0' );

		$this->assertNotContains( $user_id, array_map( 'intval', wp_list_pluck( extrachill_welcome_email_fallback_candidates(), 'ID' ) ) );
		$this->assertFalse( extrachill_users_ability_send_welcome_email( array( 'user_id' => $user_id, 'email_type' => 'onboarding_complete' ) ) );
		$this->assertSame( '0', get_user_meta( $user_id, 'welcome_email_sent', true ) );
		$this->assertSame( array(), $this->mail );

		delete_user_meta( $user_id, 'ec_unclaimed' );
		$this->assertContains( $user_id, array_map( 'intval', wp_list_pluck( extrachill_welcome_email_fallback_candidates(), 'ID' ) ) );
		$this->assertTrue( extrachill_users_ability_send_welcome_email( array( 'user_id' => $user_id, 'email_type' => 'onboarding_complete' ) ) );
		$this->assertCount( 1, $this->mail );
	}

	public function test_claimed_signup_still_notifies_admin(): void {
		$user_id = wp_get_ability( 'extrachill/create-user' )->execute(
			array(
				'username'            => 'signup-notification-test',
				'password'            => wp_generate_password(),
				'email'               => 'signup-notification@example.org',
				'registration_source' => 'web',
				'registration_method' => 'standard',
			)
		);

		$this->assertIsInt( $user_id );
		$this->assertCount( 1, $this->mail );
		$this->assertSame( get_option( 'admin_email' ), $this->mail[0]['to'] );
		$this->assertSame( 'New User Registration Notification', $this->mail[0]['subject'] );
		$this->assertStringContainsString( 'web (standard)', $this->mail[0]['context']['body_html'] );
	}

	private function email_hash( int $user_id ): string {
		return hash_hmac( 'sha256', strtolower( get_userdata( $user_id )->user_email ), wp_salt( 'auth' ) );
	}

	private function invite( int $user_id ): array {
		$invitation = $this->repository->create_invitation( $this->owner, self::TEAM_ID, $user_id, false, $this->email_hash( $user_id ) );
		$this->assertIsArray( $invitation, is_wp_error( $invitation ) ? $invitation->get_error_code() : '' );
		return $invitation;
	}

	public function test_invite_then_accept_activates_membership(): void {
		$invitee    = self::factory()->user->create();
		$invitation = $this->invite( $invitee );
		$this->assertSame( TeamOnboardingRepository::INVITE_PENDING, $invitation['status'] );
		$this->assertSame( array( self::TEAM_ID, true ), end( $this->adapter->locks ) );

		$prepared = $this->repository->prepare_delivery( $invitation['_delivery_id'], 3600 );
		$this->assertIsArray( $prepared );
		$accepted = $this->service->respond( $invitee, $prepared['public_id'], $prepared['_delivery_token'], self::TEAM_ID, false, (int) $prepared['version'], TeamOnboardingRepository::INVITE_ACCEPTED );
		$this->assertIsArray( $accepted, is_wp_error( $accepted ) ? $accepted->get_error_code() : '' );
		$this->assertSame( TeamOnboardingRepository::INVITE_ACCEPTED, $accepted['status'] );

		$membership = ( new TeamMembershipRepository() )->get( self::TYPE, self::TEAM_ID, $invitee );
		$this->assertSame( 'active', $membership['status'] );
		$this->assertFalse( $membership['is_owner'] );

		foreach ( array( '_token_hash', '_email_hash', '_delivery_id', '_delivery_token', '_account_created' ) as $secret ) {
			$this->assertArrayNotHasKey( $secret, $accepted );
		}
		$this->assertCount( 1, $this->mail );
		$this->assertSame( get_userdata( $this->owner )->user_email, $this->mail[0]['to'] );
		$this->assertSame( 'Team invitation accepted', $this->mail[0]['subject'] );
		$this->assertStringContainsString( self::TYPE . ' team (#' . self::TEAM_ID . ')', $this->mail[0]['context']['body_html'] );
		$this->assertStringNotContainsString( $prepared['_delivery_token'], $this->mail[0]['context']['body_html'] );

		$replayed = $this->service->respond( $invitee, $prepared['public_id'], $prepared['_delivery_token'], self::TEAM_ID, false, (int) $prepared['version'], TeamOnboardingRepository::INVITE_ACCEPTED );
		$this->assertWPError( $replayed );
		$this->assertCount( 1, $this->mail );
	}

	public function test_accept_notifies_admin_when_inviter_has_no_email(): void {
		$invitee    = self::factory()->user->create();
		$invitation = $this->invite( $invitee );
		$prepared   = $this->repository->prepare_delivery( $invitation['_delivery_id'], 3600 );
		$this->assertIsArray( $prepared );
		add_filter( 'send_email_change_email', '__return_false' );
		wp_update_user(
			array(
				'ID'         => $this->owner,
				'user_email' => '',
			)
		);
		remove_filter( 'send_email_change_email', '__return_false' );

		$accepted = $this->service->respond( $invitee, $prepared['public_id'], $prepared['_delivery_token'], self::TEAM_ID, false, (int) $prepared['version'], TeamOnboardingRepository::INVITE_ACCEPTED );
		$this->assertIsArray( $accepted );
		$this->assertSame( TeamOnboardingRepository::INVITE_ACCEPTED, $accepted['status'] );
		$this->assertCount( 1, $this->mail );
		$this->assertSame( get_option( 'admin_email' ), $this->mail[0]['to'] );
	}

	public function test_declining_does_not_send_acceptance_email(): void {
		$invitee    = self::factory()->user->create();
		$invitation = $this->invite( $invitee );
		$prepared   = $this->repository->prepare_delivery( $invitation['_delivery_id'], 3600 );
		$this->assertIsArray( $prepared );

		$declined = $this->service->respond( $invitee, $prepared['public_id'], $prepared['_delivery_token'], self::TEAM_ID, false, (int) $prepared['version'], TeamOnboardingRepository::INVITE_REJECTED );
		$this->assertIsArray( $declined );
		$this->assertSame( TeamOnboardingRepository::INVITE_REJECTED, $declined['status'] );
		$this->assertSame( array(), $this->mail );
	}

	public function test_cancel_revokes_the_invited_membership(): void {
		$invitee    = self::factory()->user->create();
		$invitation = $this->invite( $invitee );
		$cancelled  = $this->service->cancel_invitation( $this->owner, (int) $invitation['id'], (int) $invitation['version'] );
		$this->assertIsArray( $cancelled, is_wp_error( $cancelled ) ? $cancelled->get_error_code() : '' );
		$this->assertSame( TeamOnboardingRepository::INVITE_CANCELLED, $cancelled['status'] );
		$this->assertSame( 'revoked', ( new TeamMembershipRepository() )->get( self::TYPE, self::TEAM_ID, $invitee )['status'] );
		$this->assertSame( array(), $this->mail );
	}

	public function test_claims_and_invitations_exclude_each_other_with_adapter_error_codes(): void {
		$invited = self::factory()->user->create();
		$this->invite( $invited );
		$this->assertSame( 'fake_claim_invitation_exists', $this->repository->submit_claim( $invited, self::TEAM_ID )->get_error_code() );

		$claimant = self::factory()->user->create();
		$claim    = $this->repository->submit_claim( $claimant, self::TEAM_ID );
		$this->assertIsArray( $claim );
		$blocked = $this->repository->create_invitation( $this->owner, self::TEAM_ID, $claimant, false, $this->email_hash( $claimant ) );
		$this->assertSame( 'fake_invitation_claim_exists', $blocked->get_error_code() );
	}

	public function test_registry_returns_only_adapters_matching_their_key(): void {
		$adapter  = $this->adapter;
		$register = static function ( array $adapters ) use ( $adapter ): array {
			$adapters[ self::TYPE ] = $adapter;
			$adapters['mismatch']   = $adapter;
			$adapters['junk']       = new stdClass();
			return $adapters;
		};
		add_filter( 'extrachill_users_team_onboarding_adapters', $register, 99 );
		try {
			$this->assertSame( $adapter, TeamOnboardingAdapters::get( self::TYPE ) );
			$this->assertNull( TeamOnboardingAdapters::get( 'mismatch' ) );
			$this->assertNull( TeamOnboardingAdapters::get( 'junk' ) );
		} finally {
			remove_filter( 'extrachill_users_team_onboarding_adapters', $register, 99 );
		}
	}
}
