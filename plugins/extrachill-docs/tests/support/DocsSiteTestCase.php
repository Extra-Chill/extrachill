<?php
/**
 * Base class for tests that run on a real docs site.
 *
 * @package ExtraChillDocs
 */

/**
 * Creates the docs site at its production blog ID and runs each test there.
 *
 * The community site exists too: a signed-in page view clears a cache stored there,
 * and a query against a missing table rolls back the test's transaction.
 */
abstract class DocsSiteTestCase extends WP_UnitTestCase {

	/** Sites to create, by key in the network's site map. */
	private const SITES = array( 'community', 'docs' );

	public static function set_up_before_class() {
		parent::set_up_before_class();
		foreach ( self::SITES as $key ) {
			self::provision_site( $key );
		}
	}

	public static function tear_down_after_class() {
		global $wpdb;
		foreach ( self::SITES as $key ) {
			$blog_id = (int) ec_get_blog_id( $key );
			wp_uninitialize_site( $blog_id );
			$wpdb->delete( $wpdb->blogs, array( 'blog_id' => $blog_id ) );
			clean_blog_cache( $blog_id );
		}
		parent::tear_down_after_class();
	}

	public function set_up() {
		parent::set_up();
		switch_to_blog( (int) ec_get_blog_id( 'docs' ) );
		$this->set_permalink_structure( '/%postname%/' );
	}

	public function tear_down() {
		while ( ms_is_switched() ) {
			restore_current_blog();
		}
		$GLOBALS['wp_rewrite']->init();
		parent::tear_down();
	}

	/** Create a site at the ID the production code hardcodes. */
	private static function provision_site( string $key ): void {
		global $wpdb;

		$blog_id = (int) ec_get_blog_id( $key );
		$url     = "https://{$key}.extrachill.com";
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
		// A site made by the blog factory leaves its tables behind when its row is rolled back.
		if ( wp_is_site_initialized( $blog_id ) ) {
			wp_uninitialize_site( $blog_id );
		}
		$initialized = wp_initialize_site(
			$blog_id,
			array(
				'title'   => ucfirst( $key ),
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
	}

	/** Create a published page, or whatever the fields say, on the current site. */
	protected function create_page( string $slug, int $parent_id = 0, array $fields = array() ): int {
		return self::factory()->post->create(
			array_merge(
				array(
					'post_type'    => 'page',
					'post_name'    => $slug,
					'post_title'   => ucfirst( $slug ),
					'post_content' => '<p>Body</p>',
					'post_excerpt' => '',
					'post_parent'  => $parent_id,
				),
				$fields
			)
		);
	}

	/** Sign in a new user with a role on the current site. */
	protected function sign_in( string $role, array $fields = array() ): WP_User {
		$user_id = self::factory()->user->create( array_merge( array( 'role' => $role ), $fields ) );
		wp_set_current_user( $user_id );
		return get_userdata( $user_id );
	}

	/** Return what a callback prints. */
	protected function render( callable $callback ): string {
		ob_start();
		try {
			$callback();
		} finally {
			$output = (string) ob_get_clean();
		}
		return $output;
	}
}
