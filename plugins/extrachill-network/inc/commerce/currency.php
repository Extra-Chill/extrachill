<?php
/**
 * Currency minor units, shared by Events and Shop.
 *
 * Ticket prices, fees and totals are stored and sent to Stripe as integers
 * in the currency's smallest unit: cents for USD, but whole yen for JPY.
 * Everything that turns those integers into an amount a person types, reads,
 * or WooCommerce stores goes through the exponent here, so ¥2,000 stays
 * 2000 from the setup form to Stripe's `unit_amount` and the order total.
 *
 * @package ExtraChillNetwork
 */

defined( 'ABSPATH' ) || exit;

/**
 * Decimal places in a currency's minor unit, as Stripe counts them.
 *
 * Stripe's zero-decimal currencies take whole units (`unit_amount` 2000 is
 * ¥2,000), and its three-decimal currencies take thousandths. Every other
 * currency uses hundredths.
 *
 * @see https://docs.stripe.com/currencies#zero-decimal
 * @see https://docs.stripe.com/currencies#three-decimal
 *
 * @param string $currency ISO 4217 code, any case.
 * @return int 0, 2 or 3.
 */
function ec_currency_exponent( string $currency ): int {
	static $exponents = array(
		'BIF' => 0,
		'CLP' => 0,
		'DJF' => 0,
		'GNF' => 0,
		'JPY' => 0,
		'KMF' => 0,
		'KRW' => 0,
		'MGA' => 0,
		'PYG' => 0,
		'RWF' => 0,
		'UGX' => 0,
		'VND' => 0,
		'VUV' => 0,
		'XAF' => 0,
		'XOF' => 0,
		'XPF' => 0,
		'BHD' => 3,
		'JOD' => 3,
		'KWD' => 3,
		'OMR' => 3,
		'TND' => 3,
	);
	return $exponents[ strtoupper( trim( $currency ) ) ] ?? 2;
}

/**
 * A minor-unit amount in major units, e.g. for a WooCommerce total.
 *
 * @param int    $minor    Amount in minor units.
 * @param string $currency ISO 4217 code.
 * @return float
 */
function ec_currency_from_minor( int $minor, string $currency ): float {
	$exponent = ec_currency_exponent( $currency );
	return round( $minor / ( 10 ** $exponent ), $exponent );
}

/**
 * A major-unit amount (typed by a person or read from WooCommerce) in minor units.
 *
 * @param float|int|string $major    Amount in major units.
 * @param string           $currency ISO 4217 code.
 * @return int
 */
function ec_currency_to_minor( $major, string $currency ): int {
	return (int) round( (float) $major * ( 10 ** ec_currency_exponent( $currency ) ) );
}

/**
 * A minor-unit amount formatted for people, e.g. "USD 15.00" or "JPY 2,000".
 *
 * @param int    $minor    Amount in minor units.
 * @param string $currency ISO 4217 code.
 * @return string
 */
function ec_currency_format( int $minor, string $currency ): string {
	$exponent = ec_currency_exponent( $currency );
	$major    = $minor / ( 10 ** $exponent );
	$number   = function_exists( 'number_format_i18n' ) ? number_format_i18n( $major, $exponent ) : number_format( $major, $exponent );
	return strtoupper( $currency ) . ' ' . $number;
}
