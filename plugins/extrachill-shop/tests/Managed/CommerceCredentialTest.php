<?php
/**
 * Shop reads commerce credentials only from the network's credential store
 * (#1402). No filter indirection, no local resolvers.
 *
 * @package ExtraChillShop
 */

use ExtraChillNetwork\Commerce\Auth\ShippoAuthProvider;
use ExtraChillNetwork\Commerce\Auth\StripeAuthProvider;
use ExtraChillShop\Tests\Support\ShopCommerceFixtures;

require_once dirname( __DIR__ ) . '/Support/ShopCommerceFixtures.php';

final class CommerceCredentialTest extends WP_UnitTestCase {
	use ShopCommerceFixtures {
		tear_down as tear_down_shop;
	}

	public function tear_down(): void {
		unset( $_SERVER['HTTP_STRIPE_SIGNATURE'] );
		$this->tear_down_shop();
	}

	/** Read a file of this plugin. */
	private function source( string $file ): string {
		return (string) file_get_contents( EXTRACHILL_SHOP_PLUGIN_DIR . $file );
	}

	/** Deliver a webhook signed with a secret, and return the response or the error code. */
	private function deliver( array $event, string $secret ) {
		$payload = wp_json_encode( $event + array( 'id' => 'evt_1', 'object' => 'event', 'type' => 'test.event', 'data' => array( 'object' => array( 'id' => 'obj_1' ) ) ) );
		$time    = time();

		$_SERVER['HTTP_STRIPE_SIGNATURE'] = 't=' . $time . ',v1=' . hash_hmac( 'sha256', $time . '.' . $payload, $secret );
		$request                          = new WP_REST_Request( 'POST' );
		$request->set_body( $payload );
		$result = extrachill_shop_handle_webhook( $request );
		return is_wp_error( $result ) ? $result->get_error_code() : $result->get_data();
	}

	public function test_shippo_key_comes_from_the_network_credential(): void {
		$this->assertSame( '', extrachill_shop_get_shippo_api_key() );
		$this->assertFalse( extrachill_shop_is_shippo_configured() );

		( new ShippoAuthProvider() )->save_config( array( 'api_key' => 'shippo_test_123' ) );

		$this->assertSame( 'shippo_test_123', ec_commerce_credential( 'shippo', 'api_key' ) );
		$this->assertSame( 'shippo_test_123', extrachill_shop_get_shippo_api_key() );
		$this->assertTrue( extrachill_shop_is_shippo_configured() );
	}

	public function test_stripe_readers_call_the_network_credential_directly(): void {
		$connect = $this->source( 'inc/stripe/stripe-connect.php' );
		$hooks   = $this->source( 'inc/stripe/webhooks.php' );
		$this->assertStringContainsString( "ec_commerce_credential( 'stripe', 'secret_key' )", $connect );
		$this->assertStringContainsString( "ec_commerce_credential( 'stripe', 'webhook_secret' )", $hooks );
		$this->assertStringContainsString( "ec_commerce_credential( 'stripe', 'connect_webhook_secret' )", $hooks );
		foreach ( array( 'extrachill_shop_stripe_is_configured', 'extrachill_shop_get_stripe_publishable_key', 'extrachill_shop_create_stripe_account' ) as $removed ) {
			$this->assertFalse( function_exists( $removed ), $removed );
		}

		// The SDK uses the stored key.
		$this->assertTrue( extrachill_shop_stripe_init() );
		$this->assertSame( 'sk_test_shop', \Stripe\Stripe::getApiKey() );
	}

	public function test_each_webhook_destination_is_verified_with_its_own_stored_secret(): void {
		$this->assertSame( 'webhook_secret_missing', $this->deliver( array(), 'whsec_platform' ) );
		$this->assertSame( 'webhook_secret_missing', $this->deliver( array( 'account' => $this->account ), 'whsec_connect' ) );

		( new StripeAuthProvider() )->save_config(
			array(
				'secret_key'             => 'sk_test_shop',
				'webhook_secret'         => 'whsec_platform',
				'connect_webhook_secret' => 'whsec_connect',
			)
		);
		$this->assertSame( array( 'received' => true ), $this->deliver( array(), 'whsec_platform' ) );
		$this->assertSame( array( 'received' => true ), $this->deliver( array( 'account' => $this->account ), 'whsec_connect' ) );
		$this->assertSame( 'invalid_signature', $this->deliver( array(), 'whsec_connect' ) );
		$this->assertSame( 'invalid_signature', $this->deliver( array( 'account' => $this->account ), 'whsec_platform' ) );
		unset( $_SERVER['HTTP_STRIPE_SIGNATURE'] );
		$this->assertSame( 'missing_signature', extrachill_shop_handle_webhook( new WP_REST_Request( 'POST' ) )->get_error_code() );
	}

	public function test_no_credential_filter_indirection_remains(): void {
		$this->assertFileDoesNotExist( EXTRACHILL_SHOP_PLUGIN_DIR . 'inc/auth/resolvers.php' );

		$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( EXTRACHILL_SHOP_PLUGIN_DIR . 'inc', FilesystemIterator::SKIP_DOTS ) );
		foreach ( $files as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}
			$this->assertDoesNotMatchRegularExpression(
				'/extrachill_(stripe_(secret_key|publishable_key|webhook_secret|connect_webhook_secret|connect_client_id)|shippo_api_key)\'|extrachill_shop_resolve_(stripe|shippo)_/',
				(string) file_get_contents( $file->getPathname() ),
				$file->getPathname() . ' still reads a commerce credential through a filter or resolver.'
			);
		}
	}
}
