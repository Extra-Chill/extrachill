<?php
/**
 * Capability gate + feature-rollout primitives.
 *
 * The single source of truth for "who can do what" (capability) and
 * "is this feature live for this user's tier yet" (rollout). These two
 * concerns are orthogonal and compose; they never collapse into one check:
 *
 *     if ( ec_feature_available( 'shop' ) && ec_user_can( 'manage_shop', [ 'artist_id' => $id ] ) ) { ... }
 *
 * Capability is answered by {@see ec_user_can()}. Rollout tier is answered by
 * {@see ec_feature_available()} / {@see ec_feature_tier()}.
 *
 * See Extra-Chill/extrachill-users#60 for the locked design spec.
 *
 * @package ExtraChill\Users
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The rollout ladder, lowest-to-highest audience.
 *
 * admin  → only super-admins / manage_options users.
 * team   → admin OR extra_chill_team role (ec_is_team_member()).
 * public → everyone who passes the feature's own base capability gate.
 *
 * Position in this array is the ladder order used for clamping.
 *
 * @return string[]
 */
function ec_feature_tier_ladder() {
	return array( 'admin', 'team', 'public' );
}

/**
 * Feature ceiling registry: feature => the MAX tier the code is ready to expose.
 *
 * The ceiling is a code-owned constant changed only via commit + deploy + review.
 * The live tier (network option) can never exceed this — see ec_feature_tier().
 *
 * Filterable via `ec_feature_ceilings` so other plugins can register gated
 * features without editing this file.
 *
 * @return array<string,string> feature slug => ceiling tier.
 */
function ec_feature_ceilings() {
	$ceilings = array(
		// Shop manager: code is ready for everyone. The live tier is still the
		// network rollout option (clamped to this ceiling), so exposure stays
		// an operator flag flip.
		'shop'          => 'public',
		// Shared brand social accounts: admin-only until a review workflow
		// exists for the team (the official accounts post immediately live).
		'brand_socials' => 'admin',
		// Footer "Online Now / Total Members" card: code is ready for
		// everyone, but it starts at `admin` (see ec_feature_default_tiers())
		// because the online count nearly always reads zero.
		'online_stats'  => 'public',
	);

	/**
	 * Filter the feature ceiling registry.
	 *
	 * Each entry maps a feature slug to the maximum rollout tier the code is
	 * ready to expose (`admin` | `team` | `public`). The live tier stored in
	 * the network option is always clamped to this ceiling.
	 *
	 * @param array<string,string> $ceilings feature slug => ceiling tier.
	 */
	$ceilings = apply_filters( 'ec_feature_ceilings', $ceilings );

	return is_array( $ceilings ) ? $ceilings : array();
}

/**
 * Get the code ceiling tier for a feature.
 *
 * Unknown features default to `admin` (the most restrictive rung) so a
 * misconfigured or unregistered feature can never leak past admins.
 *
 * @param string $feature Feature slug.
 * @return string One of `admin` | `team` | `public`.
 */
function ec_feature_ceiling( $feature ) {
	$ceilings = ec_feature_ceilings();
	$ceiling  = isset( $ceilings[ $feature ] ) ? $ceilings[ $feature ] : 'admin';

	return ec_feature_tier_is_valid( $ceiling ) ? $ceiling : 'admin';
}

/**
 * Starting-tier registry: feature => live tier used while no operator choice is stored.
 *
 * Without an entry, an unset network option falls back to the feature's
 * ceiling. A feature registers a lower starting tier here when raising its
 * ceiling must not widen exposure on deploy; promotion stays an explicit
 * operator action that writes `ec_feature_tier_{feature}`.
 *
 * Register through this filter, never through core's
 * `default_site_option_{option}`: on multisite that filter makes
 * update_site_option() and add_site_option() treat the missing row as
 * present, so promotion silently fails.
 *
 * @return array<string,string> feature slug => starting tier.
 */
function ec_feature_default_tiers() {
	/**
	 * Filter the feature starting-tier registry.
	 *
	 * @param array<string,string> $defaults feature slug => starting tier.
	 */
	$defaults = apply_filters(
		'ec_feature_default_tiers',
		array(
			// Footer online-stats card stays hidden until an operator runs
			// `wp extrachill features set online_stats public`.
			'online_stats' => 'admin',
		)
	);

	return is_array( $defaults ) ? $defaults : array();
}

/**
 * Live tier for a feature while its network option is unset.
 *
 * The registered starting tier, clamped to the ceiling; the ceiling when none
 * is registered or the registered value is invalid.
 *
 * @param string $feature Feature slug.
 * @return string One of `admin` | `team` | `public`.
 */
