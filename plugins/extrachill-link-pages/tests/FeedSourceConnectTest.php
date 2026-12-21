<?php
/**
 * Feed source descriptor hints, save-time autodiscovery and auto fields.
 *
 * @package ExtraChillLinkPages
 */

use DataMachine\Core\HttpClient;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/class-httpclient.php';
require_once __DIR__ . '/support/cron-stubs.php';

/** Exercise the generic connect pipeline that backs the in-place builder. */
final class FeedSourceConnectTest extends TestCase {
	private const SITE = 'https://chubes.net';
	private const FEED = 'https://chubes.net/feed/';

	protected function setUp(): void {
		ec_test_reset();
		HttpClient::reset();
		$GLOBALS['ec_test']['blogs'][4]['posts'][40] = (object) array(
			'ID'          => 40,
			'post_type'   => 'ec_link_page',
			'post_status' => 'publish',
			'post_title'  => 'Chubes',
			'post_name'   => 'chubes',
		);
		$GLOBALS['ec_test']['blogs'][4]['posts'][20] = (object) array(
			'ID'          => 20,
			'post_type'   => 'profile',
			'post_status' => 'publish',
			'post_author' => 7,
		);
		$this->assertTrue( ec_assign_link_page_owner( 40, 'post:4:profile:20' ) );
		ec_register_link_page_feed_sources();
		ec_register_link_page_platform_feed_sources();
	}

	private static function ok( string $body ): array {
		return array(
			'success'     => true,
			'data'        => $body,
			'status_code' => 200,
		);
	}

	private static function homepage(): string {
		return '<!doctype html><html><head><title>chubes.net</title>'
			. '<link rel="stylesheet" href="/style.css">'
			. '<link rel="alternate" type="application/rss+xml" title="chubes.net &raquo; Feed" href="/feed/">'
			. '<link rel="alternate" type="application/rss+xml" title="Comments" href="/comments/feed/">'
			. '</head><body>Hello</body></html>';
	}

	private static function rss(): string {
		return '<?xml version="1.0"?><rss version="2.0"><channel><title>Chubes Writing</title>'
			. '<item><title>Post</title><link>https://chubes.net/post/</link><pubDate>Mon, 01 Jun 2026 10:00:00 +0000</pubDate></item>'
			. '</channel></rss>';
	}

	public function test_discovers_first_advertised_feed_and_resolves_relative_urls(): void {
		$this->assertSame( self::FEED, ec_link_page_feed_discover_link( self::homepage(), self::SITE ) );
		$atom = '<link href=\'https://cdn.example.org/atom.xml\' type=\'application/atom+xml\' rel=\'alternate home\'>';
		$this->assertSame( 'https://cdn.example.org/atom.xml', ec_link_page_feed_discover_link( $atom, 'https://example.org/' ) );
		$this->assertSame( 'https://example.org/blog/feed.xml', ec_link_page_feed_discover_link( '<link rel="alternate" type="application/rss+xml" href="feed.xml">', 'https://example.org/blog/index.html' ) );
		$this->assertSame( 'http://cdn.test/f', ec_link_page_feed_discover_link( '<link rel="alternate" type="application/rss+xml" href="//cdn.test/f">', 'http://example.org/' ) );
		$this->assertSame( '', ec_link_page_feed_discover_link( '<link rel="alternate" type="text/html" href="/fr/">', 'https://example.org/' ) );
		$this->assertSame( '', ec_link_page_feed_discover_link( '<link rel="stylesheet" type="application/rss+xml" href="/x">', 'https://example.org/' ) );
	}

