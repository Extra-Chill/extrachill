<?php
/**
 * Team membership roles and network assignment.
 *
 * The main-site role is the source of truth for team tier. Roles are
 * replicated across sites so WordPress capability checks work locally.
 *
 * Why a role and not a function-based gate:
 *   Native WP code paths (Gutenberg, REST permission callbacks, the
 *   media library, wp_handle_upload, third-party plugins) all check
 *   capabilities. A custom function check is invisible to them. By
 *   granting team members real WP capabilities via this role, every
 *   cap-aware surface automatically respects team membership without
 *   plugin-specific glue.
 *
 * Migration from the legacy meta system:
 *   Earlier versions of extrachill-users stored team membership in
 *   the `extrachill_team` + `extrachill_team_manual_override` user
 *   meta keys, with a derivation step computing effective status from
 *   those two values. That entire parallel state layer is retired.
 *   ec_users_migrate_team_meta_to_role() runs once at activation /
 *   first request after a version bump, converts the meta into role
 *   assignments, then deletes the meta keys. Idempotent on re-run
 *   because the second pass finds no meta to migrate.
 *
 * @package ExtraChill\Users
 * @since 0.11.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Role slug for the Extra Chill team WP role.
 */
const EC_USERS_TEAM_ROLE       = 'extra_chill_team';
const EC_USERS_TEAM_TIER_ROLES = array(
	'active'  => EC_USERS_TEAM_ROLE,
	'pending' => 'extra_chill_pending',
	'alumni'  => 'extra_chill_alumni',
);

/**
 * Read the assigned tier on the main site, independent of admin privileges.
 *
 * @param int $user_id User ID.
 * @return string One of active, pending, alumni or none.
 */
function ec_users_get_team_tier( int $user_id ): string {
	$user = new WP_User( $user_id, '', get_main_site_id() );
	foreach ( EC_USERS_TEAM_TIER_ROLES as $tier => $role ) {
		if ( in_array( $role, $user->roles, true ) ) {
			return $tier;
		}
	}
	return 'none';
}

/**
 * Returns the capability set granted by the team role.
 *
 * Split into two groups:
 *
 *   1. Standard WP caps the team needs everywhere. These are the caps
 *      Gutenberg / REST / media library look for. Granting them via the
 *      role is what closes the silent-500 gap.
 *
 *   2. Custom EC team-only capabilities. These are the WP-native
 *      replacement for function-based access checks. Each one names a
 *      specific team-only surface (Studio, Roadie chat, Transcribe
 *      tokens, Events admin).
 *
 * Explicitly NOT granted: manage_options, delete_others_posts,
 * edit_others_posts, edit_users, plugin/theme management. The team role
 * is for music journalists, not site administrators. Team members work
 * on their OWN content only — they can draft and edit their own posts
 * (published or not) but cannot edit other authors' posts. Editing
 * others' work is an editor/administrator concern.
 *
 * @return array<string,bool> Capability map suitable for add_role().
 */
function ec_users_get_team_role_caps() {
	return array(
		// --- Standard WP caps ---
		// Scoped to the member's OWN posts: edit_posts (own drafts) and
		// edit_published_posts (own published work). edit_others_posts is
		// deliberately NOT granted so team members cannot edit other
		// authors' content.
		'read'                      => true,
		'upload_files'              => true,
		'edit_posts'                => true,
		'edit_published_posts'      => true,
		'delete_posts'              => true,

		// --- Custom EC team-only caps ---
		'access_studio'             => true,
		'access_transcribe'         => true,
		'access_events_admin'       => true,
		'submit_for_review'         => true,

		// Review artist and venue team claims in Studio's Review tab and
		// through the claim abilities (extrachill#2291). Super admins pass
		// ec_users_can_review_team_claims() without it.
		'review_team_claims'        => true,

		// Image-template rendering for content work (posters, quote
		// cards) via Data Machine's render_images permission action.
		// Data Machine owns the capability; flow/agent/settings admin
		// caps (datamachine_manage_*) are deliberately NOT granted.
		'datamachine_render_images' => true,

		// Read and append the acting agent's daily memory (log work such as
		// giveaway results). Data Machine scopes it to the member's own agent
		// session; overwrite, delete and cross-scope access stay admin-only.
		'datamachine_daily_memory'  => true,
	);
}

/**
 * Returns the human-readable label for the team role.
 *
 * @return string
 */
