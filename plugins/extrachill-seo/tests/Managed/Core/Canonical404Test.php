<?php
/**
 * Canonical identity coverage for missing resources.
 *
 * @package ExtraChill\SEO\Tests
 */

declare( strict_types=1 );

namespace ExtraChill\SEO\Tests\Managed\Core;

use ExtraChill\SEO\Tests\Support\SeoTestCase;

use function ExtraChill\SEO\Core\ec_seo_get_final_canonical_url;
use function ExtraChill\SEO\Core\ec_seo_suppress_404_open_graph_url;
use function ExtraChill\SEO\Schema\ec_seo_suppress_404_schema_graph;

require_once dirname( __DIR__, 2 ) . '/Support/SeoTestCase.php';

final class Canonical404Test extends SeoTestCase {

	public function set_up(): void {
		parent::set_up();
		$this->use_site( 'events' );
	}

	public function test_ordinary_404_has_no_canonical_identity(): void {
		$this->go_to( home_url( '/?pagename=missing' ) );
		$this->assertTrue( is_404() );

		$this->assertSame( '', ec_seo_get_final_canonical_url() );
		$this->assertArrayNotHasKey(
			'og:url',
			ec_seo_suppress_404_open_graph_url( array( 'og:url' => home_url( '/missing/' ) ) )
		);
		$this->assertSame(
			array(),
			ec_seo_suppress_404_schema_graph( array( array( '@id' => home_url( '/missing/#webpage' ) ) ) )
		);
	}

	public function test_event_shaped_404_has_no_canonical_identity(): void {
		$event_id = $this->create_event( '2026-09-19 20:00:00' );
		$this->go_to( get_permalink( $event_id ) );
		// The query still holds the event and its singular flag, as when a handler rejects it late.
		$GLOBALS['wp_query']->set_404();
		$GLOBALS['wp_query']->is_singular = true;
		$this->assertTrue( is_404() );
		$this->assertTrue( is_singular() );
		$this->assertSame( $event_id, get_queried_object_id() );

		$this->assertSame( '', ec_seo_get_final_canonical_url() );
		$this->assertArrayNotHasKey(
			'og:url',
			ec_seo_suppress_404_open_graph_url( array( 'og:url' => get_permalink( $event_id ) ) )
		);
		$this->assertSame(
			array(),
			ec_seo_suppress_404_schema_graph( array( array( '@type' => 'MusicEvent' ) ) )
		);
	}

	public function test_normal_event_single_keeps_its_canonical_identity(): void {
		$permalink = get_permalink( $this->create_event( '2026-09-19 20:00:00' ) );
		$graph     = array(
			array(
				'@type' => 'MusicEvent',
				'url'   => $permalink,
			),
		);
		$this->go_to( $permalink );

		$this->assertSame( $permalink, ec_seo_get_final_canonical_url() );
		$this->assertSame(
			array( 'og:url' => $permalink ),
			ec_seo_suppress_404_open_graph_url( array( 'og:url' => $permalink ) )
		);
		$this->assertSame( $graph, ec_seo_suppress_404_schema_graph( $graph ) );
	}
}
