<?php

require_once __DIR__ . '/support/base-test-case.php';

final class LinkPageOwnerReferenceTest extends EC_Artist_Platform_TestCase {
	private $profile_id;
	private $second_profile_id;
	private $place_term_id;

	protected function setUp(): void {
		parent::setUp();

		$this->profile_id        = $this->create_artist_profile( 'Test Artist', array( 'post_name' => 'test-artist' ) );
		$this->second_profile_id = $this->create_artist_profile( 'Other Artist', array( 'post_name' => 'other-artist' ) );

		switch_to_blog( ec_get_blog_id( 'events' ) );
		try {
			if ( ! taxonomy_exists( 'place' ) ) {
				register_taxonomy( 'place', 'post', array( 'public' => true ) );
			}
			$created             = wp_insert_term( 'Object 30', 'place', array( 'slug' => 'object-30' ) );
			$this->place_term_id = is_wp_error( $created ) ? 0 : (int) $created['term_id'];
		} finally {
			restore_current_blog();
		}
	}

	private function artistBlog(): int {
		return $this->artist_blog_id();
	}

	private function createLinkPage( string $slug ): int {
		switch_to_blog( $this->artistBlog() );
		try {
			return (int) self::factory()->post->create(
				array(
					'post_type'   => 'ec_link_page',
					'post_status' => 'publish',
					'post_name'   => $slug,
				)
			);
		} finally {
			restore_current_blog();
		}
	}

	private function ownerReference( ?int $profile_id = null ): string {
		return 'post:' . $this->artistBlog() . ':artist_profile:' . ( $profile_id ?? $this->profile_id );
	}

	private function postOwner( ?int $object_id = null ): array {
		return array(
			'kind'      => 'post',
			'blog_id'   => $this->artistBlog(),
			'subtype'   => 'artist_profile',
			'object_id' => $object_id ?? $this->profile_id,
		);
	}

	public function test_post_and_term_references_parse_format_and_normalize_round_trip(): void {
		$post_reference = ec_format_link_page_owner_reference( $this->postOwner() );
		$term_reference = ec_format_link_page_owner_reference(
			array(
				'kind'      => 'term',
				'blog_id'   => ec_get_blog_id( 'events' ),
				'subtype'   => 'place',
				'object_id' => $this->place_term_id,
			)
		);

		$this->assertSame( $this->ownerReference(), $post_reference );
		$this->assertSame( $post_reference, ec_normalize_link_page_owner_reference( $post_reference ) );
		$this->assertSame( $this->postOwner() + array( 'reference' => $post_reference ), ec_parse_link_page_owner_reference( $post_reference ) );
		$this->assertSame( 'term:' . ec_get_blog_id( 'events' ) . ':place:' . $this->place_term_id, $term_reference );
		$this->assertSame( $term_reference, ec_normalize_link_page_owner_reference( $term_reference ) );
		$this->assertSame( 1, get_current_blog_id() );
		$this->assertSame( array(), $GLOBALS['_wp_switched_stack'] ?? array() );
	}

	/**
	 * @dataProvider invalidReferenceProvider
	 */
	public function test_malformed_and_invalid_owner_references_fail( $reference, $error_code ): void {
		$result = ec_normalize_link_page_owner_reference( $reference );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( $error_code, $result->get_error_code() );
		$this->assertSame( 1, get_current_blog_id() );
	}

	public function invalidReferenceProvider(): array {
		return array(
			'malformed'        => array( 'post/4/artist_profile/20', 'invalid_link_page_owner_reference' ),
			'invalid kind'     => array( 'user:4:subscriber:20', 'invalid_link_page_owner_reference' ),
			'invalid blog'     => array( 'post:99:artist_profile:20', 'invalid_link_page_owner_blog' ),
			'invalid subtype'  => array( 'post:4:event:20', 'invalid_link_page_owner_object' ),
			'invalid taxonomy' => array( 'term:7:venue:30', 'invalid_link_page_owner_object' ),
			'invalid object'   => array( 'post:4:artist_profile:999999', 'invalid_link_page_owner_object' ),
			'zero object'      => array( 'term:7:place:0', 'invalid_link_page_owner_reference' ),
		);
	}

