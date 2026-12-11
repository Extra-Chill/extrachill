<?php
/**
 * Standalone CLI contract test. Run with php tests/SearchDemandCommandTest.php.
 */

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'EC_SEARCH_DEMAND_CLI_TEST', true );
		define( 'ABSPATH', __DIR__ . '/' );

		class WP_CLI {
			public static $lines = array();

			public static function error( $message ) {
				throw new RuntimeException( $message );
			}

			public static function log( $message ) {
				self::$lines[] = $message;
			}

			public static function line( $message ) {
				self::$lines[] = $message;
			}
		}

		function wp_get_ability( $name ) {
			global $search_demand_result, $search_demand_input;
			if ( 'extrachill/get-search-demand-gaps' !== $name ) {
				return null;
			}
			return new class() {
				public function execute( $input ) {
					global $search_demand_result, $search_demand_input;
					$search_demand_input = $input;
					return $search_demand_result;
				}
			};
		}

		function is_wp_error( $value ) {
			return false;
		}

		function wp_json_encode( $value ) {
			return json_encode( $value );
		}

		function search_demand_assert_same( $expected, $actual, $message ) {
			if ( $expected !== $actual ) {
				throw new RuntimeException( $message );
			}
		}
	}
}

namespace WP_CLI\Utils {
	if ( defined( 'EC_SEARCH_DEMAND_CLI_TEST' ) ) {
		function format_items( $format, $items, $fields ) {
			global $search_demand_table;
			$search_demand_table = compact( 'format', 'items', 'fields' );
		}
	}
}

namespace {
	if ( defined( 'EC_SEARCH_DEMAND_CLI_TEST' ) ) {
		require_once dirname( __DIR__ ) . '/inc/Commands/Analytics/SearchDemandCommand.php';

		$command = new ExtraChill\CLI\Commands\Analytics\SearchDemandCommand();
		$row     = array(
			'blog_id'            => 1,
			'context_type'       => 'venue',
			'context'            => 'the-hall',
			'visits'             => 5,
			'unique_visitors'    => 4,
			'fallback_shown'     => 3,
			'fallback_not_shown' => 1,
			'fallback_unknown'   => 1,
		);
		$search_demand_result = array( 'empty_landings' => array( $row ), 'period' => '2026-01-01 to 2026-01-07' );

		$command( array(), array( 'report' => 'empty-landings', 'days' => '7', 'limit' => '1', 'format' => 'json' ) );
		search_demand_assert_same( array( 'days' => 7, 'limit' => 1, 'report' => 'empty-landings' ), $search_demand_input, 'CLI mode and bounds must reach the existing ability.' );
		search_demand_assert_same( array( wp_json_encode( $search_demand_result ) ), WP_CLI::$lines, 'JSON must preserve the ability envelope without table output.' );

		$command( array(), array( 'report' => 'empty-landings' ) );
		search_demand_assert_same( array( $row ), $search_demand_table['items'], 'Table must display the ranked landing rows.' );
		search_demand_assert_same( array_keys( $row ), $search_demand_table['fields'], 'Table must include context and all fallback counts.' );

		$search_demand_result['empty_landings'] = array();
		$search_demand_table                   = null;
		$command( array(), array( 'report' => 'empty-landings' ) );
		search_demand_assert_same( 'No empty calendar landings found.', end( WP_CLI::$lines ), 'Empty landings must have a distinct empty state.' );
		search_demand_assert_same( null, $search_demand_table, 'No table should be printed when the report is empty.' );

		$search_demand_result = array( 'terms' => array(), 'totals' => array() );
		$command( array(), array() );
		search_demand_assert_same( array( 'days' => 30, 'limit' => 0 ), $search_demand_input, 'Default must retain the original ability input.' );
		search_demand_assert_same( 'No zero-result searches found.', end( WP_CLI::$lines ), 'Default must still display search gaps.' );
		$search_demand_result = array(
			'period' => '2026-01-01 to 2026-01-07',
			'totals' => array( 'terms' => 1, 'searches' => 2, 'known_no_events' => 1 ),
			'terms'  => array(
				array(
					'term'             => 'arthur',
					'classification'   => 'known_no_events',
					'count'            => 2,
					'unique_visitors'  => 2,
					'sources'          => array( 'site' ),
					'matched'          => array( 'name' => 'Arthur' ),
					'event_count'      => null,
					'suggested_action' => 'check upcoming event coverage and search routing for artist Arthur',
				),
			),
		);
		$command( array(), array() );
		search_demand_assert_same( 'Search demand — 2026-01-01 to 2026-01-07 — 2 zero-result searches, 1 terms: 0 gap, 0 known_place, 1 known_no_events, 0 typo', end( WP_CLI::$lines ), 'Summary must include the new classification total.' );
		search_demand_assert_same( 'known_no_events', $search_demand_table['items'][0]['classification'], 'Table must show exact matches separately from typos.' );
		fwrite( STDOUT, "SearchDemandCommand tests passed.\n" );
	}
}
