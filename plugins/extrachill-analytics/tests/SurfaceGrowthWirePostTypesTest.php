<?php
/**
 * Tests for Surface Growth supply counting across both News Wire post types.
 *
 * @package ExtraChill\Analytics
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/inc/core/abilities/get-surface-growth.php';

/**
 * The wire surface counts festival_wire and news_wire during the migration.
 */
final class SurfaceGrowthWirePostTypesTest extends TestCase {
	/**
	 * Original $wpdb.
	 *
	 * @var mixed
	 */
	private $original_wpdb;

	protected function setUp(): void {
		parent::setUp();
		$this->original_wpdb = $GLOBALS['wpdb'] ?? null;
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->original_wpdb;
		parent::tearDown();
	}

	/**
	 * Every supply query filters on every configured post type.
	 */
	public function test_supply_counts_every_post_type(): void {
		$fake            = $this->fake_wpdb();
		$GLOBALS['wpdb'] = $fake;

		$result = extrachill_analytics_surface_supply_growth(
			array(
				'blog_id'     => 11,
				'post_type'   => array( 'festival_wire', 'news_wire' ),
				'supply_unit' => 'posts',
			),
			'2026-01-01 00:00:00',
			7,
			'2026-01-08 00:00:00'
		);

		$this->assertTrue( $result['measured'] );
		$this->assertSame( 5, $result['new_in_window'] );
		$this->assertSame( 5, $result['prior_total'] );
		$this->assertCount( 2, $fake->prepared );
		foreach ( $fake->prepared as $prepared ) {
			$this->assertStringContainsString( 'post_type IN (%s, %s)', $prepared['query'] );
			$this->assertSame( array( 'festival_wire', 'news_wire' ), array_slice( $prepared['args'], 0, 2 ) );
		}
		$this->assertSame( array( 'festival_wire', 'news_wire', '2026-01-01 00:00:00', '2026-01-08 00:00:00' ), $fake->prepared[0]['args'] );
	}

	/**
	 * Single-string surfaces keep working unchanged.
	 */
	public function test_single_post_type_surface_still_counts(): void {
		$fake            = $this->fake_wpdb();
		$GLOBALS['wpdb'] = $fake;

		extrachill_analytics_surface_supply_growth(
			array(
				'blog_id'     => 7,
				'post_type'   => 'data_machine_events',
				'supply_unit' => 'events',
			),
			'2026-01-01 00:00:00',
			7
		);

		$this->assertStringContainsString( 'post_type IN (%s)', $fake->prepared[0]['query'] );
		$this->assertSame( array( 'data_machine_events', '2026-01-01 00:00:00' ), $fake->prepared[0]['args'] );
	}

	/**
	 * The wire surface map lists both post types.
	 */
	public function test_wire_surface_map_lists_both_post_types(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source contract.
		$source = (string) file_get_contents( dirname( __DIR__ ) . '/inc/core/abilities/get-surface-growth.php' );
		$this->assertStringContainsString( "'post_type'   => array( 'festival_wire', 'news_wire' ),", $source );
	}

	/**
	 * Minimal $wpdb double that records prepared queries.
	 *
	 * @return object
	 */
	private function fake_wpdb() {
		return new class() {
			/**
			 * Recorded prepare() calls.
			 *
			 * @var array<int,array{query:string,args:array}>
			 */
			public $prepared = array();

			public function get_blog_prefix( $blog_id ) {
				return 'wp_' . $blog_id . '_';
			}

			public function prepare( $query, ...$args ) {
				if ( 1 === count( $args ) && is_array( $args[0] ) ) {
					$args = $args[0];
				}
				if ( 'SHOW TABLES LIKE %s' !== $query ) {
					$this->prepared[] = array(
						'query' => $query,
						'args'  => $args,
					);
				}
				return 'SHOW TABLES LIKE %s' === $query ? 'show:' . $args[0] : 'count';
			}

			public function get_var( $query ) {
				return 0 === strpos( $query, 'show:' ) ? substr( $query, 5 ) : 5;
			}
		};
	}
}
