<?php
/**
 * Read-only views of named connected accounts. Credentials stay in Data Machine.
 *
 * @package ExtraChillSocials
 */

use DataMachine\Abilities\AuthAbilities;

defined( 'ABSPATH' ) || exit;

/** Fetch the provider registry without requiring Data Machine at boot. */
function ec_socials_auth_providers(): array {
	return class_exists( AuthAbilities::class ) ? ( new AuthAbilities() )->getAllProviders() : array();
}

/**
 * List safe account descriptors for a team and platform.
 *
 * This is a server-side ownership read, not a permission check. Authorize the
 * requesting actor with ec_socials_can_manage_team() before exposing results.
 * An empty platform lists accounts across all registered providers.
 */
function ec_socials_team_accounts( string $team_type, int $team_id, string $platform = 'instagram' ): array {
	$owner = ec_socials_team_to_owner( $team_type, $team_id );
	if ( ! $owner ) {
		return array();
	}
	$providers = ec_socials_auth_providers();
	$accounts  = array();
	foreach ( $providers as $key => $provider ) {
		if ( ( '' !== $platform && $platform !== $key ) || ! is_callable( array( $provider, 'list_named_accounts' ) ) ) {
			continue;
		}
		foreach ( $provider->list_named_accounts( $owner['owner_type'], $owner['owner_id'] ) as $name => $account ) {
			// Accept a list of names, name-keyed accounts, or find_named_accounts() style records.
			$name = is_string( $account ) ? $account : (string) ( $account['account_name'] ?? $name );
			$name = strtolower( trim( $name ) );
			$ref  = ec_socials_build_account_ref( $team_type, $team_id, $name );
			if ( null !== $ref ) {
				$accounts[ $key . ':' . $ref ] = array(
					'platform'    => $key,
					'name'        => $name,
					'account_ref' => $ref,
				);
			}
		}
	}
	return array_values( $accounts );
}
