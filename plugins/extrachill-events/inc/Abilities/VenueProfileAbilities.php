<?php
/**
 * Authorized canonical venue profile abilities.
 *
 * @package ExtraChillEvents\Abilities
 */

namespace ExtraChillEvents\Abilities;

use ExtraChillEvents\Core\TeamCapabilities;
use ExtraChillEvents\Core\VenueProfile;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Registers bounded venue profile read and complete-replacement operations. */
class VenueProfileAbilities {

	/**
	 * Whether hooks were registered in this request.
	 *
	 * @var bool
	 */
	private static bool $registered = false;

	/**
	 * Canonical profile service.
	 *
	 * @var VenueProfile
	 */
	private $profiles;

	/**
	 * Construct the ability registrar.
	 *
	 * @param VenueProfile|null $profiles Optional profile service.
	 */
	public function __construct( ?VenueProfile $profiles = null ) {
		$this->profiles = $profiles ? $profiles : new VenueProfile();
		if ( ! self::$registered ) {
			add_action( 'wp_abilities_api_init', array( $this, 'register' ) );
			self::$registered = true;
		}
	}

	/** Register stable read and update contracts. */
	public function register(): void {
		$venue_property = array(
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => __( 'Canonical Events-site venue term ID.', 'extrachill-events' ),
		);

		wp_register_ability(
			'extrachill/get-venue-profile',
			array(
				'label'               => __( 'Get Venue Profile', 'extrachill-events' ),
				'description'         => __( 'Read the canonical member-facing profile for an authorized venue.', 'extrachill-events' ),
				'category'            => 'extrachill-events',
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array( 'venue_term_id' => $venue_property ),
					'required'             => array( 'venue_term_id' ),
					'additionalProperties' => false,
				),
				'output_schema'       => $this->profile_schema(),
				'execute_callback'    => array( $this, 'get_profile' ),
				'permission_callback' => array( $this, 'can_access_venue' ),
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

		wp_register_ability(
			'extrachill/update-venue-profile',
			array(
				'label'               => __( 'Update Venue Profile', 'extrachill-events' ),
				'description'         => __( 'Update member-editable venue fields at an expected canonical revision.', 'extrachill-events' ),
				'category'            => 'extrachill-events',
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'venue_term_id'     => $venue_property,
						'expected_revision' => array(
							'type'      => 'string',
							'pattern'   => '^[a-f0-9]{64}$',
							'minLength' => 64,
							'maxLength' => 64,
						),
						'profile'           => $this->changes_schema(),
					),
					'required'             => array( 'venue_term_id', 'expected_revision', 'profile' ),
					'additionalProperties' => false,
				),
				'output_schema'       => $this->mutation_schema(),
				'execute_callback'    => array( $this, 'update_profile' ),
				'permission_callback' => array( $this, 'can_access_venue' ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'    => false,
						'idempotent'  => false,
						'destructive' => true,
					),
				),
			)
		);
	}

	/**
	 * Authorize the established feature gate and exact active venue membership.
	 *
	 * @param array $input Ability input.
	 * @return true|\WP_Error Authorization result.
	 */
	public function can_access_venue( array $input ) {
		return TeamCapabilities::authorize( 'ec_access_venue', absint( $input['venue_term_id'] ?? 0 ) );
	}

	/**
	 * Read one authorized canonical venue profile.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error Profile document or an error.
	 */
	public function get_profile( array $input ) {
		$venue_term_id = absint( $input['venue_term_id'] ?? 0 );
		$allowed       = TeamCapabilities::authorize( 'ec_access_venue', $venue_term_id );
		return is_wp_error( $allowed ) ? $allowed : $this->profiles->get( $venue_term_id, get_current_user_id() );
	}

	/**
	 * Replace one authorized canonical venue profile.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error Updated profile document or an error.
	 */
	public function update_profile( array $input ) {
		return $this->profiles->update(
			absint( $input['venue_term_id'] ?? 0 ),
			(array) ( $input['profile'] ?? array() ),
			(string) ( $input['expected_revision'] ?? '' ),
			get_current_user_id()
		);
	}

	/** Return the canonical DME profile schema. */
	private function profile_schema(): array {
		$text = array( 'type' => 'string' );
		$logo = array(
			'type'                 => array( 'object', 'null' ),
			'properties'           => array(
				'attachment_id' => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'site_id'       => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'url'           => array(
					'type'   => 'string',
					'format' => 'uri',
				),
				'alt'           => $text,
				'mime_type'     => $text,
				'width'         => array(
					'type'    => 'integer',
					'minimum' => 0,
				),
				'height'        => array(
					'type'    => 'integer',
					'minimum' => 0,
				),
			),
			'required'             => array( 'attachment_id', 'site_id', 'url', 'alt', 'mime_type', 'width', 'height' ),
			'additionalProperties' => false,
		);
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'term_id'            => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'name'               => $text,
				'description'        => $text,
				'address'            => $text,
				'city'               => $text,
				'state'              => $text,
				'zip'                => $text,
				'country'            => $text,
				'phone'              => $text,
				'website'            => $text,
				'instagram'          => $this->instagram_schema(),
				'ticketing_url'      => $text,
				'capacity'           => $text,
				'logo_attachment_id' => array(
					'type'    => 'integer',
					'minimum' => 0,
				),
				'logo'               => $logo,
				'revision'           => array(
					'type'    => 'string',
					'pattern' => '^[a-f0-9]{64}$',
				),
			),
			'required'             => array( 'term_id', 'name', 'description', 'address', 'city', 'state', 'zip', 'country', 'phone', 'website', 'ticketing_url', 'capacity', 'logo_attachment_id', 'logo', 'revision' ),
			'additionalProperties' => false,
		);
	}

	/**
	 * Return the profile document's Instagram field schema.
	 *
	 * DME reads `_venue_instagram` as a string and stores only normalized
	 * handles (lowercase, no "@", no URL). It is optional so profile documents
	 * from DME releases that predate the field still validate.
	 */
	private function instagram_schema(): array {
		return array(
			'type'        => 'string',
			'description' => __( 'Normalized Instagram username without "@", or an empty string.', 'extrachill-events' ),
		);
	}

	/** Return the bounded partial-change input schema owned by DME. */
	private function changes_schema(): array {
		$text       = array( 'type' => 'string' );
		$properties = array_fill_keys( array( 'name', 'description', 'address', 'city', 'state', 'zip', 'country', 'phone', 'website', 'ticketing_url', 'capacity' ), $text );

		$properties['logo_attachment_id'] = array(
			'type'        => 'integer',
			'minimum'     => 0,
			'description' => __( 'Events site image attachment ID. Use 0 to clear the logo.', 'extrachill-events' ),
		);
		// DME normalizes handles, profile URLs, and "@handle" input itself.
		$properties['instagram'] = array(
			'type'        => 'string',
			'maxLength'   => 255,
			'description' => __( 'Instagram username or profile URL. An empty string clears it.', 'extrachill-events' ),
		);
		return array(
			'type'                 => 'object',
			'properties'           => $properties,
			'minProperties'        => 1,
			'additionalProperties' => false,
		);
	}

	/** Return the canonical DME mutation-result schema. */
	private function mutation_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'success'        => array( 'type' => 'boolean' ),
				'term_id'        => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'updated_fields' => array(
					'type'  => 'array',
					'items' => array( 'type' => 'string' ),
				),
				'revision'       => array(
					'type'    => 'string',
					'pattern' => '^[a-f0-9]{64}$',
				),
				'profile'        => $this->profile_schema(),
			),
			'required'             => array( 'success', 'term_id', 'updated_fields', 'revision', 'profile' ),
			'additionalProperties' => false,
		);
	}
}
