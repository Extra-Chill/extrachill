<?php
/**
 * Button fills, shadows, finishes and featured links.
 *
 * @package ExtraChillLinkPages
 */

require_once __DIR__ . '/support/LinkPagesTestCase.php';

final class ButtonStylesTest extends LinkPagesTestCase {
	private const LINK = array(
		'link_text'     => 'Example',
		'link_url'      => 'https://example.com',
		'featured'      => true,
		'thumbnail_url' => 'https://example.com/thumb.jpg',
	);

	/** Two sections that both hold a featured link. */
	private function sections(): array {
		return array(
			array(
				'section_title' => 'One',
				'links'         => array( self::LINK ),
			),
			array(
				'section_title' => 'Two',
				'links'         => array( self::LINK ),
			),
		);
	}

	public function test_fill_and_shadow_accept_only_known_values(): void {
		$defaults = ec_link_page_defaults_for( 'styles' );
		$this->assertSame( 'solid', $defaults['--link-page-button-fill'] );
		$this->assertSame( 'none', $defaults['--link-page-button-shadow'] );
		foreach ( array( 'solid', 'gradient' ) as $fill ) {
			foreach ( array( 'none', 'soft', 'glow' ) as $shadow ) {
				$vars = array(
					'--link-page-button-fill'   => $fill,
					'--link-page-button-shadow' => $shadow,
				);
				$this->assertSame( $vars, ec_sanitize_link_page_css_vars( $vars ) );
			}
		}
		foreach ( array( 'flat', 'url(https://example.com)', 'gradient; color:red' ) as $invalid ) {
			$this->assertWPError( ec_sanitize_link_page_css_vars( array( '--link-page-button-fill' => $invalid ) ), $invalid );
		}
	}

	public function test_unsafe_thumbnail_urls_are_dropped(): void {
		foreach ( array( 'javascript:alert(1)', 'data:image/png;base64,a', '//example.com/a', 'ftp://example.com/a', array() ) as $url ) {
			$this->assertSame( '', ec_link_page_thumbnail_url( $url ) );
		}
		$unsafe = array( 'thumbnail_url' => 'javascript:alert(1)' ) + self::LINK;
		$flat   = ec_sanitize_link_page_links( array( array( 'featured' => 'false' ) + $unsafe ) );
		$this->assertFalse( $flat[0]['featured'] );
		$this->assertSame( '', $flat[0]['thumbnail_url'] );
		$seen = false;
		$this->assertStringNotContainsString( '<img', ec_render_link_page_section_with_featured( array( 'links' => array( $unsafe ) ), 1, false, $seen ) );
	}

	public function test_only_the_first_featured_link_on_the_page_is_featured(): void {
		$sections = $this->sections();
		$clean    = ec_sanitize_link_page_links( $sections );
		$this->assertTrue( $clean[0]['links'][0]['featured'] );
		$this->assertFalse( $clean[1]['links'][0]['featured'] );

		$seen = false;
		$html = ec_render_link_page_section_with_featured( $sections[0], 1, false, $seen ) . ec_render_link_page_section_with_featured( $sections[1], 1, false, $seen );
		$this->assertSame( 1, substr_count( $html, ' is-featured' ), 'The renderer enforces the first featured link even for unsanitized storage.' );
		$this->assertSame( 1, substr_count( $html, 'class="extrch-link-thumbnail"' ), 'Only the featured link gets a thumbnail.' );
	}

	public function test_styles_and_featured_links_round_trip_through_storage(): void {
		$this->create_link_page( 40 );
		$vars = array(
			'--link-page-button-fill'   => 'gradient',
			'--link-page-button-shadow' => 'glow',
		);
		$this->assertNotWPError(
			ec_save_link_page_persistence(
				40,
				array(
					'links'    => $this->sections(),
					'css_vars' => $vars,
				)
			)
		);
		$read = ec_read_link_page_persistence( 40 );
		$this->assertSame( 'gradient', $read['css_vars']['--link-page-button-fill'] );
		$this->assertSame( 'glow', $read['css_vars']['--link-page-button-shadow'] );
		$this->assertTrue( $read['links'][0]['links'][0]['featured'] );
		$this->assertFalse( $read['links'][1]['links'][0]['featured'] );
		$this->assertSame( self::LINK['thumbnail_url'], $read['links'][0]['links'][0]['thumbnail_url'] );
	}

	/** Guards #1170. */
	public function test_finish_is_flat_by_default_and_accepts_only_known_values(): void {
		$key = '--link-page-button-finish';
		$this->assertSame( 'flat', ec_link_page_defaults()['styles'][ $key ] );
		foreach ( array( 'flat', 'gloss' ) as $finish ) {
			$this->assertSame( array( $key => $finish ), ec_sanitize_link_page_css_vars( array( $key => $finish ) ) );
		}
		foreach ( array( 'shiny', '', 'GLOSS', 'gloss; color:red', 'gloss/*x*/', array(), null ) as $invalid ) {
			$this->assertWPError( ec_sanitize_link_page_css_vars( array( $key => $invalid ) ), (string) wp_json_encode( $invalid ) );
		}
	}

	public function test_only_gloss_renders_a_translucent_sheen(): void {
		$key   = '--link-page-button-finish';
		$gloss = ec_link_page_css_variables_style_block( array( $key => 'gloss' ) );
		$this->assertStringContainsString( $key . ':gloss;', $gloss );
		$this->assertStringContainsString( '--link-page-button-sheen:linear-gradient(', $gloss );
		$this->assertStringContainsString( 'rgba(255,255,255,.45)', $gloss );
		foreach ( array( 'flat', 'invalid' ) as $finish ) {
			$this->assertStringContainsString( '--link-page-button-sheen:none;', ec_link_page_css_variables_style_block( array( $key => $finish ) ), $finish );
		}

		$css = (string) file_get_contents( dirname( __DIR__ ) . '/assets/css/extrch-links.css' );
		$this->assertStringContainsString( 'background-image: var(--link-page-button-sheen, none)', $css );
		$this->assertStringContainsString( '.extrch-link-button-wrapper:active', $css, 'A tapped button keeps its finish.' );
	}
}
