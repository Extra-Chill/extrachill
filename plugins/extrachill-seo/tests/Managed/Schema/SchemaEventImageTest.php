<?php
/**
 * Event schema image resolution (extrachill-seo#71).
 *
 * @package ExtraChill\SEO\Tests
 */

declare( strict_types=1 );

namespace ExtraChill\SEO\Tests\Managed\Schema;

use ExtraChill\SEO\Tests\Support\SchemaTestCase;
use WP_Post;

require_once dirname( __DIR__, 2 ) . '/Support/SchemaTestCase.php';

final class SchemaEventImageTest extends SchemaTestCase {

	private const CARD = 'https://events.example.com/wp-content/uploads/og-cards/event-1.png';

	private function register_card( string $url ): void {
		add_filter( 'extrachill_seo_singular_og_image_url', static fn( $image, $post ) => $post instanceof WP_Post ? $url : $image, 10, 2 );
	}

	public function test_featured_image_wins_over_the_og_fallback(): void {
		$this->register_card( self::CARD );
		$post     = $this->event();
		$image_id = $this->image();
		set_post_thumbnail( $post, $image_id );

		$schema = $this->build( $post );

		$this->assertStringEndsWith( '/featured.jpg', $schema['image'] );
		$this->assertSame( wp_get_attachment_url( $image_id ), $schema['image'] );
	}

	public function test_falls_back_to_the_singular_og_image_without_a_thumbnail(): void {
		$this->register_card( self::CARD );

		$this->assertSame( self::CARD, $this->build( $this->event() )['image'] );
	}

	public function test_omits_image_when_no_thumbnail_and_no_fallback(): void {
		$this->assertArrayNotHasKey( 'image', $this->build( $this->event() ) );
	}
}
