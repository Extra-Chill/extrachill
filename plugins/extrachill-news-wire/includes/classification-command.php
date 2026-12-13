<?php
/**
 * Festival Wire classification maintenance command.
 *
 * @package ExtraChillNewsWire
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Festival Wire classification maintenance. */
class EC_News_Wire_Classification_Command {
	/**
	 * Audit classifications. Mutations require --apply.
	 *
	 * ## OPTIONS
	 *
	 * [--apply]
	 * : Reassign or detach reported Festival Wire terms. Default is dry-run.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 */
	public function audit( $args, $assoc_args ) {
		$apply    = isset( $assoc_args['apply'] );
		$findings = ec_news_wire_audit_classifications( $apply );

		if ( empty( $findings ) ) {
			WP_CLI::success( 'No malformed Festival Wire classifications found.' );
			return;
		}

		WP_CLI\Utils\format_items( 'table', $findings, array( 'taxonomy', 'term_id', 'name', 'action', 'target', 'posts', 'reason', 'result' ) );
		$partial = array_filter(
			$findings,
			function ( $finding ) {
				return 0 === strpos( $finding['result'], 'partial' );
			}
		);
		if ( ! empty( $partial ) ) {
			WP_CLI::error( sprintf( '%s with partial failures in %d of %d finding(s).', $apply ? 'Completed' : 'Audit incomplete', count( $partial ), count( $findings ) ) );
		}
		WP_CLI::success( sprintf( '%s %d classification finding(s).', $apply ? 'Processed' : 'Dry-run found', count( $findings ) ) );
	}

	/**
	 * Find Wire posts whose festival term disagrees with the festival the story names.
	 *
	 * Typical cause: a flow pre-selects its subreddit's festival (r/hulaween =>
	 * Hulaween) for a story about another festival. Only existing terms are used.
	 *
	 * ## OPTIONS
	 *
	 * [--apply]
	 * : Reassign reported posts to the story festival. Default is dry-run.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp extrachill-news-wire classifications festivals
	 *     wp extrachill-news-wire classifications festivals --apply
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 */
	public function festivals( $args, $assoc_args ) {
		$apply    = isset( $assoc_args['apply'] );
		$findings = ec_news_wire_audit_festival_assignments( $apply );

		if ( empty( $findings ) ) {
			WP_CLI::success( 'No Festival Wire posts with mismatched festival terms found.' );
			return;
		}

		WP_CLI\Utils\format_items( $assoc_args['format'] ?? 'table', $findings, array( 'post_id', 'title', 'current', 'target', 'reason', 'result' ) );
		$partial = array_filter(
			$findings,
			function ( $finding ) {
				return 0 === strpos( $finding['result'], 'partial' );
			}
		);
		if ( ! empty( $partial ) ) {
			WP_CLI::error( sprintf( 'Partial failures in %d of %d finding(s).', count( $partial ), count( $findings ) ) );
		}
		WP_CLI::success( sprintf( '%s %d festival mismatch(es).', $apply ? 'Repaired' : 'Dry-run found', count( $findings ) ) );
	}
}

WP_CLI::add_command( 'extrachill-news-wire classifications', 'EC_News_Wire_Classification_Command' );
