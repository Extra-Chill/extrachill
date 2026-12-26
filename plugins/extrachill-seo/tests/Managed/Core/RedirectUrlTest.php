<?php
/**
 * URL handling in the redirect audit and the redirect matcher.
 *
 * @package ExtraChill\SEO\Tests
 */

declare( strict_types=1 );

namespace ExtraChill\SEO\Tests\Managed\Core;

use ExtraChill\SEO\Tests\Support\SeoTestCase;

use function ExtraChill\SEO\Audit\Checks\ec_seo_check_url_redirect;

require_once dirname( __DIR__, 2 ) . '/Support/SeoTestCase.php';

final class RedirectUrlTest extends SeoTestCase {

	/** Follow one redirect with this Location header to the expected URL. */
	private function assert_redirects_to( string $expected, $location, string $from = 'https://extrachill.com/old/' ): void {
		$redirect             = self::http_response( 301 );
		$redirect['headers']  = array( 'location' => $location );
		$this->http_responses = array(
			$from     => $redirect,
			$expected => self::http_response( 200 ),
		);

		$result = ec_seo_check_url_redirect( $from );
		$this->assertTrue( $result['redirects'] );
		$this->assertSame( $expected, $result['final_url'] );
		$this->assertSame( 1, $result['hops'] );
	}

	public function test_absolute_and_root_relative_locations_are_followed(): void {
		$this->assert_redirects_to( 'https://extrachill.com/new/', 'https://extrachill.com/new/' );
		$this->assert_redirects_to( 'https://extrachill.com/new/?a=1', '/new/?a=1' );
	}

	public function test_repeated_location_header_uses_the_last_one(): void {
		$this->assert_redirects_to( 'https://extrachill.com/last/', array( '/first/', '/last/' ) );
	}

	public function test_scheme_relative_location_keeps_its_own_host(): void {
		$this->assert_redirects_to( 'https://events.extrachill.com/new/', '//events.extrachill.com/new/' );
	}

	public function test_root_relative_location_keeps_the_port(): void {
		$this->assert_redirects_to( 'https://extrachill.com:8443/new/', '/new/', 'https://extrachill.com:8443/old/' );
	}

	/** @dataProvider redirect_urls */
	public function test_redirect_urls_are_normalized( string $expected, $url ): void {
		$this->assertSame( $expected, extrachill_seo_normalize_redirect_url( $url ) );
	}

	public static function redirect_urls(): array {
		return array(
			'path'           => array( '/old', '/old/' ),
			'no slash'       => array( '/old', 'old' ),
			'query'          => array( '/old', '/old/?a=1#b' ),
			'fragment'       => array( '/old', '/old/#b?a=1' ),
			'full URL'       => array( '/old', 'https://extrachill.com/old/?a=1' ),
			'root'           => array( '', '/' ),
			'root and query' => array( '', '/?a=1' ),
			'host only'      => array( '', 'https://extrachill.com?a=1' ),
			'query only'     => array( '', '?a=1' ),
			'fragment only'  => array( '', '#b' ),
			'empty'          => array( '', '' ),
			'not a string'   => array( '', null ),
		);
	}
}
