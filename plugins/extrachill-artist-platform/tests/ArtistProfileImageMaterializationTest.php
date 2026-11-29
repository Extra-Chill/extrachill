<?php
/** Cross-blog profile image regression coverage. */
require_once __DIR__ . '/support/base-test-case.php';
require_once dirname( __DIR__ ) . '/inc/core/actions/profile-image.php';

final class ArtistProfileImageMaterializationTest extends EC_Artist_Platform_TestCase {
	/** @var int[] Sites created by this test. */
	private $created_blogs = array();

	/**
	 * Create a site whose tables are dropped after the test.
	 *
	 * Site tables are created with DDL, which the per-test transaction does not
	 * roll back. Without dropping them, a later test that is handed the same
	 * blog ID inherits the previous test's attachments (including materialized
	 * copies tagged with _ec_source_attachment) and the copy lookup finds them.
	 */
	private function isolated_blog(): int {
		$blog_id               = (int) self::factory()->blog->create();
		$this->created_blogs[] = $blog_id;
		return $blog_id;
	}

	protected function tearDown(): void {
		global $wpdb;
		foreach ( $this->created_blogs as $blog_id ) {
			// Drop the tables directly: on some runtimes the site row is already
			// gone here (wp_delete_site() reports site_not_exist) while its tables
			// remain, so the blog ID is handed out again with stale rows.
			$prefix = $wpdb->get_blog_prefix( $blog_id );
			foreach ( $wpdb->tables( 'blog', false ) as $table ) {
				$wpdb->query( "DROP TABLE IF EXISTS `{$prefix}{$table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery -- test teardown of fixture site tables.
			}
		}
		$this->created_blogs = array();
		parent::tearDown();
	}

	/** Real image attachment with a stable local file. */
	private function image( $contents = null ) {
		$temp = wp_tempnam( 'avatar.png' );
		$file = $temp . '.png';
		unlink( $temp );
		file_put_contents( $file, $contents ?? base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aF1sAAAAASUVORK5CYII=' ) );
		$id = wp_insert_attachment( array( 'post_title' => 'Avatar', 'post_mime_type' => 'image/png', 'post_status' => 'inherit' ), $file );
		update_attached_file( $id, $file );
		return $id;
	}

	public function test_cross_blog_copy_is_local_and_idempotent() {
		$source_blog = get_current_blog_id();
		$source = $this->image();
		$file = get_attached_file( $source );
		$destination = $this->isolated_blog();
		switch_to_blog( $destination );
		try {
			$local = ec_artist_materialize_profile_image( $source_blog, $source );
			$this->assertNotWPError( $local );
			$this->assertTrue( wp_attachment_is_image( $local ) );
			$this->assertSame( hash_file( 'sha256', $file ), hash_file( 'sha256', get_attached_file( $local ) ) );
			$this->assertSame( $source_blog . ':' . $source, get_post_meta( $local, '_ec_source_attachment', true ) );
			$this->assertSame( $local, ec_artist_materialize_profile_image( $source_blog, $source ) );
			$this->assertSame( $local, ec_artist_materialize_profile_image( $source_blog, $source, $local, false ) );
		} finally {
			restore_current_blog();
		}
		$this->assertSame( $source, ec_artist_materialize_profile_image( $destination, $local ) );
		$this->assertSame( $source_blog, get_current_blog_id() );
	}

	public function test_artist_ability_leaves_page_image_alone_and_page_settings_use_local_media() {
		if ( ! function_exists( 'ec_get_link_page_storage_blog_id' ) ) {
			$this->markTestSkipped( 'Requires the standalone Link Pages storage runtime.' );
		}
		$this->ec_require_mysql_advisory_locks();
		$artist = $this->create_artist_profile( 'Cross blog avatar' );
		$storage = $this->isolated_blog();
		$this->ec_inject_filter( 'ec_link_page_storage_blog_id', static function () use ( $storage ) { return $storage; } );
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		grant_super_admin( $user );
		wp_set_current_user( $user );
		switch_to_blog( $storage );
		try {
			$page = wp_insert_post( array( 'post_type' => ec_link_page_post_type(), 'post_status' => 'publish', 'post_title' => 'Avatar page' ) );
			$this->assertNotWPError( ec_assign_link_page_owner( $page, \ExtraChillArtistPlatform\Artist_Link_Pages::owner_reference( $artist ) ) );
		} finally {
			restore_current_blog();
		}
		switch_to_blog( $this->artist_blog_id() );
		try {
			$source = $this->image();
			$result = extrachill_artist_platform_ability_update_artist( array( 'artist_id' => $artist, 'profile_image_id' => $source ) );
			$this->assertNotWPError( $result );
			$current = ec_read_link_page_persistence( $page );
			$this->assertNotWPError( $current );
			$this->assertSame( 0, $current['profile_image_id'] );
			$this->assertSame( $source, (int) get_post_thumbnail_id( $artist ) );
		} finally {
			restore_current_blog();
		}
		switch_to_blog( $storage );
		try {
			$page_image = $this->image();
			$saved = extrachill_artist_platform_ability_save_link_page_settings( array( 'artist_id' => $artist, 'profile_image_id' => $page_image ) );
			$this->assertNotWPError( $saved );
			$this->assertSame( $page_image, ec_read_link_page_persistence( $page )['profile_image_id'] );
			$artist_image = ec_artist_profile_thumbnail( $artist );
			$this->assertNotWPError( $artist_image );
			$this->assertSame( $page_image, ec_artist_materialize_profile_image( $this->artist_blog_id(), $artist_image ) );
			$cleared = extrachill_artist_platform_ability_save_link_page_settings( array( 'artist_id' => $artist, 'profile_image_id' => 0 ) );
			$this->assertNotWPError( $cleared );
			$this->assertSame( 0, ec_artist_profile_thumbnail( $artist ) );
			$this->assertSame( 0, ec_read_link_page_persistence( $page )['profile_image_id'] );
		} finally {
			restore_current_blog();
			revoke_super_admin( $user );
		}
	}

	public function test_link_page_creation_seeds_the_artist_title_bio_and_photo_once() {
		if ( ! function_exists( 'ec_get_link_page_storage_blog_id' ) ) {
			$this->markTestSkipped( 'Requires the standalone Link Pages storage runtime.' );
		}
		$this->ec_require_mysql_advisory_locks();
		$bio     = "First paragraph.\n\nSecond paragraph.";
		$artist  = $this->create_artist_profile( 'Photo first band', array( 'post_content' => $bio ) );
		$storage = $this->isolated_blog();
		$this->ec_inject_filter( 'ec_link_page_storage_blog_id', static function () use ( $storage ) { return $storage; } );
		switch_to_blog( $this->artist_blog_id() );
		try {
			$source = $this->image();
			set_post_thumbnail( $artist, $source );
			$page = ec_create_link_page( $artist );
			$this->assertNotWPError( $page );
			$current = ec_read_link_page_persistence( (int) $page );
			$this->assertNotWPError( $current );
			$this->assertSame( 'Photo first band', $current['display_title'] );
			$this->assertSame( $bio, $current['bio'] );
			$local = (int) $current['profile_image_id'];
			$this->assertGreaterThan( 0, $local );

			$this->assertNotWPError( ec_artist_save_link_page_fields( $page, array( 'bio' => '' ) ) );
			wp_update_post( array( 'ID' => $artist, 'post_title' => 'Renamed band', 'post_content' => 'Edited artist bio.' ) );
			set_post_thumbnail( $artist, $this->image() );
			do_action( 'ec_artist_platform_sync', $artist );
			$this->assertSame( $page, ec_create_link_page( $artist ) );
			$unchanged = ec_read_link_page_persistence( $page );
			$this->assertSame( '', $unchanged['bio'] );
			$this->assertSame( 'Photo first band', $unchanged['display_title'] );
			$this->assertSame( $local, $unchanged['profile_image_id'] );
		} finally {
			restore_current_blog();
		}
		switch_to_blog( $storage );
		try {
			$this->assertSame( $this->artist_blog_id() . ':' . $source, get_post_meta( $local, '_ec_source_attachment', true ) );
		} finally {
			restore_current_blog();
		}
	}

	public function test_content_backfill_is_read_only_by_default_and_preserves_existing_values() {
		if ( ! function_exists( 'ec_get_link_page_storage_blog_id' ) ) {
			$this->markTestSkipped( 'Requires the standalone Link Pages storage runtime.' );
		}
		$this->ec_require_mysql_advisory_locks();
		$bio     = "Owner first paragraph.\n\nOwner second paragraph.";
		$artist  = $this->create_artist_profile( 'Legacy bio', array( 'post_content' => $bio ) );
		$other   = $this->create_artist_profile( 'Own bio', array( 'post_content' => $bio ) );
		$storage = $this->isolated_blog();
		$this->ec_inject_filter( 'ec_link_page_storage_blog_id', static function () use ( $storage ) { return $storage; } );
		$source = ec_with_blog( $this->artist_blog_id(), function () use ( $artist, $other ) {
			$id = $this->image();
			set_post_thumbnail( $artist, $id );
			set_post_thumbnail( $other, $id );
			return $id;
		} );
		ec_with_blog( $storage, function () use ( $artist, $other, $source, $bio ) {
			$page = ec_create_owned_link_page( \ExtraChillArtistPlatform\Artist_Link_Pages::owner_reference( $artist ), 'Legacy bio', 'legacy-bio' );
			$own  = ec_create_owned_link_page( \ExtraChillArtistPlatform\Artist_Link_Pages::owner_reference( $other ), 'Own bio', 'own-bio' );
			$this->assertNotWPError( $page );
			$this->assertNotWPError( $own );
			$own_image = $this->image();
			$this->assertNotWPError( ec_artist_save_link_page_fields( $own, array( 'display_title' => 'Page title', 'bio' => 'Page bio', 'profile_image_id' => $own_image ) ) );

			$expected = array( $page => array( 'display_title', 'bio', 'profile_image_id' ) );
			$preview  = ec_artist_backfill_link_page_content();
			$this->assertSame( $expected, $preview['changes'] );
			$this->assertSame( array(), $preview['errors'] );
			$this->assertSame( '', ec_read_link_page_persistence( $page )['bio'] );
			$this->assertSame( '', get_post_meta( $page, '_link_page_display_title', true ) );
			$this->assertSame( 0, ec_read_link_page_persistence( $page )['profile_image_id'] );

			$applied = ec_artist_backfill_link_page_content( true );
			$this->assertSame( $expected, $applied['changes'] );
			$this->assertSame( array(), $applied['errors'] );
			$data = ec_read_link_page_persistence( $page );
			$this->assertSame( $bio, $data['bio'] );
			$this->assertSame( 'Legacy bio', get_post_meta( $page, '_link_page_display_title', true ) );
			$this->assertSame( 'Page title', ec_read_link_page_persistence( $own )['display_title'] );
			$this->assertSame( $this->artist_blog_id() . ':' . $source, get_post_meta( $data['profile_image_id'], '_ec_source_attachment', true ) );
			$this->assertSame( 'Page bio', ec_read_link_page_persistence( $own )['bio'] );
			$this->assertSame( $own_image, ec_read_link_page_persistence( $own )['profile_image_id'] );
			$this->assertSame( array( 'changes' => array(), 'errors' => array(), 'next_offset' => null ), ec_artist_backfill_link_page_content( true ) );
		} );
	}

	public function test_collision_is_not_reused_and_migration_copy_is_adopted() {
		$source_blog = get_current_blog_id();
		$source = $this->image();
		$destination = $this->isolated_blog();
		switch_to_blog( $destination );
		try {
			$collision = $this->image( 'unrelated image bytes' );
			$this->assertSame( 0, ec_artist_materialize_profile_image( $source_blog, $source, $collision, false ) );
			$local = ec_artist_materialize_profile_image( $source_blog, $source, $collision );
			$this->assertNotWPError( $local );
			$this->assertNotSame( $collision, $local );
			delete_post_meta( $local, '_ec_source_attachment' );
			$this->assertSame( $local, ec_artist_materialize_profile_image( $source_blog, $source, $local ) );
			$this->assertSame( 0, ec_artist_materialize_profile_image( $source_blog, 0, $local ) );
			$this->assertWPError( ec_artist_materialize_profile_image( $source_blog, PHP_INT_MAX ) );
		} finally {
			restore_current_blog();
		}
		$this->assertSame( $source_blog, get_current_blog_id() );
	}
}
