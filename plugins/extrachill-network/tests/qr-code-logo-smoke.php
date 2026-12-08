<?php
/**
 * Standalone center-logo contract for extrachill/generate-qr-code (#2199):
 * php tests/qr-code-logo-smoke.php
 *
 * Covers: unchanged no-logo bytes, the default logo resolves through the
 * BrandTokens brand_logo_path() helper (main-site media fixture) and its
 * output decodes back to the URL, a missing brand logo falls back to the
 * plain QR (#2227), logo output decodes back to the URL,
 * logo backing stays within 24% of the code width and out of the quiet
 * zone, unresolvable logos fall back to the plain QR, allow-listed uploads
 * URLs resolve locally, and the 4-arg poster filter forwards the logo.
 */

define( 'ABSPATH', __DIR__ );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'WP_CLI', true ); // Trusted operator context: skip rate limiting.

$content_dir = sys_get_temp_dir() . '/ec-qr-logo-smoke-' . getmypid();
define( 'WP_CONTENT_DIR', $content_dir );
mkdir( $content_dir . '/uploads/2026/12', 0777, true );
mkdir( $content_dir . '/uploads/2023/04', 0777, true );
mkdir( $content_dir . '/private', 0777, true );
// Dark-ink fixture: the shipped inverse wordmark with its colors negated
// (alpha preserved), standing in for the main-site media brand logo that
// does not exist in CI.
$fixture = imagecreatefrompng( dirname( __DIR__ ) . '/assets/images/extra-chill-logo-inverse.png' );
imagepalettetotruecolor( $fixture );
imagealphablending( $fixture, false );
imagesavealpha( $fixture, true );
imagefilter( $fixture, IMG_FILTER_NEGATE );
$brand_logo = $content_dir . '/uploads/2023/04/extra-chill-logo-no-bg.png';
imagepng( $fixture, $brand_logo );
imagedestroy( $fixture );
copy( $brand_logo, $content_dir . '/uploads/2026/12/partner.png' );
copy( $brand_logo, $content_dir . '/private/secret.png' );
file_put_contents( $content_dir . '/uploads/2026/12/not-an-image.png', 'plain text' );
register_shutdown_function(
	static function () use ( $content_dir ) {
		foreach ( array( 'uploads/2023/04/extra-chill-logo-no-bg.png', 'uploads/2026/12/partner.png', 'uploads/2026/12/not-an-image.png', 'private/secret.png' ) as $file ) {
			@unlink( $content_dir . '/' . $file );
		}
		foreach ( glob( $content_dir . '/poster-qr*' ) ?: array() as $file ) {
			@unlink( $file );
		}
		@rmdir( $content_dir . '/uploads/2026/12' );
		@rmdir( $content_dir . '/uploads/2026' );
		@rmdir( $content_dir . '/uploads/2023/04' );
		@rmdir( $content_dir . '/uploads/2023' );
		@rmdir( $content_dir . '/uploads' );
		@rmdir( $content_dir . '/private' );
		@rmdir( $content_dir );
	}
);

class WP_Error {
	public function __construct( public $code, public $message, public $data = array() ) {}
	public function get_error_code() { return $this->code; }
}
function add_action( ...$args ) {}
function add_filter( ...$args ) { $GLOBALS['qr_filters'][ $args[0] ] = $args; }
function apply_filters( $hook, $value, ...$args ) { return $value; }
function __( $text, $domain = '' ) { return $text; }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function absint( $value ) { return abs( (int) $value ); }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function untrailingslashit( $value ) { return rtrim( $value, '/\\' ); }
function trailingslashit( $value ) { return untrailingslashit( $value ) . '/'; }
function is_multisite() { return false; }
function get_current_blog_id() { return 1; }
function get_template_directory() { return WP_CONTENT_DIR . '/themes/missing'; }
function home_url() { return 'https://extrachill.com/'; }
function content_url( $path = '' ) { return 'https://extrachill.com/wp-content' . ( $path ? '/' . $path : '' ); }
function wp_upload_dir( $time = null, $create = true ) {
	return array(
		'baseurl' => 'https://extrachill.com/wp-content/uploads',
		'basedir' => WP_CONTENT_DIR . '/uploads',
		'error'   => false,
	);
}
function wp_tempnam( $name ) { return tempnam( WP_CONTENT_DIR, $name ); }
function get_temp_dir() { return WP_CONTENT_DIR . '/'; }
function check( $condition, $message ) {
	echo ( $condition ? 'PASS' : 'FAIL' ) . ': ' . $message . PHP_EOL;
	if ( ! $condition ) { exit( 1 ); }
}

