<?php
/**
 * The canonical artist identity: lookup, binding validity, caching and invalidation.
 *
 * @package ExtraChillNetwork
 */

require_once __DIR__ . '/support/NetworkSiteFixtures.php';

final class ArtistIdentityTest extends WP_UnitTestCase {
	use NetworkSiteFixtures {
		set_up as private set_up_network_sites;
		tear_down as private tear_down_network_sites;
	}

	/** Hooks that retire cached identities, with their accepted arguments. */
	private const INVALIDATION_HOOKS = array(
		'added_post_meta'   => array( 'ec_artist_identity_post_meta_changed', 3 ),
		'updated_post_meta' => array( 'ec_artist_identity_post_meta_changed', 3 ),
		'deleted_post_meta' => array( 'ec_artist_identity_post_meta_changed', 3 ),
		'clean_post_cache'  => array( 'ec_artist_identity_post_cache_cleaned', 2 ),
		'added_term_meta'   => array( 'ec_artist_identity_term_meta_changed', 3 ),
		'updated_term_meta' => array( 'ec_artist_identity_term_meta_changed', 3 ),
		'deleted_term_meta' => array( 'ec_artist_identity_term_meta_changed', 3 ),
		'created_term'      => array( 'ec_artist_identity_term_changed', 3 ),
		'edited_term'       => array( 'ec_artist_identity_term_changed', 3 ),
		'delete_term'       => array( 'ec_artist_identity_term_changed', 3 ),
	);

	private int $profile_id;
	private int $term_id;
	private int $thumbnail_id;

	protected static function network_site_keys(): array {
		return array( 'artist', 'community' );
	}

	/** Bind one profile and term, and read them from a site that owns neither. */
	public function set_up() {
		$this->set_up_network_sites();
		// Fixture titles keep their ampersand, as an editor with unfiltered_html saves it.
		kses_remove_filters();
		$this->register_owner_post_type( 'artist_profile', array(), array( 'rewrite' => array( 'slug' => 'artists' ) ) );
		$this->set_artist_permalinks( '/%postname%' );

		// Offset the main-site term IDs from the artist-site post IDs.
		$this->create_artist_term( 'padding-act', 'Padding Act' );
		$this->term_id      = $this->create_artist_term( 'the-band', 'The Band' );
		$this->profile_id   = $this->create_artist_profile(
			array(
				'post_title' => 'The Band & Friends',
				'post_name'  => 'the-band',
			),
			$this->term_id
		);
		$this->thumbnail_id = $this->create_thumbnail();
		$this->on_site( 'artist', fn () => update_post_meta( $this->profile_id, '_thumbnail_id', $this->thumbnail_id ) );
		update_term_meta( $this->term_id, '_artist_profile_id', $this->profile_id );

		switch_to_blog( (int) ec_get_blog_id( 'community' ) );
	}

	public function tear_down() {
		extrachill_network_register_taxonomies();
		$this->tear_down_network_sites();
	}

	private function set_artist_permalinks( string $structure ): void {
		$this->on_site( 'artist', static fn () => update_option( 'permalink_structure', $structure ) );
	}

	private function create_thumbnail(): int {
		return $this->on_site(
			'artist',
			static function (): int {
				$file = '2026/08/band-' . wp_generate_password( 6, false ) . '.webp';
				$id   = self::factory()->attachment->create( array( 'post_mime_type' => 'image/webp' ) );
				update_post_meta( $id, '_wp_attached_file', $file );
				wp_update_attachment_metadata(
					$id,
					array(
						'width'  => 600,
						'height' => 600,
						'file'   => $file,
						'sizes'  => array(
							'thumbnail' => array(
								'file'      => str_replace( '.webp', '-150x150.webp', basename( $file ) ),
								'width'     => 150,
								'height'    => 150,
								'mime-type' => 'image/webp',
							),
						),
					)
				);
				return $id;
			}
		);
	}

	private function by_profile( ?int $profile_id = null ): ?array {
		return ec_get_artist_identity( array( 'profile_id' => $profile_id ?? $this->profile_id ) );
	}

	private function by_term( ?int $term_id = null ): ?array {
		return ec_get_artist_identity( array( 'term_id' => $term_id ?? $this->term_id ) );
	}

	private function by_slug( string $slug ): ?array {
		return ec_get_artist_identity( array( 'slug' => $slug ) );
	}

	/** Change stored state without the hooks that retire cached identities. */
	private function change_unannounced( string $site_key, callable $change ): void {
		foreach ( self::INVALIDATION_HOOKS as $hook => list( $callback ) ) {
			remove_action( $hook, $callback, 10 );
		}
		$this->on_site( $site_key, $change );
		foreach ( self::INVALIDATION_HOOKS as $hook => list( $callback, $accepted_args ) ) {
			add_action( $hook, $callback, 10, $accepted_args );
		}
	}

