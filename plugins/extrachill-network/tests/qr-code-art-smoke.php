<?php
/**
 * Standalone halftone "art" style contract for extrachill/generate-qr-code (#2233):
 * php tests/qr-code-art-smoke.php
 *
 * Covers: art output over a synthetic photo decodes back to the URL with
 * art_applied true, forced decode failure falls back to the exact plain
 * bytes with art_applied false, no-image/plain requests keep today's bytes,
 * art wins over logo, the alignment table matches BaconQrCode for v1-40,
 * and a dense v11 URL still renders.
 */

define( 'ABSPATH', __DIR__ );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'WP_CLI', true ); // Trusted operator context: skip rate limiting.

$content_dir = sys_get_temp_dir() . '/ec-qr-art-smoke-' . getmypid();
define( 'WP_CONTENT_DIR', $content_dir );
mkdir( $content_dir . '/uploads/2026/12', 0777, true );
mkdir( $content_dir . '/uploads/2023/04', 0777, true );
// Brand logo fixture: the default logo resolves through the BrandTokens
// main-site media path, which does not exist in CI. Negate the shipped
// inverse wordmark (alpha preserved) to stand in for it.
$brand_fixture = imagecreatefrompng( dirname( __DIR__ ) . '/assets/images/extra-chill-logo-inverse.png' );
imagepalettetotruecolor( $brand_fixture );
imagealphablending( $brand_fixture, false );
imagesavealpha( $brand_fixture, true );
imagefilter( $brand_fixture, IMG_FILTER_NEGATE );
imagepng( $brand_fixture, $content_dir . '/uploads/2023/04/extra-chill-logo-no-bg.png' );
imagedestroy( $brand_fixture );
register_shutdown_function(
	static function () use ( $content_dir ) {
		foreach ( glob( $content_dir . '/uploads/2026/12/*' ) ?: array() as $file ) {
			@unlink( $file );
		}
		@unlink( $content_dir . '/uploads/2023/04/extra-chill-logo-no-bg.png' );
		@rmdir( $content_dir . '/uploads/2023/04' );
		@rmdir( $content_dir . '/uploads/2023' );
		@rmdir( $content_dir . '/uploads/2026/12' );
		@rmdir( $content_dir . '/uploads/2026' );
		@rmdir( $content_dir . '/uploads' );
		@rmdir( $content_dir );
	}
);

class WP_Error {
	public function __construct( public $code, public $message, public $data = array() ) {}
	public function get_error_code() { return $this->code; }
}
function add_action( ...$args ) {}
function add_filter( ...$args ) {}
function apply_filters( $hook, $value, ...$args ) { return $value; }
function __( $text, $domain = '' ) { return $text; }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function absint( $value ) { return abs( (int) $value ); }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function untrailingslashit( $value ) { return rtrim( $value, '/\\' ); }
function trailingslashit( $value ) { return untrailingslashit( $value ) . '/'; }
function is_multisite() { return false; }
function get_current_blog_id() { return 1; }
function home_url() { return 'https://extrachill.com/'; }
function content_url( $path = '' ) { return 'https://extrachill.com/wp-content' . ( $path ? '/' . $path : '' ); }
function wp_upload_dir( $time = null, $create = true ) {
	return array(
		'baseurl' => 'https://extrachill.com/wp-content/uploads',
		'basedir' => WP_CONTENT_DIR . '/uploads',
	);
}
function check( $condition, $message ) {
	echo ( $condition ? 'PASS' : 'FAIL' ) . ': ' . $message . PHP_EOL;
	if ( ! $condition ) { exit( 1 ); }
}

require dirname( __DIR__ ) . '/vendor/autoload.php';
require dirname( __DIR__ ) . '/inc/Abilities/QRCodeAbility.php';

/** Ability whose decoder always fails, counting verification attempts. */
class Failing_Decoder_QRCodeAbility extends ExtraChillNetwork\Abilities\QRCodeAbility {
	public int $decodes = 0;
	protected function decode_png( string $png ): ?string {
		++$this->decodes;
		return null;
	}
}