function ec_users_get_team_role_label() {
	return __( 'Extra Chill Team', 'extrachill-users' );
}

/**
 * Register the team tier roles on the current site.
 *
 * Existing definitions are only rewritten when capabilities drift.
 *
 * @return void
 */
function ec_users_register_team_role() {
	$definitions = array(
		'active'  => array( ec_users_get_team_role_label(), ec_users_get_team_role_caps() ),
		'pending' => array(
			__( 'Extra Chill Pending', 'extrachill-users' ),
			array_fill_keys( array( 'read', 'upload_files', 'edit_posts', 'delete_posts', 'access_studio', 'submit_for_review' ), true ),
		),
		'alumni'  => array( __( 'Extra Chill Alumni', 'extrachill-users' ), array() ),
	);

	foreach ( EC_USERS_TEAM_TIER_ROLES as $tier => $role ) {
		list( $label, $caps ) = $definitions[ $tier ];

		$existing = get_role( $role );
		if ( $existing instanceof WP_Role ) {
			$existing_caps = $existing->capabilities;
			ksort( $existing_caps );
			ksort( $caps );
			if ( $existing_caps === $caps ) {
				continue;
			}
			remove_role( $role );
		}
		add_role( $role, $label, $caps );
	}
}

/**
 * Register the team role on every site in the network.
 *
 * @return void
 */
function ec_users_register_team_role_network_wide() {
	$site_ids = ec_users_get_network_site_ids();

	foreach ( $site_ids as $blog_id ) {
		try {
			switch_to_blog( (int) $blog_id );
			ec_users_register_team_role();
		} finally {
			restore_current_blog();
		}
	}
}

/**
 * Resolve the list of blog IDs to operate on.
 *
 * Prefers ec_get_all_site_ids() (active sites only), falls back to
 * ec_get_blog_ids() (the static map), then WP core get_sites().
 *
 * @return int[]
 */
function ec_users_get_network_site_ids() {
	if ( ! is_multisite() ) {
		return array( get_current_blog_id() );
	}

	if ( function_exists( 'ec_get_all_site_ids' ) ) {
		return array_map( 'intval', ec_get_all_site_ids() );
	}

	if ( function_exists( 'ec_get_blog_ids' ) ) {
		return array_map( 'intval', array_values( ec_get_blog_ids() ) );
	}

	return array_map(
		'intval',
		get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		)
	);
}

/**
 * Grant the team role to a user on every site in the network.
 *
 * Compatibility wrapper used by the legacy migration and active-role backfill.
 *
 * Super-admins are skipped — they already have all caps via the
 * multisite cap layer, and giving them an extra role on every
 * subsite is noise.
 *
 * When the role is newly granted to a user who has never logged in, a
 * one-time "Welcome to the Extra Chill team" email with a set-password
 * link is sent so the member gets a working login instead of registering
 * a duplicate account (extrachill-users#159). Pass $notify = false to
 * suppress the email — used by the one-shot legacy-meta migration, which
 * re-grants existing members who are not being newly onboarded.
 *
 * @param int  $user_id User ID.
 * @param bool $notify  Whether to send the team welcome email when the role
 *                      is newly granted to a never-logged-in user. Default true.
 * @return int[] Blog IDs the role was newly added to (already-present sites omitted).
 */
function ec_users_grant_team_role( $user_id, $notify = true ) {
	if ( (int) $user_id <= 0 || is_super_admin( $user_id ) ) {
		return array();
	}

	return ec_users_set_team_tier( (int) $user_id, 'active', $notify )['sites_added'];
}

/**
 * Apply one tier across the network without touching unrelated roles or grants.
 *
 * @param int    $user_id User ID.
 * @param string $tier    active, pending, alumni, or none.
 * @param bool   $notify  Send the existing welcome email on a new grant of Studio access.
 * @return array{sites_added: int[], sites_removed: int[]}
 */
