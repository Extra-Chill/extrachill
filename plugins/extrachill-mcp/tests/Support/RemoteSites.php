<?php
/**
 * Answers the real cross-site dispatcher's HTTP loopback requests in tests.
 *
 * The site map, ownership index and `ec_cross_site_rest_request()` are the
 * real extrachill-network code (see siblings.php). Only the network edge is
 * replaced: core's `pre_http_request` filter answers for the remote sites,
 * and `sites_pre_query` lists the network's sites without creating them.
 *
 * @package ExtraChillMcp\Tests\Support
 */

declare( strict_types = 1 );

namespace ExtraChillMcp\Tests\Support;

final class RemoteSites {

	/**
	 * Answers one request. An array is a 200 response. A WP_Error with a
	 * `status` is an error response from the target site; one without is a
	 * transport failure.
	 *
	 * @var callable|null Signature: (string $site_key, string $method, string $route, array $args): mixed
	 */
	public static $handler = null;

	/**
	 * Start answering. WP_UnitTestCase restores filters after each test.
	 */
	public static function install(): void {
		self::$handler = null;
		add_filter( 'pre_http_request', array( self::class, 'answer' ), 10, 3 );
		add_filter( 'sites_pre_query', array( self::class, 'site_ids' ) );
	}

	/**
	 * Every site key except the main site, where the tests run.
	 *
	 * @return string[]
	 */
	public static function keys(): array {
		return array_values( array_diff( array_keys( ec_get_blog_ids() ), array( 'main' ) ) );
	}

	/**
	 * Record an ability in the network ownership index.
	 */
	public static function publish( string $ability_name, string ...$site_keys ): void {
		foreach ( $site_keys as $site_key ) {
			update_site_option( 'ec_site_abilities_' . $site_key, array( 'names' => array( $ability_name ) ) );
		}
	}

	/** Seed a remote catalog as stored by the real Network publisher. */
	public static function publish_catalog( string $site_key, array $records ): void {
		update_site_option( 'ec_site_ability_catalog_' . $site_key, wp_json_encode( $records ) );
	}

	/**
	 * @return int[]
	 */
	public static function site_ids(): array {
		return array_values( ec_get_blog_ids() );
	}

	/**
	 * @param mixed                $response Earlier filter result.
	 * @param array<string,mixed> $request  Request arguments.
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function answer( $response, array $request, string $url ) {
		$site_key = ec_get_blog_slug_by_id( ec_get_domain_map()[ $request['headers']['Host'] ] );
		$route    = substr( (string) wp_parse_url( $url, PHP_URL_PATH ), strlen( '/wp-json' ) );
		$query    = wp_parse_url( $url, PHP_URL_QUERY );
		$args     = array();

		if ( is_string( $query ) ) {
			wp_parse_str( $query, $args['query'] );
		}
		if ( ! empty( $request['body'] ) ) {
			$args['body'] = json_decode( $request['body'], true );
		}

		$result = is_callable( self::$handler )
			? ( self::$handler )( $site_key, $request['method'], $route, $args )
			: new \WP_Error( 'http_request_failed', 'No remote answer configured for this test.' );
		$status = 200;

		if ( is_wp_error( $result ) ) {
			$status = $result->get_error_data()['status'] ?? null;
			if ( null === $status ) {
				return $result;
			}
			$result = array(
				'code'    => $result->get_error_code(),
				'message' => $result->get_error_message(),
				'data'    => $result->get_error_data(),
			);
		}

		return array(
			'headers'  => array(),
			'body'     => (string) wp_json_encode( $result ),
			'response' => array(
				'code'    => $status,
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}
}
