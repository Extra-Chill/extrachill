<?php
/**
 * Background RSS/Atom ingestion for Link Page feed sections.
 *
 * @package ExtraChillLinkPages
 */

use DataMachine\Core\HttpClient;
require_once __DIR__ . '/support/LinkPagesTestCase.php';

require_once __DIR__ . '/support/class-httpclient.php';

/** Exercise fetch, parse, storage, registry sync and rendering of rss sources. */
final class FeedIngestionTest extends LinkPagesTestCase {
	// Fetched hosts are public IP literals: WordPress resolves names before a request, and tests have no DNS.
	private const CHUBES = 'https://203.0.113.10/feed/';
	private const WPCOM  = 'https://198.51.100.20/blog/author/chubes4/feed/';
	private const ATOM   = 'https://example.org/atom.xml';
	private const HERO   = 'https://198.51.100.20/blog/hero.jpg';

	/** Whether this test stores local thumbnails. */
	private bool $thumbs = false;

	/** HEAD answers by URL, as a WP_Error or [status, location]; other URLs answer 200. */
	private array $head = array();

	/** HEAD requests sent, as [url, request arguments]. */
	private array $head_calls = array();

	/** Image crops made, as [width, height, crop]. */
	private array $crops = array();

	public function set_up(): void {
		parent::set_up();
		HttpClient::reset();
		$this->create_link_page( 40, array( 'post_title' => 'Chubes', 'post_name' => 'chubes' ) );
		ec_register_link_page_feed_sources();
		add_filter( 'ec_link_page_feed_local_thumbnails', fn() => $this->thumbs );
		add_filter(
			'pre_http_request',
			function ( $response, $request, $url ) {
				if ( 'HEAD' !== $request['method'] ) {
					return $response;
				}
				$this->head_calls[] = array( $url, $request );
				$answer             = $this->head[ $url ] ?? array( 200, '' );
				return is_wp_error( $answer ) ? $answer : array(
					'response' => array( 'code' => $answer[0] ),
					'headers'  => array_filter( array( 'location' => $answer[1] ) ),
				);
			},
			10,
			3
		);
		add_filter(
			'image_resize_dimensions',
			function ( $dimensions, $from_width, $from_height, $width, $height, $crop ) {
				$this->crops[] = array( $width, $height, $crop );
				return $dimensions;
			},
			10,
			6
		);
		$this->remove_thumbs();
	}

	public function tear_down(): void {
		$this->remove_thumbs();
		parent::tear_down();
	}

	private static function png( int $width = 1200, int $height = 630 ): string {
		return self::render( static fn() => imagepng( imagecreatetruecolor( $width, $height ) ) );
	}

	private static function stored_size( string $file ): array {
		return array_slice( getimagesize( ec_link_page_feed_thumb_location( 40 )['dir'] . '/' . $file ), 0, 2 );
	}

	private function remove_thumbs(): void {
		$dir = ec_link_page_feed_thumb_location( 40 )['dir'];
		foreach ( is_dir( $dir ) ? glob( $dir . '/*' ) : array() as $file ) {
			unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- test cleanup.
		}
	}

	private function wpcom_item(): array {
		return get_post_meta( 40, EC_LINK_PAGE_FEED_ITEMS_META, true )[ ec_link_page_feed_source_key( self::WPCOM ) ]['items'][0];
	}

	private function feed_section( array $sources ): array {
		return array(
			'id'            => '40-section-7',
			'type'          => 'feed',
			'section_title' => 'Writing',
			'source_config' => array(
				'limit'   => 10,
				'sources' => $sources,
			),
			'links'         => array(),
		);
	}

	private function configure( array $sources ): void {
		update_post_meta( 40, '_link_page_links', array( $this->feed_section( $sources ) ) );
	}

	private static function ok( string $body ): array {
		return array(
			'success'     => true,
			'data'        => $body,
			'status_code' => 200,
		);
	}

	private static function rss_without_images(): string {
		return '<?xml version="1.0"?><rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/"><channel><title>chubes.net</title>'
			. '<item><title>Older &amp; wiser</title><link>https://203.0.113.10/older/</link><guid isPermaLink="false">https://203.0.113.10/?p=1</guid><pubDate>Mon, 01 Jun 2026 10:00:00 +0000</pubDate><description><![CDATA[<p>Old <b>post</b></p>]]></description></item>'
			. '<item><title>Newest</title><link>https://203.0.113.10/newest/</link><guid isPermaLink="false">https://203.0.113.10/?p=2</guid><pubDate>Mon, 01 Nov 2026 10:00:00 +0000</pubDate><content:encoded><![CDATA[<p>No images here.</p>]]></content:encoded></item>'
			. '</channel></rss>';
	}