require dirname( __DIR__ ) . '/vendor/autoload.php';
require dirname( __DIR__ ) . '/inc/Abilities/QRCodeAbility.php';

$ability = new ExtraChillNetwork\Abilities\QRCodeAbility();
$url     = 'https://extrachill.link/q/abc123def456';
$png     = static function ( array $result ): string {
	return (string) base64_decode( (string) $result['image'], true );
};
$decode  = static function ( string $bytes ): ?string {
	if ( ! class_exists( \Zxing\QrReader::class ) ) {
		return null;
	}
	$text = ( new \Zxing\QrReader( $bytes, \Zxing\QrReader::SOURCE_TYPE_BLOB ) )->text();
	return is_string( $text ) ? $text : null;
};
check( class_exists( \Zxing\QrReader::class ), 'QR decoder dev dependency available (composer install with dev)' );

// 1. No logo: bytes and response keys unchanged.
$plain = $ability->execute( array( 'url' => $url, 'size' => 600 ) );
check( array( 'image', 'mime_type', 'url', 'size' ) === array_keys( $plain ), 'no-logo response contract unchanged' );
foreach ( array( null, false, '', '   ' ) as $empty ) {
	$result = $ability->execute( array( 'url' => $url, 'size' => 600, 'logo' => $empty ) );
	check( $result === $plain, 'empty logo input is the plain contract: ' . var_export( $empty, true ) );
}
check( $url === $decode( $png( $plain ) ), 'plain QR decodes back to the URL' );

// 2. Default brand mark resolves through the BrandTokens helper.
check( ExtraChillNetwork\Abilities\QRCodeAbility::default_logo_path() === $brand_logo, 'default logo path comes from the brand helper' );
check( function_exists( 'ExtraChillNetwork\\OgCards\\brand_logo_path' ) && ExtraChillNetwork\OgCards\brand_logo_path() === $brand_logo, 'brand_logo_path() resolves the main-site media logo' );
check( $ability->resolve_logo_path( true ) === $brand_logo, 'default logo resolves to the brand logo file' );
check( ExtraChillNetwork\OgCards\provide_tokens( array() )['logo_path'] === $brand_logo, 'BrandTokens logo_path token shares the same source' );
foreach ( array( true, 'default' ) as $default ) {
	$logo = $ability->execute( array( 'url' => $url, 'size' => 600, 'logo' => $default ) );
	check( true === $logo['logo_applied'], 'default logo applied: ' . var_export( $default, true ) );
	$info = getimagesizefromstring( $png( $logo ) );
	check( false !== $info && 'image/png' === $info['mime'], 'logo output is a valid PNG' );
	check( $png( $logo ) !== $png( $plain ), 'logo changes the image' );
	check( $url === $decode( $png( $logo ) ), 'logo QR decodes back to the URL' );
}

// 3. Logo backing geometry: every changed pixel sits in a centered box <= 24% wide.
$plain_image = imagecreatefromstring( $png( $plain ) );
$logo_image  = imagecreatefromstring( $png( $ability->execute( array( 'url' => $url, 'size' => 600, 'logo' => true ) ) ) );
// Compare RGB, not palette indexes.
imagepalettetotruecolor( $plain_image );
imagepalettetotruecolor( $logo_image );
$width       = imagesx( $plain_image );
$min_x       = $min_y = PHP_INT_MAX;
$max_x       = $max_y = -1;
for ( $y = 0; $y < $width; ++$y ) {
	for ( $x = 0; $x < $width; ++$x ) {
		$a = imagecolorat( $plain_image, $x, $y );
		$b = imagecolorat( $logo_image, $x, $y );
		// Plain codes are 16-color palette PNGs, logo codes truecolor: ignore
		// small anti-aliasing quantization deltas, flag real content changes.
		if ( max( abs( ( $a >> 16 & 255 ) - ( $b >> 16 & 255 ) ), abs( ( $a >> 8 & 255 ) - ( $b >> 8 & 255 ) ), abs( ( $a & 255 ) - ( $b & 255 ) ) ) > 64 ) {
			$min_x = min( $min_x, $x );
			$max_x = max( $max_x, $x );
			$min_y = min( $min_y, $y );
			$max_y = max( $max_y, $y );
		}
	}
}
$box_w = $max_x - $min_x + 1;
$box_h = $max_y - $min_y + 1;
check( $box_w > 0 && $box_w <= 0.24 * 600 && $box_h <= 0.24 * 600, "logo box {$box_w}x{$box_h} is <= 24% of the 600px code width" );
check( abs( ( $min_x + $max_x ) - ( $width - 1 ) ) <= 2 && abs( ( $min_y + $max_y ) - ( $width - 1 ) ) <= 2, 'logo box is centered' );
check( $min_x > 40 + 0.35 * 600 && $min_y > 40 + 0.35 * 600, 'quiet zone and finder patterns untouched' );
$backing = imagecolorsforindex( $logo_image, imagecolorat( $logo_image, $min_x + intdiv( $box_w, 2 ), $min_y + 2 ) );
check( 255 === $backing['red'] && 255 === $backing['green'] && 255 === $backing['blue'], 'logo backing is white' );

