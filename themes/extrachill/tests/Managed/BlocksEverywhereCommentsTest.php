<?php
/**
 * The theme turns on the Blocks Everywhere comment editor only while that plugin is active, and
 * scopes its allowed-blocks list to comments (#1632).
 *
 * The real plugin is mounted but not loaded. PHP cannot unload it again, so the test for a site
 * without it comes first and the later ones activate it.
 *
 * @package ExtraChill
 */

use Automattic\Blocks_Everywhere\Blocks_Everywhere;

final class BlocksEverywhereCommentsTest extends WP_UnitTestCase {

	private const PLUGIN = 'blocks-everywhere/blocks-everywhere.php';

	private const CORE_DEFAULTS = array( 'core/paragraph', 'core/list', 'core/code', 'core/list-item', 'core/quote' );

	private const COMMENT_BLOCKS = array( 'core/paragraph', 'core/list', 'core/list-item', 'core/quote', 'core/image', 'core/embed' );

	/** Activate the plugin and boot it, as a request to a site that uses it would. */
	private function activate_blocks_everywhere(): Blocks_Everywhere {
		$loaded = class_exists( Blocks_Everywhere::class, false );
		$this->assertNull( activate_plugin( self::PLUGIN ) );
		$this->assertTrue( is_plugin_active( self::PLUGIN ) );

		// Its hooks are rolled back after each test, so later tests need a new instance.
		$plugin = $loaded ? new Blocks_Everywhere() : Blocks_Everywhere::init();
		$plugin->boot();
		return $plugin;
	}

	private function allowed_blocks( array $blocks, string $editor_type ): array {
		return apply_filters( 'blocks_everywhere_allowed_blocks', $blocks, $editor_type );
	}

	public function test_the_integration_is_loaded_and_hooked(): void {
		$this->assertSame( 10, has_filter( 'blocks_everywhere_comments', 'extrachill_enable_blocks_everywhere_comments' ) );
		$this->assertSame( 10, has_filter( 'blocks_everywhere_allowed_blocks', 'extrachill_blocks_everywhere_comment_allowed_blocks' ) );
	}

	public function test_everything_passes_through_while_the_plugin_is_inactive(): void {
		$this->assertFileExists( WP_PLUGIN_DIR . '/' . self::PLUGIN );
		$this->assertFalse( class_exists( Blocks_Everywhere::class, false ), 'This test must run before the plugin is loaded.' );

		$this->assertFalse( apply_filters( 'blocks_everywhere_comments', false ) );
		$this->assertSame( self::CORE_DEFAULTS, $this->allowed_blocks( self::CORE_DEFAULTS, 'comments' ) );
	}

	public function test_the_comment_editor_turns_on_when_the_plugin_is_active(): void {
		$plugin = $this->activate_blocks_everywhere();

		$this->assertTrue( apply_filters( 'blocks_everywhere_comments', false ) );
		$this->assertSame( $plugin->get_engine(), $plugin->get_handler( 'Comments' ), 'The plugin registers its comments context.' );
	}

	public function test_the_comment_editor_gets_the_comment_block_list(): void {
		$plugin = $this->activate_blocks_everywhere();

		$this->assertSame( self::COMMENT_BLOCKS, $this->allowed_blocks( self::CORE_DEFAULTS, 'comments' ) );

		// The list the editor itself is given.
		$settings = array();
		add_filter(
			'blocks_everywhere_editor_settings',
			static function ( $editor_settings ) use ( &$settings ) {
				$settings = $editor_settings;
				return $editor_settings;
			}
		);
		$plugin->get_engine()->load_editor_for_context( 'comments' );
		$this->assertSame( 'comments', $settings['editorType'] );
		$this->assertSame( self::COMMENT_BLOCKS, $settings['blocksEverywhere']['blocks']['allowBlocks'] );
	}

	public function test_comments_exclude_code_and_heading_blocks(): void {
		$this->activate_blocks_everywhere();

		$comments = $this->allowed_blocks( self::CORE_DEFAULTS, 'comments' );
		$this->assertNotContains( 'core/code', $comments );
		$this->assertNotContains( 'core/heading', $comments );
	}

	public function test_other_editors_keep_their_own_list(): void {
		$this->activate_blocks_everywhere();

		$forum = array( 'core/paragraph', 'core/heading', 'core/embed' );
		$this->assertSame( $forum, $this->allowed_blocks( $forum, 'bbpress' ), 'extrachill-community owns the forum list.' );
		$this->assertSame( self::CORE_DEFAULTS, $this->allowed_blocks( self::CORE_DEFAULTS, 'core' ), 'The core type is untouched outside comment filtering.' );
	}

	public function test_the_core_type_uses_the_comment_list_while_a_comment_is_filtered(): void {
		$this->activate_blocks_everywhere();
		$during = array();
		add_filter(
			'pre_comment_content',
			function ( $content ) use ( &$during ) {
				$during[] = $this->allowed_blocks( self::CORE_DEFAULTS, 'core' );
				return $content;
			}
		);

		$this->submit_comment( 'Plain remark' );

		$this->assertSame( array( self::COMMENT_BLOCKS ), $during );
		$this->assertSame( self::CORE_DEFAULTS, $this->allowed_blocks( self::CORE_DEFAULTS, 'core' ) );
	}

	public function test_a_visitor_comment_is_saved_with_only_the_allowed_blocks(): void {
		$this->activate_blocks_everywhere();
		$image = '<!-- wp:image --><figure class="wp-block-image"><img src="https://example.org/a.jpg" alt="Stage" /></figure><!-- /wp:image -->';
		$embed = '<!-- wp:embed {"url":"https://example.org/v"} --><figure class="wp-block-embed"><div class="wp-block-embed__wrapper">https://example.org/v</div></figure><!-- /wp:embed -->';

		$saved = $this->submit_comment( $image . '<!-- wp:code --><pre class="wp-block-code"><code>rm</code></pre><!-- /wp:code -->' . $embed . '<!-- wp:heading --><h2>Loud</h2><!-- /wp:heading -->' );

		$this->assertEqualHTML( $image . $embed, $saved );
	}

	/** Submit a comment as a visitor, through core's form handler, and return the stored content. */
	private function submit_comment( string $content ): string {
		// WordPress adds this for users without unfiltered_html.
		wp_set_current_user( 0 );
		kses_init();
		$comment = wp_handle_comment_submission(
			array(
				'comment_post_ID' => self::factory()->post->create(),
				'author'          => 'Visitor',
				'email'           => 'visitor@example.org',
				'comment'         => $content,
			)
		);
		$this->assertInstanceOf( WP_Comment::class, $comment );
		return $comment->comment_content;
	}
}
