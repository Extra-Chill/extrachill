<?php
/**
 * `wp extrachill analytics retention` over real pageviews.
 *
 * @package ExtraChill\CLI
 */

namespace ExtraChill\CLI\Tests\Managed;

use ExtraChill\CLI\Commands\Analytics\RetentionCommand;
use ExtraChill\CLI\Tests\Support\AnalyticsEvents;
use ExtraChill\CLI\Tests\Support\CommandTestCase;

require_once dirname( __DIR__ ) . '/support/CommandTestCase.php';
require_once dirname( __DIR__ ) . '/support/AnalyticsEvents.php';

final class RetentionCommandTest extends CommandTestCase {
	use AnalyticsEvents;

	private const ABILITY = 'extrachill/get-retention-stats';

	protected static function network_site_keys(): array {
		return array();
	}

	/** Record a finished cohort of two, one of whom came back a week later, and a cohort still in its first week. */
	public function set_up() {
		parent::set_up();
		$this->become_administrator();
		$returning = wp_generate_uuid4();
		$this->visit( $returning, $this->weeks_ago( 4 ) );
		$this->visit( $returning, $this->weeks_ago( 3 ) );
		$this->visit( wp_generate_uuid4(), $this->weeks_ago( 4 ) );
		$this->visit( wp_generate_uuid4(), time() - MINUTE_IN_SECONDS ); // The report ends just before now.
		$this->record_event( 'pageview', array( 'referrer_host' => 'community.extrachill.com' ), home_url( '/' ), array(), 2 );
		$this->record_event( 'pageview', array( 'referrer_host' => 'chatgpt.com' ), home_url( '/' ), array(), 3 );
	}

	/** Shortly after the start of the ISO week that many weeks back (UTC). */
	private function weeks_ago( int $weeks ): int {
		return strtotime( 'monday this week 01:00 UTC' ) - $weeks * WEEK_IN_SECONDS;
	}

	private function visit( string $visitor, int $time ): void {
		$row = array(
			'visitor_id' => $visitor,
			'created_at' => gmdate( 'Y-m-d H:i:s', $time ),
		);
		$this->record_event( 'pageview', array(), home_url( '/' ), $row );
	}

	private function run_retention( array $flags = array() ): void {
		$this->run_cli( static fn() => ( new RetentionCommand() )( array(), $flags ) );
	}

	public function test_json_is_the_complete_ability_result_with_unfinished_horizons_null(): void {
		$this->run_retention( array( 'format' => 'json' ) );

		$cohorts = $this->printed_result( self::ABILITY )['cohort_retention']['cohorts'];
		$this->assertCount( 2, $cohorts );
		$this->assertSame( 0.5, $cohorts[0]['retention_w1'] );
		$this->assertNull( $cohorts[1]['retention_w1'] );
		$this->assertNull( $cohorts[1]['retention_w2'] );
	}

	public function test_csv_keeps_every_field_including_ones_the_command_does_not_know(): void {
		$future = array(
			'count' => 7,
			'rate'  => 0.5,
		);
		$this->extend_ability_result( self::ABILITY, array( 'future_metric' => $future ) );

		$this->run_retention( array( 'format' => 'csv' ) );

		$row = $this->printed_csv_row( self::ABILITY );
		$this->assertSame( '28', $row['days'] );
		$this->assertSame(
			array(
				array(
					'referrer_host' => 'chatgpt.com',
					'landings'      => 3,
				),
				array(
					'referrer_host' => 'community.extrachill.com',
					'landings'      => 2,
				),
			),
			json_decode( $row['by_referrer_host'], true )['hosts']
		);
		$this->assertSame( $future, json_decode( $row['future_metric'], true ) );
	}

	public function test_table_shows_cohorts_and_referrer_hosts(): void {
		$this->record_event( 'pageview', array( 'referrer_host' => 'chatgpt.com' ), home_url( '/' ), array(), 1000 );

		$this->run_retention();

		list( $cohorts, $referrers ) = $this->cli->tables();
		$this->assertSame(
			array(
				array(
					'cohort_week'  => gmdate( 'oW', $this->weeks_ago( 4 ) ),
					'cohort_size'  => '2',
					'retention_w1' => '50.0%',
					'retention_w2' => '0.0%',
				),
				array(
					'cohort_week'  => gmdate( 'oW', time() - MINUTE_IN_SECONDS ),
					'cohort_size'  => '1',
					'retention_w1' => 'n/a',
					'retention_w2' => 'n/a',
				),
			),
			$cohorts
		);
		$this->assertSame(
			array(
				array(
					'referrer_host' => 'chatgpt.com',
					'landings'      => '1,003',
				),
				array(
					'referrer_host' => 'community.extrachill.com',
					'landings'      => '2',
				),
			),
			$referrers
		);
		$this->assertContains( 'Referrer-host landings:', $this->cli->output );
	}
}
