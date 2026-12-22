<?php
/**
 * Public access and rate limits of the QR code ability.
 *
 * @package ExtraChillNetwork
 */

declare( strict_types=1 );

use ExtraChillNetwork\Abilities\QRCodeAbility;

/**
 * @group qr-code
 */
class QRCodePublicAccessTest extends WP_UnitTestCase {

	private QRCodeAbility $ability;

	/**
	 * Address restored after the test.
	 *
	 * @var string|null
	 */
	private ?string $remote_addr;

	/**
	 * Start as an anonymous visitor.
	 */
	public function set_up() {
		parent::set_up();
		$this->ability          = new QRCodeAbility();
		$this->remote_addr      = $_SERVER['REMOTE_ADDR'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Restored verbatim.
		$_SERVER['REMOTE_ADDR'] = '192.0.2.1';
		wp_set_current_user( 0 );
	}

	/**
	 * Restore the request address.
	 */
	public function tear_down() {
		if ( null === $this->remote_addr ) {
			unset( $_SERVER['REMOTE_ADDR'] );
		} else {
			$_SERVER['REMOTE_ADDR'] = $this->remote_addr;
		}
		parent::tear_down();
	}

	/**
	 * Generate a small code.
	 *
	 * @param string $url URL to encode.
	 * @return array|WP_Error
	 */
	private function generate( string $url = 'https://example.com' ) {
		return $this->ability->execute(
			array(
				'url'  => $url,
				'size' => 100,
			)
		);
	}

	/**
	 * Assert a response is the rate-limit error.
	 *
	 * @param mixed $result Ability response.
	 */
	private function assert_rate_limited( $result ): void {
		$this->assertWPError( $result );
		$this->assertSame( 'qr_rate_limited', $result->get_error_code() );
		$this->assertSame( 429, $result->get_error_data()['status'] );
	}

	/**
	 * Anonymous visitors get a real PNG from the registered ability.
	 */
	public function test_anonymous_visitor_generates_a_png(): void {
		$this->assertTrue( $this->ability->check_permission() );
		$result = wp_get_ability( 'extrachill/generate-qr-code' )->execute(
			array(
				'url'  => 'https://example.com',
				'size' => 100,
			)
		);
		$this->assertIsArray( $result );
		$this->assertSame( 'image/png', $result['mime_type'] );
		$this->assertSame( 'image/png', getimagesizefromstring( base64_decode( $result['image'], true ) )['mime'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Binary response contract.
	}

	/**
	 * Only bounded HTTP and HTTPS URLs are encoded.
	 */
	public function test_invalid_urls_are_rejected(): void {
		foreach ( array( '', 'not a url', 'ftp://example.com', 'javascript:alert(1)', 'data:text/plain,test', '//example.com' ) as $url ) {
			$result = $this->generate( $url );
			$this->assertWPError( $result, $url );
			$this->assertSame( 400, $result->get_error_data()['status'], $url );
		}
		$this->assertWPError( $this->generate( 'https://example.com/' . str_repeat( 'x', 2048 ) ) );
	}

	/**
	 * One address gets 30 codes an hour, and logging in does not add more.
	 */
	public function test_address_limit_survives_login(): void {
		for ( $i = 1; $i <= 30; ++$i ) {
			$this->assertIsArray( $this->generate( 'http://example.com' ), "Request $i" );
		}
		$this->assert_rate_limited( $this->generate() );

		wp_set_current_user( self::factory()->user->create() );
		$this->assertTrue( $this->ability->check_permission() );
		$this->assert_rate_limited( $this->generate() );
	}

	/**
	 * A user's limit follows them across addresses and resets with the window.
	 */
	public function test_user_limit_survives_address_changes_until_the_window_expires(): void {
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );
		for ( $i = 1; $i <= 30; ++$i ) {
			$_SERVER['REMOTE_ADDR'] = '192.0.2.' . ( $i + 1 );
			$this->assertIsArray( $this->generate(), "Request $i" );
		}
		$_SERVER['REMOTE_ADDR'] = '198.51.100.1';
		$this->assert_rate_limited( $this->generate() );

		$key               = 'ec_qr_user_' . $user_id;
		$bucket            = get_transient( $key );
		$bucket['expires'] = time() - 1;
		set_transient( $key, $bucket, HOUR_IN_SECONDS );
		$this->assertIsArray( $this->generate() );
	}

	/**
	 * Background automation is not throttled.
	 */
	public function test_background_automation_is_not_rate_limited(): void {
		$before = $GLOBALS['wp_actions']['action_scheduler_before_execute'] ?? null;
		do_action( 'action_scheduler_before_execute', 0, 'test' );
		for ( $i = 1; $i <= 35; ++$i ) {
			$this->assertIsArray( $this->generate(), "Request $i" );
		}
		if ( null === $before ) {
			unset( $GLOBALS['wp_actions']['action_scheduler_before_execute'] );
		}
	}

	/**
	 * The poster image does not depend on wp_tempnam(), which REST requests lack.
	 */
	public function test_poster_image_does_not_use_wp_tempnam(): void {
		$path = $this->ability->provide_poster_qr_image( null, 'https://example.com', 190 );
		$this->assertIsString( $path );
		$this->assertFileIsReadable( $path );
		$this->assertStringStartsWith( 'poster-qr', basename( $path ) );
		$this->assertStringEndsNotWith( '.tmp', $path, 'wp_tempnam() names end in .tmp.' );
		$info = getimagesize( $path );
		$this->assertSame( 'image/png', $info['mime'] );
		$this->assertGreaterThanOrEqual( 600, $info[0] );
		wp_delete_file( $path );
	}
}
