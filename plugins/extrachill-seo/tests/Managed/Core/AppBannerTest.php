<?php
/**
 * iOS Smart App Banner meta coverage (extrachill#1416).
 *
 * @package ExtraChill\SEO\Tests
 */

declare( strict_types=1 );

namespace ExtraChill\SEO\Tests\Managed\Core;

use ExtraChill\SEO\Tests\Support\SeoTestCase;

use function ExtraChill\SEO\Core\ec_seo_build_apple_itunes_app_content;
use function ExtraChill\SEO\Core\ec_seo_get_app_store_id;
use function ExtraChill\SEO\Core\ec_seo_get_apple_itunes_app_meta;

require_once dirname( __DIR__, 2 ) . '/Support/SeoTestCase.php';

final class AppBannerTest extends SeoTestCase {

	private const CANONICAL = 'https://extrachill.com/2026/09/some-article/';

	public function set_up(): void {
		parent::set_up();
		add_filter( 'extrachill_seo_canonical_url', static fn() => self::CANONICAL );
		$this->go_to( home_url( '/' ) );
	}

	public function test_no_output_when_store_id_unset(): void {
		delete_site_option( 'extrachill_app_store_id' );
		$this->assertSame( '', ec_seo_get_app_store_id() );
		$this->assertSame( '', ec_seo_get_apple_itunes_app_meta() );
	}

	public function test_no_output_when_store_id_blank_or_garbage(): void {
		foreach ( array( '', '   ', 'pending', array( 'x' ) ) as $value ) {
			update_site_option( 'extrachill_app_store_id', $value );
			$this->assertSame( '', ec_seo_get_apple_itunes_app_meta(), 'value: ' . wp_json_encode( $value ) );
		}
	}

	public function test_play_package_alone_does_not_emit_ios_meta(): void {
		update_site_option( 'extrachill_play_package', 'com.extrachill.app' );

		$this->assertSame( '', ec_seo_get_apple_itunes_app_meta() );
	}

	public function test_meta_carries_store_id_and_canonical_app_argument(): void {
		update_site_option( 'extrachill_app_store_id', '1234567890' );

		$this->assertSame(
			'<meta name="apple-itunes-app" content="app-id=1234567890, app-argument=' . self::CANONICAL . '" />' . "\n",
			ec_seo_get_apple_itunes_app_meta()
		);
	}

	public function test_store_id_is_normalized_to_digits(): void {
		update_site_option( 'extrachill_app_store_id', ' id1234567890 ' );

		$this->assertSame( '1234567890', ec_seo_get_app_store_id() );
	}

	public function test_app_argument_omitted_without_canonical(): void {
		update_site_option( 'extrachill_app_store_id', '1234567890' );
		$this->go_to( home_url( '/?p=' . PHP_INT_MAX ) );
		$this->assertTrue( is_404() );

		$this->assertSame(
			'<meta name="apple-itunes-app" content="app-id=1234567890" />' . "\n",
			ec_seo_get_apple_itunes_app_meta()
		);
	}

	public function test_content_builder_requires_store_id(): void {
		$this->assertSame( '', ec_seo_build_apple_itunes_app_content( '', self::CANONICAL ) );
		$this->assertSame(
			'app-id=42, app-argument=' . self::CANONICAL,
			ec_seo_build_apple_itunes_app_content( '42', self::CANONICAL )
		);
	}

	public function test_canonical_is_attribute_escaped(): void {
		update_site_option( 'extrachill_app_store_id', '42' );
		add_filter( 'extrachill_seo_canonical_url', static fn() => 'https://extrachill.com/?a=1&q="><script>', 20 );

		$meta = ec_seo_get_apple_itunes_app_meta();

		$this->assertStringNotContainsString( '"><script', $meta );
		// esc_url_raw() drops the quote and brackets; esc_attr() encodes the ampersand.
		$this->assertStringContainsString( 'app-argument=https://extrachill.com/?a=1&amp;q=script"', $meta );
	}
}
