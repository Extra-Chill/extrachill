<?php
/**
 * Cross-site link caching: generation-prefixed keys, retired when published content changes.
 *
 * @package ExtraChillNetwork
 */

require_once __DIR__ . '/support/NetworkSiteFixtures.php';

final class CrossSiteLinksInvalidationTest extends WP_UnitTestCase {
	use NetworkSiteFixtures {
		set_up as private set_up_network_sites;
	}

	private int $artist_term;

	protected static function network_site_keys(): array {
		return array( 'artist', 'community', 'shop', 'wire', 'events' );
	}

	public function set_up() {
		$this->set_up_network_sites();
		foreach ( array( 'data_machine_events', 'festival_wire', 'topic', 'product' ) as $post_type ) {
			$this->register_owner_post_type( $post_type );
		}
		$this->artist_term = $this->create_artist_term( 'the-band', 'The Band' );
	}

	private function generation(): int {
		return (int) wp_cache_get( 'generation', EXTRACHILL_CROSS_SITE_LINKS_CACHE_GROUP );
	}

	/** Set the generation another request would have left. Bumps coalesce per request, so tests use distinct values. */
	private function start_at( int $generation ): void {
		wp_cache_set( 'generation', $generation, EXTRACHILL_CROSS_SITE_LINKS_CACHE_GROUP );
		extrachill_cross_site_links_cache_generation( true );
	}

	private function create_draft( string $post_type = 'post' ): int {
		return self::factory()->post->create(
			array(
				'post_type'   => $post_type,
				'post_status' => 'draft',
			)
		);
	}

	private function set_status( int $post_id, string $status ): void {
		$this->assertSame(
			$post_id,
			wp_update_post(
				array(
					'ID'          => $post_id,
					'post_status' => $status,
				)
			)
		);
	}

	public function test_group_is_shared_by_every_site(): void {
		wp_cache_set( 'probe', 'main', EXTRACHILL_CROSS_SITE_LINKS_CACHE_GROUP );

		$this->assertSame( 'main', $this->on_site( 'events', static fn () => wp_cache_get( 'probe', EXTRACHILL_CROSS_SITE_LINKS_CACHE_GROUP ) ) );
	}

	public function test_keys_carry_a_generation_read_once_per_request(): void {
		wp_cache_delete( 'generation', EXTRACHILL_CROSS_SITE_LINKS_CACHE_GROUP );
		extrachill_cross_site_links_cache_generation( true );
		$this->assertSame( 'g1:links_artist_12_main', extrachill_cross_site_links_cache_key( 'links_artist_12_main' ), 'A cold cache starts at 1.' );

		wp_cache_set( 'generation', 42, EXTRACHILL_CROSS_SITE_LINKS_CACHE_GROUP );
		$this->assertSame( 'g1:links_artist_12_main', extrachill_cross_site_links_cache_key( 'links_artist_12_main' ) );
	}

	public function test_bump_retires_cached_links(): void {
		$this->start_at( 10 );
		$sentinel = array(
			array(
				'site_key' => 'events',
				'count'    => 3,
			),
		);
		wp_cache_set( "g10:links_artist_{$this->artist_term}_main", $sentinel, EXTRACHILL_CROSS_SITE_LINKS_CACHE_GROUP, HOUR_IN_SECONDS );
		$this->assertSame( $sentinel, extrachill_get_cross_site_term_links( $this->artist_term, 'artist' ), 'Reads use the generation-prefixed key.' );

		$this->set_status( $this->create_draft( 'data_machine_events' ), 'publish' );

		$this->assertSame( 11, $this->generation() );
		$this->assertSame( 'g11:links_artist_12_main', extrachill_cross_site_links_cache_key( 'links_artist_12_main' ) );
		$this->assertSame( array(), extrachill_get_cross_site_term_links( $this->artist_term, 'artist' ), 'The old generation is no longer served.' );
	}

