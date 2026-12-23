<?php
/**
 * Shared base for the Link Pages WordPress tests.
 *
 * @package ExtraChillLinkPages
 */

/**
 * Runs each test on the real Link Pages site of a real multisite network.
 *
 * Extrachill-network stores Link Pages on site 13; the fixture owners live on
 * the Artist (4) and Events (7) sites, as they do in production. The sites come
 * from tests/support/harness-topology.
 */
abstract class LinkPagesTestCase extends WP_UnitTestCase {

	/** The site and switch stack the suite was on before the test. */
	private array $suite_site = array();

	/** Superglobals as they were before the test. */
	private array $request_globals = array();

	/** Provider registries as the loaded plugins filled them, as [registry, property, value]. */
	private array $registries = array();

	/** The last redirect sent, as [url, status, safe]. */
	protected ?array $redirect = null;

	/** The last HTTP status sent. */
	protected ?int $status = null;

	/** Cross-site requests sent, as [site key, method, path, args]. */
	protected array $cross_site_requests = array();

	/** What the other site answers: an array, or a WP_Error when it is unreachable. */
	protected $cross_site_response = array();

	/** Advisory lock queries sent, as ['GET', 'RELEASE', ...]. */
	protected array $lock_queries = array();

	/** Start each test as a request routed to the Link Pages site. */
	public function set_up(): void {
		parent::set_up();
		$this->request_globals = array( $_SERVER, $_GET, $_POST, $_REQUEST );
		$this->suite_site      = array( get_current_blog_id(), $GLOBALS['_wp_switched_stack'] ?? array(), $GLOBALS['switched'] ?? false, $GLOBALS['ec_network_request_blog_id'] ?? null );
		$this->route_to( (int) ec_get_blog_id( 'link_pages' ) );
		ec_register_link_page_post_type();
		register_post_type( 'profile', array( 'public' => true ) );
		register_taxonomy( 'place', 'post' );
		add_filter( 'ec_link_page_terminate_request', '__return_false' );
		$this->clear_providers();
		$this->clear_link_page_globals();
		$this->watch_response();
		add_filter( 'pre_http_request', array( $this, 'answer_cross_site_request' ), 10, 3 );
		add_filter(
			'query',
			function ( $query ) {
				if ( preg_match( '/^SELECT (GET|RELEASE)_LOCK\(/', $query, $matches ) ) {
					$this->lock_queries[] = $matches[1];
				}
				return $query;
			}
		);
	}

	/** Return to the site and request the suite was using. */
	public function tear_down(): void {
		restore_error_handler();
		list( $_SERVER, $_GET, $_POST, $_REQUEST ) = $this->request_globals;
		$this->clear_link_page_globals();
		foreach ( $this->registries as list( $registry, $property, $value ) ) {
			$property->setValue( $registry, $value );
		}
		list( $blog_id, $stack, $switched, $request_blog_id ) = $this->suite_site;
		$this->route_to( $blog_id );
		$GLOBALS['_wp_switched_stack']         = $stack;
		$GLOBALS['switched']                   = $switched;
		$GLOBALS['ec_network_request_blog_id'] = $request_blog_id;
		parent::tear_down();
	}

