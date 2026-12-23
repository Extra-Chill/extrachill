<?php
/**
 * Avatar URL snapshot: reads without a site switch, rebuilds, invalidation and backfill.
 *
 * Avatars are real attachments on Community, rendered from the main site
 * through get_avatar() and get_avatar_data().
 *
 * @package ExtraChill\Users
 */

require_once dirname( __DIR__ ) . '/support/fixtures.php';

/**
 * Verify the `ec_avatar_urls` snapshot keeps avatars correct and cheap to render.
 */
class Test_Avatar_Snapshot extends WP_UnitTestCase {
	// phpcs:disable Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.VariableComment.Missing

	private int $community;
	private int $home;
	private int $switches = 0;

	/** Site ID of every attachment URL lookup. */
	private array $lookups = array();

	public static function wpSetUpBeforeClass(): void {
		ec_users_tests_ensure_site( (int) ec_get_blog_id( 'community' ) );
	}

	protected function setUp(): void {
		parent::setUp();
		$this->community = (int) ec_get_blog_id( 'community' );
		$this->home      = get_current_blog_id();
		delete_metadata( 'user', 0, 'custom_avatar_id', '', true );

		add_action(
			'switch_blog',
			function ( $new_blog_id, $prev_blog_id, $context ) {
				$this->switches += 'switch' === $context ? 1 : 0;
			},
			10,
			3
		);
		add_filter(
			'wp_get_attachment_image_src',
			function ( $image ) {
				$this->lookups[] = get_current_blog_id();
				return $image;
			}
		);
	}

	protected function tearDown(): void {
		while ( ms_is_switched() ) {
			restore_current_blog();
		}
		parent::tearDown();
	}

	private function on_community( callable $callback ) {
		switch_to_blog( $this->community );
		try {
			return $callback();
		} finally {
			restore_current_blog();
		}
	}

	/** Store an image attachment with all three snapshot sizes on the current site. */
	private function store_image( array $args = array() ): int {
		$name = strtolower( wp_generate_password( 12, false ) );
		$id   = (int) self::factory()->attachment->create_object(
			'avatars/' . $name . '.jpg',
			0,
			$args + array( 'post_mime_type' => 'image/jpeg' )
		);
		$meta = array(
			'width'  => 2000,
			'height' => 2000,
			'file'   => 'avatars/' . $name . '.jpg',
			'sizes'  => array(),
		);
		foreach ( array(
			'thumbnail' => 150,
			'medium'    => 300,
			'large'     => 1024,
		) as $size => $pixels ) {
			$meta['sizes'][ $size ] = array(
				'file'      => $name . '-' . $size . '.jpg',
				'width'     => $pixels,
				'height'    => $pixels,
				'mime-type' => 'image/jpeg',
			);
		}
		wp_update_attachment_metadata( $id, $meta );
		return $id;
	}

	private function image(): int {
		return $this->on_community( fn (): int => $this->store_image() );
	}

	/** URL of one stored size, built from the upload directory rather than the code under test. */
	private function url( int $attachment_id, string $size ): string {
		return $this->on_community(
			static function () use ( $attachment_id, $size ): string {
				$file = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
				$file = 'full' === $size ? $file : str_replace( '.jpg', '-' . $size . '.jpg', $file );
				return wp_get_upload_dir()['baseurl'] . '/' . $file;
			}
		);
	}

	private function snapshot( int $attachment_id ): array {
		$urls = array();
		foreach ( array( 'thumbnail', 'medium', 'large' ) as $size ) {
			$urls[ $size ] = $this->url( $attachment_id, $size );
		}
		return array(
			'attachment_id' => $attachment_id,
			'urls'          => $urls,
		);
	}

	/** Create a user with an assigned avatar and, optionally, a stored snapshot. */
	private function member( int $attachment_id, ?array $snapshot = null ): int {
		$user_id = (int) self::factory()->user->create();
		update_user_meta( $user_id, 'custom_avatar_id', $attachment_id );
		if ( null !== $snapshot ) {
			update_user_meta( $user_id, EXTRACHILL_USERS_AVATAR_SNAPSHOT_KEY, $snapshot );
		}
		return $user_id;
	}