	private static function wpcom_rss(): string {
		return '<?xml version="1.0"?><rss version="2.0" xmlns:media="http://search.yahoo.com/mrss/"><channel><title>Chris Huber – WordPress.com Blog</title>'
			. '<item><title>Connect Your AI to WordPress.com: 7 Ways To Get More Done</title><link>https://198.51.100.20/blog/2026/10/06/connect-ai/</link><guid>https://198.51.100.20/blog/?p=99</guid><pubDate>Tue, 06 Oct 2026 12:00:00 +0000</pubDate>'
			. '<media:thumbnail url="https://198.51.100.20/blog/thumb.jpg"/><media:content url="https://198.51.100.20/blog/hero.jpg" medium="image"/></item>'
			. '</channel></rss>';
	}

	public function test_parses_rss_items_and_feed_media_in_priority_order(): void {
		$parsed = ec_parse_link_page_feed( self::wpcom_rss() );
		$this->assertSame( 'Chris Huber – WordPress.com Blog', $parsed['title'] );
		$this->assertSame( 'https://198.51.100.20/blog/hero.jpg', $parsed['items'][0]['image'] );
		$this->assertSame( 'https://198.51.100.20/blog/?p=99', $parsed['items'][0]['guid'] );
		$this->assertSame( '2026-10-06T12:00:00+00:00', $parsed['items'][0]['date'] );

		$enclosure = '<rss version="2.0"><channel><title>X</title><item><title>A</title><link>https://x.test/a</link><enclosure url="https://x.test/a.mp3" type="audio/mpeg"/><enclosure url="https://x.test/a.png" type="image/png"/><description><![CDATA[<img src="https://x.test/inline.jpg">]]></description></item></channel></rss>';
		$this->assertSame( 'https://x.test/a.png', ec_parse_link_page_feed( $enclosure )['items'][0]['image'] );

		$inline = '<rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/"><channel><title>X</title><item><title>A</title><link>https://x.test/a</link><content:encoded><![CDATA[<p><img class="x" src="https://x.test/inline.jpg?w=1&amp;h=2"></p>]]></content:encoded></item></channel></rss>';
		$this->assertSame( 'https://x.test/inline.jpg?w=1&h=2', ec_parse_link_page_feed( $inline )['items'][0]['image'] );

		$plain = ec_parse_link_page_feed( self::rss_without_images() );
		$this->assertSame( 'Older & wiser', $plain['items'][0]['title'] );
		$this->assertSame( 'Old post', $plain['items'][0]['excerpt'] );
		$this->assertSame( '', $plain['items'][1]['image'] );
	}

	public function test_parses_atom_and_rejects_non_feeds(): void {
		$atom   = '<?xml version="1.0"?><feed xmlns="http://www.w3.org/2005/Atom" xmlns:media="http://search.yahoo.com/mrss/"><title>Atom Site</title>'
			. '<entry><id>tag:example.org,2026:1</id><title>Atom entry</title><link rel="replies" href="https://example.org/comments"/><link rel="alternate" href="https://example.org/entry"/>'
			. '<updated>2026-07-02T00:00:00Z</updated><published>2026-07-01T00:00:00Z</published><summary>Summary text</summary><media:thumbnail url="https://example.org/t.jpg"/></entry></feed>';
		$parsed = ec_parse_link_page_feed( $atom );
		$this->assertSame( 'Atom Site', $parsed['title'] );
		$this->assertSame(
			array(
				'guid'    => 'tag:example.org,2026:1',
				'title'   => 'Atom entry',
				'url'     => 'https://example.org/entry',
				'date'    => '2026-07-01T00:00:00+00:00',
				'excerpt' => 'Summary text',
				'image'   => 'https://example.org/t.jpg',
			),
			$parsed['items'][0]
		);
		$this->assertSame( 'link_page_feed_invalid', ec_parse_link_page_feed( '<html><body>nope</body></html>' )->get_error_code() );
		$this->assertSame( 'link_page_feed_invalid', ec_parse_link_page_feed( 'not xml' )->get_error_code() );
	}

