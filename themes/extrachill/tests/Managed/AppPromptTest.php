<?php
/**
 * The Android app prompt: network options, server-side gating and theme classes (#1416).
 *
 * @package ExtraChill
 */

require_once dirname( __DIR__ ) . '/support/RenderedUi.php';

final class AppPromptTest extends WP_UnitTestCase {

	use RenderedUi;

	public function set_up(): void {
		parent::set_up();
		delete_site_option( 'extrachill_app_store_id' );
		delete_site_option( 'extrachill_play_package' );
	}

	/** Render the theme's notice slot with the given network options. */
	private function notices( array $options ): string {
		foreach ( $options as $name => $value ) {
			update_site_option( $name, $value );
		}
		ob_start();
		do_action( 'extrachill_notices' );
		return (string) ob_get_clean();
	}

	public function test_nothing_renders_until_configured(): void {
		$this->assertSame( '', $this->notices( array() ) );
		$this->assertSame( '', $this->notices( array( 'extrachill_app_store_id' => '   ' ) ) );
	}

	public function test_the_store_id_launches_the_default_package(): void {
		$this->assertStringContainsString( 'https://play.google.com/store/apps/details?id=com.extrachill.app', $this->notices( array( 'extrachill_app_store_id' => '1234567890' ) ) );
	}

	public function test_an_explicit_package_enables_android_alone(): void {
		$this->assertStringContainsString( 'details?id=com.example.music', $this->notices( array( 'extrachill_play_package' => 'com.example.music' ) ) );
	}

	/** @dataProvider invalid_packages */
	public function test_an_invalid_package_disables_the_prompt( string $package ): void {
		$html = $this->notices(
			array(
				'extrachill_app_store_id' => '1234567890',
				'extrachill_play_package' => $package,
			)
		);

		$this->assertSame( '', $html );
	}

	public static function invalid_packages(): array {
		return array(
			'empty'     => array( '' ),
			'words'     => array( 'not a package' ),
			'injection' => array( 'com.extrachill.app"><script>' ),
		);
	}

	public function test_the_prompt_ships_hidden_with_a_dismiss_control(): void {
		$html = $this->notices( array( 'extrachill_app_store_id' => '1' ) );

		$this->assertMatchesRegularExpression( '/<div[^>]*data-ec-app-prompt[^>]*\bhidden>/', $html );
		$this->assertStringContainsString( 'data-ec-app-prompt-dismiss', $html );
	}

	public function test_article_pages_are_flagged(): void {
		$this->go_to( home_url( '/' ) );
		$this->assertStringContainsString( 'data-article="0"', $this->notices( array( 'extrachill_app_store_id' => '1' ) ) );

		$this->go_to( get_permalink( self::factory()->post->create() ) );
		$this->assertStringContainsString( 'data-article="1"', $this->notices( array() ) );
	}

	public function test_only_theme_classes_are_used(): void {
		$classes = $this->classes( $this->notices( array( 'extrachill_app_store_id' => '1' ) ) );

		$this->assert_classes_styled( $classes, '/style.css' );
		foreach ( array( 'notice', 'notice-info', 'button-small' ) as $required ) {
			$this->assertContains( $required, $classes );
		}
	}
}
