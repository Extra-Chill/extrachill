<?php
/**
 * Integration coverage for front-end comment editing through core REST.
 *
 * @package ExtraChillUsers
 */

/** Integration tests for comment editing policy. */
class Test_Comment_Editing extends WP_UnitTestCase {
	/**
	 * The comment author.
	 *
	 * @var int
	 */
	private $author_id;

	/**
	 * The parent post.
	 *
	 * @var int
	 */
	private $post_id;

	/**
	 * The pending comment.
	 *
	 * @var int
	 */
	private $comment_id;

	/** Create the test comment and sign in as its author. */
	public function set_up(): void {
		parent::set_up();
		$posted           = gmdate( 'Y-m-d H:i:s', time() - 2 * HOUR_IN_SECONDS );
		$this->author_id  = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->post_id    = self::factory()->post->create();
		$this->comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID'  => $this->post_id,
				'user_id'          => $this->author_id,
				'comment_type'     => 'comment',
				'comment_approved' => '0',
				'comment_content'  => 'Original comment',
				'comment_date'     => get_date_from_gmt( $posted ),
				'comment_date_gmt' => $posted,
			)
		);
		wp_set_current_user( $this->author_id );
	}

	/** Clear the request user. */
	public function tear_down(): void {
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/** Owners can edit and trash pending comments without approving them. */
	public function test_author_can_edit_pending_comment_and_trash_it(): void {
		$this->assertTrue( current_user_can( 'edit_comment', $this->comment_id ) );
		$this->assertFalse( current_user_can( 'edit_post', $this->post_id ) );
		$this->assertSame( 200, $this->dispatch( 'POST', array( 'content' => 'Edited comment' ) )->get_status() );
		$this->assertSame( 'Edited comment', get_comment( $this->comment_id )->comment_content );
		$this->assertSame( '0', get_comment( $this->comment_id )->comment_approved );
		$this->assertSame( 200, $this->dispatch( 'DELETE' )->get_status() );
		$this->assertSame( 'trash', get_comment( $this->comment_id )->comment_approved );
	}

	/** Approved comments are editable, but the ownership grant excludes other types. */
	public function test_ownership_grant_is_for_regular_comments(): void {
		wp_set_comment_status( $this->comment_id, 'approve' );
		$this->assertSame( 200, $this->dispatch( 'POST', array( 'content' => 'Approved edit' ) )->get_status() );
		wp_update_comment(
			array(
				'comment_ID'   => $this->comment_id,
				'comment_type' => 'pingback',
			)
		);
		$this->assertFalse( current_user_can( 'edit_comment', $this->comment_id ) );
	}

	/** The ownership grant does not extend to other members. */
	public function test_another_member_cannot_edit_or_delete(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertContains( $this->dispatch( 'POST', array( 'content' => 'Not mine' ) )->get_status(), array( 401, 403 ) );
		$this->assertContains( $this->dispatch( 'DELETE' )->get_status(), array( 401, 403 ) );
		$this->assertSame( 'Original comment', get_comment( $this->comment_id )->comment_content );
	}

	/** Protected fields and permanent deletion are rejected before writing. */
	public function test_author_cannot_change_other_fields_or_force_delete(): void {
		$fields = array(
			'status'       => 'approve',
			'author'       => self::factory()->user->create(),
			'author_email' => 'different@example.org',
			'post'         => self::factory()->post->create(),
			'date'         => '2026-01-01T00:00:00',
			'date_gmt'     => '2026-01-01T00:00:00',
			'parent'       => self::factory()->comment->create( array( 'comment_post_ID' => $this->post_id ) ),
			'meta'         => array( 'example' => 'value' ),
		);
		$before = get_comment( $this->comment_id, ARRAY_A );
		foreach ( $fields as $field => $value ) {
			$result = $this->dispatch(
				'POST',
				array(
					$field    => $value,
					'content' => 'Must not be saved',
				)
			);
			$this->assertSame( 403, $result->get_status(), $field );
			$this->assertSame( 'extrachill_comment_content_only', $result->get_data()['code'], $field );
		}
		$this->assertSame( 403, $this->dispatch( 'DELETE', array( 'force' => true ) )->get_status() );
		$this->assertSame( $before, get_comment( $this->comment_id, ARRAY_A ) );
	}

	/** Moderation still works for an editor who did not write the comment. */
	public function test_editor_can_still_update_content_and_status(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$result = $this->dispatch(
			'POST',
			array(
				'status'  => 'approve',
				'content' => 'Moderator edit',
			)
		);
		$this->assertSame( 200, $result->get_status() );
		$this->assertSame( '1', get_comment( $this->comment_id )->comment_approved );
		$this->assertSame( 'Moderator edit', get_comment( $this->comment_id )->comment_content );
	}

	/** Comment KSES preserves block delimiters but removes script tags. */
	public function test_core_comment_sanitization_preserves_block_markup_and_strips_script(): void {
		$result = $this->dispatch( 'POST', array( 'content' => '<!-- wp:paragraph --><p>Edited block</p><!-- /wp:paragraph --><script>bad()</script>' ) );
		$this->assertSame( 200, $result->get_status() );
		$content = get_comment( $this->comment_id )->comment_content;
		$this->assertStringContainsString( '<!-- wp:paragraph -->', $content );
		$this->assertStringContainsString( 'Edited block', $content );
		$this->assertStringNotContainsString( '<script', $content );
	}

	/** Edits reach the same block filtering hook as new comments. */
	public function test_rest_edits_use_the_new_comment_content_filters(): void {
		// Model a block allowlist attached to the submission hook by the editor.
		$filter = static function ( $content ) {
			$blocks = parse_blocks( wp_unslash( $content ) );
			return wp_slash(
				serialize_blocks(
					array_filter(
						$blocks,
						static function ( $block ) {
							return 'core/heading' !== $block['blockName'];
						}
					)
				)
			);
		};
		add_filter( 'pre_comment_content', $filter );
		try {
			$allowed = '<!-- wp:paragraph --><p>Allowed</p><!-- /wp:paragraph -->';
			$content = $allowed . '<!-- wp:heading --><h2>Not allowed</h2><!-- /wp:heading -->';
			$result  = $this->dispatch( 'POST', array( 'content' => $content ) );
			$this->assertSame( 200, $result->get_status() );
			$stored = get_comment( $this->comment_id )->comment_content;
			$this->assertStringContainsString( '<!-- wp:paragraph -->', $stored );
			$this->assertStringContainsString( 'Allowed', $stored );
			$this->assertStringNotContainsString( 'Not allowed', $stored );
		} finally {
			remove_filter( 'pre_comment_content', $filter );
		}
	}

	/** An old comment can be edited again once the time limit is disabled. */
	public function test_edit_window_can_expire_or_be_indefinite(): void {
		$window = 60;
		$filter = static function () use ( &$window ) {
			return $window;
		};
		add_filter( 'extrachill_users_comment_edit_window', $filter );
		try {
			$this->assertFalse( current_user_can( 'edit_comment', $this->comment_id ) );
			$this->assertSame( 403, $this->dispatch( 'POST', array( 'content' => 'Expired' ) )->get_status() );
			$this->assertSame( 403, $this->dispatch( 'DELETE' )->get_status() );
			$window = 0;
			$this->assertSame( 200, $this->dispatch( 'POST', array( 'content' => 'Indefinite' ) )->get_status() );
		} finally {
			remove_filter( 'extrachill_users_comment_edit_window', $filter );
		}
	}

	/** Owners cannot edit spam or trashed comments. */
	public function test_spam_and_trashed_comments_are_not_editable_by_owner(): void {
		foreach ( array( 'spam', 'trash' ) as $status ) {
			wp_set_comment_status( $this->comment_id, $status );
			$this->assertFalse( current_user_can( 'edit_comment', $this->comment_id ), $status );
			$this->assertSame( 403, $this->dispatch( 'POST', array( 'content' => 'Not editable' ) )->get_status(), $status );
		}
	}

	/**
	 * Send a request through routing, permission checks and the core controller.
	 *
	 * @param string $method HTTP method.
	 * @param array  $params Request parameters.
	 * @return WP_REST_Response
	 */
	private function dispatch( string $method, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/wp/v2/comments/' . $this->comment_id );
		$request->set_body_params( $params );
		return rest_ensure_response( rest_get_server()->dispatch( $request ) );
	}
}
