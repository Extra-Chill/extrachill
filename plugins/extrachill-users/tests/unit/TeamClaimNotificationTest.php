<?php
/**
 * Team claim notifications: review-queue alert, decision emails, pending-action apply.
 *
 * @package ExtraChill\Users
 */

namespace DataMachine\Engine\AI\Actions {
	// Same doubles (and shapes) as ArtistAccessApprovalTest, whichever file loads first.
	if ( ! class_exists( PendingActionAuthorizationReceipt::class ) ) {
		class PendingActionAuthorizationReceipt {
			public static $calls = array();
			public static function consume( ...$args ) {
				self::$calls[] = $args;
				return ! empty( $args[0]['valid'] ) ? true : new \WP_Error( 'invalid_receipt', 'Invalid receipt.' );
			}
		}
	}
	if ( ! class_exists( PendingActionHelper::class ) ) {
		class PendingActionHelper {
			public static $args;
			public static $fail = false;
			public static function stage( array $args ): array {
				self::$args = $args;
				return self::$fail ? array( 'staged' => false ) : array( 'staged' => true, 'action_id' => 'act_test' );
			}
		}
	}
	if ( ! class_exists( SignPendingActionResolutionAbility::class ) ) {
		class SignPendingActionResolutionAbility {
			public static $input;
			public static function execute( array $input ): array {
				self::$input = $input;
				return array( 'success' => true, 'approve_url' => 'https://example.org/approve', 'reject_url' => 'https://example.org/reject' );
			}
		}
	}
}

namespace {
	use DataMachine\Engine\AI\Actions\PendingActionAuthorizationReceipt;
	use DataMachine\Engine\AI\Actions\PendingActionHelper;
	use ExtraChill\Users\Teams\TeamClaimNotifier;
	use ExtraChill\Users\Teams\TeamMembershipRepository;
	use ExtraChill\Users\Teams\TeamOnboardingAdapter;
	use ExtraChill\Users\Teams\TeamOnboardingRepository;
	use ExtraChill\Users\Teams\TeamOnboardingService;

	require_once dirname( __DIR__ ) . '/support/fixtures.php';

	if ( ! function_exists( 'ec_send_email_queued' ) ) {
		// extrachill-network is not loaded: route through the same ability seam it uses.
		function ec_send_email_queued( array $args ) {
			$ability = wp_get_ability( 'datamachine/send-email-queued' );
			return $ability ? $ability->execute( $args ) : array( 'success' => false );
		}
	}

	/** One notification mechanism for every claim-capable team type. */
	class Test_Team_Claim_Notification extends WP_UnitTestCase {
		// phpcs:disable Squiz.Commenting.FunctionComment.Missing

		private const TEAM_ID = 919191;
		private const TYPE    = 'artist';

		private $adapter;
		private $service;
		private $admin;
		private $claimant;
		private $mail = array();
		private $displaced_mail;
		private $recipient;
		private $registry;

		public static function wpSetUpBeforeClass( $factory ): void {
			ec_users_tests_ensure_site( (int) ec_get_blog_id( 'community' ) );
		}

