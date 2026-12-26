<?php
/** Site-owned recap photos. Safety approval is required: composition cannot be inferred from dimensions. */
namespace ExtraChillEvents\Templates;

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
		return ec_blog_roundup_photo( $ref, $location, $used );
	}
}
