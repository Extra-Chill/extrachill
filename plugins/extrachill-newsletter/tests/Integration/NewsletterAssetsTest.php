<?php
/**
 * Frontend script, REST nonce and signup form bot-check coverage.
 *
 * @package ExtraChillNewsletter\Tests\Integration
 */

final class NewsletterAssetsTest extends WP_UnitTestCase {

	public function tear_down(): void {
		wp_set_current_user( 0 );
		foreach ( array( 'extrachill-newsletter', 'cloudflare-turnstile', 'ec-turnstile-boot' ) as $handle ) {
			wp_dequeue_script( $handle );
			wp_deregister_script( $handle );
		}
		parent::tear_down();
	}

	/** The rendered generic signup form. */
	private function form_html(): string {
		ob_start();
		extrachill_render_newsletter_form( 'archive' );
		return (string) ob_get_clean();
	}

	public function test_configured_turnstile_protects_the_signup_form(): void {
		ec_update_turnstile_site_key( 'test-site-key' );
		ec_update_turnstile_secret_key( 'test-secret-key' );

		newsletter_enqueue_frontend_assets();

		$this->assertTrue( wp_script_is( 'cloudflare-turnstile', 'enqueued' ) );
		$html = $this->form_html();
		$this->assertStringContainsString( 'class="cf-turnstile"', $html );
		$this->assertStringContainsString( 'data-sitekey="test-site-key"', $html );
		$this->assertStringContainsString( 'data-size="invisible"', $html );
	}

	public function test_unconfigured_turnstile_leaves_the_form_without_a_widget(): void {
		ec_update_turnstile_site_key( '' );
		ec_update_turnstile_secret_key( '' );

		newsletter_enqueue_frontend_assets();

		$this->assertFalse( wp_script_is( 'cloudflare-turnstile', 'enqueued' ) );
		$html = $this->form_html();
		$this->assertStringContainsString( 'data-newsletter-form', $html );
		$this->assertStringNotContainsString( 'cf-turnstile', $html );
	}

	private function localized_params(): array {
		wp_deregister_script( 'extrachill-newsletter' );
		newsletter_enqueue_frontend_assets();

		$data = wp_scripts()->get_data( 'extrachill-newsletter', 'data' );
		$this->assertIsString( $data );
		$this->assertSame( 1, preg_match( '/var newsletterParams = (.+);/', $data, $matches ) );

		return json_decode( $matches[1], true );
	}

	public function test_anonymous_pages_have_no_rest_nonce(): void {
		wp_set_current_user( 0 );

		$params = $this->localized_params();

		$this->assertSame( '', $params['restNonce'] );
		$this->assertSame( rest_url(), $params['restUrl'] );
	}

	public function test_logged_in_pages_have_a_valid_rest_nonce(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$params = $this->localized_params();

		$this->assertNotEmpty( $params['restNonce'] );
		$this->assertNotFalse( wp_verify_nonce( $params['restNonce'], 'wp_rest' ) );
	}
}
