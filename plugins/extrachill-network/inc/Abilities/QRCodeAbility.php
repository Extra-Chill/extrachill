<?php
/**
 * QR code generation ability.
 *
 * @package ExtraChillNetwork\Abilities
 */

namespace ExtraChillNetwork\Abilities;

defined( 'ABSPATH' ) || exit;

/**
 * Registers and executes the network-owned QR code primitive.
 */
class QRCodeAbility {

	private const MAX_URL_LENGTH = 2048;

	/**
	 * Maximum logo backing width as a share of the QR code area (quiet zone excluded).
	 */
	private const LOGO_BOX_RATIO = 0.24;

	/**
	 * Logo source files larger than this are ignored (plain QR fallback).
	 */
	private const LOGO_MAX_BYTES = 5242880;

	/**
	 * Logo source dimensions larger than this are ignored (plain QR fallback).
	 */
	private const LOGO_MAX_DIMENSION = 4096;

	/**
	 * Default art data-dot diameter as a share of the module.
	 */
	private const ART_DEFAULT_DOT = 0.33;

	/**
	 * Default art lean of each data module toward its bit color.
	 */
	private const ART_DEFAULT_STRENGTH = 0.2;

	/**
	 * Stronger (dot, strength) settings tried when an art render fails to decode.
	 */
	private const ART_RETRY_LADDER = array( array( 0.4, 0.35 ), array( 0.5, 0.55 ) );

	/**
	 * Quiet zone width in modules for art renders.
	 */
	private const ART_QUIET_MODULES = 4;

	/**
	 * Alignment pattern center coordinates by QR version (ISO/IEC 18004 Annex E, v1-40).
	 */
	private const ALIGNMENT_POSITIONS = array(
		1  => array(),
		2  => array( 6, 18 ),
		3  => array( 6, 22 ),
		4  => array( 6, 26 ),
		5  => array( 6, 30 ),
		6  => array( 6, 34 ),
		7  => array( 6, 22, 38 ),
		8  => array( 6, 24, 42 ),
		9  => array( 6, 26, 46 ),
		10 => array( 6, 28, 50 ),
		11 => array( 6, 30, 54 ),
		12 => array( 6, 32, 58 ),
		13 => array( 6, 34, 62 ),
		14 => array( 6, 26, 46, 66 ),
		15 => array( 6, 26, 48, 70 ),
		16 => array( 6, 26, 50, 74 ),
		17 => array( 6, 30, 54, 78 ),
		18 => array( 6, 30, 56, 82 ),
		19 => array( 6, 30, 58, 86 ),
		20 => array( 6, 34, 62, 90 ),
		21 => array( 6, 28, 50, 72, 94 ),
		22 => array( 6, 26, 50, 74, 98 ),
		23 => array( 6, 30, 54, 78, 102 ),
		24 => array( 6, 28, 54, 80, 106 ),
		25 => array( 6, 32, 58, 84, 110 ),
		26 => array( 6, 30, 58, 86, 114 ),
		27 => array( 6, 34, 62, 90, 118 ),
		28 => array( 6, 26, 50, 74, 98, 122 ),
		29 => array( 6, 30, 54, 78, 102, 126 ),
		30 => array( 6, 26, 52, 78, 104, 130 ),
		31 => array( 6, 30, 56, 82, 108, 134 ),
		32 => array( 6, 34, 60, 86, 112, 138 ),
		33 => array( 6, 30, 58, 86, 114, 142 ),
		34 => array( 6, 34, 62, 90, 118, 146 ),
		35 => array( 6, 30, 54, 78, 102, 126, 150 ),
		36 => array( 6, 24, 50, 76, 102, 128, 154 ),
		37 => array( 6, 28, 54, 80, 106, 132, 158 ),
		38 => array( 6, 32, 58, 84, 110, 136, 162 ),
		39 => array( 6, 26, 54, 82, 110, 138, 166 ),
		40 => array( 6, 30, 58, 86, 114, 142, 170 ),
	);

	/**
	 * Stage registration after the retiring Admin Tools owner.
	 */
	public function __construct() {
		// Admin Tools registers at the default priority during the rollout overlap.
		add_action( 'wp_abilities_api_init', array( $this, 'register' ), 20 );
		// phpcs:ignore WordPress.NamingConventions.ValidHookName -- Data Machine's slash-separated hook namespace.
		add_filter( 'datamachine/image_generation/qr_image_path', array( $this, 'provide_poster_qr_image' ), 10, 4 );
	}