		protected function setUp(): void {
			parent::setUp();
			extrachill_users_install_teams_table();
			wp_set_current_user( 0 );
			$this->adapter  = self::copy_adapter( self::TYPE );
			$this->service  = new TeamOnboardingService( $this->adapter );
			$this->admin    = self::factory()->user->create( array( 'user_email' => 'claims-operator@example.org' ) );
			$this->claimant = self::factory()->user->create(
				array(
					'user_email'   => 'claimant@example.org',
					'display_name' => 'Casey Claimant',
				)
			);
			grant_super_admin( $this->admin );

			$this->recipient = static fn() => 'claims-operator@example.org';
			add_filter( 'extrachill_team_claim_review_recipient', $this->recipient );
			$adapter        = $this->adapter;
			$this->registry = static function ( array $adapters ) use ( $adapter ): array {
				$adapters[ self::TYPE ] = $adapter;
				return $adapters;
			};
			add_filter( 'extrachill_users_team_onboarding_adapters', $this->registry, 99 );

			$this->displaced_mail = ec_users_tests_swap_ability(
				'datamachine/send-email-queued',
				array(
					'label'               => 'Test queued mail',
					'description'         => 'Captures queued claim emails.',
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
		}

		protected function tearDown(): void {
			global $wpdb;
			foreach ( array( TeamMembershipRepository::claims_table(), TeamMembershipRepository::table() ) as $table ) {
				$wpdb->delete( $table, array( 'team_type' => self::TYPE, 'team_id' => self::TEAM_ID ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Remove committed fixture rows.
			}
			remove_filter( 'extrachill_team_claim_review_recipient', $this->recipient );
			remove_filter( 'extrachill_users_team_onboarding_adapters', $this->registry, 99 );
			ec_users_tests_restore_ability( 'datamachine/send-email-queued', $this->displaced_mail );
			revoke_super_admin( $this->admin );
			parent::tearDown();
		}

		/** A claim-capable adapter that supplies claim copy via duck-typed methods. */
		private static function copy_adapter( string $type ): TeamOnboardingAdapter {
			return new class( $type ) implements TeamOnboardingAdapter {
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
					return true;
				}
				public function authorize( int $actor_user_id, int $team_id ) {
					return true;
				}
				public function authorize_locked( int $actor_user_id, int $team_id, array $members ) {
					return true;
				}
				public function error_code( string $code ): string {
					return $code;
				}
				public function public_record( array $record ): array {
					return $record;
				}
				public function accepted_url( int $team_id, bool $accepted ): string {
					return 'https://example.test/accepted/' . $team_id;
				}
				public function registration_source(): string {
					return 'fake_claim';
				}
				public function invitation_email( array $invitation, string $token ) {
					return new WP_Error( 'unsupported', 'No invitations.' );
				}
				public function claim_review_email( array $claim ): array {
					return array(
						'team_name' => 'The Fake Room',
						'team_url'  => 'https://example.test/room',
						'from_name' => 'Extra Chill Events',
					);
				}
				public function claim_decision_email( array $claim, string $decision ): array {
					return 'approved' === $decision
						? array(
							'subject'   => 'You now manage The Fake Room',
							'cta_label' => 'Open venue settings',
							'cta_url'   => 'https://example.test/manage/' . $claim['team_id'],
						)
						: array( 'subject' => 'Your claim on The Fake Room was not approved' );
				}
			};
		}

		private function submit( array $context = array() ): array {
			$claim = $this->service->submit_claim( $this->claimant, self::TEAM_ID, $context );
			$this->assertIsArray( $claim, is_wp_error( $claim ) ? $claim->get_error_code() : '' );
			return $claim;
		}

		private function body( array $mail ): string {
			return (string) ( $mail['context']['body_html'] ?? '' );
		}

		public function test_submit_emails_the_review_queue_once(): void {
			$claim = $this->submit( array( 'evidence_url' => 'https://fakeroom.example/about' ) );

			$this->assertCount( 1, $this->mail );
			$mail = $this->mail[0];
			$this->assertSame( 'claims-operator@example.org', $mail['to'] );
			$this->assertStringContainsString( 'The Fake Room', $mail['subject'] );
			$this->assertSame( 'Extra Chill Events', $mail['from_name'] );
			$this->assertStringContainsString( 'Casey Claimant', $this->body( $mail ) );
			$this->assertStringContainsString( 'claimant@example.org', $this->body( $mail ) );
			$this->assertStringContainsString( 'https://example.test/room', $this->body( $mail ) );
			$this->assertStringContainsString( 'https://fakeroom.example/about', $this->body( $mail ) );
			$this->assertStringContainsString( 'claims approve ' . $claim['id'], $this->body( $mail ) );

			// An idempotent resubmission of the same pending claim is not a new alert.
			$this->submit();
			$this->assertCount( 1, $this->mail );
		}

		public function test_submit_stages_signed_approve_and_reject_actions(): void {
			if ( ! property_exists( PendingActionHelper::class, 'fail' ) ) {
				$this->markTestSkipped( 'Requires the staging test double.' );
			}
			$claim = $this->submit();
			$this->assertSame( TeamClaimNotifier::ACTION_KIND, PendingActionHelper::$args['kind'] );
			$this->assertSame( TeamClaimNotifier::ACTION_TTL, PendingActionHelper::$args['ttl'] );
			$this->assertSame( array( array( 'type' => 'operator', 'kinds' => array( 'extrachill_team_claim' ) ) ), PendingActionHelper::$args['resolver_grants'] );
			// The last staged action is the rejection.
			$this->assertSame(
				array(
					'team_type'        => self::TYPE,
					'claim_id'         => (int) $claim['id'],
					'decision'         => 'rejected',
					'expected_version' => (int) $claim['version'],
				),
				PendingActionHelper::$args['apply_input']
			);
			$this->assertStringContainsString( 'https://example.org/approve', $this->body( $this->mail[0] ) );
			$this->assertStringContainsString( 'Approve this claim', $this->body( $this->mail[0] ) );
			$this->assertStringContainsString( 'Reject this claim', $this->body( $this->mail[0] ) );
		}

		public function test_staging_failure_falls_back_to_manage_only_email(): void {
			if ( ! property_exists( PendingActionHelper::class, 'fail' ) ) {
				$this->markTestSkipped( 'Requires the staging test double.' );
			}
			PendingActionHelper::$fail = true;
			try {
				$this->submit();
			} finally {
				PendingActionHelper::$fail = false;
			}
			$this->assertCount( 1, $this->mail );
			$this->assertStringNotContainsString( 'Approve this claim', $this->body( $this->mail[0] ) );
			$this->assertStringContainsString( 'wp extrachill users claims approve', $this->body( $this->mail[0] ) );
		}

		public function test_approval_emails_the_claimant_the_manage_link_once(): void {
			$claim      = $this->submit();
			$this->mail = array();

			$approved = $this->service->review_claim( $this->admin, (int) $claim['id'], 'approved', (int) $claim['version'] );
			$this->assertIsArray( $approved, is_wp_error( $approved ) ? $approved->get_error_code() : '' );
			$this->assertCount( 1, $this->mail );
			$mail = $this->mail[0];
			$this->assertSame( 'claimant@example.org', $mail['to'] );
			$this->assertSame( 'You now manage The Fake Room', $mail['subject'] );
			$this->assertSame( 'extrachill/branded', $mail['template'] );
			$this->assertSame( 'Extra Chill Events', $mail['from_name'] );
			$this->assertSame( 'https://example.test/manage/' . self::TEAM_ID, $mail['context']['cta_url'] );
			$this->assertStringContainsString( 'https://example.test/manage/' . self::TEAM_ID, $this->body( $mail ) );
			$this->assertArrayNotHasKey( 'cc', $mail );

			// Replaying the decided review sends nothing.
			$this->service->review_claim( $this->admin, (int) $claim['id'], 'approved', (int) $claim['version'] );
			$this->assertCount( 1, $this->mail );
		}

		public function test_rejection_emails_the_claimant_the_reason(): void {
			$claim      = $this->submit();
			$this->mail = array();

			$rejected = $this->service->review_claim( $this->admin, (int) $claim['id'], 'rejected', (int) $claim['version'], 'We could not verify you run this room.' );
			$this->assertIsArray( $rejected );
			$this->assertSame( 'rejected', $rejected['status'] );
			$this->assertCount( 1, $this->mail );
			$this->assertSame( 'claimant@example.org', $this->mail[0]['to'] );
			$this->assertSame( 'Your claim on The Fake Room was not approved', $this->mail[0]['subject'] );
			$this->assertStringContainsString( 'We could not verify you run this room.', $this->body( $this->mail[0] ) );
		}

		public function test_adapters_without_copy_get_generic_defaults(): void {
			$plain = $this->getMockBuilder( TeamOnboardingAdapter::class )->getMock();
			$plain->method( 'team_type' )->willReturn( 'venue' );
			$plain->method( 'accepted_url' )->willReturn( 'https://example.test/venue/5' );
			$claim = array(
				'id'               => 1,
				'team_id'          => 5,
				'claimant_user_id' => $this->claimant,
				'version'          => 2,
			);

			$approved = TeamClaimNotifier::decision_copy( $claim, 'approved', $plain );
			$this->assertSame( 'Your claim on venue #5 was approved', $approved['subject'] );
			$this->assertSame( 'https://example.test/venue/5', $approved['cta_url'] );
			$this->assertSame( 'Extra Chill', $approved['from_name'] );

			TeamClaimNotifier::on_reviewed( $claim, 'rejected', $plain, array( 'reason' => 'Duplicate claim.' ) );
			$this->assertCount( 1, $this->mail );
			$this->assertSame( 'Your claim on venue #5 was not approved', $this->mail[0]['subject'] );
			$this->assertStringContainsString( 'Duplicate claim.', $this->body( $this->mail[0] ) );
		}

		public function test_pending_action_apply_consumes_receipt_then_reviews(): void {
			if ( ! property_exists( PendingActionAuthorizationReceipt::class, 'calls' ) ) {
				$this->markTestSkipped( 'Requires the receipt test double.' );
			}
			$claim      = $this->submit();
			$this->mail = array();
			$input      = array(
				'team_type'        => self::TYPE,
				'claim_id'         => (int) $claim['id'],
				'decision'         => 'approved',
				'expected_version' => (int) $claim['version'],
			);
			$payload    = array(
				'creator'   => 'user:0',
				'workspace' => array(),
			);
			$handler    = TeamClaimNotifier::action_handlers( array() )[ TeamClaimNotifier::ACTION_KIND ];
			$this->assertTrue( call_user_func( $handler['can_resolve'], array(), 'accepted', 0, array( 'resolution_transport' => 'signed_url' ) ) );
			$this->assertWPError( call_user_func( $handler['can_resolve'], array(), 'accepted', $this->claimant ) );

			$this->assertWPError( call_user_func( $handler['apply'], $input, $payload, array() ) );
			$this->assertSame( 'pending', $this->service->get_claim( $this->admin, (int) $claim['id'] )['status'] );
			$this->assertSame( array(), $this->mail );

			$result = call_user_func( $handler['apply'], $input, $payload, array( 'valid' => true ) );
			$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_code() : '' );
			$this->assertSame( 'approved', $result['status'] );
			// Signed links resolve anonymously; the review is recorded as the review-queue operator.
			$this->assertSame( $this->admin, $result['reviewed_by_user_id'] );
			$this->assertSame( 0, get_current_user_id() );
			$args = end( PendingActionAuthorizationReceipt::$calls );
			$this->assertSame( array( 'extrachill_team_claim', 'extrachill_team_claim', $input, $input, 'user:0', array() ), array_slice( $args, 1 ) );
			$this->assertCount( 1, $this->mail );
			$this->assertSame( 'claimant@example.org', $this->mail[0]['to'] );
		}

		public function test_registered_reviewer_owns_its_team_type(): void {
			$calls    = array();
			$reviewer = static function ( $reviewer, $type ) use ( &$calls ) {
				return 'events_artist' === $type ? static function ( ...$args ) use ( &$calls ) {
					$calls[] = $args;
					return array( 'status' => 'rejected' );
				} : $reviewer;
			};
			add_filter( 'extrachill_users_team_claim_reviewer', $reviewer, 10, 2 );
			try {
				$this->assertSame( array( 'status' => 'rejected' ), TeamClaimNotifier::review( 'events_artist', $this->admin, 3, 'rejected', 2, 'No.' ) );
			} finally {
				remove_filter( 'extrachill_users_team_claim_reviewer', $reviewer, 10 );
			}
			$this->assertSame( array( array( $this->admin, 3, 'rejected', 2, 'No.' ) ), $calls );
			$this->assertSame( 'team_claims_unsupported', TeamClaimNotifier::review( 'nonexistent', $this->admin, 3, 'rejected', 2 )->get_error_code() );
		}
	}
}
