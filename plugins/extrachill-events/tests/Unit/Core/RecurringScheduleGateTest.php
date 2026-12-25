<?php
/**
 * Tests for the per-request recurring schedule gate (Extra-Chill/extrachill#470).
 *
 * @package ExtraChillEvents\Tests\Unit\Core
 */

use ExtraChillEvents\Core\QualifyVerdictsTable;
use ExtraChillEvents\Core\RecurringScheduleGate;

/** Runs the gate against Data Machine's Action Scheduler, on the site that owns its tables. */
class RecurringScheduleGateTest extends WP_UnitTestCase {

	/** @var int Action Scheduler lookups made by the gate itself. */
	private int $lookups = 0;

	/** @var int Times the gate asked for the action to be scheduled. */
	private int $schedules = 0;

	/** @var bool Whether the schedule callback is running, whose own queries are not lookups. */
	private bool $scheduling = false;

	/** @var int[] Lifetimes of the confirmations stored, in order. */
	private array $ttls = array();

	public function set_up(): void {
		parent::set_up();
		add_filter(
			'query',
			function ( $query ) {
				if ( ! $this->scheduling && preg_match( '/^\s*\(?SELECT\b.*actionscheduler_actions/s', $query ) ) {
					++$this->lookups;
				}
				return $query;
			}
		);
		add_action(
			'set_transient',
			function ( $transient, $value, $expiration ): void {
				if ( str_starts_with( $transient, 'ece_schedule_' ) ) {
					$this->ttls[] = $expiration;
				}
			},
			10,
			3
		);
	}

	/** Schedule the action the way the production callers do. */
	private function scheduler( string $hook ): callable {
		return function () use ( $hook ): int {
			++$this->schedules;
			$this->scheduling = true;
			$action_id        = as_schedule_recurring_action( time() + HOUR_IN_SECONDS, HOUR_IN_SECONDS, $hook, array(), 'ece' );
			$this->scheduling = false;
			return $action_id;
		};
	}

	/** Pending actions stored for a hook. */
	private function pending( string $hook ): int {
		$this->scheduling = true;
		$ids              = as_get_scheduled_actions(
			array(
				'hook'   => $hook,
				'group'  => 'ece',
				'status' => ActionScheduler_Store::STATUS_PENDING,
			),
			'ids'
		);
		$this->scheduling = false;
		return count( $ids );
	}

	public function test_first_request_schedules_and_later_requests_skip_the_lookup(): void {
		RecurringScheduleGate::ensure( 'ece_sweep', 'ece', $this->scheduler( 'ece_sweep' ) );
		$this->assertSame( 1, $this->lookups );
		$this->assertSame( 1, $this->schedules );
		$this->assertSame( 1, $this->pending( 'ece_sweep' ) );

		RecurringScheduleGate::ensure( 'ece_sweep', 'ece', $this->scheduler( 'ece_sweep' ) );
		RecurringScheduleGate::ensure( 'ece_sweep', 'ece', $this->scheduler( 'ece_sweep' ) );
		$this->assertSame( 1, $this->lookups, 'a confirmed schedule is not looked up again' );
		$this->assertSame( 1, $this->schedules );
		$this->assertSame( 1, $this->pending( 'ece_sweep' ) );
	}

	public function test_existing_schedule_is_confirmed_without_rescheduling(): void {
		$this->assertGreaterThan( 0, $this->scheduler( 'ece_sweep' )() );
		$this->schedules = 0;

		RecurringScheduleGate::ensure( 'ece_sweep', 'ece', $this->scheduler( 'ece_sweep' ) );
		$this->assertSame( 0, $this->schedules );
		$this->assertSame( 1, $this->pending( 'ece_sweep' ) );
		$this->assertCount( 1, $this->ttls );
	}

	public function test_failed_schedule_is_retried_on_the_next_request(): void {
		add_filter( 'pre_as_schedule_recurring_action', '__return_zero' );
		RecurringScheduleGate::ensure( 'ece_sweep', 'ece', $this->scheduler( 'ece_sweep' ) );
		$this->assertSame( 0, $this->pending( 'ece_sweep' ) );
		$this->assertSame( array(), $this->ttls );

		remove_filter( 'pre_as_schedule_recurring_action', '__return_zero' );
		RecurringScheduleGate::ensure( 'ece_sweep', 'ece', $this->scheduler( 'ece_sweep' ) );
		$this->assertSame( 2, $this->schedules );
		$this->assertSame( 1, $this->pending( 'ece_sweep' ) );
		$this->assertCount( 1, $this->ttls );
	}

	public function test_hooks_are_gated_independently_with_their_own_ttl(): void {
		RecurringScheduleGate::ensure( 'ece_a', 'ece', $this->scheduler( 'ece_a' ) );
		RecurringScheduleGate::ensure( 'ece_b', 'ece', $this->scheduler( 'ece_b' ), 300 );
		$this->assertSame( 2, $this->schedules );
		$this->assertSame( array( RecurringScheduleGate::TTL, 300 ), $this->ttls );
	}

	public function test_qualify_verdicts_install_trusts_the_marker_and_heals_a_dropped_table(): void {
		// A network site that never installed the table stands in for a dropped one.
		switch_to_blog( (int) ec_get_blog_id( 'docs' ) );
		try {
			$probes = 0;
			add_filter(
				'query',
				static function ( $query ) use ( &$probes ) {
					$probes += (int) str_contains( $query, 'dme_qualify_verdicts' );
					return $query;
				}
			);
			update_option( QualifyVerdictsTable::SCHEMA_VERSION_OPTION, QualifyVerdictsTable::SCHEMA_VERSION );
			QualifyVerdictsTable::maybe_install();
			$this->assertSame( 0, $probes, 'a current marker skips the table probe' );

			$this->assertFalse( QualifyVerdictsTable::table_exists() );
			$this->assertSame( 1, $probes );
			$this->assertFalse( get_option( QualifyVerdictsTable::SCHEMA_VERSION_OPTION ), 'a missing table clears the marker so the next request reinstalls' );
		} finally {
			restore_current_blog();
		}
	}
}
