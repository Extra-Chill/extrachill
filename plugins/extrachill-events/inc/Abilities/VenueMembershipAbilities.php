<?php
/**
 * Venue membership abilities.
 *
 * @package ExtraChillEvents\Abilities
 */

namespace ExtraChillEvents\Abilities;

use ExtraChill\Users\Teams\TeamMembershipRepository;
use ExtraChill\Users\Teams\TeamOnboardingAdapters;
use ExtraChillEvents\Core\TeamAuthorization;
use ExtraChillEvents\Core\TeamCapabilities;
use ExtraChillEvents\Core\VenueMembershipRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Registers venue membership operations for venue owners, administrators, and events staff. */
class VenueMembershipAbilities {

	private static bool $registered = false;

	public function __construct() {
		if ( ! self::$registered ) {
			add_action( 'wp_abilities_api_init', array( $this, 'register' ) );
			self::$registered = true;
		}
	}

	/** Register the venue membership contracts. */
	public function register(): void {
		$base_properties = array(
			'venue_term_id' => array(
				'type'        => 'integer',
				'minimum'     => 1,
				'description' => __( 'Events-site venue term ID.', 'extrachill-events' ),
			),
			'user_id'       => array(
				'type'        => 'integer',
				'minimum'     => 1,
				'description' => __( 'Network user ID.', 'extrachill-events' ),
			),
		);
		$owner_schema    = array(
			'type'        => 'boolean',
			'description' => __( 'Whether the member may administer venue membership.', 'extrachill-events' ),
		);
		$version_schema  = array(
			'type'    => 'integer',
			'minimum' => 1,
		);

		$this->register_ability(
			'extrachill/create-venue-membership',
			__( 'Create Venue Membership', 'extrachill-events' ),
			__( 'Add an existing network user to a venue.', 'extrachill-events' ),
			array_merge( $base_properties, array( 'is_owner' => $owner_schema ) ),
			array( 'venue_term_id', 'user_id', 'is_owner' ),
			array( $this, 'create_membership' ),
			false,
			false,
			false
		);

		$this->register_ability(
			'extrachill/update-venue-membership',
			__( 'Update Venue Membership', 'extrachill-events' ),
			__( 'Change structural venue ownership at an expected version.', 'extrachill-events' ),
			array_merge(
				$base_properties,
				array(
					'is_owner'         => $owner_schema,
					'expected_version' => $version_schema,
				)
			),
			array( 'venue_term_id', 'user_id', 'is_owner', 'expected_version' ),
			array( $this, 'update_membership' ),
			false,
			false,
			true
		);

		$this->register_ability(
			'extrachill/revoke-venue-membership',
			__( 'Revoke Venue Membership', 'extrachill-events' ),
			__( 'Revoke a venue membership at an expected version.', 'extrachill-events' ),
			array_merge( $base_properties, array( 'expected_version' => $version_schema ) ),
			array( 'venue_term_id', 'user_id', 'expected_version' ),
			array( $this, 'revoke_membership' ),
			false,
			false,
			true
		);

		$this->register_ability(
			'extrachill/set-venue-membership-access',
			__( 'Set Venue Membership Access', 'extrachill-events' ),
			__( 'Switch a non-owner venue member\'s access on or off at an expected version. Off keeps the member on the roster but denies every venue surface and notification; on restores access without a new invitation.', 'extrachill-events' ),
			array_merge(
				$base_properties,
				array(
					'enabled'          => array(
						'type'        => 'boolean',
						'description' => __( 'True switches access on; false switches it off.', 'extrachill-events' ),
					),
					'expected_version' => $version_schema,
				)
			),
			array( 'venue_term_id', 'user_id', 'enabled', 'expected_version' ),
			array( $this, 'set_membership_access' ),
			false,
			true,
			false
		);

		$this->register_ability(
			'extrachill/list-venue-memberships',
			__( 'List Venue Memberships', 'extrachill-events' ),
			__( 'List members for one authorized venue.', 'extrachill-events' ),
			array(
				'venue_term_id' => $base_properties['venue_term_id'],
				'is_owner'      => $owner_schema,
				'status'        => array(
					'type' => 'string',
					'enum' => TeamAuthorization::statuses(),
				),
				'limit'         => array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => 100,
					'default' => 50,
				),
				'offset'        => array(
					'type'    => 'integer',
					'minimum' => 0,
					'default' => 0,
				),
			),
			array( 'venue_term_id' ),
			array( $this, 'list_memberships' ),
			true,
			true,
			false,
			array(
				'type'  => 'array',
				'items' => $this->membership_schema(),
			)
		);
	}

	/** Canonical permission callback shared by every operation. */
	public function can_manage_members( array $input ) {
		return TeamCapabilities::authorize( 'ec_manage_venue_members', absint( $input['venue_term_id'] ?? 0 ) );
	}

	/** Add an active membership for an existing network user. */
	public function create_membership( array $input ) {
		$actor_user_id = get_current_user_id();
		$venue_term_id = absint( $input['venue_term_id'] ?? 0 );
		$allowed       = TeamCapabilities::authorize( 'ec_manage_venue_members', $venue_term_id, $actor_user_id );
		if ( true !== $allowed ) {
			return $allowed;
		}
		return ( new VenueMembershipRepository() )->create(
			array(
				'venue_term_id'      => $venue_term_id,
				'user_id'            => absint( $input['user_id'] ?? 0 ),
				'is_owner'           => (bool) ( $input['is_owner'] ?? false ),
				'status'             => TeamAuthorization::STATUS_ACTIVE,
				'created_by_user_id' => $actor_user_id,
			)
		);
	}

	/** Change structural membership ownership at an expected version. */
	public function update_membership( array $input ) {
		return self::change_membership( $input, (bool) ( $input['is_owner'] ?? false ), false );
	}

	/** Revoke one membership without deleting its audit identity. */
	public function revoke_membership( array $input ) {
		return self::change_membership( $input, null, true );
	}

	/** Switch one non-owner member's access on or off without leaving the roster. */
	public function set_membership_access( array $input ) {
		$actor_user_id = get_current_user_id();
		$venue_term_id = absint( $input['venue_term_id'] ?? 0 );
		$allowed       = TeamCapabilities::authorize( 'ec_manage_venue_members', $venue_term_id, $actor_user_id );
		if ( true !== $allowed ) {
			return $allowed;
		}
		return ( new TeamMembershipRepository() )->set_member_access(
			TeamOnboardingAdapters::get( 'venue' ),
			$venue_term_id,
			absint( $input['user_id'] ?? 0 ),
			absint( $input['expected_version'] ?? 0 ),
			(bool) ( $input['enabled'] ?? false ),
			$actor_user_id
		);
	}

	/** List memberships for one authorized venue. */
	public function list_memberships( array $input ) {
		$actor_user_id = get_current_user_id();
		$venue_term_id = absint( $input['venue_term_id'] ?? 0 );
		$allowed       = TeamCapabilities::authorize( 'ec_manage_venue_members', $venue_term_id, $actor_user_id );
		if ( true !== $allowed ) {
			return $allowed;
		}
		$memberships = ( new VenueMembershipRepository() )->list_for_venue( $venue_term_id, $input, $actor_user_id );
		if ( ! is_array( $memberships ) ) {
			return $memberships;
		}
		return array_map(
			static function ( array $membership ): array {
				$user                       = get_userdata( $membership['user_id'] );
				$membership['display_name'] = $user instanceof \WP_User ? (string) $user->display_name : '';
				$membership['email']        = $user instanceof \WP_User ? (string) $user->user_email : '';
				return $membership;
			},
			$memberships
		);
	}

	/** Reauthorize, then apply one guarded owner change or revocation through the team store. */
	private static function change_membership( array $input, ?bool $is_owner, bool $revoke ) {
		$actor_user_id = get_current_user_id();
		$venue_term_id = absint( $input['venue_term_id'] ?? 0 );
		$allowed       = TeamCapabilities::authorize( 'ec_manage_venue_members', $venue_term_id, $actor_user_id );
		if ( true !== $allowed ) {
			return $allowed;
		}
		return ( new TeamMembershipRepository() )->change_member(
			TeamOnboardingAdapters::get( 'venue' ),
			$venue_term_id,
			absint( $input['user_id'] ?? 0 ),
			absint( $input['expected_version'] ?? 0 ),
			$is_owner,
			$revoke,
			$actor_user_id
		);
	}

	/** Register one operation with shared authorization and metadata. */
	private function register_ability( string $name, string $label, string $description, array $properties, array $required, callable $execute, bool $is_readonly, bool $idempotent, bool $destructive, ?array $output_schema = null ): void {
		// abilities-docs: extrachill/create-venue-membership, extrachill/update-venue-membership, extrachill/revoke-venue-membership.
		// abilities-docs: extrachill/list-venue-memberships, extrachill/set-venue-membership-access.
		wp_register_ability(
			$name,
			array(
				'label'               => $label,
				'description'         => $description,
				'category'            => 'extrachill-events',
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => $properties,
					'required'             => $required,
					'additionalProperties' => false,
				),
				'output_schema'       => $output_schema ? $output_schema : $this->membership_schema(),
				'execute_callback'    => $execute,
				'permission_callback' => array( $this, 'can_manage_members' ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'    => $is_readonly,
						'idempotent'  => $idempotent,
						'destructive' => $destructive,
					),
				),
			)
		);
	}

	/** Shared public membership result shape. */
	private function membership_schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'id'                        => array( 'type' => 'integer' ),
				'venue_term_id'             => array( 'type' => 'integer' ),
				'user_id'                   => array( 'type' => 'integer' ),
				'display_name'              => array( 'type' => 'string' ),
				'email'                     => array( 'type' => 'string' ),
				'is_owner'                  => array( 'type' => 'boolean' ),
				'status'                    => array(
					'type' => 'string',
					'enum' => TeamAuthorization::statuses(),
				),
				'version'                   => array( 'type' => 'integer' ),
				'created_by_user_id'        => array( 'type' => 'integer' ),
				'created_at'                => array( 'type' => 'string' ),
				'updated_at'                => array( 'type' => 'string' ),
				'revoked_at'                => array(
					'type' => array( 'string', 'null' ),
				),
				'access_changed_by_user_id' => array(
					'type' => array( 'integer', 'null' ),
				),
				'access_changed_at'         => array(
					'type' => array( 'string', 'null' ),
				),
			),
		);
	}
}
