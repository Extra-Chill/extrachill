<?php
/**
 * Artist mutations keep the artist blog while the Link Page lock is held on a
 * separate storage blog, as in production (Extra-Chill/extrachill#2832).
 *
 * @package ExtraChillArtistPlatform
 */

require_once __DIR__ . '/support/base-test-case.php';

final class UpdateArtistStorageBlogTest extends EC_Artist_Platform_TestCase {
	/** The plugin runs on the artist blog; exercise it there. */
	protected $ec_run_on_artist_blog = true;

	/** @var int Artist profile ID. */
	private $profile_id;

	/** @var int Link Page storage blog, distinct from the artist blog. */
	private $storage_blog_id;

	protected function setUp(): void {
		parent::setUp();
		$this->storage_blog_id = (int) ec_get_blog_id( 'events' );
		$storage_blog_id       = $this->storage_blog_id;
		$this->ec_inject_filter(
			'ec_link_page_storage_blog_id',
			static function () use ( $storage_blog_id ) {
				return $storage_blog_id;
			}
		);
		$this->assertSame( $storage_blog_id, ec_get_link_page_storage_blog_id() );
		$this->assertNotSame( $this->artist_blog_id(), $storage_blog_id );

		// SQLite has no advisory locks. Grant them so the locked path runs in the
		// default suite; contention stays covered by the MySQL-only tests.
		if ( ec_artist_platform_test_wpdb_is_sqlite() ) {
			$this->ec_inject_filter(
				'query',
				static function ( $query ) {
					return preg_match( '/^\s*SELECT (GET|RELEASE)_LOCK\(/', $query ) ? 'SELECT 1' : $query;
				}
			);
		}

		foreach ( array(
			'Rock' => 'rock',
			'Jazz' => 'jazz',
		) as $name => $slug ) {
			if ( ! get_term_by( 'slug', $slug, 'genre' ) ) {
				wp_insert_term( $name, 'genre', array( 'slug' => $slug ) );
			}
		}

		$this->profile_id = $this->create_artist_profile(
			'Storage Split Band',
			array(
				'post_content' => '',
				'post_excerpt' => '',
			)
		);
		$user_id          = (int) self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->create_artist_membership( $user_id, $this->profile_id );
		wp_set_current_user( $user_id );
	}

	/**
	 * Create the artist's published Link Page on the storage blog.
	 */
	private function create_link_page(): int {
		$reference = 'post:' . $this->artist_blog_id() . ':artist_profile:' . $this->profile_id;
		return ec_with_blog(
			$this->storage_blog_id,
			static function () use ( $reference ) {
				$page_id = (int) self::factory()->post->create(
					array(
						'post_type'   => 'ec_link_page',
						'post_status' => 'publish',
						'post_name'   => 'storage-split-band',
					)
				);
				update_post_meta( $page_id, EC_LINK_PAGE_OWNER_META_KEY, $reference );
				return $page_id;
			}
		);
	}

	private function storage_meta( int $page_id, string $key ) {
		return ec_with_blog(
			$this->storage_blog_id,
			static function () use ( $page_id, $key ) {
				return get_post_meta( $page_id, $key, true );
			}
		);
	}

	private function assert_bio_and_genres_save(): void {
		$stack  = $GLOBALS['_wp_switched_stack'];
		$result = wp_get_ability( 'extrachill/update-artist' )->execute(
			array(
				'artist_id'        => $this->profile_id,
				'bio'              => 'We play loud.',
				'genres'           => array( 'Rock', 'Shoegaze', 'Jazz' ),
				'profile_image_id' => 0,
				'header_image_id'  => 0,
			)
		);

		$this->assertNotWPError( $result );
		$this->assertSame( $this->artist_blog_id(), get_current_blog_id() );
		$this->assertSame( $stack, $GLOBALS['_wp_switched_stack'] );
		$this->assertSame( 'We play loud.', get_post_field( 'post_content', $this->profile_id, 'raw' ) );
		$this->assertEqualsCanonicalizing( array( 'rock', 'jazz' ), ec_artist_get_genres( $this->profile_id ) );
		$this->assertSame( 'We play loud.', $result['bio'] );
		$this->assertSame( array( 'Shoegaze' ), $result['unrecognized_genres'] );
	}

	public function test_bio_and_genres_save_without_a_link_page(): void {
		$this->assert_bio_and_genres_save();
	}

	public function test_bio_and_genres_save_with_a_link_page(): void {
		$page_id    = $this->create_link_page();
		$save_blogs = array();
		$this->ec_inject_filter(
			'ec_link_page_save',
			static function ( $saved_page_id ) use ( &$save_blogs ) {
				$save_blogs[] = array( (int) $saved_page_id, get_current_blog_id() );
			}
		);

		$this->assert_bio_and_genres_save();
		$this->assertContains( array( $page_id, $this->storage_blog_id ), $save_blogs );
		$this->assertArrayNotHasKey( 'ec_link_page_lock_scope', $GLOBALS );
	}

