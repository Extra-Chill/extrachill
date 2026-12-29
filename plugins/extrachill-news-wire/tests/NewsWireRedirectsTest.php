<?php
/**
 * Old /festival-wire/ addresses on the wire site redirect to /news/ for good.
 *
 * @package ExtraChillNewsWire
 */

class NewsWireRedirectsTest extends WP_UnitTestCase {

	/** Header calls that replace the 404's cache policy. */
	private const CACHEABLE = array(
		array( 'header_remove', 'Expires' ),
		array( 'header_remove', 'Pragma' ),
		array( 'header', 'Cache-Control: public, max-age=600' ),
	);

	/** Request path before the test. */
	private ?string $request_uri;

	public function set_up() {
		parent::set_up();
		$this->request_uri = $_SERVER['REQUEST_URI'] ?? null;
		$this->use_permalinks( '/%postname%/' );

		$stories = array(
			'moved-story' => 'publish',
			'draft-story' => 'draft',
		);
		foreach ( $stories as $slug => $status ) {
			self::factory()->post->create(
				array(
					'post_type'   => 'news_wire',
					'post_name'   => $slug,
					'post_status' => $status,
				)
			);
		}
		self::factory()->post->create( array( 'post_name' => 'blog-post' ) );
	}

	public function tear_down() {
		if ( null === $this->request_uri ) {
			unset( $_SERVER['REQUEST_URI'] );
		} else {
			$_SERVER['REQUEST_URI'] = $this->request_uri;
		}
		$this->use_permalinks( '' );
		parent::tear_down();
	}

	/** Switch permalinks. The /news/ rules are only added while a structure is set. */
	private function use_permalinks( string $structure ): void {
		$this->set_permalink_structure( $structure );
		ec_news_wire_register_topic_taxonomy();
		ec_news_wire_register_post_type();
		flush_rewrite_rules( false );
	}

	/**
	 * Request a URL that is a 404 and run the redirect.
	 *
	 * PHPUnit has already printed output, so PHP refuses each header change with a warning. The warning's backtrace
	 * holds the refused call, which shows how the handler changed the 404's cache headers.
	 *
	 * @return array{0:?string,1:?int,2:array<int,array{0:string,1:string}>} Redirect URL, status, and header calls.
	 */
	private function request( string $path ): array {
		$this->go_to( home_url( $path ) );
		$this->assertTrue( is_404() );

		$redirect = array( null, null );
		$capture  = static function ( $location, $status ) use ( &$redirect ) {
			$redirect = array( $location, $status );
			throw new RuntimeException( 'redirected' ); // Stop before the handler exits.
		};
		$changes  = array();
		add_filter( 'wp_redirect', $capture, 10, 2 );
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Restored below.
		set_error_handler(
			static function ( $level, $message ) use ( &$changes ) {
				if ( ! str_contains( $message, 'Cannot modify header information' ) ) {
					return false;
				}
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Reads the refused call.
				$call      = debug_backtrace( 0, 2 )[1];
				$changes[] = array( $call['function'], $call['args'][0] );
				return true;
			},
			E_WARNING
		);
		try {
			ec_news_wire_legacy_redirect();
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'redirected', $e->getMessage() );
		} finally {
			restore_error_handler();
			remove_filter( 'wp_redirect', $capture );
		}
		return array( ...$redirect, $changes );
	}

	public function test_stories_resolve_to_their_news_address(): void {
		$this->assertSame( home_url( '/news/moved-story/' ), ec_news_wire_resolve_legacy_redirect( '/festival-wire/moved-story/' ) );
		$this->assertSame( home_url( '/news/moved-story/' ), ec_news_wire_resolve_legacy_redirect( '/festival-wire/moved-story' ) );
	}

	public function test_archive_and_its_pages_resolve_to_news(): void {
		$this->assertSame( home_url( '/news/' ), ec_news_wire_resolve_legacy_redirect( '/festival-wire/' ) );
		$this->assertSame( home_url( '/news/page/3/' ), ec_news_wire_resolve_legacy_redirect( '/festival-wire/page/3/' ) );
	}

	/** @dataProvider unresolved_paths */
	public function test_other_paths_do_not_resolve( string $path ): void {
		$this->assertNull( ec_news_wire_resolve_legacy_redirect( $path ) );
	}

	public static function unresolved_paths(): array {
		return array(
			'draft'           => array( '/festival-wire/draft-story/' ),
			'other post type' => array( '/festival-wire/blog-post/' ),
			'unknown'         => array( '/festival-wire/unknown/' ),
			'nested'          => array( '/festival-wire/a/b/' ),
			'not legacy'      => array( '/news/moved-story/' ),
			'prefix only'     => array( '/festival-wire-extra/' ),
		);
	}

	public function test_runs_before_wordpress_guesses_a_url(): void {
		$this->assertSame( 1, has_action( 'template_redirect', 'ec_news_wire_legacy_redirect' ) );
		$this->assertGreaterThan( 1, has_action( 'template_redirect', 'redirect_canonical' ) );
	}

	public function test_legacy_404s_become_cacheable_permanent_redirects(): void {
		$this->assertSame( array( home_url( '/news/moved-story/' ), 301, self::CACHEABLE ), $this->request( '/festival-wire/moved-story/' ) );
		$this->assertSame( array( home_url( '/news/' ), 301, self::CACHEABLE ), $this->request( '/festival-wire/' ) );
	}

	/** @dataProvider redirect_statuses */
	public function test_404_cache_policy( int $status, bool $cacheable ): void {
		$expected = $cacheable ? array(
			'Expires'       => null,
			'Pragma'        => null,
			'Cache-Control' => 'public, max-age=600',
		) : array();

		$this->assertSame( $expected, ec_404_redirect_cache_headers( $status, false ) );
		$this->assertSame( array(), ec_404_redirect_cache_headers( $status, true ) );
	}

	public static function redirect_statuses(): array {
		return array(
			'moved permanently'  => array( 301, true ),
			'found'              => array( 302, false ),
			'temporary redirect' => array( 307, false ),
			'permanent redirect' => array( 308, true ),
		);
	}

	public function test_unknown_legacy_paths_stay_uncached_404s(): void {
		$this->assertSame( array( null, null, array() ), $this->request( '/festival-wire/unknown/' ) );
	}

	public function test_query_strings_are_kept_and_not_cached(): void {
		$this->assertSame(
			array( home_url( '/news/moved-story/?utm_source=sample' ), 301, array() ),
			$this->request( '/festival-wire/moved-story/?utm_source=sample' )
		);
	}

	public function test_logged_in_redirects_are_not_cached(): void {
		// Looks up the community site, which does not exist here, and the failed query rolls back this test's posts.
		remove_action( 'wp', 'ec_record_user_activity' );
		wp_set_current_user( self::factory()->user->create() );

		$this->assertSame( array( home_url( '/news/moved-story/' ), 301, array() ), $this->request( '/festival-wire/moved-story/' ) );
	}
}
