<?php
/**
 * Stripe's HTTP API for managed tests: the real SDK runs, only the network is replaced.
 *
 * It keeps the state Stripe keeps: Sessions and PaymentIntents belong to the
 * account that created them, a repeated idempotency key replays the first
 * answer, and fee refunds add up. Required after the SDK's autoloader.
 *
 * @package ExtraChillShop\Tests\Support
 */

namespace ExtraChillShop\Tests\Support;

/** Answers the Stripe SDK in memory and refuses any request it does not know. */
final class StripeHttpDouble implements \Stripe\HttpClient\ClientInterface {

	/** @var array<int,array{call:string,params:array,account:string,key:string}> Every request, refused ones included. */
	public array $calls = array();

	/** @var string[] Requests this double has no answer for. */
	public array $unexpected = array();

	/** @var string[] Calls that fail with a Stripe server error, e.g. `POST refunds`. */
	public array $failing = array();

	/** @var array<string,array> Checkout Sessions by ID. */
	public array $sessions = array();

	/** @var array<string,array> Connected accounts by ID; unknown ones do not exist. */
	public array $accounts = array();

	/** @var array<string,array> PaymentIntent fields by ID, merged over the defaults. */
	public array $intents = array();

	/** @var array<string,array> Events by ID; unknown ones do not exist. */
	public array $events = array();

	/** @var array[] Refunds listed for a charge. */
	public array $refunds = array();

	/** @var array[] Disputes listed for a charge. */
	public array $disputes = array();

	/** @var string[] Payments whose charge was refunded in full. */
	public array $refunded = array();

	/** @var array{id:string,amount:int,amount_refunded:int}|null Application fee on the charge. */
	public ?array $fee = null;

	/** @var array<string,array> First answer per account and idempotency key. */
	private array $replays = array();

	/**
	 * Answer one SDK request.
	 *
	 * @param string $method   HTTP method.
	 * @param string $abs_url  Request URL.
	 * @param array  $headers  Raw header lines.
	 * @param array  $params   Request parameters.
	 * @param bool   $has_file Whether a file is attached.
	 */
	public function request( $method, $abs_url, $headers, $params, $has_file ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- SDK signature.
		$sent = array();
		foreach ( $headers as $header ) {
			list( $name, $value )         = explode( ':', $header, 2 );
			$sent[ strtolower( $name ) ] = trim( $value );
		}
		$path          = substr( (string) wp_parse_url( $abs_url, PHP_URL_PATH ), strlen( '/v1/' ) );
		$call          = strtoupper( $method ) . ' ' . $path;
		$account       = $sent['stripe-account'] ?? '';
		$key           = $sent['idempotency-key'] ?? '';
		$this->calls[] = compact( 'call', 'params', 'account', 'key' );

		foreach ( $this->failing as $failing ) {
			if ( str_starts_with( $call, $failing ) ) {
				return $this->error( 500, 'Stripe unavailable' );
			}
		}
		$replay = $account . '|' . $key;
		if ( '' !== $key && isset( $this->replays[ $replay ] ) ) {
			return $this->replays[ $replay ];
		}
		$answer = $this->answer( $call, $params, $account );
		if ( '' !== $key ) {
			$this->replays[ $replay ] = $answer;
		}
		return $answer;
	}

	/** Requests whose call starts with a prefix, oldest first. */
	public function requests( string $prefix ): array {
		return array_values( array_filter( $this->calls, static fn( $call ) => str_starts_with( $call['call'], $prefix ) ) );
	}

	/** Checkout Sessions created, oldest first. */
	public function created_sessions(): array {
		return array_values( array_filter( $this->calls, static fn( $call ) => 'POST checkout/sessions' === $call['call'] ) );
	}

	/** Refunds sent, oldest first. */
	public function sent_refunds(): array {
		return array_values( array_filter( $this->calls, static fn( $call ) => 'POST refunds' === $call['call'] ) );
	}

	/** Amounts returned from the application fee, oldest first. */
	public function fee_refunds(): array {
		return array_map( static fn( $call ) => $call['params']['amount'], array_values( array_filter( $this->calls, static fn( $call ) => 'POST' === strtok( $call['call'], ' ' ) && str_starts_with( $call['call'], 'POST application_fees/' ) ) ) );
	}