	public function test_cache_group_is_global_and_invalidation_is_registered(): void {
		wp_cache_set( 'probe', 'community', EC_ARTIST_IDENTITY_CACHE_GROUP );
		$this->assertSame( 'community', $this->on_site( 'artist', static fn () => wp_cache_get( 'probe', EC_ARTIST_IDENTITY_CACHE_GROUP ) ) );
		foreach ( self::INVALIDATION_HOOKS as $hook => list( $callback ) ) {
			$this->assertSame( 10, has_action( $hook, $callback ), $hook );
		}
	}

	public function test_binding_writes_nothing_to_a_missing_events_site(): void {
		$this->assertNull( get_site( (int) ec_get_blog_id( 'events' ) ), 'This class creates no Events site.' );

		$queued = true;
		$this->assertSame(
			0,
			$this->count_blog_switches(
				function () use ( &$queued ): void {
					$queued = ec_schedule_owner_projection_refresh( 'events-artist-shows', array( 'artist_term_id' => $this->term_id ) );
				}
			)
		);
		$this->assertFalse( $queued );
	}

	public function test_every_lookup_returns_the_full_bound_identity(): void {
		$identity = $this->by_profile();

		$this->assert_blog_context( EC_BLOG_ID_COMMUNITY, 1, 'The read restores the caller blog.' );
		$this->assertStringEndsWith( '-150x150.webp', $identity['thumbnail_url'] );
		$this->assertSame(
			array(
				'profile_id'    => $this->profile_id,
				'term_id'       => $this->term_id,
				'slug'          => 'the-band',
				'name'          => 'The Band & Friends',
				'status'        => 'publish',
				'permalink'     => 'https://artist.extrachill.com/artists/the-band',
				'thumbnail_id'  => $this->thumbnail_id,
				'thumbnail_url' => $this->on_site( 'artist', fn () => wp_get_attachment_image_url( $this->thumbnail_id, 'thumbnail' ) ),
				'term_slug'     => 'the-band',
				'term_name'     => 'The Band',
				'binding_valid' => true,
			),
			$identity
		);
		$this->assertSame( $identity, ec_get_artist_identity( array( 'profile_id' => (string) $this->profile_id ) ), 'Digit strings resolve.' );
		$this->assertSame( $identity, $this->by_term() );
		$this->assertSame( $identity, $this->by_slug( 'The Band' ), 'The slug is sanitized.' );
	}

	public function test_cache_hits_do_not_switch_blogs(): void {
		$this->assertSame( 2, $this->count_blog_switches( fn () => $this->by_profile() ), 'A miss reads the artist site and main once each.' );
		$this->assertSame( 0, $this->count_blog_switches( fn () => $this->by_profile() ) );

		$this->assertNull( $this->by_profile( 999999 ) );
		$this->assertSame( 0, $this->count_blog_switches( fn () => $this->assertNull( $this->by_profile( 999999 ) ) ), 'A missing profile is cached.' );
	}

	public function test_same_blog_read_does_not_switch(): void {
		$unbound = $this->create_artist_profile( array( 'post_status' => 'draft' ) );
		switch_to_blog( EC_BLOG_ID_ARTIST );

		$this->assertSame( 0, $this->count_blog_switches( fn () => $this->by_profile( $unbound ) ) );
	}

	public function test_one_sided_bindings_are_reported_as_invalid(): void {
		$one_sided = $this->by_profile( $this->create_artist_profile( array( 'post_name' => 'one-sided' ), $this->term_id ) );
		$this->assertSame( array( $this->term_id, 'the-band', false ), array( $one_sided['term_id'], $one_sided['term_slug'], $one_sided['binding_valid'] ) );

		list( $stale_term, $lonely_term ) = $this->on_site(
			'main',
			function (): array {
				$stale = $this->create_artist_term( 'stale-term', 'Stale Term' );
				update_term_meta( $stale, '_artist_profile_id', $this->profile_id );
				return array( $stale, $this->create_artist_term( 'lonely-term', 'Lonely Term' ) );
			}
		);
		$stale                            = $this->by_term( $stale_term );
		$this->assertSame( array( $this->profile_id, 'The Band & Friends', false ), array( $stale['profile_id'], $stale['name'], $stale['binding_valid'] ) );

		$lonely = $this->by_term( $lonely_term );
		$this->assertSame(
			array( 0, '', '', 'lonely-term', false ),
			array( $lonely['profile_id'], $lonely['name'], $lonely['status'], $lonely['term_slug'], $lonely['binding_valid'] )
		);
	}

