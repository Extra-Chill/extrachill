<?php
/**
 * Public Event schema builder: the same Event entity the page graph emits.
 *
 * @package ExtraChill\SEO\Tests
 */

declare( strict_types=1 );

namespace ExtraChill\SEO\Tests\Managed\Schema;

use ExtraChill\SEO\Tests\Support\SchemaTestCase;

use function ExtraChill\SEO\Schema\ec_seo_emit_event_schema;
use function ExtraChill\SEO\Schema\ec_seo_get_event_schema;
use function ExtraChill\SEO\Schema\ec_seo_normalize_schema_graph;

require_once dirname( __DIR__, 2 ) . '/Support/SchemaTestCase.php';

final class PublicEventSchemaTest extends SchemaTestCase {

	private const ATTRS = array(
		'startDate'     => '2026-09-19',
		'startTime'     => '20:00',
		'venue'         => 'Lo-Fi Brewing',
		'performer'     => 'Sam &#038; Dave',
		'performerType' => 'MusicGroup',
		'price'         => '$10',
		'eventStatus'   => 'EventScheduled',
	);

	public function test_returns_page_entity_with_context(): void {
		$post   = $this->event( self::ATTRS, array( 'post_title' => 'Sam &#038; Dave Live' ) );
		$schema = ec_seo_get_event_schema( $post->ID );

		$this->assertIsArray( $schema );
		$this->assertSame( 'https://schema.org', $schema['@context'] );
		$this->assertContains( $schema['@type'], array( 'Event', 'MusicEvent' ) );
		$this->assertSame( 'Sam & Dave Live', $schema['name'] );

		// Byte-identical (minus @context) to what the page graph emits.
		$this->go_to( get_permalink( $post ) );
		$graph = ec_seo_normalize_schema_graph( ec_seo_emit_event_schema( array() ) );
		unset( $schema['@context'] );
		$this->assertCount( 1, $graph );
		$this->assertSame( $graph[0], $schema );
	}

	public function test_page_schema_reflects_the_current_native_offer_without_authored_ticket_fields(): void {
		$post  = $this->event( array( 'startDate' => '2026-09-19' ) );
		$offer = array(
			'@type'         => 'Offer',
			'url'           => get_permalink( $post ),
			'price'         => 20.0,
			'priceCurrency' => 'USD',
			'availability'  => 'https://schema.org/InStock',
		);
		$this->go_to( get_permalink( $post ) );

		// The Events ticket checkout answers here in production; the SEO graph must ask on each build.
		add_filter(
			'data_machine_events_offer_schema',
			function ( array $authored, int $post_id, array $attrs ) use ( $post, &$offer ): array {
				$this->assertSame( array(), $authored );
				$this->assertSame( $post->ID, $post_id );
				$this->assertSame( array( 'startDate' => '2026-09-19' ), $attrs );
				return $offer;
			},
			10,
			3
		);

		$this->assertSame( $offer, ec_seo_emit_event_schema( array() )[0]['offers'] );
		$offer['price'] = 30.0;
		$this->assertSame( $offer, ec_seo_emit_event_schema( array() )[0]['offers'] );
		$offer['availability'] = 'https://schema.org/SoldOut';
		$this->assertSame( $offer, ec_seo_emit_event_schema( array() )[0]['offers'] );
		$this->assertSame( $offer, ec_seo_get_event_schema( $post->ID )['offers'] );
	}

	public function test_rejects_missing_unpublished_and_foreign_posts(): void {
		$this->assertNull( ec_seo_get_event_schema( 0 ) );
		$this->assertNull( ec_seo_get_event_schema( PHP_INT_MAX ) );
		$this->assertNull( ec_seo_get_event_schema( $this->event( self::ATTRS, array( 'post_status' => 'draft' ) )->ID ) );
		$this->assertNull( ec_seo_get_event_schema( $this->event( self::ATTRS, array( 'post_type' => 'post' ) )->ID ) );
		$this->assertNull( ec_seo_get_event_schema( $this->event( self::ATTRS, array( 'post_content' => '<p>No block</p>' ) )->ID ) );
	}

	public function test_switches_to_events_site_and_restores_caller(): void {
		$post = $this->event( self::ATTRS );
		restore_current_blog();
		$stack = $GLOBALS['_wp_switched_stack'];
		$this->assertSame( 1, get_current_blog_id() );
		$this->assertNull( get_post( $post->ID ) );

		$this->assertIsArray( ec_seo_get_event_schema( $post->ID ) );
		$this->assertSame( 1, get_current_blog_id() );
		$this->assertSame( $stack, $GLOBALS['_wp_switched_stack'] );
	}
}
