<?php
/**
 * Venue claim and invitation security tests.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChill\Users\Teams\TeamInvitationToken;
use ExtraChill\Users\Teams\TeamMembershipRepository;
use ExtraChill\Users\Teams\TeamOnboardingAdapter;
use ExtraChill\Users\Teams\TeamOnboardingRepository;
use ExtraChillEvents\Core\VenueOnboardingAdapter;
use ExtraChillEvents\Tests\Support\GuestListFixtures;

require_once __DIR__ . '/Support/EventsSiteFixtures.php';
require_once __DIR__ . '/Support/GuestListFixtures.php';

/** Covers the onboarding adapters, invited rows and invitation tokens. */
final class VenueOnboardingTest extends WP_UnitTestCase {
	use GuestListFixtures;

	public function test_error_codes_use_the_adapters_own_type(): void {
		foreach ( array( 'venue', 'promoter' ) as $type ) {
			$adapter = new VenueOnboardingAdapter( $type );
			$this->assertSame( $type . '_membership_last_owner', $adapter->error_code( 'team_membership_last_owner' ) );
			$this->assertSame( $type . '_membership_exists', $adapter->error_code( 'team_membership_exists' ) );
			$this->assertSame( $type . '_membership_limit_exceeded', $adapter->error_code( 'team_membership_limit_reached' ) );
			$prefix = 'promoter' === $type ? 'promoter_authority' : 'venue_membership';
			$this->assertSame( $prefix . '_transaction_failed', $adapter->error_code( 'team_membership_transaction_failed' ) );
			$this->assertSame( $prefix . '_commit_uncertain', $adapter->error_code( 'team_membership_commit_uncertain' ) );
		}
	}

	/** The extracted store delegates the anchor lock and rolls back adapter failures. */
	public function test_generic_repository_uses_adapter_lock_and_error_namespace(): void {
		$adapter = new class() implements TeamOnboardingAdapter {
			/** @var array[] Team checks as (team ID, locked). */
			public $checks = array();
			public function team_type(): string {
				return 'artist';
			}
			public function operations(): array {
				return array( 'invitations', 'claims' );
			}
			public function check_team( int $id, bool $lock ) {
				$this->checks[] = array( $id, $lock );
				return new WP_Error( 'artist_anchor_unavailable', 'Unavailable' );
			}
			public function authorize( int $actor, int $id ) {
				return $actor > 0 && $id > 0;
			}
			public function authorize_locked( int $actor, int $id, array $members ) {
				return $actor > 0 && $id > 0 && is_array( $members );
			}
			public function accepted_url( int $team_id, bool $accepted ): string {
				return $accepted ? (string) $team_id : '';
			}
			public function registration_source(): string {
				return 'artist_invitation';
			}
			public function invitation_email( array $invitation, string $token ) {
				return array( $invitation, $token );
			}
			public function error_code( string $code ): string {
				return str_replace( 'team', 'artist', $code );
			}
			public function public_record( array $record ): array {
				return $record;
			}
		};
		$queries = array();
		$record  = static function ( $query ) use ( &$queries ) {
			$queries[] = $query;
			return $query;
		};
		add_filter( 'query', $record, 1 );
		$result = ( new TeamOnboardingRepository( $adapter ) )->list_invitations( 1, 42 );
		remove_filter( 'query', $record, 1 );

		$this->assertWPError( $result );
		$this->assertSame( 'artist_anchor_unavailable', $result->get_error_code() );
		$this->assertSame( array( array( 42, true ) ), $adapter->checks );
		$this->assertSame( array( 'START TRANSACTION', 'ROLLBACK' ), $queries );
	}

	/** All onboarding types preserve invited rows without treating them as active. */
	public function test_invited_membership_rows_preserve_typed_identifiers(): void {
		$repository = new TeamMembershipRepository();
		foreach ( array(
			'artist'   => 'artist_id',
			'venue'    => 'venue_term_id',
			'promoter' => 'promoter_term_id',
		) as $type => $key ) {
			$this->add_team_member( $type, 42, 7, false, 'invited' );
			$membership = $repository->get( $type, 42, 7 );
			$this->assertIsArray( $membership );
			$this->assertSame( 42, $membership[ $key ] );
			$this->assertSame( 'invited', $membership['status'] );
			$this->assertSame( array(), $repository->term_ids( $type, array( 'status' => 'active' ) ) );
		}
	}

	/** The typed artist key becomes the canonical storage key on insert. */
	public function test_artist_invited_row_is_inserted_with_canonical_team_id(): void {
		global $wpdb;
		$this->add_team_member( 'artist', 42, 7, false, 'invited' );
		$stored = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE user_id = 7', TeamMembershipRepository::table() ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Reads stored state.
		$this->assertSame( array( '42', 'artist', 'invited' ), array( $stored['team_id'], $stored['team_type'], $stored['status'] ) );
		$this->assertArrayNotHasKey( 'artist_id', $stored );
		$this->assertArrayNotHasKey( 'artist_term_id', $stored );
	}