	private function stored( int $user_id ) {
		return get_user_meta( $user_id, EXTRACHILL_USERS_AVATAR_SNAPSHOT_KEY, true );
	}

	private function reset_counters(): void {
		$this->switches = 0;
		$this->lookups  = array();
	}

	private function assert_gravatar( int $user_id ): void {
		$this->assertStringContainsString( 'gravatar.com', get_avatar_data( $user_id, array( 'size' => 96 ) )['url'] );
	}

	public function test_fresh_snapshot_renders_without_switching(): void {
		$image    = $this->image();
		$snapshot = $this->snapshot( $image );
		$user_id  = $this->member( $image, $snapshot );
		$this->reset_counters();

		$data = get_avatar_data( $user_id, array( 'size' => 96 ) );
		$html = get_avatar( $user_id, 96 );

		$this->assertSame( $snapshot['urls']['thumbnail'], $data['url'] );
		$this->assertTrue( $data['found_avatar'] );
		$this->assertStringContainsString( 'srcset="' . $snapshot['urls']['thumbnail'] . ' 1x, ' . $snapshot['urls']['medium'] . ' 2x"', $html );
		$this->assertSame( 0, $this->switches );
		$this->assertSame( array(), $this->lookups );
	}

	public function test_missing_snapshot_is_written_with_one_switch(): void {
		$image    = $this->image();
		$snapshot = $this->snapshot( $image );
		$user_id  = $this->member( $image );
		$this->reset_counters();

		$data = get_avatar_data( $user_id, array( 'size' => 500 ) );
		get_avatar( $user_id, 96 );

		$this->assertSame( $snapshot['urls']['large'], $data['url'] );
		$this->assertSame( 1, $this->switches );
		$this->assertSame( array( $this->community ), array_values( array_unique( $this->lookups ) ), 'Images are read on Community.' );
		$this->assertSame( $this->home, get_current_blog_id() );
		$this->assertSame( $snapshot, $this->stored( $user_id ) );
		$this->assertSame( $snapshot, extrachill_users_get_avatar_snapshot( $user_id ) );
	}

	public function test_snapshot_of_a_replaced_avatar_is_rebuilt(): void {
		$current  = $this->image();
		$expected = $this->snapshot( $current );
		$user_id  = $this->member( $current, $this->snapshot( $this->image() ) );
		$this->assertNull( extrachill_users_get_avatar_snapshot( $user_id ) );
		$this->reset_counters();

		$this->assertSame( $expected['urls']['medium'], get_avatar_data( $user_id, array( 'size' => 300 ) )['url'] );
		$this->assertSame( 1, $this->switches );
		$this->assertSame( $expected, $this->stored( $user_id ) );
	}

	public function test_unassigned_avatar_clears_the_snapshot_without_switching(): void {
		$image    = $this->image();
		$snapshot = $this->snapshot( $image );
		$user_id  = $this->member( $image, $snapshot );
		delete_user_meta( $user_id, 'custom_avatar_id' );
		$this->reset_counters();

		$this->assertNull( extrachill_users_refresh_avatar_snapshot( $user_id ) );
		$this->assertSame( '', $this->stored( $user_id ) );
		$this->assert_gravatar( $user_id );
		$this->assertSame( 0, $this->switches );

		// Assigning again while already on Community needs no switch either.
		update_user_meta( $user_id, 'custom_avatar_id', $image );
		switch_to_blog( $this->community );
		$this->reset_counters();
		$this->assertSame( $snapshot, extrachill_users_refresh_avatar_snapshot( $user_id ) );
		$this->assertSame( 0, $this->switches );
	}