function ec_users_set_team_tier( int $user_id, string $tier, bool $notify = false ): array {
	$added          = array();
	$removed        = array();
	$active_added   = array();
	$active_removed = array();
	if ( $user_id <= 0 || ( 'none' !== $tier && ! isset( EC_USERS_TEAM_TIER_ROLES[ $tier ] ) ) || ! get_userdata( $user_id ) ) {
		return array(
			'sites_added'   => $added,
			'sites_removed' => $removed,
		);
	}

	$previous = ec_users_get_team_tier( $user_id );
	$site_ids = is_multisite()
		? get_sites(
			array(
				'network_id' => get_current_network_id(),
				'fields'     => 'ids',
				'number'     => 0,
			)
		)
		: array( get_current_blog_id() );
	foreach ( $site_ids as $blog_id ) {
		$blog_id  = (int) $blog_id;
		$switched = (int) get_current_blog_id() !== $blog_id;
		if ( $switched ) {
			switch_to_blog( $blog_id );
		}
		try {
			ec_users_register_team_role();
			$user = new WP_User( $user_id );
			foreach ( EC_USERS_TEAM_TIER_ROLES as $other_tier => $role ) {
				if ( ! in_array( $role, $user->roles, true ) || $tier === $other_tier ) {
					continue;
				}
				$user->remove_role( $role );
				$removed[ $blog_id ] = $blog_id;
				if ( 'active' === $other_tier ) {
					$active_removed[] = $blog_id;
				}
			}
			if ( 'none' !== $tier && ! in_array( EC_USERS_TEAM_TIER_ROLES[ $tier ], $user->roles, true ) ) {
				$user->add_role( EC_USERS_TEAM_TIER_ROLES[ $tier ] );
				$added[] = $blog_id;
				if ( 'active' === $tier ) {
					$active_added[] = $blog_id;
				}
			}
		} finally {
			if ( $switched ) {
				restore_current_blog();
			}
		}
	}

	// Date pending assignments so existing accounts receive a full invite window.
	if ( 'pending' === $tier && 'pending' !== $previous && in_array( (int) get_main_site_id(), $added, true ) ) {
		update_user_meta( $user_id, 'extrachill_team_pending_since', time() );
	} elseif ( 'pending' !== $tier && $removed ) {
		delete_user_meta( $user_id, 'extrachill_team_pending_since' );
	}

	// Emit team_member_added once per grant (not once per site) when the
	// role was newly added on at least one site. Timestamps the adoption
	// the legacy add_role() path never recorded (extrachill-users#127).
	if ( $active_added && function_exists( 'ec_users_emit_team_experience_event' ) ) {
		ec_users_emit_team_experience_event( EC_ANALYTICS_EVENT_TEAM_MEMBER_ADDED, $user_id, array( 'blog_ids' => $active_added ) );
	}
	if ( $active_removed && function_exists( 'ec_users_emit_team_experience_event' ) ) {
		ec_users_emit_team_experience_event( EC_ANALYTICS_EVENT_TEAM_MEMBER_REMOVED, $user_id, array( 'blog_ids' => $active_removed ) );
	}

	// Deliver a working credential to brand-new team members. Only fires
	// when the role was newly added on at least one site (so re-grants are
	// no-ops) and the recipient has never logged in (gated inside
	// ec_maybe_send_team_welcome_email via session_tokens). At most one
	// email per grant, never per blog. Suppressed during the legacy-meta
	// migration ($notify = false). See extrachill-users#159.
	if ( $notify && $added && 'pending' !== $previous && in_array( $tier, array( 'pending', 'active' ), true ) && function_exists( 'ec_maybe_send_team_welcome_email' ) ) {
		ec_maybe_send_team_welcome_email( $user_id );
	}

	return array(
		'sites_added'   => $added,
		'sites_removed' => array_values( $removed ),
	);
}

/**
 * Clear a user's team tier across the network.
 *
 * @param int $user_id User ID.
 * @return int[] Blog IDs the role was removed from.
 */
function ec_users_revoke_team_role( $user_id ) {
	return ec_users_set_team_tier( (int) $user_id, 'none' )['sites_removed'];
}

/**
 * One-time migration: legacy meta → role assignments, then delete meta.
 *
 * Before this PR, team membership was stored in user_meta keys
 * `extrachill_team` (auto flag) and `extrachill_team_manual_override`
 * ('add' / 'remove'). The effective status was computed at read time.
 *
 * This migration:
 *   1. Computes effective status from the legacy meta exactly the way
 *      the old ec_is_team_member() did.
 *   2. Grants the team role on every site for users whose effective
 *      status is "team".
 *   3. Deletes both meta keys for every user that had them set.
 *
 * Idempotent on re-run: a second pass finds no users with the meta
 * (already deleted), so it's a no-op.
 *
 * @return array{granted: int, meta_deleted: int} Summary counts.
 */
