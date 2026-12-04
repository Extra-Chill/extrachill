<?php
/**
 * Singular objects served at `/` keep their post-backed view identity.
 *
 * @package ExtraChill\Analytics
 */

require_once __DIR__ . '/class-extrachill-analytics-test-case.php';

/**
 * Verify the beacon post ID follows the singular main query, not the route family.
 *
 * Link Pages turns a custom host's root (`extrachill.link/`) into a real
 * singular query. The route still classifies as `home`, but the view must be
 * recorded against the page (#2088).
 */
final class RootSingularViewTest extends Extrachill_Analytics_TestCase {
	/**
	 * Reset the view tracker between tests.
	 */
	public function set_up(): void {
		parent::set_up();

		wp_dequeue_script( 'extrachill-view-tracking' );
		wp_deregister_script( 'extrachill-view-tracking' );
	}

	/**
	 * Remove the view tracker so it never leaks into other tests.
	 */
	public function tear_down(): void {
		wp_dequeue_script( 'extrachill-view-tracking' );
		wp_deregister_script( 'extrachill-view-tracking' );

		parent::tear_down();
	}

	/**
	 * A singular main query rendered at `/` reports its post ID as `home`.
	 */
	public function test_singular_query_at_root_reports_post_id(): void {
		$post_id = self::factory()->post->create(
			array(
				'post_name'   => 'root-link-page',
				'post_status' => 'publish',
				'post_type'   => 'page',
			)
		);
		$this->go_to( get_permalink( $post_id ) );
		$this->assertTrue( is_singular() );

		$this->set_request( 'example.org', 'GET' );
		$_SERVER['REQUEST_URI'] = '/';

		$this->assertSame( $post_id, extrachill_analytics_current_singular_post_id() );

		extrachill_analytics_enqueue_view_tracking();

		$config = $this->view_tracking_config();
		$this->assertSame( $post_id, $config['postId'] );
		$this->assertSame( '/', $config['sourcePath'] );
		$this->assertSame( 'home', $config['routeFamily'] );
		$this->assertSame(
			extrachill_analytics_pageview_proof( $post_id, '/', 'home', 'example.org' ),
			$config['proof']
		);
	}

	/**
	 * A blog home (posts index, not singular) stays a route view.
	 */
	public function test_blog_home_reports_no_post_id(): void {
		self::factory()->post->create( array( 'post_status' => 'publish' ) );
		update_option( 'show_on_front', 'posts' );
		$this->go_to( home_url( '/' ) );
		$this->assertTrue( is_home() );
		$this->assertFalse( is_singular() );

		$this->set_request( 'example.org', 'GET' );
		$_SERVER['REQUEST_URI'] = '/';

		$this->assertSame( 0, extrachill_analytics_current_singular_post_id() );

		extrachill_analytics_enqueue_view_tracking();

		$config = $this->view_tracking_config();
		$this->assertSame( 0, $config['postId'] );
		$this->assertSame( 'home', $config['routeFamily'] );
	}

	/**
	 * Decode the inline view-tracking config emitted for the current request.
	 *
	 * @return array<string,mixed>
	 */
	private function view_tracking_config(): array {
		$this->assertTrue( wp_script_is( 'extrachill-view-tracking', 'enqueued' ) );
		$before = wp_scripts()->get_data( 'extrachill-view-tracking', 'before' );
		$this->assertIsArray( $before );
		$inline = (string) end( $before );
		$this->assertStringStartsWith( 'window.ecViewTracking = ', $inline );

		$config = json_decode( substr( $inline, strlen( 'window.ecViewTracking = ' ), -1 ), true );
		$this->assertIsArray( $config );

		return $config;
	}
}
