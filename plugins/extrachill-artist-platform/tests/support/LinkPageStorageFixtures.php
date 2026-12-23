<?php
/**
 * An artist whose Link Page is stored on another site, as in production.
 *
 * @package ExtraChillArtistPlatform
 */

/**
 * Shared by the Link Page save, read and preview tests.
 */
trait LinkPageStorageFixtures {

	/**
	 * Link Page storage site, distinct from the artist site.
	 *
	 * @var int
	 */
	private int $storage_blog_id = 0;

	/** Store Link Pages on the Events site, the harness's third real site. */
	private function use_separate_link_page_storage(): void {
		$this->storage_blog_id = (int) ec_get_blog_id( 'events' );
		$storage_blog_id       = $this->storage_blog_id;
		$this->ec_inject_filter( 'ec_link_page_storage_blog_id', static fn() => $storage_blog_id );
		$this->assertSame( $storage_blog_id, ec_get_link_page_storage_blog_id() );
		$this->assertNotSame( $this->artist_blog_id(), $storage_blog_id );

		// SQLite has no advisory locks. Grant them so saves run in the default
		// suite; contention stays covered by the MySQL-only tests.
		if ( ec_artist_platform_test_wpdb_is_sqlite() ) {
			$this->ec_inject_filter(
				'query',
				static fn( $query ) => preg_match( '/^\s*SELECT (GET|RELEASE)_LOCK\(/', $query ) ? 'SELECT 1' : $query
			);
		}
	}

	/**
	 * Run a callback on the storage site.
	 *
	 * @param callable $callback Callback.
	 * @return mixed
	 */
	private function on_storage( callable $callback ) {
		return ec_with_blog( $this->storage_blog_id, $callback );
	}

	/**
	 * Create an artist's published Link Page on the storage site.
	 *
	 * @param int    $artist_id Artist profile ID.
	 * @param string $slug      Public slug.
	 * @param array  $css_vars  Stored styles.
	 */
	private function create_stored_link_page( int $artist_id, string $slug, array $css_vars = array() ): int {
		$reference = 'post:' . $this->artist_blog_id() . ':artist_profile:' . $artist_id;
		return $this->on_storage(
			static function () use ( $artist_id, $reference, $slug, $css_vars ) {
				$page_id = (int) self::factory()->post->create(
					array(
						'post_type'   => 'ec_link_page',
						'post_status' => 'publish',
						'post_name'   => $slug,
						// Out of range of artist-site IDs, so a wrong-site lookup cannot pass.
						'import_id'   => 900000 + $artist_id,
					)
				);
				update_post_meta( $page_id, EC_LINK_PAGE_OWNER_META_KEY, $reference );
				if ( $css_vars ) {
					update_post_meta( $page_id, '_link_page_custom_css_vars', $css_vars );
				}
				return $page_id;
			}
		);
	}

	/** Create an artist and log in one of its members. */
	private function create_managed_artist( string $title ): int {
		$artist_id = $this->create_artist_profile( $title );
		$user_id   = (int) self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->create_artist_membership( $user_id, $artist_id );
		wp_set_current_user( $user_id );
		return $artist_id;
	}
}
