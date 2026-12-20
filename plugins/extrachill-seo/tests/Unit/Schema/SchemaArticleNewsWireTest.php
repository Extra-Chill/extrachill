<?php

declare( strict_types=1 );

namespace ExtraChill\SEO\Tests\Unit\Schema;

use PHPUnit\Framework\TestCase;

/**
 * Article schema must treat news_wire like festival_wire while both post
 * types are live during the News Wire migration (extrachill#2695).
 */
final class SchemaArticleNewsWireTest extends TestCase {

	public function test_news_wire_is_an_article_post_type(): void {
		self::assertStringContainsString(
			"array( 'post', 'festival_wire', 'news_wire' )",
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

	public function test_wire_enhancements_cover_both_types(): void {
		self::assertStringContainsString(
			"in_array( \$post->post_type, array( 'festival_wire', 'news_wire' ), true )",
			$this->source()
		);
	}

	private function source(): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local fixture.
		return (string) file_get_contents( dirname( __DIR__, 3 ) . '/inc/schema/schema-article.php' );
	}
}