	public function test_fetch_retries_with_browser_user_agent_after_403(): void {
		HttpClient::$responses[ self::WPCOM ] = array(
			array(
				'success'     => false,
				'error'       => 'Forbidden',
				'status_code' => 403,
			),
			self::ok( self::wpcom_rss() ),
		);
		$this->assertSame( self::wpcom_rss(), ec_fetch_link_page_feed_url( self::WPCOM ) );
		$this->assertCount( 2, HttpClient::$calls );
		$this->assertFalse( HttpClient::$calls[0][1]['browser_mode'] );
		$this->assertTrue( HttpClient::$calls[1][1]['browser_mode'] );

		HttpClient::reset();
		$this->assertSame( 'link_page_feed_fetch_failed', ec_fetch_link_page_feed_url( 'https://203.0.113.21/feed' )->get_error_code() );
		$this->assertCount( 1, HttpClient::$calls, 'Only a 403 triggers the browser retry.' );

		HttpClient::reset();
		// The sandbox lets WordPress reach private hosts; production does not.
		remove_all_filters( 'http_request_host_is_external' );
		$this->assertSame( 'link_page_feed_url_rejected', $this->error_code( ec_fetch_link_page_feed_url( 'https://10.0.0.5/feed' ) ) );
		$this->assertSame( array(), HttpClient::$calls, 'Private hosts are never requested.' );
	}

	public function test_ingestion_stores_dedupes_resolves_og_image_and_renders_merged_feed(): void {
		$this->configure(
			array(
				array(
					'type'  => 'rss',
					'url'   => self::CHUBES,
					'label' => 'chubes.net',
				),
				array(
					'type' => 'rss',
					'url'  => self::WPCOM,
				),
			)
		);
		HttpClient::$responses[ self::CHUBES ]               = array( self::ok( self::rss_without_images() ) );
		HttpClient::$responses[ self::WPCOM ]                = array(
			array(
				'success'     => false,
				'status_code' => 403,
			),
			self::ok( self::wpcom_rss() ),
		);
		HttpClient::$responses['https://203.0.113.10/newest/'] = array( self::ok( '<html><head><meta property="og:image" content="https://203.0.113.10/og.png"></head></html>' ) );

		$purges  = $this->spy_action( 'extrachill_cache_purge_post' );
		$results = ec_ingest_link_page_feeds( 40 );
		$this->assertSame( array( true, true ), array_values( $results ) );
		$stored = get_post_meta( 40, EC_LINK_PAGE_FEED_ITEMS_META, true );
		$chubes = $stored[ ec_link_page_feed_source_key( self::CHUBES ) ];
		$this->assertSame( 'chubes.net', $chubes['title'] );
		$this->assertSame( array( 'Newest', 'Older & wiser' ), array_column( $chubes['items'], 'title' ) );
		$this->assertSame( 'https://203.0.113.10/og.png', $chubes['items'][0]['image'] );
		$this->assertTrue( $chubes['items'][1]['image_checked'] );
		$this->assertSame( '', $chubes['items'][1]['image'] );
		$this->assertContains( 40, array_column( $purges->getArrayCopy(), 0 ) );

		// A second poll re-requests feeds but never re-resolves cached og:image lookups.
		HttpClient::$calls = array();
		ec_ingest_link_page_feeds( 40 );
		$this->assertSame( array( self::CHUBES, self::WPCOM ), array_column( HttpClient::$calls, 0 ) );
		$again = get_post_meta( 40, EC_LINK_PAGE_FEED_ITEMS_META, true )[ ec_link_page_feed_source_key( self::CHUBES ) ];
		$this->assertCount( 2, $again['items'], 'Items dedupe by GUID across polls.' );
		$this->assertSame( 'https://203.0.113.10/og.png', $again['items'][0]['image'] );

		$html = ec_render_link_page_feed( $this->feed_section( get_post_meta( 40, '_link_page_links', true )[0]['source_config']['sources'] ), 40 );
		$this->assertStringContainsString( 'Newest', $html );
		$this->assertStringContainsString( 'Connect Your AI to WordPress.com', $html );
		$this->assertStringContainsString( '<span class="extrch-link-page-feed-source">chubes.net</span>', $html );
		$this->assertStringContainsString( '<span class="extrch-link-page-feed-source">198.51.100.20</span>', $html, 'Unlabeled rss sources show the feed host, not the channel title.' );
		$this->assertStringNotContainsString( 'Chris Huber – WordPress.com Blog', $html );
		$this->assertLessThan( strpos( $html, 'Older' ), strpos( $html, 'Connect Your AI' ) );
		$this->assertStringContainsString( 'src="https://198.51.100.20/blog/hero.jpg"', $html );
	}

