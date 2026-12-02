<?php
/**
 * Stripe Express account prefill.
 *
 * What Extra Chill already knows about a seller and the acting user, passed
 * to Account::create() so Stripe onboarding skips those screens. Used only
 * when the account is first created (extrachill_shop_create_seller_stripe_account()).
 *
 * @package ExtraChillShop
 */

defined( 'ABSPATH' ) || exit;

/**
 * Merchant category code for seller accounts: 5699, Miscellaneous Apparel
 * and Accessory Shops. Seller merch is mostly shirts, hoodies, hats and
 * similar wearables, plus small accessories (stickers, patches, pins) that
 * card networks file under the same apparel/accessory category. Record
 * stores (5735) would fit only the vinyl and CDs, and the general
 * merchandise codes read as a department store.
 */
const EXTRACHILL_SHOP_SELLER_MCC = '5699';

/**
 * The acting user's email and name, as Stripe onboarding prefill.
 *
 * @return array{email: string, first_name: string, last_name: string}
 */
function extrachill_shop_stripe_account_acting_user(): array {
	$user = get_userdata( get_current_user_id() );
	if ( ! $user ) {
		return array(
			'email'      => '',
			'first_name' => '',
			'last_name'  => '',
		);
	}
	return array(
		'email'      => (string) $user->user_email,
		'first_name' => (string) get_user_meta( (int) $user->ID, 'first_name', true ),
		'last_name'  => (string) get_user_meta( (int) $user->ID, 'last_name', true ),
	);
}

/**
 * Express account creation fields Extra Chill already knows, so Stripe
 * onboarding skips the screens that ask for them: the acting user's email,
 * an artist's first and last name (individual accounts only), and the
 * business profile (the seller's public page, what they sell and the
 * merchant category). Empty values are left out for Stripe to ask.
 *
 * @param bool  $is_artist Whether the seller is an artist (individual account).
 * @param array $canonical Canonical seller identity (`url` is the public page).
 * @param array $user      `email`, `first_name`, `last_name` of the acting user.
 * @return array Stripe Account::create() parameters.
 */
function extrachill_shop_stripe_account_prefill( bool $is_artist, array $canonical, array $user ): array {
	$params = array();
	$email  = trim( (string) ( $user['email'] ?? '' ) );
	if ( '' !== $email && is_email( $email ) ) {
		$params['email'] = $email;
	}

	$profile = array(
		'mcc'                 => EXTRACHILL_SHOP_SELLER_MCC,
		'product_description' => 'Merch sold through Extra Chill',
	);
	$url     = trim( (string) ( $canonical['url'] ?? '' ) );
	// Stripe rejects URLs it cannot reach publicly; only send real https pages.
	if ( 'https' === strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) && '' !== (string) wp_parse_url( $url, PHP_URL_HOST ) ) {
		$profile['url'] = $url;
	}
	$name = trim( (string) ( $canonical['name'] ?? '' ) );
	if ( '' !== $name ) {
		$profile['name'] = $name;
	}
	$params['business_profile'] = $profile;

	// `individual` is only valid on individual accounts (artists).
	if ( $is_artist ) {
		$individual = array();
		foreach ( array( 'first_name', 'last_name' ) as $field ) {
			$value = trim( (string) ( $user[ $field ] ?? '' ) );
			if ( '' !== $value ) {
				$individual[ $field ] = $value;
			}
		}
		if ( isset( $params['email'] ) ) {
			$individual['email'] = $email;
		}
		if ( $individual ) {
			$params['individual'] = $individual;
		}
	}
	return $params;
}
