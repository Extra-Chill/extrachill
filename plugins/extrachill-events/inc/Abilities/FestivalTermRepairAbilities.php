<?php
/**
 * Festival term repair ability.
 *
 * Operator entry point to ExtraChill_Events_Festival_Term_Repair: lists the
 * festival terms derived from ordinary words, removes the certain ones, and
 * puts removed terms back. See docs/integration/festival-rules.md.
 *
 * @package ExtraChillEvents\Abilities
 */

namespace ExtraChillEvents\Abilities;

use DataMachineEvents\Core\Event_Post_Type;
use ExtraChill_Events_Festival_Term_Repair;

defined( 'ABSPATH' ) || exit;

/**
 * Registers and executes the extrachill/repair-festival-terms ability.
 */
final class FestivalTermRepairAbilities {

	public const ABILITY = 'extrachill/repair-festival-terms';

	/** Hook the registration. */
	public function __construct() {
		add_action( 'wp_abilities_api_init', array( $this, 'register' ) );
	}

	/** Register the ability when the festival rules, and the plugin they build on, are loaded. */
	public function register(): void {
		if ( ! class_exists( ExtraChill_Events_Festival_Term_Repair::class ) || ! class_exists( Event_Post_Type::class ) ) {
			return;
		}

		// abilities-docs: extrachill/repair-festival-terms.
		wp_register_ability(
			self::ABILITY,
			array(
				'label'               => __( 'Repair Festival Terms', 'extrachill-events' ),
				'description'         => __( 'List events whose festival term was derived from an ordinary word, remove the certain ones, or put removed terms back.', 'extrachill-events' ),
				'category'            => 'extrachill-events',
				'input_schema'        => array(
					'type'                 => 'object',
					'default'              => array(),
					'properties'           => array(
						'apply'       => array(
							'type'        => 'boolean',
							'description' => __( 'Remove the festival term from removable rows. Defaults to a dry run.', 'extrachill-events' ),
							'default'     => false,
						),
						'restore'     => array(
							'type'        => 'boolean',
							'description' => __( 'Put back the festival terms removed from the events in event_ids. Cannot be combined with apply.', 'extrachill-events' ),
							'default'     => false,
						),
						'festival_id' => array(
							'type'        => 'integer',
							'description' => __( 'Only check this festival term. Omit for all.', 'extrachill-events' ),
						),
						'event_ids'   => array(
							'type'        => 'array',
							'description' => __( 'Only check these events. Omit for all.', 'extrachill-events' ),
							'items'       => array( 'type' => 'integer' ),
						),
					),
					// A misspelled filter must not widen apply to every event.
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'rows'     => array(
							'type'  => 'array',
							'items' => array(
								'type'       => 'object',
								'properties' => array(
									'event_id'    => array( 'type' => 'integer' ),
									'title'       => array( 'type' => 'string' ),
									'date'        => array( 'type' => 'string' ),
									'festival_id' => array( 'type' => 'integer' ),
									'festival'    => array( 'type' => 'string' ),
									'venue'       => array( 'type' => 'string' ),
									'artists'     => array( 'type' => 'string' ),
									'reason'      => array( 'type' => 'string' ),
									'removable'   => array( 'type' => 'boolean' ),
								),
							),
						),
						'removed'  => array( 'type' => 'integer' ),
						'failed'   => array(
							'type'  => 'array',
							'items' => array( 'type' => 'integer' ),
						),
						'restored' => array(
							'type'  => 'array',
							'items' => array(
								'type'       => 'object',
								'properties' => array(
									'event_id' => array( 'type' => 'integer' ),
									'result'   => array(
										'type' => 'string',
										'enum' => array( 'restored', 'no_record', 'failed' ),
									),
								),
							),
						),
					),
				),
				'execute_callback'    => array( $this, 'execute' ),
				'permission_callback' => static function (): bool {
					return current_user_can( 'manage_options' );
				},
				'meta'                => array(
					'show_in_rest' => false,
					'annotations'  => array(
						'readonly'    => false,
						'destructive' => true,
						'idempotent'  => true,
					),
				),
			)
		);
	}

	/**
	 * List, remove or restore festival terms.
	 *
	 * @param array $input Ability input.
	 * @return array{rows: array, removed: int, failed: int[], restored: array}|\WP_Error
	 */
	public function execute( array $input = array() ) {
		$apply       = filter_var( $input['apply'] ?? false, FILTER_VALIDATE_BOOLEAN );
		$festival_id = absint( $input['festival_id'] ?? 0 );
		$event_ids   = array_values( array_filter( wp_parse_id_list( $input['event_ids'] ?? array() ) ) );

		// A mistyped filter must not widen apply to every event.
		if ( ( array_key_exists( 'festival_id', $input ) && ! $festival_id ) || ( array_key_exists( 'event_ids', $input ) && ! $event_ids ) ) {
			return new \WP_Error( 'invalid_festival_repair_filter', __( '--festival needs a term ID and --events needs event IDs.', 'extrachill-events' ), array( 'status' => 400 ) );
		}

		$output = array(
			'rows'     => array(),
			'removed'  => 0,
			'failed'   => array(),
			'restored' => array(),
		);

		if ( filter_var( $input['restore'] ?? false, FILTER_VALIDATE_BOOLEAN ) ) {
			if ( $apply || ! $event_ids ) {
				return new \WP_Error( 'invalid_festival_restore', __( '--restore needs --events and cannot be used with --apply.', 'extrachill-events' ), array( 'status' => 400 ) );
			}
			foreach ( ExtraChill_Events_Festival_Term_Repair::restore( $event_ids ) as $event_id => $result ) {
				$output['restored'][] = array(
					'event_id' => $event_id,
					'result'   => $result,
				);
			}
			return $output;
		}

		$output['rows'] = ExtraChill_Events_Festival_Term_Repair::find( $festival_id, $event_ids );
		return $apply ? array_merge( $output, ExtraChill_Events_Festival_Term_Repair::apply( $output['rows'] ) ) : $output;
	}
}