function ec_feature_default_tier( $feature ) {
	$ceiling  = ec_feature_ceiling( $feature );
	$defaults = ec_feature_default_tiers();
	$default  = isset( $defaults[ $feature ] ) ? $defaults[ $feature ] : $ceiling;

	if ( ! is_string( $default ) || ! ec_feature_tier_is_valid( $default ) ) {
		return $ceiling;
	}

	return ec_feature_tier_min( $default, $ceiling );
}

/**
 * Whether a tier string is a valid rung on the ladder.
 *
 * @param string $tier Tier string.
 * @return bool
 */
function ec_feature_tier_is_valid( $tier ) {
	return in_array( $tier, ec_feature_tier_ladder(), true );
}

/**
 * Compare two ladder positions.
 *
 * Returns the LOWER (more restrictive) of the two tiers — i.e. the clamp.
 * Invalid inputs fall back to the most restrictive rung (`admin`).
 *
 * @param string $a First tier.
 * @param string $b Second tier.
 * @return string The more restrictive of the two.
 */
function ec_feature_tier_min( $a, $b ) {
	$ladder = ec_feature_tier_ladder();

	$pos_a = array_search( $a, $ladder, true );
	$pos_b = array_search( $b, $ladder, true );

	if ( false === $pos_a ) {
		$pos_a = 0;
	}
	if ( false === $pos_b ) {
		$pos_b = 0;
	}

	return $ladder[ min( $pos_a, $pos_b ) ];
}

/**
 * Get the effective (clamped) rollout tier for a feature.
 *
 * Hybrid storage:
 *   - Code ceiling   = ec_feature_ceiling( $feature )      (max the code is ready for)
 *   - Network option = get_site_option( "ec_feature_tier_{$feature}" )  (current live tier;
 *                      ec_feature_default_tier() while unset)
 *
 * Effective tier = min( option_tier, ceiling ) on the ladder. The option can
 * NEVER expose a feature past the code ceiling — this is the safety rail that
 * makes flipping the live tier from wp-admin foot-gun-proof.
 *
 * @param string $feature Feature slug.
 * @return string One of `admin` | `team` | `public`.
 */
function ec_feature_tier( $feature ) {
	$ceiling = ec_feature_ceiling( $feature );

	$option_tier = get_site_option( "ec_feature_tier_{$feature}", false );
	if ( ! is_string( $option_tier ) || ! ec_feature_tier_is_valid( $option_tier ) ) {
		$option_tier = ec_feature_default_tier( $feature );
	}

	return ec_feature_tier_min( $option_tier, $ceiling );
}

/**
 * Whether a feature slug is registered in the ceiling registry.
 *
 * @param string $feature Feature slug.
 * @return bool
 */
function ec_feature_is_registered( $feature ) {
	return is_string( $feature ) && array_key_exists( $feature, ec_feature_ceilings() );
}

/**
 * Set the live rollout tier for a registered feature.
 *
 * The single write path for `ec_feature_tier_{feature}`, shared by the
 * Network Admin screen and the `extrachill/set-feature-rollout` ability.
 * The requested tier must be a valid rung on the ladder and must not exceed
 * the feature's code ceiling. A tier above the ceiling is rejected with an
 * error naming the ceiling; it is never silently clamped.
 *
 * Capability checks belong to callers (the admin screen and the ability both
 * require `manage_network_options`).
 *
 * @param string $feature Feature slug.
 * @param string $tier    Requested tier (`admin` | `team` | `public`).
 * @return true|WP_Error True on success, WP_Error when the request is refused.
 */
function ec_feature_set_tier( $feature, $tier ) {
	if ( ! ec_feature_is_registered( $feature ) ) {
		return new WP_Error(
			'ec_feature_unknown',
			sprintf(
				/* translators: %s: feature slug. */
				__( 'Unknown feature "%s". It is not registered in the feature ceiling registry.', 'extrachill-users' ),
				is_scalar( $feature ) ? (string) $feature : ''
			),
			array( 'status' => 404 )
		);
	}

	if ( ! is_string( $tier ) || ! ec_feature_tier_is_valid( $tier ) ) {
		return new WP_Error(
			'ec_feature_invalid_tier',
			sprintf(
				/* translators: 1: requested tier, 2: comma-separated list of valid tiers. */
				__( 'Invalid tier "%1$s". Valid tiers: %2$s.', 'extrachill-users' ),
				is_scalar( $tier ) ? (string) $tier : '',
				implode( ', ', ec_feature_tier_ladder() )
			),
			array( 'status' => 400 )
		);
	}

	$ceiling = ec_feature_ceiling( $feature );
	if ( ec_feature_tier_min( $tier, $ceiling ) !== $tier ) {
		return new WP_Error(
			'ec_feature_tier_above_ceiling',
			sprintf(
				/* translators: 1: requested tier, 2: feature slug, 3: ceiling tier. */
				__( 'Tier "%1$s" exceeds the code ceiling for "%2$s" (ceiling: %3$s). Raise the ceiling in code before promoting.', 'extrachill-users' ),
				$tier,
				$feature,
				$ceiling
			),
			array(
				'status'  => 400,
				'ceiling' => $ceiling,
			)
		);
	}

	$option = "ec_feature_tier_{$feature}";
	if ( get_site_option( $option, false ) === $tier ) {
		return true;
	}

	if ( ! update_site_option( $option, $tier ) ) {
		return new WP_Error(
			'ec_feature_tier_write_failed',
			sprintf(
				/* translators: %s: feature slug. */
				__( 'Could not store the rollout tier for "%s".', 'extrachill-users' ),
				$feature
			),
			array( 'status' => 500 )
		);
	}

	return true;
}

