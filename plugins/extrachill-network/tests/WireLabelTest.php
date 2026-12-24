<?php
/**
 * Reader-facing name of the wire site in shared network navigation.
 *
 * @package ExtraChillNetwork
 */

final class WireLabelTest extends WP_UnitTestCase {

	public function test_footer_links_to_the_news_wire(): void {
		ob_start();
		extrachill_network_footer_main_menu();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( '<a href="' . esc_url( ec_get_site_url( 'wire' ) ) . '">News Wire</a>', $html );
		$this->assertStringNotContainsString( 'Festival Wire', $html );
	}

	public function test_cross_site_links_use_the_site_name(): void {
		$this->assertSame( 'News Wire', extrachill_get_site_content_type_labels()['wire'] );
	}
}
