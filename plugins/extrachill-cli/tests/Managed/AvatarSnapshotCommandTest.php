<?php
/**
 * `wp extrachill users avatar-snapshot backfill` over real avatars on the community site.
 *
 * @package ExtraChill\CLI
 */

namespace ExtraChill\CLI\Tests\Managed;

use ExtraChill\CLI\Commands\Users\AvatarSnapshotCommand;
use ExtraChill\CLI\Tests\Support\CommandTestCase;

require_once dirname( __DIR__ ) . '/support/CommandTestCase.php';

final class AvatarSnapshotCommandTest extends CommandTestCase {

	/** @var int[] Users with an avatar; only the first has a snapshot. */
	private array $members = array();

	protected static function network_site_keys(): array {
		return array( 'community' );
	}

	public function set_up(): void {
		parent::set_up();
		self::factory()->user->create(); // Has no avatar, so it is never scanned.
		$this->members = array( $this->create_member(), $this->create_member(), $this->create_member() );
		extrachill_users_refresh_avatar_snapshot( $this->members[0] );
	}

	/** Create a user whose avatar is an image on the community site. */
	private function create_member(): int {
		$user_id = self::factory()->user->create();
		$file    = "avatars/member-{$user_id}.jpg";
		switch_to_blog( (int) ec_get_blog_id( 'community' ) );
		$avatar_id = self::factory()->attachment->create_object(
			$file,
			0,
			array(
				'post_mime_type' => 'image/jpeg',
				'post_type'      => 'attachment',
			)
		);
		wp_update_attachment_metadata(
			$avatar_id,
			array(
				'width'  => 100,
				'height' => 100,
				'file'   => $file,
				'sizes'  => array(),
			)
		);
		restore_current_blog();
		update_user_meta( $user_id, 'custom_avatar_id', $avatar_id );
		return $user_id;
	}

	private function backfill( array $assoc_args = array() ): void {
		$this->run_cli( static fn() => ( new AvatarSnapshotCommand() )->backfill( array(), $assoc_args ) );
	}

	/** @return int[] Members who have a current snapshot. */
	private function members_with_snapshot(): array {
		return array_values( array_filter( $this->members, 'extrachill_users_get_avatar_snapshot' ) );
	}

	public function test_a_dry_run_reports_json_and_writes_nothing(): void {
		$this->backfill(
			array(
				'batch-size' => '25',
				'limit'      => '50',
				'dry-run'    => true,
				'format'     => 'json',
			)
		);

		$this->assertSame(
			array( '{"scanned":3,"fresh":1,"written":0,"would_write":2,"batches":1,"dry_run":true}' ),
			$this->cli->output
		);
		$this->assertSame( array( $this->members[0] ), $this->members_with_snapshot() );
	}

	public function test_batch_size_and_limit_bound_the_scan(): void {
		$this->backfill(
			array(
				'batch-size' => '1',
				'limit'      => '2',
				'format'     => 'json',
			)
		);

		$this->assertSame(
			array( '{"scanned":2,"fresh":1,"written":1,"would_write":0,"batches":2,"dry_run":false}' ),
			$this->cli->output
		);
		$this->assertSame( array( $this->members[0], $this->members[1] ), $this->members_with_snapshot() );
	}

	public function test_by_default_every_avatar_is_written_in_batches_of_100(): void {
		$batches = array();
		add_action(
			'pre_get_users',
			static function ( \WP_User_Query $query ) use ( &$batches ): void {
				if ( 'custom_avatar_id' === $query->get( 'meta_key' ) ) {
					$batches[] = $query->get( 'number' );
				}
			}
		);

		$this->backfill();

		$this->assertSame( array( 100 ), $batches );
		$this->assertSame(
			array(
				'scanned'     => '3',
				'fresh'       => '1',
				'written'     => '2',
				'would_write' => '0',
				'batches'     => '1',
				'dry_run'     => 'no',
			),
			array_column( $this->cli->tables()[0], 'Value', 'Field' )
		);
		$this->assertSame( 'Success: Wrote 2 avatar snapshot(s).', end( $this->cli->output ) );
		$this->assertSame( $this->members, $this->members_with_snapshot() );
		foreach ( $this->members as $member ) {
			$this->assertStringEndsWith( "member-{$member}.jpg", extrachill_users_get_avatar_snapshot( $member )['urls']['thumbnail'] );
		}
	}

	public function test_a_dry_run_table_counts_what_would_be_written(): void {
		$this->backfill( array( 'dry-run' => true ) );

		$this->assertSame( 'yes', array_column( $this->cli->tables()[0], 'Value', 'Field' )['dry_run'] );
		$this->assertSame( 'Success: Dry run: 2 snapshot(s) would be written.', end( $this->cli->output ) );
	}
}
