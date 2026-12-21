<?php
/** Site-owned recap photos. Safety approval is required: composition cannot be inferred from dimensions. */
namespace ExtraChillEvents\Templates;

$ec_roundup_plugin_dir = defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : dirname( __DIR__, 3 );
if ( ! function_exists( 'ec_blog_roundup_photo' ) && is_readable( $ec_roundup_plugin_dir . '/extrachill-blog/contract.php' ) ) {
	require_once $ec_roundup_plugin_dir . '/extrachill-blog/contract.php';
}

class RoundupPhotos {
	public static function credit( string $content, array $meta, string $author ): array {
		return ec_blog_roundup_photo_credit_for_content( $content, $meta, $author );
	}

	public static function select( $background, int $index, string $location, array $used ): array {
		if ( empty( $background ) ) {
			return array();
		}
		$refs = is_array( $background ) ? $background : explode( ',', (string) $background );
		$ref  = $refs[ $index ] ?? ( count( $refs ) === 1 ? $refs[0] : '' );
		if ( '' === $ref ) {
			return array();
		}
		return function_exists( 'ec_blog_roundup_photo' ) ? ec_blog_roundup_photo( $ref, $location, $used ) : array();
	}
}
