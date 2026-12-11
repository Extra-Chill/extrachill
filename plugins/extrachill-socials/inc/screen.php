<?php
/**
 * Private, server-rendered Social Media screen with the Short Links team picker pattern.
 *
 * @package ExtraChillSocials
 */

defined( 'ABSPATH' ) || exit;

/** Link to the network's Social Media screen from any team manager. */
function ec_socials_screen_url( string $type = '', int $id = 0 ): string {
	$args = array( 'team_socials' => '1' );
	if ( ec_socials_team_to_owner( $type, $id ) ) {
		$args += array( 'team_type' => $type, 'team_id' => $id );
	}
	return add_query_arg( $args, get_home_url( ec_socials_campaign_blog_id(), '/' ) );
}

/** Select only from the current actor's teams and handle nonce-protected forms. */
function ec_socials_render_screen(): void {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- GET only selects an authorized team/account.
	if ( '1' !== ( $_GET['team_socials'] ?? '' ) || get_current_blog_id() !== ec_socials_campaign_blog_id() ) {
		return;
	}
	nocache_headers();
	status_header( 200 );
	add_filter( 'wp_robots', 'wp_robots_no_robots' );
	add_filter( 'pre_get_document_title', static fn() => __( 'Social Media', 'extrachill-socials' ) );
	$teams = ec_socials_user_teams();
	$type  = isset( $_GET['team_type'] ) && is_string( $_GET['team_type'] ) ? sanitize_key( wp_unslash( $_GET['team_type'] ) ) : '';
	$id    = isset( $_GET['team_id'] ) && is_string( $_GET['team_id'] ) ? absint( $_GET['team_id'] ) : 0;
	if ( isset( $_GET['team'] ) && is_string( $_GET['team'] ) ) {
		$selection = explode( ':', sanitize_text_field( wp_unslash( $_GET['team'] ) ), 2 );
		$type      = $selection[0];
		$id        = (int) ( $selection[1] ?? 0 );
	}
	$ref   = isset( $_GET['account'] ) && is_string( $_GET['account'] ) ? sanitize_text_field( wp_unslash( $_GET['account'] ) ) : '';
	// phpcs:enable WordPress.Security.NonceVerification.Recommended
	$team = array( 'team_type' => $type, 'team_id' => $id );
	if ( ! in_array( $team, $teams, true ) ) {
		$team = $teams[0] ?? null;
	}
	$supported = ec_socials_campaigns_supported();
	$error     = null;
	$items     = array();
	$accounts  = array();
	$posts     = array();
	$links     = array();
	if ( $team ) {
		if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			$error = ec_socials_screen_submit( $team );
			if ( ! is_wp_error( $error ) ) {
				wp_safe_redirect( ec_socials_screen_url( $team['team_type'], $team['team_id'] ), 303 );
				exit;
			}
		}
		$list = ec_socials_campaign_execute( 'campaigns-list', $team );
		if ( ! is_wp_error( $list ) ) {
			$items = $list['items'];
		}
		$accounts = ec_socials_team_accounts( $team['team_type'], $team['team_id'] );
		$refs     = array_column( $accounts, 'account_ref' );
		$ref      = in_array( $ref, $refs, true ) ? $ref : ( $refs[0] ?? '' );
		if ( $supported && '' !== $ref ) {
			$posts = ec_socials_campaign_execute( 'recent-posts', $team + array( 'account' => $ref ) );
			$links = ec_socials_campaign_short_links( $team['team_type'], $team['team_id'] );
		}
	}
	get_header();
	require dirname( __DIR__ ) . '/templates/social-media.php';
	get_footer();
	exit;
}

/** Forward form fields through the same allow-list and guards as API callers. */
function ec_socials_screen_submit( array $team ): array|WP_Error {
	check_admin_referer( 'ec_socials_' . $team['team_type'] . '_' . $team['team_id'] );
	// Preserve unknown fields for schema rejection. Known values are validated by the campaign executor.
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated as an object by the executor.
	$input     = wp_unslash( $_POST );
	$operation = $input['operation'] ?? '';
	unset( $input['operation'], $input['_wpnonce'], $input['_wp_http_referer'] );
	if ( ! in_array( $operation, array( 'campaigns-save', 'campaigns-disable' ), true ) ) {
		return new WP_Error( 'ec_socials_invalid_operation', __( 'Unknown campaign action.', 'extrachill-socials' ), array( 'status' => 400 ) );
	}
	if ( '' === ( $input['short_link_id'] ?? null ) ) {
		unset( $input['short_link_id'] );
	}
	return ec_socials_campaign_execute( $operation, $team + $input );
}

/** Use only a team-aware connection URL supplied by a configured integration. */
function ec_socials_team_connect_url( array $team ): string {
	$provider = ec_socials_auth_providers()['instagram'] ?? null;
	if ( ! is_callable( array( $provider, 'list_named_accounts' ) ) || true !== ec_socials_team_can_add_account( $team['team_type'], $team['team_id'] ) ) {
		return '';
	}
	// An unscoped provider authorization URL would connect the site account.
	return (string) apply_filters( 'ec_socials_instagram_team_connect_url', '', $team, $provider );
}
