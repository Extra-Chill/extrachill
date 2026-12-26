<?php
/**
 * Real network sites and a Sendy edge for Newsletter integration tests.
 *
 * Sites are created at their production blog IDs, so code that forgets to
 * switch sites reads the wrong one and fails. Data Machine Business is the real
 * plugin: its HTTP calls are answered through `pre_http_request`, and its
 * read-only Sendy database is a set of real tables beside the WordPress ones.
 *
 * @package ExtraChillNewsletter\Tests
 */

trait NewsletterSiteFixtures {

	/** @var int[] Blog IDs created for the class. */
	private static array $provisioned_blog_ids = array();

	/** @var wpdb|null Separate connection, as Sendy's own database would be. */
	private static ?wpdb $sendy_db = null;

	/** @var array<int,array{path:string,body:array}> Requests that reached the Sendy edge. */
	private array $sendy_requests = array();

	/** @var array<string,mixed> Sendy response by path: body, WP_Error, or callable( $body ). */
	private array $sendy_responses = array();

	/** @var string[] Requests to any other host. */
	private array $unexpected_requests = array();

	/** @var mixed Replaces the owner loopback answer, such as a lost response. */
	private $owner_dispatch_response = null;

	/** @var string[] Abilities this test registered. */
	private array $registered_abilities = array();

	/** @var array<string,WP_Ability> Abilities this test removed. */
	private array $removed_abilities = array();

	public static function set_up_before_class() {
		parent::set_up_before_class();
		foreach ( array( 'newsletter', 'events', 'community' ) as $site_key ) {
			self::provision_network_site( $site_key );
		}
	}

	public static function tear_down_after_class() {
		global $wpdb;
		foreach ( self::$provisioned_blog_ids as $blog_id ) {
			wp_uninitialize_site( $blog_id );
			$wpdb->delete( $wpdb->blogs, array( 'blog_id' => $blog_id ) );
			clean_blog_cache( $blog_id );
		}
		self::$provisioned_blog_ids = array();
		if ( self::$sendy_db ) {
			self::$sendy_db->query( 'DROP TABLE IF EXISTS campaigns, links, lists, subscribers' );
			self::$sendy_db->close();
			self::$sendy_db = null;
		}
		parent::tear_down_after_class();
	}

	public function set_up() {
		parent::set_up();
		$this->sendy_requests          = array();
		$this->sendy_responses         = array();
		$this->unexpected_requests     = array();
		$this->owner_dispatch_response = null;
		$this->configure_sendy();
		add_filter( 'pre_http_request', array( $this, 'answer_http_request' ), 10, 3 );
		if ( ! wp_has_ability( 'extrachill/track-analytics-event' ) ) {
			// extrachill-analytics owns this ability and is not part of this runtime.
			$this->register_test_ability( 'extrachill/track-analytics-event', static fn () => array( 'success' => true ) );
		}
	}

	public function tear_down() {
		$unexpected = $this->unexpected_requests;
		while ( ms_is_switched() ) {
			restore_current_blog();
		}
		$registry = WP_Abilities_Registry::get_instance();
		foreach ( $this->registered_abilities as $name ) {
			$registry->unregister( $name );
		}
		$this->registered_abilities = array();
		foreach ( $this->removed_abilities as $name => $ability ) {
			$this->restore_ability( $name, $ability );
		}
		$this->removed_abilities = array();
		if ( post_type_exists( 'newsletter' ) ) {
			unregister_post_type( 'newsletter' );
		}
		if ( self::$sendy_db ) {
			foreach ( array( 'campaigns', 'links', 'lists', 'subscribers' ) as $table ) {
				self::$sendy_db->query( "DELETE FROM {$table}" );
			}
		}
		wp_set_current_user( 0 );
		parent::tear_down();
		$this->assertSame( array(), $unexpected, 'Every outgoing request must be answered by the test.' );
	}

