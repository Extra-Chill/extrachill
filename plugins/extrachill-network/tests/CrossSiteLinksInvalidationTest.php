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
		$this->ensure_main_site_row();
		foreach ( array( 'data_machine_events', 'news_wire', 'topic', 'product' ) as $post_type ) {
			$this->register_owner_post_type( $post_type );
		}
		$this->artist_term = $this->create_artist_term( 'the-band', 'The Band' );
	}

	/** The managed runtime can have main's content tables without its site row. */
	private function ensure_main_site_row(): void {
		global $wpdb;

		$blog_id = (int) ec_get_blog_id( 'main' );
		if ( get_site( $blog_id ) ) {
			return;
		}

		$this->assertSame(
			1,
			$wpdb->insert(
				$wpdb->blogs,
				array(
					'blog_id'      => $blog_id,
					'site_id'      => get_current_network_id(),
					'domain'       => (string) wp_parse_url( (string) ec_get_site_url( 'main' ), PHP_URL_HOST ),
					'path'         => '/',
					'registered'   => current_time( 'mysql', true ),
					'last_updated' => current_time( 'mysql', true ),
				)
			)
		);
		clean_blog_cache( $blog_id );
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

	public function test_article_lookup_refreshes_a_cached_miss_without_resaving_source(): void {
		$terms   = array(
			'festival' => array(),
			'artist'   => array( get_term( $this->artist_term ) ),
		);
		$sources = array( 'main' => array( 'post' => null ) );
		$lookup  = fn () => $this->on_site( 'events', static fn () => extrachill_network_related_articles( $terms, $sources ) );
		$queries = 0;
		$counter = static function ( WP_Query $query ) use ( &$queries ) {
			if ( 25 === $query->get( 'posts_per_page' ) && $query->get( 'tax_query' ) ) {
				++$queries;
			}
		};
		add_action( 'pre_get_posts', $counter );
		try {
			$this->assertSame( array(), $lookup() );
			$this->assertSame( 0, $queries );
			$post_id = $this->create_draft();
			$this->assertNotWPError( wp_set_object_terms( $post_id, array( $this->artist_term ), 'artist' ) );
			$this->set_status( $post_id, 'publish' );
			$this->assertSame( array( 'The Band' ), array_column( $lookup(), 'label' ) );
			$this->on_site( 'events', fn () => $this->set_status( $this->create_draft( 'data_machine_events' ), 'publish' ) );
			$this->assertCount( 1, $lookup() );
			$this->assertSame( 1, $queries, 'Event imports do not invalidate article caches.' );
			$this->set_status( $post_id, 'draft' );
			$this->assertSame( array(), $lookup() );
		} finally {
			remove_action( 'pre_get_posts', $counter );
		}
	}

	public function test_headline_names_focus_artist_labels_even_on_broad_stories(): void {
		$artists = array();
		foreach ( array( 'War', 'Midnight', 'GWAR', 'Beartooth', 'Reel Big Fish', 'Crowbar', 'Fear Factory', 'Shadows Fall' ) as $name ) {
			$artists[ $name ] = $this->create_artist_term( sanitize_title( $name ), $name );
		}
		$openers = array();
		for ( $i = 1; $i <= 13; ++$i ) {
			$openers[] = $this->create_artist_term( 'opener-' . $i, 'Opener ' . $i );
		}
		$headlines = array(
			'Beartooth Dominates Music Farm (Photos + Recap)',
			"Ringing Ears, Bloody Clothes, and GWAR's Theatrical Takeover",
			'Reel Big Fish&rsquo;s Night at the Music Farm',
			'Milwaukee Metal Fest 2027 Unveils Meshuggah, Dying Fetus and Dethklok Headliners',
			'A Wardrobe Full of Stage Costumes',
			'Photos: gwar at the Music Farm',
		);
		$tags = array(
			array_merge( array( $artists['Beartooth'] ), array_slice( $openers, 0, 3 ) ),
			array_merge( array( $artists['War'], $artists['Midnight'], $artists['GWAR'] ), array_slice( $openers, 0, 1 ) ),
			array_merge( array( $artists['Reel Big Fish'] ), array_slice( $openers, 0, 3 ) ),
			array_merge( array( $artists['Crowbar'], $artists['Fear Factory'], $artists['Shadows Fall'] ), $openers ),
			array_merge( array( $artists['War'] ), array_slice( $openers, 0, 3 ) ),
			array( $artists['Midnight'], $artists['GWAR'], $openers[0] ),
		);
		foreach ( $headlines as $index => $headline ) {
			$post_id = self::factory()->post->create(
				array(
					'post_title' => $headline,
					'post_date'  => '2025-02-0' . ( $index + 1 ) . ' 12:00:00',
				)
			);
			$this->assertNotWPError( wp_set_object_terms( $post_id, $tags[ $index ], 'artist' ) );
		}
		$terms    = array(
			'festival' => array(),
			'artist'   => array_map( 'get_term', $artists ),
		);
		$articles = $this->on_site( 'events', static fn () => extrachill_network_related_articles( $terms, array( 'main' => array( 'post' => null ) ) ) );
		$this->assertSame( array( $headlines[5], $headlines[2], $headlines[1], $headlines[0] ), array_column( $articles, 'title' ) );
		$this->assertSame( array( 'GWAR', 'Reel Big Fish', 'GWAR', 'Beartooth' ), array_column( $articles, 'label' ) );
	}

	public function test_registry_drives_bounded_headline_lookup_and_labels(): void {
		$this->register_owner_post_type( 'wire_feature', array( 'artist', 'festival' ) );
		$second   = $this->create_artist_term( 'second-band', 'Second Band' );
		$third    = $this->create_artist_term( 'blog-band', 'Blog Band' );
		$festival = self::factory()->term->create(
			array(
				'taxonomy' => 'festival',
				'name'     => 'Bridge Fest',
			)
		);
		$artists  = array( $this->artist_term, $second, $third );
		for ( $i = 0; $i < 176; ++$i ) {
			$artists[] = $this->create_artist_term( 'lineup-' . $i, 'Lineup ' . $i );
		}
		$terms = array(
			'festival' => array( get_term( $festival ) ),
			'artist'   => array_map( 'get_term', $artists ),
		);
		$this->on_site(
			'wire',
			function () {
				update_option(
					'extrachill_news_wire_article_contract',
					array(
						'version'    => 1,
						'post_types' => array( 'wire_feature' => 'features' ),
					)
				);
				update_option( 'permalink_structure', '/%postname%/' );
				$first    = $this->create_artist_term( 'the-band', 'The Wire Band' );
				$second   = $this->create_artist_term( 'second-band', 'Second on Wire' );
				$festival = self::factory()->term->create(
					array(
						'taxonomy' => 'festival',
						'name'     => 'Bridge Fest',
					)
				);
				foreach ( array( 'Second', 'Older first', 'Newest first', 'Festival announcement' ) as $index => $headline ) {
					$post_id = self::factory()->post->create(
						array(
							'post_type'  => 'wire_feature',
							'post_title' => $headline,
							'post_date'  => '2025-01-0' . ( $index + 1 ) . ' 12:00:00',
						)
					);
					wp_set_object_terms( $post_id, 3 === $index ? array( $first, $second ) : array( 0 === $index ? $second : $first ), 'artist' );
					if ( 3 === $index ) {
						wp_set_object_terms( $post_id, array( $festival ), 'festival' );
					}
				}
			}
		);
		foreach ( range( 1, 3 ) as $i ) {
			$post_id = self::factory()->post->create(
				array(
					'post_title' => 'Blog ' . $i,
					'post_date'  => '2025-01-0' . $i . ' 12:00:00',
				)
			);
			$this->assertNotWPError( wp_set_object_terms( $post_id, array( 1 === $i ? $third : $this->artist_term ), 'artist' ) );
		}
		$queries = 0;
		$counter = static function ( WP_Query $query ) use ( &$queries ) {
			if ( 25 === $query->get( 'posts_per_page' ) && $query->get( 'tax_query' ) ) {
				++$queries;
			}
		};
		add_action( 'pre_get_posts', $counter );
		try {
			$lookup = fn ( int $limit ) => $this->on_site(
				'events',
				static fn () => extrachill_network_related_articles(
					$terms,
					array(
						'wire' => extrachill_network_wire_article_types(),
						'main' => array( 'post' => null ),
					),
					$limit
				)
			);
			$this->assertSame( array( 'Festival announcement', 'Newest first', 'Second', 'Blog 1' ), array_column( $lookup( 4 ), 'title' ), 'A new blog label beats a repeat even when Wire can fill the list.' );
			$this->assertSame( 2, $queries );
			$articles = $lookup( 5 );
			$this->assertSame( array( 'wire', 'wire', 'wire', 'wire', 'main' ), array_column( $articles, 'site_key' ) );
			$this->assertSame( array( 'Festival announcement', 'Newest first', 'Older first', 'Second', 'Blog 1' ), array_column( $articles, 'title' ) );
			$this->assertSame( array( 'Bridge Fest', 'The Band', 'The Band', 'Second Band', 'Blog Band' ), array_column( $articles, 'label' ) );
			$this->assertStringEndsWith( '/features/festival-announcement/', $articles[0]['url'] );
			$this->assertCount( 5, array_unique( array_column( $articles, 'url' ) ) );
			$spread = $this->on_site( 'events', static fn () => extrachill_network_related_articles( $terms, array( 'wire' => extrachill_network_wire_article_types() ), 3 ) );
			$this->assertSame( array( 'Bridge Fest', 'The Band', 'Second Band' ), array_column( $spread, 'label' ) );
			$this->assertSame( 2, $queries, 'Warm lookup avoids article queries.' );
		} finally {
			remove_action( 'pre_get_posts', $counter );
		}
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
		$post_id = self::factory()->post->create( array( 'post_type' => 'news_wire' ) );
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
