<?php
/**
 * Lightweight Link Pages storage helpers.
 *
 * @package ExtraChillLinkPages
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'extrachill_link_pages_sample_background' ) ) {
	/** Sample a background attachment or a safe remote URL, with a storage-site cache. */
	function extrachill_link_pages_sample_background( int $id, string $url ): ?array {
		$site = function_exists( 'ec_get_link_page_storage_blog_id' ) ? (int) ec_get_link_page_storage_blog_id() : (int) ec_get_blog_id( 'link_pages' );
		$sample_background = static function () use ( $id, $url ) {
			if ( ! $id && ! $url ) {
				return null;
			}
			$file   = $id ? get_attached_file( $id ) : false;
			$key    = 'ec_preview_average_' . md5( $id . '|' . $url . '|' . ( $file && is_file( $file ) ? filemtime( $file ) : '' ) );
			$cached = get_transient( $key );
			if ( false !== $cached ) {
				return $cached['color'];
			}
			$bytes = false;
			if ( $file && is_readable( $file ) ) {
				$bytes = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local attachment file, not a URL.
			} elseif ( $url ) {
				$response = wp_safe_remote_get(
					$url,
					array(
						'timeout'             => 5,
						'limit_response_size' => 10 * 1024 * 1024,
					)
				);
				if ( ! is_wp_error( $response ) && 200 === wp_remote_retrieve_response_code( $response ) ) {
					$bytes = wp_remote_retrieve_body( $response );
				}
			}
			$color = null;
			if ( $bytes && function_exists( 'imagecreatefromstring' ) ) {
				$image = getimagesizefromstring( $bytes ) ? imagecreatefromstring( $bytes ) : false;
				if ( $image ) {
					$sample = imagecreatetruecolor( 1, 1 );
					imagecopyresampled( $sample, $image, 0, 0, 0, 0, 1, 1, imagesx( $image ), imagesy( $image ) );
					$rgb   = imagecolorat( $sample, 0, 0 );
					$color = array( ( $rgb >> 16 ) & 255, ( $rgb >> 8 ) & 255, $rgb & 255, 1.0 );
					unset( $sample );
					unset( $image );
				}
			} elseif ( $bytes && class_exists( 'Imagick' ) ) {
				$image = new Imagick();
				try {
					$image->readImageBlob( $bytes );
					$image->setIteratorIndex( 0 );
					$image->scaleImage( 1, 1 );
					$rgb   = $image->getImagePixelColor( 0, 0 )->getColor();
					$color = array( $rgb['r'], $rgb['g'], $rgb['b'], 1.0 );
				} catch ( Exception $exception ) {
					$color = null;
				} finally {
					$image->clear();
				}
			}
			set_transient( $key, array( 'color' => $color ), $color ? 86400 : 300 );
			return $color;
		};

		return ec_with_blog( $site, $sample_background );
	}
}
// CI probe.
