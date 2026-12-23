<?php
/**
 * Shippo's HTTP API for managed tests: the plugin's client runs, only the network is replaced.
 *
 * @package ExtraChillShop\Tests\Support
 */

namespace ExtraChillShop\Tests\Support;

/** Quotes one USPS rate per shipment and sells its label. */
final class ShippoHttpDouble {

	/** @var array<int,array{path:string,body:array,authorization:string}> Every Shippo request. */
	public array $calls = array();

	/** @var string Quoted price. */
	public string $cost = '4.35';

	/** @var array Fields of the transaction that buys the label. */
	public array $label = array();

	/** Answer a `pre_http_request` for Shippo; leave every other request alone. */
	public function answer( $pre, $args, $url ) {
		if ( 'api.goshippo.com' !== wp_parse_url( $url, PHP_URL_HOST ) || 'POST' !== $args['method'] ) {
			return $pre;
		}
		$path          = trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
		$this->calls[] = array(
			'path'          => $path,
			'body'          => json_decode( $args['body'], true ),
			'authorization' => $args['headers']['Authorization'],
		);
		$answers       = array(
			'shipments'    => array(
				'object_id' => 'shipment_test',
				'rates'     => array(
					array(
						'object_id'    => 'rate_test',
						'provider'     => 'USPS',
						'amount'       => $this->cost,
						'servicelevel' => array( 'name' => 'Ground Advantage' ),
					),
				),
			),
			'transactions' => $this->label,
		);
		return isset( $answers[ $path ] ) ? array(
			'headers'  => array(),
			'body'     => wp_json_encode( $answers[ $path ] ),
			'response' => array(
				'code'    => 201,
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		) : $pre;
	}

	/** Bodies sent to one endpoint, oldest first. */
	public function sent( string $path ): array {
		return array_column( array_filter( $this->calls, static fn( $call ) => $path === $call['path'] ), 'body' );
	}
}
