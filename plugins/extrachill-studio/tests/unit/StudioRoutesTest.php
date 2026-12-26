<?php
/**
 * Studio's Compose and transcription routes, which extrachill-api registers.
 *
 * @package ExtraChillStudio
 */

/** Requests go through the real REST server and create real posts on the main site. */
class Test_Studio_Routes extends WP_UnitTestCase {
	// phpcs:disable Squiz.Commenting.FunctionComment.Missing

	private const COMPOSE = '/extrachill/v1/studio/compose';
	private const DRAFT   = '/extrachill/v1/transcribe/draft';

	public function tear_down(): void {
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	private function request( string $method, string $route, array $body = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, $route );
		if ( array() !== $body ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );
		}
		return rest_do_request( $request );
	}

	/** Sign in an author, with one Studio capability or none. */
	private function sign_in( string $capability = '' ): int {
		$user_id = self::factory()->user->create( array( 'role' => 'author' ) );
		if ( '' !== $capability ) {
			get_user_by( 'id', $user_id )->add_cap( $capability );
		}
		wp_set_current_user( $user_id );
		return $user_id;
	}

	private function assert_denied( int $status, string $code, WP_REST_Response $response ): void {
		$this->assertSame( $status, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( $code, $response->get_data()['code'] );
	}

	public function test_each_route_is_registered_once_per_method(): void {
		$expected = array(
			self::COMPOSE . '/posts'                         => array( 'GET', 'POST' ),
			self::COMPOSE . '/posts/(?P<id>\d+)'           => array( 'GET', 'POST' ),
			self::COMPOSE . '/posts/(?P<id>\d+)/autosaves' => array( 'GET', 'POST' ),
			self::COMPOSE . '/media'                         => array( 'GET', 'POST' ),
			self::COMPOSE . '/media/(?P<id>\d+)'           => array( 'GET' ),
			'/extrachill/v1/transcribe/callback'             => array( 'POST' ),
			self::DRAFT                                      => array( 'POST' ),
		);

		$routes = rest_get_server()->get_routes( 'extrachill/v1' );
		$actual = array();
		foreach ( array_keys( $expected ) as $route ) {
			$this->assertArrayHasKey( $route, $routes );
			$actual[ $route ] = array();
			foreach ( $routes[ $route ] as $handler ) {
				array_push( $actual[ $route ], ...array_keys( $handler['methods'] ) );
			}
		}
		$this->assertSame( $expected, $actual );
	}

	public function test_every_compose_route_requires_studio_access(): void {
		$requests = array(
			array( 'GET', '/posts' ),
			array( 'POST', '/posts' ),
			array( 'GET', '/posts/1' ),
			array( 'POST', '/posts/1' ),
			array( 'GET', '/posts/1/autosaves' ),
			array( 'POST', '/posts/1/autosaves' ),
			array( 'GET', '/media' ),
			array( 'POST', '/media' ),
			array( 'GET', '/media/1' ),
		);
		foreach ( $requests as $request ) {
			wp_set_current_user( 0 );
			$this->assert_denied( 401, 'rest_forbidden', $this->request( $request[0], self::COMPOSE . $request[1] ) );
			$this->sign_in();
			$this->assert_denied( 403, 'rest_forbidden', $this->request( $request[0], self::COMPOSE . $request[1] ) );
		}
	}

	public function test_a_team_member_writes_and_reads_a_draft(): void {
		$user_id = $this->sign_in( 'access_studio' );

		$created = $this->request(
			'POST',
			self::COMPOSE . '/posts',
			array(
				'title'   => 'Tour diary',
				'content' => 'Day one.',
				'status'  => 'publish',
			)
		);
		$this->assertSame( 200, $created->get_status(), (string) wp_json_encode( $created->get_data() ) );
		$post_id = $created->get_data()['id'];
		$this->assertSame( 'draft', get_post_status( $post_id ) );
		$this->assertSame( $user_id, (int) get_post_field( 'post_author', $post_id ) );

		$route   = self::COMPOSE . '/posts/' . $post_id;
		$updated = $this->request( 'POST', $route, array( 'title' => 'Tour diary, part one' ) );
		$this->assertSame( 200, $updated->get_status() );
		$this->assertSame( 'Tour diary, part one', get_post_field( 'post_title', $post_id ) );

		$this->assertSame( $post_id, $this->request( 'GET', $route )->get_data()['id'] );
		$this->assertSame( array( $post_id ), wp_list_pluck( $this->request( 'GET', self::COMPOSE . '/posts' )->get_data(), 'id' ) );

		$autosave = $this->request( 'POST', $route . '/autosaves', array( 'content' => 'Day two.' ) );
		$this->assertSame( 200, $autosave->get_status(), (string) wp_json_encode( $autosave->get_data() ) );
		$this->assertSame( 200, $this->request( 'GET', $route . '/autosaves' )->get_status() );
	}

	public function test_compose_failures_reach_the_editor(): void {
		$user_id   = $this->sign_in( 'access_studio' );
		$published = self::factory()->post->create( array( 'post_author' => $user_id ) );

		$this->assert_denied( 404, 'rest_post_invalid_id', $this->request( 'GET', self::COMPOSE . '/posts/999999' ) );
		$this->assert_denied( 409, 'ec_studio_compose_post_state_conflict', $this->request( 'POST', self::COMPOSE . '/posts/' . $published, array( 'title' => 'Late' ) ) );
		$this->assert_denied( 400, 'no_file', $this->request( 'POST', self::COMPOSE . '/media' ) );
	}

	public function test_a_team_member_reads_media(): void {
		$this->sign_in( 'access_studio' );
		$media = self::factory()->attachment->create();

		$item = $this->request( 'GET', self::COMPOSE . '/media/' . $media );
		$this->assertSame( 200, $item->get_status() );
		$this->assertSame( $media, $item->get_data()['id'] );

		$list = $this->request( 'GET', self::COMPOSE . '/media' );
		$this->assertSame( 200, $list->get_status() );
		$this->assertSame( 1, (int) $list->get_headers()['X-WP-Total'] );
	}

	public function test_saving_a_transcript_requires_transcription_access(): void {
		$body = array(
			'job_id'     => 'job-denied',
			'transcript' => 'Test transcript.',
		);
		$this->assert_denied( 401, 'rest_forbidden', $this->request( 'POST', self::DRAFT, $body ) );
		$this->sign_in( 'access_studio' );
		$this->assert_denied( 403, 'rest_forbidden', $this->request( 'POST', self::DRAFT, $body ) );
	}

	public function test_a_transcript_is_saved_once_per_job(): void {
		$user_id = $this->sign_in( 'access_transcribe' );
		$body    = array(
			'job_id'     => 'job-browser',
			'transcript' => 'Test transcript.',
			'filename'   => 'interview.wav',
		);

		$first = $this->request( 'POST', self::DRAFT, $body );
		$this->assertSame( 200, $first->get_status(), (string) wp_json_encode( $first->get_data() ) );
		$this->assertTrue( $first->get_data()['created'] );
		$this->assertSame( $user_id, (int) get_post_field( 'post_author', $first->get_data()['post_id'] ) );

		$second = $this->request( 'POST', self::DRAFT, $body );
		$this->assertFalse( $second->get_data()['created'] );
		$this->assertSame( $first->get_data()['post_id'], $second->get_data()['post_id'] );
	}

	public function test_an_unusable_transcript_is_refused(): void {
		$this->sign_in( 'access_transcribe' );

		$this->assert_denied( 400, 'rest_missing_callback_param', $this->request( 'POST', self::DRAFT, array( 'job_id' => 'job-empty' ) ) );
		$this->assert_denied(
			400,
			'empty_transcript',
			$this->request(
				'POST',
				self::DRAFT,
				array(
					'job_id'     => 'job-empty',
					'transcript' => ' ',
				)
			)
		);
	}
}
