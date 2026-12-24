<?php
/**
 * Network ownership index for the site-local Data Machine campaign store.
 *
 * @package ExtraChillSocials
 */

defined( 'ABSPATH' ) || exit;

const EC_SOCIALS_KEYWORD_DM_OPTION = 'datamachine_socials_keyword_dm_media';

/** Build team-keyed mappings from persisted Socials configs, excluding legacy site accounts. */
function ec_socials_index_campaigns( array $configs ): array {
	$teams = array();
	foreach ( $configs as $config ) {
		if ( ! is_array( $config ) || ! is_string( $config['account'] ?? null ) || ! is_string( $config['media_id'] ?? null ) ) {
			continue;
		}
		$account_ref = $config['account'];
		$media_id    = $config['media_id'];
		$account     = ec_socials_parse_account_ref( $account_ref );
		if ( ! $account || ! preg_match( '/\A[A-Za-z0-9_]{1,64}\z/', $media_id ) ) {
			continue;
		}
		$scope = $account['owner_type'] . ':' . $account['owner_id'];
		$teams[ $scope ][ $account_ref . ':' . $media_id ] = array(
			'account_ref' => $account_ref,
			'media_id'    => $media_id,
			'enabled'     => ! empty( $config['enabled'] ),
		);
	}
	return $teams;
}

/** The option key encodes the team tuple and holds one slice per blog. */
function ec_socials_campaign_index_key( string $scope ): string {
	return 'ec_socials_campaigns_' . str_replace( ':', '_', $scope );
}

/** Refresh ownership after successful config writes, including disable and delete. */
function ec_socials_sync_campaign_index( array $before, array $after ): void {
	$previous = ec_socials_index_campaigns( $before );
	$current  = ec_socials_index_campaigns( $after );
	$blog_id  = get_current_blog_id();
	foreach ( array_keys( $current + $previous ) as $scope ) {
		$key   = ec_socials_campaign_index_key( $scope );
		$sites = (array) get_site_option( $key, array() );
		if ( isset( $current[ $scope ] ) ) {
			$sites[ $blog_id ] = $current[ $scope ];
		} else {
			unset( $sites[ $blog_id ] );
		}
		if ( $sites ) {
			update_site_option( $key, $sites );
		} else {
			delete_site_option( $key );
		}
	}
}

/** Handle the initial save of the site-local config option. */
function ec_socials_campaign_option_added( string $option, $value ): void {
	if ( EC_SOCIALS_KEYWORD_DM_OPTION === $option ) {
		ec_socials_sync_campaign_index( array(), (array) $value );
	}
}

/** Handle saves to an existing config option. */
function ec_socials_campaign_option_updated( $old_value, $value ): void {
	ec_socials_sync_campaign_index( (array) $old_value, (array) $value );
}

/** Capture the old rows before WordPress deletes the whole option. */
function ec_socials_campaign_option_deleting( string $option ): void {
	if ( EC_SOCIALS_KEYWORD_DM_OPTION !== $option ) {
		return;
	}
	$before = (array) get_option( $option, array() );
	$site   = get_current_blog_id();
	$hook   = 'delete_option_' . $option;
	$sync   = static function () use ( $before, $site, $hook, &$sync ): void {
		if ( $site === get_current_blog_id() ) {
			remove_action( $hook, $sync );
			ec_socials_sync_campaign_index( $before, array() );
		}
	};
	add_action( $hook, $sync );
}

/**
 * Read this team's ownership mappings, partitioned by blog ID.
 */
function ec_socials_team_campaigns( string $team_type, int $team_id ): array {
	$owner = ec_socials_team_to_owner( $team_type, $team_id );
	if ( ! $owner ) {
		return array();
	}
	$key = ec_socials_campaign_index_key( $owner['owner_type'] . ':' . $owner['owner_id'] );
	return (array) get_site_option( $key, array() );
}

/** Count this team's active keyword-DM campaigns across the network. */
function ec_socials_team_campaign_usage( string $team_type, int $team_id ): int {
	$used = 0;
	foreach ( ec_socials_team_campaigns( $team_type, $team_id ) as $campaigns ) {
		$used += count( array_filter( $campaigns, static fn( array $campaign ): bool => $campaign['enabled'] ) );
	}
	return $used;
}
