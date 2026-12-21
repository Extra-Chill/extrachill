<?php
/**
 * Data Machine permission bridge.
 *
 * Data Machine exposes a read-only analytics surface (the GA4 / Search
 * Console routes behind data-machine-business) gated on the
 * `datamachine_view_analytics` capability tier added in data-machine#2807.
 * That cap tier exists precisely so analytics-READ can be handed out without
 * granting the Data Machine write/admin surface. The Studio Network tab
 * (extrachill-studio#104) consumes the GA route and gracefully degrades to
 * "coming soon" whenever the caller lacks the cap.
 *
 * Data Machine also owns `datamachine_send_site_email` (data-machine#4447),
 * which permits sending email with the locked site From identity.
 *
 * This bridge wires the EC `extra_chill_team` role into those generic
 * Data Machine capabilities. It is the correct layer for this policy: Data
 * Machine knows nothing about Extra Chill; this plugin is the one place where
 * EC-specific knowledge (the team role) meets that generic permission surface
 * — exactly how `inc/brand-socials-permissions.php` bridges the team into the
 * socials surface and how extrachill-roadie bridges `access_roadie` into
 * `datamachine_can_access_agent`.
 *
 * Precedent A (extrachill-roadie/inc/contribute-code/capabilities.php): the
 * grant is a pure `user_has_cap` filter. These caps live in a FOREIGN
 * namespace (Data Machine's), so we deliberately do NOT write them onto
 * the `extra_chill_team` role object via add_cap / ec_users_get_team_role_caps().
 * Keeping them out of the role's persisted cap set means the EC role stays the
 * source of truth for EC-owned caps only, and foreign caps are resolved
 * dynamically at check time without touching stored role state.
 *
 * @package ExtraChill\Users
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The Data Machine read-only analytics capability granted to the team.
 *
 * Owned by Data Machine (data-machine#2807), not by this plugin. Named here as
 * a constant only so the filter below reads cleanly; it is intentionally absent
 * from ec_users_get_team_role_caps() — see the file docblock.
 */
const EC_DATAMACHINE_VIEW_ANALYTICS_CAP = 'datamachine_view_analytics';

/**
 * The Data Machine capability for sending email with the site identity.
 */
const EC_DATAMACHINE_SEND_SITE_EMAIL_CAP = 'datamachine_send_site_email';

/**
 * Grant Data Machine analytics reads and site-sender email to team members.
 *
 * Hooks `user_has_cap` to grant only these foreign capabilities. Existing
 * grants are preserved and non-team users are left unchanged.
 *
 * @param array<string,bool> $allcaps All capabilities currently resolved for the user.
 * @param string[]           $caps    Required primitive caps for the check (unused).
 * @param array              $args    [0] requested cap, [1] user ID, [2] object ID (unused).
 * @param WP_User|null       $user    The user object being checked.
 * @return array<string,bool> Filtered capability map.
 */
function ec_grant_datamachine_team_caps( array $allcaps, array $caps, array $args, $user ): array {
	unset( $caps, $args );

	if ( ! $user || empty( $user->roles ) ) {
		return $allcaps;
	}

	$team_role = defined( 'EC_USERS_TEAM_ROLE' ) ? EC_USERS_TEAM_ROLE : 'extra_chill_team';
	if ( ! in_array( $team_role, (array) $user->roles, true ) ) {
		return $allcaps;
	}

	foreach ( array( EC_DATAMACHINE_VIEW_ANALYTICS_CAP, EC_DATAMACHINE_SEND_SITE_EMAIL_CAP ) as $cap ) {
		if ( empty( $allcaps[ $cap ] ) ) {
			$allcaps[ $cap ] = true;
		}
	}

	return $allcaps;
}
add_filter( 'user_has_cap', 'ec_grant_datamachine_team_caps', 10, 4 );
