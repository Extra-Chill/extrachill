<?php
/**
 * Repository transaction-lock contract tests.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChill\Users\Teams\TeamMembershipRepository;
use ExtraChillEvents\Core\PromoterAuthorityRepository;
use ExtraChillEvents\Core\VenueMembershipRepository;
use ExtraChillEvents\Tests\Support\GuestListFixtures;

require_once __DIR__ . '/Support/EventsSiteFixtures.php';
require_once __DIR__ . '/Support/GuestListFixtures.php';

/** Tests raw lock results and database failures without owning the transaction. */
final class VenueMembershipLockTest extends WP_UnitTestCase {
	use GuestListFixtures;

	/** Record the team membership statements a callback runs. */
	private function record_statements( callable $callback ): array {
		$statements = array();
		$filter     = static function ( $query ) use ( &$statements ) {
			if ( str_contains( $query, TeamMembershipRepository::table() ) ) {
				$statements[] = $query;
			}
			return $query;
		};
		add_filter( 'query', $filter, 1 );
		$callback();
		remove_filter( 'query', $filter, 1 );
		return $statements;
	}

	/** Read one stored row, whatever its team type. */
	private function stored( string $type, int $team, int $user ): array {
		global $wpdb;
		return (array) $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE team_type = %s AND team_id = %d AND user_id = %d', TeamMembershipRepository::table(), $type, $team, $user ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Reads stored state.
	}

	/** Both lock methods preserve database error details. */
	public function test_lock_database_errors(): void {
		$repository = new VenueMembershipRepository();
		foreach ( array(
			static fn() => $repository->lock_for_venue( 55 ),
			static fn() => $repository->lock_member( 55, 22 ),
		) as $lock ) {
			$this->fail_query( '/ec_team_members .*FOR UPDATE$/' );
			$error = $lock();
			$this->assertWPError( $error );
			$this->assertSame( 'venue_membership_read_failed', $error->get_error_code() );
			$this->assertSame( 'Venue memberships could not be locked.', $error->get_error_message() );
			$this->assertStringContainsString( 'ec_simulated_failure', $error->get_error_data()['database_error'] );
		}
	}

	/** Each lock covers exactly its own venue or member rows, in ID order. */
	public function test_locks_select_only_the_requested_rows(): void {
		$this->add_team_member( 'venue', 55, 22, true );
		$this->add_team_member( 'venue', 55, 21, false );
		$this->add_team_member( 'venue', 56, 22, true );
		$this->add_team_member( 'promoter', 55, 23, true );

		$repository = new VenueMembershipRepository();
		$venue      = array();
		$member     = array();
		$statements = $this->record_statements(
			static function () use ( $repository, &$venue, &$member ): void {
				$venue  = $repository->lock_for_venue( 55 );
				$member = $repository->lock_member( 55, 22 );
			}
		);

		$this->assertSame( array( 22, 21 ), array_map( 'intval', array_column( $venue, 'user_id' ) ) );
		$this->assertSame( array( 22 ), array_map( 'intval', array_column( $member, 'user_id' ) ) );
		$this->assertSame( array( 55 ), array_map( 'intval', array_column( $member, 'venue_term_id' ) ) );
		$this->assertCount( 2, $statements );
		foreach ( $statements as $statement ) {
			$this->assertStringEndsWith( 'ORDER BY id ASC FOR UPDATE', $statement );
		}
	}