// 4. Allow-listed local uploads URL and attachment-free resolution.
$partner = $ability->execute( array( 'url' => $url, 'size' => 600, 'logo' => 'https://extrachill.com/wp-content/uploads/2026/12/partner.png' ) );
check( true === $partner['logo_applied'] && $url === $decode( $png( $partner ) ), 'network uploads URL logo applied and decodes' );

// 5. Unresolvable logos fall back to the plain QR bytes, never fatal.
$invalid = array(
	'https://evil.example/logo.png',
	'http://169.254.169.254/latest/meta-data',
	'https://extrachill.com/wp-content/uploads/2026/12/missing.png',
	'https://extrachill.com/wp-content/uploads/2026/12/not-an-image.png',
	'https://extrachill.com/wp-content/uploads/../private/secret.png',
	'https://extrachill.com/wp-content/uploads/2026/12/%2e%2e/%2e%2e/%2e%2e/private/secret.png',
	'https://extrachill.com/wp-content/private/secret.png',
	'file:///etc/passwd',
	'/etc/passwd',
	'not a url',
	123456,
	'789',
	array( 'nested' ),
);
foreach ( $invalid as $bad ) {
	$result = $ability->execute( array( 'url' => $url, 'size' => 600, 'logo' => $bad ) );
	check( is_array( $result ) && false === $result['logo_applied'] && $result['image'] === $plain['image'], 'invalid logo falls back to plain QR: ' . json_encode( $bad ) );
}

// 6. Missing brand logo: default falls back to the plain QR, which still decodes.
$saved_brand_logo = $brand_logo . '.bak';
rename( $brand_logo, $saved_brand_logo );
check( null === ExtraChillNetwork\Abilities\QRCodeAbility::default_logo_path(), 'missing brand logo resolves to null' );
foreach ( array( true, 'default' ) as $default ) {
	$result = $ability->execute( array( 'url' => $url, 'size' => 600, 'logo' => $default ) );
	check( false === $result['logo_applied'] && $result['image'] === $plain['image'], 'missing brand logo falls back to plain QR: ' . var_export( $default, true ) );
	check( $url === $decode( $png( $result ) ), 'missing brand logo fallback decodes back to the URL' );
}
rename( $saved_brand_logo, $brand_logo );

// 7. Poster filter: registered with 4 args, 3-arg call unchanged, 4th arg forwarded.
check( 4 === ( $GLOBALS['qr_filters']['datamachine/image_generation/qr_image_path'][3] ?? null ), 'poster filter accepts 4 args' );
$three = $ability->provide_poster_qr_image( null, $url, 190 );
check( is_string( $three ) && file_get_contents( $three ) === $png( $plain ), '3-arg poster call renders the plain QR' );
$four = $ability->provide_poster_qr_image( null, $url, 190, true );
check( is_string( $four ) && file_get_contents( $four ) === $png( $ability->execute( array( 'url' => $url, 'size' => 600, 'logo' => true ) ) ), '4-arg poster call forwards the logo' );
check( $url === $decode( (string) file_get_contents( $four ) ), 'poster logo QR decodes back to the URL' );
$bad_four = $ability->provide_poster_qr_image( null, $url, 190, 'https://evil.example/logo.png' );
check( is_string( $bad_four ) && file_get_contents( $bad_four ) === $png( $plain ), 'poster invalid logo falls back to plain QR' );

echo "QR logo smoke: passed\n";
