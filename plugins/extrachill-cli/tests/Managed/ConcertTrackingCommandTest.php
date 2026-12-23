<?php
/**
 * `wp extrachill events tracking` over the real attendance table and Events site (extrachill#2961).
 *
 * @package ExtraChill\CLI
 */

namespace ExtraChill\CLI\Tests\Managed;

use ExtraChill\CLI\Commands\Events\ConcertTrackingCommand;
use ExtraChill\CLI\Tests\Support\CommandTestCase;
use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__ ) . '/support/CommandTestCase.php';
require_once WP_PLUGIN_DIR . '/extrachill-events/tests/Support/EventsSiteFixtures.php';

final class ConcertTrackingCommandTest extends CommandTestCase {
	use EventsSiteFixtures {
		set_up as private enter_events_site;
	}

	private const SET_ABILITY   = 'extrachill/set-event-mark';
	private const CHECK_ABILITY = 'extrachill/get-event-attendance';

	/** A post ID used on the main site only. */
	private const MAIN_ONLY_ID = 900012;

	/** A fan, signed in unless a test says otherwise. */
	private int $chubes;

	private int $first_event;

	private int $second_event;

	/** Every command is invoked from the main site, as WP-CLI is by default. */
	public function set_up(): void {
		$this->enter_events_site();
		$this->first_event  = $this->create_event( array( 'post_title' => 'First Show' ), '-3 days' );
		$this->second_event = $this->create_event( array( 'post_title' => 'Second Show' ), '-2 days' );
		switch_to_blog( (int) ec_get_blog_id( 'main' ) );
		$this->chubes = self::factory()->user->create( array( 'user_login' => 'chubes' ) );
		wp_set_current_user( $this->chubes );
	}

	private function run_command( string $method, array $args, array $assoc_args = array() ): void {
		$this->run_cli( static fn() => ( new ConcertTrackingCommand() )->$method( $args, $assoc_args ) );
		$this->assert_on_main_site();
	}

	private function refusal( string $method, array $args, array $assoc_args = array() ): string {
		$message = $this->command_error( static fn() => ( new ConcertTrackingCommand() )->$method( $args, $assoc_args ) );
		$this->assert_on_main_site();
		return $message;
	}

	private function assert_on_main_site(): void {
		$this->assertSame( (int) ec_get_blog_id( 'main' ), get_current_blog_id(), 'The command must return to the site it was invoked on.' );
	}

	private function is_marked( int $user_id, int $event_id ): bool {
		return ec_users_is_event_marked( $user_id, $event_id, (int) ec_get_blog_id( 'events' ) );
	}

	private function mark( int $user_id, int $event_id ): void {
		$this->assertTrue( ec_users_mark_event( $user_id, $event_id ) );
	}

	/** Put an event on the main site under an ID the Events site does not have. */
	private function create_main_site_event(): void {
		self::factory()->post->create(
			array(
				'import_id' => self::MAIN_ONLY_ID,
				'post_type' => 'data_machine_events',
			)
		);
		$this->assertSame( 'publish', get_post_status( self::MAIN_ONLY_ID ) );
	}

	/** Take the Events site off the network until the test's transaction is rolled back. */
	private function remove_events_site(): void {
		global $wpdb;
		$events = (int) ec_get_blog_id( 'events' );
		$wpdb->delete( $wpdb->blogs, array( 'blog_id' => $events ) );
		clean_blog_cache( $events );
	}

	public function test_without_a_user_the_administrator_acts_and_is_marked(): void {
		wp_set_current_user( 0 );

		$this->run_command( 'mark', array( $this->second_event ) );

		$this->assertSame( 1, get_current_user_id() );
		$this->assertSame( 1, $this->ability_inputs( self::SET_ABILITY )[0]['user_id'] );
		$this->assertTrue( $this->is_marked( 1, $this->second_event ) );
	}

	public function test_mark_is_repeatable_and_targets_the_signed_in_user(): void {
		self::factory()->user->create( array( 'user_login' => 'listener' ) );

		// WP-CLI itself consumes --user, so a stray one must not redirect the mark.
		$this->run_command( 'mark', array( $this->first_event ), array( 'user' => 'listener' ) );
		$this->assertSame( array( "Success: Marked event {$this->first_event} for chubes. (I Was There)" ), $this->cli->output );
		$this->run_command( 'mark', array( $this->first_event ) );

		$this->assertSame( array( "Warning: Event {$this->first_event} already marked for chubes." ), $this->cli->output );
		$this->assertSame( $this->chubes, get_current_user_id() );
		$this->assertTrue( $this->is_marked( $this->chubes, $this->first_event ) );
		$this->assertSame(
			array(
				'user_id'  => $this->chubes,
				'event_id' => $this->first_event,
				'marked'   => true,
			),
			$this->ability_inputs( self::SET_ABILITY )[0]
		);
	}

	public function test_unmark_is_repeatable(): void {
		$this->mark( $this->chubes, $this->second_event );

		$this->run_command( 'unmark', array( $this->second_event ) );
		$this->assertSame( array( "Success: Unmarked event {$this->second_event} for chubes." ), $this->cli->output );
		$this->run_command( 'unmark', array( $this->second_event ) );

		$this->assertSame( array( "Warning: Event {$this->second_event} was not marked for chubes." ), $this->cli->output );
		$this->assertFalse( $this->is_marked( $this->chubes, $this->second_event ) );
	}

