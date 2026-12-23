<?php
/**
 * One fee primitive (#1403): extrachill_commerce_fee() and its network settings, on real WordPress.
 *
 * @package ExtraChillShop
 */

// phpcs:disable WordPress.Files.FileName,Squiz.Commenting.ClassComment.Missing,Squiz.Commenting.FunctionComment.Missing,Squiz.Commenting.VariableComment.Missing

use ExtraChillShop\Tests\Support\ShopCommerceFixtures;

require_once dirname( __DIR__ ) . '/Support/ShopCommerceFixtures.php';

final class CommerceFeeTest extends WP_UnitTestCase {
	use ShopCommerceFixtures;

	private const VENUE = array( 'type' => 'venue', 'id' => 9911 );

	public function test_defaults_keep_current_production_values(): void {
		// Production today: blog-3 commission '10', ticket fees all zero.
		update_blog_option( EC_BLOG_ID_SHOP, 'extrachill_shop_commission_rate', '10' );
		update_site_option( 'extrachill_ticket_fees', array( 'buyer_fee_flat_minor' => 0, 'buyer_fee_percent' => 0, 'seller_fee_percent' => 0 ) );
		$this->assertSame(
			array( 'merch_percent' => 10.0, 'ticket_percent' => 0.0, 'ticket_buyer_fee_per_ticket_minor' => 100, 'ticket_buyer_fee_flat_minor' => 0, 'ticket_buyer_fee_percent' => 0.0, 'processing_percent' => 2.9, 'processing_fixed_minor' => 30 ),
			ec_commerce_fee_settings()
		);
		$this->assertSame( array( 'buyer_fee' => 0, 'application_fee' => 200 ), extrachill_commerce_fee( 'extrachill_merch', 2000, self::VENUE ) );
		// #1552: the $1-per-ticket Service fee ships as the default.
		$this->assertSame( array( 'buyer_fee' => 194, 'application_fee' => 100 ), extrachill_commerce_fee( 'extrachill_ticket', 2000, self::VENUE ) );
	}

	public function test_merch_ignores_quantity_and_the_ticket_settings(): void {
		update_site_option( 'extrachill_commerce_fees', array( 'merch_percent' => 10, 'ticket_buyer_fee_per_ticket_minor' => 500, 'ticket_processing_percent' => 10 ) );
		$merch = array( 'buyer_fee' => 0, 'application_fee' => 250 );
		$this->assertSame( $merch, extrachill_commerce_fee( 'extrachill_merch', 2500, self::VENUE ) );
		$this->assertSame( $merch, extrachill_commerce_fee( 'extrachill_merch', 2500, self::VENUE, 4 ) );
		$this->assertSame( array( 'buyer_fee' => 0, 'application_fee' => 0 ), extrachill_commerce_fee( 'extrachill_merch', 2500, null, 4 ) );
		// The commission is the same whoever pays processing; checkout adds
		// processing through extrachill_commerce_merch_fee().
		foreach ( array( 'account', 'application', 'application_express', '' ) as $payer ) {
			$this->assertSame( $merch, extrachill_commerce_fee( 'extrachill_merch', 2500, self::VENUE, 1, $payer ) );
		}
	}

	public function test_missing_shop_option_defaults_to_ten_percent(): void {
		$this->assertSame( 10.0, ec_commerce_fee_settings()['merch_percent'] );
	}

	public function test_decimal_shop_rate_reads_as_a_percentage(): void {
		update_blog_option( EC_BLOG_ID_SHOP, 'extrachill_shop_commission_rate', 0.15 );
		$this->assertSame( 15.0, ec_commerce_fee_settings()['merch_percent'] );
	}

	public function test_legacy_ticket_fees_are_the_ticket_defaults(): void {
		update_site_option( 'extrachill_ticket_fees', array( 'buyer_fee_flat_minor' => 100, 'buyer_fee_percent' => 3, 'seller_fee_percent' => 5 ) );
		$settings = ec_commerce_fee_settings();
		$this->assertSame( array( 100, 3.0, 5.0 ), array( $settings['ticket_buyer_fee_flat_minor'], $settings['ticket_buyer_fee_percent'], $settings['ticket_percent'] ) );
		// New keys the legacy store never had take the shipped defaults.
		$this->assertSame( array( 100, 2.9, 30 ), array( $settings['ticket_buyer_fee_per_ticket_minor'], $settings['processing_percent'], $settings['processing_fixed_minor'] ) );
	}

