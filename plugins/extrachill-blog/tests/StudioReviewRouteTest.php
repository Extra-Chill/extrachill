<?php
/**
 * The review article route that Studio reads from the main site.
 *
 * @package ExtraChillBlog
 */

require_once __DIR__ . '/support/BlogSiteFixtures.php';

final class StudioReviewRouteTest extends WP_UnitTestCase {

	use BlogSiteFixtures {
		set_up as private set_up_network_sites;
		tear_down as private tear_down_network_sites;
	}

	private const ROUTE = '/extrachill/v1/blog/studio-review/';

	private int $article_id;

	protected static function network_site_keys(): array {
		return array( 'events' );
	}

	public function set_up() {
		$this->set_up_network_sites();
		$GLOBALS['wp_rest_server'] = null;
		$this->article_id          = $this->create_article( 'administrator', 'pending' );
	}

	public function tear_down() {
		$GLOBALS['wp_rest_server'] = null;
		$this->tear_down_network_sites();
	}

	private function create_article( string $author_role, string $status ): int {
		$post_id = self::factory()->post->create(
			array(
				'post_author'  => self::factory()->user->create( array( 'role' => $author_role ) ),
				'post_status'  => $status,
				'post_content' => 'Article body',
			)
		);
		wp_set_object_terms( $post_id, 'Music', 'category' );
		wp_set_post_tags( $post_id, 'Live' );
		return $post_id;
	}

	private function sign_in( string $role ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
	}

	private function read( int $post_id, string $method = 'GET' ): WP_REST_Response {
		return rest_do_request( new WP_REST_Request( $method, self::ROUTE . $post_id ) );
	}

	private function assert_error( int $status, string $code, WP_REST_Response $response ): void {
		$this->assertSame( $status, $response->get_status() );
		$this->assertSame( $code, $response->get_data()['code'] );
	}

	public function test_route_is_registered_once_with_the_blog_handlers(): void {
		$handlers = rest_get_server()->get_routes( 'extrachill/v1' )[ self::ROUTE . '(?P<id>[1-9][0-9]*)' ];
		$this->assertCount( 1, $handlers );
		$this->assertSame( array( 'GET' => true ), $handlers[0]['methods'] );
		$this->assertSame( 'ec_blog_can_read_studio_review', $handlers[0]['permission_callback'] );
		$this->assertSame( 'ec_blog_read_studio_review', $handlers[0]['callback'] );
		$this->assertSame( array(), $handlers[0]['args'] );
	}

	public function test_editor_reads_a_pending_team_article(): void {
		$this->sign_in( 'editor' );
		$response = $this->read( $this->article_id );

		$this->assertSame( 200, $response->get_status() );
		$article            = $response->get_data();
		$article['content'] = trim( $article['content'] );
		$this->assertSame(
			array(
				'content'        => '<p>Article body</p>',
				'featured_image' => '',
				'categories'     => array( 'Music' ),
				'tags'           => array( 'Live' ),
			),
			$article
		);
	}

	public function test_only_reviewers_may_read(): void {
		wp_set_current_user( 0 );
		$this->assert_error( 401, 'rest_forbidden', $this->read( $this->article_id ) );
		$this->sign_in( 'subscriber' );
		$this->assert_error( 403, 'rest_forbidden', $this->read( $this->article_id ) );
	}

	public function test_articles_outside_the_queue_are_not_found(): void {
		$this->sign_in( 'editor' );
		foreach ( array( $this->create_article( 'administrator', 'publish' ), $this->create_article( 'subscriber', 'pending' ), 999999 ) as $post_id ) {
			$this->assert_error( 404, 'submission_not_found', $this->read( $post_id ) );
		}
		$this->assert_error( 404, 'rest_no_route', $this->read( 0 ) );
		$this->assert_error( 404, 'rest_no_route', $this->read( $this->article_id, 'POST' ) );
	}

	/** The check holds even for a reviewer when it runs on another site. */
	public function test_other_sites_are_refused(): void {
		$this->sign_in( 'editor' );
		$this->assertTrue( ec_blog_can_read_studio_review() );
		$this->assertFalse( $this->on_site( 'events', 'ec_blog_can_read_studio_review' ) );
	}
}