	public function test_legacy_association_meta_alone_is_not_an_owner_and_is_not_backfilled(): void {
		$link_page_id = $this->createLinkPage( 'legacy-only' );
		switch_to_blog( $this->artistBlog() );
		update_post_meta( $link_page_id, '_associated_artist_profile_id', $this->profile_id );
		restore_current_blog();

		switch_to_blog( $this->artistBlog() );
		try {
			$owner    = ec_get_link_page_owner( $link_page_id );
			$resolved = ec_get_link_page_id_for_owner( $this->postOwner() );
		} finally {
			restore_current_blog();
		}

		$this->assertSame( 'link_page_owner_not_found', $owner->get_error_code() );
		$this->assertSame( 0, $resolved );
		$this->assertSame( 0, ec_get_artist_for_link_page( $link_page_id ) );
		$this->assertFalse( ec_get_link_page_for_artist( $this->profile_id ) );
		$this->assertSame( '', get_post_meta( $link_page_id, EC_LINK_PAGE_OWNER_META_KEY, true ) );
	}

	public function test_artist_creation_writes_only_the_owner_reference(): void {
		// Owner assignment serializes through the canonical binding lock.
		$this->ec_require_mysql_advisory_locks();
		switch_to_blog( $this->artistBlog() );
		try {
			$link_page_id = (int) ec_create_link_page( $this->profile_id );
		} finally {
			restore_current_blog();
		}

		$this->assertGreaterThan( 0, $link_page_id );
		$this->assertNotInstanceOf( WP_Error::class, get_post( $link_page_id ) );
		$this->assertSame( $this->ownerReference(), get_post_meta( $link_page_id, EC_LINK_PAGE_OWNER_META_KEY, true ) );
		$this->assertSame( '', get_post_meta( $link_page_id, '_associated_artist_profile_id', true ) );
		$this->assertSame( '', get_post_meta( $this->profile_id, '_extrch_link_page_id', true ) );
		$this->assertSame( $link_page_id, ec_get_link_page_for_artist( $this->profile_id ) );
		$this->assertSame( $this->profile_id, ec_get_artist_for_link_page( $link_page_id ) );
	}

	public function test_owner_conflict_and_duplicate_references_fail_deterministically(): void {
		// Owner assignment serializes through the canonical binding lock.
		$this->ec_require_mysql_advisory_locks();
		$first  = $this->createLinkPage( 'first' );
		$second = $this->createLinkPage( 'second' );
		$third  = $this->createLinkPage( 'third' );
		switch_to_blog( $this->artistBlog() );
		update_post_meta( $first, EC_LINK_PAGE_OWNER_META_KEY, $this->ownerReference() );
		restore_current_blog();

		switch_to_blog( $this->artistBlog() );
		try {
			$conflict = ec_assign_link_page_owner( $second, $this->postOwner() );
			$this->assertSame( 'link_page_owner_conflict', $conflict->get_error_code() );

			update_post_meta( $second, EC_LINK_PAGE_OWNER_META_KEY, $this->ownerReference() );
			$duplicate_pages = ec_get_link_page_id_for_owner( $this->postOwner() );
			$this->assertSame( 'duplicate_link_pages_for_owner', $duplicate_pages->get_error_code() );

			add_post_meta( $third, EC_LINK_PAGE_OWNER_META_KEY, $this->ownerReference() );
			add_post_meta( $third, EC_LINK_PAGE_OWNER_META_KEY, $this->ownerReference() );
			$duplicate_rows = ec_get_link_page_owner( $third );
			$this->assertSame( 'duplicate_link_page_owner_references', $duplicate_rows->get_error_code() );
		} finally {
			restore_current_blog();
		}
	}

	public function test_three_canonical_pages_fail_even_when_two_are_allowed(): void {
		$ids = array( $this->createLinkPage( 'page-40' ), $this->createLinkPage( 'page-41' ), $this->createLinkPage( 'page-42' ) );
		switch_to_blog( $this->artistBlog() );
		foreach ( $ids as $id ) {
			update_post_meta( $id, EC_LINK_PAGE_OWNER_META_KEY, $this->ownerReference() );
		}
		restore_current_blog();

		switch_to_blog( $this->artistBlog() );
		try {
			$result = ec_get_link_page_id_for_owner( $this->postOwner(), array( $ids[0], $ids[1] ) );
			$this->assertSame( 'duplicate_link_pages_for_owner', $result->get_error_code() );
		} finally {
			restore_current_blog();
		}
	}

