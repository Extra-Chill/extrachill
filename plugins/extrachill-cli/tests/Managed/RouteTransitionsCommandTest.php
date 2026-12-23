<?php
/**
 * `wp extrachill analytics route-transitions` over real recorded sessions (extrachill#2961).
 *
 * @package ExtraChill\CLI
 */

namespace ExtraChill\CLI\Tests\Managed;

use ExtraChill\CLI\Commands\Analytics\RouteTransitionsCommand;
use ExtraChill\CLI\Tests\Support\AnalyticsEvents;
use ExtraChill\CLI\Tests\Support\CommandTestCase;

require_once dirname( __DIR__ ) . '/support/CommandTestCase.php';
require_once dirname( __DIR__ ) . '/support/AnalyticsEvents.php';

final class RouteTransitionsCommandTest extends CommandTestCase {
	use AnalyticsEvents;

	private const ABILITY = 'extrachill/get-route-transitions';
	private const FUTURE  = array(
		'count' => 7,
		'rate'  => 0.5,
	);

	public function set_up(): void {
		parent::set_up();
		$this->become_administrator();
	}

	private function run_command( array $assoc_args = array() ): void {
		$this->run_cli( static fn() => ( new RouteTransitionsCommand() )( array(), $assoc_args ) );
	}

	/**
	 * Record visitors who each go from an article to the Events home and a show, then return hourly to the article.
	 *
	 * @param int $visitors Visitors.
	 * @param int $returns  Later one-page sessions of each.
	 */
	private function record_sessions( int $visitors, int $returns ): void {
		$events = (int) ec_get_blog_id( 'events' );
		$start  = time() - 10 * DAY_IN_SECONDS;
		for ( $visitor = 0; $visitor < $visitors; $visitor++ ) {
			$visitor_id = wp_generate_uuid4();
			$pages      = array(
				array( 1, 'singular', $start ),
				array( $events, 'home', $start + 60 ),
				array( $events, 'singular', $start + 120 ),
			);
			for ( $return = 1; $return <= $returns; $return++ ) {
				$pages[] = array( 1, 'singular', $start + $return * HOUR_IN_SECONDS );
			}
			foreach ( $pages as list( $blog_id, $route_family, $timestamp ) ) {
				$this->record_event(
					'pageview',
					array( 'route_family' => $route_family ),
					'',
					array(
						'visitor_id' => $visitor_id,
						'blog_id'    => $blog_id,
						'created_at' => gmdate( 'Y-m-d H:i:s', $timestamp ),
					)
				);
			}
		}
	}

	public function test_every_option_maps_onto_the_ability_input(): void {
		$this->run_command(
			array(
				'days'             => '90',
				'blog-id'          => '7',
				'session-gap-mins' => '120',
				'sequence-length'  => '5',
				'cohort'           => 'returning',
				'limit'            => '100',
				'max-pageviews'    => '25000',
				'format'           => 'json',
			)
		);

		$this->assertSame(
			array(
				array(
					'days'             => 90,
					'blog_id'          => 7,
					'session_gap_mins' => 120,
					'sequence_length'  => 5,
					'cohort'           => 'returning',
					'limit'            => 100,
					'max_pageviews'    => 25000,
				),
			),
			$this->ability_inputs( self::ABILITY )
		);
	}

	public function test_json_preserves_the_complete_typed_result(): void {
		$this->record_sessions( 4, 0 );
		$this->extend_ability_result( self::ABILITY, array( 'future_metric' => self::FUTURE ) );

		$this->run_command( array( 'format' => 'json' ) );

		$printed = $this->printed_result( self::ABILITY );
		$this->assertSame( 4, $printed['transitions'][0]['count'] );
		$this->assertContains( false, array_column( $printed['transitions'], 'same_surface' ) );
		$this->assertSame( self::FUTURE, $printed['future_metric'] );
	}

