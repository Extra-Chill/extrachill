<?php
/**
 * Canonical network sites for tests that run on the managed multisite runtime.
 *
 * The runtime is real multisite but starts with no canonical site, so each test
 * class names the sites it needs and they are created at their production IDs.
 *
 * @package ExtraChillNetwork
 */

trait NetworkSiteFixtures {

	/**
	 * Blog IDs created for the class.
	 *
	 * @var int[]
	 */
	private static array $provisioned_blog_ids = array();

	/**
	 * Post types registered by the current test.
	 *
	 * @var string[]
	 */
	private array $registered_post_types = array();

	/**
	 * Lifetimes given to transients stored during the test, by name.
	 *
	 * The suite keeps transients in the object cache, so no timeout option exists.
	 *
	 * @var int[]
	 */
	private array $transient_lifetimes = array();

	/** Site keys the class needs, besides main. */
	abstract protected static function network_site_keys(): array;

	public static function set_up_before_class() {
		parent::set_up_before_class();
		foreach ( static::network_site_keys() as $site_key ) {
			self::provision_network_site( $site_key );
		}
		foreach ( array_merge( array( 'main' ), static::network_site_keys() ) as $site_key ) {
			ec_with_blog( (int) ec_get_blog_id( $site_key ), array( self::class, 'create_event_dates_table' ) );
		}
	}

	/**
	 * Give the current site the table Data Machine Events writes when an event is saved.
	 *
	 * Without it that write fails, and SQLite then rolls back everything the test created.
	 */
	public static function create_event_dates_table(): void {
		if ( ! \DataMachineEvents\Core\EventDatesTable::table_exists() ) {
			\DataMachineEvents\Core\EventDatesTable::create_table();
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
		// The suite flushes the object cache; drop the generations read before that.
		ec_forget_artist_identity();
		extrachill_cross_site_links_cache_generation( true );
		$this->transient_lifetimes = array();
		add_action(
			'set_transient',
			function ( $transient, $value, $expiration ): void {
				$this->transient_lifetimes[ $transient ] = (int) $expiration;
			},
			10,
			3
		);
	}

	public function tear_down() {
		while ( ms_is_switched() ) {
			restore_current_blog();
		}
		foreach ( $this->registered_post_types as $post_type ) {
			unregister_post_type( $post_type );
		}
		$this->registered_post_types = array();
		parent::tear_down();
	}

	/** Create one site at its canonical blog ID. */
	private static function provision_network_site( string $site_key ): void {
		global $wpdb;

		$blog_id = (int) ec_get_blog_id( $site_key );
		$wpdb->insert(
			$wpdb->blogs,
			array(
				'blog_id'      => $blog_id,
				'site_id'      => 1,
				'domain'       => (string) wp_parse_url( (string) ec_get_site_url( $site_key ), PHP_URL_HOST ),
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
					'home'    => (string) ec_get_site_url( $site_key ),
					'siteurl' => (string) ec_get_site_url( $site_key ),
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

	/** Register a post type its owning plugin would register, with network taxonomies. */
	private function register_owner_post_type( string $post_type, array $taxonomies = array(), array $args = array() ): void {
		if ( ! post_type_exists( $post_type ) ) {
			register_post_type( $post_type, array_merge( array( 'public' => true ), $args ) );
			$this->registered_post_types[] = $post_type;
		}
		foreach ( $taxonomies as $taxonomy ) {
			register_taxonomy_for_object_type( $taxonomy, $post_type );
		}
	}

	/** Assert that code under test left the blog context as it found it. */
	private function assert_blog_context( int $blog_id, int $depth, string $message = '' ): void {
		$this->assertSame( $blog_id, get_current_blog_id(), $message );
		$this->assertCount( $depth, $GLOBALS['_wp_switched_stack'] ?? array(), $message );
	}

	/** Create an artist term on the current blog. */
	private function create_artist_term( string $slug, string $name, array $args = array() ): int {
		return self::factory()->term->create(
			array_merge(
				array(
					'taxonomy' => 'artist',
					'slug'     => $slug,
					'name'     => $name,
				),
				$args
			)
		);
	}

	/** Create an artist profile on the artist site, optionally pointing at a main-site term. */
	private function create_artist_profile( array $post = array(), $term_id = null ): int {
		return $this->on_site(
			'artist',
			static function () use ( $post, $term_id ): int {
				$profile_id = self::factory()->post->create( array_merge( array( 'post_type' => 'artist_profile' ), $post ) );
				if ( null !== $term_id ) {
					update_post_meta( $profile_id, '_artist_term_id', $term_id );
				}
				return $profile_id;
			}
		);
	}

	/** The term a profile points at, or '' when it points nowhere. */
	private function profile_term_id( int $profile_id ) {
		return $this->on_site( 'artist', static fn () => get_post_meta( $profile_id, '_artist_term_id', true ) );
	}

	/** Count the switch_to_blog() calls a callback makes. */
	private function count_blog_switches( callable $callback ): int {
		$switches = 0;
		$counter  = static function ( $new_blog_id, $old_blog_id, $context ) use ( &$switches ): void {
			$switches += 'switch' === $context ? 1 : 0;
		};
		add_action( 'switch_blog', $counter, 10, 3 );
		try {
			$callback();
		} finally {
			remove_action( 'switch_blog', $counter, 10 );
		}
		return $switches;
	}
}
