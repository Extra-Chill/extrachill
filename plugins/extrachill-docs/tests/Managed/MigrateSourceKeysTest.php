<?php
/**
 * Moving docs pages to monorepo source keys and retiring legacy ec_doc posts.
 *
 * @package ExtraChillDocs
 */

require_once dirname( __DIR__ ) . '/support/DocsSiteTestCase.php';

final class MigrateSourceKeysTest extends DocsSiteTestCase {

	/** Child page IDs, keyed by slug. */
	private array $pages = array();

	/** Legacy post IDs, keyed by slug. */
	private array $legacy = array();

	/** Source path of the first article the events plugin ships. */
	private string $event_path = '';

	public function set_up() {
		parent::set_up();

		$event_plan = array_values(
			array_filter(
				extrachill_docs_plan_plugin_docs( extrachill_docs_load_platform_map(), WP_PLUGIN_DIR, 'plugins/extrachill-events' ),
				static fn( array $row ): bool => 'publish' === $row['action']
			)
		);
		$this->assertNotEmpty( $event_plan, 'The events plugin ships docs.' );
		$this->event_path = $event_plan[0]['path'];

		// Two pages carry old per-repository keys and two carry none.
		$children = array(
			'connect'                            => array( 'mcp', 'Extra-Chill/extrachill-docs', 'ec_docs/mcp/connect.md' ),
			'getting-started'                    => array( 'community', 'Extra-Chill/extrachill-community', 'docs/user/getting-started.md' ),
			basename( $this->event_path, '.md' ) => array( 'events-calendar' ),
			'artist-preferences'                 => array( 'artist-platform' ),
		);
		foreach ( $children as $slug => $child ) {
			$meta                 = isset( $child[1] ) ? array(
				'_source_repo' => $child[1],
				'_source_path' => $child[2],
			) : array();
			$this->pages[ $slug ] = $this->create_page( $slug, $this->create_page( $child[0] ), array( 'meta_input' => $meta ) );
		}
		update_option( EXTRACHILL_DOCS_PUBLISHED_FINGERPRINTS_OPTION, array( 'Extra-Chill/extrachill-docs' => 'abc' ) );

		// The retired post type and taxonomy exist only while their rows are created.
		register_post_type( 'ec_doc' );
		register_taxonomy( 'ec_doc_platform', 'ec_doc' );
		foreach ( array(
			'connect' => 'mcp',
			'missing' => 'unknown',
		) as $slug => $platform ) {
			$this->legacy[ $slug ] = self::factory()->post->create(
				array(
					'post_type' => 'ec_doc',
					'post_name' => $slug,
				)
			);
			$this->assertIsArray( wp_set_object_terms( $this->legacy[ $slug ], $platform, 'ec_doc_platform' ) );
		}
		unregister_taxonomy( 'ec_doc_platform' );
		unregister_post_type( 'ec_doc' );
	}

	private function migrate( bool $apply ): array {
		return extrachill_docs_execute_migrate_source_keys( $apply ? array( 'apply' => true ) : array() );
	}

	/** Every stored post, its meta, and the options the migration owns. */
	private function stored_state(): array {
		global $wpdb;
		return array(
			$wpdb->get_results( "SELECT * FROM {$wpdb->posts} ORDER BY ID", ARRAY_A ),
			$wpdb->get_results( "SELECT * FROM {$wpdb->postmeta} ORDER BY meta_id", ARRAY_A ),
			get_option( EXTRACHILL_DOCS_PUBLISHED_FINGERPRINTS_OPTION ),
			get_option( 'extrachill_docs_legacy_redirects' ),
		);
	}

	private function page_count(): int {
		return array_sum( (array) wp_count_posts( 'page' ) );
	}

	public function test_the_default_is_a_dry_run_that_reports_unmatched_posts(): void {
		$before = $this->stored_state();

		$plan = $this->migrate( false );

		$this->assertTrue( $plan['dry_run'] );
		$this->assertSame( $before, $this->stored_state() );
		$unmatched = array_values( array_filter( $plan['rows'], static fn( array $row ): bool => 'unmatched_legacy' === $row['action'] ) );
		$this->assertSame( array( '/unknown/missing/' ), array_column( $unmatched, 'path' ) );
	}

	public function test_apply_moves_every_page_to_its_monorepo_key(): void {
		$page_count = $this->page_count();

		$this->assertTrue( $this->migrate( true )['success'] );

		$expected = array(
			'connect'                            => 'plugins/extrachill-docs/docs/user/connect.md',
			'getting-started'                    => 'plugins/extrachill-community/docs/user/getting-started.md',
			basename( $this->event_path, '.md' ) => $this->event_path,
			'artist-preferences'                 => 'plugins/extrachill-artist-platform/docs/user/artist-preferences.md',
		);
		foreach ( $expected as $slug => $path ) {
			$this->assertSame( $path, get_post_meta( $this->pages[ $slug ], '_source_path', true ) );
			$this->assertSame( 'Extra-Chill/extrachill', get_post_meta( $this->pages[ $slug ], '_source_repo', true ) );
		}
		$this->assertSame( array( 'plugins/extrachill-docs' => 'abc' ), get_option( EXTRACHILL_DOCS_PUBLISHED_FINGERPRINTS_OPTION ) );
		$this->assertSame( $page_count, $this->page_count(), 'No pages are created.' );
	}

	public function test_apply_redirects_and_trashes_only_matched_legacy_posts(): void {
		$this->assertFalse( post_type_exists( 'ec_doc' ) );
		$this->assertFalse( taxonomy_exists( 'ec_doc_platform' ) );

		$this->migrate( true );

		$this->assertSame( $this->pages['connect'], extrachill_docs_redirect_target( '/mcp/connect/' ) );
		$this->assertSame( 'trash', get_post( $this->legacy['connect'] )->post_status, 'The matched post is trashed, not deleted.' );
		$this->assertSame( 'publish', get_post_meta( $this->legacy['connect'], '_wp_trash_meta_status', true ) );
		$this->assertSame( 'publish', get_post( $this->legacy['missing'] )->post_status );
		$this->assertSame( 0, extrachill_docs_redirect_target( '/unknown/missing/' ) );
	}

	public function test_a_second_apply_changes_nothing(): void {
		$this->migrate( true );
		$before = $this->stored_state();

		$again = $this->migrate( true );

		$this->assertSame( array( 'unmatched_legacy' ), array_column( $again['rows'], 'action' ) );
		$this->assertSame( $before, $this->stored_state() );
	}

	public function test_two_pages_with_one_source_are_a_conflict(): void {
		$this->migrate( true );
		$original  = $this->pages['getting-started'];
		$duplicate = $this->create_page(
			'duplicate',
			(int) get_post( $original )->post_parent,
			array(
				'meta_input' => array(
					'_source_repo' => get_post_meta( $original, '_source_repo', true ),
					'_source_path' => get_post_meta( $original, '_source_path', true ),
				),
			)
		);
		$before    = $this->stored_state();

		$result = $this->migrate( true );

		$this->assertFalse( $result['success'] );
		$conflicts = array_values( array_filter( $result['rows'], static fn( array $row ): bool => 'conflict' === $row['action'] ) );
		$this->assertCount( 1, $conflicts );
		$this->assertEqualsCanonicalizing( array( $original, $duplicate ), $conflicts[0]['page_ids'] );
		$this->assertSame( $before, $this->stored_state(), 'Neither page is overwritten.' );
	}
}
