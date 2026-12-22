<?php
/**
 * Halftone "art" QR codes over real upload photos.
 *
 * @package ExtraChillNetwork
 */

declare( strict_types=1 );

use Endroid\QrCode\Bacon\MatrixFactory;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\QrCode;
use ExtraChillNetwork\Abilities\QRCodeAbility;
use ExtraChillNetwork\Tests\Support\QRCodeFixtures;

require_once __DIR__ . '/support/QRCodeFixtures.php';

/**
 * @group qr-code
 */
class QRCodeArtTest extends WP_UnitTestCase {

	use QRCodeFixtures;

	private const URL = 'https://extrachill.link/q/abc123def456';

	/**
	 * Photo bytes, rendered once.
	 *
	 * @var string
	 */
	private static string $photo = '';

	private QRCodeAbility $ability;

	/**
	 * URL of the uploaded photo.
	 *
	 * @var string
	 */
	private string $photo_url;

	/**
	 * Upload a photo-like image: warm gradient, soft blobs, seeded noise.
	 */
	public function set_up() {
		parent::set_up();
		$this->ability = new QRCodeAbility();
		if ( '' === self::$photo ) {
			mt_srand( 2233 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rand_seeding_mt_srand -- Repeatable fixture.
			$photo = imagecreatetruecolor( 640, 480 );
			for ( $y = 0; $y < 480; $y++ ) {
				for ( $x = 0; $x < 640; $x++ ) {
					$noise = mt_rand( -18, 18 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rand_mt_rand -- Repeatable fixture.
					$wave  = (int) ( 40 * sin( $x / 37 ) * cos( $y / 29 ) );
					$r     = max( 0, min( 255, (int) ( 60 + 160 * $x / 640 ) + $wave + $noise ) );
					$g     = max( 0, min( 255, (int) ( 40 + 120 * $y / 480 ) - $wave + $noise ) );
					$b     = max( 0, min( 255, (int) ( 150 - 90 * ( $x + $y ) / 1120 ) + $noise ) );
					imagesetpixel( $photo, $x, $y, ( $r << 16 ) | ( $g << 8 ) | $b );
				}
			}
			mt_srand(); // phpcs:ignore WordPress.WP.AlternativeFunctions.rand_seeding_mt_srand -- Stop seeding other tests.
			ob_start();
			imagejpeg( $photo, null, 88 );
			self::$photo = (string) ob_get_clean();
		}
		$this->put_upload( '2026/12/photo.jpg', self::$photo );
		$this->photo_url = $this->upload_url( '2026/12/photo.jpg' );
	}

	/**
	 * Generate a code.
	 *
	 * @param array              $input   Extra ability input.
	 * @param QRCodeAbility|null $ability Ability to use.
	 */
	private function generate( array $input = array(), ?QRCodeAbility $ability = null ): array {
		$result = ( $ability ?? $this->ability )->execute(
			$input + array(
				'url'  => self::URL,
				'size' => 600,
			)
		);
		$this->assertIsArray( $result );
		return $result;
	}

	/**
	 * Requests without art and a photo keep the plain or logo output.
	 */
	public function test_plain_requests_are_unchanged(): void {
		$this->seed_brand_logo();
		$plain = $this->generate();
		$this->assertSame( array( 'image', 'mime_type', 'url', 'size' ), array_keys( $plain ) );
		$this->assertSame( $plain, $this->generate( array( 'style' => 'plain' ) ) );
		$this->assertSame(
			$plain,
			$this->generate(
				array(
					'style' => 'plain',
					'image' => $this->photo_url,
				)
			)
		);

		$no_image = $this->generate( array( 'style' => 'art' ) );
		$this->assertFalse( $no_image['art_applied'] );
		$this->assertSame( $plain['image'], $no_image['image'] );

		$art_logo = $this->generate(
			array(
				'style' => 'art',
				'logo'  => true,
			)
		);
		$this->assertTrue( $art_logo['logo_applied'] );
		$this->assertSame( $this->generate( array( 'logo' => true ) )['image'], $art_logo['image'] );

		$sepia = $this->ability->execute(
			array(
				'url'   => self::URL,
				'style' => 'sepia',
			)
		);
		$this->assertWPError( $sepia );
		$this->assertSame( 'invalid_style', $sepia->get_error_code() );
	}

	/**
	 * Art decodes to the URL, repeats exactly and wins over a logo.
	 */
	public function test_art_decodes_and_wins_over_the_logo(): void {
		$this->seed_brand_logo();
		$input = array(
			'size'  => 1200,
			'style' => 'art',
			'image' => $this->photo_url,
		);
		$art   = $this->generate( $input );
		$this->assertTrue( $art['art_applied'] );
		$this->assertSame( 'image/png', $art['mime_type'] );
		$this->assertSame( 1200, $art['size'] );
		$this->assertSame( self::URL, $art['url'] );
		$info = getimagesizefromstring( $this->png( $art ) );
		$this->assertSame( 'image/png', $info['mime'] );
		$this->assertGreaterThanOrEqual( 1200, $info[0] );
		$this->assertSame( $info[0], $info[1] );
		$this->assertSame( self::URL, $this->decode_qr( $this->png( $art ) ) );
		$this->assertNotSame( $this->generate( array( 'size' => 1200 ) )['image'], $art['image'] );
		$this->assertSame( $art, $this->generate( $input ), 'Rendering is deterministic.' );

		$both = $this->generate( $input + array( 'logo' => true ) );
		$this->assertTrue( $both['art_applied'] );
		$this->assertFalse( $both['logo_applied'] );
		$this->assertSame( $art['image'], $both['image'] );
	}

	/**
	 * Out-of-range dot and strength values are clamped to scannable ones.
	 */
	public function test_clamped_settings_still_decode(): void {
		$custom = $this->generate(
			array(
				'size'     => 800,
				'style'    => 'art',
				'image'    => $this->photo_url,
				'dot'      => 9,
				'strength' => '0.5',
			)
		);
		$this->assertTrue( $custom['art_applied'] );
		$this->assertSame( self::URL, $this->decode_qr( $this->png( $custom ) ) );
	}

	/**
	 * Art that never decodes is replaced by the plain code after three attempts.
	 */
	public function test_unreadable_art_falls_back_to_the_plain_code(): void {
		$this->seed_brand_logo();
		$failing = new class() extends QRCodeAbility {
			/**
			 * Verification attempts.
			 *
			 * @var int
			 */
			public int $decodes = 0;

			/**
			 * Report every image as unreadable.
			 *
			 * @param string $png PNG bytes.
			 */
			protected function decode_png( string $png ): ?string {
				unset( $png );
				++$this->decodes;
				return null;
			}
		};
		$plain   = $this->generate();
		$input   = array(
			'style' => 'art',
			'image' => $this->photo_url,
		);

		$fallback = $this->generate( $input, $failing );
		$this->assertFalse( $fallback['art_applied'] );
		$this->assertSame( $plain['image'], $fallback['image'] );
		$this->assertSame( 3, $failing->decodes );

		$with_logo = $this->generate( $input + array( 'logo' => true ), $failing );
		$this->assertFalse( $with_logo['art_applied'] );
		$this->assertFalse( $with_logo['logo_applied'] );
		$this->assertSame( $plain['image'], $with_logo['image'] );
	}

	/**
	 * Remote, missing and malformed photos give the plain code.
	 */
	public function test_unresolvable_photos_fall_back_to_the_plain_code(): void {
		$plain = $this->generate();
		foreach ( array( 'https://evil.example/photo.jpg', $this->upload_url( '2026/12/missing.jpg' ), '/etc/passwd', 999999, array( 'x' ) ) as $image ) {
			$result = $this->generate(
				array(
					'style' => 'art',
					'image' => $image,
				)
			);
			$this->assertFalse( $result['art_applied'], wp_json_encode( $image ) );
			$this->assertSame( $plain['image'], $result['image'], wp_json_encode( $image ) );
		}
	}

	/**
	 * Alignment patterns match the encoder's own table for every version.
	 */
	public function test_alignment_table_matches_the_encoder(): void {
		$encoder = ( new ReflectionClassConstant( \BaconQrCode\Encoder\MatrixUtil::class, 'POSITION_ADJUSTMENT_PATTERN_COORDINATE_TABLE' ) )->getValue();
		$ours    = ( new ReflectionClassConstant( QRCodeAbility::class, 'ALIGNMENT_POSITIONS' ) )->getValue();
		$this->assertCount( 40, $ours );
		foreach ( $encoder as $index => $row ) {
			$this->assertSame( array_values( array_filter( $row, 'is_int' ) ), $ours[ $index + 1 ], 'Version ' . ( $index + 1 ) );
		}

		$mask = QRCodeAbility::function_pattern_mask( 61 );
		$this->assertTrue( $mask[ 30 * 61 + 30 ] );
		$this->assertTrue( $mask[ 54 * 61 + 54 ] );
		$this->assertTrue( $mask[ 30 * 61 + 54 ] );
		$this->assertFalse( $mask[ 40 * 61 + 40 ] );
	}

	/**
	 * A long article URL still gives a code that decodes.
	 */
	public function test_dense_url_decodes(): void {
		$long   = 'https://citypaper.com/2026/07/charleston-music-festival-lineup-announced-local-bands-headline-the-weekend/?utm_source=x&a=1';
		$matrix = ( new MatrixFactory() )->create( new QrCode( $long, errorCorrectionLevel: ErrorCorrectionLevel::High, size: 100, margin: 0 ) );
		$this->assertSame( 61, $matrix->getBlockCount(), 'The URL needs version 11.' );
		$result = $this->generate(
			array(
				'url'   => $long,
				'size'  => 1200,
				'style' => 'art',
				'image' => $this->photo_url,
			)
		);
		$this->assertSame( $long, $this->decode_qr( $this->png( $result ) ) );
	}
}
