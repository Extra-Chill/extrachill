<?php
/**
 * Tests for the network-owned QR code ability.
 *
 * @package ExtraChill\Network
 */

declare( strict_types=1 );

use ExtraChillNetwork\Abilities\QRCodeAbility;

/**
 * Validate QR generation compatibility and resource bounds.
 *
 * @group qr-code
 */
class QRCodeAbilityTest extends WP_UnitTestCase {

	/**
	 * Ability under test.
	 *
	 * @var QRCodeAbility
	 */
	private QRCodeAbility $ability;

	/**
	 * Seeded main-site brand logo, removed in tear_down().
	 *
	 * @var string|null
	 */
	private ?string $seeded_brand_logo = null;

	/**
	 * Create a fresh ability handler for each test.
	 */
	public function set_up() {
		parent::set_up();
		$this->ability = new QRCodeAbility();
	}

	/**
	 * Remove any seeded brand logo.
	 */
	public function tear_down() {
		if ( null !== $this->seeded_brand_logo ) {
			wp_delete_file( $this->seeded_brand_logo );
			$this->seeded_brand_logo = null;
		}
		parent::tear_down();
	}

	/**
	 * Dark-ink logo fixture bytes (the shipped inverse wordmark, negated).
	 */
	private function logo_fixture_bytes(): string {
		$image = imagecreatefrompng( dirname( __DIR__ ) . '/assets/images/extra-chill-logo-inverse.png' );
		imagepalettetotruecolor( $image );
		imagealphablending( $image, false );
		imagesavealpha( $image, true );
		imagefilter( $image, IMG_FILTER_NEGATE );
		ob_start();
		imagepng( $image );
		imagedestroy( $image );
		return (string) ob_get_clean();
	}

