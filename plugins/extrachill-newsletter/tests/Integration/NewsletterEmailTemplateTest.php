<?php
/**
 * Campaign email content built from real newsletter posts.
 *
 * @package ExtraChillNewsletter\Tests\Integration
 */

require_once dirname( __DIR__ ) . '/support/NewsletterSiteFixtures.php';

final class NewsletterEmailTemplateTest extends WP_UnitTestCase {
	use NewsletterSiteFixtures;

	private function email_for_fixture(): array {
		$this->sign_in_admin();
		$this->enter_newsletter_site();
		$post_id = $this->create_newsletter(
			array(
				'post_title'   => 'Newsletter',
				// Blocks keep their surrounding newlines, so the filtered content has long newline runs.
				'post_content' => "<!-- wp:paragraph -->\n<p>I'm hosting &amp; what you're building.</p>\n<!-- /wp:paragraph -->\n\n\n"
					. "<!-- wp:paragraph -->\n<p>&quot;Hello&quot; &apos;world&apos; &mdash; &#x2019; &lt;example&gt;</p>\n<!-- /wp:paragraph -->\n\n"
					. "<!-- wp:html -->\n<p>One blank line.</p>\n<p>One newline.</p>\n<!-- /wp:html -->",
			)
		);
		return prepare_newsletter_email_content( get_post( $post_id ) );
	}

	public function test_plain_text_is_readable(): void {
		$this->assertSame(
			"I’m hosting & what you’re building.\n\n\"Hello\" 'world' — ’ <example>\n\nOne blank line.\nOne newline.",
			$this->email_for_fixture()['plain_text']
		);
	}

	public function test_html_keeps_entities_with_paragraph_styling(): void {
		$email = $this->email_for_fixture();

		$this->assertSame( 'Newsletter', $email['subject'] );
		$this->assertStringContainsString( 'I&#8217;m hosting &amp; what you&#8217;re building.</p>', $email['html_template'] );
		$this->assertStringContainsString( '&mdash; &#x2019; &lt;example&gt;</p>', $email['html_template'] );
		$this->assertStringContainsString( 'font-size: 16px; line-height: 1.75em;', $email['html_template'] );
	}

	public function test_logo_belongs_to_the_newsletter_site(): void {
		$this->assertStringContainsString(
			ec_get_site_url( 'newsletter' ) . '/wp-content/uploads/sites/' . ec_get_blog_id( 'newsletter' ) . '/2026/01/',
			$this->email_for_fixture()['html_template']
		);
	}
}
