<?php
/**
 * Center logos on QR codes, using real upload files.
 *
 * @package ExtraChillNetwork
 */

declare( strict_types=1 );

use ExtraChillNetwork\Abilities\QRCodeAbility;
use ExtraChillNetwork\Tests\Support\QRCodeFixtures;

require_once __DIR__ . '/support/QRCodeFixtures.php';

/**
 * @group qr-code
 */
class QRCodeLogoTest extends WP_UnitTestCase {

	use QRCodeFixtures;

	private const URL = 'https://extrachill.link/q/abc123def456';

	private QRCodeAbility $ability;

	/**
	 * Create the ability.
	 */
	public function set_up() {
		parent::set_up();
		$this->ability = new QRCodeAbility();
	}

	/**
	 * Generate a 600px code.
	 *
	 * @param array $input Extra ability input.
	 */
	private function generate( array $input = array() ): array {
		$result = $this->ability->execute(
			$input + array(
				'url'  => self::URL,
				'size' => 600,
			)
		);
		$this->assertIsArray( $result );
		return $result;
	}

	/**
	 * Empty logo input is the plain request.
	 */
	public function test_empty_logo_keeps_the_plain_response(): void {
		$plain = $this->generate();
		$this->assertSame( array( 'image', 'mime_type', 'url', 'size' ), array_keys( $plain ) );
		foreach ( array( null, false, '', '   ' ) as $empty ) {
			$this->assertSame( $plain, $this->generate( array( 'logo' => $empty ) ), wp_json_encode( $empty ) );
		}
		$this->assertSame( self::URL, $this->decode_qr( $this->png( $plain ) ) );
	}

	/**
	 * The default logo is the brand logo shared with the card tokens.
	 */
	public function test_default_logo_is_the_brand_logo(): void {
		$brand_logo = $this->seed_brand_logo();
		$this->assertSame( $brand_logo, QRCodeAbility::default_logo_path() );
		$this->assertSame( $brand_logo, \ExtraChillNetwork\OgCards\brand_logo_path() );
		$this->assertSame( $brand_logo, $this->ability->resolve_logo_path( true ) );
		$this->assertSame( $brand_logo, \ExtraChillNetwork\OgCards\provide_tokens( array() )['logo_path'] );

		$plain = $this->generate();
		foreach ( array( true, 'default' ) as $default ) {
			$logo = $this->generate( array( 'logo' => $default ) );
			$this->assertTrue( $logo['logo_applied'] );
			$this->assertSame( 'image/png', getimagesizefromstring( $this->png( $logo ) )['mime'] );
			$this->assertNotSame( $plain['image'], $logo['image'] );
			$this->assertSame( self::URL, $this->decode_qr( $this->png( $logo ) ) );
		}
	}

	/**
	 * The logo sits on a centered white box that leaves the finder patterns alone.
	 */
	public function test_logo_box_is_small_centered_and_white(): void {
		$this->seed_brand_logo();
		$plain = imagecreatefromstring( $this->png( $this->generate() ) );
		$logo  = imagecreatefromstring( $this->png( $this->generate( array( 'logo' => true ) ) ) );
		imagepalettetotruecolor( $plain );
		imagepalettetotruecolor( $logo );
		$width = imagesx( $plain );
		$min_x = PHP_INT_MAX;
		$min_y = PHP_INT_MAX;
		$max_x = -1;
		$max_y = -1;
		for ( $y = 0; $y < $width; ++$y ) {
			for ( $x = 0; $x < $width; ++$x ) {
				$a = imagecolorat( $plain, $x, $y );
				$b = imagecolorat( $logo, $x, $y );
				// Plain codes use a 16-color palette: ignore small quantization deltas.
				if ( max( abs( ( $a >> 16 & 255 ) - ( $b >> 16 & 255 ) ), abs( ( $a >> 8 & 255 ) - ( $b >> 8 & 255 ) ), abs( ( $a & 255 ) - ( $b & 255 ) ) ) > 64 ) {
					$min_x = min( $min_x, $x );
					$max_x = max( $max_x, $x );
					$min_y = min( $min_y, $y );
					$max_y = max( $max_y, $y );
				}
			}
		}
		$box_width  = $max_x - $min_x + 1;
		$box_height = $max_y - $min_y + 1;
		$this->assertGreaterThan( 0, $box_width );
		$this->assertLessThanOrEqual( 0.24 * 600, $box_width );
		$this->assertLessThanOrEqual( 0.24 * 600, $box_height );
		$this->assertLessThanOrEqual( 2, abs( $min_x + $max_x - ( $width - 1 ) ), 'Centered horizontally.' );
		$this->assertLessThanOrEqual( 2, abs( $min_y + $max_y - ( $width - 1 ) ), 'Centered vertically.' );
		$this->assertGreaterThan( 40 + 0.35 * 600, $min_x );
		$this->assertGreaterThan( 40 + 0.35 * 600, $min_y );
		$this->assertSame( 0xFFFFFF, imagecolorat( $logo, $min_x + intdiv( $box_width, 2 ), $min_y + 2 ) & 0xFFFFFF, 'White backing.' );
	}

