<?php
/**
 * Audit scope comes from the real network and search site maps.
 *
 * @package ExtraChill\SEO\Tests
 */

declare( strict_types=1 );

namespace ExtraChill\SEO\Tests\Managed\Core;

use ExtraChill\SEO\Tests\Support\SeoTestCase;

use function ExtraChill\SEO\Audit\ec_seo_get_allowed_post_types;
use function ExtraChill\SEO\Audit\ec_seo_get_available_blog_ids;
use function ExtraChill\SEO\Audit\ec_seo_get_network_domains;

require_once dirname( __DIR__, 2 ) . '/Support/SeoTestCase.php';

final class AuditHelpersTest extends SeoTestCase {

	public function test_mapped_site_uses_its_search_post_types(): void {
		$this->use_site( 'events' );
		$this->assertSame( array( 'data_machine_events', 'page' ), ec_seo_get_allowed_post_types() );
	}

	/** Search does not map the Link Pages site. */
	public function test_unmapped_site_falls_back_to_posts_and_pages(): void {
		$this->use_site( 'link_pages' );
		$this->assertSame( array( 'post', 'page' ), ec_seo_get_allowed_post_types() );
	}

	public function test_only_existing_sites_are_audited(): void {
		$available = ec_seo_get_available_blog_ids();
		$this->assertSame( ec_get_blog_id( 'events' ), $available['events'] );
		$this->assertArrayNotHasKey( 'shop', $available );
		$this->assertContains( 'events.extrachill.com', ec_seo_get_network_domains() );
	}
}
