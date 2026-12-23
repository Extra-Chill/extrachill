<?php
/**
 * Card background color persistence (#1172).
 *
 * @package ExtraChillLinkPages
 */

require_once __DIR__ . '/support/LinkPagesTestCase.php';

final class CardBackgroundTest extends LinkPagesTestCase {
	private const KEY = '--link-page-card-bg-color';

	public function set_up(): void {
		parent::set_up();
		$this->create_link_page( 40 );
	}

	public function test_card_color_round_trips_and_survives_unrelated_saves(): void {
		$this->assertSame( 'rgba(0, 0, 0, 0.4)', ec_read_link_page_persistence( 40 )['css_vars'][ self::KEY ], 'Unconfigured pages keep the default.' );
		foreach ( array( '#abcdef', '#abc', 'rgb(12, 34, 56)', 'rgba(12, 34, 56, 0.25)', 'rgba(12, 34, 56, 0)', 'rgba(12, 34, 56, 1)', 'none', 'transparent' ) as $value ) {
			$expected = 'none' === $value ? 'transparent' : $value;
			$this->assertNotWPError( ec_save_link_page_persistence( 40, array( 'css_vars' => array( self::KEY => $value ) ) ), $value );
			$this->assertSame( $expected, ec_read_link_page_persistence( 40 )['css_vars'][ self::KEY ] );
			$this->assertSame( $expected, get_post_meta( 40, '_link_page_custom_css_vars', true )[ self::KEY ] );
		}
		$this->assertNotWPError( ec_save_link_page_persistence( 40, array( 'css_vars' => array( '--link-page-text-color' => '#ffffff' ) ) ) );
		$this->assertSame( 'transparent', ec_read_link_page_persistence( 40 )['css_vars'][ self::KEY ] );
	}

	public function test_unsafe_or_out_of_range_card_colors_are_rejected(): void {
		foreach ( array( 'rgba(0, 0, 0, 1.1)', 'rgba(999, 0, 0, 0.5)', 'rgba(0, 0, 0)', 'red; color: blue', 'url(https://example.com)', array() ) as $value ) {
			$this->assertWPError( ec_sanitize_link_page_css_vars( array( self::KEY => $value ) ), (string) wp_json_encode( $value ) );
		}
	}
}
