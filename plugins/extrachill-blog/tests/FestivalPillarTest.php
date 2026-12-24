<?php
/**
 * Network destinations on the main site's festival archives.
 *
 * @package ExtraChillBlog
 */

require_once __DIR__ . '/support/BlogSiteFixtures.php';

final class FestivalPillarTest extends WP_UnitTestCase {

	use BlogSiteFixtures;

	public function test_wire_route_is_labelled_news_wire(): void {
		$term_id = self::factory()->term->create(
			array(
				'taxonomy' => 'festival',
				'slug'     => 'high-water',
				'name'     => 'High Water',
			)
		);
		$this->go_to( get_term_link( $term_id, 'festival' ) );
		$this->assertTrue( extrachill_blog_is_festival_pillar() );

		$url = 'https://wire.extrachill.com/festival/high-water/';
		wp_cache_set(
			extrachill_cross_site_links_cache_key( 'links_festival_' . $term_id . '_' . extrachill_get_current_site_key() ),
			array(
				array(
					'site_key' => 'wire',
					'url'      => $url,
					'count'    => 2,
				),
			),
			EXTRACHILL_CROSS_SITE_LINKS_CACHE_GROUP
		);

		$html = $this->render( 'extrachill_blog_render_festival_network_routes' );

		$this->assertStringContainsString( 'href="' . $url . '"', $html );
		$this->assertStringContainsString( '<span class="entity-pillar-route-kicker">News Wire</span>', $html );
		$this->assertStringContainsString( '2 reports, rumors, and announcements', $html );
	}
}