/**
 * Describe one registered feature's rollout state.
 *
 * @param string $feature Feature slug.
 * @return array{feature:string,ceiling:string,default_tier:string,stored_tier:string|null,effective_tier:string}
 */
function ec_feature_rollout_state( $feature ) {
	$stored = get_site_option( "ec_feature_tier_{$feature}", false );

	return array(
		'feature'        => (string) $feature,
		'ceiling'        => ec_feature_ceiling( $feature ),
		'default_tier'   => ec_feature_default_tier( $feature ),
		'stored_tier'    => is_string( $stored ) && ec_feature_tier_is_valid( $stored ) ? $stored : null,
		'effective_tier' => ec_feature_tier( $feature ),
	);
}

/**
 * Whether a feature is live for the given user's tier.
 *
 * This answers ONLY the rollout question ("has the feature been promoted to a
 * tier this user is in?"). It is composed with — never a substitute for — the
 * feature's own base capability gate (ec_user_can()).
 *
 *     admin  → user_can( $uid, 'manage_options' )
 *     team   → admin OR ec_is_team_member( $uid )
 *     public → true
 *
 * @param string   $feature Feature slug.
 * @param int|null $user_id User ID (defaults to current user).
 * @return bool
 */
function ec_feature_available( $feature, $user_id = null ) {
	$user_id = null === $user_id ? get_current_user_id() : (int) $user_id;

	$tier = ec_feature_tier( $feature );

	switch ( $tier ) {
		case 'public':
			return true;

		case 'team':
			if ( $user_id <= 0 ) {
				return false;
			}
			if ( user_can( $user_id, 'manage_options' ) ) {
				return true;
			}
			return function_exists( 'ec_is_team_member' ) && ec_is_team_member( $user_id );

		case 'admin':
		default:
			if ( $user_id <= 0 ) {
				return false;
			}
			return user_can( $user_id, 'manage_options' );
	}
}

/**
 * The canonical capability gate.
 *
 * Answers "can this user do X?" for a named capability, dispatching per
 * capability to the existing permission logic. This is the single signature
 * every gate site should eventually call (existing ec_can_* functions are
 * temporary thin wrappers slated for migration+deletion per #60).
 *
 * Supported capabilities:
 *   - manage_artist          (context: artist_id) → ec_can_manage_artist()
 *   - create_artist_profile                       → ec_can_create_artist_profiles()
 *   - manage_shop                                 → ec_can_manage_shop()
 *   - manage_options                              → user_can manage_options passthrough
 *
 * Unknown capabilities return false.
 *
 * @param string $capability Capability slug.
 * @param array  $context    Optional context (e.g. [ 'artist_id' => 123, 'user_id' => 5 ]).
 * @return bool
 */
function ec_user_can( $capability, array $context = array() ) {
	$user_id = isset( $context['user_id'] ) ? (int) $context['user_id'] : get_current_user_id();

	if ( $user_id <= 0 ) {
		return false;
	}

	switch ( $capability ) {
		case 'manage_artist':
			$artist_id = isset( $context['artist_id'] ) ? (int) $context['artist_id'] : null;
			return function_exists( 'ec_can_manage_artist' )
				&& ec_can_manage_artist( $user_id, $artist_id );

		case 'create_artist_profile':
			return function_exists( 'ec_can_create_artist_profiles' )
				&& ec_can_create_artist_profiles( $user_id );

		case 'manage_shop':
			return function_exists( 'ec_can_manage_shop' )
				&& ec_can_manage_shop( $user_id );

		case 'manage_options':
			return user_can( $user_id, 'manage_options' );

		default:
			return false;
	}
}