	public function test_first_bio_fills_a_link_page_that_has_none(): void {
		$page_id = $this->create_link_page();
		$this->update_bio( "We play loud.\n\nIt's \"live\" music." );
		$this->assertSame( "We play loud.\n\nIt's \"live\" music.", $this->storage_meta( $page_id, '_link_page_bio_text' ) );

		$this->update_bio( 'A later edit.' );
		$this->assertSame( "We play loud.\n\nIt's \"live\" music.", $this->storage_meta( $page_id, '_link_page_bio_text' ) );
	}

	public function test_first_bio_from_a_plain_post_save_fills_the_link_page(): void {
		$page_id = $this->create_link_page();
		wp_update_post(
			array(
				'ID'           => $this->profile_id,
				'post_content' => 'Written in the editor.',
			)
		);
		$this->assertSame( 'Written in the editor.', $this->storage_meta( $page_id, '_link_page_bio_text' ) );
	}

	public function test_first_bio_never_overwrites_a_link_page_bio(): void {
		$page_id = $this->create_link_page();
		$this->assertNotWPError( ec_artist_save_link_page_fields( $page_id, array( 'bio' => 'Page bio.' ) ) );
		$this->update_bio( 'Profile bio.' );
		$this->assertSame( 'Page bio.', $this->storage_meta( $page_id, '_link_page_bio_text' ) );
	}

	public function test_editing_an_existing_bio_leaves_an_emptied_link_page_bio_empty(): void {
		$this->update_bio( 'Written before the page.' );
		$page_id = $this->create_link_page();
		$this->update_bio( 'Edited after the page.' );
		$this->assertSame( '', $this->storage_meta( $page_id, '_link_page_bio_text' ) );
	}

	private function update_bio( string $bio ): void {
		$result = wp_get_ability( 'extrachill/update-artist' )->execute(
			array(
				'artist_id' => $this->profile_id,
				'bio'       => wp_slash( $bio ),
			)
		);
		$this->assertNotWPError( $result );
		$this->assertSame( $this->artist_blog_id(), get_current_blog_id() );
	}

	public function test_lock_callback_runs_on_the_caller_blog_and_restores_it_after_a_throw(): void {
		$page_id = $this->create_link_page();
		$seen    = \ExtraChillArtistPlatform\Artist_Link_Pages::with_link_page_lock(
			$this->profile_id,
			static function ( $link_page_id ) {
				return array( $link_page_id, get_current_blog_id(), $GLOBALS['ec_link_page_lock_scope']['blog_id'] );
			}
		);
		$this->assertSame( array( $page_id, $this->artist_blog_id(), $this->storage_blog_id ), $seen );

		$failed = \ExtraChillArtistPlatform\Artist_Link_Pages::with_link_page_lock(
			$this->profile_id,
			static function () {
				throw new RuntimeException( 'failed' );
			}
		);
		$this->assertWPError( $failed );
		$this->assertSame( $this->artist_blog_id(), get_current_blog_id() );
	}

	public function test_social_handlers_keep_page_state_on_the_storage_blog(): void {
		$page_id = $this->create_link_page();
		$created = extrachill_artist_platform_ability_artist_create_social(
			array(
				'id'   => $this->profile_id,
				'type' => 'instagram',
				'url'  => 'https://instagram.com/storagesplit',
			)
		);
		$this->assertNotWPError( $created );
		$this->assertCount( 1, $created['social_links'] );
		$social_id = $created['social_links'][0]['id'];
		$this->assertSame( "{$page_id}-social-1", $social_id );
		$this->assertSame( 1, (int) $this->storage_meta( $page_id, '_ec_social_id_counter' ) );
		$this->assertSame( '', get_post_meta( $page_id, '_ec_social_id_counter', true ) );

		$updated = extrachill_artist_platform_ability_artist_update_social(
			array(
				'id'        => $this->profile_id,
				'social_id' => $social_id,
				'url'       => 'https://instagram.com/renamed',
			)
		);
		$this->assertNotWPError( $updated );
		$this->assertSame( 'https://instagram.com/renamed', $updated['social_links'][0]['url'] );

		$replaced = extrachill_artist_platform_ability_save_social_links(
			array(
				'artist_id'    => $this->profile_id,
				'social_links' => array(
					array(
						'id'   => "{$page_id}-social-5",
						'type' => 'instagram',
						'url'  => 'https://instagram.com/replaced',
					),
				),
			)
		);
		$this->assertNotWPError( $replaced );
		$this->assertSame( 5, (int) $this->storage_meta( $page_id, '_ec_social_id_counter' ) );

		$deleted = extrachill_artist_platform_ability_artist_delete_social(
			array(
				'id'        => $this->profile_id,
				'social_id' => "{$page_id}-social-5",
			)
		);
		$this->assertNotWPError( $deleted );
		$this->assertSame( array(), $deleted['social_links'] );
		$this->assertSame( $this->artist_blog_id(), get_current_blog_id() );
	}
}
