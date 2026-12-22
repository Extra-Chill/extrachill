<?php
/**
 * Frontend paths resolve only from a complete scan of every network site.
 *
 * @package ExtraChillNetwork
 */

declare( strict_types=1 );

require_once __DIR__ . '/support/CrossSiteHttpFixtures.php';

/**
 * @group cross-site
 */
final class FrontendPathResolverTest extends WP_UnitTestCase {
	use CrossSiteHttpFixtures;

	private const PROBE = '/extrachill-network/v1/frontend-path-resolution';

	/**
	 * What each site finds, by site key and path.
	 *
	 * @var array<string,array<string,array<string,mixed>>>
	 */
	private array $candidates = array();

	/**
	 * Complete answers that replace a site's normal one.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	private array $overrides = array();

	public function set_up() {
		parent::set_up();
		$this->intercept_http();
		$this->candidates = array();
		$this->overrides  = array();

		$site_keys                         = array_flip( array_map( static fn ( $key ) => wp_parse_url( ec_get_site_url( $key ), PHP_URL_HOST ), array_combine( array_keys( ec_get_blog_ids() ), array_keys( ec_get_blog_ids() ) ) ) );
		$this->http_answers[ self::PROBE ] = function ( array $args ) use ( $site_keys ): array {
			$site_key = $site_keys[ $args['headers']['Host'] ];
			if ( isset( $this->overrides[ $site_key ] ) ) {
				return $this->overrides[ $site_key ];
			}
			$results = array();
			foreach ( json_decode( $args['body'], true )['paths'] as $path ) {
				$candidate        = $this->candidates[ $site_key ][ $path ] ?? null;
				$results[ $path ] = null === $candidate ? array( 'status' => 'unresolved' ) : array(
					'status'    => 'resolved',
					'candidate' => $candidate,
				);
			}
			return $this->http_answer(
				200,
				array(
					'status'  => 'complete',
					'results' => $results,
				)
			);
		};
	}

	/** Let a site find a path. */
	private function found( string $site_key, int $post_id, string $post_type, string $path, array $changes = array() ): void {
		$this->candidates[ $site_key ][ $path ] = array_merge(
			array(
				'blog_id'        => (int) ec_get_blog_id( $site_key ),
				'post_id'        => $post_id,
				'post_type'      => $post_type,
				'canonical_url'  => ec_get_site_url( $site_key ) . $path,
				'canonical_path' => $path,
			),
			$changes
		);
	}

	public function test_batch_asks_every_site_once_with_unique_normalized_paths(): void {
		$this->found( 'main', 10, 'post', '/main/' );
		$this->found( 'events', 20, 'data_machine_events', '/events/sample/' );

		$batch = ec_resolve_frontend_paths( array( '/main/?ref=x#one', '/events/sample/', '/main/' ) );

		$this->assertSame( 'complete', $batch['scan']['status'] );
		$this->assertSame( array( 'resolved', 'resolved', 'resolved' ), array_column( $batch['results'], 'status' ) );
		$this->assertSame( 1, $batch['results'][0]['candidate']['blog_id'] );
		$this->assertSame( 7, $batch['results'][1]['candidate']['blog_id'] );

		$hosts = array_column( array_column( $this->http_requests, 'headers' ), 'Host' );
		$this->assertCount( count( ec_get_blog_ids() ), $hosts );
		$this->assertSame( $hosts, array_unique( $hosts ) );
		foreach ( $this->http_requests as $request ) {
			$this->assertSame( 'POST', $request['args']['method'] );
			$this->assertSame( array( '/main/', '/events/sample/' ), json_decode( $request['args']['body'], true )['paths'] );
			$this->assertSame( 15.0, $request['args']['timeout'], 'A maximum-size scan needs the full timeout.' );
		}
	}

	public function test_single_path_uses_the_batch_contract(): void {
		$this->found( 'main', 10, 'post', '/main/' );

		$single = ec_resolve_frontend_path( '/main/' );

		$this->assertSame( 'resolved', $single['status'] );
		$this->assertSame( 'complete', $single['scan']['status'] );
		$this->assertCount( count( ec_get_blog_ids() ), $this->http_requests );
	}

	public function test_timeout_is_clamped(): void {
		$this->assertSame( 'complete', ec_resolve_frontend_paths( array( '/main/' ), array( 'timeout' => 99 ) )['scan']['status'] );
		$this->assertSame( 15.0, $this->last_http_request()['args']['timeout'] );

		ec_resolve_frontend_paths( array( '/main/' ), array( 'timeout' => 0 ) );
		$this->assertSame( 1.0, $this->last_http_request()['args']['timeout'] );
	}

	public function test_one_failed_site_makes_the_scan_incomplete(): void {
		$this->found( 'main', 10, 'post', '/main/' );
		$this->overrides['wire'] = $this->http_answer(
			503,
			array(
				'code'    => 'target_down',
				'message' => 'Wire unavailable.',
			)
		);

		$partial = ec_resolve_frontend_paths( array( '/main/' ) );
		$this->assertSame( 'incomplete', $partial['scan']['status'] );
		$this->assertSame( 'incomplete', $partial['results'][0]['status'], 'A partial scan never claims a unique match.' );
		$this->assertSame( 'target_down', $partial['results'][0]['failures'][0]['code'] );

		$this->overrides['wire'] = $this->http_answer(
			200,
			array(
				'status'  => 'complete',
				'results' => array(),
			)
		);
		$malformed               = ec_resolve_frontend_paths( array( '/main/' ) );
		$this->assertSame( 'incomplete', $malformed['results'][0]['status'] );
		$this->assertSame( 'malformed_response', $malformed['scan']['failures'][0]['code'] );
	}