// Synthetic photo-like fixture: warm diagonal gradient, soft blobs, seeded noise.
mt_srand( 2233 );
$photo = imagecreatetruecolor( 640, 480 );
for ( $y = 0; $y < 480; $y++ ) {
	for ( $x = 0; $x < 640; $x++ ) {
		$noise = mt_rand( -18, 18 );
		$wave  = (int) ( 40 * sin( $x / 37 ) * cos( $y / 29 ) );
		$r     = max( 0, min( 255, (int) ( 60 + 160 * $x / 640 ) + $wave + $noise ) );
		$g     = max( 0, min( 255, (int) ( 40 + 120 * $y / 480 ) - $wave + $noise ) );
		$b     = max( 0, min( 255, (int) ( 150 - 90 * ( $x + $y ) / 1120 ) + $noise ) );
		imagesetpixel( $photo, $x, $y, ( $r << 16 ) | ( $g << 8 ) | $b );
	}
}
imagejpeg( $photo, WP_CONTENT_DIR . '/uploads/2026/12/photo.jpg', 88 );
$photo_url = 'https://extrachill.com/wp-content/uploads/2026/12/photo.jpg';

$ability = new ExtraChillNetwork\Abilities\QRCodeAbility();
$url     = 'https://extrachill.link/q/abc123def456';
$png     = static function ( array $result ): string {
	return (string) base64_decode( (string) $result['image'], true );
};
$decode  = static function ( string $bytes ): ?string {
	$text = ( new \Zxing\QrReader( $bytes, \Zxing\QrReader::SOURCE_TYPE_BLOB, false ) )->text();
	return is_string( $text ) ? $text : null;
};
check( class_exists( \Zxing\QrReader::class ), 'QR decoder is a runtime dependency' );

// 1. No-image contract: bytes and keys identical to the plain path.
$plain = $ability->execute( array( 'url' => $url, 'size' => 600 ) );
check( array( 'image', 'mime_type', 'url', 'size' ) === array_keys( $plain ), 'plain response keys unchanged' );
check( $ability->execute( array( 'url' => $url, 'size' => 600, 'style' => 'plain' ) ) === $plain, 'style "plain" is byte-identical to no style' );
check( $ability->execute( array( 'url' => $url, 'size' => 600, 'style' => 'plain', 'image' => $photo_url ) ) === $plain, 'image without style art is ignored' );
$no_image = $ability->execute( array( 'url' => $url, 'size' => 600, 'style' => 'art' ) );
check( false === $no_image['art_applied'] && $no_image['image'] === $plain['image'], 'art without image keeps plain bytes, art_applied false' );
$art_logo_only = $ability->execute( array( 'url' => $url, 'size' => 600, 'style' => 'art', 'logo' => true ) );
$logo_only     = $ability->execute( array( 'url' => $url, 'size' => 600, 'logo' => true ) );
check( true === $art_logo_only['logo_applied'] && $art_logo_only['image'] === $logo_only['image'], 'art without image keeps the logo path unchanged' );
check( 'invalid_style' === $ability->execute( array( 'url' => $url, 'style' => 'sepia' ) )->get_error_code(), 'unknown style rejected' );

// 2. Art over a photo decodes back to the exact URL.
$started = microtime( true );
$art     = $ability->execute( array( 'url' => $url, 'size' => 1200, 'style' => 'art', 'image' => $photo_url ) );
$elapsed = microtime( true ) - $started;
check( true === $art['art_applied'], 'art applied for a short URL over a photo' );
check( 'image/png' === $art['mime_type'] && 1200 === $art['size'] && $url === $art['url'], 'art response contract' );
$info = getimagesizefromstring( $png( $art ) );
check( false !== $info && 'image/png' === $info['mime'] && $info[0] >= 1200 && $info[0] === $info[1], 'art output is a square PNG of at least the requested size' );
check( $url === $decode( $png( $art ) ), 'art QR decodes back to the URL' );
echo 'INFO: art render+verify took ' . round( $elapsed, 2 ) . "s\n";
$plain_1200 = $ability->execute( array( 'url' => $url, 'size' => 1200 ) );
check( $png( $art ) !== $png( $plain_1200 ), 'art output differs from plain' );
check( $art === $ability->execute( array( 'url' => $url, 'size' => 1200, 'style' => 'art', 'image' => $photo_url ) ), 'art rendering is deterministic' );

