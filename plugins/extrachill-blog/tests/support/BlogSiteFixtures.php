<?php
/**
 * Canonical network sites and recorded HTTP for the Blog WordPress tests.
 *
 * @package ExtraChillBlog
 */

/**
 * Runs each test on the main site of a real multisite network.
 *
 * The runtime starts with no canonical site besides main, so a class names the
 * sites it needs and they are created at their production IDs. No test reaches
 * the network: every request is recorded and answered by $http_response.
 */
trait BlogSiteFixtures {

	/**
	 * Blog IDs created for the class.
	 *
	 * @var int[]
	 */
	private static array $provisioned_blog_ids = array();

	/**
	 * Requests made during the test, as array( url, args ).
	 *
	 * @var array[]
	 */
	private array $requests = array();

	/**
	 * What the next requests return: data to send as JSON, a WP_Error, or a Throwable to throw.
	 *
	 * @var mixed
	 */
	private $http_response = array();

	/**
	 * Lifetimes given to transients stored during the test, by name.
	 *
	 * The suite keeps transients in the object cache, so no timeout option exists.
	 *
	 * @var int[]
	 */
	private array $transient_lifetimes = array();

	/** Site keys the class needs, besides main. */
	protected static function network_site_keys(): array {
		return array();
	}

	public static function set_up_before_class() {
		parent::set_up_before_class();
		foreach ( static::network_site_keys() as $site_key ) {
			self::provision_network_site( $site_key );
		}
	}

	public static function tear_down_after_class() {
		foreach ( self::$provisioned_blog_ids as $blog_id ) {
			wp_uninitialize_site( $blog_id );
			$GLOBALS['wpdb']->delete( $GLOBALS['wpdb']->blogs, array( 'blog_id' => $blog_id ) );
			clean_blog_cache( $blog_id );
		}
		self::$provisioned_blog_ids = array();
		parent::tear_down_after_class();
	}

	public function set_up() {
		parent::set_up();
		update_option( 'home', 'https://extrachill.com' );
		update_option( 'siteurl', 'https://extrachill.com' );
		$this->set_permalink_structure( '/%postname%/' );
		// The suite flushes the object cache; drop the identities read before that.
		ec_forget_artist_identity();
		$this->requests            = array();
		$this->http_response       = array();
		$this->transient_lifetimes = array();
		add_filter( 'pre_http_request', array( $this, 'answer_http_request' ), 10, 3 );
		add_action( 'set_transient', array( $this, 'record_transient_lifetime' ), 10, 3 );
	}

	public function tear_down() {
		while ( ms_is_switched() ) {
			restore_current_blog();
		}
		parent::tear_down();
	}

	/** Record a request and answer it without the network. */
	public function answer_http_request( $response, $args, $url ) {
		$this->requests[] = array( $url, $args );
		if ( $this->http_response instanceof Throwable ) {
			throw $this->http_response;
		}
		if ( is_wp_error( $this->http_response ) ) {
			return $this->http_response;
		}
		return array(
			'headers'  => array(),
			'body'     => wp_json_encode( $this->http_response ),
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/** Record how long a transient is stored for. */
	public function record_transient_lifetime( $transient, $value, $expiration ): void {
		$this->transient_lifetimes[ $transient ] = (int) $expiration;
	}

	/** Create one site at its canonical blog ID. */
	private static function provision_network_site( string $site_key ): void {
		global $wpdb;

		$blog_id  = (int) ec_get_blog_id( $site_key );
		$site_url = (string) ec_get_site_url( $site_key );
		$wpdb->insert(
			$wpdb->blogs,
			array(
				'blog_id'      => $blog_id,
				'site_id'      => 1,
				'domain'       => (string) wp_parse_url( $site_url, PHP_URL_HOST ),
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
				'title'   => $site_key,
				'user_id' => 1,
				'options' => array(
					'home'    => $site_url,
					'siteurl' => $site_url,
				),
			)
		);
		if ( is_wp_error( $initialized ) ) {
			throw new RuntimeException( "Cannot create the {$site_key} site: " . $initialized->get_error_message() );
		}
		self::$provisioned_blog_ids[] = $blog_id;
	}

	/** Run a callback on a canonical site. */
	private function on_site( string $site_key, callable $callback ) {
		return ec_with_blog( (int) ec_get_blog_id( $site_key ), $callback );
	}

	/** Load the homepage queries as production does, through the hourly refresh, which finds no releases. */
	private function load_homepage_queries(): void {
		do_action( 'extrachill_blog_refresh_recently_shipped' );
		$this->assertTrue( function_exists( 'extrachill_blog_get_wire_latest' ) );
		$this->requests = array();
	}

	/** Return what a callback prints. */
	private function render( callable $callback ): string {
		ob_start();
		try {
			$callback();
		} finally {
			$output = (string) ob_get_clean();
		}
		return $output;
	}
}