	/** Team membership storage is reachable only through its repository and schema. */
	public function test_membership_storage_boundary(): void {
		$owners = array( 'TeamMembershipRepository.php' );
		foreach ( array( dirname( __DIR__ ), dirname( __DIR__, 2 ) . '/extrachill-booking', dirname( __DIR__, 2 ) . '/extrachill-users' ) as $root ) {
			$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root ) );
			foreach ( $files as $file ) {
				$path = $file->getPathname();
				if ( 'php' !== $file->getExtension() || str_contains( $path, '/tests/' ) || str_contains( $path, '/vendor/' ) ) {
					continue;
				}
				$source = file_get_contents( $path );
				$this->assertStringNotContainsString( 'memberships_table(', $source, $path );
				if ( ! in_array( $file->getFilename(), $owners, true ) && ! str_ends_with( $path, '/extrachill-users/inc/teams/db.php' ) ) {
					$this->assertDoesNotMatchRegularExpression( '/ec_(team|venue|promoter)_members/', $source, $path );
				}
			}
		}
	}

	/** Reads and writes for one team type never touch another type's rows for the same IDs. */
	public function test_team_type_isolation(): void {
		$repository = new TeamMembershipRepository();
		$types      = array( 'venue', 'promoter', 'artist' );
		foreach ( $types as $type ) {
			$this->add_team_member( $type, 55, 22, true );
		}
		foreach ( $types as $position => $type ) {
			$others     = array_diff( $types, array( $type ) );
			$before     = array_map( fn( $other ) => $this->stored( $other, 55, 22 ), $others );
			$id_key     = $repository->id_key( $type );
			$new_user   = 100 + $position;
			$statements = $this->record_statements(
				function () use ( $repository, $type, $id_key, $new_user ): void {
					$reads = array(
						array( $repository->get( $type, 55, 22 ) ),
						$repository->lock_team( $type, 55, 10 ),
						$repository->lock_member( $type, 55, 22 ),
						$repository->select( $type, array( 'user_id' => 22 ), 'id ASC', null, true ),
						$repository->select(
							$type,
							array(
								'term'     => 55,
								'is_owner' => true,
							),
							'id ASC',
							10
						),
						$repository->list_team( $type, 55, array( 'is_owner' => true ), 10, 0, 22 ),
					);
					foreach ( $reads as $rows ) {
						$this->assertCount( 1, $rows );
						$this->assertSame( 55, (int) $rows[0][ $id_key ] );
					}
					$this->assertSame( array(), $repository->select( $type, array( 'user_id' => 22 ), 'id ASC', 10, false, 5 ) );
					$this->assertSame( array( 55 ), $repository->term_ids( $type, array( 'status' => 'active' ) ) );
					if ( 'venue' === $type ) {
						( new VenueMembershipRepository() )->has_active_venue_for_user( 22 );
					} elseif ( 'promoter' === $type ) {
						( new PromoterAuthorityRepository() )->has_active_organization_for_user( 22 );
					}
					$this->assertSame( 1, $repository->mutate( $type, 55, 22, 1, false, false, 9 ) );
					$this->assertSame( 1, $repository->insert( $type, $repository->new_row( $type, 55, $new_user, false, 9 ) ) );
					$this->assertSame( 1, $repository->update( $type, 55, 22, 2, array( 'status' => 'paused' ) ) );
				}
			);
			foreach ( $statements as $statement ) {
				$pattern = str_starts_with( $statement, 'INSERT' ) ? "/, '{$type}', '55'\\)$/" : "/(^|\\.| )`?team_type`? = '{$type}'/";
				$this->assertMatchesRegularExpression( $pattern, $statement );
			}
			$this->assertCount( 'artist' === $type ? 11 : 12, $statements );
			$this->assertSame( array( '0', 'paused' ), array( $this->stored( $type, 55, 22 )['is_owner'], $this->stored( $type, 55, 22 )['status'] ) );
			$this->assertSame( $before, array_map( fn( $other ) => $this->stored( $other, 55, 22 ), $others ) );
			foreach ( $others as $other ) {
				$this->assertSame( array(), $this->stored( $other, 55, $new_user ) );
			}
		}
		$this->expectException( InvalidArgumentException::class );
		$repository->lock_team( 'unsupported', 55 );
	}

	/** Shared hydration preserves typed keys, status rules and nullable revokers. */
	public function test_shared_typed_hydration(): void {
		$repository = new TeamMembershipRepository();
		$row        = array(
			'id'                 => '1',
			'venue_term_id'      => '55',
			'promoter_term_id'   => '55',
			'artist_id'          => '55',
			'user_id'            => '22',
			'is_owner'           => '1',
			'status'             => 'active',
			'version'            => '3',
			'created_by_user_id' => '9',
			'revoked_at'         => '',
			'revoked_by_user_id' => '9',
		);
		foreach ( array( 'venue', 'promoter', 'artist' ) as $type ) {
			$hydrated = $repository->hydrate_rows( $type, array( $row ) );
			$this->assertSame( 55, $hydrated[0][ 'artist' === $type ? 'artist_id' : $type . '_term_id' ] );
			$this->assertSame( 3, $hydrated[0]['version'] );
			$this->assertTrue( $hydrated[0]['is_owner'] );
			$this->assertNull( $hydrated[0]['revoked_at'] );
			$corrupt             = $row;
			$corrupt['is_owner'] = '2';
			$this->assertSame( $type . '_membership_corrupt_owner', $repository->hydrate_rows( $type, array( $row, $corrupt ) )->get_error_code() );
		}
		$this->assertSame( 9, $repository->hydrate( 'promoter', $row )['revoked_by_user_id'] );
		$row['status'] = 'invited';
		foreach ( array( 'venue', 'promoter', 'artist' ) as $type ) {
			$this->assertSame( 'invited', $repository->hydrate( $type, $row )['status'] );
		}
		$row['status'] = 'unknown';
		$this->assertSame( 'promoter_membership_corrupt_status', $repository->hydrate( 'promoter', $row )->get_error_code() );
	}

	/** Shared writes always bind the natural key and expected version. */
	public function test_shared_write_version_guard(): void {
		$repository = new TeamMembershipRepository();
		foreach ( array( 'venue', 'promoter' ) as $type ) {
			$this->add_team_member( $type, 55, 22, true );
			$this->add_team_member( $type, 55, 23, true );
			$original = $this->stored( $type, 55, 22 );
			$this->assertSame( 0, $repository->mutate( $type, 55, 22, 3, false, false, 9 ) );
			$this->assertSame( 0, $repository->mutate( $type, 55, 22, 3, null, true, 9 ) );
			$this->assertSame( $original, $this->stored( $type, 55, 22 ) );

			$this->assertSame( 1, $repository->mutate( $type, 55, 22, 1, false, false, 9 ) );
			$changed = $this->stored( $type, 55, 22 );
			$this->assertSame( array( '0', '2', 'active' ), array( $changed['is_owner'], $changed['version'], $changed['status'] ) );

			$this->assertSame( 1, $repository->mutate( $type, 55, 22, 2, null, true, 9 ) );
			$revoked = $this->stored( $type, 55, 22 );
			$this->assertSame( array( '3', 'revoked', '9' ), array( $revoked['version'], $revoked['status'], $revoked['revoked_by_user_id'] ) );
			$this->assertNotEmpty( $revoked['revoked_at'] );
			$this->assertSame( '1', $this->stored( $type, 55, 23 )['version'] );
		}
	}

	/** Empty membership ranges are successful locks, not database errors. */
	public function test_empty_lock_results(): void {
		$repository = new VenueMembershipRepository();
		$this->assertSame( array(), $repository->lock_for_venue( 99999 ) );
		$this->assertSame( array(), $repository->lock_member( 99999, 99999 ) );
	}
}
