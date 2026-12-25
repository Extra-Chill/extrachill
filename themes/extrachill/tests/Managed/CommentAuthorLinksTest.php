<?php
/**
 * Comment author names link registered commenters to their community profile (#1567).
 *
 * Runs with the real Network plugin. tests/comment-author-links.php covers the theme without it.
 *
 * @package ExtraChill
 */

final class CommentAuthorLinksTest extends WP_UnitTestCase {

	private const PROFILE_LINK = '<a href="https://community.extrachill.com/u/zachary-salas">Zachary Salas</a>';

	private int $user_id;
	private int $post_id;

	public function set_up(): void {
		parent::set_up();
		$this->user_id = self::factory()->user->create(
			array(
				'user_login'    => 'zachary-salas',
				'user_nicename' => 'zachary-salas',
				'user_email'    => 'zach@example.com',
			)
		);
		$this->post_id = self::factory()->post->create();
	}

	private function comment( int $user_id, string $author, string $email, string $date = '2026-10-01 19:35:39' ): WP_Comment {
		return self::factory()->comment->create_and_get(
			array(
				'comment_post_ID'      => $this->post_id,
				'user_id'              => $user_id,
				'comment_author'       => $author,
				'comment_author_email' => $email,
				'comment_author_url'   => '',
				'comment_date'         => $date,
			)
		);
	}

	public function test_the_comments_section_links_registered_authors_only(): void {
		$this->comment( $this->user_id, 'Zachary Salas', 'zach@example.com' );
		$this->comment( 0, 'Guest Reader', 'guest@example.com' );
		$this->go_to( get_permalink( $this->post_id ) );
		the_post();
		// The test site activates the theme after core set its template paths.
		wp_set_template_globals();

		ob_start();
		do_action( 'extrachill_comments_section' );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( '<div class="comment-author-link">' . self::PROFILE_LINK . '</div>', $html );
		$this->assertStringContainsString( '<div class="comment-author-link">Guest Reader</div>', $html );
	}

	public function test_registered_author_links_to_the_community_profile(): void {
		$this->assertSame( self::PROFILE_LINK, extrachill_comment_author_html( $this->comment( $this->user_id, 'Zachary Salas', 'zach@example.com' ) ) );
	}

	public function test_guest_author_is_plain_text(): void {
		$html = extrachill_comment_author_html( $this->comment( 0, 'Guest Reader', 'guest@example.com' ) );

		$this->assertSame( 'Guest Reader', $html );
		$this->assertStringNotContainsString( '/u/', $html );
	}

	/** Comments from before 2024-02-09 link only when the stored email still matches the account. */
	public function test_old_comment_with_a_matching_email_links(): void {
		$this->assertSame( self::PROFILE_LINK, extrachill_comment_author_html( $this->comment( $this->user_id, 'Zachary Salas', 'Zach@Example.com', '2021-05-04 10:00:00' ) ) );
	}

	public function test_old_comment_with_another_email_is_plain_text(): void {
		$this->assertSame( 'Zachary Salas', extrachill_comment_author_html( $this->comment( $this->user_id, 'Zachary Salas', 'someone-else@example.com', '2021-05-04 10:00:00' ) ) );
	}

	public function test_comment_from_a_deleted_user_is_plain_text(): void {
		$this->assertSame( 'Gone User', extrachill_comment_author_html( $this->comment( 999999, 'Gone User', 'gone@example.com' ) ) );
	}

	public function test_old_comment_from_a_deleted_user_is_plain_text(): void {
		$this->assertSame( 'Gone User', extrachill_comment_author_html( $this->comment( 999999, 'Gone User', 'gone@example.com', '2021-05-04 10:00:00' ) ) );
	}
}
