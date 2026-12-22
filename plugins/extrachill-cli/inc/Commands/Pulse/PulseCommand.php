<?php
/**
 * Operator commands for News Wire's Pulse chart snapshots.
 *
 * @package ExtraChill\CLI\Commands\Pulse
 */

namespace ExtraChill\CLI\Commands\Pulse;

use ExtraChill\CLI\OwnerSiteAbility;
use WP_CLI;
use WP_CLI\Utils;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PulseCommand {
	/**
	 * Fetch today's charts and prune expired snapshots on the Wire site.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Fetch and validate feeds without storing or pruning rows.
	 *
	 * ## EXAMPLES
	 *
	 *     wp extrachill pulse snapshot --dry-run --url=wire.extrachill.com
	 *
	 * @when after_wp_load
	 */
	public function snapshot( $args, $assoc_args ): void {
		$this->run(
			'extrachill/pulse-snapshot-charts',
			array( 'dry_run' => (bool) Utils\get_flag_value( $assoc_args, 'dry-run', false ) )
		);
	}

	/**
	 * Print the configured charts as JSON without fetching any feeds.
	 *
	 * @when after_wp_load
	 */
	public function sources(): void {
		$this->run( 'extrachill/pulse-list-sources' );
	}

	private function run( string $name, ?array $input = null ): void {
		$ability = OwnerSiteAbility::get( 'wire', 'News Wire', $name );
		$result  = $ability->execute( $input );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}
		WP_CLI::line( (string) wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
	}
}
