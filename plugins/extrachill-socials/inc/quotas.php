<?php
/**
 * Team-wide connected account and active keyword-DM limits.
 *
 * @package ExtraChillSocials
 */

use ExtraChill\Users\Teams\TeamMembershipRepository;

defined( 'ABSPATH' ) || exit;

/** Any active supporter on the roster unlocks the team. */
function ec_socials_team_has_supporter( string $team_type, int $team_id ): bool {
	if ( ! ec_socials_team_to_owner( $team_type, $team_id ) || ! function_exists( 'ec_is_supporter' ) ) {
		return false;
	}
	$rows = ( new TeamMembershipRepository() )->select(
		$team_type,
		array(
			'term'   => $team_id,
			'status' => TeamMembershipRepository::STATUS_ACTIVE,
		),
		'id ASC'
	);
	foreach ( $rows as $row ) {
		if ( ec_is_supporter( (int) $row['user_id'] ) ) {
			return true;
		}
	}
	return false;
}

/** Limits for 'account' and 'campaign'; zero is unlimited. */
function ec_socials_team_quota( string $kind, string $team_type, int $team_id ): int {
	$quota = ec_socials_team_has_supporter( $team_type, $team_id ) ? 0 : 1;
	return max( 0, (int) apply_filters( 'ec_socials_team_quota', $quota, $kind, $team_type, $team_id ) );
}

/** Connected account count across platforms (not one allowance per platform). */
function ec_socials_team_account_usage( string $team_type, int $team_id ): int {
	return count( ec_socials_team_accounts( $team_type, $team_id, '' ) );
}

/** Quota gate for a new account; pass the target ref to allow reconnects. */
function ec_socials_team_can_add_account( string $team_type, int $team_id, string $platform = 'instagram', string $account_ref = '' ): true|WP_Error {
	if ( ! ec_socials_team_to_owner( $team_type, $team_id ) ) {
		return ec_socials_invalid_team_error();
	}
	$provider = ec_socials_auth_providers()[ $platform ] ?? null;
	if ( ! is_callable( array( $provider, 'list_named_accounts' ) ) ) {
		return new WP_Error(
			'ec_socials_account_listing_unavailable',
			__( 'Team accounts are not available for this platform yet.', 'extrachill-socials' ),
			array( 'status' => 403 )
		);
	}
	$quota = ec_socials_team_quota( 'account', $team_type, $team_id );
	if ( 0 === $quota ) {
		return true;
	}
	$accounts = ec_socials_team_accounts( $team_type, $team_id, '' );
	foreach ( $accounts as $account ) {
		if ( $account_ref === $account['account_ref'] && $platform === $account['platform'] ) {
			return true;
		}
	}
	return count( $accounts ) < $quota ? true : new WP_Error(
		'ec_socials_account_quota',
		__( 'This team has reached its connected account limit. Become an Extra Chill supporter to connect more accounts.', 'extrachill-socials' ),
		array( 'status' => 403 )
	);
}

/** Quota gate for enabling a campaign; edits of an active campaign are exempt. */
function ec_socials_team_can_enable_campaign( string $team_type, int $team_id, string $account_ref = '', string $media_id = '' ): true|WP_Error {
	if ( ! ec_socials_team_to_owner( $team_type, $team_id ) ) {
		return ec_socials_invalid_team_error();
	}
	$quota = ec_socials_team_quota( 'campaign', $team_type, $team_id );
	if ( 0 === $quota ) {
		return true;
	}
	$campaigns = ec_socials_team_campaigns( $team_type, $team_id );
	if ( ! empty( $campaigns[ get_current_blog_id() ][ $account_ref . ':' . $media_id ]['enabled'] ) ) {
		return true;
	}
	return ec_socials_team_campaign_usage( $team_type, $team_id ) < $quota ? true : new WP_Error(
		'ec_socials_campaign_quota',
		__( 'This team has reached its active campaign limit. Become an Extra Chill supporter to enable more campaigns.', 'extrachill-socials' ),
		array( 'status' => 403 )
	);
}

/** Reject malformed team identifiers without changing other owners' policy. */
function ec_socials_invalid_team_error(): WP_Error {
	return new WP_Error( 'ec_socials_invalid_team', __( 'A valid Extra Chill team account is required.', 'extrachill-socials' ), array( 'status' => 403 ) );
}

/** Before connecting an authorized account: ($allowed, $platform, $account_ref). */
function ec_socials_filter_add_account( $allowed, string $platform, string $account_ref ) {
	if ( true !== $allowed || ! ec_socials_owns_owner_type( explode( ':', $account_ref, 2 )[0] ) ) {
		return $allowed;
	}
	$account = ec_socials_parse_account_ref( $account_ref );
	return $account ? ec_socials_team_can_add_account( $account['team_type'], $account['team_id'], $platform, $account_ref ) : ec_socials_invalid_team_error();
}

/** Before enabling an authorized campaign: ($allowed, $platform, $account_ref, $media_id). */
function ec_socials_filter_enable_keyword_dm( $allowed, string $platform, string $account_ref, string $media_id ) {
	if ( true !== $allowed || 'instagram' !== $platform || ! ec_socials_owns_owner_type( explode( ':', $account_ref, 2 )[0] ) ) {
		return $allowed;
	}
	$account = ec_socials_parse_account_ref( $account_ref );
	return $account ? ec_socials_team_can_enable_campaign( $account['team_type'], $account['team_id'], $account_ref, trim( $media_id ) ) : ec_socials_invalid_team_error();
}