	public function test_csv_preserves_every_field_and_the_defaults_match_the_ability(): void {
		$this->record_sessions( 4, 0 );
		$this->record_event( 'pageview', array(), '', array(), 3 );
		$this->extend_ability_result( self::ABILITY, array( 'future_metric' => self::FUTURE ) );

		$this->run_command( array( 'format' => 'csv' ) );

		$row = $this->printed_csv_row( self::ABILITY );
		$this->assertSame( 4, json_decode( $row['transitions'], true )[0]['count'] );
		$this->assertSame( 0.8, json_decode( $row['coverage'], true )['identity_coverage_rate'] );
		$this->assertSame( self::FUTURE, json_decode( $row['future_metric'], true ) );
		$this->assertSame(
			array(
				array(
					'days'             => 28,
					'blog_id'          => 0,
					'session_gap_mins' => 30,
					'sequence_length'  => 3,
					'cohort'           => 'all',
					'limit'            => 25,
					'max_pageviews'    => 10000,
				),
			),
			$this->ability_inputs( self::ABILITY )
		);
	}

	public function test_table_shows_coverage_and_the_four_rankings(): void {
		// 1,000 sessions of ten visitors, and one anonymous pageview in five.
		$this->record_sessions( 10, 99 );
		$this->record_event( 'pageview', array( 'post_id' => 1 ), '', array(), 200 );
		$this->record_event( 'pageview', array(), '', array(), 53 );
		$this->record_event( 'pageview', array( 'route_family' => 'home' ), '', array(), 2 );

		$this->run_command();

		$events = (string) ec_get_blog_id( 'events' );
		list( $coverage, $transitions, $entries, $terminals, $sequences ) = $this->cli->tables();
		$this->assertSame(
			array(
				array(
					'classification' => 'explicit route family',
					'pageviews'      => '1,022',
				),
				array(
					'classification' => 'historical inferred singular',
					'pageviews'      => '200',
				),
				array(
					'classification' => 'historical unclassified',
					'pageviews'      => '53',
				),
			),
			$coverage
		);
		$this->assertEqualsCanonicalizing(
			array(
				array(
					'from_blog'  => '1',
					'from_route' => 'singular',
					'to_blog'    => $events,
					'to_route'   => 'home',
					'surface'    => 'cross',
					'count'      => '10',
				),
				array(
					'from_blog'  => $events,
					'from_route' => 'home',
					'to_blog'    => $events,
					'to_route'   => 'singular',
					'surface'    => 'same',
					'count'      => '10',
				),
			),
			$transitions
		);
		$this->assertSame(
			array(
				array(
					'blog_id'      => '1',
					'route_family' => 'singular',
					'count'        => '1,000',
				),
			),
			$entries
		);
		$this->assertSame(
			array(
				array(
					'blog_id'      => '1',
					'route_family' => 'singular',
					'count'        => '990',
				),
				array(
					'blog_id'      => $events,
					'route_family' => 'singular',
					'count'        => '10',
				),
			),
			$terminals
		);
		$this->assertSame(
			array(
				array(
					'path'  => "1:singular -> {$events}:home -> {$events}:singular",
					'count' => '10',
				),
			),
			$sequences
		);

		$output = implode( "\n", $this->cli->output );
		$this->assertStringContainsString( 'First-party identity and session coverage:', $output );
		$this->assertStringContainsString( 'identity coverage 80.0%', $output );
		$this->assertStringContainsString( 'Sessions: 1,000 included; 10 first-time; 990 returning', $output );
	}

	public function test_no_data_is_reported_as_unavailable_instead_of_zero(): void {
		$this->run_command();

		$this->assertCount( 1, $this->cli->tables(), 'Empty rankings print no table.' );
		$output = implode( "\n", $this->cli->output );
		$this->assertStringContainsString( 'identity coverage n/a (no pageviews in window)', $output );
		$this->assertStringContainsString( '(no same-session transitions available for this scope)', $output );
		$this->assertStringContainsString( '(no session entries available for this scope)', $output );
		$this->assertStringContainsString( '(no session terminals available for this scope)', $output );
		$this->assertStringContainsString( '(no complete ordered sequences available for this scope and sequence length)', $output );
	}
}
