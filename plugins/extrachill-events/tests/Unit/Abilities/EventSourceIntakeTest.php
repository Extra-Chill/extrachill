<?php
/**
 * Behavioral tests for qualified event-source intake.
 *
 * @package ExtraChillEvents\Tests
 */

use DataMachine\Core\Database\Flows\Flows;
use DataMachine\Core\Database\Pipelines\Pipelines;
use ExtraChillEvents\Abilities\ArtistUrlImportAbilities;
use ExtraChillEvents\Abilities\VenueAddAbilities;
use ExtraChillEvents\Abilities\VenueQualificationAbilities;
use ExtraChillEvents\Core\ArtistUrlSubmissionsTable;
use ExtraChillEvents\Core\VenueExpansionRunner;
use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';

/** Answers the production admission seam with queued qualifications. */
class TestableEventSourceIntake extends ArtistUrlImportAbilities {
	/** @var array Qualifications returned in order. */
	public array $qualifications = array();

	/**
	 * Return the next queued qualification.
	 *
	 * @param string $url Submitted URL.
	 */
	protected function qualifyForAdmission( string $url ) {
		$result = array_shift( $this->qualifications );
		return is_callable( $result ) ? $result( $url ) : $result;
	}
}

/** Classifies, records and approves event sources with real terms, users, submissions, pipelines and flows. */
final class EventSourceIntakeTest extends WP_UnitTestCase {
	use EventsSiteFixtures {
		set_up as private enter_events_site;
		tear_down as private leave_events_site;
	}

	private const SCRAPER     = 'data-machine-events/test-event-scraper';
	private const LISTING_URL = 'https://mosplaceradio.com/bandschedules';

	private ArtistUrlImportAbilities $intake;
	private int $venue_id;
	private int $band_id;
	private int $location_id;
	private int $user_id;

	/** @var array<string,string> Page bodies by URL; every other request is refused. */
	private array $pages = array();

	/** @var string[] Requested URLs. */
	private array $requests = array();

	/** @var array<int,array> Submission rows as first stored. */
	private array $stored = array();

	/** @var WP_Ability|null Data Machine Events' own scraper ability while a test replaces it. */
	private ?WP_Ability $scraper = null;

	/** Install the network tables outside the per-test transaction. */
	public static function wpSetUpBeforeClass(): void {
		// The sandbox mounts extrachill-analytics without activating it; load only its event log.
		require_once WP_PLUGIN_DIR . '/extrachill-analytics/inc/database/events-db.php';
		require_once WP_PLUGIN_DIR . '/extrachill-analytics/inc/core/events.php';
		extrachill_analytics_events_create_table();
		ArtistUrlSubmissionsTable::maybe_install();
	}

	/** Enter the Events site as a logged-in member with a known venue, artists and city. */
	public function set_up(): void {
		$this->enter_events_site();
		add_filter( 'pre_http_request', array( $this, 'answer_request' ), 10, 3 );
		add_filter( 'pre_wp_mail', '__return_true' );
		$this->venue_id = $this->create_term( 'venue', 'The Room' );
		update_term_meta( $this->venue_id, '_venue_website', 'https://venue.test' );
		$this->band_id = $this->create_term( 'artist', 'The Band' );
		$this->create_term( 'artist', 'Other Artist' );
		$this->location_id = $this->create_term( 'location', 'Charleston' );
		$this->user_id     = $this->create_user();
		wp_set_current_user( $this->user_id );
		$this->intake = new ArtistUrlImportAbilities();
	}

	/** Remove the abilities this test registered. */
	public function tear_down(): void {
		if ( null !== $this->scraper ) {
			$abilities                   = new ReflectionProperty( WP_Abilities_Registry::class, 'registered_abilities' );
			$registered                  = $abilities->getValue( WP_Abilities_Registry::get_instance() );
			$registered[ self::SCRAPER ] = $this->scraper;
			$abilities->setValue( WP_Abilities_Registry::get_instance(), $registered );
			$this->scraper = null;
		}
		$this->leave_events_site();
	}

	/**
	 * Serve a stored page or refuse the request.
	 *
	 * @param mixed  $response Short-circuit value.
	 * @param array  $args     Request arguments.
	 * @param string $url      Requested URL.
	 */
	public function answer_request( $response, array $args, string $url ) {
		unset( $response, $args );
		$this->requests[] = $url;
		if ( ! isset( $this->pages[ $url ] ) ) {
			return new WP_Error( 'http_blocked', 'Network disabled.' );
		}
		return array(
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'headers'  => array(),
			'cookies'  => array(),
			'body'     => $this->pages[ $url ],
		);
	}

	/** Make the submitting member events staff. */
	private function make_staff(): void {
		wp_get_current_user()->add_cap( 'access_events_admin' );
	}

	/** Build an intake whose admission seam answers with these qualifications in order. */
	private function intake_with( ...$qualifications ): TestableEventSourceIntake {
		$intake                 = new TestableEventSourceIntake();
		$intake->qualifications = $qualifications;
		return $intake;
	}

	/** Let approval create real pipelines, flows and jobs on the shared Extra Chill network. */
	private function bind_approval_workflow(): void {
		// Data Machine isolates sites by default; Extra Chill shares its system agent across sites.
		add_filter( 'datamachine_sites_work_together', '__return_true' );
		$this->bind_workflow_abilities(
			array(
				'datamachine/get-pipelines',
				'datamachine/create-pipeline',
				'datamachine/update-pipeline-step',
				'datamachine/delete-pipeline',
				'datamachine/create-flow',
				'datamachine/run-flow',
			)
		);
	}

	/** The stored system prompt of a pipeline's AI step, or null when it has none. */
	private function system_prompt( int $pipeline_id ): ?string {
		return array_column( $this->pipelines()[ $pipeline_id ]['pipeline_config'], null, 'step_type' )['ai']['system_prompt'] ?? null;
	}

	/** Stored pipelines keyed by ID. */
	private function pipelines(): array {
		return array_column( ( new Pipelines() )->get_all_pipelines(), null, 'pipeline_id' );
	}

