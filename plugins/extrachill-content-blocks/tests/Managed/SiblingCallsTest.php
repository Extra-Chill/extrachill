<?php
/**
 * Blocks and listeners that call always-loaded Network functions directly.
 *
 * @package ExtraChillContentBlocks
 */

require_once dirname( __DIR__ ) . '/support/PhotoContestTestCase.php';

final class SiblingCallsTest extends PhotoContestTestCase {

	public function tear_down() {
		wp_dequeue_script( 'cloudflare-turnstile' );
		wp_dequeue_script( 'ec-turnstile-boot' );
		parent::tear_down();
	}

	/** Render the contest block on its own page. */
	private function render_contest(): string {
		$post_id = $this->createContestPost();
		$this->go_to( get_permalink( $post_id ) );
		return do_blocks( get_post( $post_id )->post_content );
	}

	public function test_qr_block_config_links_to_the_network_sites(): void {
		$page_id = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_content' => '<!-- wp:extrachill/qr-code-generator /-->',
			)
		);
		$this->go_to( get_permalink( $page_id ) );

		$markup = new WP_HTML_Tag_Processor( do_blocks( get_post( $page_id )->post_content ) );
		$this->assertTrue( $markup->next_tag( 'div' ) && $markup->next_tag( 'div' ) );
		$config = json_decode( (string) $markup->get_attribute( 'data-config' ), true );

		$this->assertStringStartsWith( ec_get_site_url( 'link_pages' ) . '/join?redirect_to=', $config['joinUrl'] );
		$this->assertSame( ec_get_site_url( 'artist' ) . '/join', $config['profileUrl'] );
		$this->assertSame( ec_get_site_url( 'shop' ) . '/product/lifetime-extra-chill-membership/', $config['supporterUrl'] );
	}

	public function test_contest_block_renders_the_turnstile_widget_when_configured(): void {
		ec_update_turnstile_site_key( 'site-key' );
		ec_update_turnstile_secret_key( 'secret-key' );

		$markup = new WP_HTML_Tag_Processor( $this->render_contest() );

		$this->assertTrue( $markup->next_tag( array( 'class_name' => 'cf-turnstile' ) ) );
		$this->assertSame( 'site-key', $markup->get_attribute( 'data-sitekey' ) );
		$this->assertSame( 'always', $markup->get_attribute( 'data-appearance' ) );
		$this->assertTrue( wp_script_is( 'cloudflare-turnstile', 'enqueued' ) );
	}

	public function test_contest_block_has_no_turnstile_widget_without_keys(): void {
		ec_update_turnstile_site_key( '' );
		ec_update_turnstile_secret_key( '' );

		$html = $this->render_contest();

		$this->assertStringContainsString( 'extrachill-blocks-photo-contest-turnstile', $html );
		$this->assertStringNotContainsString( 'cf-turnstile', $html );
		$this->assertFalse( wp_script_is( 'cloudflare-turnstile', 'enqueued' ) );
	}

	public function test_entry_without_email_is_stored_without_a_newsletter_request(): void {
		$this->signIn( 'editor' );

		$result = $this->submitEntry( $this->createContestPost(), array( 'email' => '' ) );

		$this->assertIsArray( $result );
		$this->assertSame( array(), $this->subscriptions );
	}
}
