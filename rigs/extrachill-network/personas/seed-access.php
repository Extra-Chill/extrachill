<?php
/**
 * Give a persona's fixture user the access its contract declares.
 *
 * run.mjs mounts this file, and every persona contract the selected journeys
 * pin, into mu-plugins/. A journey's seed creates the user, then calls
 * ec_rig_seed_persona_access() instead of listing roles and capabilities.
 *
 * @package ExtraChillNetwork
 */

if ( ! function_exists( 'ec_rig_seed_persona_access' ) ) {
	/**
	 * Apply a contract's roles and grants on every network site.
	 *
	 * Replaces the user's roles on each site, so call it before adding any
	 * scenario-owned capability and do not call add_user_to_blog() for the same
	 * user afterwards. Throws when the resulting access differs from the contract.
	 *
	 * @param int    $user_id Existing fixture user ID.
	 * @param string $file    Contract file name in personas/, as pinned by journey.json.
	 * @return void
	 * @throws RuntimeException When the contract is missing or the access does not match it.
	 */
	function ec_rig_seed_persona_access( int $user_id, string $file ): void {
		$path     = __DIR__ . '/rig-persona-' . basename( $file );
		$contract = is_readable( $path ) ? json_decode( (string) file_get_contents( $path ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local fixture file.
		$access   = $contract['network_access'] ?? null;
		if ( ! is_array( $access ) ) {
			throw new RuntimeException( esc_html( "Persona contract $file is not mounted; pin it in journey.json." ) );
		}

		$site_roles = array_column( $access['site_membership']['exceptions'], 'roles', 'site' );
		$sites      = get_sites(
			array(
				'number'  => 0,
				'orderby' => 'id',
			)
		);
		foreach ( $sites as $site ) {
			$roles = $site_roles[ $site->domain ] ?? $access['site_membership']['roles'];
			switch_to_blog( (int) $site->blog_id );
			try {
				ec_users_register_team_role();
				$added = add_user_to_blog( (int) $site->blog_id, $user_id, $roles[0] );
				if ( is_wp_error( $added ) ) {
					throw new RuntimeException( esc_html( "Could not add the persona to {$site->domain}: " . $added->get_error_message() ) );
				}

				$user = new WP_User( $user_id );
				foreach ( array_slice( $roles, 1 ) as $role ) {
					$user->add_role( $role );
				}

				$expected = array_fill_keys( $access['baseline_capabilities'], true );
				$expected = array_fill_keys( $access['editor_capabilities'], in_array( 'editor', $roles, true ) ) + $expected;
				$expected = array_fill_keys( $access['withheld_capabilities'], false ) + $expected;
				foreach ( $access['explicit_user_grants'] as $grant ) {
					$granted = ! in_array( $site->domain, $grant['except_sites'], true );
					if ( $granted ) {
						$user->add_cap( $grant['capability'] );
					} else {
						$user->remove_cap( $grant['capability'] );
					}
					$expected[ $grant['capability'] ] = $granted;
				}

				$user = new WP_User( $user_id );
				if ( array_diff( $roles, $user->roles ) || array_diff( $user->roles, $roles ) ) {
					throw new RuntimeException( esc_html( "The persona's roles on {$site->domain} do not match $file." ) );
				}
				foreach ( $expected as $capability => $has ) {
					if ( $user->has_cap( $capability ) !== $has ) {
						throw new RuntimeException( esc_html( "The persona's $capability on {$site->domain} does not match $file." ) );
					}
				}
			} finally {
				restore_current_blog();
			}
		}
	}
}
