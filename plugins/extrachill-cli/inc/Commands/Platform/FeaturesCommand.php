<?php
/**
 * Feature Rollout CLI Command
 *
 * Thin adapter over the extrachill-users feature rollout abilities
 * (`extrachill/list-feature-rollouts`, `extrachill/set-feature-rollout`).
 * Validation, ceiling enforcement, and persistence live in the ability.
 *
 * @package ExtraChill\CLI\Commands\Platform
 */

namespace ExtraChill\CLI\Commands\Platform;

use WP_CLI;
use WP_CLI\Utils;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Implements `wp extrachill features`.
 */
class FeaturesCommand {

	/**
	 * Row fields in output order.
	 *
	 * @var string[]
	 */
	const FIELDS = array( 'feature', 'ceiling', 'default_tier', 'stored_tier', 'effective_tier' );

	/**
	 * List registered features and their rollout tiers.
	 *
	 * Shows each feature's code ceiling, starting tier, stored tier (empty
	 * when unset), and effective tier. Requires a network admin
	 * (`manage_network_options`), so pass the global `--user` flag.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp --user=admin extrachill features list
	 *     wp --user=admin extrachill features list --format=json
	 *
	 * @subcommand list
	 * @when after_wp_load
	 */
	public function list_( $args, $assoc_args ) {
		unset( $args );

		$result = $this->execute( 'extrachill/list-feature-rollouts', null );
		$rows   = isset( $result['features'] ) && is_array( $result['features'] ) ? $result['features'] : array();
		$format = $assoc_args['format'] ?? 'table';

		Utils\format_items( $format, $rows, self::FIELDS );
	}

	/**
	 * Set the live rollout tier of a registered feature.
	 *
	 * The tier must not exceed the feature's code ceiling; the ability rejects
	 * it with an error naming the ceiling instead of clamping. Requires a
	 * network admin (`manage_network_options`), so pass the global `--user` flag.
	 *
	 * ## OPTIONS
	 *
	 * <feature>
	 * : Feature slug (see `wp extrachill features list`).
	 *
	 * <tier>
	 * : Live tier: admin, team, or public.
	 *
	 * ## EXAMPLES
	 *
	 *     wp --user=admin extrachill features set shop team
	 *     wp --user=admin extrachill features set shop public
	 *
	 * @when after_wp_load
	 */
	public function set( $args, $assoc_args ) {
		unset( $assoc_args );

		$feature = (string) ( $args[0] ?? '' );
		$tier    = (string) ( $args[1] ?? '' );

		$row = $this->execute(
			'extrachill/set-feature-rollout',
			array(
				'feature' => $feature,
				'tier'    => $tier,
			)
		);

		WP_CLI::success(
			sprintf(
				'Feature %s set to %s (effective: %s, ceiling: %s).',
				$row['feature'] ?? $feature,
				$row['stored_tier'] ?? $tier,
				$row['effective_tier'] ?? '',
				$row['ceiling'] ?? ''
			)
		);
	}

	/**
	 * Execute an extrachill-users ability, turning failures into CLI errors.
	 *
	 * @param string     $name  Ability name.
	 * @param array|null $input Ability input.
	 * @return array Ability result.
	 */
	private function execute( $name, $input ) {
		$ability = wp_get_ability( $name );
		if ( ! $ability ) {
			WP_CLI::error( sprintf( 'Ability %s is not available. Is extrachill-users active?', $name ) );
		}

		$result = $ability->execute( $input );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}

		return is_array( $result ) ? $result : array();
	}
}
