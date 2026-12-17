<?php
/**
 * Stripe Connect Core Functions
 *
 * Handles Stripe API initialization, Express account creation, and account management
 * for the seller marketplace. Merch and tickets are direct charges on the
 * seller's connected account, with the platform commission taken as an
 * application fee.
 *
 * API keys are configured via Network Admin > Extra Chill Network > Payments.
 *
 * @package ExtraChillShop
 * @since 0.2.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Initialize Stripe API client.
 *
 * Sets the API key from the network commerce credential store.
 *
 * @return bool True if initialized successfully.
 */
function extrachill_shop_stripe_init() {
	static $initialized = false;

	if ( $initialized ) {
		return true;
	}

	$secret_key = ec_commerce_credential( 'stripe', 'secret_key' );

	if ( empty( $secret_key ) ) {
		return false;
	}

	// Ensure Composer autoloader is loaded.
	$autoloader = EXTRACHILL_SHOP_PLUGIN_DIR . 'vendor/autoload.php';
	if ( ! file_exists( $autoloader ) ) {
		return false;
	}

	require_once $autoloader;

	\Stripe\Stripe::setApiKey( $secret_key );
	\Stripe\Stripe::setApiVersion( '2023-10-16' );

	$initialized = true;
	return true;
}

/**
 * Create (or return) the Stripe Express connected account for a seller.
 *
 * Artists keep their existing account shape (individual business type and
 * `artist_reference` metadata). Venues and promoters choose their business
 * type during Stripe onboarding.
 *
 * @param mixed $seller Seller reference { type: artist|venue|promoter, id }.
 * @return array{success: bool, account_id?: string, error?: string}
 */
function extrachill_shop_create_seller_stripe_account( $seller ) {
	if ( ! extrachill_shop_stripe_init() ) {
		return array(
			'success' => false,
			'error'   => 'Payouts are not configured.',
		);
	}

	$is_artist = is_array( $seller ) && 'artist' === ( $seller['type'] ?? '' );
	$seller    = extrachill_shop_validate_seller_ref( $seller );
	if ( is_wp_error( $seller ) ) {
		return array(
			'success' => false,
			'error'   => $is_artist ? 'Artist profile ID is required.' : 'A valid seller is required.',
		);
	}

	$canonical = extrachill_shop_get_canonical_seller( $seller );
	if ( is_wp_error( $canonical ) ) {
		return array(
			'success' => false,
			'error'   => $is_artist ? 'Artist profile not found.' : 'Seller not found.',
		);
	}

	$existing = extrachill_shop_get_seller_stripe_account_record( $seller );
	if ( $existing ) {
		return array(
			'success'    => true,
			'account_id' => $existing['account_id'],
		);
	}

	$params = array(
		'type'         => 'express',
		'capabilities' => array(
			'card_payments' => array( 'requested' => true ),
			'transfers'     => array( 'requested' => true ),
		),
	);
	if ( $is_artist ) {
		$params['business_type'] = 'individual';
		$params['metadata']      = array(
			'artist_reference' => 'artist:' . $seller['id'],
			'platform'         => 'extrachill',
		);
	} else {
		$params['metadata'] = array(
			'seller_reference' => $seller['type'] . ':' . $seller['id'],
			'platform'         => 'extrachill',
		);
	}
	// What we already know, so Stripe onboarding can skip those screens.
	$params = array_merge( $params, extrachill_shop_stripe_account_prefill( $is_artist, $canonical, extrachill_shop_stripe_account_acting_user() ) );

	try {
		$account = \Stripe\Account::create( $params );
	} catch ( \Stripe\Exception\ApiErrorException $e ) {
		return array(
			'success' => false,
			'error'   => $e->getMessage(),
		);
	}

	// The record keeps who pays card processing (`controller.fees.payer`;
	// Express accounts report the platform), which sets the ticket application fee.
	if ( ! extrachill_shop_set_seller_stripe_account_record( $seller, extrachill_shop_new_stripe_account_record( $account ) ) ) {
		return array(
			'success' => false,
			'error'   => 'The payout account could not be saved.',
		);
	}

	return array(
		'success'    => true,
		'account_id' => $account->id,
	);
}