	public function test_failed_fetch_keeps_previous_items_and_render_never_fetches(): void {
		$this->configure(
			array(
				array(
					'type' => 'rss',
					'url'  => self::CHUBES,
				),
			)
		);
		add_filter( 'ec_link_page_feed_resolve_og_image', '__return_false' );
		HttpClient::$responses[ self::CHUBES ] = array( self::ok( self::rss_without_images() ), array( 'success' => false ) );
		ec_ingest_link_page_feeds( 40 );
		$this->assertSame( array( 'link_page_feed_fetch_failed' ), array_values( ec_ingest_link_page_feeds( 40 ) ) );
		$stored = get_post_meta( 40, EC_LINK_PAGE_FEED_ITEMS_META, true )[ ec_link_page_feed_source_key( self::CHUBES ) ];
		$this->assertCount( 2, $stored['items'] );
		$this->assertSame( 'link_page_feed_fetch_failed', $stored['error'] );

		HttpClient::$calls = array();
		$html              = ec_render_link_page_feed( get_post_meta( 40, '_link_page_links', true )[0], 40 );
		$this->assertStringContainsString( 'Newest', $html );
		$this->assertStringNotContainsString( 'extrch-link-page-feed-source', $html, 'A single source shows no labels.' );
		$this->assertSame( array(), HttpClient::$calls );
	}

	public function test_merge_dedupes_by_guid_then_url_and_caps_retention(): void {
		$existing = array(
			array(
				'guid'          => 'g1',
				'title'         => 'Old title',
				'url'           => 'https://x.test/1',
				'date'          => '2026-01-01T00:00:00+00:00',
				'image'         => 'https://x.test/og.jpg',
				'image_checked' => true,
			),
		);
		$incoming = array(
			array(
				'guid'  => 'g1',
				'title' => 'New title',
				'url'   => 'https://x.test/1?moved',
				'date'  => '2026-01-01T00:00:00+00:00',
				'image' => '',
			),
			array(
				'guid'  => '',
				'title' => 'Same URL',
				'url'   => 'https://x.test/1?moved',
				'date'  => '2026-01-01T00:00:00+00:00',
				'image' => '',
			),
		);
		$merged   = ec_merge_link_page_ingested_items( $existing, $incoming );
		$this->assertCount( 1, $merged );
		$this->assertSame( 'Same URL', $merged[0]['title'] );
		$this->assertSame( 'https://x.test/og.jpg', $merged[0]['image'] );

		$many = array();
		for ( $i = 1; $i <= 30; $i++ ) {
			$many[] = array(
				'guid'  => 'g' . $i,
				'title' => 'Item ' . $i,
				'url'   => 'https://x.test/' . $i,
				'date'  => gmdate( DATE_ATOM, 1700000000 + $i ),
				'image' => '',
			);
		}
		$capped = ec_merge_link_page_ingested_items( array(), $many );
		$this->assertCount( EC_LINK_PAGE_FEED_RETENTION, $capped );
		$this->assertSame( 'Item 30', $capped[0]['title'] );
	}

