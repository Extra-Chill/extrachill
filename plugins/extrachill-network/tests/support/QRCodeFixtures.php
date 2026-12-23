<?php
/**
 * Real upload files and QR decoding for the QR code ability tests.
 *
 * @package ExtraChillNetwork
 */

declare( strict_types=1 );

namespace ExtraChillNetwork\Tests\Support;

use Zxing\QrReader;

/**
 * Seeds the brand logo and photos in the main site's uploads and removes them.
 */
trait QRCodeFixtures {

	/**
	 * Files to delete after the test.
	 *
	 * @var string[]
	 */
	private array $qr_files = array();

	/**
	 * Delete every file the test created.
	 */
	public function tear_down() {
		foreach ( $this->qr_files as $file ) {
			wp_delete_file( $file );
		}
		$this->qr_files = array();
		parent::tear_down();
	}

	/**
	 * Write a file under the main site's uploads directory.
	 *
	 * @param string $relative Path relative to uploads.
	 * @param string $bytes    Contents.
	 * @return string Absolute path.
	 */
	private function put_upload( string $relative, string $bytes ): string {
		$path = trailingslashit( wp_upload_dir()['basedir'] ) . $relative;
		wp_mkdir_p( dirname( $path ) );
		file_put_contents( $path, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
		$this->qr_files[] = $path;
		return $path;
	}

	/**
	 * URL of a file under the main site's uploads directory.
	 *
	 * @param string $relative Path relative to uploads.
	 */
	private function upload_url( string $relative ): string {
		return trailingslashit( wp_upload_dir()['baseurl'] ) . $relative;
	}

	/**
	 * Dark-ink logo: the shipped inverse wordmark, negated.
	 */
	private function logo_bytes(): string {
		$image = imagecreatefrompng( dirname( __DIR__, 2 ) . '/assets/images/extra-chill-logo-inverse.png' );
		imagepalettetotruecolor( $image );
		imagealphablending( $image, false );
		imagesavealpha( $image, true );
		imagefilter( $image, IMG_FILTER_NEGATE );
		ob_start();
		imagepng( $image );
		return (string) ob_get_clean();
	}

	/**
	 * Put the canonical brand logo in the main site's media library.
	 */
	private function seed_brand_logo(): string {
		return $this->put_upload( '2023/04/extra-chill-logo-no-bg.png', $this->logo_bytes() );
	}

	/**
	 * PNG bytes of an ability response.
	 *
	 * @param array $result Ability response.
	 */
	private function png( array $result ): string {
		return (string) base64_decode( (string) $result['image'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Binary response contract.
	}

	/**
	 * Text a QR code decodes to.
	 *
	 * @param string $bytes PNG bytes.
	 * @return mixed Decoded text, or false when unreadable.
	 */
	private function decode_qr( string $bytes ) {
		return ( new QrReader( $bytes, QrReader::SOURCE_TYPE_BLOB, false ) )->text();
	}
}