	public function test_artist_adapter_authority_requires_active_membership_not_ownership(): void {
		if ( ! class_exists( \ExtraChillArtistPlatform\ArtistOnboardingAdapter::class ) ) {
			// The artist platform is mounted here but not active.
			require_once WP_PLUGIN_DIR . '/extrachill-artist-platform/inc/artist-profiles/roster/ArtistOnboardingAdapter.php';
		}
		$adapter = new \ExtraChillArtistPlatform\ArtistOnboardingAdapter();
		$member  = $this->create_user();
		$other   = $this->create_user();
		$row     = static fn( string $status, bool $is_owner ): array => array(
			array(
				'user_id'  => $member,
				'status'   => $status,
				'is_owner' => $is_owner,
			),
		);
		$this->assertSame( array( 'invitations' ), $adapter->operations() );
		foreach ( array( 'invited', 'revoked' ) as $status ) {
			$this->assertPermissionDenied( $adapter->authorize_locked( $member, 42, $row( $status, true ) ) );
		}
		$this->assertTrue( $adapter->authorize_locked( $member, 42, $row( 'active', false ) ) );
		$this->assertPermissionDenied( $adapter->authorize_locked( $other, 42, $row( 'active', false ) ) );
		$this->assertSame( 'artist_invitation', $adapter->registration_source() );
		$this->assertSame( 'invalid_artist_invitation', $adapter->error_code( 'invalid_team_invitation' ) );
	}

	private function assertPermissionDenied( $result ): void {
		$this->assertWPError( $result );
		$this->assertSame( 'permission_denied', $result->get_error_code() );
	}

	public function test_generic_accept_route_dispatches_failure_to_selected_adapter(): void {
		$adapter = new class() extends VenueOnboardingAdapter {
			public function accepted_url( int $team_id, bool $accepted ): string {
				return 'selected:' . $team_id . ':' . ( $accepted ? 'accepted' : 'failed' );
			}
		};
		add_filter(
			'extrachill_users_team_onboarding_adapters',
			static function ( $adapters ) use ( $adapter ) {
				$adapters['venue'] = $adapter;
				return $adapters;
			},
			99
		);
		$venue   = $this->create_term( 'venue', 'The Royal American' );
		$user    = $this->create_user();
		$request = array(
			'team_type' => 'venue',
			'team_id'   => $venue,
		);
		$this->assertSame( "selected:$venue:failed", ec_users_team_invitation_target( $request, $user ) );
		$this->assertNull( ( new TeamMembershipRepository() )->get( 'venue', $venue, $user ) );
		$this->assertWPError( ec_users_team_invitation_target( array( 'team_type' => 'unknown' ), $user ) );
	}

	private function invitation( array $overrides = array() ): array {
		return array_merge(
			array(
				'public_id'     => '18b61ee7-9965-43b3-b6af-df4b6b10f24f',
				'team_type'     => 'venue',
				'team_id'       => 55,
				'user_id'       => 7,
				'is_owner'      => false,
			),
			$overrides
		);
	}

	public function test_tokens_are_strong_hashed_and_exactly_bound(): void {
		$tokens     = new TeamInvitationToken();
		$token      = $tokens->generate();
		$invitation = $this->invitation();
		$hash       = $tokens->hash( $token, $invitation );

		$this->assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $token );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $hash );
		$this->assertNotSame( $token, $hash );
		$this->assertTrue( $tokens->verify( $token, $invitation, $hash ) );
		$this->assertFalse( $tokens->verify( $token, $this->invitation( array( 'team_id' => 56 ) ), $hash ) );
		$this->assertFalse( $tokens->verify( $token, $this->invitation( array( 'user_id' => 8 ) ), $hash ) );
		$this->assertFalse( $tokens->verify( $token, $this->invitation( array( 'is_owner' => true ) ), $hash ) );
	}

	public function test_token_cannot_cross_team_types_with_the_same_term_id(): void {
		$tokens   = new TeamInvitationToken();
		$token    = $tokens->generate();
		$venue    = $this->invitation();
		$promoter = array_merge( $venue, array( 'team_type' => 'promoter' ) );
		$this->assertFalse( $tokens->verify( $token, $promoter, $tokens->hash( $token, $venue ) ) );
	}

	public function test_rotation_invalidates_the_previous_token(): void {
		$tokens     = new TeamInvitationToken();
		$invitation = $this->invitation();
		$old_token  = $tokens->generate();
		$new_token  = $tokens->generate();
		$new_hash   = $tokens->hash( $new_token, $invitation );

		$this->assertNotSame( $old_token, $new_token );
		$this->assertFalse( $tokens->verify( $old_token, $invitation, $new_hash ) );
		$this->assertTrue( $tokens->verify( $new_token, $invitation, $new_hash ) );
	}

	public function test_legacy_binding_hash_is_unchanged_by_users_extraction(): void {
		$tokens = new TeamInvitationToken();
		$token  = str_repeat( 'a', 64 );
		$grant  = $this->invitation();
		$expected = hash_hmac( 'sha256', $token . '|' . $grant['public_id'] . '|venue|55|7|member', wp_salt( 'auth' ) );
		$this->assertSame( $expected, $tokens->hash( $token, $grant ) );
	}

	public function test_token_hash_does_not_expose_binding_values(): void {
		$tokens     = new TeamInvitationToken();
		$token      = $tokens->generate();
		$invitation = $this->invitation();
		$hash       = $tokens->hash( $token, $invitation );

		$this->assertSame( 64, strlen( $hash ) );
		$this->assertNotSame( hash( 'sha256', $token ), $hash );
		$this->assertTrue( $tokens->verify( $token, $invitation, $hash ) );
	}
}