	public function test_saving_sources_registers_and_unregisters_ingestion(): void {
		$this->configure(
			array(
				array(
					'type' => 'rss',
					'url'  => self::CHUBES,
				),
			)
		);
		$key  = ec_link_page_feed_source_key( self::CHUBES );
		$sync = ec_sync_link_page_feed_ingestion( 40, array( '_link_page_links' ) );
		$this->assertSame( array( $key ), $sync['added'] );
		$this->assertSame( array( 40 => array( $key => self::CHUBES ) ), ec_link_page_feed_registry() );
		$this->assertNotFalse( wp_next_scheduled( EC_LINK_PAGE_FEED_PAGE_HOOK, array( 40 ) ) );
		$this->assertNotFalse( wp_next_scheduled( EC_LINK_PAGE_FEED_POLL_HOOK ) );

		update_post_meta(
			40,
			EC_LINK_PAGE_FEED_ITEMS_META,
			array(
				$key => array(
					'url'   => self::CHUBES,
					'items' => array(),
				),
			)
		);
		$this->assertSame(
			array(
				'added'   => array(),
				'removed' => array(),
			),
			ec_sync_link_page_feed_ingestion( 40, array( '_link_page_settings' ) )
		);

		$this->configure( array( array( 'type' => 'extra_chill_coverage' ) ) );
		$sync = ec_sync_link_page_feed_ingestion( 40, array( '_link_page_links' ) );
		$this->assertSame( array( $key ), $sync['removed'] );
		$this->assertSame( array(), ec_link_page_feed_registry() );
		$this->assertSame( '', get_post_meta( 40, EC_LINK_PAGE_FEED_ITEMS_META, true ) );
		$this->assertFalse( wp_next_scheduled( EC_LINK_PAGE_FEED_POLL_HOOK ) );
	}

	public function test_persistence_saved_hook_and_label_fallbacks(): void {
		$this->assertSame( 20, has_action( 'ec_link_page_persistence_saved', 'ec_sync_link_page_feed_ingestion' ) );
		$this->assertSame(
			'Mine',
			ec_link_page_rss_source_label(
				40,
				array(
					'url'   => self::CHUBES,
					'label' => 'Mine',
				)
			)
		);
		$this->assertSame( 'chubes.net', ec_link_page_rss_source_label( 40, array( 'url' => 'https://www.chubes.net/feed/' ) ) );
		$this->assertSame( '198.51.100.20', ec_link_page_rss_source_label( 40, array( 'url' => self::WPCOM ) ) );
		$this->assertSame(
			'198.51.100.20',
			ec_link_page_rss_source_label(
				40,
				array(
					'url'   => self::WPCOM,
					'label' => '  ',
				)
			)
		);
		$schema = ec_link_page_section_source_registry()->get( 'rss' )['feed_schema'];
		$this->assertArrayHasKey( 'label', $schema );
		$this->assertTrue( $schema['url']['required'] );
		$this->assertArrayNotHasKey( 'required', $schema['label'] );
	}

	public function test_ingestion_records_redirect_resolved_image_once(): void {
		$original                         = 'https://en-blog.files.wordpress.com/2026/10/connect-ai.png';
		$resolved                         = 'https://en.blog.wordpress.com/wp-content/uploads/2026/10/connect-ai.png';
		$this->head = array(
			self::HERO => array( 302, $original ),
			$original  => array( 302, $resolved ),
		);
		$this->configure(
			array(
				array(
					'type' => 'rss',
					'url'  => self::WPCOM,
				),
			)
		);
		HttpClient::$responses[ self::WPCOM ] = array( self::ok( self::wpcom_rss() ) );

		ec_ingest_link_page_feeds( 40 );
		$item = get_post_meta( 40, EC_LINK_PAGE_FEED_ITEMS_META, true )[ ec_link_page_feed_source_key( self::WPCOM ) ]['items'][0];
		$this->assertSame( $resolved, $item['image'] );
		$this->assertSame( 'https://198.51.100.20/blog/hero.jpg', $item['image_source'] );
		$this->assertSame( array( 'https://198.51.100.20/blog/hero.jpg', $original, $resolved ), array_column( $this->head_calls, 0 ) );
		$this->assertSame( 0, $this->head_calls[0][1]['redirection'] );

		// Later polls keep the resolved image without new HEAD requests.
		$this->head_calls = array();
		ec_ingest_link_page_feeds( 40 );
		$item = get_post_meta( 40, EC_LINK_PAGE_FEED_ITEMS_META, true )[ ec_link_page_feed_source_key( self::WPCOM ) ]['items'][0];
		$this->assertSame( $resolved, $item['image'] );
		$this->assertSame( array(), $this->head_calls );

		$html = ec_render_link_page_feed( get_post_meta( 40, '_link_page_links', true )[0], 40 );
		$this->assertStringContainsString( 'src="' . $resolved . '"', $html );
		$this->assertSame( array(), $this->head_calls, 'Rendering never resolves images.' );

		// A failed HEAD keeps the feed image.
		$this->head = array( 'https://x.test/a.png' => new WP_Error( 'http_request_failed', 'down' ) );
		$this->assertSame( 'https://x.test/a.png', ec_resolve_link_page_feed_image_url( 'https://x.test/a.png' ) );
	}

