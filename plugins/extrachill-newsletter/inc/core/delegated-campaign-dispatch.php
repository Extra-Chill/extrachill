<?php
/**
 * Private handoff from an authorized delegated task to Newsletter's runtime.
 *
 * @package ExtraChillNewsletter
 */

defined( 'ABSPATH' ) || exit;

const EXTRACHILL_NEWSLETTER_EXECUTE_ROUTE   = '/extrachill/v1/newsletter/internal/delegated-campaign';
const EXTRACHILL_NEWSLETTER_EXECUTE_PURPOSE = 'newsletter.delegated-campaign.execute';

add_filter( 'ec_cross_site_use_http_loopback', 'extrachill_newsletter_force_owner_bootstrap', 10, 4 );
add_action( 'rest_api_init', 'extrachill_newsletter_register_delegated_campaign_route' );

/** Force a fresh owner bootstrap, even when Newsletter is loaded on the worker. */
function extrachill_newsletter_force_owner_bootstrap( bool $use_http, string $site, string $method, string $path ): bool {
	return $use_http || ( 'newsletter' === $site && 'POST' === $method && EXTRACHILL_NEWSLETTER_EXECUTE_ROUTE === $path );
}

/** Dispatch after the workflow has verified the initiator's domain authority. */
function extrachill_newsletter_dispatch_delegated_campaign( array $input, string $operation_ref ): array {
	$token = extrachill_sign( EXTRACHILL_NEWSLETTER_EXECUTE_PURPOSE, array(
		'input'         => $input,
		'operation_ref' => $operation_ref,
	), 60 );
	if ( '' === $token ) {
		return extrachill_newsletter_delegated_campaign_result( 'failed', null, null, 'newsletter_campaign_owner_unavailable' );
	}

	$result    = ec_cross_site_rest_request(
		'newsletter',
		'POST',
		EXTRACHILL_NEWSLETTER_EXECUTE_ROUTE,
		array( 'body' => array( 'token' => $token ) )
	);
	$validated = is_array( $result ) ? extrachill_newsletter_sanitize_delegated_campaign_result( $result ) : null;

	// A lost response is not evidence of failure before effects. Do not mark it safe to retry.
	return $validated ?? extrachill_newsletter_delegated_campaign_result( 'failed', null, null, 'newsletter_campaign_reconciliation_required' );
}

/** Register the private endpoint on the Newsletter site only. */
function extrachill_newsletter_register_delegated_campaign_route(): void {
	if ( ! is_newsletter_site() ) {
		return;
	}

	register_rest_route(
		'extrachill/v1',
		'/newsletter/internal/delegated-campaign',
		array(
			'methods'             => 'POST',
			'permission_callback' => static fn( WP_REST_Request $request ): bool => null !== extrachill_newsletter_delegated_dispatch_claims( $request ),
			'callback'            => 'extrachill_newsletter_receive_delegated_campaign',
		)
	);
}

/** Verify the short-lived handoff and accept only its signed input. */
function extrachill_newsletter_delegated_dispatch_claims( WP_REST_Request $request ): ?array {
	$token = $request->get_json_params()['token'] ?? null;
	return is_string( $token ) ? extrachill_verify( EXTRACHILL_NEWSLETTER_EXECUTE_PURPOSE, $token ) : null;
}

/** Invoke the owner with no worker-side registration or blog switch. */
function extrachill_newsletter_receive_delegated_campaign( WP_REST_Request $request ) {
	$claims        = extrachill_newsletter_delegated_dispatch_claims( $request );
	$operation_ref = $claims['operation_ref'] ?? null;
	if ( ! is_newsletter_site() || ! is_string( $operation_ref ) || ( '' !== $operation_ref && ! preg_match( '/^dop_[a-f0-9]{64}$/D', $operation_ref ) ) ) {
		return new WP_Error( 'newsletter_campaign_forbidden', 'The delegated campaign is not authorized.', array( 'status' => 403 ) );
	}

	return extrachill_newsletter_execute_delegated_campaign( $claims['input'] ?? null, $operation_ref );
}
