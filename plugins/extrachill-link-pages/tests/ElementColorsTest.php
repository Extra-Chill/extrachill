<?php

require_once __DIR__ . '/support/LinkPagesTestCase.php';

final class ElementColorsTest extends LinkPagesTestCase {
	public function test_save_and_read_preserve_independent_colors(): void {
		$this->create_link_page( 40 );
		$colors = array(
			'--link-page-link-text-color' => '#123456',
			'--link-page-button-hover-text-color' => '#abcdef',
			'--link-page-icon-color' => '#654321',
		);
		$result = ec_save_link_page_persistence( 40, array( 'css_vars' => $colors ) );
		$this->assertNotInstanceOf( WP_Error::class, $result );
		$data = ec_read_link_page_persistence( 40 );
		foreach ( $colors as $key => $value ) {
			$this->assertSame( $value, $data['css_vars'][ $key ] );
		}
	}

	public function test_new_color_defaults_and_validation(): void {
		$defaults = ec_link_page_defaults_for( 'styles' );
		$this->assertSame( $defaults['--link-page-text-color'], $defaults['--link-page-icon-color'] );
		foreach ( array( '--link-page-icon-color', '--link-page-button-hover-text-color' ) as $key ) {
			$this->assertSame( array( $key => '#abc' ), ec_sanitize_link_page_css_vars( array( $key => '#abc' ) ) );
			$this->assertInstanceOf( WP_Error::class, ec_sanitize_link_page_css_vars( array( $key => 'url(evil)' ) ) );
		}
	}

	public function test_unsafe_element_colors_are_rejected(): void {
		foreach ( array( '--link-page-link-text-color', '--link-page-button-hover-text-color', '--link-page-icon-color' ) as $key ) {
			$this->assertInstanceOf( WP_Error::class, ec_sanitize_link_page_css_vars( array( $key => 'red; display:none' ) ), $key );
		}
	}

	public function test_missing_element_colors_follow_older_colors_without_being_stored(): void {
		$this->create_link_page( 40 );
		update_post_meta( 40, '_link_page_custom_css_vars', array( '--link-page-link-text-color' => '#112233', '--link-page-text-color' => '#445566' ) );
		$data = ec_read_link_page_persistence( 40 );
		$this->assertSame( '#112233', $data['css_vars']['--link-page-button-hover-text-color'] );
		$this->assertSame( '#445566', $data['css_vars']['--link-page-icon-color'] );
		$this->assertArrayNotHasKey( '--link-page-icon-color', get_post_meta( 40, '_link_page_custom_css_vars', true ) );
	}
}
