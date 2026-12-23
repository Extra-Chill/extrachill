<?php
/** Artist access pending-action contract tests. */
namespace {
	use AgentsAPI\AI\Approvals\WP_Agent_Approval_Decision;
	use AgentsAPI\AI\Approvals\WP_Agent_Default_Pending_Action_Resolver;
	use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action;
	use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action_Receipt;
	use AgentsAPI\AI\Approvals\WP_Agent_Resolution_Actor;
	use AgentsAPI\AI\Approvals\WP_Agent_Table_Pending_Action_Store;
	use AgentsAPI\AI\WP_Agent_Execution_Principal;
	use DataMachine\Engine\AI\Actions\PendingActionHelper;

	class Test_Artist_Access_Approval extends WP_UnitTestCase {
		/** Agents API creates its table on the first write, which fails once a test turns new tables into temporary ones. */
		public static function wpSetUpBeforeClass(): void {
			if ( class_exists( WP_Agent_Table_Pending_Action_Store::class ) ) {
				( new WP_Agent_Table_Pending_Action_Store() )->maybe_install_schema();
			}
		}

		protected function setUp(): void {
			parent::setUp();
			require_once dirname( __DIR__, 2 ) . '/inc/core/artist-access-approval.php';
			require_once dirname( __DIR__, 2 ) . '/inc/core/abilities/artist-access.php';
			wp_set_current_user( 0 );
		}

		/** Create someone waiting for artist access. */
		private function requester(): int {
			if ( ! class_exists( WP_Agent_Default_Pending_Action_Resolver::class ) ) {
				$this->markTestSkipped( 'Needs the Agents API approval store.' );
			}
			$id = self::factory()->user->create();
			update_user_meta( $id, 'artist_access_request', array( 'type' => 'artist' ) );
			return $id;
		}

		/** A site administrator, who can also manage the network when asked. */
		private function administrator( bool $network ): int {
			$id = self::factory()->user->create( array( 'role' => 'administrator' ) );
			if ( $network ) {
				grant_super_admin( $id );
			}
			return $id;
		}

		/** Decide a request in the Agents API store. User 0 is the bearer of a signed link. */
		private function decide( string $action_id, int $requester, string $decision, int $user_id, array $context = array() ) {
			$store = new WP_Agent_Table_Pending_Action_Store();
			if ( null === $store->get( $action_id, true ) ) {
				$this->assertTrue(
					$store->store(
						WP_Agent_Pending_Action::from_array(
							array(
								'action_id'   => $action_id,
								'kind'        => 'extrachill_artist_access',
								'summary'     => 'Approve artist access.',
								'preview'     => array(),
								'apply_input' => array( 'user_id' => $requester, 'type' => 'artist' ),
								'creator'     => 'user:' . $requester,
								'status'      => 'pending',
								'created_at'  => gmdate( 'c' ),
								'expires_at'  => gmdate( 'c', time() + HOUR_IN_SECONDS ),
							)
						)
					)
				);
			}
			wp_set_current_user( $user_id );
			$signed = static fn( array $sources ): array => array_merge( $sources, array( 'signed_link' ) );
			add_filter( 'wp_agent_known_auth_sources', $signed );
			$agent     = WP_Agent_Resolution_Actor::WORDPRESS_USER_AGENT_ID;
			$principal = $user_id > 0
				? WP_Agent_Execution_Principal::user_session( $user_id, $agent )
				: new WP_Agent_Execution_Principal( 0, $agent, 'signed_link', 'rest', actor_type: 'signed_url', actor_key: 'nonce' );
			$actor     = WP_Agent_Resolution_Actor::from_principal( $principal );
			remove_filter( 'wp_agent_known_auth_sources', $signed );
			return ( new WP_Agent_Default_Pending_Action_Resolver( $store ) )->resolve_pending_action( $action_id, WP_Agent_Approval_Decision::from_string( $decision ), $actor, array(), $context );
		}

		private function has_access( int $user_id ): bool {
			return '1' === get_user_meta( $user_id, 'user_is_artist', true );
		}

		public function test_network_administrator_grants_access_once(): void {
			$id    = $this->requester();
			$admin = $this->administrator( true );
			$this->assertTrue( $this->decide( 'request', $id, 'accepted', $admin )['success'] );
			$this->assertTrue( $this->has_access( $id ) );
			$this->assertEmpty( get_user_meta( $id, 'artist_access_request', true ) );

			delete_user_meta( $id, 'user_is_artist' );
			$this->assertSame( 'agents_pending_action_already_resolved', $this->decide( 'request', $id, 'accepted', $admin )->get_error_code() );
			$this->assertFalse( $this->has_access( $id ) );
		}

		public function test_rejecting_grants_nothing_and_leaves_the_request_open(): void {
			$id = $this->requester();
			$this->assertNotWPError( $this->decide( 'request', $id, 'rejected', $this->administrator( true ) ) );
			$this->assertFalse( $this->has_access( $id ) );
			$this->assertNotEmpty( get_user_meta( $id, 'artist_access_request', true ) );
		}

