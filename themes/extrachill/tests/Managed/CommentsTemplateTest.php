<?php
/**
 * The comments section: its comment query, its plugin filters and its classes (#1632).
 *
 * @package ExtraChill
 */

require_once dirname( __DIR__ ) . '/support/RenderedUi.php';

final class CommentsTemplateTest extends WP_UnitTestCase {

	use RenderedUi;

	/** WordPress and microformat hook classes the template emits without theme rules. */
	private const SEMANTIC = array(
		'vcard',
		'comment-meta',
		'comment-author',
		'comment-date-time',
		'comment-awaiting-moderation',
		'comments-login-note',
		'no-comments',
		'screen-reader-text',
	);

	private int $post_id;

	public function set_up(): void {
		parent::set_up();
		$this->post_id = self::factory()->post->create( array( 'post_title' => 'Album Review' ) );
	}

	private function comment( array $args = array() ): int {
		return self::factory()->comment->create( array_merge( array( 'comment_post_ID' => $this->post_id ), $args ) );
	}

	private function section(): string {
		$this->go_to( get_permalink( $this->post_id ) );
		the_post();
		// The test site activates the theme after core set its template paths.
		wp_set_template_globals();

		ob_start();
		do_action( 'extrachill_comments_section' );
		return (string) ob_get_clean();
	}

	public function test_the_section_queries_and_renders_published_comments(): void {
		$this->comment( array( 'comment_content' => 'Published remark' ) );
		$this->comment(
			array(
				'comment_content'  => 'Held remark',
				'comment_approved' => '0',
			)
		);
		$templates = array();
		add_filter(
			'comments_template',
			static function ( $template ) use ( &$templates ) {
				$templates[] = wp_normalize_path( $template );
				return $template;
			}
		);

		$html = $this->section();

		$this->assertSame( array( get_template_directory() . '/inc/single/comments.php' ), $templates, 'The section loads through comments_template().' );
		$this->assertStringContainsString( 'Published remark', $html );
		$this->assertStringNotContainsString( 'Held remark', $html );
	}

	public function test_plugins_can_rename_the_heading(): void {
		$this->comment();
		$this->comment();
		$calls = array();
		add_filter(
			'extrachill_comments_title',
			static function ( ...$args ) use ( &$calls ) {
				$calls[] = $args;
				return 'Two <strong>reviews</strong>';
			},
			10,
			3
		);

		$this->assertMatchesRegularExpression( '/<h2 class="comments-title">\s*Two <strong>reviews<\/strong>\s*<\/h2>/', $this->section() );
		$this->assertSame( array( array( '2 comments on <strong><span>Album Review</span></strong>', 2, $this->post_id ) ), $calls );
	}

	public function test_plugins_can_rename_the_logged_out_note(): void {
		$this->assertStringContainsString( '<p class="comments-login-note">Log in to leave a comment.</p>', $this->section() );

		$calls = array();
		add_filter(
			'extrachill_comments_login_note',
			static function ( ...$args ) use ( &$calls ) {
				$calls[] = $args;
				return 'Log in to leave a review.';
			},
			10,
			2
		);

		$this->assertStringContainsString( '<p class="comments-login-note">Log in to leave a review.</p>', $this->section() );
		$this->assertSame( array( array( 'Log in to leave a comment.', $this->post_id ) ), $calls );
	}

	public function test_every_template_class_is_styled_or_semantic(): void {
		// Leave out the classes core adds around the template's own.
		add_filter( 'comment_class', '__return_empty_array' );
		add_filter( 'pre_get_avatar', '__return_empty_string' );
		add_filter( 'comment_reply_link', '__return_empty_string' );

		// An administrator sees the editing controls, the form and their own held comment.
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		$this->comment();
		$this->comment(
			array(
				'user_id'          => $admin,
				'comment_approved' => '0',
			)
		);
		$html = $this->section();
		ob_start();
		comment_form( array(), $this->post_id );
		$core = $this->classes( (string) ob_get_clean() );

		// A visitor sees the paged list of a closed discussion.
		wp_set_current_user( 0 );
		$this->comment();
		update_option( 'page_comments', '1' );
		update_option( 'comments_per_page', '1' );
		wp_update_post(
			array(
				'ID'             => $this->post_id,
				'comment_status' => 'closed',
			)
		);
		$html    .= $this->section();
		$rendered = $this->classes( $html );

		// These two states reach every class named in the template.
		$template = (string) file_get_contents( get_template_directory() . '/inc/single/comments.php' );
		preg_match_all( '/class="([^"<]*)"|\'class[a-z_]*\'\s*=>\s*\'([^\']*)\'/', $template, $matches );
		$named = preg_split( '/\s+/', implode( ' ', array_merge( $matches[1], $matches[2] ) ), -1, PREG_SPLIT_NO_EMPTY );
		$this->assertNotEmpty( $named );
		$this->assertSame( array(), array_values( array_diff( $named, $rendered ) ) );

		$css = '';
		foreach ( array_merge( array( get_template_directory() . '/style.css' ), glob( get_template_directory() . '/assets/css/*.css' ) ) as $stylesheet ) {
			$css .= "\n" . file_get_contents( $stylesheet );
		}
		foreach ( array_diff( array_merge( $named, array_diff( $rendered, $core ) ), self::SEMANTIC ) as $css_class ) {
			$this->assertMatchesRegularExpression( '/\.' . preg_quote( $css_class, '/' ) . '(?![\w-])/', $css, "The theme stylesheets must define .$css_class." );
		}
	}
}
