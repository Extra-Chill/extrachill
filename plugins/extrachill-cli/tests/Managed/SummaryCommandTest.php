<?php
/**
 * `wp extrachill analytics summary` over real recorded events (extrachill#2961).
 *
 * @package ExtraChill\CLI
 */

namespace ExtraChill\CLI\Tests\Managed;

use ExtraChill\CLI\Commands\Analytics\SummaryCommand;
use ExtraChill\CLI\Tests\Support\AnalyticsEvents;
use ExtraChill\CLI\Tests\Support\CommandTestCase;

require_once dirname( __DIR__ ) . '/support/CommandTestCase.php';
require_once dirname( __DIR__ ) . '/support/AnalyticsEvents.php';

final class SummaryCommandTest extends CommandTestCase {
	use AnalyticsEvents;

	private const ABILITY = 'extrachill/get-analytics-summary';

	public function set_up(): void {
		parent::set_up();
		$this->become_administrator();
	}

	private function run_command( array $assoc_args = array() ): void {
		$this->run_cli( static fn() => ( new SummaryCommand() )( array(), $assoc_args ) );
	}

	private function record_newsletter_signups(): void {
		$this->record_event( 'newsletter_signup', array( 'context' => 'footer' ), 'https://extrachill.com/', array(), 80 );
		$this->record_event( 'newsletter_signup', array( 'context' => 'homepage' ), 'https://extrachill.com/', array(), 45 );
		$this->record_event( 'newsletter_signup', array( 'context' => 'archive' ), 'https://extrachill.com/blog/', array( 'created_at' => gmdate( 'Y-m-d H:i:s', strtotime( '-40 days' ) ) ), 100 );
	}

	public function test_newsletter_json_preserves_source_context_date_and_window_detail(): void {
		$this->record_newsletter_signups();

		$this->run_command(
			array(
				'type'   => 'newsletter_signup',
				'days'   => '90',
				'format' => 'json',
			)
		);

		$report = $this->printed_result( self::ABILITY );
		$this->assertEquals(
			array(
				array(
					'event_type' => 'newsletter_signup',
					'count'      => 225,
					'daily_avg'  => 2.5,
				),
			),
			$report['event_types']
		);
		$this->assertSame( 225, $report['total'] );
		$this->assertSame( 90, $report['days'] );
		$this->assertStringStartsWith( gmdate( 'Y-m-d', strtotime( '-90 days' ) ) . ' to ', $report['period'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $report['since'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $report['as_of'] );
		$this->assertEqualsCanonicalizing( array( 125, 100 ), array_column( $report['by_date'], 'count' ) );
		$this->assertSame(
			array(
				'https://extrachill.com/'      => 125,
				'https://extrachill.com/blog/' => 100,
			),
			array_column( $report['by_source'], 'count', 'source_url' )
		);
		$this->assertSame( 80, array_column( $report['by_context'], 'count', 'context' )['footer'] );
	}

	public function test_registration_json_preserves_its_complete_typed_response(): void {
		$this->record_event( 'user_registration', array( 'context' => 'registration' ), 'https://community.extrachill.com/register/', array(), 12 );
		$this->record_event( 'newsletter_signup' );

		$this->run_command(
			array(
				'type'   => 'user_registration',
				'format' => 'json',
			)
		);

		$report = $this->printed_result( self::ABILITY );
		$this->assertSame( 12, $report['total'] );
		$this->assertSame( array( 'user_registration' ), array_column( $report['event_types'], 'event_type' ) );
		$this->assertSame( array( 'https://community.extrachill.com/register/' => 12 ), array_column( $report['by_source'], 'count', 'source_url' ) );
		$this->assertSame( array( 'registration' => 12 ), array_column( $report['by_context'], 'count', 'context' ) );
	}

	public function test_all_event_json_preserves_the_compact_envelope(): void {
		$this->record_event( 'pageview', array(), 'https://extrachill.com/', array(), 30 );
		$this->record_event( 'newsletter_signup', array(), 'https://extrachill.com/', array(), 10 );

		$this->run_command( array( 'format' => 'json' ) );

		$report = $this->printed_result( self::ABILITY );
		$this->assertSame( array( 'event_types', 'total', 'days', 'period', 'since', 'as_of' ), array_keys( $report ) );
		$this->assertSame(
			array(
				'pageview'          => 30,
				'newsletter_signup' => 10,
			),
			array_column( $report['event_types'], 'count', 'event_type' )
		);
		$this->assertSame( 40, $report['total'] );
		$this->assertSame( 28, $report['days'] );
	}

	/** Fields a later Analytics release adds must reach the CSV too. */
	public function test_csv_keeps_every_field_the_ability_returns(): void {
		$this->record_newsletter_signups();
		$future = array(
			'count'      => 3,
			'dimensions' => array( 'mobile', 'desktop' ),
		);
		$this->extend_ability_result( self::ABILITY, array( 'future_metric' => $future ) );

		$this->run_command(
			array(
				'type'   => 'newsletter_signup',
				'days'   => '90',
				'format' => 'csv',
			)
		);

		$row = $this->printed_csv_row( self::ABILITY );
		$this->assertSame( '225', $row['total'] );
		$this->assertSame( 80, array_column( json_decode( $row['by_context'], true ), 'count', 'context' )['footer'] );
		$this->assertSame( $future, json_decode( $row['future_metric'], true ) );
	}

	public function test_table_is_the_default_and_warns_that_rows_are_raw(): void {
		$this->record_event( 'pageview', array(), 'https://extrachill.com/', array(), 1000 );
		$this->record_event( 'newsletter_signup', array(), 'https://extrachill.com/', array(), 10 );

		$this->run_command();

		$this->assertSame(
			array(
				array(
					array(
						'event_type' => 'pageview',
						'count'      => '1,000',
						'daily_avg'  => '35.7',
					),
					array(
						'event_type' => 'newsletter_signup',
						'count'      => '10',
						'daily_avg'  => '0.4',
					),
				),
			),
			$this->cli->tables()
		);
		$this->assertStringContainsString( 'Raw unfiltered event rows', implode( "\n", $this->cli->output ) );
	}
}