	public function test_network_setting_overrides_the_legacy_stores(): void {
		update_blog_option( EC_BLOG_ID_SHOP, 'extrachill_shop_commission_rate', '10' );
		update_site_option( 'extrachill_ticket_fees', array( 'seller_fee_percent' => 5 ) );
		update_site_option( 'extrachill_commerce_fees', array( 'merch_percent' => 12.5, 'ticket_percent' => 2, 'ticket_buyer_fee_per_ticket_minor' => 0, 'ticket_processing_percent' => 0, 'ticket_processing_fixed_minor' => 0 ) );
		$this->assertSame( 250, extrachill_commerce_fee( 'extrachill_merch', 2000, self::VENUE )['application_fee'] );
		$this->assertSame( 40, extrachill_commerce_fee( 'extrachill_ticket', 2000, self::VENUE )['application_fee'] );
	}

	public function test_platform_products_and_empty_sales_have_no_fee(): void {
		$none = array( 'buyer_fee' => 0, 'application_fee' => 0 );
		update_site_option( 'extrachill_commerce_fees', array( 'ticket_buyer_fee_flat_minor' => 100, 'ticket_buyer_fee_per_ticket_minor' => 100 ) );
		$this->assertSame( $none, extrachill_commerce_fee( 'extrachill_merch', 2000, null ) );
		$this->assertSame( $none, extrachill_commerce_fee( 'extrachill_ticket', 0, self::VENUE ) );
	}

	public function test_merch_fee_never_exceeds_the_subtotal(): void {
		update_site_option( 'extrachill_commerce_fees', array( 'merch_percent' => 100 ) );
		$this->assertSame( 999, extrachill_commerce_fee( 'extrachill_merch', 999, self::VENUE )['application_fee'] );
	}

	public function test_unknown_kind_is_a_programming_error(): void {
		$this->expectException( InvalidArgumentException::class );
		extrachill_commerce_fee( 'merch', 2000, self::VENUE );
	}

	public function test_sanitize_clamps_and_keeps_fallback_for_invalid_values(): void {
		$fallback = array( 'merch_percent' => 10, 'ticket_percent' => 1, 'ticket_buyer_fee_per_ticket_minor' => 100, 'ticket_buyer_fee_flat_minor' => 50, 'ticket_buyer_fee_percent' => 2, 'processing_percent' => 2.9, 'processing_fixed_minor' => 30 );
		$this->assertSame(
			array( 'merch_percent' => 100.0, 'ticket_percent' => 0.0, 'ticket_buyer_fee_per_ticket_minor' => 0, 'ticket_buyer_fee_flat_minor' => 50, 'ticket_buyer_fee_percent' => 2.0, 'processing_percent' => 50.0, 'processing_fixed_minor' => 30 ),
			ec_commerce_fee_sanitize( array( 'merch_percent' => '250', 'ticket_percent' => '-3', 'ticket_buyer_fee_per_ticket_minor' => '-5', 'ticket_buyer_fee_flat_minor' => 'abc', 'ticket_buyer_fee_percent' => '', 'processing_percent' => '99', 'processing_fixed_minor' => 'x' ), $fallback )
		);
		$this->assertSame( 125, ec_commerce_fee_sanitize( array( 'ticket_buyer_fee_flat_minor' => '124.6' ), $fallback )['ticket_buyer_fee_flat_minor'] );
		$this->assertSame( 150, ec_commerce_fee_sanitize( array( 'ticket_buyer_fee_per_ticket_minor' => '150' ), $fallback )['ticket_buyer_fee_per_ticket_minor'] );
		$this->assertSame( 3.49, ec_commerce_fee_sanitize( array( 'processing_percent' => '3.49' ), $fallback )['processing_percent'] );
	}