	/** Route a request to the state it reads or changes. */
	private function answer( string $call, array $params, string $account ): array {
		if ( 'POST checkout/sessions' === $call ) {
			$id                    = 'cs_test_' . ( count( $this->sessions ) + 1 );
			$this->sessions[ $id ] = array(
				'id'             => $id,
				'object'         => 'checkout.session',
				'url'            => 'https://checkout.stripe.com/c/pay/' . $id,
				'status'         => 'open',
				'payment_status' => 'unpaid',
				'payment_intent' => null,
				'metadata'       => $params['metadata'] ?? array(),
				'amount_total'   => array_sum( array_map( static fn( $item ) => $item['quantity'] * $item['price_data']['unit_amount'], $params['line_items'] ?? array() ) ),
				'account'        => $account,
			);
			return $this->ok( $this->sessions[ $id ] );
		}
		if ( preg_match( '#^(?:GET checkout/sessions/([^/]+)|POST checkout/sessions/([^/]+)/expire)$#', $call, $match ) ) {
			$id = end( $match );
			if ( ! isset( $this->sessions[ $id ] ) || $this->sessions[ $id ]['account'] !== $account ) {
				return $this->error( 404, 'No such checkout.session: ' . $id );
			}
			if ( str_starts_with( $call, 'POST' ) ) {
				if ( 'open' !== $this->sessions[ $id ]['status'] ) {
					return $this->error( 400, 'Only Checkout Sessions with a status in ["open"] can be expired.' );
				}
				$this->sessions[ $id ]['status'] = 'expired';
			}
			return $this->ok( $this->sessions[ $id ] );
		}
		if ( 'POST refunds' === $call ) {
			if ( ! isset( $params['amount'] ) ) {
				// No amount refunds the whole charge, once.
				$paid = array_column( $this->sessions, 'amount_total', 'payment_intent' );
				if ( ! isset( $paid[ $params['payment_intent'] ] ) || in_array( $params['payment_intent'], $this->refunded, true ) ) {
					return $this->error( 400, 'The charge does not exist or has already been refunded.' );
				}
				$params['amount'] = $paid[ $params['payment_intent'] ];
				$this->refunded[] = $params['payment_intent'];
			}
			return $this->ok( array(
				'id'             => 're_test_' . count( $this->sent_refunds() ),
				'object'         => 'refund',
				'amount'         => $params['amount'],
				'status'         => 'succeeded',
				'created'        => time(),
				'payment_intent' => $params['payment_intent'],
				'metadata'       => $params['metadata'] ?? array(),
			) );
		}
		if ( 'GET refunds' === $call ) {
			return $this->ok( array(
				'object'   => 'list',
				'url'      => '/v1/refunds',
				'has_more' => false,
				'data'     => $this->refunds,
			) );
		}
		if ( 'GET disputes' === $call ) {
			return $this->ok( array(
				'object'   => 'list',
				'url'      => '/v1/disputes',
				'has_more' => false,
				'data'     => $this->disputes,
			) );
		}
		if ( preg_match( '#^GET payment_intents/([^/]+)$#', $call, $match ) ) {
			$metadata = array_column( $this->sessions, 'metadata', 'payment_intent' )[ $match[1] ] ?? array();
			return $this->ok( ( $this->intents[ $match[1] ] ?? array() ) + array(
				'id'            => $match[1],
				'object'        => 'payment_intent',
				'metadata'      => $metadata + array( 'kind' => 'extrachill_merch' ),
				'latest_charge' => array(
					'id'              => 'ch_test',
					'object'          => 'charge',
					'refunded'        => false,
					'disputed'        => false,
					'application_fee' => $this->fee['id'] ?? null,
				),
			) );
		}
		if ( $this->fee && 'GET application_fees/' . $this->fee['id'] === $call ) {
			return $this->ok( array( 'object' => 'application_fee' ) + $this->fee );
		}
		if ( $this->fee && 'POST application_fees/' . $this->fee['id'] . '/refunds' === $call ) {
			if ( $this->fee['amount_refunded'] + $params['amount'] > $this->fee['amount'] ) {
				return $this->error( 400, 'Refund amount is greater than unrefunded amount on fee.' );
			}
			$this->fee['amount_refunded'] += $params['amount'];
			return $this->ok( array(
				'id'     => 'fr_test',
				'object' => 'fee_refund',
				'amount' => $params['amount'],
			) );
		}
		if ( 'POST accounts' === $call ) {
			$id                    = 'acct_created_' . ( count( $this->accounts ) + 1 );
			$this->accounts[ $id ] = array(
				'charges_enabled'   => false,
				'payouts_enabled'   => false,
				'details_submitted' => false,
				'controller'        => array(
					'type' => 'application',
					'fees' => array( 'payer' => 'application_express' ),
				),
			);
			return $this->ok( $this->accounts[ $id ] + array(
				'id'     => $id,
				'object' => 'account',
				'type'   => 'express',
			) );
		}
		if ( preg_match( '#^GET accounts/([^/]+)$#', $call, $match ) && isset( $this->accounts[ $match[1] ] ) ) {
			return $this->ok( $this->accounts[ $match[1] ] + array(
				'id'     => $match[1],
				'object' => 'account',
			) );
		}
		if ( preg_match( '#^GET events/([^/]+)$#', $call, $match ) ) {
			return isset( $this->events[ $match[1] ] ) ? $this->ok( $this->events[ $match[1] ] + array(
				'id'     => $match[1],
				'object' => 'event',
			) ) : $this->error( 404, 'No such event: ' . $match[1] );
		}
		if ( 'POST account_links' === $call ) {
			return $this->ok( array(
				'object' => 'account_link',
				'url'    => 'https://connect.stripe.com/setup/e/' . $params['account'],
			) );
		}
		$this->unexpected[] = $call;
		return $this->error( 404, 'Unexpected test request: ' . $call );
	}

	/** A successful response. */
	private function ok( array $body ): array {
		return array( wp_json_encode( $body ), 200, array() );
	}

	/** A Stripe error response. */
	private function error( int $status, string $message ): array {
		$body = array(
			'error' => array(
				'type'    => $status < 500 ? 'invalid_request_error' : 'api_error',
				'message' => $message,
			),
		);
		return array( wp_json_encode( $body ), $status, array() );
	}
}
