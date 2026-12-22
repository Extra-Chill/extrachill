<?php
/** Data Machine Events' Instagram username contract, for pure-PHP tests. */

namespace DataMachineEvents\Core;

if ( ! class_exists( InstagramHandle::class ) ) {
	class InstagramHandle {
		public static function normalize( mixed $value ): string|\WP_Error {
			$value = is_string( $value ) ? strtolower( trim( $value ) ) : ' ';
			$value = rtrim( preg_replace( '~^(?:https?://)?(?:www\.)?instagram\.com/~i', '', $value ), '/' );
			$value = preg_replace( '/^@/', '', $value );
			return '' === $value || preg_match( '/^[a-z0-9._]{1,30}$/D', $value ) ? $value : new \WP_Error( 'instagram_invalid', 'Invalid handle.' );
		}

		public static function read( int $term_id, string $taxonomy ): string {
			return '';
		}
	}
}