	public function test_platform_coverage_source_uses_short_display_label(): void {
		ec_register_link_page_platform_feed_sources();
		$coverage = ec_link_page_section_source_registry()->get( 'extra_chill_coverage' );
		$this->assertSame( 'Extra Chill', $coverage['display_label'] );
		$this->assertSame( 'Extra Chill coverage', $coverage['label'], 'The editor keeps the registry label.' );
		$this->assertSame( 'RSS / Atom', ec_link_page_section_source_registry()->get( 'rss' )['display_label'], 'Display label defaults to the label.' );

		ec_register_link_page_section_source(
			'short_label_probe',
			array(
				'label'         => 'Long internal probe label',
				'display_label' => 'Probe',
				'feed_items'    => static fn() => array(
					array(
						'title' => 'Probe item',
						'url'   => 'https://probe.test/1',
						'date'  => '2026-05-20T00:00:00+00:00',
					),
				),
			)
		);
		$this->configure(
			array(
				array( 'type' => 'short_label_probe' ),
				array(
					'type'  => 'rss',
					'url'   => self::CHUBES,
					'label' => 'My blog',
				),
			)
		);
		update_post_meta(
			40,
			EC_LINK_PAGE_FEED_ITEMS_META,
			array(
				ec_link_page_feed_source_key( self::CHUBES ) => array(
					'url'   => self::CHUBES,
					'title' => 'chubes.net channel',
					'items' => array(
						array(
							'title' => 'Blog item',
							'url'   => 'https://203.0.113.10/1/',
							'date'  => '2026-05-21T00:00:00+00:00',
							'image' => '',
						),
					),
				),
			)
		);
		$html = ec_render_link_page_feed( get_post_meta( 40, '_link_page_links', true )[0], 40 );
		$this->assertStringContainsString( '<span class="extrch-link-page-feed-source">Probe</span>', $html );
		$this->assertStringNotContainsString( 'Long internal probe label', $html );
		$this->assertStringContainsString( '<span class="extrch-link-page-feed-source">My blog</span>', $html, 'An explicit rss label wins.' );
	}

	public function test_ingestion_replaces_remote_image_with_reused_local_thumbnail(): void {
		$this->thumbs = true;
		$this->configure(
			array(
				array(
					'type' => 'rss',
					'url'  => self::WPCOM,
				),
			)
		);
		HttpClient::$responses[ self::WPCOM ] = array( self::ok( self::wpcom_rss() ) );
		HttpClient::$responses[ self::HERO ]  = array( self::ok( self::png() ) );

		ec_ingest_link_page_feeds( 40 );
		$location = ec_link_page_feed_thumb_location( 40 );
		$file     = md5( self::HERO ) . '.webp';
		$item     = $this->wpcom_item();
		$this->assertSame( $location['url'] . '/' . $file, $item['image'] );
		$this->assertSame( $file, $item['image_local'] );
		$this->assertSame( self::HERO, $item['image_source'] );
		$this->assertStringEndsWith( '/link-page-feed-thumbs/40', $location['url'] );
		$this->assertSame( array( 160, 160 ), self::stored_size( $file ) );
		$this->assertSame( array( array( 160, 160, true ) ), $this->crops );
		$this->assertSame( array( $file ), array_values( array_diff( scandir( $location['dir'] ), array( '.', '..' ) ) ), 'The download temp file is removed.' );
		$this->assertSame( 5242880, HttpClient::$calls[1][1]['limit_response_size'] );

		$html = ec_render_link_page_feed( get_post_meta( 40, '_link_page_links', true )[0], 40 );
		$this->assertStringContainsString( 'src="' . $item['image'] . '" alt="" width="60" height="60" loading="lazy" decoding="async"', $html );
		$this->assertStringNotContainsString( self::HERO, $html );

		// Later polls reuse the stored thumbnail without downloading or resizing again.
		HttpClient::$calls                            = array();
		$this->crops = array();
		ec_ingest_link_page_feeds( 40 );
		$this->assertSame( array( self::WPCOM ), array_column( HttpClient::$calls, 0 ) );
		$this->assertSame( array(), $this->crops );
		$this->assertSame( $item['image'], $this->wpcom_item()['image'] );

		// A new feed image gets a new thumbnail and the unreferenced one is deleted.
		$moved                                = 'https://198.51.100.20/blog/hero-2.jpg';
		HttpClient::$responses[ self::WPCOM ] = array( self::ok( str_replace( self::HERO, $moved, self::wpcom_rss() ) ) );
		HttpClient::$responses[ $moved ]      = HttpClient::$responses[ self::HERO ];
		ec_ingest_link_page_feeds( 40 );
		$this->assertSame( md5( $moved ) . '.webp', $this->wpcom_item()['image_local'] );
		$this->assertFileDoesNotExist( $location['dir'] . '/' . $file );
		$this->assertFileExists( $location['dir'] . '/' . md5( $moved ) . '.webp' );

		// Removing the source removes its thumbnails.
		$this->configure( array( array( 'type' => 'extra_chill_coverage' ) ) );
		ec_sync_link_page_feed_ingestion( 40, array( '_link_page_links' ) );
		$this->assertSame( array(), glob( $location['dir'] . '/*' ) );
	}

