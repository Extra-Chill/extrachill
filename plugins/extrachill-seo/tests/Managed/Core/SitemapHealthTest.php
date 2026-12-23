<?php
/**
 * Sitemap health uses each site's live index, independent of caller context.
 *
 * @package ExtraChill\SEO\Tests
 */

declare( strict_types=1 );

namespace ExtraChill\SEO\Tests\Managed\Core;

use ExtraChill\SEO\Tests\Support\SeoTestCase;
use WP_Error;

use function ExtraChill\SEO\Core\ec_seo_check_sitemap_health;
use function ExtraChill\SEO\Core\ec_seo_parse_sitemap_sample_urls;

require_once dirname( __DIR__, 2 ) . '/Support/SeoTestCase.php';

final class SitemapHealthTest extends SeoTestCase {

	private const EVENTS = 7;

	public function set_up(): void {
		parent::set_up();
		foreach ( get_sites( array( 'fields' => 'ids' ) ) as $blog_id ) {
			update_blog_option( $blog_id, 'blog_public', '1' );
		}
		update_blog_option( self::EVENTS, 'blogname', 'Extra Chill Events' );
	}

	private function index( array $urls ): string {
		$xml = '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';
		foreach ( $urls as $url ) {
			$xml .= '<sitemap><loc>' . htmlspecialchars( $url, ENT_XML1 ) . '</loc></sitemap>';
		}
		return $xml . '</sitemapindex>';
	}

	/** Serve a sitemap index on every network site, and each sitemap it lists. */
	private function serve_sitemaps( array $paths_by_site ): void {
		foreach ( get_sites( array( 'fields' => 'ids' ) ) as $blog_id ) {
			$urls = array_map( static fn( $path ) => get_home_url( $blog_id, $path ), $paths_by_site[ $blog_id ] ?? array() );
			$this->http_responses[ get_home_url( $blog_id, '/wp-sitemap.xml' ) ] = self::http_response( 200, $this->index( $urls ) );
			$this->http_responses += array_fill_keys( $urls, self::http_response( 200 ) );
		}
	}

	public function test_samples_numeric_boundaries_per_subtype_and_users(): void {
		$base = 'https://events.extrachill.com/wp-sitemap-';
		$urls = array_map( static fn( $suffix ) => $base . $suffix . '.xml', array( 'posts-event-10', 'posts-event-2', 'posts-event-1', 'taxonomies-venue-1', 'users-1' ) );
		$this->assertSame( array( $urls[2], $urls[0], $urls[3], $urls[4] ), ec_seo_parse_sitemap_sample_urls( $this->index( $urls ) ) );
	}

	public function test_query_string_sitemaps_are_sampled_and_entities_decoded(): void {
		$base = 'https://example.com/?sitemap=posts&sitemap-subtype=event&paged=';
		$this->assertSame( array( $base . '1', $base . '12' ), ec_seo_parse_sitemap_sample_urls( $this->index( array( $base . '12', $base . '2', $base . '1' ) ) ) );
	}

	public function test_network_result_is_identical_from_main_artist_and_events(): void {
		$this->serve_sitemaps(
			array(
				1            => array( '/wp-sitemap-posts-post-1.xml' ),
				4            => array( '/wp-sitemap-posts-artist_profile-1.xml' ),
				self::EVENTS => array( '/wp-sitemap-posts-data_machine_events-1.xml', '/wp-sitemap-taxonomies-venue-1.xml' ),
			)
		);
		$failing_url                          = get_home_url( self::EVENTS, '/wp-sitemap-taxonomies-venue-1.xml' );
		$this->http_responses[ $failing_url ] = self::http_response( 410 );
		$expected                             = null;
		foreach ( array( 1, 4, self::EVENTS ) as $caller ) {
			switch_to_blog( $caller );
			$result = ec_seo_check_sitemap_health();
			$this->assertSame( $caller, get_current_blog_id() );
			restore_current_blog();
			$this->assertFalse( $result['healthy'] );
			$this->assertSame( $failing_url, $result['failures'][0]['url'] );
			$this->assertSame( 410, $result['failures'][0]['status'] );
			$this->assertSame( 4, $result['checked'] );
			$this->assertSame( 2, $result['by_site'][ self::EVENTS ]['sampled'] );
			unset( $result['timestamp'] );
			$expected ??= $result;
			$this->assertSame( $expected, $result );
		}
		$this->assertContains( get_home_url( self::EVENTS, '/wp-sitemap-posts-data_machine_events-1.xml' ), array_column( $this->http_requests, 0 ) );
	}

	public function test_wire_health_checks_the_advertised_news_wire_boundaries(): void {
		$wire  = 11;
		$paths = array_map( static fn( $page ) => "/wp-sitemap-posts-news_wire-{$page}.xml", array( 1, 2, 3 ) );
		$this->serve_sitemaps( array( $wire => $paths ) );
		$last                          = get_home_url( $wire, $paths[2] );
		$this->http_responses[ $last ] = self::http_response( 410 );

		$result = ec_seo_check_sitemap_health( array( 'blog_id' => $wire ) );

		$this->assertSame(
			array( get_home_url( $wire, '/wp-sitemap.xml' ), get_home_url( $wire, $paths[0] ), $last ),
			array_column( $this->http_requests, 0 )
		);
		$this->assertFalse( $result['healthy'] );
		$this->assertSame( $last, $result['failures'][0]['url'] );
	}

	public function test_index_failures_are_reported_including_invalid_xml_and_transport_errors(): void {
		$url = get_home_url( self::EVENTS, '/wp-sitemap.xml' );
		foreach ( array( array( 503, 'unavailable' ), array( 200, '<broken' ), array( 200, '<html/>' ), array( 0, '' ) ) as list( $status, $body ) ) {
			$this->http_responses[ $url ] = 0 === $status ? new WP_Error( 'http_request_failed' ) : self::http_response( $status, $body );
			$result                       = ec_seo_check_sitemap_health( array( 'blog_id' => self::EVENTS ) );
			$this->assertFalse( $result['healthy'] );
			$this->assertSame(
				array(
					array(
						'url'     => $url,
						'status'  => $status,
						'blog_id' => self::EVENTS,
						'label'   => 'Extra Chill Events',
					),
				),
				$result['failures']
			);
			$this->assertSame( 1, $result['by_site'][ self::EVENTS ]['failures'] );
		}
	}

	public function test_remote_private_site_is_skipped(): void {
		update_blog_option( self::EVENTS, 'blog_public', '0' );
		$result = ec_seo_check_sitemap_health( array( 'blog_id' => self::EVENTS ) );
		$this->assertTrue( $result['healthy'] );
		$this->assertSame( 0, $result['by_site'][ self::EVENTS ]['sampled'] );
		$this->assertSame( array(), $this->http_requests );
		$this->assertSame( 1, get_current_blog_id() );
	}

	public function test_disabled_sites_make_no_http_requests(): void {
		add_filter( 'wp_sitemaps_enabled', '__return_false' );
		$this->assertTrue( ec_seo_check_sitemap_health()['healthy'] );
		remove_filter( 'wp_sitemaps_enabled', '__return_false' );
		foreach ( get_sites( array( 'fields' => 'ids' ) ) as $blog_id ) {
			update_blog_option( $blog_id, 'blog_public', '0' );
		}
		$this->assertSame( 0, ec_seo_check_sitemap_health()['checked'] );
		$this->assertSame( array(), $this->http_requests );
	}
}
