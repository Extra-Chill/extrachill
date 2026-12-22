<?php
/** @package ExtraChillCommunity */

require_once __DIR__ . '/support/CommunitySiteFixtures.php';

/** Breadcrumbs and form headings on topic, reply and edit pages. */
class EditPageTemplatesTest extends WP_UnitTestCase {
	use CommunitySiteFixtures;

	private const EDIT = '<span class="breadcrumb-title">Edit</span>';

	/** Load the theme's breadcrumbs and sign in someone who can edit any post. */
	private function sign_in_editor(): void {
		self::load_theme_file( 'core/site-title.php' );
		self::load_theme_file( 'core/templates/breadcrumbs.php' );
		wp_set_current_user( $this->create_member( 'bbp_keymaster' ) );
	}

	private static function link( int $post_id, string $title ): string {
		return '<a href="' . esc_url( get_permalink( $post_id ) ) . '">' . $title . '</a>';
	}

	/** The breadcrumb navigation the theme prints for the current request. */
	private static function breadcrumbs(): string {
		return self::render( 'extrachill_breadcrumbs' );
	}

	private static function nav( string $trail ): string {
		return '<nav class="breadcrumbs" itemprop="breadcrumb"><a href="https://extrachill.com">Extra Chill</a> › '
			. '<a href="https://community.extrachill.com">Community</a> › ' . $trail . '</nav>';
	}

	public function test_edit_pages_render_one_full_breadcrumb_and_a_distinct_legend(): void {
		$this->sign_in_editor();
		$music   = $this->create_forum( 'Music' );
		$artists = $this->create_forum( 'Artists', array( 'post_parent' => $music ) );
		$corner  = $this->create_forum( 'Artist Corner', array( 'post_parent' => $artists ) );
		$topic   = $this->create_topic( $corner, array( 'post_title' => 'Rock & Roll' ) );
		$reply   = $this->create_reply( $topic );
		$nav     = self::nav(
			implode(
				' › ',
				array(
					self::link( $music, 'Music' ),
					self::link( $artists, 'Artists' ),
					self::link( $corner, 'Artist Corner' ),
					self::link( $topic, 'Rock &amp; Roll' ),
					self::EDIT,
				)
			)
		);

		$this->allow_core_header_and_footer();
		$this->go_to( bbp_get_reply_edit_url( $reply ) );
		apply_filters( 'template_include', get_index_template() );
		$page = self::render( static fn() => bbp_locate_template( 'bbpress.php', true, false ) );
		$this->assertSame( 1, substr_count( $page, '<nav class="breadcrumbs"' ) );
		$this->assertStringContainsString( $nav, $page );
		$body = html_entity_decode( substr( $page, (int) strpos( $page, '</nav>' ) ) );
		$this->assertSame( 1, substr_count( $body, 'Reply To: Rock & Roll' ), 'The page title is not repeated.' );
		$this->assertMatchesRegularExpression( '/<legend>\s*Edit Reply\s*<\/legend>/', $page );

		$this->go_to( bbp_get_topic_edit_url( $topic ) );
		$this->assertSame( $nav, self::breadcrumbs(), 'Topic edit keeps the same trail.' );

		$this->go_to( get_permalink( $topic ) );
		$form = self::render( static fn() => bbp_get_template_part( 'form', 'reply' ) );
		$this->assertMatchesRegularExpression( '/<legend>\s*Reply To: Rock &amp; Roll\s*<\/legend>/', $form );
	}

	public function test_missing_forum_leaves_no_empty_breadcrumb(): void {
		$this->sign_in_editor();
		$topic = $this->create_topic( 0, array( 'post_title' => 'Rock & Roll' ) );
		$this->go_to( bbp_get_reply_edit_url( $this->create_reply( $topic ) ) );
		$this->assertSame( self::nav( self::link( $topic, 'Rock &amp; Roll' ) . ' › ' . self::EDIT ), self::breadcrumbs() );
	}
}
