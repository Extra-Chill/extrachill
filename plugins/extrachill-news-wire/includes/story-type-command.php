<?php
/**
 * Festival Wire story-type audit command.
 *
 * @package ExtraChillNewsWire
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Festival Wire story-type audit. */
class EC_News_Wire_Story_Type_Command {
	/**
	 * Classify existing Festival Wire posts by story type. Report only by
	 * default; nothing is deleted, unpublished, or noindexed.
	 *
	 * ## OPTIONS
	 *
	 * [--store]
	 * : Write the computed story type to post meta. Default is dry-run.
	 *
	 * [--limit=<limit>]
	 * : Maximum posts to scan. Default 0 (all).
	 *
	 * [--status=<status>]
	 * : Post status to scan. Default publish.
	 *
	 * [--type=<type>]
	 * : Only list rows of this story type (e.g. chatter).
	 *
	 * [--format=<format>]
	 * : table, csv, json, or summary. Default summary.
	 *
	 * ## EXAMPLES
	 *
	 *     wp extrachill-news-wire story-types audit --url=wire.extrachill.com
	 *     wp extrachill-news-wire story-types audit --type=chatter --format=csv --url=wire.extrachill.com
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 */
	public function audit( $args, $assoc_args ) {
		$store  = isset( $assoc_args['store'] );
		$format = $assoc_args['format'] ?? 'summary';
		$type   = $assoc_args['type'] ?? '';
		$report = ec_news_wire_audit_story_types(
			array(
				'store'  => $store,
				'limit'  => (int) ( $assoc_args['limit'] ?? 0 ),
				'status' => $assoc_args['status'] ?? 'publish',
			)
		);

		$rows = $report['rows'];
		if ( '' !== $type ) {
			$rows = array_values(
				array_filter(
					$rows,
					function ( $row ) use ( $type ) {
						return $row['story_type'] === $type;
					}
				)
			);
		}

		if ( 'summary' !== $format ) {
			WP_CLI\Utils\format_items( $format, $rows, array( 'post_id', 'title', 'story_type', 'stored_type', 'publishable', 'reason', 'action' ) );
		}

		$summary = array();
		foreach ( $report['counts'] as $story_type => $count ) {
			$summary[] = array(
				'story_type' => $story_type,
				'posts'      => $count,
			);
		}
		if ( 'json' !== $format && 'csv' !== $format ) {
			WP_CLI\Utils\format_items( 'table', $summary, array( 'story_type', 'posts' ) );
		}

		$failed = count(
			array_filter(
				$report['rows'],
				function ( $row ) {
					return 'store failed' === $row['action'];
				}
			)
		);
		if ( $failed ) {
			WP_CLI::error( sprintf( 'Failed to store story type on %d post(s).', $failed ) );
		}
		WP_CLI::success( sprintf( '%s %d Festival Wire post(s).', $store ? 'Classified and stored' : 'Dry-run classified', count( $report['rows'] ) ) );
	}
}

WP_CLI::add_command( 'extrachill-news-wire story-types', 'EC_News_Wire_Story_Type_Command' );