	public function test_unbound_draft_has_the_core_draft_permalink(): void {
		$draft_id = $this->create_artist_profile(
			array(
				'post_status' => 'draft',
				'post_title'  => 'Draft Act',
			)
		);
		$draft    = $this->by_profile( $draft_id );

		$this->assertSame(
			array( 'draft', "https://artist.extrachill.com/?post_type=artist_profile&p={$draft_id}", 0, '', false ),
			array( $draft['status'], $draft['permalink'], $draft['term_id'], $draft['thumbnail_url'], $draft['binding_valid'] )
		);
	}

	public function test_permalink_follows_the_artist_site_structure(): void {
		$this->set_artist_permalinks( '' );
		ec_forget_artist_identity( $this->profile_id, 0 );
		$this->assertSame( 'https://artist.extrachill.com/?artist_profile=the-band', $this->by_profile()['permalink'] );

		$this->set_artist_permalinks( '/%postname%/' );
		ec_forget_artist_identity( $this->profile_id, 0 );
		$this->assertSame( 'https://artist.extrachill.com/artists/the-band/', $this->by_profile()['permalink'] );
	}

	public function test_malformed_pointers_are_unbound(): void {
		$this->on_site( 'main', fn () => update_term_meta( $this->term_id, '_artist_profile_id', $this->profile_id . 'abc' ) );
		$this->assertFalse( $this->by_profile()['binding_valid'], 'A malformed term pointer is not cast.' );

		$this->on_site( 'artist', fn () => update_post_meta( $this->profile_id, '_artist_term_id', -$this->term_id ) );
		$this->assertSame( 0, $this->by_profile()['term_id'], 'A negative profile pointer is unbound.' );
	}

	public function test_pointer_to_a_non_artist_term_is_invalid(): void {
		$genre = $this->on_site(
			'main',
			function (): int {
				$genre = $this->create_artist_term( 'the-band', 'The Band', array( 'taxonomy' => 'genre' ) );
				update_term_meta( $genre, '_artist_profile_id', $this->profile_id );
				return $genre;
			}
		);
		$this->on_site( 'artist', fn () => update_post_meta( $this->profile_id, '_artist_term_id', $genre ) );
		$identity = $this->by_profile();

		$this->assertFalse( $identity['binding_valid'] );
		$this->assertSame( '', $identity['term_slug'] );
		$this->assertNull( $this->by_term( $genre ), 'A term in another taxonomy is not an identity.' );
	}

	public function test_absent_and_invalid_lookups_return_null(): void {
		$page_id = $this->create_artist_profile( array( 'post_type' => 'page' ) );
		$this->create_artist_profile(
			array(
				'post_status' => 'draft',
				'post_name'   => 'draft-act',
			)
		);
		$this->assertNull( $this->by_profile( $page_id ), 'A page is not an identity.' );
		$this->assertNull( $this->by_slug( 'draft-act' ), 'Slugs match published profiles only.' );

		$rejected = array(
			array(),
			array(
				'profile_id' => $this->profile_id,
				'term_id'    => $this->term_id,
			),
			array( 'id' => $this->profile_id ),
			array( 'profile_id' => 0 ),
			array( 'slug' => '' ),
		);
		foreach ( $rejected as $lookup ) {
			$switches = $this->count_blog_switches( fn () => $this->assertNull( ec_get_artist_identity( $lookup ) ) );
			$this->assertSame( 0, $switches, 'A rejected lookup never switches blogs.' );
		}
	}

	public function test_an_unavailable_taxonomy_is_not_cached(): void {
		unregister_taxonomy( 'artist' );
		$this->assertNull( $this->by_term() );

		extrachill_network_register_taxonomies();
		$this->assertSame( $this->profile_id, $this->by_term()['profile_id'] );
	}

	public function test_forget_rebuilds_profile_and_slug_records(): void {
		$this->by_profile();
		$this->by_slug( 'the-band' );
		$this->change_unannounced(
			'artist',
			fn () => wp_update_post(
				array(
					'ID'          => $this->profile_id,
					'post_status' => 'draft',
					'post_title'  => 'Renamed',
				)
			)
		);
		$this->assertSame( 'publish', $this->by_profile()['status'], 'Reads are cached until forgotten.' );

		ec_forget_artist_identity( $this->profile_id, $this->term_id );
		$this->assertSame( 'Renamed', $this->by_profile()['name'] );
		$this->assertNull( $this->by_slug( 'the-band' ) );
	}

	public function test_profile_meta_writes_on_the_artist_site_forget(): void {
		$other_term = $this->on_site( 'main', fn (): int => $this->create_artist_term( 'other-act', 'Other Act' ) );
		$this->assertTrue( $this->by_term()['binding_valid'] );
		$this->on_site( 'artist', fn () => update_post_meta( $this->profile_id, '_artist_term_id', $other_term ) );
		$this->assertFalse( $this->by_term()['binding_valid'], 'A pointer write forgets the term record.' );

		$this->by_profile();
		$replacement = $this->create_thumbnail();
		$this->on_site( 'artist', fn () => update_post_meta( $this->profile_id, '_thumbnail_id', $replacement ) );
		$this->assertSame( $replacement, $this->by_profile()['thumbnail_id'] );
	}

