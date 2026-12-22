<?php
/**
 * Tests for the main site's /festival-wire/* redirects.
 *
 * They resolve straight to the final wire URL for both festival_wire and
 * migrated news_wire posts, so there is never a chain through the wire site.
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

	public function test_unmigrated_post_keeps_its_festival_wire_url(): void {
		$this->create_wire_post( 'festival_wire', 'bonnaroo-lineup' );

		$target = ec_resolve_festival_wire_target( 'bonnaroo-lineup' );
		$this->assertSame(
			array(
				'slug'      => 'bonnaroo-lineup',
				'post_type' => 'festival_wire',
			),
			$target
		);
		$this->assertSame( self::WIRE . '/festival-wire/bonnaroo-lineup/', ec_build_legacy_wire_post_url( self::WIRE, $target['post_type'], $target['slug'] ) );
		$this->assertSame( 'bonnaroo-lineup', ec_resolve_festival_wire_slug( 'bonnaroo-lineup' ) );
		$this->assertSame( 1, get_current_blog_id() );
	}

	public function test_migrated_post_goes_straight_to_news_with_a_cleaned_slug(): void {
		$this->create_wire_post( 'news_wire', 'coachella-sets' );

		$target = ec_resolve_festival_wire_target( 'coachella-sets-2' );
		$this->assertSame(
			array(
				'slug'      => 'coachella-sets',
				'post_type' => 'news_wire',
			),
			$target
		);
		$this->assertSame( self::WIRE . '/news/coachella-sets/', ec_build_legacy_wire_post_url( self::WIRE . '/', $target['post_type'], $target['slug'] ) );
	}

	public function test_drafts_unknown_slugs_and_main_site_posts_never_redirect(): void {
		$this->create_wire_post( 'news_wire', 'draft-story', 'draft' );
		self::factory()->post->create(
			array(
				'post_type' => 'news_wire',
				'post_name' => 'main-site-story',
			)
		);

		$this->assertNull( ec_resolve_festival_wire_target( 'draft-story' ) );
		$this->assertNull( ec_resolve_festival_wire_target( 'missing' ) );
		$this->assertNull( ec_resolve_festival_wire_target( 'main-site-story' ), 'Slug lookups run on the wire site.' );
		$this->assertSame( 1, get_current_blog_id() );
		$this->assertFalse( ms_is_switched() );
	}

	public function test_archive_follows_the_remaining_festival_wire_posts(): void {
		$post_id = $this->create_wire_post( 'festival_wire', 'last-one' );
		self::factory()->post->create( array( 'post_type' => 'festival_wire' ) );
		$this->assertSame( self::WIRE . '/festival-wire/', ec_get_legacy_wire_archive_url( self::WIRE ) );

		$this->on_site( 'wire', static fn() => wp_update_post( array( 'ID' => $post_id, 'post_type' => 'news_wire' ) ) );
		$this->create_wire_post( 'festival_wire', 'unpublished', 'draft' );
		$this->assertSame( self::WIRE . '/news/', ec_get_legacy_wire_archive_url( self::WIRE ), 'Only published posts on the wire site decide.' );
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
