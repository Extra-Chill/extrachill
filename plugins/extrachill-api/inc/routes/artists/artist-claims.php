<?php
/**
 * Artist Claims REST API Endpoint
 *
 * POST /wp-json/extrachill/v1/artist-claims - Submit a "Claim this artist" claim
 *
 * Thin transport bridge for the claim form on Events artist pages
 * (extrachill#2334). The claim ability `extrachill/submit-artist-claim` is
 * registered by extrachill-artist-platform, which is active only on the
 * artist site, so the Events host cannot serve it from /wp-abilities/v1.
 * This route forwards `{artist_term_id, evidence_url}` to the artist site's
 * ability run endpoint under the current user. The owner-site ability stays
 * authoritative for validation, claimability and permissions; its error
 * status (401, 400, 409, ...) is preserved.
 *
 * @package ExtraChillAPI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'extrachill_api_register_routes', 'extrachill_api_register_artist_claims_route' );

/** The owner-site ability the bridge forwards to. */
const EXTRACHILL_API_ARTIST_CLAIM_SUBMIT_ABILITY = 'extrachill/submit-artist-claim';

/**
 * Register the artist claims bridge route.
 */
function extrachill_api_register_artist_claims_route() {
	register_rest_route(
		'extrachill/v1',
		'/artist-claims',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'extrachill_api_artist_claims_submit',
			'permission_callback' => 'extrachill_api_artist_claims_permission',
			'args'                => array(
				'artist_term_id' => array(
					'required' => true,
					'type'     => 'integer',
					'minimum'  => 1,
				),
				'evidence_url'   => array(
					'type'      => 'string',
					'maxLength' => 500,
				),
			),
		)
	);
}

/**
 * Permission check: any logged-in user may file a claim.
 *
 * @return true|WP_Error
 */
function extrachill_api_artist_claims_permission() {
	if ( get_current_user_id() > 0 ) {
		return true;
	}
	return new WP_Error(
		'artist_claim_login_required',
		__( 'Log in to claim this artist.', 'extrachill-api' ),
		array( 'status' => 401 )
	);
}

/**
 * The owner-site request for one claim submission.
 *
 * @param int    $artist_term_id Events artist term ID.
 * @param string $evidence_url   Optional evidence URL.
 * @return array{site: string, method: string, path: string, args: array}
 */
function extrachill_api_artist_claims_target( int $artist_term_id, string $evidence_url = '' ): array {
	$input = array( 'artist_term_id' => $artist_term_id );
	if ( '' !== $evidence_url ) {
		$input['evidence_url'] = $evidence_url;
	}
	return array(
		'site'   => 'artist',
		'method' => 'POST',
		'path'   => '/wp-abilities/v1/abilities/' . EXTRACHILL_API_ARTIST_CLAIM_SUBMIT_ABILITY . '/run',
		'args'   => array( 'body' => array( 'input' => $input ) ),
	);
}

/**
 * POST /artist-claims
 *
 * @param WP_REST_Request $request Request.
 * @return mixed|WP_Error Public claim or error (status preserved, e.g. 409 when already claimed).
 */
function extrachill_api_artist_claims_submit( WP_REST_Request $request ) {
	$target = extrachill_api_artist_claims_target(
		absint( $request->get_param( 'artist_term_id' ) ),
		trim( (string) $request->get_param( 'evidence_url' ) )
	);
	if ( ! function_exists( 'ec_cross_site_rest_request' ) ) {
		return new WP_Error( 'artist_claim_bridge_unavailable', __( 'Cross-site requests are unavailable.', 'extrachill-api' ), array( 'status' => 503 ) );
	}
	$result = ec_cross_site_rest_request( $target['site'], $target['method'], $target['path'], $target['args'] );
	return is_wp_error( $result ) ? extrachill_api_artist_claims_error( $result ) : $result;
}

/**
 * Keep the owner-site error code and status, without the loopback prefix.
 *
 * The HTTP loopback prefixes upstream messages with "Cross-site request to
 * <site> <path> failed: ". The claim form shows the message to the claimant,
 * so the ability's own message is restored.
 *
 * @param WP_Error $error Cross-site error.
 * @return WP_Error
 */
function extrachill_api_artist_claims_error( WP_Error $error ): WP_Error {
	$message = (string) $error->get_error_message();
	$message = (string) preg_replace( '/^Cross-site request to \S+ \S+ failed: /', '', $message );
	return new WP_Error( $error->get_error_code(), $message, $error->get_error_data() );
}
