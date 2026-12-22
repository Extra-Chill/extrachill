<?php
/**
 * RSVP pass QR and verify URL builders (#877).
 *
 * The endpoint itself, extrachill_events_serve_rsvp_pass_qr(), exits on every
 * path, so it cannot be called from a test process.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';

final class RsvpPassQrUrlsTest extends WP_UnitTestCase {
	use EventsSiteFixtures;

	public function test_verify_url_encodes_the_code_and_targets_the_verify_route(): void {
		$this->assertSame(
			home_url( '/rsvp-verify?code=ABCDE-FGH2J-K3LMN' ),
			extrachill_events_rsvp_verify_url( 'ABCDE-FGH2J-K3LMN' )
		);
	}

	public function test_verify_url_rawurlencodes_special_characters(): void {
		$url = extrachill_events_rsvp_verify_url( 'A B&C' );

		$this->assertStringContainsString( 'code=A%20B%26C', $url );
	}

	public function test_qr_url_targets_admin_post_with_the_dedicated_action(): void {
		$url = extrachill_events_rsvp_pass_qr_url( 'ABCDE-FGH2J-K3LMN' );

		$this->assertStringStartsWith( admin_url( 'admin-post.php?' ), $url );
		$this->assertStringContainsString( 'action=ec_rsvp_pass_qr', $url );
		$this->assertStringContainsString( 'code=ABCDE-FGH2J-K3LMN', $url );
	}

	public function test_qr_url_with_an_empty_code_is_a_valid_base_for_client_side_concatenation(): void {
		// assets/js/interactivity/rsvp-pass.js appends encodeURIComponent(code) to this
		// base URL after a live pass refresh; the base itself must end in
		// `code=` with nothing after it.
		$url = extrachill_events_rsvp_pass_qr_url( '' );

		$this->assertStringEndsWith( 'code=', $url );
	}

	/**
	 * The browser appends a pass code to qrBaseUrl, so the prefix must end in
	 * `code=` and produce exactly the server-side QR URL. Built from an empty
	 * code via add_query_arg(), it lost the `=` in production.
	 */
	public function test_qr_base_url_ends_in_code_param_and_matches_full_url(): void {
		$base = extrachill_events_rsvp_pass_qr_base_url();

		$this->assertStringEndsWith( '&code=', $base );
		$this->assertSame( extrachill_events_rsvp_pass_qr_url( 'V6BUF-8YBNB-VCTJJ' ), $base . 'V6BUF-8YBNB-VCTJJ' );
	}
}
