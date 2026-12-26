<?php
/**
 * Regression coverage for the logged-out event-source importer teaser.
 *
 * @package ExtraChillEvents
 */

use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';

class EventSubmissionJoinPromptTest extends WP_UnitTestCase {
	use EventsSiteFixtures {
		set_up as private enter_events_site;
	}

	/** @var string Permalink of the page showing the form. */
	private string $submit_url;

	public function set_up(): void {
		$this->enter_events_site();
		$page_id          = self::factory()->post->create(
			array(
				'post_type'  => 'page',
				'post_title' => 'Submit',
			)
		);
		$this->submit_url = get_permalink( $page_id );
		$this->go_to( $this->submit_url );
		$GLOBALS['post'] = get_post( $page_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Enter the page's loop.
	}

	/** Render the block's own markup without the landing content above it. */
	private function render(): string {
		ob_start();
		( static function ( array $attributes ): void {
			require dirname( __DIR__, 3 ) . '/blocks/event-submission/render.php';
		} )( array( 'landing' => false ) );
		return (string) ob_get_clean();
	}

	/** The importer area above the manual form. */
	private function importer(): string {
		$parts = explode( '<form', $this->render() );
		$this->assertCount( 2, $parts, 'The manual form should follow the importer area.' );
		$this->assertStringContainsString( 'class="ec-event-submission__url-import"', $parts[0] );
		return $parts[0];
	}

	public function test_logged_out_branch_promotes_registration_and_login_without_import_controls(): void {
		$importer = $this->importer();

		$join_url  = ec_users_login_url_with_redirect( extrachill_users_get_registration_url(), $this->submit_url );
		$login_url = untrailingslashit( ec_get_site_url( 'events' ) ) . '/login?redirect_to=' . rawurlencode( $this->submit_url );
		$this->assertStringContainsString( 'class="button-primary button-medium" href="' . esc_url( $join_url ) . '"', $importer );
		$this->assertStringContainsString( 'class="button-secondary button-medium" href="' . esc_url( $login_url ) . '"', $importer );
		$this->assertStringContainsString( 'Import a whole artist tour, venue calendar, or festival schedule at once', $importer );
		$this->assertStringContainsString( 'Use the manual form below for one event.', $importer );
		$this->assertStringNotContainsString( 'ec-event-submission__url-import-input', $importer );
		$this->assertStringNotContainsString( 'ec-event-submission__url-import-try', $importer );
	}

	public function test_logged_in_importer_controls_remain_in_the_authenticated_branch(): void {
		wp_set_current_user( $this->create_user( 'subscriber' ) );
		$importer = $this->importer();

		$this->assertStringContainsString( 'class="ec-event-submission__url-import-input"', $importer );
		$this->assertStringContainsString( 'class="button-secondary button-medium ec-event-submission__url-import-try"', $importer );
		$this->assertStringContainsString( 'ec-event-submission__url-import-submit', $importer );
		$this->assertStringNotContainsString( '/login?redirect_to=', $importer );
	}

	/** Without Turnstile keys the form cannot be submitted, so the visitor is told. */
	public function test_missing_turnstile_keys_show_the_support_notice(): void {
		$notice = 'Security challenge unavailable. Please contact support.';
		delete_site_option( 'ec_turnstile_site_key' );
		delete_site_option( 'ec_turnstile_secret_key' );
		$html = $this->render();
		$this->assertStringContainsString( $notice, $html );
		$this->assertStringNotContainsString( 'data-ec-event-turnstile', $html );

		update_site_option( 'ec_turnstile_site_key', 'site-key' );
		update_site_option( 'ec_turnstile_secret_key', 'secret-key' );
		$html = $this->render();
		$this->assertStringNotContainsString( $notice, $html );
		$this->assertMatchesRegularExpression( '/<div[^>]* data-ec-event-turnstile="1"/', $html );
	}

	public function test_teaser_classes_follow_the_design_system_allow_list(): void {
		$importer = $this->importer();
		$teaser   = substr( $importer, (int) strpos( $importer, '<div class="ec-event-submission__url-import"' ) );

		preg_match_all( '/class="([^"]+)"/', $teaser, $class_attributes );
		$allowed = array(
			'button-primary',
			'button-secondary',
			'button-medium',
			'ec-event-submission__url-import',
			'ec-event-submission__url-import-actions',
			'ec-event-submission__url-import-hint',
		);
		$used    = array();
		foreach ( $class_attributes[1] as $attribute ) {
			$used = array_merge( $used, preg_split( '/\s+/', trim( $attribute ) ) );
		}

		$this->assertContains( 'button-primary', $used );
		$this->assertSame( array(), array_values( array_diff( $used, $allowed ) ) );
	}
}
