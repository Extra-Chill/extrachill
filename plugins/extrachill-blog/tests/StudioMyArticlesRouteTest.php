<?php
/**
 * Integration coverage for the main-site inventory used by Studio.
 *
 * @package ExtraChillBlog
 */

require_once __DIR__ . '/support/BlogSiteFixtures.php';

/** Exercise real posts and the REST permission boundary. */
final class StudioMyArticlesRouteTest extends WP_UnitTestCase {

	use BlogSiteFixtures;

	private const ROUTE = '/extrachill/v1/blog/studio-my-articles';

	protected static function network_site_keys(): array {
		return array( 'studio' );
	}

	private function read( array $query = array() ): WP_REST_Response {
		$request = new WP_REST_Request( 'GET', self::ROUTE );
		$request->set_query_params( $query );
		return rest_do_request( $request );
	}

	public function test_lists_only_my_articles_with_status_and_published_views(): void {
		// Studio access without editorial capabilities on main.
		$writer = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		add_user_to_blog( ec_get_blog_id( 'studio' ), $writer, 'subscriber' );
		$this->on_site( 'studio', static function () use ( $writer ) {
			get_user_by( 'id', $writer )->add_cap( 'access_studio' );
		} );
		wp_set_current_user( $writer );

		$other = self::factory()->user->create( array( 'role' => 'author' ) );
		$ids   = array();
		foreach ( array( 'publish', 'draft', 'pending', 'future' ) as $i => $status ) {
			$date           = gmdate( 'Y-m-d H:i:s', time() + ( $i - 2 ) * DAY_IN_SECONDS );
			$ids[ $status ] = self::factory()->post->create(
				array(
					'post_author'   => $writer,
					'post_status'   => $status,
					'post_date_gmt' => $date,
					'post_date'     => get_date_from_gmt( $date ),
				)
			);
			update_post_meta( $ids[ $status ], 'ec_post_views', 37 );
			self::factory()->post->create(
				array(
					'post_author'   => $other,
					'post_status'   => $status,
					'post_date_gmt' => $date,
					'post_date'     => get_date_from_gmt( $date ),
				)
			);
		}
		self::factory()->post->create( array( 'post_author' => $writer, 'post_status' => 'private' ) );

		$response = $this->read( array( 'author' => $other ) );
		$this->assertSame( 200, $response->get_status() );
		$rows = $response->get_data()['articles'];
		$this->assertSame( array_reverse( array_values( $ids ) ), array_column( $rows, 'id' ) );
		$this->assertSame( array( 'Scheduled', 'In review', 'Draft', 'Published' ), array_column( $rows, 'status_label' ) );
		$this->assertSame( get_the_date( '', $ids['future'] ), $rows[0]['date'] );
		foreach ( array_slice( $rows, 0, 3 ) as $row ) {
			$this->assertArrayNotHasKey( 'views', $row );
			$this->assertArrayNotHasKey( 'url', $row );
		}
		$this->assertSame( 37, $rows[3]['views'] );
		$this->assertSame( get_permalink( $ids['publish'] ), $rows[3]['url'] );
	}

	public function test_pages_without_repeating_same_date_posts(): void {
		$writer = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $writer );
		$ids = self::factory()->post->create_many( 21, array( 'post_author' => $writer, 'post_date' => '2026-01-01 12:00:00' ) );

		$first  = $this->read()->get_data();
		$second = $this->read( array( 'page' => 2 ) )->get_data();
		$this->assertTrue( $first['has_more'] );
		$this->assertCount( 20, $first['articles'] );
		$this->assertFalse( $second['has_more'] );
		$this->assertSame( array_reverse( $ids ), array_column( array_merge( $first['articles'], $second['articles'] ), 'id' ) );
	}

	public function test_main_route_is_read_only_and_requires_studio_access(): void {
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->read()->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->read()->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 404, rest_do_request( new WP_REST_Request( 'POST', self::ROUTE ) )->get_status() );
		// Route affinity forwards a REST call made on Studio, so ask the permission check itself.
		$this->assertTrue( ec_blog_can_read_studio_my_articles() );
		$this->assertFalse( $this->on_site( 'studio', 'ec_blog_can_read_studio_my_articles' ) );
	}
}
