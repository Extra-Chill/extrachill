<?php
/**
 * "Did this help?" shows on docs articles only, once, with a working form.
 *
 * @package ExtraChillDocs
 */

require_once dirname( __DIR__ ) . '/support/DocsSiteTestCase.php';

/** Renders the feedback block on real pages. */
final class FeedbackFormTest extends DocsSiteTestCase {

	/** Section page the articles belong to. */
	private int $section;

	/** Published child page. */
	private int $article;

	public function set_up() {
		parent::set_up();
		update_site_option( 'ec_turnstile_site_key', 'site-key' );
		update_site_option( 'ec_turnstile_secret_key', 'secret-key' );
		$this->section = $this->create_page( 'account' );
		$this->article = $this->create_page( 'connect', $this->section );
		wp_dequeue_script( 'extrachill-docs-feedback' );
	}

	/** Markup on the view of one post. */
	private function markup_on( int $post_id ): string {
		$this->go_to( add_query_arg( 'page' === get_post_type( $post_id ) ? 'page_id' : 'p', $post_id, home_url( '/' ) ) );
		$this->assertSame( $post_id, get_queried_object_id() );
		$this->assertTrue( is_singular() );
		return extrachill_docs_feedback_markup();
	}

	public function test_article_asks_for_feedback(): void {
		$this->assertStringContainsString( 'Did this help?', $this->markup_on( $this->article ) );
		$this->assertTrue( extrachill_docs_feedback_applies() );
	}

	public static function other_posts(): array {
		return array(
			'draft'              => array( array( 'post_status' => 'draft' ) ),
			'private page'       => array( array( 'post_status' => 'private' ) ),
			'password protected' => array( array( 'post_password' => 'secret' ) ),
			'post'               => array( array( 'post_type' => 'post' ) ),
		);
	}

	/** @dataProvider other_posts */
	public function test_other_posts_do_not_ask( array $fields ): void {
		// An administrator can view drafts and private pages, so these are real views and not 404s.
		$this->sign_in( 'administrator' );
		$this->assertSame( '', $this->markup_on( $this->create_page( 'other', $this->section, $fields ) ) );
		$this->assertFalse( extrachill_docs_feedback_applies() );
	}

	public function test_section_page_does_not_ask(): void {
		$this->assertSame( '', $this->markup_on( $this->section ) );
	}

	public function test_missing_page_does_not_ask(): void {
		$this->go_to( home_url( '/no-such-page/' ) );
		$this->assertTrue( is_404() );
		$this->assertSame( '', extrachill_docs_feedback_markup() );
	}

	public function test_homepage_does_not_ask_even_as_a_child_page(): void {
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $this->article );
		$this->go_to( home_url( '/' ) );

