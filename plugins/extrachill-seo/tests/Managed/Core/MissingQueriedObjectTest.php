<?php
/**
 * Public archives that resolve no single term, author or page.
 *
 * @package ExtraChill\SEO\Tests
 */

declare( strict_types=1 );

namespace ExtraChill\SEO\Tests\Managed\Core;

use ExtraChill\SEO\Tests\Support\SeoTestCase;

use function ExtraChill\SEO\Core\ec_seo_get_final_canonical_url;
use function ExtraChill\SEO\Core\ec_seo_get_meta_description;
use function ExtraChill\SEO\Schema\ec_seo_emit_webpage_schema;
use function ExtraChill\SEO\Schema\ec_seo_get_breadcrumb_items;

require_once dirname( __DIR__, 2 ) . '/Support/SeoTestCase.php';

final class MissingQueriedObjectTest extends SeoTestCase {

	public function set_up(): void {
		parent::set_up();
		$this->use_site( 'main' );
	}

	/** Run code that may not raise a PHP warning, such as reading a property of null. */
	private function without_warnings( callable $run ) {
		$warnings = array();
		set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- collects warnings for the assertion below.
			static function ( int $level, string $message ) use ( &$warnings ): bool {
				unset( $level );
				$warnings[] = $message;
				return true;
			}
		);
		try {
			$result = $run();
		} finally {
			restore_error_handler();
		}
		$this->assertSame( array(), $warnings );
		return $result;
	}

	/** Breadcrumb names of the current page. */
	private function crumbs(): array {
		return $this->without_warnings( static fn() => wp_list_pluck( ec_seo_get_breadcrumb_items(), 'name' ) );
	}

	/** Publish a post with the term "alpha". */
	private function publish_alpha( string $taxonomy ): void {
		$term = self::factory()->term->create(
			array(
				'taxonomy' => $taxonomy,
				'name'     => 'alpha',
				'slug'     => 'alpha',
			)
		);
		wp_set_object_terms( self::factory()->post->create(), array( $term ), $taxonomy );
	}

	public function test_tag_archive_led_by_a_missing_tag_has_no_nameless_breadcrumb(): void {
		$this->publish_alpha( 'post_tag' );
		$this->go_to( home_url( '/?tag=aaa-missing,alpha' ) );
		$this->assertTrue( is_tag() );
		$this->assertFalse( is_404() );
		$this->assertNull( get_queried_object() );

		$this->assertSame( array( 'Extra Chill' ), $this->crumbs() );
		$this->assertSame( '', ec_seo_get_final_canonical_url() );
	}

	public function test_category_archive_led_by_a_missing_category_has_no_nameless_breadcrumb(): void {
		$this->publish_alpha( 'category' );
		$this->go_to( home_url( '/?category_name=aaa-missing,alpha' ) );
		$this->assertTrue( is_category() );
		$this->assertFalse( is_404() );
		$this->assertNull( get_queried_object() );

		$this->assertSame( array( 'Extra Chill' ), $this->crumbs() );
		$this->assertSame( '', ec_seo_get_final_canonical_url() );
	}

	/** An archive that excludes an author serves posts but belongs to nobody. */
	private function visit_author_archive_without_a_user(): void {
		$author = self::factory()->user->create( array( 'description' => 'Biography of somebody else.' ) );
		self::factory()->post->create( array( 'post_author' => $author ) );
		$this->go_to( home_url( '/?author=-999999' ) );
		$this->assertTrue( is_author() );
		$this->assertFalse( is_404() );
		$this->assertNotInstanceOf( \WP_User::class, get_queried_object() );
		$GLOBALS['authordata'] = get_userdata( $author );
	}

	public function test_author_archive_without_a_user_has_no_canonical(): void {
		$this->visit_author_archive_without_a_user();
		$this->assertSame( '', $this->without_warnings( static fn() => ec_seo_get_final_canonical_url() ) );
	}

	public function test_author_archive_without_a_user_borrows_no_biography(): void {
		$this->visit_author_archive_without_a_user();
		$this->assertSame( '', ec_seo_get_meta_description() );
	}

	public function test_author_archive_without_a_user_has_no_nameless_breadcrumb(): void {
		$this->visit_author_archive_without_a_user();
		$this->assertSame( array( 'Extra Chill' ), $this->crumbs() );
	}

	public function test_real_archives_keep_their_tags(): void {
		$author = self::factory()->user->create(
			array(
				'description'  => 'Writes about bands.',
				'display_name' => 'Ada Writer',
			)
		);
		self::factory()->post->create( array( 'post_author' => $author ) );
		$this->go_to( get_author_posts_url( $author ) );
		$this->assertSame( get_author_posts_url( $author ), ec_seo_get_final_canonical_url() );
		$this->assertSame( 'Writes about bands.', ec_seo_get_meta_description() );
		$this->assertSame( array( 'Extra Chill', 'Ada Writer' ), $this->crumbs() );

		$this->publish_alpha( 'post_tag' );
		$this->go_to( home_url( '/?tag=alpha' ) );
		$this->assertSame( get_term_link( 'alpha', 'post_tag' ), ec_seo_get_final_canonical_url() );
		$this->assertSame( array( 'Extra Chill', 'alpha' ), $this->crumbs() );
	}

	public function test_breadcrumb_skips_a_parent_category_that_no_longer_exists(): void {
		global $wpdb;
		$parent = self::factory()->category->create( array( 'name' => 'Parent' ) );
		$child  = self::factory()->category->create(
			array(
				'name'   => 'Child',
				'parent' => $parent,
			)
		);
		self::factory()->post->create( array( 'post_category' => array( $child ) ) );
		$this->go_to( get_category_link( $child ) );
		$this->assertSame( array( 'Extra Chill', 'Parent', 'Child' ), $this->crumbs() );

		$wpdb->update( $wpdb->term_taxonomy, array( 'parent' => 999999 ), array( 'term_id' => $child ) );
		clean_term_cache( array( $child, $parent ), 'category' );
		$this->go_to( get_category_link( $child ) );
		$this->assertSame( array( 'Extra Chill', 'Child' ), $this->crumbs() );
	}

	public function test_posts_page_that_no_longer_exists_canonicalizes_to_home(): void {
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', 0 );
		update_option( 'page_for_posts', 999999 );
		$this->go_to( home_url( '/' ) );
		$this->assertTrue( is_home() );
		$this->assertFalse( is_front_page() );
		$first = ec_seo_get_final_canonical_url();
		set_query_var( 'paged', 2 );

		$this->assertSame(
			array( home_url( '/' ), home_url( '/page/2/' ) ),
			array( $first, ec_seo_get_final_canonical_url() )
		);
	}

	public function test_virtual_singular_without_a_post_has_no_dates(): void {
		$this->go_to( home_url( '/' ) );
		$this->make_virtual_singular();
		$GLOBALS['post'] = null;

		$webpage = ec_seo_emit_webpage_schema( array() )[0];
		$this->assertArrayNotHasKey( 'datePublished', $webpage );
		$this->assertArrayNotHasKey( 'dateModified', $webpage );
	}

	public function test_virtual_singular_describes_the_global_post(): void {
		$post_id = self::factory()->post->create( array( 'post_date' => '2026-01-02 03:04:05' ) );
		set_post_thumbnail( $post_id, self::factory()->attachment->create_object( 'cover.jpg', 0, array( 'post_mime_type' => 'image/jpeg' ) ) );
		$this->go_to( home_url( '/' ) );
		$this->make_virtual_singular();
		$GLOBALS['post'] = get_post( $post_id );

		$webpage = $this->without_warnings( static fn() => ec_seo_emit_webpage_schema( array() ) )[0];
		$this->assertSame( get_the_date( 'c', $post_id ), $webpage['datePublished'] );
		$this->assertStringEndsWith( 'cover.jpg', $webpage['primaryImageOfPage']['url'] );
	}

	/** A plugin-driven singular view: the flag is set, no post was queried. */
	private function make_virtual_singular(): void {
		$query = $GLOBALS['wp_query'];
		$query->init_query_flags();
		$query->is_singular       = true;
		$query->post              = null;
		$query->queried_object    = null;
		$query->queried_object_id = null;
		$this->assertTrue( is_singular() );
		$this->assertNull( get_queried_object() );
	}
}