	public function test_small_source_image_is_stored_without_resizing(): void {
		$this->thumbs = true;
		$this->configure(
			array(
				array(
					'type' => 'rss',
					'url'  => self::WPCOM,
				),
			)
		);
		HttpClient::$responses[ self::WPCOM ] = array( self::ok( self::wpcom_rss() ) );
		HttpClient::$responses[ self::HERO ]  = array( self::ok( self::png( 72, 72 ) ) );

		ec_ingest_link_page_feeds( 40 );
		$file = md5( self::HERO ) . '.webp';
		$this->assertSame( $file, $this->wpcom_item()['image_local'] );
		$this->assertSame( array(), $this->crops, 'Core refuses to crop an image already within bounds.' );
		$this->assertSame( array( 72, 72 ), self::stored_size( $file ) );
	}

	public function test_failed_thumbnail_leaves_no_image_and_retries_after_backoff(): void {
		$this->thumbs = true;
		$this->configure(
			array(
				array(
					'type' => 'rss',
					'url'  => self::WPCOM,
				),
			)
		);
		HttpClient::$responses[ self::WPCOM ] = array( self::ok( self::wpcom_rss() ) );

		ec_ingest_link_page_feeds( 40 );
		$item = $this->wpcom_item();
		$this->assertSame( '', $item['image'], 'A failed download stores no image.' );
		$this->assertArrayNotHasKey( 'image_local', $item );
		$html = ec_render_link_page_feed( get_post_meta( 40, '_link_page_links', true )[0], 40 );
		$this->assertStringContainsString( 'Connect Your AI', $html );
		$this->assertStringNotContainsString( '<img', $html );

		$this->assertSame( 1, $item['image_attempts'] );
		$this->assertEqualsWithDelta( time(), $item['image_failed_at'], 5 );
		$this->assertArrayNotHasKey( 'image_checked', $item, 'A thumbnail failure does not use the og:image flag.' );

		HttpClient::$calls = array();
		ec_ingest_link_page_feeds( 40 );
		$this->assertSame( array( self::WPCOM ), array_column( HttpClient::$calls, 0 ), 'A failed image is not retried before its backoff.' );
		$this->assertSame( '', $this->wpcom_item()['image'] );

		// After the backoff the next poll downloads the source image again and succeeds.
		$this->age_wpcom_failure( 3601 );
		HttpClient::$responses[ self::HERO ] = array( self::ok( self::png() ) );
		HttpClient::$calls                   = array();
		ec_ingest_link_page_feeds( 40 );
		$this->assertSame( array( self::WPCOM, self::HERO ), array_column( HttpClient::$calls, 0 ) );
		$item = $this->wpcom_item();
		$this->assertSame( md5( self::HERO ) . '.webp', $item['image_local'] );
		$this->assertStringEndsWith( '/' . md5( self::HERO ) . '.webp', $item['image'] );
		$this->assertArrayNotHasKey( 'image_failed_at', $item );
		$this->assertArrayNotHasKey( 'image_attempts', $item );
		unset( HttpClient::$responses[ self::HERO ] );

		$dir                                 = ec_link_page_feed_thumb_location( 40 )['dir'];
		HttpClient::$responses[ self::HERO ] = array( self::ok( '<html>not an image</html>' ) );
		$this->assertSame( '', ec_create_link_page_feed_thumb( self::HERO, $dir, 'probe' ), 'Non-image bodies are rejected.' );
		HttpClient::$responses[ self::HERO ]      = array( self::ok( self::png() ) );
		add_filter( 'wp_image_editors', '__return_empty_array' );
		wp_cache_flush();
		$this->assertSame( '', ec_create_link_page_feed_thumb( self::HERO, $dir, 'probe' ), 'Editor failures are rejected.' );
		$this->assertSame( array(), glob( $dir . '/probe*' ) );
	}

