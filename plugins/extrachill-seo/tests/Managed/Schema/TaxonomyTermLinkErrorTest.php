<?php
/**
 * Taxonomy entities whose archive URL cannot be resolved.
 *
 * @package ExtraChill\SEO\Tests
 */

declare( strict_types=1 );

namespace ExtraChill\SEO\Tests\Managed\Schema;

use ExtraChill\SEO\Tests\Support\SeoTestCase;
use WP_Error;

use function ExtraChill\SEO\Schema\ec_seo_emit_promoter_schema;
use function ExtraChill\SEO\Schema\ec_seo_emit_venue_schema;

require_once dirname( __DIR__, 2 ) . '/Support/SeoTestCase.php';

final class TaxonomyTermLinkErrorTest extends SeoTestCase {

	/** @dataProvider emitters */
	public function test_term_link_error_omits_the_entity( string $taxonomy, callable $emit ): void {
		$this->use_site( 'events' );
		$term_id = self::factory()->term->create(
			array(
				'taxonomy' => $taxonomy,
				'name'     => 'The Royal American',
			)
		);
		wp_set_object_terms( $this->create_event( '2026-09-19 20:00:00' ), $term_id, $taxonomy );
		$link = get_term_link( $term_id, $taxonomy );
		$this->go_to( $link );
		$this->assertTrue( is_tax( $taxonomy ) );

		$graph = $emit( array() );
		$this->assertCount( 1, $graph );
		$this->assertSame( $link, $graph[0]['url'] );
		$this->assertSame( "{$link}#{$taxonomy}", $graph[0]['@id'] );

		add_filter( 'term_link', static fn() => new WP_Error( 'invalid_term' ) );
		$this->assertSame( array(), $emit( array() ) );
	}

	public static function emitters(): array {
		return array(
			'venue'    => array( 'venue', static fn( array $graph ) => ec_seo_emit_venue_schema( $graph ) ),
			'promoter' => array( 'promoter', static fn( array $graph ) => ec_seo_emit_promoter_schema( $graph ) ),
		);
	}
}
