<?php
/**
 * Canonical URL error handling coverage.
 *
 * @package ExtraChill\SEO\Tests
 */

declare( strict_types=1 );

namespace ExtraChill\SEO\Tests\Managed\Core;

use ExtraChill\SEO\Tests\Support\SeoTestCase;
use WP_Error;

use function ExtraChill\SEO\Core\ec_seo_get_canonical_url;
use function ExtraChill\SEO\Core\ec_seo_get_final_canonical_url;

require_once dirname( __DIR__, 2 ) . '/Support/SeoTestCase.php';

final class CanonicalErrorTest extends SeoTestCase {

	public function test_filter_wp_error_is_normalized_to_empty_string(): void {
		$this->go_to( home_url( '/' ) );
		$this->assertNotSame( '', ec_seo_get_final_canonical_url() );
		add_filter( 'extrachill_seo_canonical_url', static fn() => new WP_Error() );

		$this->assertSame( '', ec_seo_get_final_canonical_url() );
	}

	public function test_failed_term_link_returns_empty_string_before_pagination(): void {
		$this->use_site( 'events' );
		$venue = self::factory()->term->create( array( 'taxonomy' => 'venue' ) );
		wp_set_object_terms( $this->create_event( '2026-09-19 20:00:00' ), $venue, 'venue' );
		$this->go_to( get_term_link( $venue, 'venue' ) );
		$this->assertTrue( is_tax( 'venue' ) );
		set_query_var( 'paged', 2 );
		add_filter( 'term_link', static fn() => new WP_Error( 'invalid_term' ) );

		$this->assertSame( '', ec_seo_get_canonical_url() );
		$this->assertSame( '', ec_seo_get_final_canonical_url() );
	}
}