function ec_users_migrate_team_meta_to_role() {
	global $wpdb;

	$summary = array(
		'granted'      => 0,
		'meta_deleted' => 0,
	);

	// Find every user that has either of the legacy meta keys set.
	// We include 'remove' overrides explicitly so we delete their meta
	// even though they don't get the role — clean slate either way.
	$user_ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- One-shot migration query.
		"SELECT DISTINCT user_id FROM {$wpdb->usermeta}
		 WHERE meta_key IN ( 'extrachill_team', 'extrachill_team_manual_override' )"
	);

	foreach ( (array) $user_ids as $user_id ) {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) {
			continue;
		}

		// Replicate the legacy effective-status semantics so we don't
		// change anyone's membership during the migration.
		$override    = get_user_meta( $user_id, 'extrachill_team_manual_override', true );
		$flag        = get_user_meta( $user_id, 'extrachill_team', true );
		$should_have = ( 'add' === $override )
			? true
			: ( ( 'remove' === $override )
				? false
				: ( '1' === (string) $flag ) );

		if ( $should_have ) {
			// Suppress the welcome email: migration re-grants existing
			// members carried over from the legacy meta system, not new
			// onboardings. Emailing them would be spam (#159).
			$added = ec_users_grant_team_role( $user_id, false );
			if ( ! empty( $added ) ) {
				++$summary['granted'];
			}
		}

		delete_user_meta( $user_id, 'extrachill_team' );
		delete_user_meta( $user_id, 'extrachill_team_manual_override' );
		++$summary['meta_deleted'];
	}

	return $summary;
}

/**
 * Resolve the current team member user IDs.
 *
 * Source of truth: holders of the extra_chill_team role on the main
 * site. The role is granted network-wide, so the main-site assignment
 * is always present for every member and is the canonical list to
 * replicate onto other sites (#462).
 *
 * @return int[] User IDs holding the team role on the main site.
 */
function ec_users_get_team_member_ids() {
	$main_site_id = function_exists( 'get_main_site_id' ) ? (int) get_main_site_id() : 0;
	if ( $main_site_id <= 0 ) {
		$main_site_id = 1;
	}

	// get_users() scopes the role query to the main site via blog_id; no
	// blog switch is needed.
	$user_ids = get_users(
		array(
			'blog_id' => $main_site_id,
			'role'    => EC_USERS_TEAM_ROLE,
			'fields'  => 'ID',
		)
	);

	return array_map( 'intval', (array) $user_ids );
}

/**
 * Replicate main-site tier assignments to a newly initialized site.
 * Super-admins are skipped and no welcome email is sent.
 *
 * @param int $blog_id Target blog ID.
 * @return int[] User IDs the role was newly added to on the site.
 */
function ec_users_assign_team_role_on_site( $blog_id ) {
	$blog_id = (int) $blog_id;
	if ( $blog_id <= 0 ) {
		return array();
	}

	$members = get_users(
		array(
			'blog_id'  => get_main_site_id(),
			'role__in' => array_values( EC_USERS_TEAM_TIER_ROLES ),
			'fields'   => 'ID',
		)
	);
	$added   = array();

	try {
		switch_to_blog( $blog_id );

		ec_users_register_team_role();

		foreach ( $members as $user_id ) {
			$user_id = (int) $user_id;
			if ( function_exists( 'is_super_admin' ) && is_super_admin( $user_id ) ) {
				continue;
			}

			$user = new WP_User( $user_id );
			if ( ! $user->exists() ) {
				continue;
			}

			$tier = ec_users_get_team_tier( $user_id );
			if ( isset( EC_USERS_TEAM_TIER_ROLES[ $tier ] ) && ! in_array( EC_USERS_TEAM_TIER_ROLES[ $tier ], $user->roles, true ) ) {
				$user->add_role( EC_USERS_TEAM_TIER_ROLES[ $tier ] );
				$added[] = $user_id;
			}
		}
	} finally {
		restore_current_blog();
	}

	return $added;
}

/**
 * One-time, idempotent backfill: grant the role to every existing
 * team member on any network site where it is missing.
 *
 * Repairs sites created before this fix shipped (blogs 13 and 14 in
 * the live network, see #462): ec_users_grant_team_role() only looped
 * the sites that existed at grant time, so later-created sites never
 * received the assignment. Uses $notify = false so no welcome email is
 * sent — these are existing members, not new onboardings. Idempotent
 * on re-run: the second pass finds the role already present everywhere
 * and adds nothing.
 *
 * @return array<int,int[]> Map of user ID => blog IDs the role was newly added to.
 */
