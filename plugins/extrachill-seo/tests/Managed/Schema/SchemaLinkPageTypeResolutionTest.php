<?php
/**
 * Link Page schema on the Link Pages site.
 *
 * @package ExtraChill\SEO\Tests
 */

declare( strict_types=1 );

namespace ExtraChill\SEO\Tests\Managed\Schema;

use ExtraChill\SEO\Tests\Support\SeoTestCase;

use function ExtraChill\SEO\Schema\ec_seo_emit_link_page_schema;

require_once dirname( __DIR__, 2 ) . '/Support/SeoTestCase.php';

final class SchemaLinkPageTypeResolutionTest extends SeoTestCase {

	private int $artist_id;

	public function set_up(): void {
		parent::set_up();
		$this->use_site( 'artist' );
		$this->artist_id = self::factory()->post->create(
			array(
				'post_type'  => 'artist_profile',
				'post_title' => 'Bobby Baker',
			)
		);
		restore_current_blog();
		$this->use_site( 'link_pages' );
	}

	/** Publish a post owned by the artist, visit it and return the graph. */
	private function graph( string $post_type ): array {
		$post_id = self::factory()->post->create(
			array(
				'post_type' => $post_type,
				'post_name' => 'bobby-baker',
			)
		);
		add_post_meta(
			$post_id,
			EC_LINK_PAGE_OWNER_META_KEY,
			ec_format_link_page_owner_reference(
				array(
					'kind'      => 'post',
					'subtype'   => 'artist_profile',
					'blog_id'   => ec_get_blog_id( 'artist' ),
					'object_id' => $this->artist_id,
				)
			)
		);
		$this->go_to( home_url( "/?p={$post_id}&post_type={$post_type}" ) );
		$this->assertTrue( is_singular( $post_type ) );
		return ec_seo_emit_link_page_schema( array() );
	}

	public function test_guard_resolves_type_for_the_serving_site(): void {
		$graph = $this->graph( ec_link_page_post_type( get_current_blog_id() ) );

		$this->assertCount( 1, $graph );
		$this->assertSame( 'ProfilePage', $graph[0]['@type'] );
		$this->assertSame( 'https://extrachill.link/bobby-baker/', $graph[0]['url'] );
		$this->assertSame( array(), $this->graph( 'post' ) );
	}

	public function test_artist_schema_uses_contract_identity(): void {
		$blog_id = get_current_blog_id();
		$stack   = $GLOBALS['_wp_switched_stack'];
		$graph   = $this->graph( 'ec_link_page' );

		$identity = ec_get_artist_identity( array( 'profile_id' => $this->artist_id ) );
		$this->assertStringStartsWith( ec_get_site_url( 'artist' ), $identity['permalink'] );
		$this->assertSame( 'Bobby Baker', $graph[0]['name'] );
		$this->assertSame( array( '@id' => $identity['permalink'] . '#musicgroup' ), $graph[0]['mainEntity'] );
		$this->assertSame( $blog_id, get_current_blog_id() );
		$this->assertSame( $stack, $GLOBALS['_wp_switched_stack'] );
	}

	public function test_legacy_post_type_emits_no_schema(): void {
		register_post_type( 'artist_link_page', array( 'public' => true ) );
		try {
			$this->assertSame( array(), $this->graph( 'artist_link_page' ) );
		} finally {
			unregister_post_type( 'artist_link_page' );
		}
	}
}