		$this->assertTrue( is_front_page() );
		$this->assertSame( $this->article, get_queried_object_id() );
		$this->assertSame( '', extrachill_docs_feedback_markup() );
		$this->assertFalse( extrachill_docs_is_feedback_article( get_post( $this->article ) ) );
	}

	public function test_other_sites_do_not_ask(): void {
		restore_current_blog();
		$article = $this->create_page( 'connect', $this->create_page( 'account' ) );
		$this->assertSame( '', $this->markup_on( $article ) );
	}

	public function test_block_carries_the_click_tracking_contract(): void {
		$markup = $this->markup_on( $this->article );

		$this->assertStringContainsString( 'data-ec-track-placement="doc-feedback"', $markup );
		$this->assertStringContainsString( 'data-ec-track="doc-helpful-yes"', $markup );
		$this->assertStringContainsString( 'data-ec-track="doc-helpful-no"', $markup );
		$this->assertSame( 2, substr_count( $markup, 'class="button-secondary button-small"' ) );
		$this->assertStringContainsString( 'href="https://community.extrachill.com/r/tech-support"', $markup );
	}

	public function test_guest_form(): void {
		$markup = $this->markup_on( $this->article );

		$this->assertSame( 1, substr_count( $markup, 'button-primary' ) );
		$this->assertStringContainsString( '<button type="submit" class="button-primary button-small">Send</button>', $markup );
		$this->assertStringContainsString( 'data-docs-feedback-reply="no" hidden', $markup );
		$this->assertStringContainsString( '<form', $markup );
		$this->assertStringContainsString( 'required maxlength="2000"', $markup );
		$this->assertStringContainsString( 'name="email" autocomplete', $markup );
		$this->assertStringContainsString( ec_render_turnstile_widget( array( 'id' => 'docs-feedback-turnstile' ) ), $markup );
		$this->assertStringContainsString( 'data-endpoint="' . esc_url( rest_url( 'wp-abilities/v1/abilities/extrachill/docs-feedback-submit/run' ) ) . '"', $markup );
		$this->assertStringContainsString( 'data-post-id="' . $this->article . '"', $markup );
		$this->assertStringContainsString( 'data-nonce=""', $markup );
	}

	public function test_member_form_has_a_nonce_and_no_email_field(): void {
		$this->sign_in( 'subscriber' );
		$markup = $this->markup_on( $this->article );

		$this->assertStringNotContainsString( 'name="email"', $markup );
		$this->assertSame( 1, preg_match( '/data-nonce="([^"]+)"/', $markup, $nonce ) );
		$this->assertSame( 1, wp_verify_nonce( $nonce[1], 'wp_rest' ) );
	}

	public function test_support_link_replaces_the_form_without_turnstile(): void {
		delete_site_option( 'ec_turnstile_secret_key' );
		$markup = $this->markup_on( $this->article );

		$this->assertStringNotContainsString( '<form', $markup );
		$this->assertStringContainsString( '/r/tech-support', $markup );
	}

	public function test_block_uses_only_theme_classes(): void {
		$allowed = array( 'button-primary', 'button-secondary', 'button-small', 'ec-form-stack', 'notice', 'notice-success', 'notice-error' );
		$markup  = $this->markup_on( $this->article );
		// The network plugin owns the widget's class.
		$markup = str_replace( ec_render_turnstile_widget( array( 'id' => 'docs-feedback-turnstile' ) ), '', $markup );

		preg_match_all( '/\bclass="([^"]+)"/', $markup, $classes );
		$this->assertNotEmpty( $classes[1] );
		$this->assertSame( array(), array_diff( preg_split( '/\s+/', implode( ' ', $classes[1] ) ), $allowed ) );
	}

	/** The block prints once per request, so this is the only test that prints it. */
	public function test_block_prints_once_and_only_for_the_queried_article(): void {
		$other = $this->create_page( 'other', $this->section );
		$this->go_to( get_permalink( $this->article ) );
		the_post();

		$GLOBALS['post'] = get_post( $other );
		setup_postdata( $GLOBALS['post'] );
		$card = $this->render( static fn() => do_action( 'extrachill_after_post_content' ) );
		$this->assertStringNotContainsString( 'data-docs-feedback-block', $card );

		wp_reset_postdata();
		$this->assertNotFalse( has_action( 'extrachill_after_page_content', 'extrachill_docs_render_feedback' ) );
		$this->assertNotFalse( has_action( 'extrachill_after_post_content', 'extrachill_docs_render_feedback' ) );
		$article = $this->render(
			static function (): void {
				do_action( 'extrachill_after_page_content' );
				do_action( 'extrachill_after_post_content' );
			}
		);
		$this->assertSame( 1, substr_count( $article, 'data-docs-feedback-block' ) );
		$this->assertSame( 1, substr_count( $article, 'Did this help?' ) );
	}

	public function test_script_loads_on_articles_only(): void {
		$this->go_to( get_permalink( $this->section ) );
		do_action( 'wp_enqueue_scripts' );
		$this->assertFalse( wp_script_is( 'extrachill-docs-feedback' ) );

		$this->go_to( get_permalink( $this->article ) );
		do_action( 'wp_enqueue_scripts' );
		$this->assertTrue( wp_script_is( 'extrachill-docs-feedback' ) );
		$this->assertTrue( wp_script_is( 'cloudflare-turnstile' ) );
	}
}
