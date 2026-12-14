<?php
/**
 * Stripe Payment Method Domains for direct charges.
 *
 * @package ExtraChillShop
 */

defined( 'ABSPATH' ) || exit;

/** Hosts with an on-page wallet mount. Add a host here via the filter before deploying there. */
function extrachill_shop_payment_domain_hosts(): array {
	$hosts = apply_filters( 'extrachill_shop_payment_domain_hosts', array( 'shop.extrachill.com' ) );
	return array_unique( array_filter( array_map( 'strtolower', (array) $hosts ), static fn( $host ) => filter_var( $host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME ) && str_contains( $host, '.' ) ) );
}

/**
 * Ensure each domain is registered and enabled on this connected account, not the platform.
 *
 * @param string $account Connected Stripe account ID.
 * @param bool   $refresh Bypass the registration cache for a backfill.
 * @return true|WP_Error
 */
function extrachill_shop_register_payment_domains( string $account, bool $refresh = false ) {
	if ( ! extrachill_shop_stripe_init() ) {
		return new WP_Error( 'payment_domains_unavailable', 'Stripe is not configured.', array( 'status' => 503 ) );
	}
	$options = array( 'stripe_account' => $account );
	$key_id  = hash( 'sha256', (string) \Stripe\Stripe::getApiKey() );
	foreach ( extrachill_shop_payment_domain_hosts() as $host ) {
		$key = 'ec_shop_payment_domain_' . hash( 'sha256', $key_id . ':' . $account . ':' . $host );
		if ( ! $refresh && get_transient( $key ) ) {
			continue;
		}
		try {
			$matches = \Stripe\PaymentMethodDomain::all(
				array(
					'domain_name' => $host,
					'limit'       => 1,
				),
				$options
			);
			/** @var \Stripe\PaymentMethodDomain|null $domain The collection contains payment method domains. */
			$domain = $matches->data[0] ?? null;
			if ( ! $domain ) {
				$domain = \Stripe\PaymentMethodDomain::create( array( 'domain_name' => $host ), $options + array( 'idempotency_key' => 'ec-domain-' . hash( 'sha256', $host ) ) );
			}
			if ( ! $domain->enabled ) {
				\Stripe\PaymentMethodDomain::update( $domain->id, array( 'enabled' => true ), $options );
			}
			set_transient( $key, 1, DAY_IN_SECONDS );
		} catch ( \Exception $e ) {
			return new WP_Error( 'payment_domain_failed', sprintf( 'Could not register Stripe payment domain %1$s on %2$s.', $host, $account ), array( 'status' => 503 ) );
		}
	}
	return true;
}

/** Backfill every bound, charges-enabled account; report failures without stopping the batch. */
function extrachill_shop_backfill_payment_domains(): array {
	$result   = array(
		'registered' => 0,
		'skipped'    => 0,
		'errors'     => array(),
	);
	$accounts = array_unique( array_filter( array_column( extrachill_shop_ability_list_sellers()['sellers'], 'stripe_account' ) ) );
	foreach ( $accounts as $account ) {
		$status = extrachill_shop_get_account_status( $account );
		if ( empty( $status['success'] ) ) {
			$result['errors'][] = 'Could not read Stripe account ' . $account . '.';
		} elseif ( empty( $status['charges_enabled'] ) ) {
			++$result['skipped'];
		} else {
			$registered = extrachill_shop_register_payment_domains( $account, true );
			if ( is_wp_error( $registered ) ) {
				$result['errors'][] = $registered->get_error_message();
			} else {
				++$result['registered'];
			}
		}
	}
	return $result;
}
