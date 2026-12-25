<?php
/**
 * Real network sites at their production blog IDs.
 *
 * @package ExtraChillContentBlocks
 */

/**
 * Creates the sites a test class needs and removes them after the class.
 */
trait NetworkSites {

	/** @var int[] Blog IDs created for the class. */
	private static array $network_site_ids = array();

	/**
	 * Create one site at the ID the production code hardcodes.
	 *
	 * Call from set_up_before_class(), outside the per-test transaction.
	 */
	protected static function create_network_site( string $key ): void {
		global $wpdb;

		$blog_id = (int) ec_get_blog_id( $key );
		$url     = (string) ec_get_site_url( $key );
		$wpdb->insert(
			$wpdb->blogs,
			array(
				'blog_id'      => $blog_id,
				'site_id'      => 1,
				'domain'       => (string) wp_parse_url( $url, PHP_URL_HOST ),
				'path'         => '/',
				'registered'   => current_time( 'mysql', true ),
				'last_updated' => current_time( 'mysql', true ),
			)
		);
		clean_blog_cache( $blog_id );
		if ( wp_is_site_initialized( $blog_id ) ) {
			wp_uninitialize_site( $blog_id );
		}
		$initialized = wp_initialize_site(
			$blog_id,
			array(
				'title'   => $key,
				'user_id' => 1,
				'options' => array(
					'home'    => $url,
					'siteurl' => $url,
				),
			)
		);
		if ( is_wp_error( $initialized ) ) {
			throw new RuntimeException( "Cannot create the {$key} site: " . $initialized->get_error_message() );
		}
		self::$network_site_ids[] = $blog_id;
	}

	/** Remove every site created for the class. */
	protected static function remove_network_sites(): void {
		global $wpdb;
		foreach ( self::$network_site_ids as $blog_id ) {
			wp_uninitialize_site( $blog_id );
			$wpdb->delete( $wpdb->blogs, array( 'blog_id' => $blog_id ) );
			clean_blog_cache( $blog_id );
		}
		self::$network_site_ids = array();
	}
}