	public function test_processing_estimate_saved_under_the_ticket_keys_is_still_read(): void {
		// #1563 renamed ticket_processing_* to the shared processing_* keys.
		update_site_option( 'extrachill_commerce_fees', array( 'ticket_processing_percent' => 3.5, 'ticket_processing_fixed_minor' => 40 ) );
		$settings = ec_commerce_fee_settings();
		$this->assertSame( array( 3.5, 40 ), array( $settings['processing_percent'], $settings['processing_fixed_minor'] ) );
		$this->assertArrayNotHasKey( 'ticket_processing_percent', $settings );
		// A value saved under the new key wins.
		update_site_option( 'extrachill_commerce_fees', array( 'ticket_processing_percent' => 3.5, 'processing_percent' => 2.5 ) );
		$this->assertSame( 2.5, ec_commerce_fee_settings()['processing_percent'] );
		// The renamed keys drive both tickets and merch.
		update_site_option( 'extrachill_commerce_fees', array( 'ticket_processing_percent' => 0, 'ticket_processing_fixed_minor' => 0, 'ticket_buyer_fee_per_ticket_minor' => 0 ) );
		$this->assertSame( array( 'buyer_fee' => 0, 'application_fee' => 0 ), extrachill_commerce_fee( 'extrachill_ticket', 2000, self::VENUE, 1, 'application_express' ) );
		$this->assertSame( 0, extrachill_commerce_merch_fee( 2500, 3000, self::VENUE, 'application_express' )['processing'] );
	}

	public function test_no_duplicate_fee_math_remains(): void {
		$root = untrailingslashit( EXTRACHILL_SHOP_PLUGIN_DIR );
		$this->assertFileDoesNotExist( $root . '/inc/core/commission-settings.php' );
		$code = '';
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/inc' ) ) as $file ) {
			if ( $file->isFile() && 'php' === $file->getExtension() ) {
				$code .= file_get_contents( $file->getPathname() );
			}
		}
		foreach ( array( 'extrachill_shop_calculate_commission', 'extrachill_shop_get_default_commission_rate', 'extrachill_shop_ticket_fees', "'extrachill_ticket_fees'", "'extrachill_shop_commission_rate'", '_artist_commission_rate' ) as $legacy ) {
			$this->assertStringNotContainsString( $legacy, $code, $legacy );
		}
	}

	/** Submit the network Payments page as a network admin and return the saved fees. */
	private function save_payments_page( array $fees ): array {
		extrachill_network_boot_administration_provider();
		$this->become_network_admin();
		$_POST    = array( 'ec_commerce_fees' => $fees );
		$_REQUEST = array( 'ec_payments_nonce' => wp_create_nonce( 'ec_payments_settings' ) );
		// The handler redirects and exits; stop at the redirect.
		$stop = static function ( $location ) {
			throw new RuntimeException( $location );
		};
		add_filter( 'allowed_redirect_hosts', static fn( $hosts ) => array_merge( $hosts, array( wp_parse_url( network_admin_url(), PHP_URL_HOST ) ) ) );
		add_filter( 'wp_redirect', $stop );
		try {
			ec_handle_network_payments_save();
			$this->fail( 'Saving redirects back to the page.' );
		} catch ( RuntimeException $redirect ) {
			$this->assertStringContainsString( 'page=extrachill-payments&updated=true', $redirect->getMessage() );
		} finally {
			remove_filter( 'wp_redirect', $stop );
			$_POST    = array();
			$_REQUEST = array();
		}
		return get_site_option( 'extrachill_commerce_fees' );
	}

	public function test_payments_page_edits_every_fee_setting(): void {
		update_site_option( 'extrachill_ticket_fees', array( 'seller_fee_percent' => 5 ) );
		$saved = $this->save_payments_page( array( 'merch_percent' => '250', 'ticket_buyer_fee_flat_minor' => '75' ) );
		$this->assertSame( array_keys( ec_commerce_fee_fields() ), array_keys( ec_commerce_fee_labels() ) );
		$this->assertSame( array( 'merch_percent' => 100.0, 'ticket_percent' => 5.0, 'ticket_buyer_fee_per_ticket_minor' => 100, 'ticket_buyer_fee_flat_minor' => 75, 'ticket_buyer_fee_percent' => 0.0, 'processing_percent' => 2.9, 'processing_fixed_minor' => 30 ), $saved, 'Values are clamped and blank fields keep the current rate.' );
		$this->assertSame( array( 'seller_fee_percent' => 5 ), get_site_option( 'extrachill_ticket_fees' ), 'The page writes only the new setting.' );
	}
}
