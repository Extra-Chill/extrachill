<?php
/**
 * Team identity and account authorization.
 *
 * @package ExtraChillSocials
 */

use ExtraChill\Users\Teams\TeamMembershipRepository;

defined( 'ABSPATH' ) || exit;

const EC_SOCIALS_OWNER_PREFIX = 'ec_team_';

/** The Users repository is the authority on supported team types. */
function ec_socials_team_types(): array {
	return class_exists( TeamMembershipRepository::class ) ? TeamMembershipRepository::TYPES : array();
}

/** Append the team scopes without changing other consumers' registrations. */
function ec_socials_register_owner_types( array $types ): array {
	foreach ( ec_socials_team_types() as $team_type ) {
		$owner_type = EC_SOCIALS_OWNER_PREFIX . $team_type;
		if ( ! in_array( $owner_type, $types, true ) ) {
			$types[] = $owner_type;
		}
	}
	return $types;
}

/** Map a valid team tuple to Data Machine's owner tuple. */
function ec_socials_team_to_owner( string $team_type, int $team_id ): ?array {
	if ( $team_id < 1 || ! in_array( $team_type, ec_socials_team_types(), true ) ) {
		return null;
	}
	return array(
		'owner_type' => EC_SOCIALS_OWNER_PREFIX . $team_type,
		'owner_id'   => $team_id,
	);
}

/** Map a Data Machine owner tuple back to an Extra Chill team. */
function ec_socials_owner_to_team( string $owner_type, int $owner_id ): ?array {
	if ( ! str_starts_with( $owner_type, EC_SOCIALS_OWNER_PREFIX ) ) {
		return null;
	}
	$team_type = substr( $owner_type, strlen( EC_SOCIALS_OWNER_PREFIX ) );
	if ( ! ec_socials_team_to_owner( $team_type, $owner_id ) ) {
		return null;
	}
	return array(
		'team_type' => $team_type,
		'team_id'   => $owner_id,
	);
}

/** Whether the owner type is registered by this plugin. */
function ec_socials_owns_owner_type( string $owner_type ): bool {
	return null !== ec_socials_owner_to_team( $owner_type, 1 );
}

/** Build a team account ref using Data Machine's account-name normalization. */
function ec_socials_build_account_ref( string $team_type, int $team_id, string $name ): ?string {
	$owner = ec_socials_team_to_owner( $team_type, $team_id );
	$name  = strtolower( trim( $name ) );
	if ( ! $owner || ! preg_match( '/\A[a-z0-9][a-z0-9._-]*\z/', $name ) ) {
		return null;
	}
	return $owner['owner_type'] . ':' . $owner['owner_id'] . ':' . $name;
}

/** Parse a canonical team account ref; reject malformed or foreign refs. */
function ec_socials_parse_account_ref( string $account_ref ): ?array {
	$parts = explode( ':', $account_ref, 3 );
	if ( 3 !== count( $parts ) || ! ctype_digit( $parts[1] ) || (string) (int) $parts[1] !== $parts[1] ) {
		return null;
	}
	$team = ec_socials_owner_to_team( $parts[0], (int) $parts[1] );
	if ( ! $team || ec_socials_build_account_ref( $team['team_type'], $team['team_id'], $parts[2] ) !== $account_ref ) {
		return null;
	}
	return $team + array(
		'owner_type' => $parts[0],
		'owner_id'   => (int) $parts[1],
		'name'       => $parts[2],
	);
}

/** Check the supplied actor's current membership, never the ambient actor's. */
function ec_socials_can_manage_team( string $team_type, int $team_id, int $user_id ): bool {
	if ( $user_id < 1 || ! ec_socials_team_to_owner( $team_type, $team_id ) ) {
		return false;
	}
	if ( is_super_admin( $user_id ) ) {
		return true;
	}
	$member = ( new TeamMembershipRepository() )->get( $team_type, $team_id, $user_id );
	return is_array( $member ) && TeamMembershipRepository::STATUS_ACTIVE === $member['status'];
}

/** Data Machine owner-scoped authorization. */
function ec_socials_filter_use_owner_account( $allowed, string $owner_type, int $owner_id, string $account_name, int $user_id ) {
	if ( ! ec_socials_owns_owner_type( $owner_type ) ) {
		return $allowed;
	}
	$team = ec_socials_owner_to_team( $owner_type, $owner_id );
	return $team && ec_socials_can_manage_team( $team['team_type'], $team['team_id'], $user_id );
}

/** Data Machine Socials account authorization, independent of platform. */
function ec_socials_filter_use_account( $allowed, string $platform, string $account_ref, int $user_id, array $context ) {
	if ( ! ec_socials_owns_owner_type( explode( ':', $account_ref, 2 )[0] ) ) {
		return $allowed;
	}
	$account = ec_socials_parse_account_ref( $account_ref );
	return $account && ec_socials_can_manage_team( $account['team_type'], $account['team_id'], $user_id );
}

/** List picker candidates by team tuple. Super admins can see all rostered teams. */
function ec_socials_user_teams(): array {
	$user_id = get_current_user_id();
	$types   = ec_socials_team_types();
	if ( ! $user_id || ! $types ) {
		return array();
	}
	$admin      = is_super_admin( $user_id );
	$criteria   = $admin ? array() : array(
		'user_id' => $user_id,
		'status'  => TeamMembershipRepository::STATUS_ACTIVE,
	);
	$repository = new TeamMembershipRepository();
	$teams      = array();
	foreach ( $types as $type ) {
		foreach ( array_unique( $repository->term_ids( $type, $criteria ) ) as $team_id ) {
			if ( ec_socials_can_manage_team( $type, $team_id, $user_id ) ) {
				$teams[] = array(
					'team_type' => $type,
					'team_id'   => $team_id,
				);
			}
		}
	}
	return $teams;
}
