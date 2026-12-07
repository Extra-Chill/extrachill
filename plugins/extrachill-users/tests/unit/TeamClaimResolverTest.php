<?php
/**
 * Claims whose anchor resolves to a different team on approval.
 *
 * @package ExtraChill\Users
 */

use ExtraChill\Users\Teams\TeamClaimResolver;
use ExtraChill\Users\Teams\TeamMembershipRepository;
use ExtraChill\Users\Teams\TeamOnboardingAdapter;
use ExtraChill\Users\Teams\TeamOnboardingRepository;

/** The repository keeps the claim lifecycle and hands membership effects to the resolver. */
class Test_Team_Claim_Resolver extends WP_UnitTestCase {
	// phpcs:disable Squiz.Commenting.FunctionComment.Missing

	private const TEAM_ID = 808080;

	/** A claim-only anchor that is not a stored membership team type. */
	private const TYPE = 'events_artist';

	private $adapter;
	private $repository;
	private $admin;

	protected function setUp(): void {
		parent::setUp();
		extrachill_users_install_teams_table();
		$this->adapter    = new class( self::TYPE ) implements TeamOnboardingAdapter, TeamClaimResolver {
			public $members  = array();
			public $approved = array();
			public $approval = true;
			private $type;
			public function __construct( string $type ) {
				$this->type = $type;
			}
			public function team_type(): string {
				return $this->type;
			}
			public function operations(): array {
				return array( 'claims' );
			}
			public function check_team( int $team_id, bool $lock ) {
				return $team_id > 0 ? true : new WP_Error( 'fake_team_missing', 'Missing.' );
			}
			public function authorize( int $actor_user_id, int $team_id ) {
				return new WP_Error( 'fake_forbidden', 'Forbidden.' );
			}
			public function authorize_locked( int $actor_user_id, int $team_id, array $members ) {
				return new WP_Error( 'fake_forbidden', 'Forbidden.' );
			}
			public function error_code( string $code ): string {
				return str_replace( 'team', 'resolved', $code );
			}
			public function public_record( array $record ): array {
				return $record;
			}
			public function accepted_url( int $team_id, bool $accepted ): string {
				return '';
			}
			public function registration_source(): string {
				return 'fake_claim';
			}
			public function invitation_email( array $invitation, string $token ) {
				return new WP_Error( 'fake_no_invitations', 'No invitations.' );
			}
			public function claim_members( int $team_id ) {
				return $this->members;
			}
			public function approve_claim( array $claim, int $actor_user_id ) {
				$this->approved[] = array( $claim['id'], $actor_user_id );
				return $this->approval;
			}
		};
		$this->repository = new TeamOnboardingRepository( $this->adapter );
		$this->admin      = self::factory()->user->create( array( 'role' => 'administrator' ) );
		// Claim review keys on review_team_claims, not manage_options (extrachill#2291).
		get_userdata( $this->admin )->add_cap( 'review_team_claims' );
	}

	protected function tearDown(): void {
		global $wpdb;
		// The repository commits its transitions, so the test rollback cannot remove these rows.
		$wpdb->delete( TeamMembershipRepository::claims_table(), array( 'team_type' => self::TYPE ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Remove committed fixture rows.
		parent::tearDown();
	}

	public function test_resolver_members_block_a_claim_from_an_existing_member(): void {
		$member                 = self::factory()->user->create();
		$this->adapter->members = array( array( 'user_id' => $member ) );

		$result = $this->repository->submit_claim( $member, self::TEAM_ID );

		$this->assertWPError( $result );
		$this->assertSame( 'resolved_claim_membership_exists', $result->get_error_code() );
	}

	public function test_approval_delegates_to_the_resolver_and_grants_no_default_membership(): void {
		$claimant = self::factory()->user->create();
		$claim    = $this->repository->submit_claim( $claimant, self::TEAM_ID );
		$this->assertIsArray( $claim, is_wp_error( $claim ) ? $claim->get_error_code() : '' );

		$approved = $this->repository->review_claim( $this->admin, $claim['id'], TeamOnboardingRepository::CLAIM_APPROVED, $claim['version'] );

		$this->assertIsArray( $approved, is_wp_error( $approved ) ? $approved->get_error_code() : '' );
		$this->assertSame( TeamOnboardingRepository::CLAIM_APPROVED, $approved['status'] );
		$this->assertSame( array( array( $claim['id'], $this->admin ) ), $this->adapter->approved );
		global $wpdb;
		$rows = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . TeamMembershipRepository::table() . ' WHERE team_type = %s', self::TYPE ) ); // phpcs:ignore WordPress.DB -- Fixed private table.
		$this->assertSame( 0, $rows, 'A resolver-backed claim must not write a membership row for its anchor type.' );
	}

	public function test_resolver_failure_rolls_the_review_back_to_pending(): void {
		$claimant                = self::factory()->user->create();
		$claim                   = $this->repository->submit_claim( $claimant, self::TEAM_ID );
		$this->adapter->approval = new WP_Error( 'resolved_claim_conflict', 'Bound elsewhere.' );

		$result = $this->repository->review_claim( $this->admin, $claim['id'], TeamOnboardingRepository::CLAIM_APPROVED, $claim['version'] );

		$this->assertSame( 'resolved_claim_conflict', $result->get_error_code() );
		$current = $this->repository->get_claim( $this->admin, $claim['id'] );
		$this->assertSame( TeamOnboardingRepository::CLAIM_PENDING, $current['status'] );
		$this->assertSame( $claim['version'], $current['version'] );
	}

	public function test_rejection_never_calls_the_resolver(): void {
		$claimant = self::factory()->user->create();
		$claim    = $this->repository->submit_claim( $claimant, self::TEAM_ID );

		$rejected = $this->repository->review_claim( $this->admin, $claim['id'], TeamOnboardingRepository::CLAIM_REJECTED, $claim['version'] );

		$this->assertSame( TeamOnboardingRepository::CLAIM_REJECTED, $rejected['status'] );
		$this->assertSame( array(), $this->adapter->approved );
	}

	public function test_get_claim_is_limited_to_the_claimant_and_reviewers(): void {
		$claimant = self::factory()->user->create();
		$stranger = self::factory()->user->create();
		$claim    = $this->repository->submit_claim( $claimant, self::TEAM_ID );

		$this->assertSame( $claim['id'], $this->repository->get_claim( $claimant, $claim['id'] )['id'] );
		$this->assertSame( $claim['id'], $this->repository->get_claim( $this->admin, $claim['id'] )['id'] );
		$this->assertSame( 'resolved_action_forbidden', $this->repository->get_claim( $stranger, $claim['id'] )->get_error_code() );
		$this->assertSame( 'resolved_claim_not_found', $this->repository->get_claim( $this->admin, 999999999 )->get_error_code() );
	}
}
