<?php
/**
 * Publishing the partner guides that ship in the API plugin, from the real platform map.
 *
 * @package ExtraChillDocs
 */

require_once dirname( __DIR__ ) . '/support/DocsSiteTestCase.php';

final class PartnerDocsTest extends DocsSiteTestCase {

	private const REPO  = 'plugins/extrachill-api';
	private const PAGES = array( 'api', 'custom-builds', 'index', 'public-calendar-feed', 'wordpress-plugin' );

	public function test_the_map_has_one_partner_websites_entry(): void {
		$partners = array_values( array_filter( extrachill_docs_load_platform_map(), static fn( array $entry ): bool => self::REPO === $entry['repo'] ) );

		$this->assertCount( 1, $partners );
		$this->assertSame( 'Partner Websites', $partners[0]['parent_title'] );
		$this->assertSame( 'docs/partner', $partners[0]['docs_subpath'], 'A path other than docs/user survives the loader.' );
	}

	public function test_every_partner_guide_is_planned_as_a_public_page(): void {
		$plan = extrachill_docs_plan_plugin_docs( extrachill_docs_load_platform_map(), WP_PLUGIN_DIR, self::REPO );

		$this->assertSame(
			array_map( static fn( string $name ): string => self::REPO . "/docs/partner/$name.md", self::PAGES ),
			array_column( $plan, 'path' )
		);
		foreach ( $plan as $row ) {
			$this->assertSame( 'publish', $row['action'], $row['path'] );
			$this->assertSame( 'partner-websites', $row['parent_slug'], $row['path'] );
			$this->assertSame( 'publish', $row['post_status'], $row['path'] );
			$this->assertNotNull( extrachill_docs_mdi_source( $row['path'] ), $row['path'] );
		}
	}

	public function test_nested_and_unmapped_files_are_not_sources(): void {
		$this->assertNull( extrachill_docs_mdi_source( self::REPO . '/docs/partner/nested/page.md' ) );
		$this->assertNull( extrachill_docs_mdi_source( self::REPO . '/docs/user/api.md' ) );
	}

	public function test_the_importer_publishes_the_guides_under_partner_websites(): void {
		$result = extrachill_docs_execute_publish_plugin_docs( array( 'repo' => self::REPO ) );

		$this->assertTrue( $result['success'] );
		$parent = get_page_by_path( 'partner-websites' );
		$this->assertInstanceOf( WP_Post::class, $parent );
		$this->assertSame( 'Partner Websites', $parent->post_title );
		$this->assertSame( 'publish', $parent->post_status );

		$children = get_posts(
			array(
				'post_type'      => 'page',
				'post_status'    => 'any',
				'post_parent'    => $parent->ID,
				'posts_per_page' => -1,
			)
		);
		$this->assertEqualsCanonicalizing( self::PAGES, wp_list_pluck( $children, 'post_name' ) );
		$this->assertSame( array( 'publish' ), array_values( array_unique( wp_list_pluck( $children, 'post_status' ) ) ) );
	}
}
