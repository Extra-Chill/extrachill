<?php
/**
 * News Wire and Festival Wire singulars emit NewsArticle schema.
 *
 * @package ExtraChill\SEO\Tests
 */

declare( strict_types=1 );

namespace ExtraChill\SEO\Tests\Managed\Schema;

use ExtraChill\SEO\Tests\Support\SeoTestCase;

use function ExtraChill\SEO\Schema\ec_seo_emit_article_schema;

require_once dirname( __DIR__, 2 ) . '/Support/SeoTestCase.php';

final class SchemaArticleNewsWireTest extends SeoTestCase {

	/** Publish a festival-tagged post, visit it and return the graph. */
	private function graph( string $post_type ): array {
		register_taxonomy_for_object_type( 'festival', $post_type );
		$post_id  = self::factory()->post->create( array( 'post_type' => $post_type ) );
		$festival = get_term_by( 'slug', 'wire-fest', 'festival' );
		wp_set_object_terms(
			$post_id,
			$festival ? $festival->term_id : self::factory()->term->create(
				array(
					'taxonomy' => 'festival',
					'name'     => 'Wire Fest',
					'slug'     => 'wire-fest',
				)
			),
			'festival'
		);
		$this->go_to( get_permalink( $post_id ) );
		$this->assertTrue( is_singular( $post_type ) );
		return ec_seo_emit_article_schema( array() );
	}

	public function test_news_wire_is_an_article_post_type(): void {
		$this->assertCount( 1, $this->graph( 'news_wire' ), 'news_wire singulars must emit Article schema.' );
		$this->assertSame( array(), $this->graph( 'page' ) );
	}

	public function test_news_wire_maps_to_news_article(): void {
		$this->assertSame( 'NewsArticle', $this->graph( 'news_wire' )[0]['@type'] );
		$this->assertSame( 'Article', $this->graph( 'post' )[0]['@type'] );
	}

	public function test_wire_enhancements_cover_both_types(): void {
		foreach ( array( 'festival_wire', 'news_wire' ) as $post_type ) {
			$article = $this->graph( $post_type )[0];
			$this->assertSame( 'Wire Fest', $article['articleSection'], $post_type );
			$this->assertSame( array( 'Wire Fest' ), $article['keywords'], $post_type );
		}
		$this->assertArrayNotHasKey( 'articleSection', $this->graph( 'post' )[0] );
	}
}
