<?php
/**
 * Block metadata directory resolution.
 *
 * Blocks register from build/blocks/, the compiled output of `npm run build`.
 * src/blocks/ block.json files reference compiled assets (view.js,
 * style-index.css) that only exist in build/, so registering from src/
 * produces script handles without a src and ships no JS or CSS. That fallback
 * is only useful in a development checkout; in production a missing build/
 * is a broken package and must be loud, not silently degraded
 * (Extra-Chill/extrachill#2038).
 *
 * @package ExtraChillContentBlocks
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Resolve the component-relative directory to register blocks from.
 *
 * @param string $plugin_dir       Absolute plugin directory (no trailing slash).
 * @param string $environment_type WordPress environment type.
 * @return string|null 'build/blocks', 'src/blocks', or null when blocks must
 *                     not register (production without build output).
 */
function extrachill_content_blocks_resolve_blocks_dir( $plugin_dir, $environment_type ) {
	if ( is_dir( $plugin_dir . '/build/blocks' ) ) {
		return 'build/blocks';
	}

	/**
	 * Whether to register blocks from src/blocks when build/blocks is missing.
	 *
	 * Defaults to true everywhere except production.
	 *
	 * @param bool   $allow            Whether the src/blocks fallback is allowed.
	 * @param string $environment_type WordPress environment type.
	 */
	$allow_src = apply_filters(
		'extrachill_content_blocks_allow_src_fallback',
		'production' !== $environment_type,
		$environment_type
	);

	return $allow_src ? 'src/blocks' : null;
}

/**
 * Directory holding the block business-logic PHP (index.php files).
 *
 * The logic files are plain PHP copied verbatim into build/, so the src/
 * copy is equivalent and keeps REST routes and abilities working even when
 * frontend assets are missing.
 *
 * @param string $plugin_dir Absolute plugin directory (no trailing slash).
 * @return string Component-relative directory.
 */
function extrachill_content_blocks_logic_dir( $plugin_dir ) {
	return is_dir( $plugin_dir . '/build/blocks' ) ? 'build/blocks' : 'src/blocks';
}

/**
 * Message reported when production has no build output.
 *
 * @return string
 */
function extrachill_content_blocks_missing_build_message() {
	return 'Extra Chill Content Blocks: build/blocks is missing from this package. Blocks were not registered because src/blocks has no compiled view scripts or styles. Redeploy a package built with `npm run build`.';
}

/**
 * Report a missing build in production: error log plus an admin notice.
 */
function extrachill_content_blocks_report_missing_build() {
	static $reported = false;
	if ( $reported ) {
		return;
	}
	$reported = true;

	// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Production packaging failure must reach the server log.
	error_log( extrachill_content_blocks_missing_build_message() );

	add_action(
		'admin_notices',
		static function () {
			if ( ! current_user_can( 'activate_plugins' ) ) {
				return;
			}
			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html( extrachill_content_blocks_missing_build_message() )
			);
		}
	);
}
