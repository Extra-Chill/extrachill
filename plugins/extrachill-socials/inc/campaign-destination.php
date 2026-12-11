<?php
/**
 * Team Short Links for comment-to-DM destinations.
 *
 * @package ExtraChillSocials
 */

defined( 'ABSPATH' ) || exit;

/** Read existing links at their storage site, scoped to the exact team. */
function ec_socials_campaign_short_links( string $type, int $id ): array|WP_Error {
	if ( ! ec_socials_can_manage_team( $type, $id, get_current_user_id() ) ) {
		return ec_socials_invalid_team_error();
	}
	$storage = function_exists( 'ec_get_blog_id' ) ? (int) ec_get_blog_id( 'link_pages' ) : 0;
	if ( ! $storage || ! function_exists( 'ec_managed_qr_team_posts' ) ) {
		return ec_socials_short_links_unavailable();
	}
	return ec_socials_on_blog(
		$storage,
		static function () use ( $type, $id ): array {
			ec_register_managed_qr_codes();
			return array_map( 'ec_managed_qr_present', ec_managed_qr_team_posts( $type, $id ) );
		}
	);
}

/** Report missing Short Links without silently switching to a direct link. */
function ec_socials_short_links_unavailable(): WP_Error {
	return new WP_Error( 'ec_socials_short_links_unavailable', __( 'Team Short Links are unavailable right now.', 'extrachill-socials' ), array( 'status' => 503 ) );
}

/** Accept complete HTTP(S) destinations only. */
function ec_socials_valid_destination( string $url ): bool {
	return false !== filter_var( $url, FILTER_VALIDATE_URL ) && in_array( strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ), array( 'http', 'https' ), true );
}

/** Default to a team Short Link unless a direct URL is explicitly requested. */
function ec_socials_campaign_destination_mode( array $input ): string {
	return $input['destination_mode'] ?? ( isset( $input['short_link_id'] ) ? 'existing' : 'create' );
}

/** Resolve a same-team Short Link (default) or an explicitly chosen direct URL. */
function ec_socials_campaign_destination( array $input ): string|WP_Error {
	$mode = ec_socials_campaign_destination_mode( $input );
	if ( 'existing' === $mode ) {
		$links = ec_socials_campaign_short_links( $input['team_type'], $input['team_id'] );
		if ( is_wp_error( $links ) ) {
			return $links;
		}
		foreach ( $links as $link ) {
			if ( (int) ( $input['short_link_id'] ?? 0 ) === (int) $link['id'] && ec_socials_valid_destination( $link['short_url'] ) ) {
				return $link['short_url'];
			}
		}
		return new WP_Error( 'ec_socials_short_link_not_found', __( 'Choose a Short Link owned by this team.', 'extrachill-socials' ), array( 'status' => 404 ) );
	}
	$url = trim( $input['destination_url'] ?? '' );
	if ( ! ec_socials_valid_destination( $url ) ) {
		return new WP_Error( 'ec_socials_invalid_destination', __( 'Enter a complete HTTP or HTTPS destination URL.', 'extrachill-socials' ), array( 'status' => 400 ) );
	}
	if ( 'direct' === $mode ) {
		return $url;
	}
	if ( ! function_exists( 'ec_managed_qr_execute' ) ) {
		return ec_socials_short_links_unavailable();
	}
	$link = ec_managed_qr_execute(
		'create',
		array(
			'team_type'   => $input['team_type'],
			'team_id'     => $input['team_id'],
			'destination' => $url,
			'label'       => trim( $input['title'] ?? '' ) ?: __( 'Instagram campaign', 'extrachill-socials' ),
		)
	);
	if ( is_wp_error( $link ) ) {
		return $link;
	}
	return ec_socials_valid_destination( $link['short_url'] ?? '' ) ? $link['short_url'] : ec_socials_short_links_unavailable();
}
