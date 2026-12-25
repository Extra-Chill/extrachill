<?php
/**
 * `wp extrachill analytics search-demand` over real recorded searches and calendar visits.
 *
 * @package ExtraChill\CLI
 */

namespace ExtraChill\CLI\Tests\Managed;

use ExtraChill\CLI\Commands\Analytics\SearchDemandCommand;
use ExtraChill\CLI\Tests\Support\AnalyticsEvents;
use ExtraChill\CLI\Tests\Support\CommandTestCase;

require_once dirname( __DIR__ ) . '/support/CommandTestCase.php';
require_once dirname( __DIR__ ) . '/support/AnalyticsEvents.php';

final class SearchDemandCommandTest extends CommandTestCase {
	use AnalyticsEvents;

	private const ABILITY = 'extrachill/get-search-demand-gaps';

	/** What five visits by four people to a venue page without events add up to. */
	private const HALL = array(
		'context_type'       => 'venue',
		'context'            => 'the-hall',
		'visits'             => 5,
		'unique_visitors'    => 4,
		'fallback_shown'     => 3,
		'fallback_not_shown' => 1,
		'fallback_unknown'   => 1,
	);

	public function set_up(): void {
		parent::set_up();
		$this->become_administrator();
	}

	private function run_command( array $assoc_args = array() ): void {
		$this->run_cli( static fn() => ( new SearchDemandCommand() )( array(), $assoc_args ) );
	}

	/** Record a calendar that opened without events on a venue page of the Events site. */
	private function record_empty_landing( string $venue, string $visitor, ?bool $fallback_shown ): void {
		$data = array(
			'trigger'          => 'initial',
			'result_count'     => 0,
			'archive_taxonomy' => 'venue',
			'archive_term'     => $venue,
		);
		if ( null !== $fallback_shown ) {
			$data['fallback_shown'] = $fallback_shown;
		}
		$this->record_event(
			'calendar_query',
			$data,
			ec_get_site_url( 'events' ) . "/venue/{$venue}/",
			array(
				'visitor_id' => $visitor,
				'blog_id'    => (int) ec_get_blog_id( 'events' ),
			)
		);
	}

	private function record_hall_landings(): void {
		$visitors = array( wp_generate_uuid4(), wp_generate_uuid4(), wp_generate_uuid4(), wp_generate_uuid4() );
		$this->record_empty_landing( 'the-hall', $visitors[0], true );
		$this->record_empty_landing( 'the-hall', $visitors[0], true );
		$this->record_empty_landing( 'the-hall', $visitors[1], true );
		$this->record_empty_landing( 'the-hall', $visitors[2], false );
		$this->record_empty_landing( 'the-hall', $visitors[3], null );
	}

	private function hall_row(): array {
		return array( 'blog_id' => (int) ec_get_blog_id( 'events' ) ) + self::HALL;
	}

	/** The UTC days a report covers, today included. */
	private function period( int $days ): string {
		return gmdate( 'Y-m-d', time() - ( $days - 1 ) * DAY_IN_SECONDS ) . ' to ' . gmdate( 'Y-m-d' );
	}

	public function test_empty_landings_json_is_the_whole_report_within_the_bounds(): void {
		$this->record_hall_landings();
		$this->record_empty_landing( 'the-cellar', wp_generate_uuid4(), true );

		$this->run_command(
			array(
				'report' => 'empty-landings',
				'days'   => '7',
				'limit'  => '1',
				'format' => 'json',
			)
		);

		$this->assertSame(
			array(
				array(
					'days'   => 7,
					'limit'  => 1,
					'report' => 'empty-landings',
				),
			),
			$this->ability_inputs( self::ABILITY )
		);
		$this->assertCount( 1, $this->cli->output, 'JSON is printed without table output.' );
		$printed = $this->printed_result( self::ABILITY );
		$this->assertSame( $this->period( 7 ), $printed['period'] );
		$this->assertCount( 1, $printed['empty_landings'] );
		$this->assertEquals( $this->hall_row(), $printed['empty_landings'][0] );
	}

	public function test_empty_landings_table_ranks_contexts_with_every_fallback_count(): void {
		$this->record_empty_landing( 'the-cellar', wp_generate_uuid4(), true );
		$this->record_hall_landings();

		$this->run_command( array( 'report' => 'empty-landings' ) );

		$rows = $this->cli->tables()[0];
		$this->assertSame( array_map( 'strval', $this->hall_row() ), $rows[0], 'The most visited landing comes first, with all its columns.' );
		$this->assertSame( array( 'the-hall', 'the-cellar' ), array_column( $rows, 'context' ) );
	}

	public function test_empty_landings_report_says_when_there_are_none(): void {
		$this->run_command( array( 'report' => 'empty-landings' ) );

		$this->assertSame( 'No empty calendar landings found.', end( $this->cli->output ) );
		$this->assertSame( array(), $this->cli->tables() );
	}

	public function test_default_report_is_search_gaps_over_thirty_days_without_a_limit(): void {
		$this->record_hall_landings();

		$this->run_command();

		$this->assertSame(
			array(
				array(
					'days'  => 30,
					'limit' => 0,
				),
			),
			$this->ability_inputs( self::ABILITY )
		);
		$this->assertSame( 'No zero-result searches found.', end( $this->cli->output ) );
	}

	public function test_exact_match_without_events_is_not_reported_as_a_typo(): void {
		switch_to_blog( (int) ec_get_blog_id( 'events' ) );
		self::factory()->term->create(
			array(
				'taxonomy' => 'artist',
				'name'     => 'Arthur',
			)
		);
		restore_current_blog();
		foreach ( array( wp_generate_uuid4(), wp_generate_uuid4() ) as $visitor ) {
			$this->record_event(
				'search',
				array(
					'search_term'  => 'arthur',
					'result_count' => 0,
				),
				home_url( '/' ),
				array( 'visitor_id' => $visitor )
			);
		}

		$this->run_command();

		$this->assertSame(
			'Search demand — ' . $this->period( 30 ) . ' — 2 zero-result searches, 1 terms: 0 gap, 0 known_place, 1 known_no_events, 0 typo',
			$this->cli->output[0]
		);
		$this->assertSame(
			array(
				array(
					'term'             => 'arthur',
					'classification'   => 'known_no_events',
					'count'            => '2',
					'unique_visitors'  => '2',
					'sources'          => 'site',
					'matched'          => 'Arthur',
					'event_count'      => '',
					'suggested_action' => 'check upcoming event coverage and search routing for artist Arthur',
				),
			),
			$this->cli->tables()[0]
		);
	}
}
