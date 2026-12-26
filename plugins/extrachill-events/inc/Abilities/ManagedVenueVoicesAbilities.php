<?php
/**
 * Self-scoped public venue voice projection.
 *
 * @package ExtraChillEvents\Abilities
 */

namespace ExtraChillEvents\Abilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Registers the bounded current-user venue representation contract. */
class ManagedVenueVoicesAbilities {

	/** Construct the ability registrar. */
	public function __construct() {
		add_action( 'wp_abilities_api_init', array( $this, 'register' ) );
	}

	/** Register the REST-exposed read-only ability. */
	public function register(): void {
		wp_register_ability(
			'extrachill/get-managed-venue-voices',
			array(
				'label'               => __( 'Get Managed Venue Voices', 'extrachill-events' ),
				'description'         => __( 'Returns public venue identities represented by the current authenticated user.', 'extrachill-events' ),
				'category'            => 'extrachill-events',
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(),
					'additionalProperties' => false,
					'default'              => array(),
				),
				'output_schema'       => array(
					'type'                 => 'object',
					'properties'           => array(
						'voices' => array(
							'type'  => 'array',
							'items' => $this->voice_schema(),
						),
					),
					'required'             => array( 'voices' ),
					'additionalProperties' => false,
				),
				'execute_callback'    => array( $this, 'execute' ),
				'permission_callback' => array( $this, 'authorize' ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'    => true,
						'idempotent'  => true,
						'destructive' => false,
					),
				),
			)
		);
	}

	/**
	 * Require an authenticated runtime identity and reject identity claims.
	 *
	 * @param array $input Ability input, which must be empty.
	 * @return true|\WP_Error Authorization result.
	 */
	public function authorize( array $input ) {
		if ( ! empty( $input ) ) {
			return new \WP_Error( 'managed_venue_voice_identity_claim_forbidden', __( 'Managed venue voices are scoped to the current user.', 'extrachill-events' ), array( 'status' => 400 ) );
		}
		if ( get_current_user_id() < 1 ) {
			return new \WP_Error( 'managed_venue_voice_authentication_required', __( 'Authentication is required.', 'extrachill-events' ), array( 'status' => 401 ) );
		}

		return true;
	}

	/**
	 * Return active managed venues as a narrow public projection.
	 *
	 * @param array $input Ability input, which must be empty.
	 * @return array|\WP_Error Public voices or an error.
	 */
	public function execute( array $input ) {
		$allowed = $this->authorize( $input );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$voices = extrachill_events_managed_venue_voices( get_current_user_id() );
		return is_wp_error( $voices ) ? $voices : array( 'voices' => $voices );
	}

	/** Return the exact public consumer contract for one venue voice. */
	private function voice_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'reference'   => array(
					'type'    => 'string',
					'pattern' => '^venue:[1-9][0-9]*$',
				),
				'term_id'     => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'name'        => array( 'type' => 'string' ),
				'slug'        => array( 'type' => 'string' ),
				'url'         => array(
					'type'   => 'string',
					'format' => 'uri',
				),
				'description' => array( 'type' => 'string' ),
			),
			'required'             => array( 'reference', 'term_id', 'name', 'slug', 'url', 'description' ),
			'additionalProperties' => false,
		);
	}
}
