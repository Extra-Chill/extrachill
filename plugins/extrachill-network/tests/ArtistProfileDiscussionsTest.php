<?php
/**
 * Community discussions shown on canonical artist profiles.
 *
 * @package ExtraChillNetwork
 */

require_once __DIR__ . '/support/NetworkSiteFixtures.php';

final class ArtistProfileDiscussionsTest extends WP_UnitTestCase {
	use NetworkSiteFixtures {
		set_up as private set_up_network_sites;
		tear_down as private tear_down_network_sites;
	}

	/** Discussions are remembered per profile for the request, so every test uses its own profile. */
	private static int $next_profile_id = 700;

	private int $profile_id;

	protected static function network_site_keys(): array {
		return array( 'artist', 'community' );
	}

	/** Render from the Artist site, with Community's persisted topic route in place. */
	public function set_up() {
		$this->set_up_network_sites();
		$_SERVER['HTTPS'] = 'on';
		$this->set_permalink_structure( '/%postname%/' );
		$this->register_owner_post_type( 'artist_profile' );
		$this->register_owner_post_type( 'topic' );
		register_post_status( 'closed', array( 'public' => true ) );
		register_taxonomy_for_object_type( 'artist', 'topic' );
		$this->on_site(
			'community',
			function (): void {
				update_option( '_bbp_topic_slug', 't' );
				update_option( '_bbp_include_root', 0 );
				update_option( 'rewrite_rules', array( 't/([^/]+)/?$' => 'index.php?topic=$matches[1]' ) );
				// Offset Community's term IDs from main's.
				$this->create_artist_term( 'padding-act', 'Padding Act' );
				$this->create_artist_term( 'second-padding-act', 'Second Padding Act' );
			}
		);
		$this->profile_id = $this->create_artist_profile( array( 'import_id' => self::$next_profile_id++ ) );
		switch_to_blog( EC_BLOG_ID_ARTIST );
	}

	public function tear_down() {
		unset( $_SERVER['HTTPS'] );
		$this->tear_down_network_sites();
	}

	private function create_main_term( string $slug ): int {
		return $this->on_site( 'main', fn (): int => $this->create_artist_term( $slug, ucwords( str_replace( '-', ' ', $slug ) ) ) );
	}

	/** Create Community topics tagged with an artist, newest first. */
	private function create_topics( string $slug, array $topics ): int {
		return $this->on_site(
			'community',
			function () use ( $slug, $topics ): int {
				$term_id = $this->create_artist_term( $slug, ucwords( str_replace( '-', ' ', $slug ) ) );
				foreach ( $topics as $index => $topic ) {
					$topic_id = self::factory()->post->create(
						array_merge(
							array(
								'post_type' => 'topic',
								'post_date' => gmdate( 'Y-m-d H:i:s', strtotime( '2026-07-20' ) - $index * DAY_IN_SECONDS ),
							),
							$topic
						)
					);
					wp_set_object_terms( $topic_id, array( $term_id ), 'artist' );
				}
				return $term_id;
			}
		);
	}

	public function test_section_is_registered_through_the_artist_platform_seam(): void {
		$sections = array_column( apply_filters( 'ec_artist_profile_sections', array() ), null, 'id' );

		$this->assertArrayHasKey( 'discussions', $sections );
		$this->assertSame( 50, $sections['discussions']['priority'], 'Discussions follow the existing sections.' );
		$this->assertIsCallable( $sections['discussions']['visible'] );
		$this->assertIsCallable( $sections['discussions']['render'] );
	}

	public function test_public_topics_are_bounded_and_linked_canonically(): void {
		$term_id        = $this->create_main_term( 'kid-lake' );
		$community_term = $this->create_topics(
			'kid-lake',
			array(
				array(
					'post_title'  => 'Private Topic',
					'post_status' => 'private',
				),
				array(
					'post_title' => 'First &amp; Topic',
					'post_name'  => 'first-topic',
				),
				array(
					'post_title'  => 'Closed Topic',
					'post_status' => 'closed',
					'post_name'   => 'closed-topic',
				),
				array(
					'post_title' => 'Japanese Test',
					'post_name'  => 'テスト',
				),
				array(
					'post_title' => 'Fourth Topic',
					'post_name'  => 'fourth-topic',
				),
				array(
					'post_title' => 'Fifth Topic',
					'post_name'  => 'fifth-topic',
				),
			)
		);
		$this->create_topics( 'other-artist', array( array( 'post_name' => 'other-topic' ) ) );
		$this->assertNotSame( $term_id, $community_term, 'The sites share a slug, not a term ID.' );
		$queries = array();
		add_action(
			'pre_get_posts',
			static function ( WP_Query $query ) use ( &$queries ): void {
				if ( 'topic' === $query->get( 'post_type' ) ) {
					$queries[] = array( $query->get( 'no_found_rows' ), $query->get( 'update_post_meta_cache' ) );
				}
			}
		);

		$data = extrachill_network_get_artist_discussions( $this->profile_id, $term_id );

		$this->assertSame( $this->on_site( 'community', static fn () => get_term_link( $community_term ) ), $data['archive_url'] );
		$this->assertStringStartsWith( 'https://community.extrachill.com/', $data['archive_url'] );
		$this->assertSame(
			array(
				'https://community.extrachill.com/t/first-topic/',
				'https://community.extrachill.com/t/closed-topic/',
				'https://community.extrachill.com/t/%e3%83%86%e3%82%b9%e3%83%88/',
				'https://community.extrachill.com/t/fourth-topic/',
			),
			array_column( $data['topics'], 'url' ),
			'Four public or closed topics; encoded slugs are not encoded twice.'
		);
		$this->assertSame( array( array( true, false ) ), $queries, 'One query, without count or meta work.' );
		$this->assert_blog_context( EC_BLOG_ID_ARTIST, 1, 'Lookups restore the Artist blog.' );
		$this->assertTrue( extrachill_network_artist_discussions_visible( $this->profile_id, $term_id ) );
	}

	public function test_rendered_titles_and_links_are_escaped_once(): void {
		$term_id = $this->create_main_term( 'kid-lake' );
		$this->create_topics( 'kid-lake', array( array( 'post_title' => 'First &amp; Topic' ) ) );
		add_filter( 'term_link', static fn ( $url ) => $url . "?source='profile&x=1" );

		$html = get_echo( 'extrachill_network_render_artist_discussions_section', array( $this->profile_id, $term_id ) );

		$this->assertStringContainsString( '>First &amp; Topic</a>', $html );
		$this->assertStringContainsString( '?source=&#039;profile&#038;x=1"', $html );
	}

	public function test_a_missing_topic_route_hides_the_section(): void {
		$term_id = $this->create_main_term( 'quiet-artist' );
		$this->create_topics( 'quiet-artist', array( array() ) );
		$this->on_site( 'community', static fn () => update_option( 'rewrite_rules', array() ) );

		$data = extrachill_network_get_artist_discussions( $this->profile_id, $term_id );

		$this->assertSame( array( '', array() ), array( $data['archive_url'], $data['topics'] ) );
		$this->assertFalse( extrachill_network_artist_discussions_visible( $this->profile_id, $term_id ) );
	}

	public function test_a_missing_community_term_hides_the_section(): void {
		$term_id = $this->create_main_term( 'missing-artist' );

		$this->assertSame( '', extrachill_network_get_artist_discussions( $this->profile_id, $term_id )['archive_url'] );
	}
}
