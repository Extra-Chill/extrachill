<?php
/**
 * Private handoff of an authorized campaign to the Newsletter site.
 *
 * POST /extrachill/v1/newsletter/internal/delegated-campaign
 *
 * Other sites call this with a short-lived signed token. extrachill-newsletter
 * owns the token, its verification and the campaign
 * (inc/core/delegated-campaign-dispatch.php).
 *
 * @package ExtraChillAPI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'extrachill_api_register_routes', 'extrachill_api_register_newsletter_delegated_campaign_route' );

/** Register the handoff on the Newsletter site only. */
function extrachill_api_register_newsletter_delegated_campaign_route() {
	if ( get_current_blog_id() !== (int) ec_get_blog_id( 'newsletter' ) ) {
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
