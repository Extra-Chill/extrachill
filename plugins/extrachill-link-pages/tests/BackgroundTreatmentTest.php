<?php

require_once __DIR__ . '/support/LinkPagesTestCase.php';

final class BackgroundTreatmentTest extends LinkPagesTestCase {
	public function test_treatment_round_trips_through_persistence(): void {
		$this->create_link_page( 40, array( 'post_title' => 'Photo', 'post_name' => 'photo' ) );
		$styles = array(
			'--link-page-image-blur'       => '20px',
			'--link-page-image-brightness' => '150%',
			'--link-page-image-position'   => '25% 75%',
			'--link-page-overlay-color'    => 'rgba(10, 20, 30, 0.3)',
		);
		$result = ec_save_link_page_persistence( 40, array( 'css_vars' => $styles ) );
		$this->assertIsArray( $result );
		$read = ec_read_link_page_persistence( 40 );
		foreach ( $styles as $key => $value ) {
			$this->assertSame( $value, $read['css_vars'][ $key ] );
		}
	}

	public function test_treatment_accepts_only_safe_values_in_range(): void {
		$valid = array(
			'--link-page-image-blur'       => '12.5px',
			'--link-page-image-brightness' => '75%',
			'--link-page-image-position'   => '23.5% 100%',
			'--link-page-overlay-color'    => 'rgba(12, 34, 56, 0.25)',
			'overlay'                      => '1',
		);
		$this->assertSame( $valid, ec_sanitize_link_page_css_vars( $valid ) );
		$cases = array(
			'--link-page-image-blur'       => array( array( '0px', '20px' ), array( '-1px', '20.1px', 'blur(2px)', '2px; color:red' ) ),
			'--link-page-image-brightness' => array( array( '50%', '150%' ), array( '49%', '151%', '100', 'url(evil)' ) ),
			'--link-page-image-position'   => array( array( 'left top', 'center center', 'right', '0% 0%', '100% 100%', '0.5% 99.5%' ), array( '-1% 50%', '101% 50%', '50% 100.1%', '50%', 'center; color:red' ) ),
			'--link-page-overlay-color'    => array( array(), array( 'red; color:blue', 'url(evil)', 'rgba(0,0,0,2)' ) ),
		);
		foreach ( $cases as $key => list( $accepted, $rejected ) ) {
			foreach ( $accepted as $value ) {
				$this->assertIsArray( ec_sanitize_link_page_css_vars( array( $key => $value ) ), "$key: $value" );
			}
			foreach ( $rejected as $value ) {
				$this->assertInstanceOf( WP_Error::class, ec_sanitize_link_page_css_vars( array( $key => $value ) ), "$key: $value" );
			}
		}
	}

	public function test_defaults_are_neutral_and_valid(): void {
		$defaults = ec_link_page_defaults_for( 'styles' );
		$this->assertSame( '0px', $defaults['--link-page-image-blur'] );
		$this->assertSame( '100%', $defaults['--link-page-image-brightness'] );
		$this->assertIsArray( ec_sanitize_link_page_css_vars( $defaults ) );
	}

	public function test_only_the_background_image_layer_is_treated(): void {
		$css = file_get_contents( EXTRACHILL_LINK_PAGES_PLUGIN_DIR . 'assets/css/extrch-links.css' );
		$this->assertMatchesRegularExpression( '/\[data-bg-type="image"\]::before\s*\{[^}]*filter:\s*blur\(var\(--link-page-image-blur[^}]*brightness\(var\(--link-page-image-brightness/s', $css );
		$this->assertStringContainsString( 'background-color: var(--link-page-overlay-color,', $css );
		$this->assertStringContainsString( '.extrch-link-page-content-wrapper.no-overlay', $css );
		$this->assertStringContainsString( '--link-page-background-image-url:url(', file_get_contents( EXTRACHILL_LINK_PAGES_PLUGIN_DIR . 'templates/link-page.php' ) );
		$this->assertStringNotContainsString( 'background-image:url(', file_get_contents( EXTRACHILL_LINK_PAGES_PLUGIN_DIR . 'templates/single-link-page.php' ) );
	}
}