	/** Create one site at its production blog ID. */
	private static function provision_network_site( string $site_key ): void {
		global $wpdb;

		$blog_id = (int) ec_get_blog_id( $site_key );
		$url     = (string) ec_get_site_url( $site_key );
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
				'title'   => $site_key,
				'user_id' => 1,
				'options' => array(
					'home'    => $url,
					'siteurl' => $url,
				),
			)
		);
		if ( is_wp_error( $initialized ) ) {
			throw new RuntimeException( "Cannot create the {$site_key} site: " . $initialized->get_error_message() );
		}
		self::$provisioned_blog_ids[] = $blog_id;
	}

	/** Run a callback on a network site. */
	private function on_site( string $site_key, callable $callback ) {
		return ec_with_blog( (int) ec_get_blog_id( $site_key ), $callback );
	}

	/** Move the test to the newsletter site with its post type registered. */
	private function enter_newsletter_site(): void {
		switch_to_blog( (int) ec_get_blog_id( 'newsletter' ) );
		create_newsletter_post_type();
	}

	/** Create a post on the current newsletter site. */
	private function create_newsletter( array $args = array() ): int {
		return self::factory()->post->create(
			array_merge(
				array(
					'post_type'   => 'newsletter',
					'post_status' => 'publish',
				),
				$args
			)
		);
	}

	/** Sign in a user holding every capability the abilities ask for. */
	private function sign_in_admin(): int {
		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		grant_super_admin( $user_id );
		wp_set_current_user( $user_id );
		return $user_id;
	}

	/** Execute a registered ability as the current user. */
	private function run_ability( string $name, ?array $input = null ) {
		$ability = wp_get_ability( $name );
		$this->assertInstanceOf( WP_Ability::class, $ability, $name );
		return $ability->execute( $input );
	}

	/** Store Newsletter's own network settings. */
	private function save_newsletter_settings( array $settings ): void {
		update_site_option( 'extrachill_newsletter_settings', $settings );
	}

	/** Store the provider connection Data Machine Business owns. */
	private function configure_sendy( array $overrides = array() ): void {
		update_site_option(
			'datamachine_sendy_config',
			array_merge(
				array(
					'api_key'   => 'test-sendy-key',
					'sendy_url' => 'https://sendy.example.test',
				),
				$overrides
			)
		);
	}

	/** Give Data Machine Business a real Sendy database. */
	private function configure_sendy_database(): wpdb {
		if ( ! self::$sendy_db ) {
			self::$sendy_db = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
			// The suite turns CREATE TABLE into temporary tables, which other connections cannot see.
			remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
			self::$sendy_db->query(
				'CREATE TABLE campaigns (
					id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, app INT, from_name VARCHAR(100), from_email VARCHAR(100),
					reply_to VARCHAR(100), title VARCHAR(500), plain_text MEDIUMTEXT, html_text MEDIUMTEXT, sent VARCHAR(100),
					to_send INT, recipients INT DEFAULT 0, opens LONGTEXT, send_date VARCHAR(100), lists VARCHAR(100),
					opens_tracking INT DEFAULT 1, links_tracking INT DEFAULT 1, campaign_stopped INT DEFAULT 0, errors LONGTEXT
				)'
			);
			self::$sendy_db->query( 'CREATE TABLE links (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, campaign_id INT, link VARCHAR(500), clicks LONGTEXT)' );
			self::$sendy_db->query( 'CREATE TABLE lists (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100))' );
			self::$sendy_db->query(
				'CREATE TABLE subscribers (
					id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, list INT, confirmed INT DEFAULT 0,
					unsubscribed INT DEFAULT 0, bounced INT DEFAULT 0, complaint INT DEFAULT 0
				)'
			);
			add_filter( 'query', array( $this, '_create_temporary_tables' ) );
		}
		$host = explode( ':', DB_HOST, 2 );
		$this->configure_sendy(
			array(
				'db' => array(
					'host' => $host[0],
					'port' => $host[1] ?? '',
					'user' => DB_USER,
					'pass' => DB_PASSWORD,
					'name' => DB_NAME,
				),
			)
		);
		return self::$sendy_db;
	}

	/** Answer every request at the HTTP edge; nothing leaves the sandbox. */
	public function answer_http_request( $preempt, $args, $url ) {
		if ( false !== $preempt ) {
			return $preempt;
		}
		if ( 'https://127.0.0.1/wp-json' . EXTRACHILL_NEWSLETTER_EXECUTE_ROUTE === $url ) {
			return $this->owner_dispatch_response ?? $this->answer_owner_dispatch( $args );
		}
		if ( 'sendy.example.test' !== wp_parse_url( $url, PHP_URL_HOST ) ) {
			$this->unexpected_requests[] = $url;
			return new WP_Error( 'unexpected_request', "Unexpected request to {$url}" );
		}

		$path                   = (string) wp_parse_url( $url, PHP_URL_PATH );
		$body                   = (array) $args['body'];
		$this->sendy_requests[] = array(
			'path' => $path,
			'body' => $body,
		);
		if ( ! array_key_exists( $path, $this->sendy_responses ) ) {
			$this->unexpected_requests[] = $url;
			return new WP_Error( 'unexpected_request', "No Sendy response for {$path}" );
		}
		$response = $this->sendy_responses[ $path ];
		if ( is_callable( $response ) ) {
			$response = $response( $body );
		}
		return is_string( $response ) ? $this->http_response( $response ) : $response;
	}

	/** Run the owner loopback as its own Newsletter request, through the real REST route. */
	private function answer_owner_dispatch( array $args ): array {
		$this->assertSame( wp_parse_url( ec_get_site_url( 'newsletter' ), PHP_URL_HOST ), $args['headers']['Host'] );
		$had_post_type = post_type_exists( 'newsletter' );
		$server        = $GLOBALS['wp_rest_server'] ?? null;
		switch_to_blog( (int) ec_get_blog_id( 'newsletter' ) );
		try {
			create_newsletter_post_type();
			$GLOBALS['wp_rest_server'] = null;
			$request                   = new WP_REST_Request( 'POST', EXTRACHILL_NEWSLETTER_EXECUTE_ROUTE );
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( $args['body'] );
			$response = rest_do_request( $request );
			return $this->http_response( (string) wp_json_encode( $response->get_data() ), $response->get_status() );
		} finally {
			$GLOBALS['wp_rest_server'] = $server;
			if ( ! $had_post_type ) {
				unregister_post_type( 'newsletter' );
			}
			restore_current_blog();
		}
	}

	/** Shape a WordPress HTTP API response. */
	private function http_response( string $body, int $status = 200 ): array {
		return array(
			'headers'  => array(),
			'body'     => $body,
			'response' => array(
				'code'    => $status,
				'message' => get_status_header_desc( $status ),
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/** Bodies sent to one Sendy path. */
	private function sendy_bodies( string $path ): array {
		return array_column(
			array_filter( $this->sendy_requests, static fn ( array $request ): bool => $path === $request['path'] ),
			'body'
		);
	}

	/** Register an ability owned by a plugin outside this runtime. */
	private function register_test_ability( string $name, callable $callback ): void {
		WP_Abilities_Registry::get_instance()->register(
			$name,
			array(
				'label'               => $name,
				'description'         => 'Integration test ability.',
				'category'            => 'extrachill-newsletter',
				'input_schema'        => array( 'type' => 'object' ),
				'output_schema'       => array( 'type' => 'object' ),
				'permission_callback' => '__return_true',
				'execute_callback'    => $callback,
			)
		);
		$this->registered_abilities[] = $name;
	}

	/** Remove a real ability for this test, as when its plugin is inactive. */
	private function remove_ability( string $name ): void {
		$this->removed_abilities[ $name ] = WP_Abilities_Registry::get_instance()->unregister( $name );
	}

	/** Put back the exact ability object that was removed. */
	private function restore_ability( string $name, WP_Ability $ability ): void {
		$registry = WP_Abilities_Registry::get_instance();
		$property = new ReflectionProperty( $registry, 'registered_abilities' );
		$property->setValue( $registry, array_merge( $property->getValue( $registry ), array( $name => $ability ) ) );
	}
}
