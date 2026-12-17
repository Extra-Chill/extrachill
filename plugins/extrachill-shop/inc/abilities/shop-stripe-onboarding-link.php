<?php
/**
 * Ability: extrachill/shop-stripe-onboarding-link
 *
 * Generate a Stripe Connect onboarding link for a seller. Creates
 * the Stripe account if it doesn't exist yet. The acting user must have
 * accepted the current Seller Agreement for the seller first. Agent transports
 * require a human confirmation; the web Payments tab submits a checkbox.
 * Access is decided by `extrachill_shop_can_manage_seller()` through
 * `extrachill_shop_authorize_seller_input()`.
 * Canonical implementation — the REST route in extrachill-api refactors
 * to a thin shim that delegates here.
 *
 * @package ExtraChillShop
 * @since   0.7.0
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

add_action( 'wp_abilities_api_init', 'extrachill_shop_register_stripe_onboarding_link_ability' );

/**
 * Register the shop-stripe-onboarding-link ability.
 */
function extrachill_shop_register_stripe_onboarding_link_ability(): void {

	wp_register_ability(
		'extrachill/shop-stripe-onboarding-link',
		array(
			'label'               => __( 'Stripe Onboarding Link', 'extrachill-shop' ),
			'description'         => __( 'Generate a Stripe Connect onboarding link for a seller (artist, venue, or promoter). Creates the account if needed. Requires the acting user to accept the current Seller Agreement for the seller through a human confirmation form or the web Payments tab.', 'extrachill-shop' ),
			'category'            => 'extrachill-shop',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'seller'                  => extrachill_shop_seller_input_schema(),
					'return_to'               => array( 'type' => 'string' ),
					'accept_seller_agreement' => array(
						'type'        => 'boolean',
						'description' => 'Web Payments tab checkbox only. Ignored by agent transports: use the human confirmation form, or accept in the web Payments tab.',
					),
				),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'success'                  => array( 'type' => 'boolean' ),
					'url'                      => array( 'type' => 'string' ),
					'seller_agreement_version' => array( 'type' => 'string' ),
				),
			),
			'execute_callback'    => 'extrachill_shop_ability_stripe_onboarding_link',
			'permission_callback' => 'extrachill_shop_authorize_seller_input',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => false,
					'idempotent'  => false,
					'destructive' => false,
				),
			),
		)
	);
}

/** Keep direct calls and the browser Payments shim, not generic REST executors. */
function extrachill_shop_can_submit_web_seller_acceptance(): bool {
	$request = function_exists( 'ec_cross_site_current_rest_request' ) ? ec_cross_site_current_rest_request() : null;
	if ( ! $request ) {
		return ! ( defined( 'REST_REQUEST' ) && REST_REQUEST );
	}
	return '/extrachill/v1/shop/stripe-connect/onboarding-link' === untrailingslashit( $request->get_route() )
		&& '' !== wp_get_session_token()
		&& (bool) wp_verify_nonce( $request->get_header( 'X-WP-Nonce' ), 'wp_rest' );
}

/**
 * Generate a Stripe onboarding link for the seller.
 *
 * Refuses with `seller_agreement_required` until the acting user has
 * accepted the current Seller Agreement for the seller. No Stripe account is
 * created before acceptance.
 *
 * @param array $input Ability input.
 * @return array|WP_Error
 */
