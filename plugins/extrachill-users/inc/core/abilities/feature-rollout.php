<?php
/**
 * Feature Rollout Abilities
 *
 * List and set the live rollout tier of registered features. The rollout
 * primitives live in inc/core/gating.php; writes go through the shared
 * ec_feature_set_tier() validator that the Network Admin screen also uses.
 * The `wp extrachill features` CLI command is a thin adapter over these.
 *
 * See Extra-Chill/extrachill#1949.
 *
 * @package ExtraChill\Users
 */

defined( 'ABSPATH' ) || exit;

add_action( 'wp_abilities_api_init', 'extrachill_users_register_feature_rollout_abilities' );

/**
 * JSON schema for one feature rollout row.
 *
 * @return array
 */
function extrachill_users_feature_rollout_row_schema() {
	$ladder = ec_feature_tier_ladder();

	return array(
		'type'       => 'object',
		'properties' => array(
			'feature'        => array(
				'type'        => 'string',
				'description' => __( 'Feature slug from the ceiling registry.', 'extrachill-users' ),
			),
			'ceiling'        => array(
				'type'        => 'string',
				'description' => __( 'Code ceiling: the highest tier the code is ready to expose.', 'extrachill-users' ),
				'enum'        => $ladder,
			),
			'default_tier'   => array(
				'type'        => 'string',
				'description' => __( 'Starting tier used while no operator tier is stored.', 'extrachill-users' ),
				'enum'        => $ladder,
			),
			'stored_tier'    => array(
				'type'        => array( 'string', 'null' ),
				'description' => __( 'Operator tier stored in the network option, or null when unset.', 'extrachill-users' ),
				'enum'        => array_merge( $ladder, array( null ) ),
			),
			'effective_tier' => array(
				'type'        => 'string',
				'description' => __( 'Live tier after clamping to the ceiling.', 'extrachill-users' ),
				'enum'        => $ladder,
			),
		),
	);
}

/**
 * Permission callback shared by the feature rollout abilities.
 *
 * @return bool
 */
function extrachill_users_feature_rollout_permission() {
	return current_user_can( 'manage_network_options' );
}

/**
 * Register the feature rollout abilities.
 */
function extrachill_users_register_feature_rollout_abilities() {
	wp_register_ability(
		'extrachill/list-feature-rollouts',
		array(
			'label'               => __( 'List Feature Rollouts', 'extrachill-users' ),
			'description'         => __( 'List each registered feature with its code ceiling, starting tier, stored tier, and effective rollout tier.', 'extrachill-users' ),
			'category'            => 'extrachill-users',
			'input_schema'        => array(
				'type'       => 'object',
				'default'    => array(),
				'properties' => array(),
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'features' => array(
						'type'        => 'array',
						'description' => __( 'One row per registered feature, in registry order.', 'extrachill-users' ),
						'items'       => extrachill_users_feature_rollout_row_schema(),
					),
				),
			),
			'execute_callback'    => 'extrachill_users_ability_list_feature_rollouts',
			'permission_callback' => 'extrachill_users_feature_rollout_permission',
			'meta'                => array(
				'show_in_rest' => false,
				'annotations'  => array(
					'readonly'    => true,
					'idempotent'  => true,
					'destructive' => false,
				),
			),
		)
	);

	wp_register_ability(
		'extrachill/set-feature-rollout',
		array(
			'label'               => __( 'Set Feature Rollout', 'extrachill-users' ),
			'description'         => __( 'Set the live rollout tier of a registered feature. Rejects unknown features, invalid tiers, and tiers above the code ceiling.', 'extrachill-users' ),
			'category'            => 'extrachill-users',
			'input_schema'        => array(
				'type'       => 'object',
				'required'   => array( 'feature', 'tier' ),
				'properties' => array(
					'feature' => array(
						'type'        => 'string',
						'description' => __( 'Feature slug from the ceiling registry.', 'extrachill-users' ),
					),
					'tier'    => array(
						'type'        => 'string',
						'description' => __( 'Live tier to store. Must not exceed the feature ceiling.', 'extrachill-users' ),
						'enum'        => ec_feature_tier_ladder(),
					),
				),
			),
			'output_schema'       => extrachill_users_feature_rollout_row_schema(),
			'execute_callback'    => 'extrachill_users_ability_set_feature_rollout',
			'permission_callback' => 'extrachill_users_feature_rollout_permission',
			'meta'                => array(
				'show_in_rest' => false,
				'annotations'  => array(
					'readonly'    => false,
					'idempotent'  => true,
					'destructive' => false,
				),
			),
		)
	);
}

/**
 * Execute callback for extrachill/list-feature-rollouts.
 *
 * @return array{features: array<int, array>}
 */
function extrachill_users_ability_list_feature_rollouts() {
	$features = array();
	foreach ( array_keys( ec_feature_ceilings() ) as $feature ) {
		$features[] = ec_feature_rollout_state( (string) $feature );
	}

	return array( 'features' => $features );
}

/**
 * Execute callback for extrachill/set-feature-rollout.
 *
 * @param array $input Input with `feature` and `tier`.
 * @return array|WP_Error Updated feature row, or WP_Error when refused.
 */
function extrachill_users_ability_set_feature_rollout( $input ) {
	$feature = isset( $input['feature'] ) ? $input['feature'] : '';
	$tier    = isset( $input['tier'] ) ? $input['tier'] : '';

	$result = ec_feature_set_tier( $feature, $tier );
	if ( is_wp_error( $result ) ) {
		return $result;
	}

	return ec_feature_rollout_state( $feature );
}
