<?php
/**
 * ec_commerce_credential(): one network read path for commerce credentials (#1402).
 *
 * Reads go through Data Machine's real encrypted auth store. The reads that
 * need Data Machine missing are made by tests/support/harness-late-data-machine,
 * which loads before it.
 *
 * @package ExtraChillNetwork
 */

use ExtraChillNetwork\Commerce\Auth\CommerceAuthProvider;
use ExtraChillNetwork\Commerce\Auth\ShippoAuthProvider;
use ExtraChillNetwork\Commerce\Auth\StripeAuthProvider;

final class CommerceCredentialTest extends WP_UnitTestCase {

	/** Save obviously fake credentials in the real store. */
	private function save_credentials(): void {
		$this->assertTrue(
			StripeAuthProvider::save(
				array(
					'secret_key'             => " sk_test_123\n",
					'publishable_key'        => 'pk_test_123',
					'webhook_secret'         => 'whsec_platform',
					'connect_webhook_secret' => 'whsec_connect',
				)
			)
		);
		$this->assertTrue( ShippoAuthProvider::save( array( 'api_key' => 'shippo_test_123' ) ) );
	}

	/** Count the callbacks CommerceAuthProvider has on a hook. */
	private function count_provider_callbacks( string $hook ): int {
		$count = 0;
		foreach ( $GLOBALS['wp_filter'][ $hook ]->callbacks ?? array() as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( $callback['function'] instanceof Closure ) {
					$scope  = ( new ReflectionFunction( $callback['function'] ) )->getClosureScopeClass();
					$count += null !== $scope && CommerceAuthProvider::class === $scope->getName() ? 1 : 0;
				}
			}
		}
		return $count;
	}

	public function test_providers_load_on_plugins_loaded_priority_30(): void {
		$this->assertSame( 30, has_action( 'plugins_loaded', 'extrachill_network_load_commerce_auth_providers' ) );
	}

	public function test_missing_data_machine_reads_as_empty_and_logs_once(): void {
		$missing = $GLOBALS['ec_test_late_data_machine']['missing'];

		$this->assertFalse( $missing['after']['data_machine'], 'The harness must read before Data Machine loads.' );
		$this->assertSame( '', $missing['first_read'] );
		$this->assertSame( '', $missing['second_read'] );
		$this->assertSame( 1, substr_count( $missing['log'], 'CRITICAL commerce credentials' ) );
		$this->assertStringContainsString( 'stripe.secret_key', $missing['log'] );
		$this->assertStringContainsString( 'BaseAuthProvider', $missing['log'] );
		$this->assertFalse( $missing['after']['provider_classes'], 'Provider classes must not load without Data Machine.' );
	}

	public function test_a_read_loads_the_providers_once_data_machine_arrives(): void {
		$this->assertSame(
			array(
				'before' => array(
					'data_machine'     => true,
					'provider_classes' => false,
				),
				'after'  => array(
					'data_machine'     => true,
					'provider_classes' => true,
				),
			),
			$GLOBALS['ec_test_late_data_machine']['lazy']
		);
	}

	public function test_each_credential_is_read_from_its_stored_slot(): void {
		$this->save_credentials();

		$this->assertSame( 'sk_test_123', ec_commerce_credential( 'stripe', 'secret_key' ), 'The value is trimmed.' );
		$this->assertSame( 'pk_test_123', ec_commerce_credential( 'stripe', 'publishable_key' ) );
		$this->assertSame( 'whsec_platform', ec_commerce_credential( 'stripe', 'webhook_secret' ) );
		$this->assertSame( 'whsec_connect', ec_commerce_credential( 'stripe', 'connect_webhook_secret' ) );
		$this->assertSame( 'shippo_test_123', ec_commerce_credential( 'shippo', 'api_key' ) );
		$this->assertSame( '', ec_commerce_credential( 'stripe', 'not_a_field' ) );
	}

	public function test_secrets_are_encrypted_in_the_provider_slots(): void {
		$this->save_credentials();

		$stored = get_site_option( 'datamachine_auth_data' );
		$stripe = $stored['ec_stripe']['config'];
		foreach ( array( $stripe['secret_key'], $stripe['webhook_secret'], $stripe['connect_webhook_secret'], $stored['ec_shippo']['config']['api_key'] ) as $secret ) {
			$this->assertStringStartsWith( 'dm:enc:v1:', $secret );
		}
		$this->assertSame( 'pk_test_123', $stripe['publishable_key'] );
	}

	public function test_providers_register_with_data_machine_once(): void {
		ec_commerce_credential( 'stripe', 'secret_key' );
		ec_commerce_credential( 'shippo', 'api_key' );

		$this->assertSame( 1, $this->count_provider_callbacks( 'datamachine_auth_providers' ) );
		$this->assertSame( 1, $this->count_provider_callbacks( 'datamachine_auth_encrypted_fields' ) );
		$providers = apply_filters( 'datamachine_auth_providers', array() );
		$this->assertInstanceOf( StripeAuthProvider::class, $providers['ec_stripe'] );
		$this->assertInstanceOf( ShippoAuthProvider::class, $providers['ec_shippo'] );
	}

	public function test_encrypted_at_rest_fields_are_unchanged(): void {
		$stripe = apply_filters( 'datamachine_auth_encrypted_fields', array(), 'ec_stripe' );
		$this->assertEmpty( array_diff( array( 'secret_key', 'webhook_secret', 'connect_webhook_secret' ), $stripe ) );
		$this->assertNotContains( 'publishable_key', $stripe );
		$this->assertSame( array( 'api_key' ), apply_filters( 'datamachine_auth_encrypted_fields', array(), 'ec_shippo' ) );

		// A field Data Machine already encrypts is listed once, so it is decrypted once.
		$this->assertSame(
			array( 'webhook_secret', 'secret_key', 'connect_webhook_secret' ),
			apply_filters( 'datamachine_auth_encrypted_fields', array( 'webhook_secret' ), 'ec_stripe' )
		);
	}

	public function test_unknown_provider_reads_as_empty_and_is_logged(): void {
		// phpcs:disable WordPress.PHP.IniSet, WordPress.WP.AlternativeFunctions -- Captures error_log() output in a temporary file.
		$log_file   = tempnam( sys_get_temp_dir(), 'ec-commerce-credential-' );
		$log_errors = ini_set( 'log_errors', '1' );
		$error_log  = ini_set( 'error_log', $log_file );
		try {
			$value = ec_commerce_credential( 'paypal', 'secret_key' );
			$log   = (string) file_get_contents( $log_file );
		} finally {
			ini_set( 'log_errors', (string) $log_errors );
			ini_set( 'error_log', (string) $error_log );
			unlink( $log_file );
		}
		// phpcs:enable

		$this->assertSame( '', $value );
		$this->assertStringContainsString( 'unknown commerce credential provider "paypal"', $log );
	}

	public function test_no_credential_read_filter_is_registered(): void {
		foreach ( array( 'extrachill_stripe_secret_key', 'extrachill_stripe_publishable_key', 'extrachill_stripe_webhook_secret', 'extrachill_stripe_connect_webhook_secret', 'extrachill_stripe_connect_client_id', 'extrachill_shippo_api_key' ) as $hook ) {
			$this->assertFalse( has_filter( $hook ), $hook );
		}
	}
}