function extrachill_shop_ability_stripe_onboarding_link( array $input ): array|WP_Error {
	$seller = extrachill_shop_seller_from_input( $input );
	if ( is_wp_error( $seller ) ) {
		return $seller;
	}

	$return_to = trim( $input['return_to'] ?? '' );
	if ( '' !== $return_to && ! extrachill_shop_is_onboarding_return_url( $return_to ) ) {
		return new WP_Error( 'invalid_return_url', __( 'The return page must be on Extra Chill.', 'extrachill-shop' ), array( 'status' => 400 ) );
	}

	$user_id = get_current_user_id();
	$context = function_exists( 'ec_human_confirmation_context' ) ? ec_human_confirmation_context() : array();
	if ( $context ) {
		if ( ! function_exists( 'ec_human_confirmation_consume' )
			|| ! function_exists( 'ec_human_confirmation_digest' )
			|| ! function_exists( 'ec_human_confirmation_available' )
			|| ! function_exists( 'ec_human_confirmation_required' ) ) {
			return extrachill_shop_seller_agreement_required_error();
		}
		$version = extrachill_shop_legal_document( 'seller_agreement', 'version' );
		$grant   = ec_human_confirmation_consume(
			'seller_agreement',
			array(
				'ability' => 'extrachill/shop-stripe-onboarding-link',
				'input'   => ec_human_confirmation_digest( $input ),
				'version' => $version,
				'blog'    => (int) get_current_blog_id(),
			)
		);
		if ( $grant ) {
			$accepted = extrachill_shop_record_seller_agreement_acceptance( $seller, $user_id, $grant['channel'], $grant['reference'] );
			if ( is_wp_error( $accepted ) ) {
				return $accepted;
			}
		} elseif ( ! extrachill_shop_has_accepted_seller_agreement( $seller, $user_id ) && ec_human_confirmation_available() ) {
			return ec_human_confirmation_required(
				'seller_agreement',
				array(
					'title'   => __( 'Seller Agreement', 'extrachill-shop' ),
					'message' => __( 'Do you accept the current Seller Agreement for this seller?', 'extrachill-shop' ),
					'url'     => extrachill_shop_legal_document( 'seller_agreement', 'url' ),
					'version' => $version,
					'subject' => $seller,
				)
			);
		} elseif ( isset( $context['grant'] ) || ! empty( $context['invalid_handle'] ) ) {
			// A continuation with a stale or mismatched grant cannot run onboarding.
			return extrachill_shop_seller_agreement_required_error();
		}
	} elseif ( true === ( $input['accept_seller_agreement'] ?? false ) && extrachill_shop_can_submit_web_seller_acceptance() ) {
		$accepted = extrachill_shop_record_seller_agreement_acceptance( $seller, $user_id );
		if ( is_wp_error( $accepted ) ) {
			return $accepted;
		}
	}
	if ( ! extrachill_shop_has_accepted_seller_agreement( $seller, $user_id ) ) {
		return extrachill_shop_seller_agreement_required_error();
	}

	if ( ! function_exists( 'extrachill_shop_create_seller_stripe_account' ) ) {
		return new WP_Error( 'stripe_not_available', 'Payouts are not available right now.', array( 'status' => 500 ) );
	}

	$result = extrachill_shop_create_seller_stripe_account( $seller );
	if ( ! $result['success'] ) {
		return new WP_Error( 'stripe_account_creation_failed', $result['error'] ?? 'The payout account could not be created.', array( 'status' => 500 ) );
	}

	$account_id = (string) ( $result['account_id'] ?? '' );

	if ( ! function_exists( 'extrachill_shop_create_account_link' ) ) {
		return new WP_Error( 'stripe_not_available', 'Payouts are not available right now.', array( 'status' => 500 ) );
	}

	$link_result = extrachill_shop_create_account_link( $account_id, 'account_onboarding', $seller, $return_to );

	if ( ! $link_result['success'] ) {
		if ( 'seller_agreement_required' === ( $link_result['code'] ?? '' ) ) {
			return extrachill_shop_seller_agreement_required_error();
		}
		return new WP_Error( 'stripe_link_creation_failed', $link_result['error'] ?? 'The payout setup link could not be created.', array( 'status' => 500 ) );
	}

	return array(
		'success'                  => true,
		'url'                      => (string) ( $link_result['url'] ?? '' ),
		'seller_agreement_version' => extrachill_shop_legal_document( 'seller_agreement', 'version' ),
	);
}

/**
 * Allow only absolute web URLs on known network hosts for Stripe's return.
 *
 * @param string $url Candidate return URL.
 */
function extrachill_shop_is_onboarding_return_url( string $url ): bool {
	if ( strlen( $url ) > 2000 || str_contains( $url, '\\' ) || ! filter_var( $url, FILTER_VALIDATE_URL ) ) {
		return false;
	}
	$parts = wp_parse_url( $url );
	if ( ! is_array( $parts ) || ! in_array( strtolower( $parts['scheme'] ?? '' ), array( 'http', 'https' ), true ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
		return false;
	}
	$scheme = strtolower( $parts['scheme'] );
	if ( isset( $parts['port'] ) && ( 'https' === $scheme ? 443 : 80 ) !== $parts['port'] ) {
		return false;
	}
	$hosts   = function_exists( 'ec_get_allowed_redirect_hosts' ) ? ec_get_allowed_redirect_hosts() : array();
	$hosts[] = (string) wp_parse_url( home_url(), PHP_URL_HOST );
	return in_array( strtolower( $parts['host'] ?? '' ), array_map( 'strtolower', array_filter( $hosts ) ), true );
}
