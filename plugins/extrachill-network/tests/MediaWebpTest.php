<?php
/**
 * Existing WebP siblings are served for uploads images.
 *
 * @package ExtraChillNetwork
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- Tests create and delete their own upload files.
final class MediaWebpTest extends WP_UnitTestCase {

	/** Directory holding the fixtures, inside the real uploads directory. */
	private string $directory;

	/** URL of that directory. */
	private string $url;

	public function set_up() {
		parent::set_up();
		$uploads         = wp_upload_dir( null, false );
		$name            = '/ec-media-webp-' . wp_generate_uuid4();
		$this->directory = $uploads['basedir'] . $name;
		$this->url       = $uploads['baseurl'] . $name;

		$this->assertTrue( wp_mkdir_p( $this->directory ) );
		foreach ( array( 'a-300x200.jpg', 'a-300x200.jpg.webp', 'b.png' ) as $file ) {
			file_put_contents( $this->directory . '/' . $file, 'x' );
		}
	}

	public function tear_down() {
		array_map( 'unlink', glob( $this->directory . '/*' ) );
		rmdir( $this->directory );
		parent::tear_down();
	}

	public function test_serves_the_webp_sibling(): void {
		$this->assertSame( $this->url . '/a-300x200.jpg.webp', ec_media_webp_url( $this->url . '/a-300x200.jpg' ) );
	}

	public function test_keeps_the_original_without_a_sibling(): void {
		$this->assertSame( $this->url . '/b.png', ec_media_webp_url( $this->url . '/b.png' ) );
	}

	public function test_keeps_the_query_string(): void {
		$this->assertSame( $this->url . '/a-300x200.jpg.webp?v=2', ec_media_webp_url( $this->url . '/a-300x200.jpg?v=2' ) );
	}

	public function test_ignores_path_traversal(): void {
		$outside = 'https://x.test/wp-content/uploads/../../etc/passwd.jpg';
		$this->assertSame( $outside, ec_media_webp_url( $outside ) );

		// This one resolves to a file that has a sibling, so only the traversal check stops it.
		$resolvable = $this->url . '/../' . basename( $this->directory ) . '/a-300x200.jpg';
		$this->assertSame( $resolvable, ec_media_webp_url( $resolvable ) );
	}

	public function test_rewrites_only_image_tags_with_siblings(): void {
		$jpg  = $this->url . '/a-300x200.jpg';
		$png  = $this->url . '/b.png';
		$html = '<meta property="og:image" content="' . $jpg . '">'
			. '<img src="' . $jpg . '" srcset="' . $jpg . ' 300w, ' . $png . ' 600w">';
		$out  = ec_media_rewrite_html_images( $html );

		$this->assertSame( 2, substr_count( $out, 'a-300x200.jpg.webp' ), 'src and srcset are rewritten.' );
		$this->assertStringContainsString( 'content="' . $jpg . '"', $out, 'Meta tags are untouched.' );
		$this->assertStringContainsString( 'b.png 600w', $out, 'An image without a sibling is untouched.' );
	}
}
