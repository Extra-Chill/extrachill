<?php

require_once __DIR__ . '/support/base-test-case.php';

final class LinkPageShareMarkupTest extends EC_Artist_Platform_TestCase {
	private function render_single_link( array $args ): string {
		ob_start();
		require dirname( __DIR__ ) . '/inc/link-pages/live/templates/components/single-link.php';
		return ob_get_clean();
	}

	public function test_link_and_share_button_are_independent_interactive_controls(): void {
		$html = $this->render_single_link(
			array(
				'link_url'  => 'https://example.com/listen',
				'link_text' => 'Listen now',
			)
		);

		$document = new DOMDocument();
		$document->loadHTML( '<!DOCTYPE html><html><body>' . $html . '</body></html>' );
		$xpath   = new DOMXPath( $document );
		$wrapper = $xpath->query( '//div[contains(concat(" ", normalize-space(@class), " "), " extrch-link-button-wrapper ")]' )->item( 0 );
		$link    = $xpath->query( './a[contains(concat(" ", normalize-space(@class), " "), " extrch-link-page-link ")]', $wrapper )->item( 0 );
		$button  = $xpath->query( './button[contains(concat(" ", normalize-space(@class), " "), " extrch-share-item-trigger ")]', $wrapper )->item( 0 );

		$this->assertNotNull( $wrapper );
		$this->assertNotNull( $link );
		$this->assertNotNull( $button );
		$this->assertSame( $wrapper, $link->parentNode );
		$this->assertSame( $wrapper, $button->parentNode );
		$this->assertSame( 0, $xpath->query( './/a//button', $wrapper )->length );
		$this->assertSame( 'https://example.com/listen', $link->getAttribute( 'href' ) );
		$this->assertSame( 'button', $button->getAttribute( 'type' ) );
		$this->assertSame( 'Share this link', $button->getAttribute( 'aria-label' ) );
	}

	public function test_share_trigger_opens_the_runtime_share_dialog_through_extrachill_ui(): void {
		$html = $this->render_single_link(
			array(
				'link_url'  => 'https://example.com/listen',
				'link_text' => 'Listen now',
			)
		);

		// The click handler script is gone: triggers carry no data-share-url for
		// a vanilla listener, and open the dialog through the theme store when
		// the Link Pages runtime and theme are loaded.
		$this->assertStringNotContainsString( 'data-share-url=', $html );
		if ( function_exists( 'extrachill_ui_modal_trigger_attributes' ) && function_exists( 'ec_link_page_modal_trigger_attributes' ) ) {
			$this->assertStringContainsString( 'data-wp-interactive="extrachill/ui"', $html );
			$this->assertStringContainsString( 'data-wp-on--click="actions.openModal"', $html );
			$this->assertStringContainsString( 'aria-controls="extrch-share-modal"', $html );
			$this->assertStringContainsString( 'modalPayload', $html );
			$this->assertStringContainsString( 'Listen now', $html );
		}
	}

	public function test_duplicate_vanilla_modal_scripts_and_templates_are_gone(): void {
		$root = dirname( __DIR__ );
		foreach ( array(
			'inc/link-pages/live/assets/js/extrch-share-modal.js',
			'inc/link-pages/live/assets/js/link-page-subscribe.js',
			'inc/link-pages/live/templates/extrch-share-modal.php',
			'inc/link-pages/live/templates/subscribe-modal.php',
		) as $deleted ) {
			$this->assertFileDoesNotExist( $root . '/' . $deleted );
		}

		foreach ( array( 'share-modal', 'subscribe-modal' ) as $template ) {
			$this->assertStringNotContainsString( 'ec-modal', ec_render_template( $template, array( 'artist_id' => 1 ) ) );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local source read, not a remote URL.
		$section = file_get_contents( $root . '/inc/artist-profiles/frontend/subscribe-section.php' );
		$this->assertStringContainsString( 'ec_link_page_enqueue_public_store()', $section );
		$this->assertStringNotContainsString( 'wp_enqueue_script(', $section );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local source read, not a remote URL.
		$form = file_get_contents( $root . '/inc/link-pages/live/templates/subscribe-inline-form.php' );
		$this->assertStringContainsString( 'data-wp-interactive="extrachill-link-pages"', $form );
		$this->assertStringContainsString( 'data-wp-on--submit="actions.submitSubscribe"', $form );
	}
}