	public function test_check_reads_the_signed_in_user_without_writing(): void {
		$this->mark( $this->chubes, $this->first_event );
		$listener = self::factory()->user->create( array( 'user_login' => 'listener' ) );

		$this->run_command( 'check', array( $this->first_event ) );
		$this->assertSame( 'yes', array_column( $this->cli->tables()[0], 'Value', 'Field' )['marked'] );
		wp_set_current_user( $listener );
		$this->run_command( 'check', array( $this->first_event ) );
		$this->assertSame( 'no', array_column( $this->cli->tables()[0], 'Value', 'Field' )['marked'] );

		$this->assertSame( array(), $this->ability_inputs( self::SET_ABILITY ) );
		$this->assertSame(
			array(
				'event_id' => $this->first_event,
				'user_id'  => $listener,
			),
			$this->ability_inputs( self::CHECK_ABILITY )[1]
		);
	}

	public function test_import_dry_run_counts_changes_without_writing(): void {
		$this->mark( $this->chubes, $this->first_event );
		wp_set_current_user( 1 );

		$this->run_command( 'import', array( 'chubes', "{$this->first_event},{$this->second_event}" ), array( 'dry-run' => true ) );

		$this->assertContains( 'Success: Would mark 1 events for chubes. Skipped: 1. Invalid: 0.', $this->cli->output );
		$this->assertTrue( $this->is_marked( $this->chubes, $this->first_event ) );
		$this->assertFalse( $this->is_marked( $this->chubes, $this->second_event ) );
		$this->assertSame( array(), $this->ability_inputs( self::SET_ABILITY ) );
	}

	public function test_import_marks_each_event_once_and_counts_real_changes(): void {
		$this->mark( $this->chubes, $this->first_event );
		wp_set_current_user( 1 );

		$this->run_command( 'import', array( 'chubes', "{$this->first_event},{$this->second_event},{$this->second_event}" ) );

		$this->assertContains( 'Success: Marked 1 events for chubes. Skipped: 2. Invalid: 0.', $this->cli->output );
		$this->assertTrue( $this->is_marked( $this->chubes, $this->second_event ) );
	}

	public function test_event_shows_attendance_and_passes_the_attendee_limit(): void {
		$this->mark( $this->chubes, $this->first_event );
		update_user_meta( $this->chubes, EXTRACHILL_USERS_EVENT_ATTENDANCE_VISIBILITY_META_KEY, 'public' );

		$this->run_command(
			'event',
			array( $this->first_event ),
			array(
				'attendees' => true,
				'limit'     => 3,
			)
		);

		$this->assertSame(
			array(
				array(
					'event_id'          => $this->first_event,
					'include_attendees' => true,
					'limit'             => 3,
				),
			),
			$this->ability_inputs( self::CHECK_ABILITY )
		);
		list( $event, $attendees ) = $this->cli->tables();
		$this->assertSame(
			array(
				'Event ID'   => (string) $this->first_event,
				'Timing'     => 'past (I Was There)',
				'Attendance' => '1 was there',
			),
			array_column( $event, 'Value', 'Field' )
		);
		$this->assertSame( array( (string) $this->chubes ), array_column( $attendees, 'user_id' ) );
	}

	public function test_an_event_that_exists_only_on_the_invoking_site_is_refused(): void {
		$this->create_main_site_event();

		$this->assertStringContainsString( 'canonical Events site', $this->refusal( 'mark', array( self::MAIN_ONLY_ID ) ) );
		$this->assertSame( array(), $this->ability_inputs( self::SET_ABILITY ) );
	}

	public function test_import_counts_and_skips_an_invalid_event(): void {
		$this->create_main_site_event();
		wp_set_current_user( 1 );

		$this->run_command( 'import', array( 'chubes', (string) self::MAIN_ONLY_ID ), array( 'dry-run' => true ) );

		$this->assertContains( 'Success: Would mark 0 events for chubes. Skipped: 0. Invalid: 1.', $this->cli->output );
	}

	public function test_a_missing_events_site_stops_single_commands_and_imports(): void {
		$this->remove_events_site();

		$this->assertStringContainsString( 'canonical Events site is unavailable', $this->refusal( 'check', array( $this->first_event ) ) );
		$this->assertStringContainsString(
			'canonical Events site is unavailable',
			$this->refusal( 'import', array( 'chubes', "{$this->first_event},{$this->second_event}" ), array( 'dry-run' => true ) )
		);
	}

	public function test_import_for_someone_else_requires_permission(): void {
		wp_set_current_user( self::factory()->user->create( array( 'user_login' => 'listener' ) ) );
		$denied = wp_get_ability( self::CHECK_ABILITY )->execute(
			array(
				'user_id'  => $this->chubes,
				'event_id' => $this->first_event,
			)
		);
		$this->assertWPError( $denied );

		$message = $this->refusal( 'import', array( 'chubes', (string) $this->first_event ), array( 'dry-run' => true ) );

		$this->assertSame( "Event {$this->first_event}: " . $denied->get_error_message(), $message );
	}

	public function test_import_requires_the_attendance_abilities(): void {
		wp_set_current_user( 1 );
		$this->remove_ability( self::SET_ABILITY );
		$this->setExpectedIncorrectUsage( 'WP_Abilities_Registry::get_registered' );

		$this->assertStringContainsString( 'not available', $this->refusal( 'import', array( 'chubes', (string) $this->first_event ) ) );
	}

	public function test_import_stops_when_attendance_cannot_be_stored(): void {
		wp_set_current_user( 1 );
		$insert = 'INSERT IGNORE INTO ' . extrachill_users_concert_tracking_table_name();
		add_filter( 'query', static fn( $query ) => str_starts_with( $query, $insert ) ? '' : $query );

		$this->assertSame(
			"Event {$this->first_event}: Attendance could not be marked.",
			$this->refusal( 'import', array( 'chubes', (string) $this->first_event ) )
		);
	}
}