	public function test_pasted_homepage_is_replaced_by_discovered_feed_without_a_stored_label(): void {
		HttpClient::$responses[ self::SITE ] = array( self::ok( self::homepage() ) );
		HttpClient::$responses[ self::FEED ] = array( self::ok( self::rss() ) );
		$source                              = ec_connect_link_page_rss_source(
			array(
				'type' => 'rss',
				'url'  => self::SITE,
			)
		);
		$this->assertSame(
			array(
				'type'     => 'rss',
				'url'      => self::FEED,
				'site_url' => self::SITE,
			),
			$source
		);

		// A pasted feed URL is kept, and an owner label is never overwritten.
		HttpClient::reset();
		HttpClient::$responses[ self::FEED ] = array( self::ok( self::rss() ) );
		$kept                                = ec_connect_link_page_rss_source(
			array(
				'type'  => 'rss',
				'url'   => self::FEED,
				'label' => 'Mine',
			)
		);
		$this->assertSame( self::FEED, $kept['url'] );
		$this->assertSame( 'Mine', $kept['label'] );
		$this->assertArrayNotHasKey( 'site_url', $kept );
		$this->assertCount( 1, HttpClient::$calls );

		// A bare host is treated as HTTPS.
		HttpClient::reset();
		HttpClient::$responses[ self::SITE ] = array( self::ok( self::homepage() ) );
		HttpClient::$responses[ self::FEED ] = array( self::ok( self::rss() ) );
		$this->assertSame(
			self::FEED,
			ec_connect_link_page_rss_source(
				array(
					'type' => 'rss',
					'url'  => 'chubes.net',
				)
			)['url']
		);
	}

	public function test_feedless_hosts_are_named_without_fetching(): void {
		foreach ( array( 'https://hollowpines.bandcamp.com', 'bandcamp.com/hollowpines' ) as $url ) {
			$error = ec_connect_link_page_rss_source(
				array(
					'type' => 'rss',
					'url'  => $url,
				)
			);
			$this->assertInstanceOf( WP_Error::class, $error );
			$this->assertSame( 'link_page_feed_host_unsupported', $error->get_error_code() );
			$this->assertStringStartsWith( 'Bandcamp pages don\'t have a feed', $error->get_error_message() );
			$this->assertStringContainsString( 'Substack', $error->get_error_message() );
		}
		$this->assertSame( array(), HttpClient::$calls );
		$this->assertSame( '', ec_link_page_feedless_host( 'https://notbandcamp.com/feed' ) );
	}

	public function test_page_that_advertises_no_feed_falls_back_to_conventional_feed_paths(): void {
		// A static WordPress front page with feed links removed, like chubes.net.
		HttpClient::$responses[ self::SITE ] = array( self::ok( '<html><head><link rel="alternate" type="application/json+oembed" href="https://chubes.net/wp-json/oembed/1.0/embed"></head></html>' ) );
		HttpClient::$responses[ self::FEED ] = array( self::ok( self::rss() ) );
		$this->assertSame(
			array(
				'url'   => self::FEED,
				'title' => 'Chubes Writing',
			),
			ec_discover_link_page_feed( self::SITE )
		);
		$this->assertSame( array( self::SITE, self::FEED ), array_column( HttpClient::$calls, 0 ) );

		// A non-feed answer on a conventional path is skipped, not accepted.
		HttpClient::reset();
		HttpClient::$responses['https://blog.test/news/']      = array( self::ok( '<html></html>' ) );
		HttpClient::$responses['https://blog.test/news/feed/'] = array( self::ok( '<html>not a feed</html>' ) );
		HttpClient::$responses['https://blog.test/atom.xml']   = array( self::ok( self::rss() ) );
		$this->assertSame( 'https://blog.test/atom.xml', ec_discover_link_page_feed( 'https://blog.test/news/' )['url'] );
	}

	public function test_page_without_feed_errors_and_unreachable_url_is_kept_for_background_retry(): void {
		HttpClient::$responses['https://nofeed.test'] = array( self::ok( '<html><head><title>x</title></head></html>' ) );
		$error                                        = ec_discover_link_page_feed( 'https://nofeed.test' );
		$this->assertInstanceOf( WP_Error::class, $error );
		$this->assertSame( 'link_page_feed_not_found', $error->get_error_code() );
		foreach ( array( 'Substack', 'WordPress', 'Medium', 'Ghost', 'YouTube' ) as $service ) {
			$this->assertStringContainsString( $service, $error->get_error_message() );
		}
		$this->assertStringNotContainsString( 'RSS', $error->get_error_message() );

		$down = ec_discover_link_page_feed( 'https://down.test/feed' );
		$this->assertSame(
			array(
				'url'   => 'https://down.test/feed',
				'title' => '',
			),
			$down
		);
		$this->assertSame( 'invalid_link_page_feed_url', ec_connect_link_page_rss_source( array( 'url' => 'ftp://x.test/' ) )->get_error_code() );
	}

