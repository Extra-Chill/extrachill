<?php
/**
 * Background gradient direction and color stops.
 *
 * @package ExtraChillLinkPages
 */

require_once __DIR__ . '/support/LinkPagesTestCase.php';

final class GradientTest extends LinkPagesTestCase {
	private const DIRECTION = '--link-page-background-gradient-direction';
	private const MIDDLE    = '--link-page-background-gradient-middle';
	private const LEGACY    = '#0b5394, #53940b';

	public function test_direction_accepts_only_keywords_and_bounded_degrees(): void {
		foreach ( array( 'to right', 'to bottom', '135deg', '0deg', '360deg', '27.5deg', '.5deg' ) as $angle ) {
			$this->assertSame( $angle, ec_sanitize_link_page_css_vars( array( self::DIRECTION => $angle ) )[ self::DIRECTION ] );
		}
		foreach ( array( '-1deg', '360.1deg', '361deg', '90', '90rad', 'NaNdeg', '1e2deg', '90deg; color:red', 'url(x)', '90deg/*x*/', array() ) as $angle ) {
			$this->assertWPError( ec_sanitize_link_page_css_vars( array( self::DIRECTION => $angle ) ), (string) wp_json_encode( $angle ) );
		}
	}

	public function test_middle_stop_accepts_only_colors_or_nothing(): void {
		foreach ( array( '#f0f', '#800080', 'rgb(128, 0, 128)', 'rgba(128, 0, 128, 0.5)', '' ) as $color ) {
			$this->assertSame( $color, ec_sanitize_link_page_css_vars( array( self::MIDDLE => $color ) )[ self::MIDDLE ] );
		}
		foreach ( array( 'purple', 'red, blue', 'url(x)', '#fff; color:red', array() ) as $color ) {
			$this->assertWPError( ec_sanitize_link_page_css_vars( array( self::MIDDLE => $color ) ), (string) wp_json_encode( $color ) );
		}
	}

	public function test_middle_stop_is_optional_in_the_rendered_gradient(): void {
		$styles = ec_link_page_defaults_for( 'styles' );
		$this->assertSame( '', $styles[ self::MIDDLE ], 'The middle stop is off by default.' );
		$this->assertSame( self::LEGACY, ec_link_page_gradient_colors( $styles ) );
		unset( $styles[ self::MIDDLE ] );
		$this->assertSame( self::LEGACY, ec_link_page_gradient_colors( $styles ), 'Pages saved before the middle stop keep their gradient.' );

		$styles[ self::MIDDLE ] = '#800080';
		$this->assertSame( '#0b5394, #800080, #53940b', ec_link_page_gradient_colors( $styles ) );
		$this->assertStringContainsString( '--link-page-background-gradient-colors:#0b5394, #800080, #53940b;', ec_link_page_css_variables_style_block( $styles ) );

		$cleared = ec_sanitize_link_page_css_vars( array( self::MIDDLE => '' ), $styles );
		$this->assertSame( self::LEGACY, ec_link_page_gradient_colors( array_merge( $styles, $cleared ) ) );
	}

	public function test_gradient_round_trips_and_clearing_the_middle_keeps_the_angle(): void {
		$this->create_link_page( 40 );
		$styles = array_merge(
			ec_link_page_defaults_for( 'styles' ),
			array(
				self::MIDDLE    => '#800080',
				self::DIRECTION => '27.5deg',
			)
		);
		$this->assertNotWPError( ec_save_link_page_persistence( 40, array( 'css_vars' => $styles ) ) );
		$read = ec_read_link_page_persistence( 40 );
		$this->assertSame( '27.5deg', $read['css_vars'][ self::DIRECTION ] );
		$this->assertSame( '#800080', $read['css_vars'][ self::MIDDLE ] );

		$this->assertNotWPError( ec_save_link_page_persistence( 40, array( 'css_vars' => array( self::MIDDLE => '' ) ) ) );
		$read = ec_read_link_page_persistence( 40 );
		$this->assertSame( '', $read['css_vars'][ self::MIDDLE ] );
		$this->assertSame( '27.5deg', $read['css_vars'][ self::DIRECTION ] );
	}
}
