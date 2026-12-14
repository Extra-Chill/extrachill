<?php
/** Stripe domain API doubles. */
// phpcs:disable -- Test doubles.
namespace Stripe;

class Stripe {
	public static function getApiKey() { return 'sk_test_wallet'; }
}

class PaymentMethodDomain {
	public static function all( $params, $options ) {
		$domain = $GLOBALS['stripe_domains'][ $options['stripe_account'] ][ $params['domain_name'] ] ?? null;
		return (object) array( 'data' => $domain ? array( $domain ) : array() );
	}
	public static function create( $params, $options ) {
		$domain = (object) array( 'id' => 'pmd_test', 'enabled' => true );
		$GLOBALS['stripe_domains'][ $options['stripe_account'] ][ $params['domain_name'] ] = $domain;
		return $domain;
	}
}
