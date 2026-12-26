<?php
/**
 * Forum post meta links the author to their community profile.
 *
 * Runs with the real Network plugin.
 *
 * @package ExtraChill
 */

final class ForumPostMetaTest extends WP_UnitTestCase {

	public function test_the_author_link_uses_the_profile_slug_not_the_display_name(): void {
		$user_id = self::factory()->user->create( array( 'user_nicename' => 'zachary-salas' ) );
		$post    = self::factory()->post->create_and_get( array( 'post_author' => $user_id ) );

		$post->_is_forum_post = true;
		$post->_author        = 'DJ Zach';
		$post->_forum         = array(
			'title' => 'Local Scenes',
			'link'  => 'https://community.extrachill.com/r/local-scenes',
		);
		$GLOBALS['post']      = $post;

		ob_start();
		extrachill_entry_meta();
		$html = (string) ob_get_clean();

		$this->assertMatchesRegularExpression( '~<a href="https://community\.extrachill\.com/u/zachary-salas"[^>]*>DJ Zach</a>~', $html );
		$this->assertStringContainsString( '>Local Scenes</a>', $html );
	}
}
