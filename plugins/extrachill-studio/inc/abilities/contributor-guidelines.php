<?php
/**
 * Contributor guidelines acknowledgement.
 *
 * The first time a contributor opens Studio they acknowledge the contributor
 * guidelines with one click. The acknowledgement is stored in user meta (the
 * network-wide usermeta table) together with the guidelines version, so a
 * future guidelines revision can require re-acknowledgement by bumping
 * EC_STUDIO_CONTRIBUTOR_GUIDELINES_VERSION.
 *
 * @package ExtraChillStudio
 */

defined( 'ABSPATH' ) || exit;

/**
 * Current contributor guidelines version. Bump to require re-acknowledgement.
 */
const EC_STUDIO_CONTRIBUTOR_GUIDELINES_VERSION = '2026-12-04';

/**
 * User meta key holding the acknowledgement record.
 */
const EC_STUDIO_CONTRIBUTOR_GUIDELINES_META = 'ec_contributor_guidelines_ack';

/**
 * Public docs URL for the contributor guidelines.
 */
const EC_STUDIO_CONTRIBUTOR_GUIDELINES_URL = 'https://docs.extrachill.com/studio/contributor-guidelines/';

/**
 * Read a user's stored acknowledgement record.
 *
 * @param int $user_id User ID.
 * @return array{acknowledged_at:int,version:string}|null Record, or null when absent.
 */
function ec_studio_get_guidelines_ack( int $user_id ): ?array {
	if ( $user_id <= 0 ) {
		return null;
	}
	$record = get_user_meta( $user_id, EC_STUDIO_CONTRIBUTOR_GUIDELINES_META, true );
	if ( ! is_array( $record ) || empty( $record['acknowledged_at'] ) || empty( $record['version'] ) ) {
		return null;
	}
	return array(
		'acknowledged_at' => (int) $record['acknowledged_at'],
		'version'         => (string) $record['version'],
	);
}

/**
 * Whether a user acknowledged the current guidelines version.
 *
 * @param int $user_id User ID.
 * @return bool
 */
function ec_studio_has_acknowledged_guidelines( int $user_id ): bool {
	$record = ec_studio_get_guidelines_ack( $user_id );
	return null !== $record && EC_STUDIO_CONTRIBUTOR_GUIDELINES_VERSION === $record['version'];
}

/**
 * Whether the current user may use Studio (and therefore acknowledge).
 *
 * @return bool
 */
function ec_studio_can_acknowledge_guidelines(): bool {
	if ( ! is_user_logged_in() ) {
		return false;
	}
	return current_user_can( 'manage_options' )
		|| ( function_exists( 'ec_is_team_member' ) && ec_is_team_member() )
		|| ec_studio_can_review_submissions();
}

/**
 * Record the current user's acknowledgement of the current guidelines version.
 *
 * Idempotent: re-acknowledging the same version keeps the original timestamp.
 *
 * @return array|WP_Error Acknowledgement state or access error.
 */
function ec_studio_acknowledge_guidelines() {
	if ( ! ec_studio_can_acknowledge_guidelines() ) {
		return new WP_Error( 'guidelines_forbidden', __( 'Studio access is required.', 'extrachill-studio' ), array( 'status' => 403 ) );
	}
	$user_id = get_current_user_id();
	if ( ! ec_studio_has_acknowledged_guidelines( $user_id ) ) {
		update_user_meta(
			$user_id,
			EC_STUDIO_CONTRIBUTOR_GUIDELINES_META,
			array(
				'acknowledged_at' => time(),
				'version'         => EC_STUDIO_CONTRIBUTOR_GUIDELINES_VERSION,
			)
		);
	}
	$record = ec_studio_get_guidelines_ack( $user_id );
	return array(
		'acknowledged'    => true,
		'acknowledged_at' => (int) ( $record['acknowledged_at'] ?? 0 ),
		'version'         => EC_STUDIO_CONTRIBUTOR_GUIDELINES_VERSION,
	);
}

/** Register the acknowledgement ability on core's REST transport. */
function ec_studio_register_guidelines_ability(): void {
	// abilities-docs: extrachill/acknowledge-contributor-guidelines.
	wp_register_ability(
		'extrachill/acknowledge-contributor-guidelines',
		array(
			'label'               => __( 'Acknowledge contributor guidelines', 'extrachill-studio' ),
			'description'         => __( 'Record that the current user agreed to the current Extra Chill contributor guidelines.', 'extrachill-studio' ),
			'category'            => 'extrachill',
			'input_schema'        => array(
				'type'    => 'object',
				'default' => array(),
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'acknowledged'    => array( 'type' => 'boolean' ),
					'acknowledged_at' => array( 'type' => 'integer' ),
					'version'         => array( 'type' => 'string' ),
				),
			),
			'permission_callback' => 'ec_studio_can_acknowledge_guidelines',
			'execute_callback'    => 'ec_studio_acknowledge_guidelines',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => false,
					'destructive' => false,
					'idempotent'  => true,
				),
			),
		)
	);
}
add_action( 'wp_abilities_api_init', 'ec_studio_register_guidelines_ability' );