	public function test_unrelated_meta_writes_do_not_forget(): void {
		self::factory()->post->create( array( 'import_id' => $this->profile_id ) );
		$this->by_profile();
		$this->change_unannounced( 'artist', fn () => update_post_meta( $this->profile_id, '_thumbnail_id', 999999 ) );

		update_post_meta( $this->profile_id, '_thumbnail_id', 999999 );
		$this->assertSame( $this->thumbnail_id, $this->by_profile()['thumbnail_id'], 'The same post ID on another site.' );
		$this->on_site( 'artist', fn () => update_post_meta( $this->profile_id, '_edit_lock', '1:1' ) );
		$this->assertSame( $this->thumbnail_id, $this->by_profile()['thumbnail_id'], 'An unrelated key.' );
	}

	public function test_only_profile_cache_cleans_on_the_artist_site_forget(): void {
		$page_id = $this->create_artist_profile( array( 'post_type' => 'page' ) );
		$this->by_profile();
		$this->change_unannounced(
			'artist',
			fn () => wp_update_post(
				array(
					'ID'          => $this->profile_id,
					'post_status' => 'private',
					'post_title'  => 'Renamed Band',
				)
			)
		);
		$renamed = $this->on_site( 'artist', fn () => get_post( $this->profile_id ) );

		$this->on_site( 'artist', static fn () => clean_post_cache( $page_id ) );
		$this->assertSame( 'publish', $this->by_profile()['status'], 'Another post type.' );
		clean_post_cache( $renamed );
		$this->assertSame( 'publish', $this->by_profile()['status'], 'Another site.' );

		$this->on_site( 'artist', static fn () => clean_post_cache( $renamed ) );
		$this->assertSame( array( 'private', 'Renamed Band' ), array( $this->by_profile()['status'], $this->by_profile()['name'] ) );
	}

	public function test_term_writes_on_main_forget(): void {
		$genre = $this->on_site( 'main', fn (): int => $this->create_artist_term( 'rock', 'Rock', array( 'taxonomy' => 'genre' ) ) );
		$this->by_profile();
		$this->change_unannounced( 'main', fn () => wp_update_term( $this->term_id, 'artist', array( 'name' => 'The Band (Renamed)' ) ) );

		$this->on_site( 'main', static fn () => wp_update_term( $genre, 'genre', array( 'name' => 'Rock Music' ) ) );
		$this->assertSame( 'The Band', $this->by_profile()['term_name'], 'Another taxonomy.' );

		$this->on_site( 'main', fn () => wp_update_term( $this->term_id, 'artist', array( 'description' => 'Edited.' ) ) );
		$this->assertSame( 'The Band (Renamed)', $this->by_profile()['term_name'] );

		$this->on_site( 'main', fn () => update_term_meta( $this->term_id, '_artist_profile_id', '0' ) );
		$this->assertFalse( $this->by_profile()['binding_valid'], 'A pointer write forgets the profile record.' );
	}

	public function test_profile_activity_stamp(): void {
		restore_current_blog();
		$undated = $this->create_artist_profile( array( 'post_name' => 'undated' ) );
		$this->create_artist_profile(
			array(
				'post_status' => 'draft',
				'post_name'   => 'draft-act',
			)
		);
		$this->on_site(
			'artist',
			function () use ( $undated ): void {
				global $wpdb;
				$wpdb->update( $wpdb->posts, array( 'post_modified_gmt' => '2026-08-10 09:00:00' ), array( 'ID' => $this->profile_id ) );
				$wpdb->update( $wpdb->posts, array( 'post_modified_gmt' => '0000-00-00 00:00:00' ), array( 'ID' => $undated ) );
				clean_post_cache( $this->profile_id );
				clean_post_cache( $undated );
			}
		);

		$this->assertSame(
			array(
				'link'         => 'https://artist.extrachill.com/artists/the-band',
				'modified_gmt' => '2026-08-10T09:00:00+00:00',
			),
			ec_get_artist_profile_activity( 'the-band' )
		);
		$this->assert_blog_context( 1, 0, 'The stamp read restores the caller blog.' );
		$this->assertNull( ec_get_artist_profile_activity( 'draft-act' ), 'Unpublished.' );
		$this->assertNull( ec_get_artist_profile_activity( 'no-such-artist' ), 'Unknown.' );
		$this->assertNull( ec_get_artist_profile_activity( 'undated' ), 'Without a modified date.' );
	}
}