	/**
	 * Seed the canonical brand logo in the main site's uploads (absent in CI).
	 */
	private function seed_brand_logo(): string {
		$main_site_id = is_multisite() ? get_main_site_id() : get_current_blog_id();
		$switched     = is_multisite() && get_current_blog_id() !== $main_site_id;
		if ( $switched ) {
			switch_to_blog( $main_site_id );
		}
		$upload_dir = wp_upload_dir();
		$absolute   = trailingslashit( $upload_dir['basedir'] ) . '2023/04/extra-chill-logo-no-bg.png';
		if ( $switched ) {
			restore_current_blog();
		}
		wp_mkdir_p( dirname( $absolute ) );
		file_put_contents( $absolute, $this->logo_fixture_bytes() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.
		$this->seeded_brand_logo = $absolute;
		return $absolute;
	}

	/**
	 * The default logo resolves through the BrandTokens brand logo helper.
	 */
	public function test_default_logo_resolves_via_brand_logo_helper(): void {
		$path = $this->seed_brand_logo();

		$this->assertSame( $path, QRCodeAbility::default_logo_path() );
		$this->assertSame( \ExtraChillNetwork\OgCards\brand_logo_path(), QRCodeAbility::default_logo_path() );
		$this->assertSame( $path, $this->ability->resolve_logo_path( true ) );
	}

	/**
	 * A missing brand logo yields the plain QR code.
	 */
	public function test_missing_brand_logo_falls_back_to_plain_qr(): void {
		$path = $this->seed_brand_logo();
		wp_delete_file( $path );

		$input = array(
			'url'  => 'https://extrachill.com/no-brand-logo',
			'size' => 400,
		);
		$plain  = $this->ability->execute( $input );
		$result = $this->ability->execute( array_merge( $input, array( 'logo' => true ) ) );

		$this->assertNull( QRCodeAbility::default_logo_path() );
		$this->assertFalse( $result['logo_applied'] );
		$this->assertSame( $plain['image'], $result['image'] );
	}

	/**
	 * Normal plugin initialization makes the ability available to consumers.
	 */
	public function test_ability_resolves_after_plugin_initialization(): void {
		$this->assertTrue( wp_has_ability( 'extrachill/generate-qr-code' ) );
		$this->assertInstanceOf(
			\WP_Ability::class,
			wp_get_ability( 'extrachill/generate-qr-code' )
		);
	}

	/**
	 * The API and CLI consumers receive the unchanged response keys.
	 */
	public function test_generate_preserves_response_contract(): void {
		$result = $this->ability->execute(
			array(
				'url'  => 'https://extrachill.com/test',
				'size' => 300,
			)
		);

		$this->assertIsArray( $result );
		$this->assertSame( 'image/png', $result['mime_type'] );
		$this->assertSame( 'https://extrachill.com/test', $result['url'] );
		$this->assertSame( 300, $result['size'] );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- verifies the binary response contract.
		$this->assertNotFalse( base64_decode( $result['image'], true ) );
	}

	/**
	 * Pixel dimensions remain bounded without response drift.
	 */
	public function test_generate_clamps_requested_dimensions(): void {
		$small = $this->ability->execute(
			array(
				'url'  => 'https://extrachill.com',
				'size' => 1,
			)
		);
		$large = $this->ability->execute(
			array(
				'url'  => 'https://extrachill.com',
				'size' => 5000,
			)
		);

		$this->assertSame( 100, $small['size'] );
		$this->assertSame( 2000, $large['size'] );
	}

	/**
	 * Oversized input is rejected before QR matrix allocation.
	 */
	public function test_generate_rejects_oversized_url_payload(): void {
		$result = $this->ability->execute(
			array( 'url' => 'https://extrachill.com/?value=' . str_repeat( 'a', 2048 ) )
		);

		$this->assertWPError( $result );
		$this->assertSame( 'url_too_long', $result->get_error_code() );
	}

	/**
	 * Public permissions preserve anonymous, Studio, and admin access.
	 */
	public function test_permission_allows_everyone(): void {
		wp_set_current_user( 0 );
		$this->assertTrue( $this->ability->check_permission() );
		foreach ( array( 'subscriber', 'administrator' ) as $role ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
			$this->assertTrue( $this->ability->check_permission() );
		}
	}

	/**
	 * Data Machine's poster template resolves QR images through this class.
	 */
	public function test_poster_qr_filter_returns_a_readable_png(): void {
		$this->assertNotFalse( has_filter( 'datamachine/image_generation/qr_image_path' ) );

		$path = apply_filters( 'datamachine/image_generation/qr_image_path', null, 'https://events.extrachill.com/near-me/', 190 );

		$this->assertIsString( $path );
		$this->assertFileIsReadable( $path );
		$info = getimagesize( $path );
		$this->assertSame( 'image/png', $info['mime'] );
		$this->assertGreaterThanOrEqual( 600, $info[0] );

		wp_delete_file( $path );
	}

	/**
	 * An earlier provider's image wins, and an empty URL yields nothing.
	 */
	public function test_poster_qr_filter_respects_existing_value_and_empty_url(): void {
		$this->assertSame( '/tmp/existing.png', $this->ability->provide_poster_qr_image( '/tmp/existing.png', 'https://extrachill.com', 190 ) );
		$this->assertNull( $this->ability->provide_poster_qr_image( null, '', 190 ) );
	}

	/**
	 * Decode a base64 PNG response image back to its encoded text.
	 *
	 * @param string $bytes PNG bytes.
	 */
	private function decode_qr( string $bytes ): string {
		if ( ! class_exists( \Zxing\QrReader::class ) ) {
			$this->markTestSkipped( 'khanamiryan/qrcode-detector-decoder dependency not installed.' );
		}
		return (string) ( new \Zxing\QrReader( $bytes, \Zxing\QrReader::SOURCE_TYPE_BLOB ) )->text();
	}

	/**
	 * No logo input keeps the exact pre-logo bytes and response keys.
	 */
	public function test_no_logo_output_is_unchanged(): void {
		$input = array(
			'url'  => 'https://extrachill.com/logo-free',
			'size' => 400,
		);
		$plain = $this->ability->execute( $input );

		$this->assertSame( array( 'image', 'mime_type', 'url', 'size' ), array_keys( $plain ) );
		$this->assertSame( $plain, $this->ability->execute( array_merge( $input, array( 'logo' => null ) ) ) );
		$this->assertSame( $plain, $this->ability->execute( array_merge( $input, array( 'logo' => '' ) ) ) );
	}

	/**
	 * A media attachment logo yields a valid PNG that still decodes.
	 */
	public function test_attachment_logo_decodes_back_to_url(): void {
		$upload = wp_upload_bits( 'qr-partner-logo.png', null, $this->logo_fixture_bytes() );
		$this->assertEmpty( $upload['error'] );
		$attachment_id = self::factory()->attachment->create_object(
			$upload['file'],
			0,
			array( 'post_mime_type' => 'image/png' )
		);

		$url    = 'https://extrachill.com/partner';
		$result = $this->ability->execute(
			array(
				'url'  => $url,
				'size' => 600,
				'logo' => $attachment_id,
			)
		);

		$this->assertTrue( $result['logo_applied'] );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- verifies the binary response contract.
		$png  = (string) base64_decode( $result['image'], true );
		$info = getimagesizefromstring( $png );
		$this->assertSame( 'image/png', $info['mime'] );
		$this->assertSame( $url, $this->decode_qr( $png ) );

		wp_delete_attachment( $attachment_id, true );
	}

	/**
	 * Unresolvable logos fall back to the plain QR instead of failing.
	 */
	public function test_invalid_logo_falls_back_to_plain_qr(): void {
		$input = array(
			'url'  => 'https://extrachill.com/fallback',
			'size' => 400,
		);
		$plain = $this->ability->execute( $input );

		foreach ( array( 'https://evil.example/logo.png', 99999999, '/etc/passwd' ) as $logo ) {
			$result = $this->ability->execute( array_merge( $input, array( 'logo' => $logo ) ) );
			$this->assertFalse( $result['logo_applied'] );
			$this->assertSame( $plain['image'], $result['image'] );
		}
	}

	/**
	 * The 4-arg poster filter forwards the logo; the 3-arg call stays plain.
	 */
	public function test_poster_qr_filter_forwards_logo(): void {
		$this->seed_brand_logo();
		$url   = 'https://events.extrachill.com/near-me/';
		$plain = apply_filters( 'datamachine/image_generation/qr_image_path', null, $url, 190 );
		$logo  = apply_filters( 'datamachine/image_generation/qr_image_path', null, $url, 190, 'default' );

		$this->assertIsString( $plain );
		$this->assertIsString( $logo );
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local temp files.
		$plain_bytes = (string) file_get_contents( $plain );
		$logo_bytes  = (string) file_get_contents( $logo );
		// phpcs:enable
		$this->assertNotSame( $plain_bytes, $logo_bytes );
		$this->assertSame( $url, $this->decode_qr( $logo_bytes ) );

		wp_delete_file( $plain );
		wp_delete_file( $logo );
	}

	/**
	 * Art without an image keeps the plain bytes and reports art_applied false.
	 */
	public function test_art_style_without_image_keeps_plain_bytes(): void {
		$input = array(
			'url'  => 'https://extrachill.link/q/abc123',
			'size' => 400,
		);
		$plain = $this->ability->execute( $input );
		$art   = $this->ability->execute( array_merge( $input, array( 'style' => 'art' ) ) );

		$this->assertSame( $plain, $this->ability->execute( array_merge( $input, array( 'style' => 'plain' ) ) ) );
		$this->assertFalse( $art['art_applied'] );
		$this->assertSame( $plain['image'], $art['image'] );
	}

	/**
	 * An attachment photo yields a verified art QR that decodes back to the URL.
	 */
	public function test_art_style_with_attachment_photo_decodes(): void {
		$photo = imagecreatetruecolor( 300, 300 );
		for ( $y = 0; $y < 300; $y++ ) {
			for ( $x = 0; $x < 300; $x++ ) {
				imagesetpixel( $photo, $x, $y, ( ( 60 + intdiv( $x * 160, 300 ) ) << 16 ) | ( ( 40 + intdiv( $y * 120, 300 ) ) << 8 ) | 120 );
			}
		}
		ob_start();
		imagejpeg( $photo );
		$upload = wp_upload_bits( 'qr-art-photo.jpg', null, (string) ob_get_clean() );
		$this->assertEmpty( $upload['error'] );
		$attachment_id = self::factory()->attachment->create_object(
			$upload['file'],
			0,
			array( 'post_mime_type' => 'image/jpeg' )
		);

		$url    = 'https://extrachill.link/q/abc123';
		$result = $this->ability->execute(
			array(
				'url'   => $url,
				'size'  => 800,
				'style' => 'art',
				'image' => $attachment_id,
			)
		);

		$this->assertTrue( $result['art_applied'] );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- verifies the binary response contract.
		$this->assertSame( $url, $this->decode_qr( (string) base64_decode( $result['image'], true ) ) );

		wp_delete_attachment( $attachment_id, true );
	}
}
