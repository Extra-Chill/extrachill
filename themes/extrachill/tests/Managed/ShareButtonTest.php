<?php
/**
 * The share button on a real post: native sharing, X, the share piece and its classes.
 *
 * @package ExtraChill
 */

require_once dirname( __DIR__ ) . '/support/RenderedUi.php';

final class ShareButtonTest extends WP_UnitTestCase {

	use RenderedUi;

	private int $post_id;
	private string $url;

	public function set_up(): void {
		parent::set_up();
		$this->empty_module_queue();
		$this->set_permalink_structure( '/%postname%/' );
		$this->post_id = self::factory()->post->create(
			array(
				'post_title' => 'Meet &amp; Greet',
				'post_name'  => 'meetup',
			)
		);
		$this->url     = home_url( '/meetup/' );
		$this->go_to( $this->url );
		the_post();
	}

	private function share_button(): string {
		ob_start();
		do_action( 'extrachill_share_button', array( 'button_size' => 'button-huge' ) );
		return (string) ob_get_clean();
	}

	public function test_the_share_and_dropdown_pieces_load(): void {
		$html = $this->share_button();

		$this->assertSame( array( 'extrachill/ui/share', 'extrachill/ui/dropdown' ), wp_script_modules()->get_queue() );
		$this->assertSame( $html, wp_interactivity_process_directives( $html ), 'The first paint already matches its directives.' );
	}

	public function test_the_dropdown_renders_closed(): void {
		$wrapper = $this->tag( $this->share_button(), 'class="ec-mini-dropdown share-dropdown"' );

		$this->assert_contains_all( array( 'aria-expanded="false"', 'data-wp-interactive="extrachill/ui"' ), $wrapper );
	}

	public function test_share_context(): void {
		$context = $this->directive_context( $this->tag( $this->share_button(), 'class="ec-mini-dropdown share-dropdown"' ) );

		$this->assertSame( 'Meet & Greet', $context['shareTitle'] );
		$this->assertSame( $this->url . '?utm_source=native&utm_medium=share&utm_campaign=share', $context['shareUrl'] );
		$this->assertStringContainsString( 'utm_source=copy_link', $context['copyUrl'] );
		$this->assertSame( (string) $this->post_id, $context['postId'] );
		$this->assertSame( (string) get_current_blog_id(), $context['blogId'] );
		$this->assertFalse( $context['open'] );
		$this->assertFalse( $context['sharePending'] );
		$this->assertSame( 'Copy Link', $context['copyLinkText'] );
		$this->assertSame( 'Copy Markdown', $context['copyMarkdownText'] );
		$this->assertSame(
			array(
				'copyLink'     => 'Copy Link',
				'copyMarkdown' => 'Copy Markdown',
				'copied'       => 'Copied!',
				'loading'      => 'Loading...',
			),
			$context['labels']
		);
	}

	public function test_the_toggle_shares_natively_first(): void {
		$html = $this->share_button();

		// The invalid size falls back to small.
		$toggle = $this->tag( $html, 'class="ec-mini-dropdown-toggle button-secondary button-small"' );
		$this->assert_contains_all( array( 'data-wp-on--click="actions.toggleShare"', 'data-wp-on-document--click="actions.closeDropdownOnOutsideClick"' ), $toggle );
		$this->assertStringContainsString( '<use href="#share"></use></svg> Share</button>', $html );
	}

	public function test_every_destination_is_listed(): void {
		$html = $this->share_button();

		$this->assertMatchesRegularExpression( '/<a\b[^>]*data-share-destination="twitter"[^>]*>X<\/a>/', $html );
		foreach ( array( 'facebook', 'twitter', 'reddit', 'bluesky', 'email' ) as $destination ) {
			$link = $this->tag( $html, 'data-share-destination="' . $destination . '"' );
			$this->assert_contains_all( array( 'href="', 'data-wp-on--click="actions.trackShareDestination"' ), $link );
			$this->assertStringNotContainsString( 'href="#"', $link );
		}
		$this->assertStringContainsString( 'href="mailto:?', $this->tag( $html, 'data-share-destination="email"' ) );
		$this->assertSame( 7, substr_count( $html, '<li role="menuitem">' ) );
	}

	public function test_copy_actions(): void {
		$html = $this->share_button();

		$this->assert_contains_all(
			array( 'data-share-url="' . $this->url . '?utm_source=copy_link', 'data-wp-on--click="actions.copyShareLink"', 'data-wp-text="context.copyLinkText"' ),
			$this->tag( $html, 'data-share-destination="copy_link"' )
		);
		$this->assertStringContainsString( 'data-wp-on--click="actions.copyShareMarkdown"', $this->tag( $html, 'data-share-destination="copy_markdown"' ) );
		$this->assertStringContainsString( 'data-wp-text="context.copyMarkdownText">Copy Markdown</a>', $html );
	}

	public function test_the_share_piece_wires_native_sharing(): void {
		$this->share_button();
		$this->assert_theme_module( 'extrachill/ui/share', '/assets/js/ui/share.js' );

		$script = (string) file_get_contents( get_template_directory() . '/assets/js/ui/share.js' );
		$this->assert_contains_all( array( 'navigator.share(', 'toggleShare' ), $script );
	}

	public function test_only_design_system_classes_are_used(): void {
		$classes = $this->classes( $this->share_button() );

		$this->assertNotEmpty( $classes );
		$this->assertSame( array(), array_values( array_diff( $classes, array( 'ec-mini-dropdown', 'ec-mini-dropdown-toggle', 'ec-mini-dropdown-menu', 'button-secondary', 'button-small', 'share-dropdown', 'ec-icon' ) ) ) );
	}
}