	/**
	 * An uploads URL on this network resolves to its local file.
	 */
	public function test_uploads_url_logo_is_applied(): void {
		$this->put_upload( '2026/12/partner.png', $this->logo_bytes() );
		$result = $this->generate( array( 'logo' => $this->upload_url( '2026/12/partner.png' ) ) );
		$this->assertTrue( $result['logo_applied'] );
		$this->assertSame( self::URL, $this->decode_qr( $this->png( $result ) ) );
	}

	/**
	 * Remote, missing, non-image and out-of-uploads logos give the plain code.
	 */
	public function test_unresolvable_logos_fall_back_to_the_plain_code(): void {
		$this->put_upload( '2026/12/not-an-image.png', 'plain text' );
		$secret = dirname( wp_upload_dir()['basedir'] ) . '/qr-private/secret.png';
		wp_mkdir_p( dirname( $secret ) );
		file_put_contents( $secret, $this->logo_bytes() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
		$this->qr_files[] = $secret;
		$this->assertFileExists( wp_upload_dir()['basedir'] . '/2026/12/../../../qr-private/secret.png', 'The traversal target is a real image.' );

		$plain   = $this->generate();
		$invalid = array(
			'https://evil.example/logo.png',
			'http://169.254.169.254/latest/meta-data',
			$this->upload_url( '2026/12/missing.png' ),
			$this->upload_url( '2026/12/not-an-image.png' ),
			$this->upload_url( '../qr-private/secret.png' ),
			$this->upload_url( '2026/12/%2e%2e/%2e%2e/%2e%2e/qr-private/secret.png' ),
			dirname( wp_upload_dir()['baseurl'] ) . '/qr-private/secret.png',
			'file:///etc/passwd',
			'/etc/passwd',
			'not a url',
			123456,
			'789',
			array( 'nested' ),
		);
		foreach ( $invalid as $logo ) {
			$result = $this->generate( array( 'logo' => $logo ) );
			$this->assertFalse( $result['logo_applied'], wp_json_encode( $logo ) );
			$this->assertSame( $plain['image'], $result['image'], wp_json_encode( $logo ) );
		}
		wp_delete_file( $secret );
		rmdir( dirname( $secret ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test-owned directory.
	}

	/**
	 * Without a brand logo the default request is the plain code.
	 */
	public function test_missing_brand_logo_falls_back_to_the_plain_code(): void {
		$this->assertNull( QRCodeAbility::default_logo_path() );
		$plain = $this->generate();
		foreach ( array( true, 'default' ) as $default ) {
			$result = $this->generate( array( 'logo' => $default ) );
			$this->assertFalse( $result['logo_applied'] );
			$this->assertSame( $plain['image'], $result['image'] );
			$this->assertSame( self::URL, $this->decode_qr( $this->png( $result ) ) );
		}
	}

	/**
	 * Data Machine's poster filter passes the logo through.
	 */
	public function test_poster_filter_forwards_the_logo(): void {
		$this->seed_brand_logo();
		$plain = $this->png( $this->generate() );
		$logo  = $this->png( $this->generate( array( 'logo' => true ) ) );
		$cases = array(
			array( array(), $plain ),
			array( array( true ), $logo ),
			array( array( 'https://evil.example/logo.png' ), $plain ),
		);
		foreach ( $cases as list( $extra, $expected ) ) {
			$path = apply_filters( 'datamachine/image_generation/qr_image_path', null, self::URL, 190, ...$extra ); // phpcs:ignore WordPress.NamingConventions.ValidHookName -- Data Machine's hook.
			$this->assertIsString( $path );
			$this->qr_files[] = $path;
			$this->assertSame( $expected, file_get_contents( $path ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local temp file.
		}
		$this->assertSame( self::URL, $this->decode_qr( $logo ) );
	}
}