	public function test_only_community_attachment_changes_invalidate(): void {
		// The same attachment ID exists on both sites.
		$shared    = array( 'import_id' => 900001 );
		$elsewhere = $this->store_image( $shared );
		$image     = $this->on_community( fn (): int => $this->store_image( $shared ) );
		$this->assertSame( $elsewhere, $image );
		$other     = $this->image();
		$snapshot  = $this->snapshot( $image );
		$user_id   = $this->member( $image, $snapshot );
		$other_id  = $this->member( $other, $this->snapshot( $other ) );

		wp_delete_attachment( $elsewhere, true );
		$this->assertSame( $snapshot, $this->stored( $user_id ), 'Deleting an attachment on another site leaves the snapshot.' );

		switch_to_blog( $this->community );
		update_post_meta( $image, '_edit_lock', '1:1' );
		update_post_meta( $image, '_edit_lock', '2:1' );
		$this->assertSame( $snapshot, $this->stored( $user_id ), 'Unrelated attachment meta leaves the snapshot.' );

		$meta          = wp_get_attachment_metadata( $image );
		$meta['width'] = 1900;
		wp_update_attachment_metadata( $image, $meta );
		$this->assertSame( '', $this->stored( $user_id ), 'Image edits clear the snapshot.' );

		extrachill_users_refresh_avatar_snapshot( $user_id );
		$this->assertSame( $snapshot, $this->stored( $user_id ) );
		wp_delete_attachment( $image, true );
		$this->assertSame( '', $this->stored( $user_id ), 'Deleting the avatar image clears the snapshot.' );
		$this->assertIsArray( $this->stored( $other_id ), 'Other members keep their snapshot.' );
	}

	public function test_non_image_avatar_is_remembered_as_unusable(): void {
		$document = $this->on_community(
			static fn (): int => (int) self::factory()->attachment->create_object( 'avatars/notes.pdf', 0, array( 'post_mime_type' => 'application/pdf' ) )
		);
		$user_id  = $this->member( $document );
		$this->reset_counters();

		$this->assert_gravatar( $user_id );
		$this->assertSame( 1, $this->switches );
		$this->assertSame( array(), extrachill_users_get_avatar_snapshot( $user_id )['urls'] );
	}

	public function test_size_outside_the_snapshot_resolves_from_community(): void {
		$image    = $this->image();
		$expected = $this->url( $image, 'full' );
		$this->reset_counters();

		$this->assertSame( $expected, extrachill_get_avatar_url_cached( $image, 'full' ) );
		$this->assertSame( 1, $this->switches );
		$this->assertSame( $this->home, get_current_blog_id() );
	}

	public function test_backfill_is_bounded_and_resumable(): void {
		$images  = array();
		$members = array();
		// Nine members in ID order; the fifth and the last three have no snapshot.
		foreach ( array( true, true, true, true, false, true, false, false, false ) as $fresh ) {
			$image     = $this->image();
			$images[]  = $image;
			$members[] = $this->member( $image, $fresh ? $this->snapshot( $image ) : null );
		}
		$expected = $this->snapshot( $images[8] );
		$this->reset_counters();

		$report = extrachill_users_backfill_avatar_snapshots(
			array(
				'batch_size' => 2,
				'dry_run'    => true,
			)
		);
		$this->assertSame( array( 9, 5, 0, 4 ), array( $report['scanned'], $report['fresh'], $report['written'], $report['would_write'] ) );
		$this->assertSame( 0, $this->switches );
		$this->assertSame( '', $this->stored( $members[6] ), 'A dry run writes nothing.' );

		$report = extrachill_users_backfill_avatar_snapshots(
			array(
				'batch_size' => 2,
				'limit'      => 8,
			)
		);
		$this->assertSame( array( 8, 3, 4 ), array( $report['scanned'], $report['written'], $report['batches'] ) );
		$this->assertSame( 2, $this->switches, 'Only batches that need images switch.' );
		$this->assertSame( $this->home, get_current_blog_id() );
		$this->assertSame( '', $this->stored( $members[8] ), 'Backfill stops at the limit.' );

		$report = extrachill_users_backfill_avatar_snapshots( array( 'batch_size' => 500 ) );
		$this->assertSame( array( 9, 1, 1 ), array( $report['scanned'], $report['written'], $report['batches'] ) );
		$this->assertSame( $expected, $this->stored( $members[8] ) );
	}
}
