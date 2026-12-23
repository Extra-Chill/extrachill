<?php
/**
 * Team claim review authority, review address, and Studio deep link.
 *
 * One permission serves every claim type (artist and venue): the
 * `review_team_claims` capability granted by the team role, with super admins
 * passing automatically. The claim abilities, the claim repository and Studio
 * all key on ec_users_can_review_team_claims().
 *
 * @package ExtraChillUsers\Teams
 */

defined( 'ABSPATH' ) || exit;

/** Capability that lets a user review artist and venue team claims. */
const EC_USERS_REVIEW_TEAM_CLAIMS_CAP = 'review_team_claims';

/**
 * Whether a user may list and review team claims.
 *
 * @param int $user_id User ID. Defaults to the current user.
 * @return bool
 */
function ec_users_can_review_team_claims( int $user_id = 0 ): bool {
	$user_id = $user_id > 0 ? $user_id : (int) get_current_user_id();
	if ( $user_id < 1 ) {
		return false;
	}
	// Network super admins (single-site administrators) pass without the cap.
	if ( function_exists( 'is_super_admin' ) && is_super_admin( $user_id ) ) {
		return true;
	}
	// phpcs:ignore WordPress.WP.Capabilities.Unknown -- Granted by the team role (team-members/role.php).
	return user_can( $user_id, EC_USERS_REVIEW_TEAM_CLAIMS_CAP );
}

/**
 * Ability permission callback for listing and reviewing team claims.
 *
 * @return true|WP_Error
 */
function ec_users_team_claims_permission() {
	if ( ec_users_can_review_team_claims() ) {
		return true;
	}
	return new WP_Error(
		'team_claims_review_forbidden',
		__( 'Team claim review access is required.', 'extrachill-users' ),
		array( 'status' => get_current_user_id() > 0 ? 403 : 401 )
	);
}

/**
 * Studio Review-tab URL that opens one claim.
 *
 * The single place the deep link is built; the submit notification uses it.
 *
 * @param int $claim_id Claim row ID (unique across claim types).
 * @return string
 */
function ec_users_team_claim_review_url( int $claim_id ): string {
	$studio = function_exists( 'ec_get_site_url' ) ? (string) ec_get_site_url( 'studio' ) : '';
	if ( '' === $studio ) {
		$blog_id = function_exists( 'ec_get_blog_id' ) ? (int) ec_get_blog_id( 'studio' ) : 0;
		$studio  = $blog_id > 0 && is_multisite() ? get_home_url( $blog_id ) : home_url();
	}
	$url = add_query_arg(
		array(
			'tab'   => 'review',
			'claim' => max( 0, $claim_id ),
		),
		trailingslashit( $studio )
	);

	/**
	 * Filters the Studio deep link to one team claim.
	 *
	 * @param string $url      Deep link.
	 * @param int    $claim_id Claim ID.
	 */
	return (string) apply_filters( 'extrachill_team_claim_review_url', $url, $claim_id );
}

/**
 * Address that receives new-claim notices when the team channel can't.
 *
 * @return string Email address, or '' when none is configured.
 */
function ec_users_team_claims_review_email(): string {
	$default = (string) get_site_option( 'admin_email', (string) get_option( 'admin_email' ) );

	/**
	 * Filters the address new-claim notices fall back to.
	 *
	 * @param string $email Default: the network admin email.
	 */
	$email = (string) apply_filters( 'extrachill_team_claims_review_email', $default );
	return is_email( $email ) ? $email : '';
}

/**
 * Example link for one tool listed in a claim approval email.
 *
 * @param string $tool Tool key, e.g. `link_page`.
 * @return string URL, or '' when the tool has no example.
 */
function ec_users_team_claim_example_url( string $tool ): string {
	/**
	 * Filters the example links shown in claim approval emails.
	 *
	 * Artist tools: `shows`, `discovery`, `link_page`, `merch`, `profile`.
	 * Venue tools: `events`, `booking`, `door`, `tickets`.
	 *
	 * @param array<string,string> $links Tool key => example URL.
	 */
	$links = apply_filters( 'extrachill_team_claim_example_links', array( 'link_page' => 'https://extrachill.link/gavin-hamilton' ) );
	$url   = is_array( $links ) ? ( $links[ $tool ] ?? '' ) : '';
	return is_string( $url ) ? $url : '';
}