/**
 * Create an Account Link for Stripe Express onboarding or dashboard access.
 *
 * @param string     $account_id Stripe connected account ID.
 * @param string     $type       Link type: 'account_onboarding' or 'account_update'.
 * @param array|null $seller     Optional seller reference to return to in the shop manager.
 *                               Onboarding links require it, and require the
 *                               acting user's current Seller Agreement acceptance.
 * @param string     $return_to  Optional validated network URL to return to after onboarding.
 * @return array{success: bool, url?: string, error?: string, code?: string}
 */
function extrachill_shop_create_account_link( $account_id, $type = 'account_onboarding', $seller = null, string $return_to = '' ) {
	if ( 'account_onboarding' === $type
		&& ( ! is_array( $seller ) || ! extrachill_shop_has_accepted_seller_agreement( $seller, get_current_user_id() ) ) ) {
		return array(
			'success' => false,
			'code'    => 'seller_agreement_required',
			'error'   => extrachill_shop_seller_agreement_required_error()->get_error_message(),
		);
	}

	if ( ! extrachill_shop_stripe_init() ) {
		return array(
			'success' => false,
			'error'   => 'Payouts are not configured.',
		);
	}

	$manager_url = extrachill_shop_get_shop_manager_url( is_array( $seller ) ? $seller : null );
	if ( '' === $manager_url ) {
		return array(
			'success' => false,
			'error'   => 'Shop manager URL is not available.',
		);
	}

	$payments_url = add_query_arg( 'tab', 'payments', $manager_url );
	$return_url   = '' !== $return_to ? $return_to : $payments_url;
	$refresh_args = array( 'stripe_refresh' => '1' );
	if ( '' !== $return_to ) {
		$refresh_args['return_to'] = rawurlencode( $return_to );
	}
	$refresh_url = add_query_arg( $refresh_args, $payments_url );

	try {
		$account_link = \Stripe\AccountLink::create(
			array(
				'account'     => $account_id,
				'refresh_url' => $refresh_url,
				'return_url'  => $return_url,
				'type'        => $type,
			)
		);

		return array(
			'success' => true,
			'url'     => $account_link->url,
		);

	} catch ( \Stripe\Exception\ApiErrorException $e ) {
		return array(
			'success' => false,
			'error'   => $e->getMessage(),
		);
	}
}

/**
 * Create a login link to the Stripe Express dashboard.
 *
 * @param string $account_id Stripe connected account ID.
 * @return array{success: bool, url?: string, error?: string}
 */
function extrachill_shop_create_dashboard_link( $account_id ) {
	if ( ! extrachill_shop_stripe_init() ) {
		return array(
			'success' => false,
			'error'   => 'Payouts are not configured.',
		);
	}

	try {
		$login_link = \Stripe\Account::createLoginLink( $account_id );

		return array(
			'success' => true,
			'url'     => $login_link->url,
		);

	} catch ( \Stripe\Exception\ApiErrorException $e ) {
		return array(
			'success' => false,
			'error'   => $e->getMessage(),
		);
	}
}

/**
 * Get account status from Stripe API and update local cache.
 *
 * @param string $account_id Stripe connected account ID.
 * @return array{success: bool, status?: string, can_receive_payments?: bool, fee_payer?: string, error?: string}
 */
function extrachill_shop_get_account_status( $account_id ) {
	if ( ! extrachill_shop_stripe_init() ) {
		return array(
			'success' => false,
			'error'   => 'Payouts are not configured.',
		);
	}

	try {
		$account = \Stripe\Account::retrieve( $account_id );

		$status = 'pending';
		if ( $account->charges_enabled && $account->payouts_enabled ) {
			$status = 'active';
		} elseif ( $account->details_submitted ) {
			$status = 'restricted';
		}

		$can_receive_payments = $account->charges_enabled && $account->payouts_enabled;

		return array(
			'success'              => true,
			'status'               => $status,
			'can_receive_payments' => $can_receive_payments,
			'charges_enabled'      => $account->charges_enabled,
			'payouts_enabled'      => $account->payouts_enabled,
			'details_submitted'    => $account->details_submitted,
			'fee_payer'            => extrachill_shop_stripe_fee_payer( $account ),
		);

	} catch ( \Stripe\Exception\ApiErrorException $e ) {
		return array(
			'success' => false,
			'error'   => $e->getMessage(),
		);
	}
}
