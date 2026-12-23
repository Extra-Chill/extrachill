<?php
/**
 * Standalone smoke: Artist Platform refuses a Link Pages runtime it cannot use.
 *
 * The managed suite always has a working runtime, and adapters register once
 * per process, so these cases run in their own process without WordPress.
 *
 * @package ExtraChillArtistPlatform
 */

// phpcs:ignoreFile -- standalone CLI smoke; no WordPress runtime.

require_once dirname( __DIR__ ) . '/support/standalone-wordpress.php';
require_once dirname( __DIR__, 2 ) . '/extrachill-artist-platform.php';

/** The runtime answers Artist Platform reads, set per case. */
final class EC_Refused_Link_Pages_Runtime {
	public static $valid      = true;
	public static bool $ready = true;
	public static int $blog   = 4;

	/** Boot and activate against the current runtime; both must refuse it. */
	public static function assert_refused( string $case, string $code, string $message ): void {
		EC_Standalone_WordPress::$hooks['admin_notices'] = array();

		$booted = extrachill_artist_platform_boot_link_pages_runtime();
		EC_Standalone_WordPress::expect( is_wp_error( $booted ) && $code === $booted->get_error_code(), "$case: boot reports $code." );
		EC_Standalone_WordPress::expect( EC_Standalone_WordPress::hooked( 'admin_notices', 'extrachill_artist_platform_link_pages_runtime_notice' ), "$case: administrators see a notice." );
		ob_start();
		extrachill_artist_platform_link_pages_runtime_notice();
		EC_Standalone_WordPress::expect( str_contains( (string) ob_get_clean(), $message ), "$case: the notice explains the problem." );

		$refusal = '';
		try {
			( EC_Standalone_WordPress::$activation['extrachill-artist-platform'] )();
		} catch ( RuntimeException $exception ) {
			$refusal = $exception->getMessage();
		}
		EC_Standalone_WordPress::expect( str_contains( $refusal, $message ), "$case: activation stops with the reason, got '$refusal'." );
		EC_Standalone_WordPress::expect( ! class_exists( 'ExtraChillArtistPlatform\\Artist_Link_Pages', false ), "$case: no adapter is loaded." );
	}
}

EC_Refused_Link_Pages_Runtime::assert_refused( 'missing runtime', 'extrachill_link_pages_runtime_missing', 'requires the Extra Chill Link Pages plugin' );
EC_Standalone_WordPress::expect( ! function_exists( 'ec_get_link_page_owner' ) && ! function_exists( 'ec_save_link_page' ), 'Artist Platform declares no generic Link Pages API of its own.' );
// Never '' (WP_Query reads that as 'post') and never the retired artist_link_page.
EC_Standalone_WordPress::expect( 'ec_link_page_missing' === extrachill_artist_platform_link_page_post_type(), 'Without the runtime the post type matches no post.' );

// Declared only now: the missing case above needs a process without them.
require_once dirname( __DIR__ ) . '/support/standalone-unusable-link-pages.php';

EC_Refused_Link_Pages_Runtime::$valid = new WP_Error( 'ec_link_pages_runtime_incompatible', 'The Link Pages runtime uses an incompatible function contract.' );
EC_Refused_Link_Pages_Runtime::assert_refused( 'invalid runtime', 'extrachill_link_pages_runtime_incompatible', 'incompatible function contract' );

EC_Refused_Link_Pages_Runtime::$valid = true;
EC_Refused_Link_Pages_Runtime::$ready = false;
EC_Refused_Link_Pages_Runtime::assert_refused( 'runtime not ready', 'extrachill_link_pages_runtime_incomplete', 'reported that it is not ready' );

EC_Refused_Link_Pages_Runtime::$ready = true;
EC_Refused_Link_Pages_Runtime::$blog  = 0;
EC_Refused_Link_Pages_Runtime::assert_refused( 'no storage site', 'extrachill_link_pages_storage_unavailable', 'storage blog is unavailable' );

echo "Link Pages runtime refusal smoke passed.\n";