	public function test_changes_that_cannot_affect_links_do_not_bump(): void {
		$published = self::factory()->post->create();
		$draft     = $this->create_draft();
		$menu_item = $this->create_draft( 'nav_menu_item' );
		$this->start_at( 1 );

		wp_update_post(
			array(
				'ID'         => $published,
				'post_title' => 'Edited',
			)
		);
		$this->assertSame( 1, $this->generation(), 'Updating a published post.' );
		$this->set_status( $draft, 'pending' );
		$this->assertSame( 1, $this->generation(), 'Draft to pending.' );
		$this->set_status( $menu_item, 'publish' );
		wp_delete_post( $menu_item, true );
		$this->assertSame( 1, $this->generation(), 'Another post type.' );

		foreach ( array( "{$draft}-autosave-v1", "{$draft}-revision-v1" ) as $name ) {
			$revision = get_post(
				self::factory()->post->create(
					array(
						'post_type'   => 'revision',
						'post_status' => 'inherit',
						'post_parent' => $draft,
						'post_name'   => $name,
					)
				)
			);
			$this->assertNotFalse( wp_is_post_revision( $revision ) );
			// Only the revision guard can reject it once its type counts.
			$revision_types = static fn ( array $types ): array => array_merge( $types, array( 'revision' ) );
			add_filter( 'extrachill_cross_site_links_invalidating_post_types', $revision_types );
			wp_transition_post_status( 'publish', 'draft', $revision );
			remove_filter( 'extrachill_cross_site_links_invalidating_post_types', $revision_types );
			$this->assertSame( 1, $this->generation(), $name );
		}
	}

	public function test_a_batch_bumps_once_until_another_request_bumps(): void {
		$drafts = array_map( fn (): int => $this->create_draft( 'data_machine_events' ), range( 1, 6 ) );
		$last   = array_pop( $drafts );
		$this->start_at( 30 );

		foreach ( $drafts as $draft ) {
			$this->set_status( $draft, 'publish' );
		}
		$this->assertSame( 31, $this->generation() );

		wp_cache_set( 'generation', 39, EXTRACHILL_CROSS_SITE_LINKS_CACHE_GROUP );
		$this->set_status( $last, 'publish' );
		$this->assertSame( 40, $this->generation(), 'An external bump re-arms the guard.' );
	}

	public function test_unpublishing_bumps(): void {
		$post_id = self::factory()->post->create( array( 'post_type' => 'festival_wire' ) );
		$this->start_at( 20 );

		wp_trash_post( $post_id );

		$this->assertSame( 21, $this->generation() );
	}

	public function test_deleting_content_bumps(): void {
		$product = $this->create_draft( 'product' );
		$this->start_at( 500 );
		wp_delete_post( $product, true );
		$this->assertSame( 501, $this->generation() );

		$this->start_at( 700 );
		extrachill_cross_site_links_maybe_flush_on_delete( 999999 );
		$this->assertSame( 701, $this->generation(), 'Legacy callers may pass no post object.' );
	}

	public function test_a_failed_increment_falls_back_to_a_write(): void {
		$topic = $this->create_draft( 'topic' );
		// Core refuses to increment an evicted counter.
		wp_cache_delete( 'generation', EXTRACHILL_CROSS_SITE_LINKS_CACHE_GROUP );

		$this->set_status( $topic, 'publish' );

		$this->assertSame( 1, $this->generation() );
	}

	public function test_invalidation_never_flushes_the_group(): void {
		$post_id = $this->create_draft();
		$this->start_at( 60 );
		wp_cache_set( 'unrelated-entry', 'kept', EXTRACHILL_CROSS_SITE_LINKS_CACHE_GROUP );

		$this->set_status( $post_id, 'publish' );

		$this->assertSame( 61, $this->generation() );
		$this->assertSame( 'kept', wp_cache_get( 'unrelated-entry', EXTRACHILL_CROSS_SITE_LINKS_CACHE_GROUP ) );
	}
}