	/** Stored flows, newest last. */
	private function flows(): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY flow_id', $wpdb->prefix . 'datamachine_flows' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Reads fixture state.
	}

	/** Count the runs started for a flow. */
	private function runs( int $flow_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE flow_id = %d', $wpdb->prefix . 'datamachine_jobs', $flow_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Reads fixture state.
	}

	/** Every recorded submission. */
	private function submissions(): array {
		return ArtistUrlSubmissionsTable::list_by_status( 'all' );
	}

	/** Record a submission and remember it for assert_submission_untouched(). */
	private function store_submission( array $row ): int {
		$id = ArtistUrlSubmissionsTable::insert( $row );
		$this->assertIsInt( $id );
		$this->stored[ $id ] = ArtistUrlSubmissionsTable::get( $id );
		return $id;
	}

	/** Assert that approval wrote nothing. */
	private function assert_submission_untouched( int $id ): void {
		$this->assertSame( $this->stored[ $id ], ArtistUrlSubmissionsTable::get( $id ) );
		$this->assertSame( array(), $this->flows() );
	}

	/** Recorded preview events without the analytics plugin's own bot verdict. */
	private function preview_events(): array {
		$events = array();
		foreach ( array_reverse( extrachill_get_analytics_events( array( 'event_type' => 'event_source_preview' ) ) ) as $event ) {
			$data = (array) $event->event_data;
			unset( $data['is_bot'], $data['bot_reason'] );
			$events[] = $data;
		}
		return $events;
	}

	/** Notifications delivered to a user. */
	private function notifications( int $user_id ): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE user_id = %d', extrachill_users_notifications_table_name(), $user_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Reads fixture state.
	}

	private function classification( array $events, string $url = 'https://venue.test/events', string $html = '', string $format = '' ): array {
		$method = new ReflectionMethod( ArtistUrlImportAbilities::class, 'classifySource' );
		return $method->invoke(
			$this->intake,
			$url,
			array(
				'detected_format' => $format,
				'events_found'    => count( $events ),
				'raw_events'      => $events,
				'raw_first_event' => $events[0] ?? array(),
				'page_html'       => $html,
			),
			array( 'fingerprint' => array( 'structured_data' => array( 'event_page_shape' => 'recurring' ) ) )
		);
	}

	private function qualification( string $kind = 'artist', bool $eligible = true, string $url = 'https://source.test/events' ): array {
		$term_id = 'venue' === $kind ? $this->venue_id : $this->band_id;
		$name    = 'venue' === $kind ? 'The Room' : 'The Band';
		return array(
			'success'              => true,
			'qualified'            => true,
			'canonical_events_url' => $url,
			'source_identity_url'  => ArtistUrlSubmissionsTable::normalize_url( $url ),
			'verdict'              => 'qualified_structured',
			'events_found'         => 3,
			'events_preview'       => array(),
			'extraction_method'    => 'json_ld',
			'source_kind'          => $kind,
			'recommended_binding'  => array(
				'taxonomy' => $kind,
				'term_id'  => $term_id,
				'name'     => $name,
			),
			'existing_coverage'    => array(
				'covered' => false,
				'type'    => 'none',
			),
			'warnings'             => array(),
			'recurring_eligible'   => $eligible,
		);
	}

	private function pending_submission( string $kind ): array {
		return array(
			'url'                      => 'https://source.test/events',
			'url_hash'                 => ArtistUrlSubmissionsTable::url_hash( 'https://source.test/events' ),
			'canonical_url'            => 'https://source.test/events',
			'source_kind'              => $kind,
			'entity_taxonomy'          => $kind,
			'entity_term_id'           => 'venue' === $kind ? $this->venue_id : $this->band_id,
			'entity_name'              => 'venue' === $kind ? 'The Room' : 'The Band',
			'suggested_artist_term_id' => 'artist' === $kind ? $this->band_id : null,
			'status'                   => ArtistUrlSubmissionsTable::STATUS_PENDING_REVIEW,
			'events_found_count'       => 3,
		);
	}

	/** Store a pipeline with the event import, AI and upsert steps new flows are built from. */
	private function event_pipeline( string $name, string $system_prompt = '' ): int {
		$steps = array();
		foreach ( array( 'event_import', 'ai', 'upsert' ) as $order => $type ) {
			$steps[ $type ] = array(
				'pipeline_step_id' => $type,
				'step_type'        => $type,
				'execution_order'  => $order,
			);
		}
		$steps['ai']['system_prompt'] = $system_prompt;
		return $this->create_pipeline( $name, $steps );
	}

	/** One city flow importing at a location. */
	private function city_flow( int $pipeline_id, $location ): int {
		return $this->create_flow(
			$pipeline_id,
			array(
				'import' => $this->import_step(),
				'upsert' => $this->upsert_step( $location ),
			)
		);
	}

	private function import_step(): array {
		return array(
			'step_type'     => 'event_import',
			'handler_slugs' => array( 'universal_web_scraper' ),
		);
	}

	private function upsert_step( $location ): array {
		return array(
			'step_type'       => 'upsert',
			'handler_configs' => array( 'upsert_event' => array( 'taxonomy_location_selection' => $location ) ),
		);
	}

	/**
	 * Submit a readable venue Instagram account through the real submit and approve path.
	 *
	 * @return array{0:array,1:array} The result and the venue flows it created.
	 */
	private function submit_venue_account( array $input ): array {
		$before = array_column( $this->flows(), 'flow_id' );
		$intake = $this->intake_with( $this->claimed_qualification( true, true ), $this->claimed_qualification( true, true ) );
		$result = $intake->executeSubmit( array( 'url' => 'https://www.instagram.com/charhousesocial/' ) + $input );
		$this->assertIsArray( $result );
		$added = array_filter( $this->flows(), static fn( array $flow ): bool => ! in_array( $flow['flow_id'], $before, true ) );
		return array( $result, array_values( $added ) );
	}

	/** Store the "{City} Events" pipeline that imports at a location. */
	private function city_pipeline( string $name, int $location_id ): int {
		$pipeline_id = $this->event_pipeline( $name );
		$this->city_flow( $pipeline_id, (string) $location_id );
		return $pipeline_id;
	}

	/** Submit as staff with a pipeline for Atlanta, the city being expanded. */
	private function expand_atlanta(): int {
		$this->make_staff();
		$this->bind_approval_workflow();
		return $this->city_pipeline( 'Atlanta Events', $this->create_term( 'location', 'Atlanta' ) );
	}

	/** Give the venue an event in a city. */
	private function place_venue_in( int $location_id ): void {
		$this->create_event(
			array(),
			'+7 days',
			array(
				'venue'    => $this->venue_id,
				'location' => $location_id,
			)
		);
	}

	public function test_new_venue_without_events_auto_approves_onto_the_given_pipeline(): void {
		$pipeline_id = $this->expand_atlanta();

		list( $result, $added ) = $this->submit_venue_account( array( 'pipeline_id' => $pipeline_id ) );

		$this->assertTrue( $result['auto_approved'] ?? false, wp_json_encode( $result ) );
		$this->assertSame( $pipeline_id, $result['pipeline_id'] );
		$this->assertSame( $this->venue_id, $result['venue_term_id'] );
		$this->assertCount( 1, $added );
		$this->assertSame( (int) $added[0]['flow_id'], $result['flow_id'] );
		$this->assertSame( $pipeline_id, (int) $added[0]['pipeline_id'] );
		$submission = $this->submissions()[0];
		$this->assertSame( ArtistUrlSubmissionsTable::STATUS_APPROVED, $submission['status'] );
		$this->assertSame( $pipeline_id, (int) $submission['pipeline_id'] );
	}

	public function test_suburb_venue_without_city_pipeline_auto_approves_onto_the_given_pipeline(): void {
		$pipeline_id = $this->expand_atlanta();
		$this->place_venue_in( $this->create_term( 'location', 'Tucker' ) );

		list( $result, $added ) = $this->submit_venue_account( array( 'pipeline_id' => $pipeline_id ) );

		$this->assertTrue( $result['auto_approved'] ?? false, wp_json_encode( $result ) );
		$this->assertCount( 1, $added );
		$this->assertSame( $pipeline_id, (int) $added[0]['pipeline_id'] );
	}

	public function test_venue_keeps_its_own_city_pipeline_over_the_given_one(): void {
		$pipeline_id = $this->expand_atlanta();
		$own_id      = $this->city_pipeline( 'Charleston Events', $this->location_id );
		$this->place_venue_in( $this->location_id );

		list( $result, $added ) = $this->submit_venue_account( array( 'pipeline_id' => $pipeline_id ) );

		$this->assertTrue( $result['auto_approved'] ?? false, wp_json_encode( $result ) );
		$this->assertCount( 1, $added );
		$this->assertSame( $own_id, (int) $added[0]['pipeline_id'] );
	}

	public function test_staff_venue_submission_without_pipeline_or_known_city_waits_for_review(): void {
		$this->expand_atlanta();

		list( $result, $added ) = $this->submit_venue_account( array() );

		$this->assertSame( ArtistUrlSubmissionsTable::STATUS_PENDING_REVIEW, $result['status'] );
		$this->assertSame( 'venue_city_unknown', $result['auto_approve_error'] );
		$this->assertSame( array(), $added );
	}

	public function test_staff_venue_submission_without_pipeline_for_its_city_waits_for_review(): void {
		$this->expand_atlanta();
		$this->place_venue_in( $this->create_term( 'location', 'Tucker' ) );

		list( $result, $added ) = $this->submit_venue_account( array() );

		$this->assertSame( ArtistUrlSubmissionsTable::STATUS_PENDING_REVIEW, $result['status'] );
		$this->assertSame( 'no_city_pipeline', $result['auto_approve_error'] );
		$this->assertSame( array(), $added );
	}

	public function test_invalid_given_pipeline_leaves_the_submission_in_review(): void {
		$pipeline_id = $this->expand_atlanta();

		list( $result, $added ) = $this->submit_venue_account( array( 'pipeline_id' => $pipeline_id + 999 ) );

		$this->assertSame( ArtistUrlSubmissionsTable::STATUS_PENDING_REVIEW, $result['status'] );
		$this->assertSame( 'pipeline_not_found', $result['auto_approve_error'] );
		$this->assertSame( array(), $added );
	}

	public function test_non_staff_pipeline_is_ignored(): void {
		$this->bind_approval_workflow();
		$pipeline_id = $this->city_pipeline( 'Atlanta Events', $this->create_term( 'location', 'Atlanta' ) );

		list( $result, $added ) = $this->submit_venue_account( array( 'pipeline_id' => $pipeline_id ) );

		$this->assertSame( ArtistUrlSubmissionsTable::STATUS_PENDING_REVIEW, $result['status'] );
		$this->assertArrayNotHasKey( 'auto_approve_error', $result );
		$this->assertSame( array(), $added );
		$this->assertNull( $this->submissions()[0]['pipeline_id'] );
	}

	public function test_preview_returns_covered_source_with_zero_events(): void {
		$intake                       = new TestableEventSourceIntake();
		$covered                      = $this->qualification( 'venue', false, 'https://www.ticketmaster.com/venue/1' );
		$covered['events_found']      = 0;
		$covered['existing_coverage'] = array(
			'covered' => true,
			'type'    => 'ticketmaster',
		);
		$intake->qualifications       = array( $covered );
		$result                       = $intake->executePreview( array( 'url' => 'https://www.ticketmaster.com/venue/1' ) );

		$this->assertIsArray( $result );
		$this->assertTrue( $result['existing_coverage']['covered'] );

		$uncovered                 = $this->qualification( 'venue', false, 'https://venue.test/empty' );
		$uncovered['events_found'] = 0;
		$intake->qualifications    = array( $uncovered );
		$error                     = $intake->executePreview( array( 'url' => 'https://venue.test/empty' ) );

		$this->assertInstanceOf( WP_Error::class, $error );
		$this->assertSame( 'no_events_found', $error->get_error_code() );
	}

	private function claimed_qualification( bool $readable, bool $bound ): array {
		$url     = 'https://www.instagram.com/charhousesocial/';
		$binding = $bound ? array(
			'taxonomy' => 'venue',
			'term_id'  => $this->venue_id,
			'name'     => 'The Room',
		) : array();
		return array(
			'success'              => $readable,
			'qualified'            => $readable,
			'canonical_events_url' => $url,
			'source_identity_url'  => ArtistUrlSubmissionsTable::normalize_url( $url ),
			'verdict'              => $readable ? 'qualified' : 'unreadable',
			'events_found'         => 0,
			'events_preview'       => array(),
			'extraction_method'    => 'instagram_account',
			'source_kind'          => $bound ? 'venue' : 'unknown',
			'recommended_binding'  => $binding,
			'existing_coverage'    => array(
				'covered' => false,
				'type'    => 'none',
			),
			'warnings'             => $bound ? array() : array( 'No canonical entity matches this account. Explicit review is required.' ),
			'recurring_eligible'   => $readable && $bound,
			'handler_slug'         => 'instagram_account',
			'handler_config'       => array( 'username' => 'charhousesocial' ),
		);
	}

	public function test_preview_returns_readable_bound_claimed_source_with_zero_events(): void {
		$intake                 = new TestableEventSourceIntake();
		$qualification          = $this->claimed_qualification( true, true );
		$intake->qualifications = array( $qualification );

		$result = $intake->executePreview( array( 'url' => 'https://www.instagram.com/charhousesocial/' ) );

		$this->assertSame( $qualification, $result );
		$this->assertTrue( $result['recurring_eligible'] );
		$this->assertSame( 'success', $this->preview_events()[0]['outcome'] );
	}

	public function test_preview_returns_readable_unbound_claimed_source_for_review(): void {
		$intake                 = new TestableEventSourceIntake();
		$qualification          = $this->claimed_qualification( true, false );
		$intake->qualifications = array( $qualification );

		$result = $intake->executePreview( array( 'url' => 'https://www.instagram.com/charhousesocial/' ) );

		$this->assertSame( $qualification, $result );
		$this->assertFalse( $result['recurring_eligible'] );
	}

	/** @return array<string, mixed> */
	private function claimed_scope_evidence( array $binding ): array {
		$method = new ReflectionMethod( ArtistUrlImportAbilities::class, 'claimedScopeEvidence' );
		return $method->invoke( $this->intake, 'https://www.instagram.com/charhousesocial/', 'instagram_account', $binding );
	}

	/** Regression for #2801: Instagram previews failed output validation on scope_evidence. */
	public function test_claimed_source_scope_evidence_satisfies_output_schema(): void {
		$schema_method = new ReflectionMethod( ArtistUrlImportAbilities::class, 'qualificationOutputSchema' );
		$schema        = $schema_method->invoke( $this->intake )['properties']['scope_evidence'];
		$bound         = $this->claimed_scope_evidence(
			array(
				'taxonomy' => 'venue',
				'term_id'  => $this->venue_id,
				'name'     => 'The Room',
			)
		);
		$unbound       = $this->claimed_scope_evidence( array() );

		foreach ( array( $bound, $unbound ) as $evidence ) {
			foreach ( $schema['required'] as $key ) {
				$this->assertArrayHasKey( $key, $evidence );
			}
			foreach ( $schema['properties'] as $key => $property ) {
				if ( array_key_exists( $key, $evidence ) ) {
					$actual = is_bool( $evidence[ $key ] ) ? 'boolean' : ( is_string( $evidence[ $key ] ) ? 'string' : gettype( $evidence[ $key ] ) );
					$this->assertSame( $property['type'], $actual, $key );
				}
			}
			$this->assertSame( 'www.instagram.com', $evidence['host'] );
			$this->assertSame( 'instagram_account', $evidence['type'] );
			$this->assertSame( 'instagram_account', $evidence['source_handler'] );
		}

		$this->assertTrue( $bound['bounded'] );
		$this->assertFalse( $unbound['bounded'] );
	}

	public function test_preview_rejects_unreadable_claimed_source_without_scraper_copy(): void {
		$intake                 = new TestableEventSourceIntake();
		$intake->qualifications = array( $this->claimed_qualification( false, true ) );

		$error = $intake->executePreview( array( 'url' => 'https://www.instagram.com/charhousesocial/' ) );

		$this->assertInstanceOf( WP_Error::class, $error );
		$this->assertSame( 'source_unreadable', $error->get_error_code() );
		$this->assertStringNotContainsString( "couldn't read events from that page", $error->get_error_message() );
		$this->assertSame( 422, $error->get_error_data()['status'] );
		$this->assertSame( 'source_unreadable', $this->preview_events()[0]['outcome'] );
	}

	public function test_preview_still_rejects_scraped_page_with_zero_events(): void {
		$intake                 = new TestableEventSourceIntake();
		$empty                  = $this->qualification( 'venue', false, 'https://venue.test/empty' );
		$empty['events_found']  = 0;
		$empty['success']       = false;
		$intake->qualifications = array( $empty );

		$error = $intake->executePreview( array( 'url' => 'https://venue.test/empty' ) );

		$this->assertInstanceOf( WP_Error::class, $error );
		$this->assertSame( 'no_events_found', $error->get_error_code() );
		$this->assertStringContainsString( "couldn't read events from that page", $error->get_error_message() );
	}

	public function test_preview_records_each_server_outcome_with_qualification_metadata(): void {
		$intake                 = new TestableEventSourceIntake();
		$success                = $this->qualification( 'venue' );
		$empty                  = array_replace( $success, array( 'events_found' => 0 ) );
		$intake->qualifications = array( $success, $empty, new WP_Error( 'upstream_failure' ) );
		$url                    = 'https://person:secret@source.test/events/person%40example.test/private-token?email=hidden#private';

		$this->assertSame( $success, $intake->executePreview( array( 'url' => $url ) ) );
		$this->assertSame( 'no_events_found', $intake->executePreview( array( 'url' => $url ) )->get_error_code() );
		$this->assertSame( 'upstream_failure', $intake->executePreview( array( 'url' => $url ) )->get_error_code() );

		$events = $this->preview_events();
		$this->assertCount( 3, $events );
		foreach ( array( 'success', 'no_events_found', 'upstream_failure' ) as $index => $outcome ) {
			$data = $events[ $index ];
			$this->assertIsInt( $data['duration_ms'] );
			$this->assertGreaterThanOrEqual( 0, $data['duration_ms'] );
			unset( $data['duration_ms'] );
			$this->assertSame(
				array(
					'url_host'          => 'source.test',
					'url_path'          => '/events/:redacted/:redacted',
					'outcome'           => $outcome,
					'origin'            => 'server',
					'verdict'           => $index < 2 ? 'qualified_structured' : null,
					'extraction_method' => $index < 2 ? 'json_ld' : null,
					'events_found'      => array( 3, 0, null )[ $index ],
				),
				$data
			);
		}
		$this->assertSame( array(), $this->submissions() );
	}

	public function test_browser_timeout_records_without_qualifying_the_url(): void {
		$intake = new TestableEventSourceIntake();
		$result = $intake->executeRecordPreviewTimeout(
			array(
				'url'         => 'https://source.test/calendar?private=value',
				'duration_ms' => 60005,
			)
		);
		$this->assertSame( array( 'recorded' => true ), $result );
		$this->assertSame(
			array(
				array(
					'url_host'          => 'source.test',
					'url_path'          => '/calendar',
					'outcome'           => 'timeout',
					'origin'            => 'browser',
					'verdict'           => null,
					'extraction_method' => null,
					'events_found'      => null,
					'duration_ms'       => 60005,
				),
			),
			$this->preview_events()
		);
	}

	public function test_venue_requires_official_host_ownership(): void {
		$events = array(
			array(
				'venue'     => 'The Room',
				'performer' => 'Artist A',
			),
			array(
				'venue'     => 'The Room',
				'performer' => 'Artist B',
			),
		);
		$this->assertSame( 'venue', $this->classification( $events )['source_kind'] );
		$this->assertSame( 'unknown', $this->classification( $events, 'https://promoter.test/calendar' )['source_kind'] );
	}

	public function test_platform_and_aggregator_hosts_remain_unknown(): void {
		$events = array(
			array(
				'venue'     => 'The Room',
				'performer' => 'Artist A',
			),
			array(
				'venue'     => 'The Room',
				'performer' => 'Artist B',
			),
		);
		$result = $this->classification( $events, 'https://www.eventbrite.com/o/promoter/events' );
		$this->assertSame( 'unknown', $result['source_kind'] );
		$this->assertFalse( $result['scope_evidence']['bounded'] );
	}

	public function test_artist_requires_repeated_single_performer_scope(): void {
		$result = $this->classification(
			array(
				array(
					'venue'     => 'Room A',
					'performer' => 'The Band',
				),
				array(
					'venue'     => 'Room B',
					'performer' => 'The Band',
				),
			),
			'https://the-band.test/tour'
		);
		$this->assertSame( 'artist', $result['source_kind'] );
		$this->assertTrue( $result['scope_evidence']['bounded'] );
	}

	public function test_tounds_lineup_overrides_branding_and_reuses_existing_term(): void {
		$tounds = $this->create_term( 'artist', 'Tounds' );
		$result = $this->classification(
			array(
				array(
					'venue'   => 'Room A',
					'artists' => array( array( 'title' => 'Tounds' ), array( 'title' => 'Support' ) ),
				),
				array(
					'venue'   => 'Room B',
					'artists' => array( array( 'title' => 'Tounds' ) ),
				),
			),
			'https://tounds.com/',
			'<title>TOUNDS, a band</title>'
		);
		$this->assertSame( 'artist', $result['source_kind'] );
		$this->assertSame(
			array(
				'taxonomy' => 'artist',
				'term_id'  => $tounds,
				'name'     => 'Tounds',
			),
			$result['binding']
		);
		$resolve = new ReflectionMethod( ArtistUrlImportAbilities::class, 'resolveArtistTerm' );
		$artists = wp_count_terms(
			array(
				'taxonomy'   => 'artist',
				'hide_empty' => false,
			)
		);
		$this->assertSame( $tounds, $resolve->invoke( $this->intake, 0, $result['binding']['name'], 0 ) );
		$this->assertSame(
			$artists,
			wp_count_terms(
				array(
					'taxonomy'   => 'artist',
					'hide_empty' => false,
				)
			),
			'No second artist term is created.'
		);

		$this->make_staff();
		$intake                                    = new TestableEventSourceIntake();
		$qualification                             = $this->qualification( 'artist', true, 'https://tounds.com/' );
		$qualification['recommended_binding']      = $result['binding'];
		$qualification['suggested_artist_name']    = 'Tounds';
		$qualification['suggested_artist_term_id'] = $tounds;
		$intake->qualifications                    = array( $qualification, $qualification );
		$this->bind_approval_workflow();
		$submission = $intake->executeSubmit( array( 'url' => 'https://tounds.com/' ) );
		$this->assertTrue( $submission['auto_approved'] );
		$this->assertSame( $tounds, $this->flow_steps( $submission['flow_id'] )['upsert']['handler_configs']['upsert_event']['taxonomy_artist_selection'] );
	}

	public function test_artist_normalized_identity_is_reused_before_creation(): void {
		$tounds  = $this->create_term( 'artist', 'The Tounds!' );
		$resolve = new ReflectionMethod( ArtistUrlImportAbilities::class, 'resolveArtistTerm' );
		$this->assertSame( $tounds, $resolve->invoke( $this->intake, 0, 'TOUNDS', 0 ) );
		$result = $this->classification(
			array(
				array(
					'venue'     => 'Room A',
					'performer' => array( array( 'name' => 'Tounds' ) ),
				),
				array(
					'venue'  => 'Room B',
					'lineup' => array( 'TOUNDS' ),
				),
			),
			'https://tounds.com/'
		);
		$this->assertSame( $tounds, $result['binding']['term_id'] );
	}

	public function test_site_title_decorations_are_removed_without_performers(): void {
		foreach ( array( 'TOUNDS, a band', 'TOUNDS, band', 'TOUNDS | Official Site', 'TOUNDS - Home', 'TOUNDS — Official Website', 'TOUNDS, a band | Official Site' ) as $title ) {
			$result = $this->classification( $this->performerless_tour(), 'https://tounds.com/', '<title>' . $title . '</title>' );
			$this->assertSame( 'artist', $result['source_kind'], $title );
			$this->assertSame( 'TOUNDS', $result['binding']['name'], $title );
		}
	}

	public function test_conflicting_headliners_do_not_establish_artist_scope(): void {
		$result = $this->classification(
			array(
				array(
					'venue'   => 'Room A',
					'artists' => array( array( 'title' => 'Tounds' ) ),
				),
				array(
					'venue'   => 'Room B',
					'artists' => array( array( 'title' => 'Other Artist' ) ),
				),
			),
			'https://tounds.com/',
			'<title>TOUNDS, a band</title>'
		);
		$this->assertSame( 'unknown', $result['source_kind'] );
	}

	/** Tour widgets (e.g. Seated) list dates without per-event performers (#927). */
	private function performerless_tour(): array {
		return array(
			array( 'venue' => 'Room A' ),
			array( 'venue' => 'Room B' ),
			array( 'venue' => 'Room C' ),
		);
	}

	public function test_seated_titles_bind_existing_artist_instead_of_generic_page_title(): void {
		foreach ( array(
			'Moon Taxi' => 'Official Site',
			'The 502s'  => 'Official Website',
		) as $artist => $label ) {
			$term_id = $this->create_term( 'artist', $artist );
			$events  = array();
			foreach ( range( 1, 8 ) as $number ) {
				$events[] = array(
					'title' => $artist,
					'venue' => 'Room ' . $number,
				);
			}
			$result = $this->classification( $events, 'https://ridethemoontaxi.com/', '<title>' . $label . '</title>', 'seated' );
			$this->assertSame( 'artist', $result['source_kind'] );
			$this->assertSame( $artist, $result['binding']['name'] );
			$this->assertSame( $term_id, $result['binding']['term_id'] );
			$this->assertSame( 'high', $result['confidence'] );
		}
	}

	public function test_only_consistent_seated_titles_are_structured_artist_candidates(): void {
		$method = new ReflectionMethod( ArtistUrlImportAbilities::class, 'suggestArtist' );
		foreach ( array(
			array( 'seated', array_fill( 0, 3, array( 'title' => 'New Band' ) ), 'New Band', 'structured' ),
			array( 'json_ld', array_fill( 0, 3, array( 'title' => 'New Band' ) ), 'Fallback', 'page' ),
			array( 'seated', array( array( 'title' => 'New Band' ), array( 'title' => 'Other Show' ) ), 'Fallback', 'page' ),
			array( 'seated', array( array( 'title' => 'New Band' ), array() ), 'Fallback', 'page' ),
			array( 'seated', array(), 'Fallback', 'page' ),
		) as list( $format, $events, $name, $source ) ) {
			$result = $method->invoke(
				$this->intake,
				'https://source.test',
				array(
					'detected_format' => $format,
					'raw_events'      => $events,
					'page_html'       => '<title>Fallback</title>',
				)
			);
			$this->assertSame( $name, $result['name'] );
			$this->assertSame( $source, $result['source'] );
		}
	}

	public function test_generic_site_labels_are_rejected_case_insensitively(): void {
		$generic = new ReflectionMethod( ArtistUrlImportAbilities::class, 'isGenericSourceLabel' );
		$strip   = new ReflectionMethod( ArtistUrlImportAbilities::class, 'stripSiteTokens' );
		foreach ( array( 'Official Site', 'Official Website', 'Home', 'Tour', 'Tour Dates', 'Shows', 'Events', 'Live', 'Music' ) as $label ) {
			$this->assertTrue( $generic->invoke( $this->intake, strtoupper( $label ) ), $label );
			$this->assertSame( '', $strip->invoke( $this->intake, $label . ' | Home' ), $label );
			$this->assertSame( 'The Band', $strip->invoke( $this->intake, 'The Band | ' . $label ), $label );
			$result = $this->classification( $this->performerless_tour(), 'https://the-band.test', '<title>' . $label . '</title>' );
			$this->assertSame( $this->band_id, $result['binding']['term_id'], $label );
		}
	}

	public function test_matched_candidate_wins_over_unmatched_structured_or_page_candidate(): void {
		$method = new ReflectionMethod( ArtistUrlImportAbilities::class, 'suggestArtist' );
		foreach ( array( array(), array( 'performer' => 'Unrelated Performer' ) ) as $first ) {
			$result = $method->invoke(
				$this->intake,
				'https://source.test',
				array(
					'raw_first_event' => $first,
					'page_html'       => '<meta property="og:title" content="Unrelated Label"><title>The Band | Official Website</title>',
				)
			);
			$this->assertSame( 'The Band', $result['name'] );
			$this->assertSame( $this->band_id, $result['term_id'] );
			$this->assertSame( 'page', $result['source'] );
		}
	}

	public function test_performerless_tour_page_with_matched_artist_term_is_artist(): void {
		$result = $this->classification(
			$this->performerless_tour(),
			'https://www.the-band.test/tour',
			'<html><head><title>Tour &mdash; The Band</title></head></html>'
		);
		$this->assertSame( 'artist', $result['source_kind'] );
		$this->assertSame( 'high', $result['confidence'] );
		$this->assertSame( $this->band_id, $result['binding']['term_id'] );
		$this->assertSame( 'The Band', $result['binding']['name'] );
		$this->assertTrue( $result['scope_evidence']['bounded'] );
		$this->assertSame( 'site_artist_multiple_venues', $result['scope_evidence']['type'] );
		$this->assertSame( array(), $result['warnings'] );
	}

	public function test_performerless_tour_page_with_unmatched_page_title_is_medium_artist(): void {
		$result = $this->classification(
			$this->performerless_tour(),
			'https://nightmoves.test/tour',
			'<html><head><title>Night Moves | Tour</title></head></html>'
		);
		$this->assertSame( 'artist', $result['source_kind'] );
		$this->assertSame( 'medium', $result['confidence'] );
		$this->assertNull( $result['binding']['term_id'] );
		$this->assertSame( 'Night Moves', $result['binding']['name'] );
	}

	public function test_generic_tour_title_falls_through_to_matched_domain_name(): void {
		$result = $this->classification(
			$this->performerless_tour(),
			'https://www.the-band.test/tour',
			'<html><head><title>Tour Dates</title></head><body><h1>Upcoming Shows</h1></body></html>'
		);
		$this->assertSame( 'artist', $result['source_kind'] );
		$this->assertSame( $this->band_id, $result['binding']['term_id'] );
		$this->assertNotSame( 'Tour Dates', $result['binding']['name'] );
	}

	public function test_generic_tour_title_with_unmatched_domain_stays_unknown(): void {
		$result = $this->classification(
			$this->performerless_tour(),
			'https://www.somesite.test/tour',
			'<html><head><title>Tour Dates</title></head></html>'
		);
		$this->assertSame( 'unknown', $result['source_kind'] );
		$this->assertFalse( $result['scope_evidence']['bounded'] );
	}

	public function test_performerless_single_event_page_stays_unknown(): void {
		$result = $this->classification(
			array( array( 'venue' => 'Room A' ) ),
			'https://www.the-band.test/tour',
			'<html><head><title>The Band</title></head></html>'
		);
		$this->assertSame( 'unknown', $result['source_kind'] );
	}

	public function test_performerless_page_on_aggregator_host_stays_unknown(): void {
		$result = $this->classification(
			$this->performerless_tour(),
			'https://www.eventbrite.com/o/the-band/events',
			'<html><head><title>The Band</title></head></html>'
		);
		$this->assertSame( 'unknown', $result['source_kind'] );
	}

	public function test_shared_title_binds_existing_artist_without_site_metadata(): void {
		$term_id = $this->create_term( 'artist', 'Will Overman' );
		$events  = array();
		foreach ( array( 'Kings', '118 North', 'The Music Hall', 'The Cardinal Music Hall', 'The Listening Room', 'Another Room' ) as $venue ) {
			$events[] = array(
				'title' => 'Will Overman',
				'venue' => $venue,
			);
		}
		$result = $this->classification( $events, 'https://willovermanmusic.com' );
		$this->assertSame( 'artist', $result['source_kind'] );
		$this->assertSame(
			array(
				'taxonomy' => 'artist',
				'term_id'  => $term_id,
				'name'     => 'Will Overman',
			),
			$result['binding']
		);
		$this->assertSame( 'shared_title_multiple_venues', $result['scope_evidence']['type'] );
		$this->assertSame( $result['binding']['term_id'], $result['candidates'][0]['term_id'] );
		$this->assertSame( array(), $result['warnings'] );

		// One outlier is allowed, but a minority title cannot establish scope.
		$events[5]['title'] = 'Special Show';
		$this->assertSame( 'artist', $this->classification( $events, 'https://willovermanmusic.com' )['source_kind'] );
		$events[4]['title'] = 'Another Show';
		$this->assertSame( 'unknown', $this->classification( $events, 'https://willovermanmusic.com' )['source_kind'] );
	}

	public function test_shared_title_can_corroborate_site_candidate_without_term(): void {
		$result = $this->classification(
			array(
				array(
					'title' => 'Night Moves',
					'venue' => 'Room A',
				),
				array(
					'title' => 'Night Moves',
					'venue' => 'Room B',
				),
			),
			'https://night-moves.test'
		);
		$this->assertSame( 'artist', $result['source_kind'] );
		$this->assertSame( 'Night Moves', $result['binding']['name'] );
		$this->assertNull( $result['binding']['term_id'] );
	}

	public function test_performerless_venue_calendar_does_not_classify_as_artist(): void {
		$result = $this->classification(
			array(
				array(
					'title' => 'The Band',
					'venue' => 'The Room',
				),
				array(
					'title' => 'Other Artist',
					'venue' => 'The Room',
				),
				array(
					'title' => 'Third Artist',
					'venue' => 'The Room',
				),
			),
			'https://venue.test/calendar'
		);
		$this->assertSame( 'unknown', $result['source_kind'] );
	}

	public function test_unmatched_shared_title_does_not_establish_artist_identity(): void {
		$result = $this->classification(
			array(
				array(
					'title' => 'Special Show',
					'venue' => 'Room A',
				),
				array(
					'title' => 'Special Show',
					'venue' => 'Room B',
				),
			),
			'https://unrelated.test'
		);
		$this->assertSame( 'unknown', $result['source_kind'] );
	}

	/** Modeled on mosplaceradio.com/bandschedules (#1347). */
	private function mosplace_listing_events(): array {
		return array(
			array(
				'title' => 'Carl Chloros',
				'venue' => 'L Street Tavern',
			),
			array(
				'title' => 'Chad Lamarsh',
				'venue' => 'The Windham Restaurant',
			),
			array(
				'title' => 'Open Mic',
				'venue' => 'Far From The Tree',
			),
			array(
				'title' => 'Joe Buford',
				'venue' => 'Tour Golf & Grill',
			),
			array(
				'title' => 'Karaoke',
				'venue' => 'The Hong Kong',
			),
		);
	}

	public function test_performerless_multi_artist_listing_is_recommended_as_listing(): void {
		// A station's band schedule: every title a different act, every date a
		// different venue. Not an artist or venue; routed as a listing (#1515).
		$result = $this->classification(
			$this->mosplace_listing_events(),
			'https://mosplaceradio.com/bandschedules',
			'<html><head><title>Live Music &amp; Band Schedule | Merrimack Valley, Boston &amp; NH</title><meta property="og:site_name" content="Mo\'s Place Radio"></head></html>',
			'jsonld'
		);
		$this->assertSame( 'listing', $result['source_kind'] );
		$this->assertSame( 'medium', $result['confidence'] );
		$this->assertTrue( $result['scope_evidence']['bounded'] );
		$this->assertSame( 'multi_artist_listing', $result['scope_evidence']['type'] );
		$this->assertSame(
			array(
				'taxonomy' => '',
				'term_id'  => null,
				'name'     => "Mo's Place Radio",
			),
			$result['binding']
		);
		$this->assertStringContainsString( 'multi-artist listings', implode( ' ', $result['warnings'] ) );
	}

	public function test_listing_source_name_falls_back_to_host_without_site_branding(): void {
		$result = $this->classification(
			$this->mosplace_listing_events(),
			'https://www.mosplaceradio.com/bandschedules',
			'<html><head><title>Live Music &amp; Band Schedule</title></head></html>'
		);
		$this->assertSame( 'listing', $result['source_kind'] );
		$this->assertSame( 'Mosplaceradio', $result['binding']['name'] );
	}

	public function test_page_dominated_by_one_act_is_not_a_listing(): void {
		$events = array();
		foreach ( array( 'Room A', 'Room B', 'Room C', 'Room D' ) as $venue ) {
			$events[] = array(
				'title' => 'Will Overman',
				'venue' => $venue,
			);
		}
		$events[] = array(
			'title' => 'Special Show',
			'venue' => 'Room E',
		);
		$events[] = array(
			'title' => 'Another Show',
			'venue' => 'Room F',
		);
		$this->assertNotSame( 'listing', $this->classification( $events, 'https://unrelated-site.test' )['source_kind'] );
	}

	public function test_performerless_tour_with_venue_or_artist_titles_stays_artist(): void {
		// Tour widgets title dates with the venue or the artist; a couple of
		// specially named shows must not flip the page to a listing.
		$result = $this->classification(
			array(
				array(
					'title' => 'Room A',
					'venue' => 'Room A',
				),
				array(
					'title' => 'Night Moves at Room B',
					'venue' => 'Room B',
				),
				array(
					'title' => 'Album Release Party',
					'venue' => 'Room C',
				),
				array(
					'title' => 'Holiday Spectacular',
					'venue' => 'Room D',
				),
				array( 'venue' => 'Room E' ),
			),
			'https://nightmoves.test/tour',
			'<html><head><title>Night Moves | Tour</title></head></html>'
		);
		$this->assertSame( 'artist', $result['source_kind'] );
		$this->assertSame( 'Night Moves', $result['binding']['name'] );
		$this->assertSame( 'site_artist_multiple_venues', $result['scope_evidence']['type'] );
	}

	public function test_submission_rejects_ineligible_source_without_queueing(): void {
		$intake                   = new TestableEventSourceIntake();
		$intake->qualifications[] = $this->qualification( 'artist', false );
		$result                   = $intake->executeSubmit( array( 'url' => 'https://source.test/events' ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'source_not_admissible', $result->get_error_code() );
		$this->assertSame( array(), $this->submissions() );
	}

	public function test_operational_query_url_is_qualified_and_persisted_while_hash_uses_identity(): void {
		$intake                   = new TestableEventSourceIntake();
		$seen                     = '';
		$operational_url          = 'https://source.test/events?view=calendar&utm_source=email';
		$intake->qualifications[] = function ( string $url ) use ( &$seen, $operational_url ) {
			$seen = $url;
			return $this->qualification( 'artist', true, $operational_url );
		};

		$result = $intake->executeSubmit( array( 'url' => $operational_url . '#schedule' ) );

		$this->assertTrue( $result['success'] );
		$this->assertSame( $operational_url, $seen );
		$row = ArtistUrlSubmissionsTable::get( $result['submission_id'] );
		$this->assertSame( $operational_url, $row['url'] );
		$this->assertSame( $operational_url, $row['canonical_url'] );
		$this->assertSame(
			ArtistUrlSubmissionsTable::url_hash( 'https://source.test/events?view=calendar' ),
			$row['url_hash']
		);
	}

	public function test_staff_submission_is_approved_without_review(): void {
		$this->make_staff();
		$intake                   = new TestableEventSourceIntake();
		$intake->qualifications[] = $this->qualification( 'artist' );
		$intake->qualifications[] = $this->qualification( 'artist' );
		$this->bind_approval_workflow();

		$result = $intake->executeSubmit( array( 'url' => 'https://source.test/events' ) );

		$this->assertTrue( $result['success'] );
		$this->assertTrue( $result['auto_approved'] );
		$this->assertSame( ArtistUrlSubmissionsTable::STATUS_APPROVED, $result['status'] );
		$this->assertSame( array( $result['flow_id'] ), array_map( 'intval', array_column( $this->flows(), 'flow_id' ) ) );
		$this->assertSame( 1, $this->runs( $result['flow_id'] ) );
		$this->assertSame( $this->band_id, $this->flow_steps( $result['flow_id'] )['upsert']['handler_configs']['upsert_event']['taxonomy_artist_selection'] );
		$this->assertSame( 'Added. 3 shows are importing now, and new dates will be checked automatically.', $result['message'] );
	}

	public function test_claimed_source_auto_approval_message_describes_scheduled_checks(): void {
		$method = new ReflectionMethod( ArtistUrlImportAbilities::class, 'autoApprovedMessage' );

		$message = $method->invoke( $this->intake, $this->claimed_qualification( true, true ) );

		$this->assertSame( 'Added. New posts from this account will be checked for shows on schedule.', $message );
		$this->assertStringNotContainsString( 'importing now', $message );
	}

	public function test_administrator_submission_is_approved_without_review(): void {
		wp_set_current_user( $this->create_user( 'administrator' ) );
		$intake                   = new TestableEventSourceIntake();
		$intake->qualifications[] = $this->qualification( 'artist' );
		$intake->qualifications[] = $this->qualification( 'artist' );
		$this->bind_approval_workflow();

		$result = $intake->executeSubmit( array( 'url' => 'https://source.test/events' ) );

		$this->assertTrue( $result['auto_approved'] );
		$this->assertCount( 1, $this->flows() );
	}

	public function test_non_staff_submission_waits_for_review(): void {
		$intake                   = new TestableEventSourceIntake();
		$intake->qualifications[] = $this->qualification( 'artist' );
		$this->bind_approval_workflow();

		$result = $intake->executeSubmit( array( 'url' => 'https://source.test/events' ) );

		$this->assertSame( ArtistUrlSubmissionsTable::STATUS_PENDING_REVIEW, $result['status'] );
		$this->assertArrayNotHasKey( 'auto_approved', $result );
		$this->assertSame( array(), $this->flows() );
	}

	public function test_staff_submission_falls_back_to_review_when_approval_fails(): void {
		$this->make_staff();
		$intake                   = new TestableEventSourceIntake();
		$intake->qualifications[] = $this->qualification( 'artist' );
		$intake->qualifications[] = $this->qualification( 'artist', false );

		$result = $intake->executeSubmit( array( 'url' => 'https://source.test/events' ) );

		$this->assertSame( ArtistUrlSubmissionsTable::STATUS_PENDING_REVIEW, $result['status'] );
		$this->assertSame( 'source_no_longer_admissible', $result['auto_approve_error'] );
		$this->assertSame( ArtistUrlSubmissionsTable::STATUS_PENDING_REVIEW, ArtistUrlSubmissionsTable::get( $result['submission_id'] )['status'] );
	}

	public function test_approval_requalifies_and_blocks_stale_admission(): void {
		$id                         = $this->store_submission( $this->pending_submission( 'artist' ) );
		$intake                     = new TestableEventSourceIntake();
		$fresh                      = $this->qualification( 'artist', false );
		$fresh['existing_coverage'] = array(
			'covered' => true,
			'type'    => 'universal_scraper_flow',
		);
		$intake->qualifications[]   = $fresh;
		$result                     = $intake->executeApprove( array( 'submission_id' => $id ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'source_no_longer_admissible', $result->get_error_code() );
		$this->assert_submission_untouched( $id );
	}

	public function test_artist_approval_dispatches_only_after_fresh_admission(): void {
		$id                       = $this->store_submission( $this->pending_submission( 'artist' ) );
		$intake                   = new TestableEventSourceIntake();
		$operational_url          = 'https://source.test/events?view=calendar&utm_source=approval';
		$intake->qualifications[] = $this->qualification( 'artist', true, $operational_url );
		$this->bind_approval_workflow();

		$result = $intake->executeApprove( array( 'submission_id' => $id ) );

		$this->assertSame( 'artist', $result['source_kind'] );
		$this->assertSame( $this->band_id, $this->flow_steps( $result['flow_id'] )['upsert']['handler_configs']['upsert_event']['taxonomy_artist_selection'] );
		$this->assertSame( $operational_url, $this->flow_steps( $result['flow_id'] )['event_import']['handler_configs']['universal_web_scraper']['source_url'] );
	}

	public function test_unmatched_fresh_artist_rejects_unrelated_explicit_term_without_side_effects(): void {
		$row                          = $this->pending_submission( 'artist' );
		$row['entity_term_id']        = null;
		$row['entity_name']           = 'New Artist';
		$id                           = $this->store_submission( $row );
		$fresh                        = $this->qualification( 'artist', true );
		$fresh['recommended_binding'] = array(
			'taxonomy' => 'artist',
			'term_id'  => null,
			'name'     => 'New Artist',
		);
		$intake                       = new TestableEventSourceIntake();
		$intake->qualifications[]     = $fresh;

		$result = $intake->executeApprove(
			array(
				'submission_id'  => $id,
				'artist_term_id' => $this->band_id,
			)
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'artist_identity_changed', $result->get_error_code() );
		$this->assert_submission_untouched( $id );
	}

	public function test_artist_row_no_longer_recurring_eligible_is_rejected_without_writes(): void {
		$id                       = $this->store_submission( $this->pending_submission( 'artist' ) );
		$intake                   = new TestableEventSourceIntake();
		$intake->qualifications[] = $this->qualification( 'artist', false );

		$result = $intake->executeApprove(
			array(
				'submission_id'  => $id,
				'artist_term_id' => $this->band_id,
			)
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'source_no_longer_admissible', $result->get_error_code() );
		$this->assertSame( 409, $result->get_error_data()['status'] );
		$this->assert_submission_untouched( $id );
	}

	public function test_venue_approval_validates_pipeline_and_dispatches_owner(): void {
		$this->make_staff();
		$this->bind_approval_workflow();
		$pipeline_id = $this->event_pipeline( 'Display Name Is Not Identity' );
		$this->city_flow( $pipeline_id, (string) $this->location_id );
		$id = $this->store_submission( $this->pending_submission( 'venue' ) );

		$result = $this->intake_with( $this->qualification( 'venue', true ) )->executeApprove(
			array(
				'submission_id' => $id,
				'pipeline_id'   => $pipeline_id,
			)
		);

		$this->assertIsArray( $result );
		$this->assertSame( 'venue', $result['source_kind'] );
		$this->assertSame( $this->venue_id, $result['venue_term_id'] );
		$this->assertSame( $pipeline_id, (int) ( new Flows() )->get_flow( $result['flow_id'] )['pipeline_id'] );
		$this->assertSame( (string) $this->location_id, (string) $this->flow_steps( $result['flow_id'] )['upsert']['handler_configs']['upsert_event']['taxonomy_location_selection'] );
		$this->assertSame( 1, $this->runs( $result['flow_id'] ) );
		$this->assertSame( ArtistUrlSubmissionsTable::STATUS_APPROVED, ArtistUrlSubmissionsTable::get( $id )['status'] );
	}


	public function test_arbitrary_or_ambiguous_pipeline_is_rejected(): void {
		$result = ( new VenueAddAbilities() )->validateCityPipeline( $this->create_pipeline( 'Artist Tour Import' ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'invalid_city_pipeline', $result->get_error_code() );
	}


	public function test_mixed_import_and_located_upsert_flows_do_not_form_a_city_pipeline(): void {
		$pipeline_id = $this->create_pipeline( 'Mixed Events' );
		$this->create_flow( $pipeline_id, array( 'import' => $this->import_step() ) );
		$this->create_flow( $pipeline_id, array( 'upsert' => $this->upsert_step( (string) $this->location_id ) ) );

		$result = ( new VenueAddAbilities() )->validateCityPipeline( $pipeline_id );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'invalid_city_pipeline', $result->get_error_code() );
	}


	public function test_city_pipeline_location_comes_from_bound_term_not_name(): void {
		$pipeline_id = $this->create_pipeline( 'Display Name Is Not Identity' );
		$this->city_flow( $pipeline_id, (string) $this->location_id );

		$result = ( new VenueAddAbilities() )->validateCityPipeline( $pipeline_id );

		$this->assertSame( $this->location_id, $result['location_term_id'] );
		$this->assertSame( 'Charleston', $result['location']->name );
	}


	public function test_city_pipeline_normalizes_mixed_location_representations(): void {
		$phoenix     = $this->create_term( 'location', 'Phoenix' );
		$pipeline_id = $this->create_pipeline( 'Phoenix Events' );
		foreach ( array( $phoenix, (string) $phoenix, 'Phoenix' ) as $value ) {
			$this->city_flow( $pipeline_id, $value );
		}

		$result = ( new VenueAddAbilities() )->validateCityPipeline( $pipeline_id );

		$this->assertSame( $phoenix, $result['location_term_id'] );
		$this->assertSame( 'Phoenix', $result['location']->name );
	}


	public function test_city_pipeline_rejects_conflicting_canonical_locations(): void {
		$this->create_term( 'location', 'Phoenix' );
		$tucson      = $this->create_term( 'location', 'Tucson' );
		$pipeline_id = $this->create_pipeline( 'Arizona Events' );
		foreach ( array( 'Phoenix', $tucson ) as $value ) {
			$this->city_flow( $pipeline_id, $value );
		}

		$result = ( new VenueAddAbilities() )->validateCityPipeline( $pipeline_id );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'invalid_city_pipeline', $result->get_error_code() );
	}


	public function test_canonical_dedup_reads_legacy_tracking_variants(): void {
		$id    = $this->store_submission(
			array(
				'url'      => 'https://venue.test/events/?utm_source=email',
				'url_hash' => hash( 'sha256', 'legacy-value' ),
				'status'   => ArtistUrlSubmissionsTable::STATUS_PENDING_REVIEW,
			)
		);
		$found = ArtistUrlSubmissionsTable::find_tracked_by_url( 'https://venue.test/events#calendar' );

		$this->assertSame( $id, (int) $found['id'] );
		$this->assertSame(
			'https://venue.test/events',
			ArtistUrlSubmissionsTable::normalize_url( 'https://venue.test:443/events/?utm_medium=social#calendar' )
		);
	}

	public function test_only_generic_ability_schemas_register(): void {
		$qualify = wp_get_ability( 'extrachill/qualify-event-source' )->get_output_schema();
		$approve = wp_get_ability( 'extrachill-events/approve-event-source-submission' );
		$submit  = wp_get_ability( 'extrachill-events/submit-event-source' )->get_output_schema();
		$timeout = wp_get_ability( 'extrachill-events/record-event-source-preview-timeout' );
		$input   = array(
			'url'         => 'https://source.test/calendar',
			'duration_ms' => 60005,
		);
		$this->assertTrue( $timeout->get_meta_item( 'show_in_rest' ) );
		$this->assertTrue( $timeout->check_permissions( $input ) );
		wp_set_current_user( 0 );
		$this->assertFalse( $timeout->check_permissions( $input ) );
		$this->assertArrayHasKey( 'recurring_eligible', $qualify['properties'] );
		$this->assertCount( 3, $approve->get_output_schema()['oneOf'] );
		$this->assertContains( 'listing', $approve->get_input_schema()['properties']['source_kind']['enum'] );
		$this->assertContains( 'listing', $qualify['properties']['source_kind']['enum'] );
		$this->assertContains( 'listing', $submit['properties']['source_kind']['enum'] );
		$listing_branch = $approve->get_output_schema()['oneOf'][2];
		$this->assertSame( array( 'listing', 'promoter' ), $listing_branch['properties']['source_kind']['enum'] );
		$this->assertSame( array( 'success', 'pipeline_id', 'flow_id', 'source_kind' ), $listing_branch['required'] );
		foreach ( wp_get_abilities() as $ability ) {
			$this->assertStringNotContainsString( 'artist-url', $ability->get_name() );
		}
	}


	public function test_venue_qualifier_discovers_canonical_navigation_candidate(): void {
		$qualifier  = new VenueQualificationAbilities();
		$method     = new ReflectionMethod( VenueQualificationAbilities::class, 'buildCandidateUrls' );
		$candidates = $method->invoke( $qualifier, 'https://venue.test', 'https://venue.test', '<nav><a href="/calendar">Upcoming shows</a></nav>' );
		$this->assertContains( 'https://venue.test/calendar', array_column( $candidates, 'url' ) );
	}

	/** Store one flow scraping a URL. */
	private function scraper_flow( string $url ): int {
		return $this->create_flow(
			$this->create_pipeline( 'Existing Import' ),
			array(
				'import' => array(
					'handler'        => 'universal_web_scraper',
					'handler_config' => array( 'source_url' => $url ),
				),
			)
		);
	}


	public function test_artist_host_coverage_ignores_scheme_www_and_path_and_submit_rejects(): void {
		$flow_id = $this->scraper_flow( 'https://www.easyhoneymusic.com/tour/' );
		$runner  = new VenueExpansionRunner();
		$url     = 'http://easyhoneymusic.com';
		$this->assertNull( $runner->lookupExistingFlow( $url ) );
		$flow = $runner->lookupExistingFlow( $url, true );
		$this->assertSame( $flow_id, $flow['flow_id'] );
		$this->assertSame( 'Flow', $flow['flow_name'] );
		$this->assertNull( $runner->lookupExistingFlow( 'https://other.easyhoneymusic.com', true ) );

		$intake                     = new TestableEventSourceIntake();
		$fresh                      = $this->qualification( 'artist', false, $url );
		$fresh['existing_coverage'] = array_merge(
			array(
				'covered' => true,
				'type'    => 'universal_scraper_flow',
			),
			$flow
		);
		$intake->qualifications     = array( $fresh );
		$result                     = $intake->executeSubmit( array( 'url' => $url ) );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'source_already_covered', $result->get_error_code() );
		$this->assertSame( array(), $this->submissions() );
	}

	public function test_shared_hosts_keep_exact_url_matching_even_for_artists(): void {
		foreach ( array( 'artist.bandcamp.com', 'linktr.ee', 'www.ticketmaster.com', 'eventbrite.com', 'dice.fm', 'axs.com' ) as $host ) {
			$url     = 'https://' . $host . '/artist-one';
			$flow_id = $this->scraper_flow( $url );
			$runner  = new VenueExpansionRunner();
			$this->assertNull( $runner->lookupExistingFlow( 'https://' . $host . '/artist-two', true ), $host );
			$this->assertSame( $flow_id, $runner->lookupExistingFlow( $url, true )['flow_id'], $host );
		}
	}

	public function test_existing_coverage_uses_venue_expansion_flow_lookup(): void {
		$runner = new VenueExpansionRunner(
			null,
			null,
			static fn() => array(
				'flow_id'   => 99,
				'flow_name' => 'Existing',
			)
		);
		$this->assertSame( 99, $runner->lookupExistingFlow( 'https://venue.test/calendar' )['flow_id'] );
	}

	public function test_page_html_reuses_the_page_qualification_already_fetched(): void {
		$method = new ReflectionMethod( ArtistUrlImportAbilities::class, 'fetchPageHtml' );
		$page   = array(
			'url'         => 'https://venue.test',
			'final_url'   => 'https://www.venue.test/',
			'http_status' => 200,
			'html'        => '<title>The Room</title>',
		);

		$this->assertSame( '<title>The Room</title>', $method->invoke( $this->intake, 'https://venue.test', $page ) );
		$this->assertSame( '<title>The Room</title>', $method->invoke( $this->intake, 'https://www.venue.test/', $page ) );

		$this->assertSame( array(), $this->requests, 'The page is never fetched again.' );

		$page['http_status'] = 404;
		$this->assertSame( '', $method->invoke( $this->intake, 'https://venue.test', $page ) );
	}

	/**
	 * Answer Data Machine Events' scraper ability, which fetches and may call AI: only the
	 * submitted URL yields events, three complete ones. Returns every input it receives.
	 */
	private function stub_scraper(): ArrayObject {
		$events = array(
			array(
				'title'     => 'The Band at The Room',
				'startDate' => '2030-01-01',
				'startTime' => '20:00',
				'venue'     => 'The Room',
				'ticketUrl' => 'https://tix.test/1',
				'performer' => 'The Band',
			),
			array(
				'title'     => 'The Band at The Hall',
				'startDate' => '2030-01-02',
				'startTime' => '20:00',
				'venue'     => 'The Hall',
				'ticketUrl' => 'https://tix.test/2',
				'performer' => 'The Band',
			),
			array(
				'title'     => 'The Band at The Barn',
				'startDate' => '2030-01-03',
				'startTime' => '20:00',
				'venue'     => 'The Barn',
				'ticketUrl' => 'https://tix.test/3',
				'performer' => 'The Band',
			),
		);
		$this->detach_scraper();
		return $this->record_ability(
			self::SCRAPER,
			static function ( array $input ) use ( $events ) {
				if ( 'https://source.test/events' !== $input['target_url'] ) {
					return new WP_Error( 'scraper_failed', 'Scraper returned no results.' );
				}
				$packets = array();
				foreach ( $events as $event ) {
					$packets[] = array(
						'type'      => 'event_import',
						'timestamp' => 0,
						'data'      => array( 'body' => wp_json_encode( array( 'event' => $event ) ) ),
						'metadata'  => array(
							'source_type'       => 'universal_web_scraper',
							'extraction_method' => 'jsonld',
						),
					);
				}
				$result = array(
					'success'         => true,
					'status'          => 'ok',
					'target_url'      => $input['target_url'],
					'event_data'      => array(
						'title'       => $events[0]['title'],
						'items'       => $events,
						'event_count' => 3,
					),
					'extraction_info' => array(
						'source_type'               => 'universal_web_scraper',
						'extraction_method'         => 'jsonld',
						'payload_type'              => 'event',
						'event_count'               => 3,
						'extracted_packet_count'    => 3,
						'unique_source_event_count' => 3,
					),
				);
				if ( 'raw' === ( $input['output_mode'] ?? '' ) ) {
					$result += array(
						'output_mode'          => 'raw',
						'raw_events'           => $events,
						'packets'              => $packets,
						'packet_count'         => 3,
						'omitted_packet_count' => 0,
					);
				}
				return $result;
			}
		);
	}

	/**
	 * Unregister the scraper ability; tear_down() puts the original back.
	 *
	 * Tests replace the whole ability because the Data Machine Events the sandbox mounts (0.78.0) predates the raw output mode.
	 */
	private function detach_scraper(): void {
		$this->scraper = wp_unregister_ability( self::SCRAPER );
	}

	public function test_qualification_scrapes_each_submitted_url_once_and_probe_reuses_it(): void {
		$scraper     = $this->stub_scraper();
		$this->pages = array( 'https://source.test/events' => '<html><head><title>The Band</title></head><body>Tour</body></html>' );

		$result = $this->intake->executeQualifyEventSource( array( 'url' => 'https://source.test/events' ) );

		$this->assertIsArray( $result );
		$this->assertCount( 1, $scraper, 'The submitted URL must be scraped exactly once.' );
		$this->assertSame( 'raw', $scraper[0]['output_mode'] );
		$this->assertSame( array( 'https://source.test/events' ), $this->requests, 'The page fetched by qualification is reused.' );

		$this->assertTrue( $result['qualified'] );
		$this->assertSame( 3, $result['events_found'] );
		$this->assertSame( 'jsonld', $result['detected_format'] );
		$this->assertSame( 'jsonld', $result['extraction_method'] );
		$this->assertSame( 'universal_web_scraper', $result['source_metadata']['source_type'] );
		$this->assertCount( 3, $result['events_preview'] );
		$this->assertSame(
			array(
				'title'     => 'The Band at The Room',
				'startDate' => '2030-01-01',
				'startTime' => '20:00',
				'venue'     => 'The Room',
				'ticketUrl' => 'https://tix.test/1',
			),
			$result['events_preview'][0]
		);
		$this->assertSame( 'artist', $result['source_kind'] );
		$this->assertSame( 'The Band', $result['recommended_binding']['name'] );
		$this->assertArrayNotHasKey( 'scrape', $result );
		$this->assertArrayNotHasKey( 'page', $result );
		$this->assertStringNotContainsString( '"_scrape"', (string) wp_json_encode( $result ) );
	}

	public function test_qualification_scrape_pass_through_stays_out_of_fingerprint_and_public_output(): void {
		$scraper     = $this->stub_scraper();
		$this->pages = array( 'https://source.test/events' => '<html><body>Tour</body></html>' );
		$qualifier   = new VenueQualificationAbilities();
		$input       = array(
			'url'             => 'https://source.test/events',
			'persist_verdict' => false,
		);

		$internal = $qualifier->qualifyWithPage( $input );
		$public   = $qualifier->executeQualifyVenue( $input );

		$this->assertSame( 'https://source.test/events', $internal['scrape']['url'] );
		$this->assertCount( 3, $internal['scrape']['raw_events'] );
		$this->assertSame( 'jsonld', $internal['scrape']['source_metadata']['extraction_method'] );

		// The fingerprint is the persisted verdict payload: it keeps its shape.
		foreach ( array( $internal, $public ) as $result ) {
			foreach ( $result['fingerprint']['extractor_attempts'] as $attempt ) {
				$this->assertArrayNotHasKey( '_scrape', $attempt );
				$this->assertArrayNotHasKey( '_diagnostic_identifiers', $attempt );
			}
			$this->assertSame( 3, $result['event_count'] );
		}
		$this->assertArrayNotHasKey( 'scrape', $public );
		$this->assertArrayNotHasKey( 'page', $public );
		$this->assertCount( 2, $scraper );
	}

	public function test_probe_is_empty_when_qualification_did_not_scrape_the_events_url(): void {
		$scraper = $this->stub_scraper();
		$method  = new ReflectionMethod( ArtistUrlImportAbilities::class, 'probeUrl' );
		$scrape  = array(
			'url'             => 'https://source.test/other',
			'raw_events'      => array( array( 'title' => 'Elsewhere' ) ),
			'source_metadata' => array( 'extraction_method' => 'jsonld' ),
		);

		$mismatched = $method->invoke( $this->intake, 'https://source.test/events', array(), $scrape );
		$missing    = $method->invoke( $this->intake, 'https://source.test/events', array(), array() );

		foreach ( array( $mismatched, $missing ) as $probe ) {
			$this->assertSame( 0, $probe['events_found'] );
			$this->assertSame( '', $probe['detected_format'] );
			$this->assertSame( array(), $probe['raw_events'] );
		}
		$this->assertCount( 0, $scraper, 'The probe never scrapes on its own.' );
	}

	public function test_probe_reports_unavailable_scraper(): void {
		$this->setExpectedIncorrectUsage( 'WP_Abilities_Registry::get_registered' );
		$method = new ReflectionMethod( ArtistUrlImportAbilities::class, 'probeUrl' );
		$this->detach_scraper();

		$probe = $method->invoke( $this->intake, 'https://source.test/events', array(), array() );

		$this->assertInstanceOf( WP_Error::class, $probe );
		$this->assertSame( 'scraper_unavailable', $probe->get_error_code() );
	}


	// ── Listings sources (#1515) ───────────────────────────────────────────

	private function listing_qualification( bool $eligible = true, array $coverage = array(
		'covered' => false,
		'type'    => 'none',
	), string $url = self::LISTING_URL ): array {
		return array(
			'success'              => true,
			'qualified'            => true,
			'canonical_events_url' => $url,
			'source_identity_url'  => ArtistUrlSubmissionsTable::normalize_url( $url ),
			'verdict'              => 'qualified_structured',
			'events_found'         => 258,
			'events_preview'       => array(),
			'extraction_method'    => 'jsonld',
			'source_kind'          => 'listing',
			'recommended_binding'  => array(
				'taxonomy' => '',
				'term_id'  => null,
				'name'     => "Mo's Place Radio",
			),
			'existing_coverage'    => $coverage,
			'warnings'             => array(),
			'recurring_eligible'   => $eligible,
		);
	}

	private function pending_listing_submission( string $url = self::LISTING_URL, string $stored_kind = 'unknown' ): array {
		return array(
			'user_id'            => $this->user_id,
			'url'                => $url,
			'url_hash'           => ArtistUrlSubmissionsTable::url_hash( $url ),
			'canonical_url'      => $url,
			'source_kind'        => $stored_kind,
			'entity_taxonomy'    => '',
			'entity_term_id'     => null,
			'entity_name'        => '',
			'status'             => ArtistUrlSubmissionsTable::STATUS_PENDING_REVIEW,
			'events_found_count' => 258,
		);
	}

	/** Store a hand-built flow importing one listings page. */
	private function existing_listing_flow( int $pipeline_id, string $source_url ): int {
		return $this->create_flow(
			$pipeline_id,
			array(
				'import' => array(
					'step_type'       => 'event_import',
					'handler_configs' => array( 'universal_web_scraper' => array( 'source_url' => $source_url ) ),
				),
				'ai'     => array(
					'step_type'    => 'ai',
					'prompt_queue' => array(),
				),
				'upsert' => array(
					'step_type'       => 'upsert',
					'handler_configs' => array( 'upsert_event' => array( 'post_author' => 32 ) ),
				),
			)
		);
	}

	public function test_listing_approval_creates_shared_pipeline_and_configured_flow(): void {
		$this->bind_approval_workflow();
		$id = $this->store_submission( $this->pending_listing_submission() );
		wp_set_current_user( $this->create_user( 'administrator' ) );

		$result = $this->intake_with( $this->listing_qualification() )->executeApprove(
			array(
				'submission_id' => $id,
				'source_kind'   => 'listing',
			)
		);

		$this->assertIsArray( $result );
		$pipelines = $this->pipelines();
		$this->assertCount( 1, $pipelines );
		$pipeline_id = (int) array_key_first( $pipelines );
		$flow_id     = (int) $this->flows()[0]['flow_id'];
		$this->assertSame(
			array(
				'success'              => true,
				'pipeline_id'          => $pipeline_id,
				'flow_id'              => $flow_id,
				'source_kind'          => 'listing',
				'linked_existing_flow' => false,
			),
			$result
		);

		// Pipeline: created once by its stable name with the three-step scaffold.
		$this->assertSame( 'Regional Listings Import', $pipelines[ $pipeline_id ]['pipeline_name'] );
		$this->assertSame( array( 'event_import', 'ai', 'upsert' ), array_values( array_column( $pipelines[ $pipeline_id ]['pipeline_config'], 'step_type' ) ) );

		// Pipeline AI system prompt: region-neutral and set once on creation.
		$this->assertSame(
			"You process events from regional listings sources for the Extra Chill Events feed. A listings source is a curated gig list (a radio station's band schedule, a regional calendar) covering many venues across many towns, so each event can be at any venue in the region the source covers. No venue or city is pre-selected: identify the venue, city/location, performing artist(s), and festival (if any) for each event from the event data. Keep venue and city spelling exactly as extracted. Skip WordPress categories and post tags entirely.\n\nTitles: write the title as a reader would want to see it on a calendar, led by the performing act(s). Fold in support acts when the source gives them.",
			$this->system_prompt( $pipeline_id )
		);

		// Flow: scraper → AI → upsert with nothing pinned, daily by default.
		$this->assertCount( 1, $this->flows() );
		$flow = ( new Flows() )->get_flow( $flow_id );
		$this->assertSame( $pipeline_id, (int) $flow['pipeline_id'] );
		$this->assertSame( "Mo's Place Radio — Listings", $flow['flow_name'] );
		$this->assertSame( 'daily', $flow['scheduling_config']['interval'] );
		$steps = $this->flow_steps( $flow_id );
		$this->assertSame( array( 'universal_web_scraper' ), $steps['event_import']['handler_slugs'] );
		$this->assertSame( self::LISTING_URL, $steps['event_import']['handler_configs']['universal_web_scraper']['source_url'] );
		$this->assertSame( '', $steps['event_import']['handler_configs']['universal_web_scraper']['search'] ?? '' );
		$this->assertSame( '', $steps['event_import']['handler_configs']['universal_web_scraper']['exclude_keywords'] ?? '' );
		$this->assertSame( array( 'upsert_event' ), $steps['upsert']['handler_slugs'] );
		$expected = array(
			'post_status'                 => 'publish',
			'include_images'              => false,
			'post_author'                 => 32,
			'taxonomy_location_selection' => 'ai_decides',
			'taxonomy_artist_selection'   => 'ai_decides',
			'taxonomy_festival_selection' => 'ai_decides',
			'taxonomy_genre_selection'    => 'skip',
			'taxonomy_promoter_selection' => 'skip',
		);
		foreach ( $expected as $key => $value ) {
			$this->assertSame( $value, $steps['upsert']['handler_configs']['upsert_event'][ $key ], $key );
		}
		$message = $steps['ai']['prompt_queue'][0]['prompt'];
		$this->assertStringContainsString( "Mo's Place Radio", $message );
		foreach ( array( 'venue', 'city', 'artist', 'festival' ) as $part ) {
			$this->assertStringContainsString( $part, $message );
		}

		// Submission row: approved and linked.
		$row = ArtistUrlSubmissionsTable::get( $id );
		$this->assertSame( ArtistUrlSubmissionsTable::STATUS_APPROVED, $row['status'] );
		$this->assertSame( $pipeline_id, (int) $row['pipeline_id'] );
		$this->assertSame( $flow_id, (int) $row['flow_id'] );
		$this->assertSame( 'listing', $row['source_kind'] );
		$this->assertSame( "Mo's Place Radio", $row['entity_name'] );
		$this->assertSame( '', $row['entity_taxonomy'] );
		$this->assertNull( $row['entity_term_id'] );

		// First scrape and submitter notification, like the other kinds.
		$this->assertSame( 1, $this->runs( $flow_id ) );
		$notices = $this->notifications( $this->user_id );
		$this->assertCount( 1, $notices );
		$this->assertSame( 'event_source_approved', $notices[0]['type'] );
		$this->assertSame( "submission:$id:event_source_approved", $notices[0]['idempotency_key'] );
		$this->assertStringContainsString( "Mo's Place Radio", $notices[0]['title'] );
	}


	public function test_second_listing_reuses_the_shared_pipeline(): void {
		$other_url                             = 'https://regional-calendar.test/gigs';
		$first_id                              = $this->store_submission( $this->pending_listing_submission() );
		$second_id                             = $this->store_submission( $this->pending_listing_submission( $other_url, 'listing' ) );
		$second                                = $this->listing_qualification(
			true,
			array(
				'covered' => false,
				'type'    => 'none',
			),
			$other_url
		);
		$second['recommended_binding']['name'] = 'Regional Calendar';
		$intake                                = $this->intake_with( $this->listing_qualification(), $second );
		$this->bind_approval_workflow();

		$first     = $intake->executeApprove(
			array(
				'submission_id' => $first_id,
				'source_kind'   => 'listing',
			)
		);
		$pipelines = $this->pipelines();
		$result    = $intake->executeApprove(
			array(
				'submission_id'     => $second_id,
				'schedule_interval' => 'weekly',
			)
		);

		$this->assertSame( array( $first['pipeline_id'] ), array_keys( $pipelines ) );
		$this->assertSame( $pipelines, $this->pipelines() );
		$this->assertSame( $first['pipeline_id'], $result['pipeline_id'] );
		$this->assertNotSame( $first['flow_id'], $result['flow_id'] );
		$this->assertFalse( $result['linked_existing_flow'] );
		$this->assertCount( 2, $this->flows() );
		$flow = ( new Flows() )->get_flow( $result['flow_id'] );
		$this->assertSame( $first['pipeline_id'], (int) $flow['pipeline_id'] );
		$this->assertSame( 'Regional Calendar — Listings', $flow['flow_name'] );
		$this->assertSame( 'weekly', $flow['scheduling_config']['interval'] );
		$this->assertSame( $other_url, $this->flow_steps( $result['flow_id'] )['event_import']['handler_configs']['universal_web_scraper']['source_url'] );
		$this->assertSame( $result['flow_id'], (int) ArtistUrlSubmissionsTable::get( $second_id )['flow_id'] );
	}


	public function test_listing_with_existing_flow_links_it_without_creating_another(): void {
		// Modeled on submission #21 against a hand-built flow on the shared pipeline.
		$this->bind_approval_workflow();
		$pipeline_id = $this->create_pipeline( 'Regional Listings Import' );
		$flow_id     = $this->existing_listing_flow( $pipeline_id, 'https://mosplaceradio.com/bandschedules/' );
		$flows       = $this->flows();
		$id          = $this->store_submission( $this->pending_listing_submission() );
		wp_set_current_user( $this->create_user( 'administrator' ) );
		$intake = $this->intake_with(
			$this->listing_qualification(
				false,
				array(
					'covered'   => true,
					'type'      => 'universal_scraper_flow',
					'flow_id'   => $flow_id,
					'flow_name' => "Mo's Place Radio — Band Schedules",
				)
			)
		);

		$result = $intake->executeApprove(
			array(
				'submission_id' => $id,
				'source_kind'   => 'listing',
			)
		);

		$this->assertSame(
			array(
				'success'              => true,
				'pipeline_id'          => $pipeline_id,
				'flow_id'              => $flow_id,
				'source_kind'          => 'listing',
				'linked_existing_flow' => true,
			),
			$result
		);
		$this->assertCount( 1, $this->pipelines() );
		$this->assertSame( $flows, $this->flows(), 'The hand-built flow keeps its own configuration.' );
		$this->assertSame( 0, $this->runs( $flow_id ), 'The linked flow is already scheduled.' );
		$row = ArtistUrlSubmissionsTable::get( $id );
		$this->assertSame( ArtistUrlSubmissionsTable::STATUS_APPROVED, $row['status'] );
		$this->assertSame( $pipeline_id, (int) $row['pipeline_id'] );
		$this->assertSame( $flow_id, (int) $row['flow_id'] );
		$this->assertSame( 'listing', $row['source_kind'] );
		$this->assertCount( 1, $this->notifications( $this->user_id ) );
	}


	public function test_listing_covered_by_a_flow_outside_the_listings_pipeline_is_rejected(): void {
		$this->bind_approval_workflow();
		$this->existing_listing_flow( $this->create_pipeline( 'Regional Listings Import' ), 'https://elsewhere.test/gigs' );
		$flows  = $this->flows();
		$id     = $this->store_submission( $this->pending_listing_submission() );
		$intake = $this->intake_with(
			$this->listing_qualification(
				false,
				array(
					'covered' => true,
					'type'    => 'universal_scraper_flow',
					'flow_id' => 55,
				)
			)
		);

		$result = $intake->executeApprove(
			array(
				'submission_id' => $id,
				'source_kind'   => 'listing',
			)
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'source_already_covered', $result->get_error_code() );
		$this->assertSame( $flows, $this->flows() );
		$this->assertSame( $this->stored[ $id ], ArtistUrlSubmissionsTable::get( $id ) );
	}


	public function test_coverage_never_relaxes_admission_for_artist_or_platform_coverage(): void {
		$id                       = $this->store_submission( $this->pending_listing_submission() );
		$intake                   = new TestableEventSourceIntake();
		$intake->qualifications[] = $this->listing_qualification(
			false,
			array(
				'covered' => true,
				'type'    => 'platform_pipeline',
			)
		);

		$result = $intake->executeApprove(
			array(
				'submission_id' => $id,
				'source_kind'   => 'listing',
			)
		);

		$this->assertSame( 'source_no_longer_admissible', $result->get_error_code() );
		$this->assert_submission_untouched( $id );
	}

	public function test_listing_approval_requires_fresh_listing_classification(): void {
		$id                       = $this->store_submission( $this->pending_submission( 'artist' ) );
		$intake                   = new TestableEventSourceIntake();
		$intake->qualifications[] = $this->qualification( 'artist' );

		$result = $intake->executeApprove(
			array(
				'submission_id' => $id,
				'source_kind'   => 'listing',
			)
		);

		$this->assertSame( 'source_kind_changed', $result->get_error_code() );
		$this->assert_submission_untouched( $id );
	}

	public function test_unknown_source_kind_still_requires_explicit_choice(): void {
		$id                       = $this->store_submission( $this->pending_listing_submission() );
		$intake                   = new TestableEventSourceIntake();
		$intake->qualifications[] = $this->listing_qualification();

		$result = $intake->executeApprove( array( 'submission_id' => $id ) );

		$this->assertSame( 'explicit_source_kind_required', $result->get_error_code() );
		$this->assert_submission_untouched( $id );
	}

	public function test_staff_listing_submission_is_approved_without_review(): void {
		$this->make_staff();
		$this->bind_approval_workflow();

		$result = $this->intake_with( $this->listing_qualification(), $this->listing_qualification() )->executeSubmit( array( 'url' => self::LISTING_URL ) );

		$this->assertTrue( $result['auto_approved'] );
		$this->assertSame( 'listing', $result['source_kind'] );
		$this->assertSame( array( $result['pipeline_id'] ), array_map( 'intval', array_keys( $this->pipelines() ) ) );
		$this->assertSame( 'listing', ArtistUrlSubmissionsTable::get( $result['submission_id'] )['source_kind'] );
		$this->assertSame( "Mo's Place Radio — Listings", $this->flows()[0]['flow_name'] );
	}


	public function test_artist_web_flow_keeps_message_without_updating_shared_pipeline(): void {
		$this->bind_approval_workflow();
		$this->event_pipeline( 'Artist Tour Import Archive', 'Another pipeline.' );
		$pipeline_id = $this->event_pipeline( 'Artist Tour Import', 'Written by an operator.' );
		$pipelines   = $this->pipelines();
		$id          = $this->store_submission( $this->pending_submission( 'artist' ) );

		$result = $this->intake_with( $this->qualification( 'artist' ) )->executeApprove( array( 'submission_id' => $id ) );

		$this->assertIsArray( $result );
		$this->assertSame( 'artist', $result['source_kind'] );
		$this->assertSame( $pipeline_id, $result['pipeline_id'] );
		$this->assertSame( $pipelines, $this->pipelines() );
		$message = $this->flow_steps( $result['flow_id'] )['ai']['prompt_queue'][0]['prompt'];
		$this->assertStringContainsString( 'The artist is already known and pre-selected.', $message );
		$this->assertStringContainsString( 'tour page.', $message );
	}


	public function test_artist_approval_creates_shared_pipeline_and_configured_flow(): void {
		update_option( 'blogname', 'Events Test' );
		$this->bind_approval_workflow();
		$id = $this->store_submission( $this->pending_submission( 'artist' ) );

		$result = $this->intake_with( $this->qualification( 'artist' ) )->executeApprove(
			array(
				'submission_id'     => $id,
				'schedule_interval' => 'weekly',
			)
		);

		$this->assertIsArray( $result );
		$this->assertSame( 'artist', $result['source_kind'] );
		$pipelines = $this->pipelines();
		$this->assertSame( array( $result['pipeline_id'] ), array_map( 'intval', array_keys( $pipelines ) ) );
		$this->assertSame( 'Artist Tour Import', $pipelines[ $result['pipeline_id'] ]['pipeline_name'] );
		$this->assertStringContainsString( 'tour/events pages for the Events Test events feed', (string) $this->system_prompt( $result['pipeline_id'] ) );
		$this->assertCount( 1, $this->flows() );
		$flow = ( new Flows() )->get_flow( $result['flow_id'] );
		$this->assertSame( 'The Band — Tour URL', $flow['flow_name'] );
		$this->assertSame( 'weekly', $flow['scheduling_config']['interval'] );
		$steps = $this->flow_steps( $result['flow_id'] );
		$this->assertSame( array( 'universal_web_scraper' ), $steps['event_import']['handler_slugs'] );
		$this->assertSame( 'https://source.test/events', $steps['event_import']['handler_configs']['universal_web_scraper']['source_url'] );
		$this->assertSame( array( 'upsert_event' ), $steps['upsert']['handler_slugs'] );
		$expected = array(
			'post_status'                 => 'publish',
			'include_images'              => false,
			'post_author'                 => 32,
			'taxonomy_artist_selection'   => $this->band_id,
			'taxonomy_location_selection' => 'ai_decides',
			'taxonomy_festival_selection' => 'ai_decides',
			'taxonomy_genre_selection'    => 'skip',
			'taxonomy_promoter_selection' => 'skip',
		);
		foreach ( $expected as $key => $value ) {
			$this->assertSame( $value, $steps['upsert']['handler_configs']['upsert_event'][ $key ], $key );
		}
		$this->assertSame(
			"Process this event from The Band's tour page. The artist is already known and pre-selected. Identify the venue, city, and festival (if any) at extraction time.",
			$steps['ai']['prompt_queue'][0]['prompt']
		);
		$row = ArtistUrlSubmissionsTable::get( $id );
		$this->assertSame( ArtistUrlSubmissionsTable::STATUS_APPROVED, $row['status'] );
		$this->assertSame( 'artist', $row['source_kind'] );
		$this->assertSame( $this->band_id, (int) $row['artist_term_id'] );
	}

	/** Pipeline writes that can fail after the pipeline row exists. */
	public static function interrupted_pipeline_setups(): array {
		return array(
			'steps not stored'  => array( '/^UPDATE .*datamachine_pipelines/s' ),
			'prompt not stored' => array( '/^UPDATE .*datamachine_pipelines.*system_prompt/s' ),
		);
	}

	/**
	 * A retry after an interrupted setup still ends with one prompted pipeline.
	 *
	 * @dataProvider interrupted_pipeline_setups
	 * @param string $failed_write Regular expression for the write that fails.
	 */
	public function test_retry_after_interrupted_setup_ends_with_a_prompted_pipeline( string $failed_write ): void {
		$this->bind_approval_workflow();
		$id     = $this->store_submission( $this->pending_submission( 'artist' ) );
		$intake = $this->intake_with( $this->qualification( 'artist' ), $this->qualification( 'artist' ) );
		$this->fail_query( $failed_write );

		$this->assertWPError( $intake->executeApprove( array( 'submission_id' => $id ) ) );
		$this->assert_submission_untouched( $id );

		$result = $intake->executeApprove( array( 'submission_id' => $id ) );

		$this->assertIsArray( $result );
		$this->assertSame( array( $result['pipeline_id'] ), array_map( 'intval', array_keys( $this->pipelines() ) ) );
		$this->assertStringContainsString( 'You process events from tour/events pages', (string) $this->system_prompt( $result['pipeline_id'] ) );
		$this->assertCount( 1, $this->flows() );
	}
}
