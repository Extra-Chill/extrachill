<?php
/**
 * Festival fixtures for managed WordPress tests.
 *
 * @package ExtraChillEvents\Tests\Support
 */

namespace ExtraChillEvents\Tests\Support;

use DataMachine\Core\EngineData;
use DataMachineEvents\Core\EventDatesTable;
use DataMachineEvents\Core\FestivalTermDefaults;
use DataMachineEvents\Steps\Upsert\Events\EventUpsert;

require_once __DIR__ . '/EventsSiteFixtures.php';

/** Runs a test with the festival rules owned by this plugin. */
trait FestivalRulesFixtures {
	use EventsSiteFixtures {
		set_up as private enter_events_site;
		tear_down as private leave_events_site;
		set_up_before_class as private create_event_dates;
		tear_down_after_class as private drop_event_dates;
	}

	/** Year of the fixture dates. Imports refuse past events. */
	private string $year;

	/** Publishing an event at a venue reads the booking tables. */
	public static function set_up_before_class(): void {
		self::create_event_dates();
		self::install_booking_tables();
	}

	public static function tear_down_after_class(): void {
		self::drop_booking_tables();
		self::drop_event_dates();
	}

	/** Start from the state in which both plugins have loaded and `plugins_loaded` has run. */
	public function set_up(): void {
		$this->enter_events_site();
		extrachill_events_init_data_machine_integration();
		if ( class_exists( FestivalTermDefaults::class ) ) {
			FestivalTermDefaults::register();
		}
		\ExtraChill_Events_Festivals::take_over();
		add_filter( 'query', array( $this, 'hide_test_transaction' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		grant_super_admin( get_current_user_id() );
		$this->year = (string) ( (int) gmdate( 'Y' ) + 1 );
	}

	public function tear_down(): void {
		remove_filter( 'query', array( $this, 'hide_test_transaction' ) );
		$this->leave_events_site();
	}

	/** Create a venue with city and address, as imports store it. */
	private function make_venue( string $name, string $address = '', string $city = 'Charleston', string $state = 'SC' ): int {
		$id = $this->create_term( 'venue', $name );
		update_term_meta( $id, '_venue_address', $address );
		update_term_meta( $id, '_venue_city', $city );
		update_term_meta( $id, '_venue_state', $state );
		return $id;
	}

	/**
	 * Create a published event.
	 *
	 * @param string     $title    Title.
	 * @param int|string $venue    Venue term ID or name.
	 * @param string     $festival Festival term, or ''.
	 * @param string     $start    Start without its year (`06-12 20:00:00`), or '' for none.
	 */
	private function make_event( string $title, $venue, string $festival = '', string $start = '' ): int {
		$id = self::factory()->post->create(
			array(
				'post_type'    => 'data_machine_events',
				'post_status'  => 'draft',
				'post_title'   => $title,
				'post_content' => '<p>Doors at seven.</p>',
			)
		);
		wp_set_object_terms( $id, $venue, 'venue' );
		if ( '' !== $festival ) {
			wp_set_object_terms( $id, $festival, 'festival' );
		}
		// Written directly: publishing is not under test, and an edit by a signed-in person makes the event human-owned.
		// WordPress leaves a new draft without GMT dates, and the daily check reads the modified one.
		$published = array(
			'post_status'       => 'publish',
			'post_date_gmt'     => gmdate( 'Y-m-d H:i:s' ),
			'post_modified_gmt' => gmdate( 'Y-m-d H:i:s' ),
		);
		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, $published, array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Fixture.
		clean_post_cache( $id );
		if ( '' !== $start ) {
			EventDatesTable::upsert( $id, $this->year . '-' . $start, null, 'publish' );
		}
		return $id;
	}

	/** Term names of an event in one taxonomy. */
	private function names( int $post_id, string $taxonomy ): array {
		return wp_get_object_terms( $post_id, $taxonomy, array( 'fields' => 'names' ) );
	}

	/**
	 * Import an event the way a pipeline does.
	 *
	 * @param array $parameters Event fields.
	 * @param array $config     Handler configuration.
	 */
	private function import( array $parameters, array $config = array() ): array {
		$parameters += array(
			'startTime'  => '20:00',
			'venueCity'  => 'Charleston',
			'venueState' => 'SC',
			'job_id'     => 0,
		);

		$parameters['engine'] = new EngineData( $parameters, 0 );
		$config              += array(
			'post_author' => get_current_user_id(),
			'post_status' => 'publish',
		);
		return ( new \ReflectionMethod( EventUpsert::class, 'executeUpsert' ) )->invoke( new EventUpsert(), $parameters, $config );
	}
}