	public function test_feed_section_save_runs_discovery_once_for_new_sources_only(): void {
		HttpClient::$responses[ self::SITE ] = array( self::ok( self::homepage() ) );
		HttpClient::$responses[ self::FEED ] = array( self::ok( self::rss() ) );
		$input                               = array(
			'link_page_id'  => 40,
			'section_title' => 'Writing',
			'source_config' => array(
				'limit'   => 10,
				'sources' => array(
					array(
						'type' => 'rss',
						'url'  => self::SITE,
					),
				),
			),
		);
		$prepared                            = ec_prepare_link_page_feed_section_input( 40, 'add-link-page-feed-section', $input );
		$this->assertSame( self::FEED, $prepared['source_config']['sources'][0]['url'] );
		$this->assertArrayNotHasKey( 'label', $prepared['source_config']['sources'][0] );
		$this->assertCount( 2, HttpClient::$calls );

		// Tab edits and other abilities never fetch.
		$this->assertSame( $input, ec_prepare_link_page_feed_section_input( 40, 'update-link-page-tab', $input ) );

		// Re-saving a stored source, or editing only its label, never refetches.
		HttpClient::reset();
		$stored  = $prepared['source_config']['sources'];
		$renamed = array( array( 'label' => 'Essays' ) + $stored[0] );
		$this->assertSame( $stored, ec_connect_link_page_feed_sources( 40, $stored, $stored ) );
		$this->assertSame( $renamed, ec_connect_link_page_feed_sources( 40, $renamed, $stored ) );
		$this->assertSame( array(), HttpClient::$calls );

		HttpClient::$responses['https://nofeed.test'] = array( self::ok( '<html></html>' ) );
		$failed                                       = ec_prepare_link_page_feed_section_input(
			40,
			'add-link-page-feed-section',
			array(
				'link_page_id'  => 40,
				'source_config' => array(
					'sources' => array(
						array(
							'type' => 'rss',
							'url'  => 'https://nofeed.test',
						),
					),
				),
			)
		);
		$this->assertInstanceOf( WP_Error::class, $failed );
	}

	public function test_auto_author_is_resolved_from_page_owner_when_omitted(): void {
		$sources = ec_connect_link_page_feed_sources( 40, array( array( 'type' => 'extra_chill_coverage' ) ) );
		$this->assertSame(
			array(
				array(
					'type'      => 'extra_chill_coverage',
					'author_id' => 7,
				),
			),
			$sources
		);
		// Explicit filters are kept as given.
		$explicit = array(
			array(
				'type'           => 'extra_chill_coverage',
				'artist_term_id' => 3,
			),
		);
		$this->assertSame( $explicit, ec_connect_link_page_feed_sources( 40, $explicit ) );
		$this->assertSame( 0, ec_link_page_owner_author_id( 'term:4:artist:3' ) );
		$this->assertSame( array(), ec_link_page_coverage_auto_config( array( 'owner_reference' => '' ), array() ) );
	}

	public function test_author_lookup_uses_the_owner_site(): void {
		switch_to_blog( 7 );
		try {
			$this->assertSame( 7, ec_link_page_owner_author_id( 'post:4:profile:20' ) );
			$this->assertSame( 0, ec_link_page_owner_author_id( 'post:4:profile:999' ) );
			$this->assertSame( 7, get_current_blog_id() );
		} finally {
			restore_current_blog();
		}
	}

