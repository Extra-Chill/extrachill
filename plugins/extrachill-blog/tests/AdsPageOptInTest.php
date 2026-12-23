<?php
/**
 * Main-site pages show ads only when a feature opts them in.
 *
 * @package ExtraChillBlog
 */

require_once __DIR__ . '/support/BlogSiteFixtures.php';

final class AdsPageOptInTest extends WP_UnitTestCase {

	use BlogSiteFixtures;

	/** Visit a post and ask the network ad filter about the request. */
	private function visit_is_blocked( int $post_id ): bool {
		$this->go_to( get_permalink( $post_id ) );
		$context = extrachill_get_ad_request_context();
		$this->assertSame( 1, $context['blog_id'] );
		$this->assertSame( $post_id, $context['post_id'] );
		return apply_filters( 'extrachill_should_block_ads', false, $context );
	}

	private function create_page(): int {
		return self::factory()->post->create( array( 'post_type' => 'page' ) );
	}

	private function opt_in( int $page_id ): void {
		add_filter( 'extrachill_page_allows_ads', static fn ( $allows, $post_id ) => $page_id === $post_id, 10, 2 );
	}

	public function test_pages_are_blocked_until_opted_in(): void {
		$page_id  = $this->create_page();
		$other_id = $this->create_page();
		$this->assertTrue( $this->visit_is_blocked( $page_id ) );
		$this->assertTrue( is_page( $page_id ) );

		$this->opt_in( $page_id );
		$this->assertFalse( $this->visit_is_blocked( $page_id ) );
		$this->assertTrue( $this->visit_is_blocked( $other_id ), 'Other pages stay blocked.' );
	}

	public function test_a_page_without_an_id_stays_blocked(): void {
		add_filter( 'extrachill_page_allows_ads', '__return_true' );
		$context = array(
			'blog_id' => 1,
			'is_page' => true,
		);
		$this->assertTrue( apply_filters( 'extrachill_should_block_ads', false, $context ) );
	}

	public function test_an_opted_in_front_page_stays_blocked(): void {
		$page_id = $this->create_page();
		$this->opt_in( $page_id );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $page_id );

		$this->assertTrue( $this->visit_is_blocked( $page_id ) );
		$this->assertTrue( is_front_page() && is_page() );
	}

	public function test_an_earlier_block_is_kept(): void {
		$page_id = $this->create_page();
		$this->opt_in( $page_id );
		add_filter( 'extrachill_should_block_ads', '__return_true', 5 );
		$this->assertTrue( $this->visit_is_blocked( $page_id ) );
	}

	public function test_posts_show_ads(): void {
		$this->assertFalse( $this->visit_is_blocked( self::factory()->post->create() ) );
		$this->assertTrue( is_singular( 'post' ) );
	}
}