	/** Record the status and redirect a request sends; PHPUnit has already printed output, so headers cannot be. */
	private function watch_response(): void {
		$safe = false;
		add_filter(
			'wp_safe_redirect_fallback',
			static function ( $fallback ) use ( &$safe ) {
				$safe = true;
				return $fallback;
			}
		);
		add_filter(
			'wp_redirect',
			function ( $location, $status ) use ( &$safe ) {
				$this->redirect = array( $location, $status, $safe );
				$safe           = false;
				return $location;
			},
			10,
			2
		);
		add_filter(
			'status_header',
			function ( $header, $code ) {
				$this->status = (int) $code;
				return $header;
			},
			10,
			2
		);
		$previous = set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- only the header warning is swallowed.
			static function ( ...$error ) use ( &$previous ) {
				return str_starts_with( $error[1], 'Cannot modify header information' ) || ( $previous && $previous( ...$error ) );
			}
		);
	}

	/** Answer the loopback request extrachill-network sends for work another site owns. */
	public function answer_cross_site_request( $response, $request, $url ) {
		if ( ! str_starts_with( $url, 'https://127.0.0.1/wp-json/' ) ) {
			return $response;
		}
		$keys = array();
		foreach ( array_keys( ec_get_blog_ids() ) as $key ) {
			$keys[ (string) wp_parse_url( (string) ec_get_site_url( $key ), PHP_URL_HOST ) ] = $key;
		}
		$args = isset( $request['body'] ) ? array( 'body' => json_decode( $request['body'], true ) ) : array();
		wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		if ( $query ) {
			$args['query'] = $query;
		}
		$this->cross_site_requests[] = array(
			$keys[ $request['headers']['Host'] ],
			$request['method'],
			substr( (string) wp_parse_url( $url, PHP_URL_PATH ), strlen( '/wp-json' ) ),
			$args,
		);
		if ( is_wp_error( $this->cross_site_response ) ) {
			return $this->cross_site_response;
		}
		return array(
			'headers'  => array(),
			'body'     => wp_json_encode( $this->cross_site_response ),
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/** Turn the Link Page tabs rollout on for everyone, or off again. */
	protected function set_tabs_rollout( bool $enabled ): void {
		add_filter( 'ec_feature_ceilings', static fn( $ceilings ) => array( 'link_page_tabs' => 'public' ) + $ceilings, 20 );
		update_site_option( 'ec_feature_tier_link_page_tabs', $enabled ? 'public' : 'admin' );
	}

	/** Route a request at the public Link Page host through a fresh main query. */
	protected function request( string $uri, string $host = 'extrachill.link', array $flags = array( 'is_404' => true ) ): void {
		$_SERVER['HTTP_HOST']   = $host;
		$_SERVER['REQUEST_URI'] = $uri;
		$GLOBALS['wp_query']    = new WP_Query(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- a new request.
		$GLOBALS['wp_query']->posts = array();
		foreach ( $flags as $flag => $value ) {
			$GLOBALS['wp_query']->$flag = $value;
		}
		$this->redirect = null;
		$this->status   = null;
	}

	/** Render the public page template for the current query. */
	protected function render_page(): string {
		$GLOBALS['wp_styles'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- styles print once per request.
		return self::render( static fn() => require dirname( __DIR__, 2 ) . '/templates/single-link-page.php' );
	}

	/** Keep the arguments of every later call to an action. */
	protected function spy_action( string $hook ): ArrayObject {
		$calls = new ArrayObject();
		add_action( $hook, static fn( ...$args ) => $calls->append( $args ), 10, 9 );
		return $calls;
	}

	/** Refuse the given meta writes, counted from 1 across all following writes. */
	protected function fail_meta_writes( int ...$failing ): void {
		$writes = 0;
		foreach ( array( 'update', 'delete' ) as $operation ) {
			add_filter(
				$operation . '_post_metadata',
				static function ( $check ) use ( &$writes, $failing ) {
					return in_array( ++$writes, $failing, true ) ? false : $check;
				}
			);
		}
	}

	/** Refuse every advisory lock until the returned callback runs. */
	protected function refuse_locks(): callable {
		$refuse = static fn( $query ) => str_starts_with( $query, 'SELECT GET_LOCK(' ) ? 'SELECT 0' : $query;
		add_filter( 'query', $refuse );
		return static fn() => remove_filter( 'query', $refuse );
	}

	/** Whether an advisory lock is held right now. */
	protected function lock_is_held(): bool {
		$counts = array_count_values( $this->lock_queries );
		return ( $counts['GET'] ?? 0 ) > ( $counts['RELEASE'] ?? 0 );
	}

	/** Every stored post of the current site, for before/after comparisons. */
	protected function stored_posts(): array {
		global $wpdb;
		return $wpdb->get_results( "SELECT ID, post_title, post_name, post_status, post_type, post_author, post_content FROM {$wpdb->posts} ORDER BY ID", ARRAY_A );
	}

	/** Make a site the one the current request was routed to, not one it switched into. */
	protected function route_to( int $blog_id ): void {
		switch_to_blog( $blog_id );
		$GLOBALS['_wp_switched_stack']         = array();
		$GLOBALS['switched']                   = false;
		$GLOBALS['ec_network_request_blog_id'] = $blog_id;
	}

	/** Start from empty registries; they are append-only for the life of a request. */
	protected function clear_providers(): void {
		$first = array() === $this->registries;
		foreach (
			array(
				array( ec_link_page_owner_compatibility_registry(), 'providers' ),
				array( ec_link_page_operation_provider_registry(), 'providers' ),
				array( ec_link_page_public_projection_registry(), 'providers' ),
				array( ec_link_page_section_source_registry(), 'sources' ),
			) as list( $registry, $name )
		) {
			$property = ( new ReflectionObject( $registry ) )->getProperty( $name );
			if ( $first ) {
				$this->registries[] = array( $registry, $property, $property->getValue( $registry ) );
			}
			$property->setValue( $registry, array() );
		}
	}

	/** Forget per-request runtime state. */
	private function clear_link_page_globals(): void {
		unset(
			$GLOBALS['ec_link_pages_runtime_error'],
			$GLOBALS['ec_link_pages_queued_site_flushes'],
			$GLOBALS['ec_link_page_feed_item_counts'],
			$GLOBALS['ec_link_page_tab_route'],
			$GLOBALS['ec_link_page_tool_route'],
			$GLOBALS['ec_link_page_edit_request']
		);
	}

	/** Create a post with a fixed ID on the current site. */
	protected function create_post( int $id, string $type, array $args = array() ): int {
		$created = self::factory()->post->create(
			$args + array(
				'import_id'    => $id,
				'post_type'    => $type,
				'post_status'  => 'publish',
				'post_title'   => 'Fixture ' . $id,
				'post_content' => '',
				'post_excerpt' => '',
			)
		);
		$this->assertSame( $id, $created, 'The fixture ID must be free.' );
		return $created;
	}

	/** Create a published Link Page. */
	protected function create_link_page( int $id = 40, array $args = array() ): int {
		return $this->create_post( $id, 'ec_link_page', $args );
	}

	/** Create a `profile` owner on the Artist site; its reference is post:4:profile:<id>. */
	protected function create_profile( int $id = 20, array $args = array() ): string {
		ec_with_blog( (int) ec_get_blog_id( 'artist' ), fn() => $this->create_post( $id, 'profile', $args ) );
		return 'post:4:profile:' . $id;
	}

	/** Create a `place` term owner on the Events site; its reference is term:7:place:<id>. */
	protected function create_place( int $id = 30, string $taxonomy = 'place' ): string {
		return ec_with_blog(
			(int) ec_get_blog_id( 'events' ),
			static function () use ( $id, $taxonomy ): string {
				global $wpdb;
				$wpdb->insert( $wpdb->terms, array( 'term_id' => $id, 'name' => 'Place ' . $id, 'slug' => 'place-' . $id ) );
				$wpdb->insert( $wpdb->term_taxonomy, array( 'term_id' => $id, 'taxonomy' => $taxonomy, 'description' => '' ) );
				clean_term_cache( $id, $taxonomy );
				return 'term:7:' . $taxonomy . ':' . $id;
			}
		);
	}

	/** Create an image attachment with a fixed ID and return its public URL. */
	protected function create_image( int $id ): string {
		$this->create_post( $id, 'attachment', array( 'post_status' => 'inherit', 'post_mime_type' => 'image/jpeg' ) );
		update_post_meta( $id, '_wp_attached_file', 'fixture-' . $id . '.jpg' );
		return (string) wp_get_attachment_url( $id );
	}

	/** Return the error code, failing when the result is not an error. */
	protected function error_code( $result ): string {
		$this->assertInstanceOf( WP_Error::class, $result );
		return $result->get_error_code();
	}

	/** Every stored meta row of the current site, for before/after comparisons. */
	protected function stored_meta(): array {
		global $wpdb;
		return $wpdb->get_results( "SELECT * FROM {$wpdb->postmeta} ORDER BY meta_id", ARRAY_A );
	}

	/** Return what a callback prints. */
	protected static function render( callable $callback ): string {
		$level = ob_get_level();
		ob_start();
		try {
			$callback();
			return (string) ob_get_contents();
		} finally {
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
		}
	}
}