	public function test_descriptor_hints_are_validated_exposed_to_the_editor_and_kept_out_of_ability_schemas(): void {
		$rss = ec_link_page_section_source_registry()->get( 'rss' );
		$this->assertNotSame( '', $rss['icon'] );
		$this->assertNotSame( '', $rss['description'] );
		$this->assertSame( 'Website or feed URL', $rss['feed_schema']['url']['label'] );
		$this->assertSame( 'hidden', $rss['feed_schema']['site_url']['ui'] );
		$coverage = ec_link_page_section_source_registry()->get( 'extra_chill_coverage' );
		$this->assertSame( 'auto', $coverage['feed_schema']['author_id']['ui'] );

		$GLOBALS['ec_test']['features']['link_page_tabs'] = true;
		$config = ec_link_page_layout_editor_configuration( array() );
		$editor = array_column( $config['pageLayout']['sources'], null, 'id' );
		$this->assertSame( array( 'id', 'label', 'icon', 'description', 'feed_schema' ), array_keys( $editor['rss'] ) );
		$this->assertSame( 'auto', $editor['extra_chill_coverage']['feed_schema']['author_id']['ui'] );

		$variants = array();
		foreach ( ec_link_page_feed_config_schema()['properties']['sources']['items']['oneOf'] as $variant ) {
			$variants[ $variant['properties']['type']['enum'][0] ] = $variant;
		}
		$this->assertSame( 'Website or feed URL', $variants['rss']['properties']['url']['title'] );
		$this->assertArrayNotHasKey( 'ui', $variants['rss']['properties']['site_url'] );
		$this->assertArrayNotHasKey( 'label', $variants['rss']['properties']['url'] );
		$this->assertSame( array( 'type', 'url' ), $variants['rss']['required'] );

		$base = array(
			'label'      => 'X',
			'feed_items' => '__return_true',
		);
		$this->assertTrue(
			ec_can_register_link_page_section_source(
				'hinted',
				$base + array(
					'icon'        => 'fas fa-star',
					'description' => 'Ok',
				)
			)
		);
		foreach ( array(
			array( 'icon' => array() ),
			array( 'description' => str_repeat( 'x', 301 ) ),
			array( 'connect' => 'not_a_function_anywhere' ),
			array( 'feed_schema' => array( 'a' => array( 'ui' => 'visible' ) ) ),
			array( 'feed_schema' => array( 'a' => array( 'label' => 3 ) ) ),
		) as $invalid ) {
			$this->assertInstanceOf( WP_Error::class, ec_can_register_link_page_section_source( 'hinted', $base + $invalid ) );
		}
	}

	public function test_layout_document_reports_read_only_source_status(): void {
		$GLOBALS['ec_test']['features']['link_page_tabs'] = true;
		$sources = array(
			array(
				'type' => 'rss',
				'url'  => self::FEED,
			),
			array(
				'type' => 'rss',
				'url'  => 'https://down.test/feed',
			),
			array(
				'type' => 'rss',
				'url'  => 'https://new.test/feed',
			),
			array( 'type' => 'shows' ),
		);
		update_post_meta(
			40,
			'_link_page_links',
			array(
				array(
					'id'            => '40-section-1',
					'type'          => 'feed',
					'section_title' => 'Writing',
					'source_config' => array(
						'limit'   => 10,
						'sources' => $sources,
					),
					'links'         => array(),
				),
			)
		);
		update_post_meta(
			40,
			EC_LINK_PAGE_FEED_ITEMS_META,
			array(
				ec_link_page_feed_source_key( self::FEED ) => array(
					'url'        => self::FEED,
					'title'      => 'Chubes Writing',
					'fetched_at' => '2026-06-01T10:00:00+00:00',
					'items'      => array( array(), array() ),
				),
				ec_link_page_feed_source_key( 'https://down.test/feed' ) => array(
					'url'   => 'https://down.test/feed',
					'title' => '',
					'items' => array(),
					'error' => 'link_page_feed_fetch_failed',
				),
			)
		);
		$statuses = ec_link_page_layout_document( 40 )['sections'][0]['source_status'];
		$this->assertSame( 'ok', $statuses[0]['state'] );
		$this->assertSame( 2, $statuses[0]['item_count'] );
		$this->assertSame( '2026-06-01T10:00:00+00:00', $statuses[0]['fetched_at'] );
		$this->assertSame( 'error', $statuses[1]['state'] );
		$this->assertSame( 'The feed could not be fetched.', $statuses[1]['error'] );
		$this->assertSame( 'pending', $statuses[2]['state'] );
		$this->assertNull( $statuses[3] );
		$this->assertSame( array(), HttpClient::$calls );
	}
}
