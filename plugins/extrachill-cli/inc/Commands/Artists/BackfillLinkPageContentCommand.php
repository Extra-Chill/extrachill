<?php
/**
 * Artist Link Page content migration.
 *
 * @package ExtraChill\CLI
 */

namespace ExtraChill\CLI\Commands\Artists;

use WP_CLI;

/** Materialize legacy owner fallbacks without replacing existing page content. */
class BackfillLinkPageContentCommand {

	/**
	 * Copy artist titles, bios and profile images into empty Link Page fields.
	 *
	 * ## OPTIONS
	 *
	 * [--apply]
	 * : Write the changes. Without this flag the command only reports candidates.
	 *
	 * ## EXAMPLES
	 *
	 *     wp extrachill artists backfill-link-page-content
	 *     wp extrachill artists backfill-link-page-content --apply
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Command options.
	 */
	public function __invoke( $args, $assoc_args ) {
		unset( $args );
		if ( ! function_exists( 'ec_artist_backfill_link_page_content' ) ) {
			WP_CLI::error( 'ExtraChill Artist Platform is not active.' );
			return;
		}
		$apply  = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'apply', false );
		$offset = 0;
		$count  = 0;
		$errors = 0;
		do {
			$result = ec_artist_backfill_link_page_content( $apply, $offset );
			if ( is_wp_error( $result ) ) {
				WP_CLI::error( $result->get_error_message() );
				return;
			}
			foreach ( $result['changes'] as $page => $fields ) {
				WP_CLI::log( sprintf( 'Link Page %d: %s', $page, implode( ', ', $fields ) ) );
				++$count;
			}
			foreach ( $result['errors'] as $page => $message ) {
				WP_CLI::warning( sprintf( 'Link Page %d: %s', $page, $message ) );
				++$errors;
			}
			$offset = $result['next_offset'];
		} while ( null !== $offset );
		WP_CLI::log( sprintf( '%s: %d Link Page(s).', $apply ? 'Updated' : 'Dry run, would update', $count ) );
		if ( $errors ) {
			WP_CLI::error( sprintf( '%d Link Page(s) could not be processed.', $errors ) );
		}
	}
}