		public function test_requester_and_site_administrator_cannot_decide(): void {
			$id = $this->requester();
			if ( ! is_multisite() ) {
				$this->markTestSkipped( 'Site administrators only differ from network administrators on multisite.' );
			}
			foreach ( array( $id, $this->administrator( false ) ) as $user_id ) {
				foreach ( array( 'accepted', 'rejected' ) as $decision ) {
					$result = $this->decide( 'request', $id, $decision, $user_id, array( 'resolution_transport' => 'signed_url' ) );
					$this->assertSame( 'agents_pending_action_not_found', $result->get_error_code() );
				}
			}
			$this->assertFalse( $this->has_access( $id ) );
			$this->assertSame( 'pending', ( new WP_Agent_Table_Pending_Action_Store() )->get( 'request' )->get_status() );
		}

		public function test_signed_out_bearer_can_approve_only_when_the_link_was_allowed(): void {
			$id = $this->requester();
			$this->assertSame( 'agents_pending_action_not_found', $this->decide( 'request', $id, 'accepted', 0, array( 'resolution_transport' => 'signed_url' ) )->get_error_code() );
			$this->assertFalse( $this->has_access( $id ) );

			// Data Machine checks the link and allows its bearer on this filter.
			add_filter( 'agents_pending_action_can_resolve', static fn( $allowed, $action, $decision, $actor ) => 'signed_url' === $actor->actor_type ? true : $allowed, 10, 4 );
			$this->assertTrue( $this->decide( 'request', $id, 'accepted', 0 )['success'] );
			$this->assertSame( 0, get_current_user_id() );
			$this->assertTrue( $this->has_access( $id ) );
		}

		public function test_refusal_by_another_callback_stands(): void {
			$id = $this->requester();
			add_filter( 'agents_pending_action_can_resolve', '__return_false' );
			$this->assertWPError( $this->decide( 'request', $id, 'accepted', $this->administrator( true ) ) );
			$this->assertFalse( $this->has_access( $id ) );
		}

		public function test_receipt_must_match_the_approved_request(): void {
			$id      = $this->requester();
			$input   = array( 'user_id' => $id, 'type' => 'artist' );
			$handler = extrachill_users_artist_access_action_handlers( array() )['extrachill_artist_access'];
			$action  = WP_Agent_Pending_Action::from_array(
				array(
					'action_id'   => 'request',
					'kind'        => 'extrachill_artist_access',
					'summary'     => 'Approve artist access.',
					'preview'     => array(),
					'apply_input' => $input,
					'created_at'  => gmdate( 'c' ),
				)
			);
			$apply   = static fn( $receipt ) => $handler->handle_pending_action( $action, WP_Agent_Approval_Decision::accepted(), array(), array( 'receipt' => $receipt ) );
			$receipt = static fn( string $kind, array $approved ) => new WP_Agent_Pending_Action_Receipt( 'request', $kind, $approved, 'user:1' );

			$this->assertWPError( $apply( null ) );
			$this->assertWPError( $apply( $receipt( 'other_kind', $input ) ) );
			$this->assertWPError( $apply( $receipt( 'extrachill_artist_access', array( 'user_id' => $id, 'type' => 'professional' ) ) ) );
			$this->assertFalse( $this->has_access( $id ) );

			$valid = $receipt( 'extrachill_artist_access', $input );
			$this->assertTrue( $apply( $valid )['success'] );
			$this->assertSame( 'artist_access_not_approved', $apply( $valid )->get_error_code() );
		}

		public function test_grant_validation_and_idempotence(): void {
			$id = self::factory()->user->create();
			$this->assertSame( 'missing_user_id', extrachill_users_grant_artist_access( 0, 'artist' )->get_error_code() );
			$this->assertSame( 'invalid_type', extrachill_users_grant_artist_access( $id, 'other' )->get_error_code() );
			$this->assertSame( 'user_not_found', extrachill_users_grant_artist_access( 99999999, 'artist' )->get_error_code() );
			$this->assertSame( 'no_pending_request', extrachill_users_grant_artist_access( $id, 'artist' )->get_error_code() );
			update_user_meta( $id, 'artist_access_request', array( 'type' => 'professional' ) );
			$this->assertTrue( extrachill_users_grant_artist_access( $id, 'professional' )['success'] );
			$this->assertSame( '1', get_user_meta( $id, 'user_is_professional', true ) );
			$this->assertEmpty( get_user_meta( $id, 'artist_access_request', true ) );
			$this->assertTrue( extrachill_users_grant_artist_access( $id, 'professional' )['skipped'] );
		}

		public function test_requesting_access_stores_the_action_and_returns_an_approve_link(): void {
			$id = $this->requester();
			if ( ! class_exists( PendingActionHelper::class ) ) {
				$this->markTestSkipped( 'Needs Data Machine to stage and sign approvals.' );
			}
			wp_set_current_user( $id );
			$url = extrachill_users_stage_artist_access_approval( $id, get_userdata( $id ), 'artist' );
			$this->assertStringContainsString( 'resolve-by-token', $url );
			$action_id = get_user_meta( $id, 'artist_access_request', true )['action_id'];
			$action    = \AgentsAPI\AI\Approvals\agents_get_pending_action_store()->get( $action_id );
			$this->assertSame( 'extrachill_artist_access', $action->get_kind() );
			$this->assertSame( array( 'user_id' => $id, 'type' => 'artist' ), $action->get_apply_input() );
			$this->assertSame( 30 * DAY_IN_SECONDS, strtotime( $action->get_expires_at() ) - strtotime( $action->get_created_at() ) );
		}
	}
}