	public function test_failed_thumbnail_retries_back_off_and_stop_at_the_cap(): void {
		$this->thumbs = true;
		$this->configure(
			array(
				array(
					'type' => 'rss',
					'url'  => self::WPCOM,
				),
			)
		);
		HttpClient::$responses[ self::WPCOM ] = array( self::ok( self::wpcom_rss() ) );
		ec_ingest_link_page_feeds( 40 );

		foreach ( array( 2 => 3600, 3 => 21600, 4 => 86400 ) as $attempt => $delay ) {
			$this->age_wpcom_failure( $delay - 60 );
			HttpClient::$calls = array();
			ec_ingest_link_page_feeds( 40 );
			$this->assertSame( array( self::WPCOM ), array_column( HttpClient::$calls, 0 ), "No retry before the {$delay}s backoff." );

			$this->age_wpcom_failure( $delay + 1 );
			HttpClient::$calls = array();
			ec_ingest_link_page_feeds( 40 );
			$this->assertSame( array( self::WPCOM, self::HERO ), array_column( HttpClient::$calls, 0 ) );
			$this->assertSame( $attempt, $this->wpcom_item()['image_attempts'] );
		}

		$this->age_wpcom_failure( 30 * 86400 );
		HttpClient::$calls = array();
		ec_ingest_link_page_feeds( 40 );
		$this->assertSame( array( self::WPCOM ), array_column( HttpClient::$calls, 0 ), 'The attempt cap stops retries.' );
		$this->assertSame( '', $this->wpcom_item()['image'] );
		$html = ec_render_link_page_feed( get_post_meta( 40, '_link_page_links', true )[0], 40 );
		$this->assertStringNotContainsString( '<img', $html );
	}

	public function test_legacy_checked_failure_recovers_on_next_poll(): void {
		$this->thumbs = true;
		$this->configure(
			array(
				array(
					'type' => 'rss',
					'url'  => self::WPCOM,
				),
			)
		);
		$key = ec_link_page_feed_source_key( self::WPCOM );
		update_post_meta(
			40,
			EC_LINK_PAGE_FEED_ITEMS_META,
			array(
				$key => array(
					'url'   => self::WPCOM,
					'title' => 'Chris Huber – WordPress.com Blog',
					'items' => array(
						array(
							'title'         => 'Connect Your AI to WordPress.com: 7 Ways To Get More Done',
							'url'           => 'https://198.51.100.20/blog/2026/10/06/connect-ai/',
							'guid'          => 'https://198.51.100.20/blog/?p=99',
							'date'          => '2026-10-06T12:00:00+00:00',
							'image'         => '',
							'image_checked' => true,
							'image_source'  => self::HERO,
						),
					),
				),
			)
		);
		HttpClient::$responses[ self::WPCOM ] = array( self::ok( self::wpcom_rss() ) );
		HttpClient::$responses[ self::HERO ]  = array( self::ok( self::png() ) );

		ec_ingest_link_page_feeds( 40 );
		$this->assertSame( array( self::WPCOM, self::HERO ), array_column( HttpClient::$calls, 0 ), 'Only the thumbnail is retried; no og:image lookup.' );
		$item = $this->wpcom_item();
		$this->assertSame( md5( self::HERO ) . '.webp', $item['image_local'] );
		$this->assertStringEndsWith( '/' . md5( self::HERO ) . '.webp', $item['image'] );
	}

	/** Move the stored wpcom item's last thumbnail failure into the past. */
	private function age_wpcom_failure( int $seconds ): void {
		$stored = get_post_meta( 40, EC_LINK_PAGE_FEED_ITEMS_META, true );
		$key    = ec_link_page_feed_source_key( self::WPCOM );

		$stored[ $key ]['items'][0]['image_failed_at'] = time() - $seconds;
		update_post_meta( 40, EC_LINK_PAGE_FEED_ITEMS_META, $stored );
	}
}