	public function test_the_same_path_on_two_sites_is_ambiguous(): void {
		$this->found( 'wire', 30, 'festival_wire', '/shared/' );
		$this->found( 'main', 10, 'post', '/shared/' );

		$result = ec_resolve_frontend_paths( array( '/shared/' ) )['results'][0];

		$this->assertSame( 'ambiguous', $result['status'] );
		$this->assertSame( array( 1, 11 ), array_column( $result['candidates'], 'blog_id' ), 'Candidates are ordered by site.' );
	}

	public function test_path_no_site_knows_is_unresolved(): void {
		$this->assertSame( 'unresolved', ec_resolve_frontend_paths( array( '/missing/' ) )['results'][0]['status'] );
	}

	/** @dataProvider provide_oversized_batches */
	public function test_oversized_input_is_rejected_before_any_request( array $paths, string $code ): void {
		$batch = ec_resolve_frontend_paths( $paths );

		$this->assertSame( 'incomplete', $batch['scan']['status'] );
		$this->assertSame( $code, $batch['scan']['failures'][0]['code'] );
		$this->assertSame( count( $paths ), $batch['scan']['failures'][0]['input_count'] );
		$this->assertSame( array(), $batch['results'] );
		$this->assertSame( array(), $this->http_requests );
	}

	public static function provide_oversized_batches(): array {
		return array(
			'count before deduplication' => array( array_fill( 0, 101, '/duplicate/' ), 'too_many_inputs' ),
			'one long path'              => array( array( '/' . str_repeat( 'a', 2048 ) ), 'input_too_large' ),
			'total bytes'                => array( array_fill( 0, 33, '/' . str_repeat( 'a', 2046 ) ), 'input_too_large' ),
		);
	}

	public function test_single_path_keeps_the_rejection_evidence(): void {
		$result = ec_resolve_frontend_path( '/' . str_repeat( 'a', EC_FRONTEND_PATH_RESOLVER_MAX_PATH_BYTES ) );

		$this->assertSame( 'incomplete', $result['status'] );
		$this->assertNull( $result['path'] );
		$this->assertSame( 'input_too_large', $result['scan']['failures'][0]['code'] );
	}

	public function test_invalid_paths_cause_no_requests(): void {
		$this->assertSame( 'complete', ec_resolve_frontend_paths( array_fill( 0, 100, 'not-a-path' ) )['scan']['status'] );
		$this->assertSame( array(), $this->http_requests );
	}

	public function test_maximum_batch_resolves(): void {
		$batch = ec_resolve_frontend_paths( array_map( static fn ( int $index ) => "/batch-{$index}/", range( 1, 100 ) ) );

		$this->assertSame( 'complete', $batch['scan']['status'] );
		$this->assertCount( 100, $batch['results'] );
	}

	/** @dataProvider provide_invalid_candidates */
	public function test_malformed_candidate_makes_the_result_incomplete( array $changes ): void {
		$this->found( 'main', 10, 'post', '/strict/', $changes );

		$this->assertSame( 'incomplete', ec_resolve_frontend_paths( array( '/strict/' ) )['results'][0]['status'] );
	}

	public static function provide_invalid_candidates(): array {
		return array(
			'wrong host' => array( array( 'canonical_url' => 'https://wire.extrachill.com/strict/' ) ),
			'bad url'    => array( array( 'canonical_url' => 'not a URL' ) ),
			'url path'   => array( array( 'canonical_url' => 'https://extrachill.com/other/' ) ),
			'path'       => array( array( 'canonical_path' => '/other/' ) ),
			'post id'    => array( array( 'post_id' => '10' ) ),
			'zero id'    => array( array( 'post_id' => 0 ) ),
			'blog id'    => array( array( 'blog_id' => 7 ) ),
			'post type'  => array( array( 'post_type' => '' ) ),
		);
	}

	public function test_local_probe_resolves_only_published_canonical_paths(): void {
		$this->set_permalink_structure( '/%category%/%postname%/' );
		// Changing the structure drops the %category% rewrite tag.
		add_rewrite_tag( '%category%', '(.+?)', 'category_name=' );
		flush_rewrite_rules( false );
		// Someone who may edit drafts can query them, so the resolver itself must refuse.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$category = self::factory()->category->create( array( 'slug' => 'news' ) );
		$post     = array(
			'post_name'     => 'canonical',
			'post_category' => array( $category ),
		);
		$post_id  = self::factory()->post->create( $post );
		$draft_id = self::factory()->post->create(
			array(
				'post_name'   => 'draft',
				'post_status' => 'draft',
			) + $post
		);

		$resolved = ec_frontend_path_resolve_local( '/news/canonical/' );
		$this->assertSame( 'resolved', $resolved['status'] );
		$this->assertSame( $post_id, $resolved['candidate']['post_id'] );

		$this->assertSame( $post_id, url_to_postid( home_url( '/wrong/canonical/' ) ) );
		$this->assertSame( 'unresolved', ec_frontend_path_resolve_local( '/wrong/canonical/' )['status'] );

		$this->assertSame( $draft_id, url_to_postid( home_url( '/news/draft/' ) ) );
		$this->assertSame( 'unresolved', ec_frontend_path_resolve_local( '/news/draft/' )['status'] );
	}
}