	/**
	 * Supply QR images to Data Machine's generic poster template.
	 *
	 * Data Machine resolves `qr_url` through this filter and omits the QR
	 * block when nothing answers. The returned temp PNG is owned and
	 * deleted by the template. Calls this class's own generator directly:
	 * generation is public and shares the same validation and rate limits
	 * as the REST and CLI consumers.
	 *
	 * @param string|null $path Path from an earlier provider, if any.
	 * @param mixed       $url  Unvalidated filter input for the URL to encode.
	 * @param int         $size Drawn size in pixels.
	 * @param mixed       $logo Optional center logo, forwarded as the ability's `logo` input.
	 * @return string|null Temp PNG path, or the incoming value when unable.
	 */
	public function provide_poster_qr_image( $path, $url, $size = 0, $logo = null ) {
		if ( is_string( $path ) && '' !== $path ) {
			return $path;
		}
		if ( ! is_string( $url ) || '' === $url ) {
			return $path;
		}

		$input = array(
			'url'  => $url,
			'size' => max( 600, (int) $size ),
		);
		if ( ! self::logo_is_empty( $logo ) ) {
			$input['logo'] = $logo;
		}

		$result = $this->execute( $input );
		if ( ! is_array( $result ) || empty( $result['image'] ) ) {
			return $path;
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- this class's own base64 PNG response contract.
		$png = base64_decode( (string) $result['image'], true );
		// wp_tempnam() lives in wp-admin/includes/file.php, which REST, ability,
		// and front-end requests do not load; tempnam() needs no admin include.
		$file = tempnam( get_temp_dir(), 'poster-qr' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- temp file handed to the GD renderer.
		if ( false === $png || ! $file || false === file_put_contents( $file, $png ) ) {
			return $path;
		}

		return $file;
	}

	/**
	 * Register the ability unless the retiring owner already provided it.
	 */
	public function register(): void {
		if ( wp_has_ability( 'extrachill/generate-qr-code' ) ) {
			return;
		}

		wp_register_ability(
			'extrachill/generate-qr-code',
			array(
				'label'               => __( 'Generate QR Code', 'extrachill-network' ),
				'description'         => __( 'Generate a print-ready QR code PNG for a URL. Optional center logo, or style "art" to render a halftone QR over a photo (verified to decode, else plain fallback). Long URLs give dense codes; managed extrachill.link short links make much better art QRs.', 'extrachill-network' ),
				'category'            => 'extrachill-network',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'url'      => array(
							'type'        => 'string',
							'format'      => 'uri',
							'maxLength'   => self::MAX_URL_LENGTH,
							'description' => __( 'URL to encode in the QR code.', 'extrachill-network' ),
						),
						'size'     => array(
							'type'        => 'integer',
							'description' => __( 'QR code size in pixels (default: 1000, clamped to 100-2000).', 'extrachill-network' ),
						),
						'logo'     => array(
							'type'        => array( 'integer', 'string', 'boolean', 'null' ),
							'description' => __( 'Optional center logo: a media attachment ID, an uploads URL on a network host, or true/"default" for the Extra Chill mark. Unresolvable logos fall back to the plain QR code. Ignored when an art image is supplied.', 'extrachill-network' ),
						),
						'style'    => array(
							'type'        => 'string',
							'enum'        => array( 'plain', 'art' ),
							'description' => __( 'Rendering style: "plain" (default) or "art" (halftone QR over the `image` photo). Art wins over `logo`.', 'extrachill-network' ),
						),
						'image'    => array(
							'type'        => array( 'integer', 'string', 'null' ),
							'description' => __( 'Photo for style "art": a media attachment ID or an uploads URL on a network host (same resolution as `logo`). Without it the plain/logo output is unchanged.', 'extrachill-network' ),
						),
						'dot'      => array(
							'type'        => 'number',
							'description' => __( 'Art data-dot size as a share of the module (default 0.33, clamped to 0.2-0.6).', 'extrachill-network' ),
						),
						'strength' => array(
							'type'        => 'number',
							'description' => __( 'Art lean of each module toward its bit color (default 0.2, clamped to 0-0.8).', 'extrachill-network' ),
						),
					),
					'required'   => array( 'url' ),
				),
				'output_schema'       => array(
					'type'        => 'object',
					'description' => __( 'QR code image data (base64 PNG).', 'extrachill-network' ),
				),
				'execute_callback'    => array( $this, 'execute' ),
				'permission_callback' => array( $this, 'check_permission' ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'    => true,
						'idempotent'  => true,
						'destructive' => false,
					),
				),
			)
		);
	}

	/**
	 * Stateless generation is public; execution enforces resource limits.
	 */
	public function check_permission(): bool {
		return true;
	}

	/**
	 * Allow 30 requests per hour for both the source IP and signed-in user.
	 *
	 * Only REMOTE_ADDR is trusted, never caller-supplied forwarding headers.
	 * Hash identifiers so transient names do not retain raw IP addresses.
	 *
	 * @return true|\WP_Error
	 */
	private function check_rate_limit() {
		// Operator automation (WP-CLI, Action Scheduler) is trusted and unthrottled.
		if ( defined( 'WP_CLI' ) || did_action( 'action_scheduler_before_execute' ) ) {
			return true;
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- hashed only, never rendered or used as an address.
		$ip   = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) wp_unslash( $_SERVER['REMOTE_ADDR'] ) : 'unknown';
		$keys = array( 'ec_qr_ip_' . hash( 'sha256', $ip ) );
		$user = get_current_user_id();
		if ( $user ) {
			$keys[] = 'ec_qr_user_' . $user;
		}

		$buckets = array();
		foreach ( $keys as $key ) {
			$bucket = get_transient( $key );
			if ( ! is_array( $bucket ) || $bucket['expires'] <= time() ) {
				$bucket = array(
					'count'   => 0,
					'expires' => time() + HOUR_IN_SECONDS,
				);
			}
			if ( $bucket['count'] >= 30 ) {
				return new \WP_Error(
					'qr_rate_limited',
					__( 'You can generate 30 QR codes per hour. Please try again later.', 'extrachill-network' ),
					array( 'status' => 429 )
				);
			}
			$buckets[ $key ] = $bucket;
		}

		foreach ( $buckets as $key => $bucket ) {
			++$bucket['count'];
			set_transient( $key, $bucket, max( 1, (int) $bucket['expires'] - time() ) );
		}
		return true;
	}

	/**
	 * Generate a base64-encoded PNG using bounded dimensions.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function execute( array $input ) {
		if ( ! isset( $input['url'] ) || ! is_string( $input['url'] ) ) {
			return new \WP_Error( 'invalid_url', 'Please provide a valid HTTP or HTTPS URL.', array( 'status' => 400 ) );
		}
		if ( strlen( $input['url'] ) > self::MAX_URL_LENGTH ) {
			return new \WP_Error( 'url_too_long', 'URL cannot exceed 2048 characters.', array( 'status' => 400 ) );
		}
		if ( ! filter_var( $input['url'], FILTER_VALIDATE_URL ) || ! in_array( strtolower( (string) wp_parse_url( $input['url'], PHP_URL_SCHEME ) ), array( 'http', 'https' ), true ) ) {
			return new \WP_Error( 'invalid_url', 'Please provide a valid HTTP or HTTPS URL.', array( 'status' => 400 ) );
		}

		$style = $input['style'] ?? 'plain';
		if ( '' === $style ) {
			$style = 'plain';
		}
		if ( ! is_string( $style ) || ! in_array( strtolower( trim( $style ) ), array( 'plain', 'art' ), true ) ) {
			return new \WP_Error( 'invalid_style', 'Style must be "plain" or "art".', array( 'status' => 400 ) );
		}
		$art_requested = 'art' === strtolower( trim( $style ) );

		$allowed = $this->check_rate_limit();
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		if ( ! class_exists( '\\Endroid\\QrCode\\QrCode' ) ) {
			return new \WP_Error( 'dependency_missing', 'Endroid QR Code library not available.' );
		}

		$size = isset( $input['size'] ) ? absint( $input['size'] ) : 1000;
		$size = max( 100, min( 2000, $size ) );

		$qr_code = new \Endroid\QrCode\QrCode(
			data: $input['url'],
			encoding: new \Endroid\QrCode\Encoding\Encoding( 'UTF-8' ),
			errorCorrectionLevel: \Endroid\QrCode\ErrorCorrectionLevel::High,
			size: $size,
			margin: 40
		);

		// Art needs a photo; without one the request is today's plain/logo request.
		// Art and logo are mutually exclusive: a supplied art image wins and the logo is ignored.
		$art_image = $art_requested && array_key_exists( 'image', $input ) && ! self::logo_is_empty( $input['image'] ) && true !== $input['image'];
		$art_png   = null;
		if ( $art_image ) {
			$image_path = $this->resolve_logo_path( $input['image'] );
			$art_png    = null !== $image_path ? $this->render_art(
				$input['url'],
				$image_path,
				$size,
				self::clamp_number( $input['dot'] ?? null, self::ART_DEFAULT_DOT, 0.2, 0.6 ),
				self::clamp_number( $input['strength'] ?? null, self::ART_DEFAULT_STRENGTH, 0.0, 0.8 )
			) : null;
		}

		// Error correction is always High above, which a <=24% center logo requires.
		$logo_requested = array_key_exists( 'logo', $input ) && ! self::logo_is_empty( $input['logo'] );
		$logo_path      = $logo_requested && ! $art_image ? $this->resolve_logo_path( $input['logo'] ) : null;
		$logo_applied   = false;
		$writer         = new \Endroid\QrCode\Writer\PngWriter();

		if ( null !== $art_png ) {
			$response = array(
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- preserved binary image response contract.
				'image'       => base64_encode( $art_png ),
				'mime_type'   => 'image/png',
				'url'         => $input['url'],
				'size'        => $size,
				'art_applied' => true,
			);
			if ( $logo_requested ) {
				$response['logo_applied'] = false;
			}
			return $response;
		}

		if ( null !== $logo_path ) {
			// Logo codes stay truecolor so the mark and its white backing are not
			// quantized to the writer's default 16-color palette.
			$result       = $writer->write( $qr_code, null, null, array( \Endroid\QrCode\Writer\PngWriter::WRITER_OPTION_NUMBER_OF_COLORS => null ) );
			$logo_applied = $result instanceof \Endroid\QrCode\Writer\Result\GdResult
				&& $this->composite_logo( $result->getImage(), $result->getMatrix(), $logo_path );
		}
		if ( ! $logo_applied ) {
			// Plain output (and any logo fallback) keeps today's exact bytes.
			$result = $writer->write( $qr_code );
		}

		$response = array(
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- preserved binary image response contract.
			'image'     => base64_encode( $result->getString() ),
			'mime_type' => $result->getMimeType(),
			'url'       => $input['url'],
			'size'      => $size,
		);
		if ( $logo_requested ) {
			$response['logo_applied'] = $logo_applied;
		}
		if ( $art_requested ) {
			$response['art_applied'] = false;
		}

		return $response;
	}

	/**
	 * Clamp an optional numeric input, falling back to its default.
	 *
	 * @param mixed $value    Raw input.
	 * @param float $fallback Default when absent or non-numeric.
	 * @param float $min      Lower bound.
	 * @param float $max      Upper bound.
	 */
	private static function clamp_number( $value, float $fallback, float $min, float $max ): float {
		if ( ! is_int( $value ) && ! is_float( $value ) && ! ( is_string( $value ) && is_numeric( $value ) ) ) {
			return $fallback;
		}
		return max( $min, min( $max, (float) $value ) );
	}

	/**
	 * Render a halftone art QR over a photo, verified to decode back to the URL.
	 *
	 * Tries the requested (dot, strength) first, then the stronger retry
	 * ladder. Returns null when the photo cannot load or no attempt decodes
	 * to the exact URL, so the caller renders the plain QR instead.
	 *
	 * @param string $url        URL to encode.
	 * @param string $image_path Validated local photo path.
	 * @param int    $size       Target canvas size in pixels.
	 * @param float  $dot        Data-dot size as a share of the module.
	 * @param float  $strength   Module lean toward its bit color.
	 * @return string|null PNG bytes, or null on failure.
	 */
	private function render_art( string $url, string $image_path, int $size, float $dot, float $strength ): ?string {
		$photo = $this->load_logo_image( $image_path );
		if ( null === $photo ) {
			return null;
		}
		$qr_code = new \Endroid\QrCode\QrCode(
			data: $url,
			encoding: new \Endroid\QrCode\Encoding\Encoding( 'UTF-8' ),
			errorCorrectionLevel: \Endroid\QrCode\ErrorCorrectionLevel::High,
			size: 100,
			margin: 0
		);

		$matrix = ( new \Endroid\QrCode\Bacon\MatrixFactory() )->create( $qr_code );

		$attempts = array( array( $dot, $strength ) );
		foreach ( self::ART_RETRY_LADDER as $step ) {
			if ( ! in_array( $step, $attempts, true ) ) {
				$attempts[] = $step;
			}
		}
		foreach ( $attempts as $attempt ) {
			$png = $this->render_art_png( $matrix, $photo, $size, (float) $attempt[0], (float) $attempt[1] );
			if ( null !== $png && $this->decode_png( $png ) === $url ) {
				return $png;
			}
		}
		return null;
	}

	/**
	 * Decode PNG bytes to their QR text (null when unreadable or no decoder).
	 *
	 * @param string $png PNG bytes.
	 */
	protected function decode_png( string $png ): ?string {
		if ( ! class_exists( '\\Zxing\\QrReader' ) ) {
			return null;
		}
		try {
			$text = ( new \Zxing\QrReader( $png, \Zxing\QrReader::SOURCE_TYPE_BLOB, false ) )->text();
		} catch ( \Throwable $e ) {
			return null;
		}
		return is_string( $text ) ? $text : null;
	}

	/**
	 * Mark finder (with separators), timing, and alignment modules.
	 *
	 * @param int $n Module count per side.
	 * @return bool[] Row-major function-pattern mask.
	 */
	public static function function_pattern_mask( int $n ): array {
		$mask    = array_fill( 0, $n * $n, false );
		$version = intdiv( $n - 17, 4 );
		$centers = array();
		foreach ( self::ALIGNMENT_POSITIONS[ $version ] ?? array() as $ar ) {
			foreach ( self::ALIGNMENT_POSITIONS[ $version ] as $ac ) {
				if ( ( $ar < 8 && $ac < 8 ) || ( $ar < 8 && $ac > $n - 9 ) || ( $ar > $n - 9 && $ac < 8 ) ) {
					continue;
				}
				$centers[] = array( $ar, $ac );
			}
		}
		for ( $r = 0; $r < $n; $r++ ) {
			for ( $c = 0; $c < $n; $c++ ) {
				$func = ( $r < 8 && $c < 8 ) || ( $r < 8 && $c >= $n - 8 ) || ( $r >= $n - 8 && $c < 8 ) || 6 === $r || 6 === $c;
				if ( ! $func ) {
					foreach ( $centers as $center ) {
						if ( abs( $r - $center[0] ) <= 2 && abs( $c - $center[1] ) <= 2 ) {
							$func = true;
							break;
						}
					}
				}
				$mask[ $r * $n + $c ] = $func;
			}
		}
		return $mask;
	}

	/**
	 * Push a color toward dark (bit 1) or light (bit 0) while keeping its hue.
	 *
	 * @param int   $r   Red.
	 * @param int   $g   Green.
	 * @param int   $b   Blue.
	 * @param int   $bit Module bit.
	 * @param float $k   Lean amount (0-1).
	 * @return int[] RGB.
	 */
	private static function art_tone( int $r, int $g, int $b, int $bit, float $k ): array {
		$lum    = max( 1, 0.299 * $r + 0.587 * $g + 0.114 * $b );
		$target = $bit ? min( $lum, 60 ) : max( $lum, 205 );
		$t      = $lum + ( $target - $lum ) * $k;
		$f      = $t / $lum;
		if ( ! $bit && $f > 1 ) {
			// Lighten by blending toward white instead of scaling (avoids clipping hue).
			$a = ( $t - $lum ) / max( 1, 255 - $lum );
			return array( (int) ( $r + ( 255 - $r ) * $a ), (int) ( $g + ( 255 - $g ) * $a ), (int) ( $b + ( 255 - $b ) * $a ) );
		}
		return array( (int) min( 255, $r * $f ), (int) min( 255, $g * $f ), (int) min( 255, $b * $f ) );
	}

	/**
	 * Re-tone one pixel span of the canvas in place.
	 *
	 * @param \GdImage $canvas Canvas.
	 * @param int      $x0     First x.
	 * @param int      $x1     Last x (exclusive).
	 * @param int      $y      Row.
	 * @param int      $bit    Module bit.
	 * @param float    $k      Lean amount.
	 */
	private static function art_tone_span( \GdImage $canvas, int $x0, int $x1, int $y, int $bit, float $k ): void {
		for ( $x = $x0; $x < $x1; $x++ ) {
			$p   = imagecolorat( $canvas, $x, $y );
			$col = self::art_tone( ( $p >> 16 ) & 255, ( $p >> 8 ) & 255, $p & 255, $bit, $k );
			imagesetpixel( $canvas, $x, $y, ( $col[0] << 16 ) | ( $col[1] << 8 ) | $col[2] );
		}
	}

	/**
	 * Render one halftone art attempt (port of the #2233 prototype).
	 *
	 * @param \Endroid\QrCode\Matrix\MatrixInterface $matrix   Margin-free QR matrix.
	 * @param \GdImage                                $photo    Source photo.
	 * @param int                                     $size     Target canvas size.
	 * @param float                                   $dot      Data-dot size share.
	 * @param float                                   $strength Module lean.
	 * @return string|null PNG bytes.
	 */
	private function render_art_png( \Endroid\QrCode\Matrix\MatrixInterface $matrix, \GdImage $photo, int $size, float $dot, float $strength ): ?string {
		$n     = $matrix->getBlockCount();
		$quiet = self::ART_QUIET_MODULES;
		$m     = (int) ceil( $size / ( $n + 2 * $quiet ) );
		$w     = $m * ( $n + 2 * $quiet );

		// Background photo, center-cropped square (white under any transparency).
		$sw     = imagesx( $photo );
		$sh     = imagesy( $photo );
		$s      = min( $sw, $sh );
		$canvas = imagecreatetruecolor( max( 1, $w ), max( 1, $w ) );
		imagefilledrectangle( $canvas, 0, 0, $w - 1, $w - 1, 0xFFFFFF );
		imagecopyresampled( $canvas, $photo, 0, 0, (int) ( ( $sw - $s ) / 2 ), (int) ( ( $sh - $s ) / 2 ), $w, $w, $s, $s );
		imagealphablending( $canvas, false );

		// Quiet zone: lighten the border heavily so scanners find the edges.
		$inner_lo = $quiet * $m;
		$inner_hi = $w - $quiet * $m;
		for ( $y = 0; $y < $w; $y++ ) {
			if ( $y >= $inner_lo && $y < $inner_hi ) {
				self::art_tone_span( $canvas, 0, $inner_lo, $y, 0, 0.9 );
				self::art_tone_span( $canvas, $inner_hi, $w, $y, 0, 0.9 );
			} else {
				self::art_tone_span( $canvas, 0, $w, $y, 0, 0.9 );
			}
		}

		$mask     = self::function_pattern_mask( $n );
		$diameter = max( 2, (int) round( $m * $dot ) );
		$half     = (int) ( $m / 2 );
		for ( $r = 0; $r < $n; $r++ ) {
			for ( $c = 0; $c < $n; $c++ ) {
				$bit = $matrix->getBlockValue( $r, $c ) ? 1 : 0;
				$x0  = ( $c + $quiet ) * $m;
				$y0  = ( $r + $quiet ) * $m;

				// Module average color, sampled every other pixel.
				$tr    = 0;
				$tg    = 0;
				$tb    = 0;
				$count = 0;
				for ( $y = $y0; $y < $y0 + $m; $y += 2 ) {
					for ( $x = $x0; $x < $x0 + $m; $x += 2 ) {
						$p   = imagecolorat( $canvas, $x, $y );
						$tr += ( $p >> 16 ) & 255;
						$tg += ( $p >> 8 ) & 255;
						$tb += $p & 255;
						++$count;
					}
				}
				$base = self::art_tone( intdiv( $tr, $count ), intdiv( $tg, $count ), intdiv( $tb, $count ), $bit, 1.0 );

				if ( $mask[ $r * $n + $c ] ) {
					// Solid, high-contrast module in the image's own hue.
					$col = $bit ? array( (int) ( $base[0] * 0.55 ), (int) ( $base[1] * 0.55 ), (int) ( $base[2] * 0.55 ) ) : $base;
					imagefilledrectangle( $canvas, $x0, $y0, $x0 + $m - 1, $y0 + $m - 1, ( $col[0] << 16 ) | ( $col[1] << 8 ) | $col[2] );
					continue;
				}

				// Lean the whole module gently toward its bit, then stamp a strong center dot.
				for ( $y = $y0; $y < $y0 + $m; $y++ ) {
					self::art_tone_span( $canvas, $x0, $x0 + $m, $y, $bit, $strength );
				}
				$col = $bit ? array( (int) ( $base[0] * 0.5 ), (int) ( $base[1] * 0.5 ), (int) ( $base[2] * 0.5 ) ) : $base;
				imagefilledellipse( $canvas, $x0 + $half, $y0 + $half, $diameter, $diameter, ( $col[0] << 16 ) | ( $col[1] << 8 ) | $col[2] );
			}
		}

		ob_start();
		$ok  = imagepng( $canvas );
		$png = (string) ob_get_clean();
		return $ok && '' !== $png ? $png : null;
	}

	/**
	 * Whether a logo input means "no logo" (absent, null, false, or blank).
	 *
	 * @param mixed $logo Logo input.
	 */
	private static function logo_is_empty( $logo ): bool {
		return null === $logo || false === $logo || 0 === $logo || ( is_string( $logo ) && '' === trim( $logo ) );
	}

	/**
	 * Resolve a logo input to a validated local image path.
	 *
	 * Never fetches remote content: attachment IDs resolve through the media
	 * library, URLs only when they point at a local uploads file on an
	 * allow-listed network host.
	 *
	 * @param mixed $logo Attachment ID, URL, or true/"default".
	 * @return string|null Readable local image path, or null when unresolvable.
	 */
	public function resolve_logo_path( $logo ): ?string {
		if ( true === $logo || ( is_string( $logo ) && 'default' === strtolower( trim( $logo ) ) ) ) {
			$default = self::default_logo_path();
			return null === $default ? null : $this->validated_image_path( $default );
		}
		if ( is_int( $logo ) || ( is_string( $logo ) && ctype_digit( trim( $logo ) ) ) ) {
			return $this->attachment_logo_path( (int) $logo );
		}
		if ( is_string( $logo ) ) {
			return $this->url_logo_path( trim( $logo ) );
		}
		return null;
	}

	/**
	 * Absolute path of the network's canonical brand logo (dark ink), or null.
	 *
	 * Resolves through the BrandTokens `logo_path` source so the wordmark is
	 * declared in one place. Null (asset missing) yields the plain QR code.
	 */
	public static function default_logo_path(): ?string {
		if ( ! function_exists( 'ExtraChillNetwork\\OgCards\\brand_logo_path' ) ) {
			require_once dirname( __DIR__ ) . '/og-cards/brand-tokens.php';
		}
		return \ExtraChillNetwork\OgCards\brand_logo_path();
	}

	/**
	 * Resolve a media attachment ID on the current site.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	private function attachment_logo_path( int $attachment_id ): ?string {
		if ( $attachment_id <= 0 || ! function_exists( 'get_attached_file' ) || ! function_exists( 'wp_attachment_is_image' ) ) {
			return null;
		}
		if ( ! wp_attachment_is_image( $attachment_id ) ) {
			return null;
		}
		$file = get_attached_file( $attachment_id );
		return is_string( $file ) ? $this->validated_image_path( $file ) : null;
	}

	/**
	 * Resolve a URL to a local uploads file when its host is allow-listed.
	 *
	 * @param string $url Logo URL.
	 */
	private function url_logo_path( string $url ): ?string {
		if ( strlen( $url ) > self::MAX_URL_LENGTH || ! filter_var( $url, FILTER_VALIDATE_URL ) ) {
			return null;
		}
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		$host   = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || ! in_array( $host, $this->logo_allowed_hosts(), true ) ) {
			return null;
		}

		if ( function_exists( 'attachment_url_to_postid' ) ) {
			$attachment_id = (int) attachment_url_to_postid( $url );
			if ( $attachment_id > 0 ) {
				$path = $this->attachment_logo_path( $attachment_id );
				if ( null !== $path ) {
					return $path;
				}
			}
		}

		$path = rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		foreach ( $this->uploads_roots() as $url_prefix => $directory ) {
			if ( '' === $url_prefix || ! str_starts_with( $path, $url_prefix . '/' ) ) {
				continue;
			}
			$root      = realpath( $directory );
			$candidate = realpath( $directory . substr( $path, strlen( $url_prefix ) ) );
			if ( false !== $root && false !== $candidate && str_starts_with( $candidate, $root . DIRECTORY_SEPARATOR ) ) {
				return $this->validated_image_path( $candidate );
			}
		}
		return null;
	}

	/**
	 * Hosts whose uploads URLs may name a logo: this site and every network site.
	 *
	 * @return string[]
	 */
	private function logo_allowed_hosts(): array {
		$urls = array( home_url(), content_url() );
		if ( function_exists( 'wp_upload_dir' ) ) {
			$uploads = wp_upload_dir( null, false );
			$urls[]  = $uploads['baseurl'];
		}

		$hosts = array();
		foreach ( $urls as $url ) {
			$hosts[] = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		}
		if ( function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'get_sites' ) ) {
			foreach ( get_sites(
				array(
					'number'  => 500,
					'deleted' => 0,
				)
			) as $site ) {
				$hosts[] = strtolower( (string) $site->domain );
			}
		}

		if ( function_exists( 'apply_filters' ) ) {
			/**
			 * Filter hosts whose local uploads URLs may be used as a QR center logo.
			 *
			 * @param string[] $hosts Lower-case host names.
			 */
			$hosts = (array) apply_filters( 'extrachill_network_qr_logo_hosts', $hosts );
		}

		return array_values( array_filter( array_unique( array_map( 'strval', $hosts ) ) ) );
	}

	/**
	 * Map uploads URL path prefixes to local directories (network sites share one filesystem).
	 *
	 * @return array<string, string> URL path prefix => directory.
	 */
	private function uploads_roots(): array {
		$roots = array();
		if ( function_exists( 'wp_upload_dir' ) ) {
			$uploads = wp_upload_dir( null, false );
			if ( ! empty( $uploads['baseurl'] ) && ! empty( $uploads['basedir'] ) ) {
				$roots[ untrailingslashit( (string) wp_parse_url( (string) $uploads['baseurl'], PHP_URL_PATH ) ) ] = untrailingslashit( (string) $uploads['basedir'] );
			}
		}
		if ( function_exists( 'content_url' ) && defined( 'WP_CONTENT_DIR' ) ) {
			$roots[ untrailingslashit( (string) wp_parse_url( content_url( 'uploads' ), PHP_URL_PATH ) ) ] = untrailingslashit( WP_CONTENT_DIR ) . '/uploads';
		}
		return $roots;
	}

	/**
	 * Accept only small, readable raster images GD can decode.
	 *
	 * @param string $path Candidate file path.
	 */
	private function validated_image_path( string $path ): ?string {
		if ( '' === $path || ! is_file( $path ) || ! is_readable( $path ) ) {
			return null;
		}
		$bytes = filesize( $path );
		if ( false === $bytes || 0 === $bytes || $bytes > self::LOGO_MAX_BYTES ) {
			return null;
		}
		$allowed = array( 'image/png', 'image/jpeg', 'image/gif', 'image/webp' );
		// Sniff first so getimagesize() never warns on truncated or non-image files.
		if ( function_exists( 'mime_content_type' ) && ! in_array( mime_content_type( $path ), $allowed, true ) ) {
			return null;
		}
		$info = function_exists( 'wp_getimagesize' ) ? wp_getimagesize( $path ) : getimagesize( $path );
		if ( false === $info || $info[0] < 1 || $info[1] < 1 || $info[0] > self::LOGO_MAX_DIMENSION || $info[1] > self::LOGO_MAX_DIMENSION ) {
			return null;
		}
		return in_array( $info['mime'] ?? '', $allowed, true ) ? $path : null;
	}

	/**
	 * Load a validated logo file into GD.
	 *
	 * @param string $path Validated image path.
	 */
	private function load_logo_image( string $path ): ?\GdImage {
		$info  = getimagesize( $path );
		$image = false;
		switch ( $info['mime'] ?? '' ) {
			case 'image/png':
				$image = imagecreatefrompng( $path );
				break;
			case 'image/jpeg':
				$image = imagecreatefromjpeg( $path );
				break;
			case 'image/gif':
				$image = imagecreatefromgif( $path );
				break;
			case 'image/webp':
				$image = function_exists( 'imagecreatefromwebp' ) ? imagecreatefromwebp( $path ) : false;
				break;
		}
		return $image instanceof \GdImage ? $image : null;
	}

	/**
	 * Composite the logo centered on a white rounded square inside the code area.
	 *
	 * The backing square is at most LOGO_BOX_RATIO of the code width, so the
	 * quiet zone and finder patterns stay intact.
	 *
	 * @param \GdImage                                $qr        Rendered QR image (modified in place).
	 * @param \Endroid\QrCode\Matrix\MatrixInterface $matrix    QR matrix geometry.
	 * @param string                                  $logo_path Validated logo path.
	 * @return bool Whether the logo was applied.
	 */
	private function composite_logo( \GdImage $qr, \Endroid\QrCode\Matrix\MatrixInterface $matrix, string $logo_path ): bool {
		$inner = $matrix->getInnerSize();
		$box   = (int) floor( $inner * self::LOGO_BOX_RATIO );
		if ( $box < 10 ) {
			return false;
		}
		$logo = $this->load_logo_image( $logo_path );
		if ( null === $logo ) {
			return false;
		}

		$left   = $matrix->getMarginLeft() + intdiv( $inner - $box, 2 );
		$top    = $left;
		$radius = max( 2, (int) round( $box * 0.18 ) );
		$white  = (int) imagecolorallocatealpha( $qr, 255, 255, 255, 0 );

		imagealphablending( $qr, true );
		$right  = $left + $box - 1;
		$bottom = $top + $box - 1;
		imagefilledrectangle( $qr, $left + $radius, $top, $right - $radius, $bottom, $white );
		imagefilledrectangle( $qr, $left, $top + $radius, $right, $bottom - $radius, $white );
		foreach ( array( array( $left + $radius, $top + $radius ), array( $right - $radius, $top + $radius ), array( $left + $radius, $bottom - $radius ), array( $right - $radius, $bottom - $radius ) ) as $corner ) {
			imagefilledellipse( $qr, $corner[0], $corner[1], $radius * 2, $radius * 2, $white );
		}

		// Fit the logo inside the backing with ~12% padding, preserving aspect ratio.
		$padding  = max( 1, (int) round( $box * 0.12 ) );
		$space    = $box - 2 * $padding;
		$source_w = imagesx( $logo );
		$source_h = imagesy( $logo );
		$scale    = min( $space / $source_w, $space / $source_h );
		$target_w = max( 1, (int) round( $source_w * $scale ) );
		$target_h = max( 1, (int) round( $source_h * $scale ) );

		imagecopyresampled(
			$qr,
			$logo,
			$left + intdiv( $box - $target_w, 2 ),
			$top + intdiv( $box - $target_h, 2 ),
			0,
			0,
			$target_w,
			$target_h,
			$source_w,
			$source_h
		);

		return true;
	}
}
