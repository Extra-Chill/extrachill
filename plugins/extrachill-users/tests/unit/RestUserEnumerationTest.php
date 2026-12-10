<?php
/**
 * Anonymous REST user enumeration is refused; authenticated reads match core.
 *
 * @package ExtraChill\Users
 */

/**
 * Verify the /wp/v2/users read guard.
 */
class Test_Rest_User_Enumeration extends WP_UnitTestCase {

	/**
	 * Author with a published post (publicly listable in core).
	 *
	 * @var int
	 */
	private int $author_id;

	/**
	 * Create a publicly listable author.
	 */
	protected function setUp(): void {
		parent::setUp();
		require_once dirname( __DIR__, 2 ) . '/inc/core/rest-user-enumeration.php';

		$this->author_id = self::factory()->user->create(
			array(
				'user_login' => 'enumtarget',
				'role'       => 'author',
			)
		);
		self::factory()->post->create(
			array(
				'post_author' => $this->author_id,
				'post_status' => 'publish',
			)
		);
	}

	/**
	 * Reset authentication state.
	 */
	protected function tearDown(): void {
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	/**
	 * Dispatch a GET request.
	 *
	 * @param string $route Route.
	 * @param array  $query Query params.
	 * @return WP_REST_Response
	 */
	private function get( string $route, array $query = array() ): WP_REST_Response {
		$request = new WP_REST_Request( 'GET', $route );
		$request->set_query_params( $query );
		return rest_get_server()->dispatch( $request );
	}

	public function test_anonymous_list_is_unauthorized() {
		wp_set_current_user( 0 );
		$response = $this->get(
			'/wp/v2/users',
			array(
				'per_page' => 1,
				'orderby'  => 'id',
				'order'    => 'asc',
			)
		);

		$this->assertSame( 401, $response->get_status() );
		$this->assertSame( 'rest_user_cannot_view', $response->get_data()['code'] );
		$this->assertStringNotContainsString( 'enumtarget', wp_json_encode( $response->get_data() ) );
	}

	public function test_anonymous_single_is_unauthorized() {
		wp_set_current_user( 0 );
		$response = $this->get( '/wp/v2/users/' . $this->author_id );

		$this->assertSame( 401, $response->get_status() );
		$this->assertSame( 'rest_user_cannot_view', $response->get_data()['code'] );
	}

	public function test_subscriber_list_behaves_as_core() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$response = $this->get( '/wp/v2/users' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertContains( $this->author_id, wp_list_pluck( $response->get_data(), 'id' ) );
	}

	public function test_subscriber_single_published_author_behaves_as_core() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$response = $this->get( '/wp/v2/users/' . $this->author_id );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $this->author_id, $response->get_data()['id'] );
	}

	public function test_users_me_authenticated_is_ok() {
		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $user_id );
		$response = $this->get( '/wp/v2/users/me' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $user_id, $response->get_data()['id'] );
	}

	public function test_users_me_anonymous_keeps_core_response() {
		wp_set_current_user( 0 );
		$response = $this->get( '/wp/v2/users/me' );

		$this->assertSame( 401, $response->get_status() );
		$this->assertSame( 'rest_not_logged_in', $response->get_data()['code'] );
	}

	public function test_non_read_handlers_are_not_wrapped() {
		$routes = rest_get_server()->get_routes();
		foreach ( $routes['/wp/v2/users'] as $handler ) {
			if ( isset( $handler['methods']['POST'] ) ) {
				$this->assertNotInstanceOf( Closure::class, $handler['permission_callback'] );
			}
		}
		$this->assertArrayHasKey( '/wp/v2/users/me', $routes );
	}
}
