<?php
/**
 * Test doubles for Extra Chill platform functions owned by other plugins.
 *
 * The analytics plugin consumes a small platform contract from the
 * extrachill-network plugin. The managed harness loads the real site registry;
 * these doubles stand in for the cross-site REST dispatcher and the batch path
 * resolver, which make HTTP requests. Every definition is guarded: when the
 * real platform plugin is loaded, its implementations always win.
 *
 * These are NOT WordPress core functions and this file intentionally defines
 * no WordPress core symbols.
 *
 * @package ExtraChill\Analytics
 */

if ( ! function_exists( 'ec_cross_site_rest_request' ) ) {
	/**
	 * Return the fixture response from the Network REST dispatcher.
	 *
	 * @param string $site_key Target site.
	 * @param string $method   HTTP method.
	 * @param string $path     REST path.
	 * @param array  $args     Request arguments.
	 * @return array|WP_Error
	 */
	function ec_cross_site_rest_request( string $site_key, string $method, string $path, array $args = array() ) {
		if ( ! isset( $GLOBALS['extrachill_analytics_test_cross_site_response'] ) ) {
			return new WP_Error( 'missing_fixture' );
		}
		$GLOBALS['extrachill_analytics_test_cross_site_calls'][] = array( get_current_blog_id(), $site_key, $method, $path, $args );
		return $GLOBALS['extrachill_analytics_test_cross_site_response'];
	}
}

if ( ! function_exists( 'ec_resolve_frontend_paths' ) ) {
	/**
	 * Test double for the Network batch path resolver contract.
	 *
	 * @param array $paths Host-relative paths.
	 * @param array $args Resolver arguments.
	 * @return array Contract-shaped fixture response.
	 */
	function ec_resolve_frontend_paths( array $paths, array $args = array() ) {
		unset( $args );
		$GLOBALS['extrachill_network_resolver_calls'][] = $paths;
		if ( ! empty( $GLOBALS['extrachill_network_resolver_incomplete'] ) ) {
			return array(
				'scan'    => array( 'status' => 'incomplete' ),
				'results' => array(),
			);
		}
		$fixtures = isset( $GLOBALS['extrachill_network_resolver_results'] ) ? $GLOBALS['extrachill_network_resolver_results'] : array();
		$results  = array();
		foreach ( $paths as $path ) {
			$results[] = isset( $fixtures[ $path ] ) ? $fixtures[ $path ] : array(
				'path'   => $path,
				'status' => 'unresolved',
			);
		}
		return array(
			'scan'    => array( 'status' => 'complete' ),
			'results' => $results,
		);
	}
}
