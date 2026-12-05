<?php
/**
 * Every graph read for the lookup is bounded (#2251): date window from
 * datamachine_event_dates, explicit ID scopes, and LIMIT on open scans.
 *
 * @package ExtraChillEvents\Tests
 */

namespace ExtraChillEvents\Core\WhereToPlay;

// phpcs:disable WordPress.Files.FileName, Universal.Files.SeparateFunctionsFromOO.Mixed, Generic.Files.OneObjectStructurePerFile

if ( ! function_exists( __NAMESPACE__ . '\\get_permalink' ) ) {
	/** Namespaced double. */
	function get_permalink( $id ) {
		return 'https://events.example/?p=' . $id;
	}
}

require_once dirname( __DIR__, 3 ) . '/inc/core/WhereToPlay/WhereToPlayGraph.php';

/** SQL shape checks over a recording $wpdb double. */
final class WhereToPlayGraphTest extends \BookingTestCase {

	/** @var object */
	private $db;

	protected function setUp(): void {
		parent::setUp();
		$this->db = new class() {
			public $prefix             = 'wp_7_';
			public $posts              = 'wp_7_posts';
			public $terms              = 'wp_7_terms';
			public $term_taxonomy      = 'wp_7_term_taxonomy';
			public $term_relationships = 'wp_7_term_relationships';
			public array $queries      = array();
			public array $rows         = array();

			public function prepare( $sql, ...$args ) {
				$this->queries[] = array(
					'sql'  => preg_replace( '/\s+/', ' ', $sql ),
					'args' => $args,
				);
				return $sql;
			}

			public function get_col( $sql ) {
				return array( '5', '6' );
			}

			public function get_results( $sql ) {
				return $this->rows;
			}
		};
		$GLOBALS['wpdb'] = $this->db;
	}

	private function last(): array {
		return end( $this->db->queries );
	}

	public function test_reference_events_are_scoped_to_one_artist_window_and_limit(): void {
		$ids = ( new WhereToPlayGraph() )->reference_events( 12, '2028-01-01 00:00:00', '2030-12-01 00:00:00', 200 );
		$q   = $this->last();

		$this->assertSame( array( 5, 6 ), $ids );
		$this->assertStringContainsString( 'wp_7_datamachine_event_dates', $q['sql'] );
		$this->assertStringContainsString( 'ed.start_datetime >= %s AND ed.start_datetime <= %s', $q['sql'] );
		$this->assertStringContainsString( 'LIMIT %d', $q['sql'] );
		$this->assertSame( array( 'data_machine_events', 12, '2028-01-01 00:00:00', '2030-12-01 00:00:00', 200 ), $q['args'] );
	}

	public function test_city_events_are_scoped_to_city_window_terms_and_limit(): void {
		$this->db->rows = array(
			(object) array(
				'event_id'       => 9,
				'post_title'     => 'Rock &amp; Roll Night',
				'start_datetime' => '2030-01-01 20:00:00',
			),
		);
		$events = ( new WhereToPlayGraph() )->city_events( array( 100, 101 ), '2029-01-01 00:00:00', '2030-03-01 00:00:00', array( 2, 3 ), array( 50 ), 1500 );
		$q      = $this->last();

		$this->assertSame( 'Rock & Roll Night', $events[9]['title'] );
		$this->assertStringContainsString( 'wp_7_datamachine_event_dates', $q['sql'] );
		$this->assertStringContainsString( "l_tt.taxonomy = 'location' AND l_tt.term_id IN (%d,%d)", $q['sql'] );
		$this->assertStringContainsString( 'LIMIT %d', $q['sql'] );
		$this->assertStringNotContainsString( 'GROUP BY', $q['sql'] );
		$this->assertSame( 1500, end( $q['args'] ) );
	}

	public function test_city_events_without_city_or_signals_skip_the_query(): void {
		$graph = new WhereToPlayGraph();
		$this->assertSame( array(), $graph->city_events( array(), 'a', 'b', array( 1 ), array(), 10 ) );
		$this->assertSame( array(), $graph->city_events( array( 1 ), 'a', 'b', array(), array(), 10 ) );
		$this->assertSame( array(), $this->db->queries );
	}

	public function test_grouped_reads_are_bounded_by_explicit_id_lists_and_window(): void {
		$graph = new WhereToPlayGraph();

		$graph->shared_venue_artists( array( 900, 901 ), '2029-01-01 00:00:00', '2030-01-01 00:00:00', array( 1 ), 60 );
		$shared = $this->last();
		$this->assertStringContainsString( "v_tt.term_id IN (%d,%d)", $shared['sql'] );
		$this->assertStringContainsString( 'ed.start_datetime >= %s', $shared['sql'] );
		$this->assertStringContainsString( 'LIMIT %d', $shared['sql'] );

		$graph->venue_show_counts( array( 10, 20, 30 ), '2029-01-01 00:00:00', '2030-01-01 00:00:00' );
		$counts = $this->last();
		$this->assertStringContainsString( "tt.term_id IN (%d,%d,%d)", $counts['sql'] );
		$this->assertStringContainsString( 'ed.start_datetime >= %s AND ed.start_datetime <= %s', $counts['sql'] );

		$this->assertSame( array(), $graph->shared_venue_artists( array(), 'a', 'b', array(), 10 ) );
		$this->assertSame( array(), $graph->venue_show_counts( array(), 'a', 'b' ) );
		$this->assertSame( array(), $graph->event_terms( array(), 'artist' ) );
		$this->assertCount( 2, $this->db->queries, 'Empty scopes never query.' );
	}

	public function test_every_query_is_bounded(): void {
		$graph = new WhereToPlayGraph();
		$graph->reference_events( 1, 'a', 'b', 10 );
		$graph->event_terms( array( 1, 2 ), 'artist' );
		$graph->shared_venue_artists( array( 1 ), 'a', 'b', array(), 10 );
		$graph->city_events( array( 1 ), 'a', 'b', array( 1 ), array(), 10 );
		$graph->venue_show_counts( array( 1 ), 'a', 'b' );

		foreach ( $this->db->queries as $q ) {
			$bounded = str_contains( $q['sql'], 'LIMIT %d' ) || preg_match( '/IN \((%d,?)+\)/', $q['sql'] );
			$this->assertTrue( (bool) $bounded, 'Unbounded query: ' . $q['sql'] );
			if ( str_contains( $q['sql'], 'GROUP BY' ) ) {
				$this->assertMatchesRegularExpression( '/term_id IN \((%d,?)+\)/', $q['sql'], 'GROUP BY needs an explicit term scope.' );
				$this->assertStringContainsString( 'start_datetime >= %s', $q['sql'], 'GROUP BY needs the date window.' );
			}
		}
	}
}