function ec_users_backfill_team_role() {
	$granted = array();

	foreach ( ec_users_get_team_member_ids() as $user_id ) {
		$added = ec_users_grant_team_role( $user_id, false );
		if ( ! empty( $added ) ) {
			$granted[ $user_id ] = $added;
		}
	}

	return $granted;
}

/**
 * Register the role on a newly-initialized subsite and assign it to
 * every existing team member.
 *
 * Before #462 this only registered the role definition, so sites
 * created after a member was granted never received the assignment
 * and the member had zero caps there (e.g. no access_studio on the
 * auth site, locking the whole team out of the MCP endpoint).
 *
 * @param WP_Site $new_site The newly created site object.
 * @return void
 */
function ec_users_on_new_site_register_role( $new_site ) {
	ec_users_assign_team_role_on_site( (int) $new_site->blog_id );
}
add_action( 'wp_initialize_site', 'ec_users_on_new_site_register_role', 200 );

/**
 * Ensure the team tier roles exist before consumers check capabilities.
 *
 * @return void
 */
function ec_users_maybe_register_team_role() {
	ec_users_register_team_role();
}
add_action( 'init', 'ec_users_maybe_register_team_role', 5 );

/**
 * Run the one-time meta-to-role migration after a version bump.
 *
 * Activation hooks fire only on plugin enable, not on plugin update,
 * so we also fire from admin_init when the stored migration version
 * lags behind the plugin version. Gated on a site_option flag so the
 * migration runs at most once per version (a single get_site_option
 * call on steady-state requests).
 *
 * @return void
 */
function ec_users_maybe_run_team_migration() {
	$option_key       = 'extrachill_users_team_migration_version';
	$current_version  = defined( 'EXTRACHILL_USERS_VERSION' ) ? EXTRACHILL_USERS_VERSION : '0';
	$migrated_version = get_site_option( $option_key, '0' );

	if ( version_compare( $migrated_version, $current_version, '>=' ) ) {
		return;
	}

	ec_users_register_team_role_network_wide();
	ec_users_migrate_team_meta_to_role();

	update_site_option( $option_key, $current_version );
}
add_action( 'admin_init', 'ec_users_maybe_run_team_migration' );

/**
 * Run the one-time team-role backfill after a version bump.
 *
 * Same option-guarded pattern as ec_users_maybe_run_team_migration():
 * gated on a site_option so steady-state requests pay a single
 * get_site_option call, re-armed by version bumps so any drift
 * (a site created while the plugin was inactive, a restored backup)
 * is repaired on the next deploy. The backfill itself is idempotent,
 * so re-running it is always safe.
 *
 * Priority 11 so it runs after the legacy-meta migration on the same
 * request — migrated members are then included in the backfill source.
 *
 * @return void
 */
function ec_users_maybe_run_team_role_backfill() {
	$option_key         = 'extrachill_users_team_role_backfill_version';
	$current_version    = defined( 'EXTRACHILL_USERS_VERSION' ) ? EXTRACHILL_USERS_VERSION : '0';
	$backfilled_version = get_site_option( $option_key, '0' );

	if ( version_compare( $backfilled_version, $current_version, '>=' ) ) {
		return;
	}

	ec_users_backfill_team_role();

	update_site_option( $option_key, $current_version );
}
add_action( 'admin_init', 'ec_users_maybe_run_team_role_backfill', 11 );

/**
 * Hide team tier roles from the wp-admin user-edit single-role dropdown.
 *
 * The wp-admin user-edit page uses a single-role SELECT that calls
 * WP_User::set_role() on save — which REPLACES the user's roles. If
 * the team role were listed there, a super-admin saving the profile
 * (even just to update display name) could silently strip the team
 * role from a multi-role user.
 *
 * Team membership is managed exclusively via the team-management UI
 * in extrachill-admin-tools, which writes the role directly via
 * add_role/remove_role. Removing it from editable_roles makes the
 * wp-admin dropdown incapable of touching the team role at all.
 *
 * @param array<string,array> $roles Roles indexed by slug.
 * @return array<string,array> Filtered roles.
 */
function ec_users_hide_team_role_from_editable_roles( $roles ) {
	foreach ( EC_USERS_TEAM_TIER_ROLES as $role ) {
		unset( $roles[ $role ] );
	}
	return $roles;
}
add_filter( 'editable_roles', 'ec_users_hide_team_role_from_editable_roles' );
