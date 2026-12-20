<?php

declare( strict_types=1 );

namespace ExtraChill\SEO\Tests\Unit\Schema;

use PHPUnit\Framework\TestCase;

/**
 * Article schema supports the canonical News Wire post type.
 */
final class SchemaArticleNewsWireTest extends TestCase {

	public function test_news_wire_is_an_article_post_type(): void {
		self::assertStringContainsString(
			"array( 'post', 'news_wire' )",
			$this->source(),
			'news_wire singulars must emit Article schema.'
		);
	}

	public function test_news_wire_maps_to_news_article(): void {
		self::assertMatchesRegularExpression(
			"/'news_wire'\\s*=>\\s*'NewsArticle'/",
			$this->source()
		);
	}

	public function test_wire_enhancements_cover_news_wire(): void {
		self::assertStringContainsString(
			"'news_wire' === \$post->post_type",
			$this->source()
		);
	}

	private function source(): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local fixture.
		return (string) file_get_contents( dirname( __DIR__, 3 ) . '/inc/schema/schema-article.php' );
	}
}
