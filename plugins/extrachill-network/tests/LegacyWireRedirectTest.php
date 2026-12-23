<?php
/**
 * Tests for the main site's /festival-wire/* redirects.
 *
 * They resolve straight to the final /news/ URL, so there is never a chain
 * through the wire site.
 *
 * @package ExtraChillNetwork
 */

declare( strict_types=1 );


require_once __DIR__ . '/support/NetworkSiteFixtures.php';

/**
 * @group redirects
 */
class LegacyWireRedirectTest extends WP_UnitTestCase {
	use NetworkSiteFixtures;

	private const WIRE = 'https://wire.extrachill.com';

	protected static function network_site_keys(): array {
		return array( 'wire' );
	}

	public function test_stories_go_straight_to_news(): void {
		$this->create_wire_post( 'news_wire', 'coachella-sets' );

		$target = self::WIRE . '/news/coachella-sets/';
		$this->assertSame( $target, ec_resolve_legacy_wire_path( '/festival-wire/coachella-sets/', self::WIRE ) );
		$this->assertSame( $target, ec_resolve_legacy_wire_path( '/festival-wire/coachella-sets-2', self::WIRE . '/' ), 'Stale numeric suffixes still resolve.' );
		$this->assertSame( 1, get_current_blog_id() );
		$this->assertFalse( ms_is_switched() );
	}

	public function test_exact_slug_wins_over_the_cleaned_slug(): void {
		$this->create_wire_post( 'news_wire', 'lineup' );
		$this->create_wire_post( 'news_wire', 'lineup-2' );

		$this->assertSame( 'lineup-2', ec_resolve_festival_wire_slug( 'lineup-2' ) );
	}

	public function test_archive_and_pagination_go_straight_to_news(): void {
		$this->assertSame( self::WIRE . '/news/', ec_resolve_legacy_wire_path( '/festival-wire/', self::WIRE ) );
		$this->assertSame( self::WIRE . '/news/page/3/', ec_resolve_legacy_wire_path( '/festival-wire/page/3/', self::WIRE ) );
		$this->assertNull( ec_resolve_legacy_wire_path( '/festival-wire-extra/', self::WIRE ) );
	}

	public function test_drafts_unknown_slugs_and_main_site_posts_never_redirect(): void {
		$this->create_wire_post( 'news_wire', 'draft-story', 'draft' );
		self::factory()->post->create(
			array(
				'post_type' => 'news_wire',
				'post_name' => 'main-site-story',
			)
		);

		$this->assertNull( ec_resolve_festival_wire_slug( 'draft-story' ) );
		$this->assertNull( ec_resolve_festival_wire_slug( 'missing' ) );
		$this->assertNull( ec_resolve_festival_wire_slug( 'main-site-story' ), 'Slug lookups run on the wire site.' );
		$this->assertSame( 1, get_current_blog_id() );
		$this->assertFalse( ms_is_switched() );
	}

	public function test_request_redirects_once_to_the_final_url(): void {
		$this->create_wire_post( 'news_wire', 'coachella-sets' );
		$request = $_SERVER['REQUEST_URI'] ?? null;
		$seen    = null;
		add_filter(
			'wp_redirect',
			static function ( $location, $status ) use ( &$seen ) {
				$seen = array( $location, $status );
				throw new RuntimeException( 'redirected' ); // Stop before the handler exits.
			},
			10,
			2
		);

		$_SERVER['REQUEST_URI'] = '/festival-wire/coachella-sets-2/?utm_source=x';
		try {
			ec_handle_legacy_path_redirects();
			$this->fail( 'The legacy URL did not redirect.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'redirected', $e->getMessage() );
		} finally {
			$_SERVER['REQUEST_URI'] = $request;
		}
		$this->assertSame( array( self::WIRE . '/news/coachella-sets/', 301 ), $seen );
	}

	/**
	 * Create a post on the wire site.
	 *
	 * @param string $post_type Post type.
	 * @param string $slug      Post slug.
	 * @param string $status    Post status.
	 */
	private function create_wire_post( string $post_type, string $slug, string $status = 'publish' ): int {
		return $this->on_site(
			'wire',
			static fn() => self::factory()->post->create(
				array(
					'post_type'   => $post_type,
					'post_name'   => $slug,
					'post_status' => $status,
				)
			)
		);
	}
}
