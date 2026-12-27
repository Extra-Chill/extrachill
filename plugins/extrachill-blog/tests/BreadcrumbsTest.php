<?php
/**
 * The "Blog" crumb on articles and article archives.
 *
 * @package ExtraChillBlog
 */

require_once __DIR__ . '/support/BlogSiteFixtures.php';

final class BreadcrumbsTest extends WP_UnitTestCase {

	use BlogSiteFixtures;

	private const ROOT = '<a href="https://extrachill.com">Extra Chill</a>';

	public function test_articles_and_archives_sit_under_blog(): void {
		$category = self::factory()->category->create();
		$post     = self::factory()->post->create( array( 'post_category' => array( $category ) ) );
		$expected = self::ROOT . ' › <a href="' . esc_url( home_url( '/blog' ) ) . '">Blog</a>';

		foreach ( array( get_permalink( $post ), get_category_link( $category ) ) as $url ) {
			$this->go_to( $url );
			$this->assertSame( $expected, extrachill_blog_breadcrumb_root( self::ROOT ), $url );
			$this->assertSame( array( 'Extra Chill', 'Blog', 'Current' ), $this->schema_names(), $url );
		}
	}

	public function test_pages_and_the_blog_archive_gain_no_blog_crumb(): void {
		$this->go_to( get_permalink( self::factory()->post->create( array( 'post_type' => 'page' ) ) ) );
		$this->assertSame( self::ROOT, extrachill_blog_breadcrumb_root( self::ROOT ) );
		$this->assertSame( array( 'Extra Chill', 'Current' ), $this->schema_names() );

		$this->go_to( home_url( '/' ) );
		set_query_var( 'extrachill_blog_archive', 1 );
		$this->assertSame( self::ROOT, extrachill_blog_breadcrumb_root( self::ROOT ) );
		$this->assertSame( array( 'Extra Chill', 'Blog' ), $this->schema_names() );
	}

	/** Names left after the blog filters a two-item schema trail. */
	private function schema_names(): array {
		$items = array(
			array(
				'name' => 'Extra Chill',
				'url'  => home_url( '/' ),
			),
			array(
				'name' => 'Current',
				'url'  => '',
			),
		);
		return array_column( extrachill_blog_schema_breadcrumb_items( $items ), 'name' );
	}
}