// Custom dot/strength (clamped) still decode.
$custom = $ability->execute( array( 'url' => $url, 'size' => 800, 'style' => 'art', 'image' => $photo_url, 'dot' => 9, 'strength' => '0.5' ) );
check( true === $custom['art_applied'] && $url === $decode( $png( $custom ) ), 'clamped custom dot/strength decodes' );

// 3. Art wins over logo.
$both = $ability->execute( array( 'url' => $url, 'size' => 1200, 'style' => 'art', 'image' => $photo_url, 'logo' => true ) );
check( true === $both['art_applied'] && false === $both['logo_applied'] && $both['image'] === $art['image'], 'art wins over logo' );

// 4. Fallback: forced decode failure renders the exact plain bytes after the full retry ladder.
$failing = new Failing_Decoder_QRCodeAbility();
$fallback = $failing->execute( array( 'url' => $url, 'size' => 600, 'style' => 'art', 'image' => $photo_url ) );
check( false === $fallback['art_applied'] && $fallback['image'] === $plain['image'], 'decode failure falls back to plain bytes, art_applied false' );
check( 3 === $failing->decodes, 'default plus two retry-ladder attempts were verified' );
$fallback_logo = $failing->execute( array( 'url' => $url, 'size' => 600, 'style' => 'art', 'image' => $photo_url, 'logo' => true ) );
check( false === $fallback_logo['art_applied'] && false === $fallback_logo['logo_applied'] && $fallback_logo['image'] === $plain['image'], 'art+logo fallback is the plain QR' );
foreach ( array( 'https://evil.example/photo.jpg', 'https://extrachill.com/wp-content/uploads/2026/12/missing.jpg', '/etc/passwd', 999999, array( 'x' ) ) as $bad ) {
	$result = $ability->execute( array( 'url' => $url, 'size' => 600, 'style' => 'art', 'image' => $bad ) );
	check( false === $result['art_applied'] && $result['image'] === $plain['image'], 'unresolvable image falls back to plain: ' . json_encode( $bad ) );
}

// 5. Alignment table: full v1-40 and identical to BaconQrCode's encoder table.
$bacon = ( new ReflectionClassConstant( \BaconQrCode\Encoder\MatrixUtil::class, 'POSITION_ADJUSTMENT_PATTERN_COORDINATE_TABLE' ) )->getValue();
$ours  = ( new ReflectionClassConstant( ExtraChillNetwork\Abilities\QRCodeAbility::class, 'ALIGNMENT_POSITIONS' ) )->getValue();
$same  = 40 === count( $ours );
foreach ( $bacon as $index => $row ) {
	$same = $same && array_values( array_filter( $row, 'is_int' ) ) === $ours[ $index + 1 ];
}
check( $same, 'alignment positions match BaconQrCode for v1-40' );
$mask11 = ExtraChillNetwork\Abilities\QRCodeAbility::function_pattern_mask( 61 );
check( $mask11[ 30 * 61 + 30 ] && $mask11[ 54 * 61 + 54 ] && $mask11[ 30 * 61 + 54 ] && ! $mask11[ 40 * 61 + 40 ], 'v11 alignment patterns are function modules' );

// 6. Dense v11 URL (City Paper length) renders verified art or the plain fallback.
$long   = 'https://citypaper.com/2026/07/charleston-music-festival-lineup-announced-local-bands-headline-the-weekend/?utm_source=x&a=1';
$matrix = ( new \Endroid\QrCode\Bacon\MatrixFactory() )->create( new \Endroid\QrCode\QrCode( $long, errorCorrectionLevel: \Endroid\QrCode\ErrorCorrectionLevel::High, size: 100, margin: 0 ) );
check( 61 === $matrix->getBlockCount(), 'long URL encodes as v11' );
$dense = $ability->execute( array( 'url' => $long, 'size' => 1200, 'style' => 'art', 'image' => $photo_url ) );
echo 'INFO: v11 art_applied=' . var_export( $dense['art_applied'], true ) . "\n";
check( $long === $decode( $png( $dense ) ), 'v11 result decodes back to the URL' );

echo "QR art smoke: passed\n";
