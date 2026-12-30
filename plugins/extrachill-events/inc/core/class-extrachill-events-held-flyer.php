<?php
/**
 * Process-local bridge for confirmed guest flyer uploads.
 *
 * @package ExtraChillEvents
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Bridge verified, held bytes to the ability without trusting request file paths. */
final class Extrachill_Events_Held_Flyer {
	/** Path of the process-local temporary file during confirmed execution. */
	private static string $path = '';

	/** Whether the file is the exact one just restored from a consumed hold. */
	public static function is_restored( string $path ): bool {
		return '' !== self::$path && self::$path === $path;
	}

	/** Restore the optional flyer only for the synchronous ability call. */
	public static function execute( WP_Ability $ability, array $input, ?array $flyer ) {
		if ( null === $flyer ) {
			return $ability->execute( $input );
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Restore binary bytes from the private text record.
		$bytes = base64_decode( $flyer['bytes'], true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions -- Process-local temporary file, automatically removed on close.
		$file = tmpfile();
		if ( false === $file ) {
			return new WP_Error( 'submission_flyer_unavailable', __( 'Could not restore your flyer. Please request a new link.', 'extrachill-events' ) );
		}
		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Anonymous temporary file is closed/deleted below.
			if ( false === $bytes || fwrite( $file, $bytes ) !== strlen( $bytes ) ) {
				return new WP_Error( 'submission_flyer_unavailable', __( 'Could not restore your flyer. Please request a new link.', 'extrachill-events' ) );
			}
			$path = stream_get_meta_data( $file )['uri'] ?? '';
			if ( '' === $path ) {
				return new WP_Error( 'submission_flyer_unavailable', __( 'Could not restore your flyer. Please request a new link.', 'extrachill-events' ) );
			}
			self::$path     = $path;
			$input['flyer'] = array(
				'tmp_name' => self::$path,
				'name'     => $flyer['name'],
				'type'     => $flyer['type'],
				'size'     => strlen( $bytes ),
				'error'    => UPLOAD_ERR_OK,
			);
			return $ability->execute( $input );
		} finally {
			self::$path = '';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Releases and deletes the anonymous temporary file.
			fclose( $file );
		}
	}
}