	public function test_separate_legacy_association_meta_is_not_a_candidate(): void {
		$canonical = $this->createLinkPage( 'canonical' );
		$legacy    = $this->createLinkPage( 'legacy' );
		switch_to_blog( $this->artistBlog() );
		update_post_meta( $canonical, EC_LINK_PAGE_OWNER_META_KEY, $this->ownerReference() );
		update_post_meta( $legacy, '_associated_artist_profile_id', $this->profile_id );
		restore_current_blog();

		switch_to_blog( $this->artistBlog() );
		try {
			$this->assertSame( $canonical, ec_get_link_page_id_for_owner( $this->postOwner() ) );
		} finally {
			restore_current_blog();
		}
	}

	public function test_same_page_legacy_association_meta_cannot_diverge_from_canonical_owner(): void {
		$divergent = $this->createLinkPage( 'divergent' );
		switch_to_blog( $this->artistBlog() );
		update_post_meta( $divergent, '_associated_artist_profile_id', $this->profile_id );
		update_post_meta( $divergent, EC_LINK_PAGE_OWNER_META_KEY, $this->ownerReference( $this->second_profile_id ) );
		restore_current_blog();

		switch_to_blog( $this->artistBlog() );
		try {
			$legacy_owner    = ec_get_link_page_id_for_owner( $this->postOwner( $this->profile_id ) );
			$canonical_owner = ec_get_link_page_id_for_owner( $this->postOwner( $this->second_profile_id ) );

			$this->assertSame( 0, $legacy_owner );
			$this->assertSame( $divergent, $canonical_owner );
		} finally {
			restore_current_blog();
		}
	}

	public function test_two_stored_pages_for_one_owner_fail(): void {
		$first  = $this->createLinkPage( 'first' );
		$second = $this->createLinkPage( 'second' );
		switch_to_blog( $this->artistBlog() );
		update_post_meta( $first, EC_LINK_PAGE_OWNER_META_KEY, $this->ownerReference() );
		update_post_meta( $second, EC_LINK_PAGE_OWNER_META_KEY, $this->ownerReference() );
		restore_current_blog();

		switch_to_blog( $this->artistBlog() );
		try {
			$result = ec_get_link_page_id_for_owner( $this->postOwner() );
			$this->assertSame( 'duplicate_link_pages_for_owner', $result->get_error_code() );
		} finally {
			restore_current_blog();
		}
	}

	public function test_malformed_stored_reference_does_not_fall_back_to_legacy_owner(): void {
		$page = $this->createLinkPage( 'test-artist' );
		switch_to_blog( $this->artistBlog() );
		update_post_meta( $page, '_associated_artist_profile_id', $this->profile_id );
		update_post_meta( $page, EC_LINK_PAGE_OWNER_META_KEY, 'broken' );
		restore_current_blog();

		switch_to_blog( $this->artistBlog() );
		try {
			$owner = ec_get_link_page_owner( $page );
			$this->assertSame( 'invalid_link_page_owner_reference', $owner->get_error_code() );
		} finally {
			restore_current_blog();
		}
	}

	public function test_cross_blog_mutation_uses_storage_site_lock_and_restores_context(): void {
		// The cross-blog save allocates its ID under a MySQL GET_LOCK advisory lock.
		$this->ec_require_mysql_advisory_locks();
		$page = $this->createLinkPage( 'test-artist' );
		switch_to_blog( $this->artistBlog() );
		update_post_meta( $page, EC_LINK_PAGE_OWNER_META_KEY, $this->ownerReference() );
		restore_current_blog();

		$this->assertSame( 1, get_current_blog_id() );
		try {
			$result           = \ExtraChillArtistPlatform\Artist_Link_Pages::with_link_page_lock(
				$this->profile_id,
				function ( $link_page_id ) {
					return array(
						'link_page_id' => $link_page_id,
						'blog_id'      => get_current_blog_id(),
					);
				},
				true
			);
			$blog_after_lock  = get_current_blog_id();
			$stack_after_lock = $GLOBALS['_wp_switched_stack'] ?? array();
		} finally {
			while ( ! empty( $GLOBALS['_wp_switched_stack'] ?? array() ) ) {
				restore_current_blog();
			}
		}

		$this->assertSame( array(
			'link_page_id' => $page,
			'blog_id'      => 1,
		), $result, 'The mutation runs on the caller blog while the storage-site lock is held.' );
		$this->assertSame( 1, $blog_after_lock );
		$this->assertSame( array(), $stack_after_lock, 'The caller context must survive the cross-blog mutation.' );
		$this->assertArrayNotHasKey( 'ec_artist_link_page_local_lock', $GLOBALS );
	}
}
