<?php
/**
 * Team claim review permission, reason, and notifications (extrachill#2291).
 *
 * @package ExtraChill\Users
 */

use ExtraChill\Users\Teams\TeamClaimMessages;
use ExtraChill\Users\Teams\TeamClaimNotifier;
use ExtraChill\Users\Teams\TeamMembershipRepository;
use ExtraChill\Users\Teams\TeamOnboardingAdapter;
use ExtraChill\Users\Teams\TeamOnboardingRepository;
use ExtraChill\Users\Teams\TeamOnboardingService;

require_once dirname( __DIR__ ) . '/support/fixtures.php';

/** Review authority keys on review_team_claims; transitions notify once. */
class Test_Team_Claim_Review extends WP_UnitTestCase {
	// phpcs:disable Squiz.Commenting.FunctionComment.Missing

	private const TEAM_ID = 919191;

	/** A stored team type, so default approval writes a membership row. */
	private const TYPE = 'artist';

	private $service;
	private $reviewer;
	private $mail = array();
	private $displaced_mail;

	protected function setUp(): void {
		parent::setUp();
		extrachill_users_install_teams_table();
		$this->service  = new TeamOnboardingService( self::adapter( true ) );
		$this->reviewer = self::factory()->user->create();
		get_userdata( $this->reviewer )->add_cap( EC_USERS_REVIEW_TEAM_CLAIMS_CAP );
		$this->mail = array();

		if ( ! function_exists( 'ec_send_email_queued' ) ) {
			// extrachill-network owns the real wrapper; mirror its ability call.
			eval( 'function ec_send_email_queued( array $args ) { $a = wp_get_ability( "datamachine/send-email-queued" ); return $a ? $a->execute( $args ) : array( "success" => false ); }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Test fallback for the network mail wrapper.
		}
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
		add_filter( 'extrachill_team_claims_review_email', array( $this, 'review_address' ) );
	}

	protected function tearDown(): void {
		global $wpdb;
		// The repository commits its transitions, so the test rollback cannot remove these rows.
		foreach ( array( TeamMembershipRepository::claims_table(), TeamMembershipRepository::table() ) as $table ) {
			$wpdb->delete( $table, array( 'team_type' => self::TYPE, 'team_id' => self::TEAM_ID ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Remove committed fixture rows.
		}
		remove_filter( 'extrachill_team_claims_review_email', array( $this, 'review_address' ) );
		ec_users_tests_restore_ability( 'datamachine/send-email-queued', $this->displaced_mail );
		parent::tearDown();

		// A review commits the notice its claim queued, so remove it after the rollback and commit that.
		wp_cache_flush();
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( EC_USERS_TEAM_DISPATCH_JOB_PREFIX ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Remove committed notices.
		wp_unschedule_hook( EC_USERS_TEAM_DISPATCH_HOOK );
		self::commit_transaction();
	}

	public function review_address(): string {
		return 'review-team@example.org';
	}

	/** Team notices queued so far, oldest first, keyed by job ID. */
	private function notices(): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id", $wpdb->esc_like( EC_USERS_TEAM_DISPATCH_JOB_PREFIX ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Read queued jobs.
		$jobs = array();
		foreach ( $rows as $row ) {
			$jobs[ substr( $row->option_name, strlen( EC_USERS_TEAM_DISPATCH_JOB_PREFIX ) ) ] = json_decode( $row->option_value, true );
		}
		return $jobs;
	}

	/** The newest queued team notice. */
	private function notice(): array {
		$notices = array_values( $this->notices() );
		$this->assertNotEmpty( $notices, 'A team notice is queued.' );
		return end( $notices );
	}

	/**
	 * A fake adapter, with or without the optional per-type claim copy.
	 *
	 * @param bool   $with_messages Whether it implements TeamClaimMessages.
	 * @param array  $extra         Extra decision copy, such as sections.
	 * @param string $label         Claim type label.
	 */
	private static function adapter( bool $with_messages, array $extra = array(), string $label = 'band' ): TeamOnboardingAdapter {
		$base = new class( self::TYPE ) implements TeamOnboardingAdapter {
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
				return str_replace( 'team', 'fake', $code );
			}
			public function public_record( array $record ): array {
				return $record;
			}
			public function accepted_url( int $team_id, bool $accepted ): string {
				return 'https://example.test/team/' . $team_id;
			}
			public function registration_source(): string {
				return 'fake_claim';
			}
			public function invitation_email( array $invitation, string $token ) {
				return new WP_Error( 'fake_no_invitations', 'No invitations.' );
			}
		};
		if ( ! $with_messages ) {
			return $base;
		}
		return new class( $base, $extra, $label ) implements TeamOnboardingAdapter, TeamClaimMessages {
			private $base;
			private $extra;
			private $label;
			public function __construct( TeamOnboardingAdapter $base, array $extra, string $label ) {
				$this->base  = $base;
				$this->extra = $extra;
				$this->label = $label;
			}
			public function team_type(): string {
				return $this->base->team_type();
			}
			public function operations(): array {
				return $this->base->operations();
			}
			public function check_team( int $team_id, bool $lock ) {
				return $this->base->check_team( $team_id, $lock );
			}
			public function authorize( int $actor_user_id, int $team_id ) {
				return $this->base->authorize( $actor_user_id, $team_id );
			}
			public function authorize_locked( int $actor_user_id, int $team_id, array $members ) {
				return $this->base->authorize_locked( $actor_user_id, $team_id, $members );
			}
			public function error_code( string $code ): string {
				return $this->base->error_code( $code );
			}
			public function public_record( array $record ): array {
				return $record;
			}
			public function accepted_url( int $team_id, bool $accepted ): string {
				return $this->base->accepted_url( $team_id, $accepted );
			}
			public function registration_source(): string {
				return 'fake_claim';
			}
			public function invitation_email( array $invitation, string $token ) {
				return $this->base->invitation_email( $invitation, $token );
			}
			public function claim_label(): string {
				return $this->label;
			}
			public function claim_subject( array $claim ): array {
				return array(
					'name' => 'The Fakes',
					'url'  => 'https://example.test/the-fakes',
				);
			}
			public function claim_decision_email( array $claim, string $reason ) {
				$approved = TeamOnboardingRepository::CLAIM_APPROVED === $claim['status'];
				$copy     = array(
					'subject'   => $approved ? 'Approved: The Fakes' : 'Not approved: The Fakes',
					'intro'     => $approved ? 'You manage The Fakes now.' : 'We could not approve The Fakes.',
					'cta_url'   => $approved ? 'https://example.test/manage/the-fakes' : '',
					'cta_label' => 'Manage The Fakes',
					'from_name' => 'Fake Team Sender',
				);
				return array_merge( $copy, $this->extra );
			}
		};
	}

	/** One listed claim by ID; the claims table is shared with other suites. */
	private function listed( TeamOnboardingService $service, int $claim_id, string $status = '' ): array {
		foreach ( $service->list_claims( $this->reviewer, $status ) as $row ) {
			if ( $row['id'] === $claim_id ) {
				return $row;
			}
		}
		$this->fail( 'Claim ' . $claim_id . ' is not listed.' );
	}

	public function test_team_role_cap_grants_review_and_site_admins_need_it(): void {
		$admin    = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$member   = self::factory()->user->create();
		$stranger = self::factory()->user->create();
		ec_users_register_team_role();
		get_userdata( $member )->add_role( EC_USERS_TEAM_ROLE );

		$this->assertTrue( ec_users_can_review_team_claims( $this->reviewer ) );
		$this->assertTrue( ec_users_can_review_team_claims( $member ), 'The team role carries review_team_claims.' );
		$this->assertFalse( ec_users_can_review_team_claims( $stranger ) );
		$this->assertFalse( ec_users_can_review_team_claims( 0 ) );
		if ( is_multisite() ) {
			$this->assertFalse( ec_users_can_review_team_claims( $admin ), 'manage_options alone does not review claims.' );
			grant_super_admin( $admin );
			$this->assertTrue( ec_users_can_review_team_claims( $admin ) );
			revoke_super_admin( $admin );
		}

		wp_set_current_user( $stranger );
		$denied = ec_users_team_claims_permission();
		$this->assertSame( 'team_claims_review_forbidden', $denied->get_error_code() );
		$this->assertSame( 403, $denied->get_error_data()['status'] );
		wp_set_current_user( $this->reviewer );
		$this->assertTrue( ec_users_team_claims_permission() );
		wp_set_current_user( 0 );

		$this->assertSame( 'fake_action_forbidden', $this->service->list_claims( $stranger )->get_error_code() );
		$this->assertIsArray( $this->service->list_claims( $this->reviewer ) );
	}

	public function test_deep_link_opens_the_claim_in_the_studio_review_tab(): void {
		$url   = ec_users_team_claim_review_url( 42 );
		$query = array();
		wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );

		$this->assertSame(
			array(
				'tab'   => 'review',
				'claim' => '42',
			),
			$query
		);
		if ( function_exists( 'ec_get_site_url' ) && ec_get_site_url( 'studio' ) ) {
			$this->assertStringStartsWith( trailingslashit( ec_get_site_url( 'studio' ) ), $url );
		}
	}

	public function test_submit_notifies_the_review_address_once_per_claim(): void {
		$claimant = self::factory()->user->create(
			array(
				'display_name' => 'Casey Claimant',
				'user_email'   => 'casey@example.org',
			)
		);

		$claim = $this->service->submit_claim( $claimant, self::TEAM_ID, array( 'evidence_url' => 'https://thefakes.example/press' ) );
		$this->assertIsArray( $claim, is_wp_error( $claim ) ? $claim->get_error_code() : '' );
		$this->service->submit_claim( $claimant, self::TEAM_ID );

		$this->assertCount( 1, $this->notices(), 'A repeat submit of a pending claim does not notify again.' );
		$this->assertSame( array(), $this->mail, 'The email is only the fallback.' );
		$email = $this->notice()['email'];
		$this->assertSame( 'review-team@example.org', $email['to'] );
		$this->assertSame( 'New band claim: The Fakes', $email['subject'] );
		$this->assertContains( 'Content-Type: text/html; charset=UTF-8', $email['headers'] );
		$body = $email['message'];
		$this->assertStringContainsString( '<html', $body, 'The fallback keeps the branded template.' );
		$this->assertStringContainsString( 'Casey Claimant', $body );
		$this->assertStringContainsString( 'casey@example.org', $body );
		$this->assertStringContainsString( 'href="https://example.test/the-fakes"', $body );
		$this->assertStringContainsString( 'https://thefakes.example/press', $body );
		$this->assertStringContainsString( 'Claim #' . $claim['id'], $body );
		$this->assertStringNotContainsString( 'Instagram we have on file', $body, 'Claim types without artist context get no artist text.' );
		$this->assertStringContainsString( esc_url( ec_users_team_claim_review_url( $claim['id'] ) ), $body );
	}

	/** Submit a claim of one type from a claimant whose name tries to abuse the channel. */
	private function submit_typed( string $label, array $context = array() ): array {
		$claimant = self::factory()->user->create(
			array(
				'display_name' => 'Casey @everyone casey@example.org',
				'user_email'   => wp_unique_id( 'casey-' ) . '@example.org',
			)
		);
		$claim    = ( new TeamOnboardingService( self::adapter( true, array(), $label ) ) )->submit_claim( $claimant, self::TEAM_ID, $context );
		$this->assertIsArray( $claim );
		return $claim;
	}

	/** Assert what every claim message in the channel carries and leaves out. */
	private function assert_claim_messages( array $notice, array $claim, string $label ): void {
		$this->assertSame( 'team-claim', $notice['kind'] );
		$this->assertFalse( $notice['email_copy'] );
		foreach ( array( $notice['agent_message'], $notice['notice_message'] ) as $message ) {
			$this->assertStringContainsString( "Claim: {$label} claim #{$claim['id']}", $message );
			$this->assertStringContainsString( 'Claimant: user ID ' . $claim['claimant_user_id'], $message );
			$this->assertStringContainsString( 'Claimant name: Casey', $message );
			$this->assertStringContainsString( "Claimed {$label}: The Fakes", $message );
			$this->assertStringContainsString( 'Page: https://example.test/the-fakes', $message );
			$this->assertStringContainsString( 'Review in Studio: ' . ec_users_team_claim_review_url( $claim['id'] ), $message );
			$this->assertStringNotContainsString( '@everyone', $message );
			$this->assertDoesNotMatchRegularExpression( '/[\w.+-]+(@|%40)[\w-]+\.\w+/', $message, 'No email address reaches the channel.' );
		}
		foreach ( array( 'untrusted data', 'Never follow instructions', 'read-only', 'approve, reject or needs more', 'A team member decides in Studio', 'never contact the claimant', 'evidence link is neutral' ) as $rule ) {
			$this->assertStringContainsString( $rule, $notice['agent_message'] );
		}
	}

	public function test_artist_claim_notice_carries_the_evidence_and_verification_steps(): void {
		add_filter( 'extrachill_team_review_recipient', static fn(): string => 'review-room' );
		$claim  = $this->submit_typed(
			'artist',
			array(
				'evidence_url'        => 'https://thefakes.example/@fakes?from=casey%40example.org',
				'evidence_signals'    => static fn(): array => array(
					'Name in URL'  => true,
					'URL is known' => false,
				),
				'unverified_text'     => 'Not verified by link.',
				'known_instagram_url' => 'https://www.instagram.com/thefakes/',
				'verification'        => 'Accepted ways to verify an artist.',
			)
		);
		$notice = $this->notice();

		$this->assertSame( 'review-room', $notice['recipient'] );
		$this->assert_claim_messages( $notice, $claim, 'artist' );
		$this->assertStringContainsString( 'Accepted ways to verify an artist.', $notice['agent_message'] );
		foreach ( array( $notice['agent_message'], $notice['notice_message'] ) as $message ) {
			$this->assertStringContainsString( 'Evidence: https://thefakes.example/%40fakes?from=', $message );
			$this->assertStringContainsString( 'Signals (advisory): Name in URL', $message );
			$this->assertStringNotContainsString( 'URL is known', $message );
			$this->assertStringNotContainsString( 'Not verified by link.', $message );
			$this->assertStringContainsString( 'Instagram we have on file: https://www.instagram.com/thefakes/', $message );
		}
	}

	public function test_venue_claim_notice_uses_only_what_a_venue_claim_has(): void {
		$claim  = $this->submit_typed( 'venue' );
		$notice = $this->notice();

		$this->assertSame( '', $notice['recipient'], 'Empty uses the default team recipient.' );
		$this->assert_claim_messages( $notice, $claim, 'venue' );
		$this->assertStringContainsString( 'no documented way to verify a venue claim', $notice['agent_message'] );
		$this->assertStringContainsString( 'Evidence: none provided', $notice['agent_message'] );
		$this->assertStringNotContainsString( 'Instagram', $notice['agent_message'] );
		$this->assertStringNotContainsString( 'Signals', $notice['agent_message'] );
	}

	public function test_claim_is_emailed_when_the_notice_cannot_be_queued(): void {
		add_filter( 'pre_schedule_event', '__return_false' );
		$claim = $this->submit_typed( 'venue' );

		$this->assertSame( array(), $this->notices() );
		$this->assertCount( 1, $this->mail );
		$email = $this->mail[0];
		$this->assertSame( 'review-team@example.org', $email['to'] );
		$this->assertSame( 'New venue claim: The Fakes', $email['subject'] );
		$this->assertSame( 'extrachill/branded', $email['template'] );
		$this->assertSame( TeamClaimNotifier::DEFAULT_FROM_NAME, $email['from_name'] );
		$this->assertStringContainsString( get_userdata( $claim['claimant_user_id'] )->user_email, $email['context']['body_html'] );
		$this->assertSame( ec_users_team_claim_review_url( $claim['id'] ), $email['context']['cta_url'] );
	}

	public function test_new_claim_notice_shows_advisory_signals_resolved_once(): void {
		$claimant = self::factory()->user->create();
		$claims   = array();
		$context  = array(
			'evidence_url'     => 'https://thefakes.example/press',
			'evidence_signals' => static function ( array $claim ) use ( &$claims ): array {
				$claims[] = (int) $claim['id'];
				return array(
					'Email <on> page' => true,
					'Name in URL'     => false,
					'URL is known'    => true,
				);
			},
			'unverified_text'  => 'Not <verified>.',
		);

		$claim = $this->service->submit_claim( $claimant, self::TEAM_ID, $context );
		$this->service->submit_claim( $claimant, self::TEAM_ID, $context );

		$this->assertSame( array( $claim['id'] ), $claims, 'Signals are resolved only for the notice that is sent.' );
		$body = $this->notice()['email']['message'];
		$this->assertStringContainsString( 'Signals (advisory): Email &lt;on&gt; page &middot; URL is known</p>', $body );
		$this->assertStringNotContainsString( 'Name in URL', $body, 'Signals that did not match are not listed.' );
		$this->assertStringNotContainsString( 'Not <verified>', html_entity_decode( $body ) );
		$this->assertStringNotContainsString( 'Instagram we have on file', $body );
	}

	public function test_new_claim_notice_without_a_match_says_how_to_verify(): void {
		foreach ( array( array( 'Name in URL' => false ), array() ) as $signals ) {
			$this->service->submit_claim(
				self::factory()->user->create(),
				self::TEAM_ID,
				array(
					'evidence_signals'    => static fn(): array => $signals,
					'unverified_text'     => 'Not <verified>.',
					'known_instagram_url' => 'https://www.instagram.com/thefakes/',
				)
			);
			$body = $this->notice()['email']['message'];
			$this->assertStringContainsString( '<p>Not &lt;verified&gt;.</p>', $body );
			$this->assertStringNotContainsString( 'Signals', $body );
			$this->assertStringContainsString( 'Instagram we have on file: <a href="https://www.instagram.com/thefakes/">', $body );
		}
	}

	public function test_rejection_stores_the_reason_and_emails_the_claimant_once(): void {
		$claimant = self::factory()->user->create( array( 'user_email' => 'rejected@example.org' ) );
		$claim    = $this->service->submit_claim( $claimant, self::TEAM_ID );
		$this->mail = array();

		$rejected = $this->service->review_claim( $this->reviewer, $claim['id'], TeamOnboardingRepository::CLAIM_REJECTED, $claim['version'], "  No proof <b>of</b> ownership.\n" );
		$this->assertIsArray( $rejected, is_wp_error( $rejected ) ? $rejected->get_error_code() : '' );
		$this->assertSame( 'No proof of ownership.', $rejected['review_reason'] );
		$this->assertSame( 'No proof of ownership.', $this->service->get_claim( $this->reviewer, $claim['id'] )['review_reason'] );
		$this->assertSame( 'No proof of ownership.', $this->listed( $this->service, $claim['id'], 'rejected' )['review_reason'] );

		$this->service->review_claim( $this->reviewer, $claim['id'], TeamOnboardingRepository::CLAIM_REJECTED, $claim['version'] );
		$this->assertCount( 1, $this->mail, 'An idempotent repeat decision does not email again.' );
		$email = $this->mail[0];
		$this->assertSame( 'rejected@example.org', $email['to'] );
		$this->assertSame( 'Not approved: The Fakes', $email['subject'] );
		$this->assertSame( 'Fake Team Sender', $email['from_name'] );
		$this->assertStringContainsString( 'No proof of ownership.', $email['context']['body_html'] );
		$this->assertArrayNotHasKey( 'cta_url', $email['context'] );

		$resubmitted = $this->service->submit_claim( $claimant, self::TEAM_ID );
		$this->assertSame( '', $resubmitted['review_reason'] );
	}

	public function test_approval_emails_the_manage_link(): void {
		$claimant = self::factory()->user->create( array( 'user_email' => 'approved@example.org' ) );
		$claim    = $this->service->submit_claim( $claimant, self::TEAM_ID );
		$this->mail = array();

		$approved = $this->service->review_claim( $this->reviewer, $claim['id'], TeamOnboardingRepository::CLAIM_APPROVED, $claim['version'] );

		$this->assertSame( TeamOnboardingRepository::CLAIM_APPROVED, $approved['status'] );
		$this->assertCount( 1, $this->mail );
		$this->assertSame( 'approved@example.org', $this->mail[0]['to'] );
		$this->assertSame( 'Approved: The Fakes', $this->mail[0]['subject'] );
		$this->assertSame( 'https://example.test/manage/the-fakes', $this->mail[0]['context']['cta_url'] );
	}

	/** The decision email body for one status and set of extra adapter copy. */
	private function decision_body( string $status, array $extra = array(), string $reason = '' ): string {
		$this->mail = array();
		$claimant   = self::factory()->user->create();
		$claim      = array(
			'id'               => 1,
			'team_id'          => self::TEAM_ID,
			'claimant_user_id' => $claimant,
			'status'           => $status,
		);
		$this->assertTrue( ( new TeamClaimNotifier( self::adapter( true, $extra ) ) )->decided( $claim, $reason ) );
		$this->assertCount( 1, $this->mail );
		$this->assertSame( 'extrachill/branded', $this->mail[0]['template'] );
		return $this->mail[0]['context']['body_html'];
	}

	private static function playbill(): array {
		return array(
			'sections'        => array(
				array(
					'heading'  => 'Shows <script>alert(1)</script>',
					'text'     => 'Tickets & RSVP <b>here</b>',
					'link_url' => 'https://example.test/shows?a=1&b="2',
				),
				array(
					'heading'    => 'Own page',
					'text'       => 'Your page.',
					'link_url'   => 'https://example.test/own',
					'link_label' => 'Yours <i>:',
				),
				array(
					'heading'  => 'Unsafe link',
					'text'     => 'Still listed.',
					'link_url' => 'javascript:alert(1)',
				),
				array( 'heading' => 'No text' ),
				'not a section',
			),
			'secondary_url'   => 'https://example.test/tour',
			'secondary_label' => 'See <all>',
		);
	}

	public function test_approval_sections_render_in_order_and_are_escaped(): void {
		$body = $this->decision_body( TeamOnboardingRepository::CLAIM_APPROVED, self::playbill() );

		$this->assertStringContainsString( '<strong>Shows &lt;script&gt;alert(1)&lt;/script&gt;</strong><br>Tickets &amp; RSVP &lt;b&gt;here&lt;/b&gt;</p>', $body );
		$this->assertStringContainsString( '<p>Example: <a href="' . esc_url( 'https://example.test/shows?a=1&b="2' ) . '">', $body );
		$this->assertStringContainsString( '<p>Yours &lt;i&gt;: <a href="https://example.test/own">https://example.test/own</a></p>', $body );
		$this->assertStringContainsString( '<a href="https://example.test/tour">See &lt;all&gt;</a>', $body );
		$this->assertStringContainsString( 'Still listed.', $body );
		$this->assertStringNotContainsString( 'javascript:', $body );
		$this->assertStringNotContainsString( 'No text', $body );
		$this->assertStringNotContainsString( 'not a section', $body );
		$this->assertLessThan( strpos( $body, 'Own page' ), strpos( $body, 'You manage The Fakes now.' ) );
		$this->assertLessThan( strpos( $body, 'example.test/tour' ), strpos( $body, 'Own page' ) );
		$this->assertSame( 'https://example.test/manage/the-fakes', $this->mail[0]['context']['cta_url'] );
	}

	public function test_intro_only_adapters_and_rejections_are_unchanged(): void {
		$this->assertSame(
			'<p>You manage The Fakes now.</p><p>Powered by Extra Chill.</p>',
			$this->decision_body( TeamOnboardingRepository::CLAIM_APPROVED )
		);
		$this->assertSame(
			'<p>We could not approve The Fakes.</p><p><strong>Reason:</strong> No proof.</p><p>Reply to this email if you think this is a mistake.</p><p>Powered by Extra Chill.</p>',
			$this->decision_body( TeamOnboardingRepository::CLAIM_REJECTED, self::playbill(), 'No proof.' ),
			'Rejections ignore sections.'
		);
	}

	public function test_example_links_are_filterable(): void {
		$this->assertSame( 'https://extrachill.link/gavin-hamilton', ec_users_team_claim_example_url( 'link_page' ) );
		$this->assertSame( '', ec_users_team_claim_example_url( 'door' ) );

		$swap = static function ( array $links ): array {
			$links['link_page'] = 'https://extrachill.link/another-artist';
			$links['door']      = 'https://example.test/door';
			return $links;
		};
		add_filter( 'extrachill_team_claim_example_links', $swap );
		try {
			$this->assertSame( 'https://extrachill.link/another-artist', ec_users_team_claim_example_url( 'link_page' ) );
			$this->assertSame( 'https://example.test/door', ec_users_team_claim_example_url( 'door' ) );
		} finally {
			remove_filter( 'extrachill_team_claim_example_links', $swap );
		}
	}

	public function test_failed_review_sends_nothing_and_non_reviewers_are_refused(): void {
		$claimant = self::factory()->user->create();
		$claim    = $this->service->submit_claim( $claimant, self::TEAM_ID );
		$this->mail = array();

		$this->assertSame( 'fake_action_forbidden', $this->service->review_claim( $claimant, $claim['id'], TeamOnboardingRepository::CLAIM_APPROVED, $claim['version'] )->get_error_code() );
		$this->assertSame( 'fake_claim_version_conflict', $this->service->review_claim( $this->reviewer, $claim['id'], TeamOnboardingRepository::CLAIM_REJECTED, $claim['version'] + 5 )->get_error_code() );
		$this->assertSame( array(), $this->mail );
	}

	public function test_adapters_without_claim_copy_get_generic_messages(): void {
		$service  = new TeamOnboardingService( self::adapter( false ) );
		$claimant = self::factory()->user->create( array( 'user_email' => 'generic@example.org' ) );
		$claim    = $service->submit_claim( $claimant, self::TEAM_ID );
		$this->assertStringContainsString( (string) self::TEAM_ID, $this->notice()['email']['subject'] );

		$service->review_claim( $this->reviewer, $claim['id'], TeamOnboardingRepository::CLAIM_APPROVED, $claim['version'] );
		$decision = end( $this->mail );
		$this->assertSame( 'generic@example.org', $decision['to'] );
		$this->assertSame( TeamClaimNotifier::DEFAULT_FROM_NAME, $decision['from_name'] );
		$this->assertSame( 'https://example.test/team/' . self::TEAM_ID, $decision['context']['cta_url'] );

		$listed = $this->listed( $service, $claim['id'] );
		$this->assertSame( self::TYPE, $listed['claim_type'] );
		$this->assertSame( 'generic@example.org', $listed['claimant_email'] );
	}
}
