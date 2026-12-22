<?php
/**
 * A Studio submission reaches the team through the main site.
 *
 * @package ExtraChillStudio
 */

/** Submit through Compose, with the main site's REST runtime stood in for. */
class Test_Review_Notice extends WP_UnitTestCase {
	// phpcs:disable Squiz.Commenting.FunctionComment.Missing

	private function jobs(): array {
		global $wpdb;
		return $wpdb->get_col( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( EC_USERS_TEAM_DISPATCH_JOB_PREFIX ) . '%' ) );
	}

	public function test_compose_submission_queues_one_team_notice_on_main(): void {
		$main   = (int) ec_get_blog_id( 'main' );
		$studio = self::factory()->blog->create();
		self::factory()->user->create(
			array(
				'role'       => 'editor',
				'user_email' => 'reviewer@example.test',
			)
		);
		update_option( 'admin_email', 'reviewer@example.test' );
		update_option( 'extrachill_studio_review_recipient', 'editors-room' );
		$author  = self::factory()->user->create( array( 'role' => 'contributor' ) );
		$post_id = self::factory()->post->create(
			array(
				'post_author' => $author,
				'post_status' => 'draft',
			)
		);
		wp_set_current_user( $author );

		$actions = array();
		add_filter(
			'pre_as_enqueue_async_action',
			static function ( $pre, $hook, $args ) use ( &$actions ) {
				if ( EC_USERS_REVIEW_NOTIFY_ACTION !== $hook ) {
					return $pre;
				}
				$actions[] = $args;
				return 1;
			},
			10,
			3
		);
		// The write runs in the main site's own request.
		add_filter(
			'pre_http_request',
			static function ( $preempt, $args, $url ) use ( $main, $post_id ) {
				if ( ! str_contains( $url, '/wp/v2/posts/' . $post_id ) ) {
					return $preempt;
				}
				$body = is_string( $args['body'] ) ? json_decode( $args['body'], true ) : $args['body'];
				ec_with_blog(
					$main,
					static fn() => wp_update_post(
						array(
							'ID'          => $post_id,
							'post_status' => $body['status'],
						)
					)
				);
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => wp_json_encode( array( 'id' => $post_id ) ),
				);
			},
			10,
			3
		);

		ec_with_blog(
			$studio,
			function () use ( $post_id ) {
				$request = new WP_REST_Request( 'POST' );
				$request->set_url_params( array( 'id' => $post_id ) );
				$request->set_header( 'Content-Type', 'application/json' );
				$request->set_body( '{"status":"pending"}' );
				// The second save is a client retry of the same submission.
				$this->assertNotWPError( ec_studio_compose_update_post( $request ) );
				$this->assertNotWPError( ec_studio_compose_update_post( $request ) );
				$this->assertSame( array(), $this->jobs() );
			}
		);
		foreach ( $actions as $args ) {
			do_action_ref_array( EC_USERS_REVIEW_NOTIFY_ACTION, $args );
		}

		$this->assertSame( 'pending', get_post_status( $post_id ) );
		$jobs = $this->jobs();
		$this->assertCount( 1, $jobs );
		$job = json_decode( $jobs[0], true );
		$this->assertSame( 'editors-room', $job['recipient'] );
		$this->assertSame( 'reviewer@example.test', $job['email']['to'] );
		$this->assertStringContainsString( 'Post ID: ' . $post_id, $job['agent_message'] );
		$this->assertFalse( function_exists( 'ec_studio_review_dispatch_run' ) );
	}
}
