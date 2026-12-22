<?php
/**
 * Approved network term policy, projection, classification and scheduling.
 *
 * Runs on real multisite tables and Data Machine's real scheduler, job store and
 * task base. Only the AI provider's answer is supplied, through Data Machine's
 * own result filter.
 *
 * @package ExtraChillNetwork
 */

use DataMachine\Core\Bootstrap\ActivationServiceProvider;
use DataMachine\Core\Bootstrap\RuntimeEnvironment;
use DataMachine\Core\Database\Jobs\Jobs;
use DataMachine\Core\NetworkSettings;
use DataMachine\Core\PluginSettings;
use ExtraChillNetwork\Taxonomy\TermClassificationTask;

require_once __DIR__ . '/support/NetworkSiteFixtures.php';

final class NetworkTermClassificationTest extends WP_UnitTestCase {

	use NetworkSiteFixtures {
		set_up_before_class as private provision_sites;
		tear_down_after_class as private remove_sites;
		set_up as private set_up_network_sites;
		tear_down as private tear_down_network_sites;
	}

	private const TOPIC_TAXONOMIES = array( 'artist', 'festival', 'location' );

	/** Terms by "site:slug". */
	private array $terms = array();

	/** Text the AI provider answers with. */
	private string $ai_response = '[]';

	protected static function network_site_keys(): array {
		return array( 'community', 'events', 'wire', 'studio' );
	}

	/** Install Data Machine on each site: a failed query on a missing table would roll back the test. */
	public static function set_up_before_class() {
		self::provision_sites();
		foreach ( self::network_site_keys() as $site_key ) {
			ec_with_blog(
				(int) ec_get_blog_id( $site_key ),
				static function (): void {
					ActivationServiceProvider::ensure_action_scheduler_tables();
					self::assertTrue( ActivationServiceProvider::ensure_all_tables() );
				}
			);
		}
	}

	public static function tear_down_after_class() {
		global $wpdb;

		foreach ( self::network_site_keys() as $site_key ) {
			$prefix = $wpdb->get_blog_prefix( (int) ec_get_blog_id( $site_key ) );
			foreach ( $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $prefix . 'datamachine_' ) . '%' ) ) as $table ) {
				$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', $table ) );
			}
		}
		self::remove_sites();
	}

	public function set_up() {
		$this->set_up_network_sites();
		// SQLite does not report the harness transaction. Say it is open, as MySQL
		// would, so Data Machine nests in savepoints instead of committing test rows.
		add_filter( 'query', static fn ( $query ) => 'SELECT @@autocommit' === $query ? 'SELECT 0' : $query );
		$this->register_topics();
		$this->register_owner_post_type( 'festival_wire', self::TOPIC_TAXONOMIES );
		$this->register_owner_post_type( 'wiki', array( 'artist', 'location' ) );
		$this->configure_data_machine( array() );

		// Main IDs run ahead so a projection cannot share its source's ID by chance.
		self::factory()->term->create_many( 20, array( 'taxonomy' => 'artist' ) );
		$this->create_source_term( 'main', 'artist', 'phish', 'Phish', 'Jam band' );
		$this->create_source_term( 'main', 'artist', 'radiohead', 'Radiohead', 'Rock band' );
		$this->create_source_term( 'main', 'festival', 'bonnaroo', 'Bonnaroo' );
		$this->create_source_term( 'main', 'location', 'charleston', 'Charleston' );
		$this->create_source_term( 'wire', 'festival', 'bonnaroo', 'Bonnaroo', 'Editorial festival' );
		$this->create_source_term( 'events', 'artist', 'noise-act', 'Noise Act' );
		$this->create_source_term( 'community', 'location', 'charleston', 'Charleston' );
		$this->create_source_term( 'community', 'festival', 'oldfest', 'Oldfest' );
		$this->create_source_term( 'community', 'artist', 'rogue-local', 'Rogue Local' );
		$this->create_source_term( 'community', 'artist', 'human-added', 'Human Added' );

		switch_to_blog( (int) ec_get_blog_id( 'community' ) );
	}

	public function tear_down() {
		$GLOBALS['extrachill_network_term_classifier_writing'] = false;
		$this->tear_down_network_sites();
		PluginSettings::clearCache();
		NetworkSettings::clearCache();
	}

	/** Topics carry their own capabilities, as bbPress registers them. */
	private function register_topics(): void {
		$this->register_owner_post_type(
			'topic',
			self::TOPIC_TAXONOMIES,
			array(
				'capability_type' => array( 'topic', 'topics' ),
				'map_meta_cap'    => true,
			)
		);
	}

	/** Store Data Machine settings on every site and drop its per-request copy. */
	private function configure_data_machine( array $settings ): void {
		foreach ( self::network_site_keys() as $site_key ) {
			$this->on_site( $site_key, static fn () => update_option( 'datamachine_settings', $settings ) );
		}
		PluginSettings::clearCache();
	}

	private function enable_provider( array $settings = array() ): void {
		$this->configure_data_machine(
			array_merge(
				array(
					'default_provider' => 'test',
					'default_model'    => 'test',
				),
				$settings
			)
		);
	}

	/** Answer AI requests with $ai_response. */
	private function answer_ai_requests(): void {
		add_filter( 'datamachine_wp_ai_client_availability', '__return_true' );
		add_filter( 'datamachine_wp_ai_client_text_result', fn () => array( 'content' => $this->ai_response ) );
	}

	private function create_source_term( string $site_key, string $taxonomy, string $slug, string $name, string $description = '' ): int {
		$args    = compact( 'taxonomy', 'slug', 'name', 'description' );
		$term_id = $this->on_site( $site_key, static fn () => self::factory()->term->create( $args ) );

		$this->terms[ $site_key . ':' . $slug ] = $term_id;
		return $term_id;
	}

	private function create_topic( array $args = array() ): int {
		return self::factory()->post->create(
			array_merge(
				array(
					'post_type'    => 'topic',
					'post_status'  => 'publish',
					'post_title'   => 'Phish at Bonnaroo',
					'post_content' => 'Charleston fans discuss the Phish set at Bonnaroo.',
				),
				$args
			)
		);
	}

	/** A topic with a human location and a festival an earlier classification chose. */
	private function create_classified_topic(): int {
		$topic = $this->create_topic();
		wp_set_object_terms( $topic, array( $this->terms['community:charleston'] ), 'location' );
		wp_set_object_terms( $topic, array( $this->terms['community:oldfest'] ), 'festival' );
		update_post_meta(
			$topic,
			EXTRACHILL_NETWORK_TERM_PROVENANCE_META,
			array(
				'schema_version' => 1,
				'fingerprints'   => array( 'festival' => 'old' ),
				'terms'          => array( 'festival' => array( 'oldfest' ) ),
			)
		);
		return $topic;
	}

	private function classify_as_phish_at_bonnaroo( int $topic ) {
		return extrachill_network_classify_post_terms(
			array(
				'site'    => 'community',
				'post_id' => $topic,
			),
			static fn (): array => array(
				array(
					'taxonomy'   => 'artist',
					'slug'       => 'phish',
					'confidence' => 0.99,
				),
				array(
					'taxonomy'   => 'festival',
					'slug'       => 'bonnaroo',
					'confidence' => 0.96,
				),
				array(
					'taxonomy'   => 'location',
					'slug'       => 'charleston',
					'confidence' => 0.50,
				),
			)
		);
	}

	/** Term slugs on a post of the current blog. */
	private function slugs( int $post_id, string $taxonomy ): array {
		return wp_get_object_terms(
			$post_id,
			$taxonomy,
			array(
				'fields'  => 'slugs',
				'orderby' => 'slug',
			)
		);
	}

	/** Classification jobs on the current blog. */
	private function jobs(): array {
		$jobs = new Jobs();
		return array_map(
			static fn ( $job_id ) => $jobs->get_job( (int) $job_id ),
			$GLOBALS['wpdb']->get_col( "SELECT job_id FROM {$jobs->get_table_name()} ORDER BY job_id" )
		);
	}

	private function finish_jobs( string $status ): void {
		$GLOBALS['wpdb']->query( $GLOBALS['wpdb']->prepare( 'UPDATE %i SET status = %s', ( new Jobs() )->get_table_name(), $status ) );
	}

	private function operation_key( int $job_id ): string {
		return ( new Jobs() )->get_job( $job_id )['engine_data']['direct_request']['operation_key'];
	}

	/** Log in a user who can edit topics on the current blog and nothing more. */
	private function log_in_topic_editor(): void {
		$user = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		add_user_to_blog( get_current_blog_id(), $user->ID, 'subscriber' );
		$user = new WP_User( $user->ID );
		foreach ( array( 'edit_topics', 'edit_others_topics', 'edit_published_topics' ) as $capability ) {
			$user->add_cap( $capability );
		}
		wp_set_current_user( 0 );
		wp_set_current_user( $user->ID );
	}

	private function log_in_reader(): void {
		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		add_user_to_blog( get_current_blog_id(), $user_id, 'subscriber' );
		wp_set_current_user( $user_id );
	}

	public function test_studio_wiki_accepts_explicit_identities(): void {
		$this->create_source_term( 'main', 'artist', 'wiki-partner', 'Wiki Partner' );
		switch_to_blog( (int) ec_get_blog_id( 'studio' ) );

		$this->assertEqualSets( array( 'artist', 'location' ), extrachill_network_get_eligible_term_taxonomies( 'studio', 'wiki' ) );
		$projection = extrachill_network_project_term( 'studio', 'wiki', 'artist', 'wiki-partner' );

		$this->assertNotWPError( $projection );
		$this->assertTrue( $projection['created'] );
		$this->assertSame( (int) ec_get_blog_id( 'studio' ), get_current_blog_id() );
	}

	public function test_studio_wiki_is_never_classified_even_when_forced(): void {
		$this->enable_provider();
		switch_to_blog( (int) ec_get_blog_id( 'studio' ) );
		$this->assertSame( array(), extrachill_network_get_classification_taxonomies( 'studio', 'wiki' ) );

		$wiki = self::factory()->post->create(
			array(
				'post_type'    => 'wiki',
				'post_status'  => 'draft',
				'post_title'   => 'Partner collaboration',
				'post_content' => str_repeat( 'Explicit collaboration log. ', 5 ),
			)
		);
		foreach ( array( 'pending', 'draft', 'publish' ) as $status ) {
			wp_update_post(
				array(
					'ID'          => $wiki,
					'post_status' => $status,
				)
			);
		}
		$this->assertSame( array(), $this->jobs(), 'The wiki lifecycle schedules nothing.' );

		$args      = array(
			'site'    => 'studio',
			'post_id' => $wiki,
			'force'   => true,
		);
		$scheduled = extrachill_network_schedule_term_classification( $args );
		$this->assertWPError( $scheduled );
		$this->assertSame( 'unsupported_classification_target', $scheduled->get_error_code() );

		$selected = false;
		$result   = extrachill_network_classify_post_terms(
			$args,
			static function () use ( &$selected ): array {
				$selected = true;
				return array();
			}
		);
		$this->assertWPError( $result );
		$this->assertSame( 'unsupported_classification_target', $result->get_error_code() );
		$this->assertFalse( $selected, 'The primitive rejects before asking the AI.' );

		$job_id = ( new Jobs() )->create_job(
			array(
				'pipeline_id' => 'direct',
				'flow_id'     => 'direct',
			)
		);
		apply_filters( 'datamachine_tasks', array() );
		( new TermClassificationTask() )->executeTask( (int) $job_id, $args );
		$this->assertStringStartsWith( 'failed', ( new Jobs() )->get_job( (int) $job_id )['status'], 'A queued wiki task fails closed.' );
	}

	public function test_other_targets_stay_classifiable(): void {
		restore_current_blog();
		$this->assertSame( array( 'artist', 'festival', 'genre', 'location', 'venue' ), extrachill_network_get_classification_taxonomies( 'main', 'post' ) );
	}

	public function test_policy_sources_exclude_the_events_scraper_union(): void {
		$policy = extrachill_network_get_term_policy();

		$this->assertSame( array( 'main' ), $policy['sources']['artist'] );
		foreach ( self::TOPIC_TAXONOMIES as $taxonomy ) {
			$this->assertNotContains( 'events', $policy['sources'][ $taxonomy ], $taxonomy );
		}
		$this->assertSame( array( 'events' ), $policy['sources']['venue'] );
		$this->assertSame( self::TOPIC_TAXONOMIES, $policy['targets']['wire']['festival_wire'] );
		$this->assertSame( array( 'artist', 'festival', 'location', 'venue', 'genre' ), $policy['targets']['wire']['news_wire'] );
		$this->assertNotContains( 'wire_topic', $policy['targets']['wire']['news_wire'] );
	}

	public function test_search_reads_approved_sources_in_priority_order(): void {
		$this->assertSame( array(), extrachill_network_search_terms( 'artist', 'Noise', 20 ), 'Unapproved Events terms never appear.' );

		$festivals = extrachill_network_search_terms( 'festival', 'Bonnaroo', 20 );
		$this->assertCount( 1, $festivals );
		$this->assertSame( 'wire', $festivals[0]['source'] );
	}

	public function test_projection_creates_a_local_term_for_approved_identities_only(): void {
		$projected = extrachill_network_project_term( 'community', 'topic', 'artist', 'phish' );
		$this->assertNotWPError( $projected );
		$this->assertNotSame( $this->terms['main:phish'], $projected['term_id'] );
		$this->assertSame( 'phish', get_term( $projected['term_id'], 'artist' )->slug );
		$this->assert_blog_context( (int) ec_get_blog_id( 'community' ), 1 );

		$this->assertWPError( extrachill_network_project_term( 'community', 'topic', 'artist', 'noise-act' ), 'An unapproved identity cannot be minted.' );
		$this->assertWPError( extrachill_network_project_term( 'community', 'topic', 'artist', 'rogue-local' ), 'A local slug alone does not approve an identity.' );
	}

	public function test_missing_registrations_fail_closed(): void {
		foreach ( get_object_taxonomies( 'topic' ) as $taxonomy ) {
			unregister_taxonomy_for_object_type( $taxonomy, 'topic' );
		}
		$eligible = extrachill_network_get_eligible_term_taxonomies( 'community', 'topic' );
		$this->register_topics();

		$this->assertSame( array(), $eligible );
	}

	public function test_classification_keeps_human_terms_and_replaces_its_own(): void {
		$topic = $this->create_classified_topic();

		$this->assertNotWPError( $this->classify_as_phish_at_bonnaroo( $topic ) );

		$this->assertSame( array( 'charleston' ), $this->slugs( $topic, 'location' ), 'A human location survives low-confidence output.' );
		$this->assertSame( array( 'bonnaroo' ), $this->slugs( $topic, 'festival' ) );
		$this->assertSame( array( 'phish' ), $this->slugs( $topic, 'artist' ) );
	}

	public function test_an_identical_fingerprint_does_not_ask_the_ai_again(): void {
		$topic = $this->create_classified_topic();
		$this->classify_as_phish_at_bonnaroo( $topic );

		$calls  = 0;
		$result = extrachill_network_classify_post_terms(
			array(
				'site'    => 'community',
				'post_id' => $topic,
			),
			static function () use ( &$calls ): array {
				++$calls;
				return array();
			}
		);

		$this->assertSame( 'identical_fingerprint', $result['reason'] );
		$this->assertSame( 0, $calls );
	}

	public function test_undo_reverses_only_classifier_changes(): void {
		$topic  = $this->create_classified_topic();
		$effect = $this->classify_as_phish_at_bonnaroo( $topic )['effects'][0];
		wp_add_object_terms( $topic, array( $this->terms['community:human-added'] ), 'artist' );

		$this->assertSame( 'reverted', extrachill_network_restore_term_classification_effect( $effect )['status'] );
		$this->assertSame( array( 'human-added' ), $this->slugs( $topic, 'artist' ) );
		$this->assertSame( array( 'oldfest' ), $this->slugs( $topic, 'festival' ) );

		$this->assertSame( 'skipped', extrachill_network_restore_term_classification_effect( $effect )['status'], 'Provenance no longer matches the effect.' );
	}

	public function test_dry_run_reports_a_plan_without_writing(): void {
		$topic = $this->create_classified_topic();
		$this->classify_as_phish_at_bonnaroo( $topic );
		$provenance = get_post_meta( $topic, EXTRACHILL_NETWORK_TERM_PROVENANCE_META, true );
		wp_update_post(
			array(
				'ID'           => $topic,
				'post_title'   => 'Radiohead announces a surprise set',
				'post_content' => 'A detailed discussion about Radiohead and the newly announced performance.',
			)
		);

		$plan = extrachill_network_classify_post_terms(
			array(
				'site'    => 'community',
				'post_id' => $topic,
				'force'   => true,
				'dry_run' => true,
			),
			static fn (): array => array(
				array(
					'taxonomy'   => 'artist',
					'slug'       => 'radiohead',
					'confidence' => 0.99,
				),
			)
		);

		$this->assertTrue( $plan['dry_run'] );
		$this->assertSame( array( 'radiohead' ), $plan['assignments']['artist'] );
		$this->assertSame( 'radiohead', $plan['projections']['artist'][0]['slug'] );
		$this->assertSame( 0, $plan['projections']['artist'][0]['term_id'], 'A missing projection has no local ID yet.' );
		$this->assertSame( array( 'phish' ), $this->slugs( $topic, 'artist' ) );
		$this->assertSame( array( 'bonnaroo' ), $this->slugs( $topic, 'festival' ) );
		$this->assertSame( array( 'charleston' ), $this->slugs( $topic, 'location' ) );
		$this->assertSame( $provenance, get_post_meta( $topic, EXTRACHILL_NETWORK_TERM_PROVENANCE_META, true ) );
		$this->assertFalse( get_term_by( 'slug', 'radiohead', 'artist' ) );
	}

	public function test_no_match_is_a_success_that_removes_only_classifier_terms(): void {
		$topic  = $this->create_classified_topic();
		$effect = $this->classify_as_phish_at_bonnaroo( $topic )['effects'][0];
		wp_update_post(
			array(
				'ID'           => $topic,
				'post_title'   => 'General music discussion',
				'post_content' => 'A sufficiently detailed conversation with no approved named entities in this particular post.',
			)
		);

		$result = extrachill_network_classify_post_terms(
			array(
				'site'    => 'community',
				'post_id' => $topic,
				'force'   => true,
			),
			static fn (): array => array()
		);

		$this->assertSame( 0, $result['candidate_count'] );
		$this->assertSame( array(), $this->slugs( $topic, 'artist' ) );
		$this->assertSame( array(), $this->slugs( $topic, 'festival' ) );
		$this->assertSame( array( 'charleston' ), $this->slugs( $topic, 'location' ) );
		$this->assertTrue(
			extrachill_network_term_classification_is_current( $topic, self::TOPIC_TAXONOMIES, extrachill_network_term_classification_fingerprint( get_post( $topic ) ) )
		);

		$this->assertSame( 'skipped', extrachill_network_restore_term_classification_effect( $effect )['status'], 'Undo does not overwrite a later classification.' );
		$this->assertSame( array(), $this->slugs( $topic, 'festival' ) );
		$this->assert_blog_context( (int) ec_get_blog_id( 'community' ), 1 );
	}

	public function test_preview_and_live_jobs_use_separate_lanes_and_failures_retry(): void {
		$topic = $this->create_topic();
		$this->enable_provider();
		$args = array(
			'site'    => 'community',
			'post_id' => $topic,
		);

		$preview = extrachill_network_schedule_term_classification( $args + array( 'dry_run' => true ) );
		$live    = extrachill_network_schedule_term_classification( $args );
		$this->assertNotWPError( $preview );
		$this->assertNotWPError( $live );
		$this->assertNotSame( $preview['job_id'], $live['job_id'] );
		$this->assertStringContainsString( ':preview:', $this->operation_key( $preview['job_id'] ) );
		$this->assertStringContainsString( ':live:', $this->operation_key( $live['job_id'] ) );

		$this->finish_jobs( 'failed' );
		$retry = extrachill_network_schedule_term_classification( $args );
		$this->assertNotWPError( $retry );
		$this->assertTrue( $retry['scheduled'] );
		$this->assertNotSame( $live['job_id'], $retry['job_id'] );

		$duplicate = extrachill_network_schedule_term_classification( $args );
		$this->assertFalse( $duplicate['scheduled'] );
		$this->assertSame( 'duplicate_active_job', $duplicate['reason'] );
		$this->assertSame( $retry['job_id'], $duplicate['job_id'] );
	}

	/** @dataProvider scheduling_statuses */
	public function test_entering_an_eligible_status_schedules( string $status ): void {
		$topic = $this->create_topic( array( 'post_status' => 'draft' ) );
		$this->enable_provider();

		wp_update_post(
			array(
				'ID'          => $topic,
				'post_status' => $status,
			)
		);

		$this->assertCount( 1, $this->jobs() );
	}

	public static function scheduling_statuses(): array {
		return array(
			'pending' => array( 'pending' ),
			'publish' => array( 'publish' ),
		);
	}

	/**
	 * Data Machine loads everything under WordPress tests, so this checks that
	 * scheduling asks for the runtime a front-end topic form does not load.
	 */
	public function test_scheduling_requests_the_runtime_front_end_requests_skip(): void {
		$requested = new ReflectionProperty( RuntimeEnvironment::class, 'full_runtime_requested' );
		$original  = $requested->getValue();
		$requested->setValue( null, false );
		try {
			$this->create_topic();
			$this->assertFalse( $requested->getValue(), 'Saves that schedule nothing do not load it.' );

			$this->enable_provider();
			$this->create_topic();
			$this->assertTrue( $requested->getValue() );
			$this->assertCount( 1, $this->jobs() );
		} finally {
			$requested->setValue( null, $original );
		}
	}

	/** @dataProvider public_statuses */
	public function test_updating_a_public_topic_schedules( string $status ): void {
		$topic = $this->create_topic( array( 'post_status' => $status ) );
		$this->enable_provider();

		wp_update_post(
			array(
				'ID'           => $topic,
				'post_content' => 'Phish fans now also discuss the late night set at Bonnaroo.',
			)
		);

		$this->assertCount( 1, $this->jobs() );
		$this->assertNotWPError(
			extrachill_network_classify_post_terms(
				array(
					'site'    => 'community',
					'post_id' => $topic,
					'force'   => true,
					'dry_run' => true,
				),
				static fn (): array => array()
			)
		);
	}

	public static function public_statuses(): array {
		return array(
			'published' => array( 'publish' ),
			'closed'    => array( 'closed' ),
		);
	}

	public function test_metadata_churn_does_not_buy_a_second_job(): void {
		$topic = $this->create_topic();
		$this->enable_provider();
		$touch = static fn ( string $date ) => wp_update_post(
			array(
				'ID'            => $topic,
				'post_date'     => $date,
				'post_date_gmt' => $date,
			)
		);

		$touch( '2026-01-01 00:00:00' );
		$this->assertCount( 1, $this->jobs(), 'The first touch of unseen text schedules.' );

		// A finished job rules out duplicate-active-job suppression as the cause.
		$this->finish_jobs( 'completed' );
		$touch( '2026-01-02 00:00:00' );
		$this->assertCount( 1, $this->jobs() );

		wp_update_post(
			array(
				'ID'           => $topic,
				'post_content' => 'An edit that genuinely changes the classified text of this topic.',
			)
		);
		$this->assertCount( 2, $this->jobs(), 'Changed text still schedules.' );
	}

	/** @dataProvider excluded_transitions */
	public function test_excluded_statuses_do_not_schedule( string $from, string $to ): void {
		$topic = $this->create_topic( array( 'post_status' => $from ) );
		$this->enable_provider();

		wp_update_post(
			array(
				'ID'          => $topic,
				'post_status' => $to,
			)
		);

		$this->assertSame( $to, get_post_status( $topic ) );
		$this->assertSame( array(), $this->jobs() );
	}

	public static function excluded_transitions(): array {
		return array(
			'draft to draft'      => array( 'draft', 'draft' ),
			'publish to trash'    => array( 'publish', 'trash' ),
			'draft to auto-draft' => array( 'draft', 'auto-draft' ),
		);
	}

	public function test_autosaves_and_revisions_do_not_schedule(): void {
		$topic = $this->create_topic();
		$this->enable_provider();

		foreach ( array( true, false ) as $autosave ) {
			$revision = _wp_put_post_revision( $topic, $autosave );
			$this->assertIsInt( $revision );
			$this->assertNotFalse( $autosave ? wp_is_post_autosave( $revision ) : wp_is_post_revision( $revision ) );
			extrachill_network_maybe_schedule_term_classification( 'publish', 'publish', get_post( $revision ) );
		}

		$this->assertSame( array(), $this->jobs() );
	}

	public function test_classifier_writes_unsupported_types_and_short_posts_do_not_schedule(): void {
		$this->enable_provider();

		$GLOBALS['extrachill_network_term_classifier_writing'] = true;
		$this->create_topic();
		$GLOBALS['extrachill_network_term_classifier_writing'] = false;
		$this->create_topic( array( 'post_type' => 'page' ) );
		$this->create_topic(
			array(
				'post_title'   => 'Tiny',
				'post_content' => 'Short',
			)
		);

		$this->assertSame( array(), $this->jobs() );
	}

	public function test_a_site_can_veto_automatic_but_not_explicit_classification(): void {
		$this->enable_provider();
		add_filter( 'extrachill_network_should_classify_post', '__return_false' );
		$topic = $this->create_topic();
		$this->assertSame( array(), $this->jobs() );

		$this->assertNotWPError(
			extrachill_network_classify_post_terms(
				array(
					'site'    => 'community',
					'post_id' => $topic,
					'force'   => true,
					'dry_run' => true,
				),
				static fn (): array => array()
			)
		);

		remove_filter( 'extrachill_network_should_classify_post', '__return_false' );
		$this->create_topic();
		$this->assertCount( 1, $this->jobs() );
	}

	public function test_a_disabled_task_cannot_be_scheduled(): void {
		$topic = $this->create_topic();
		$this->enable_provider( array( 'extrachill_network_term_classification_enabled' => false ) );

		$result = extrachill_network_schedule_term_classification(
			array(
				'site'    => 'community',
				'post_id' => $topic,
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'classification_task_disabled', $result->get_error_code() );
	}

	public function test_the_task_applies_fenced_ai_json_and_can_be_undone(): void {
		$tasks = apply_filters( 'datamachine_tasks', array() );
		$this->assertSame( TermClassificationTask::class, $tasks[ EXTRACHILL_NETWORK_TERM_CLASSIFICATION_TASK ] );

		$this->enable_provider();
		$this->answer_ai_requests();
		$this->ai_response = "```json\n[{\"taxonomy\":\"artist\",\"slug\":\"phish\",\"confidence\":0.97}]\n```";
		$topic             = $this->create_topic();
		$job               = $this->jobs()[0];
		$task              = new TermClassificationTask();

		$task->executeTask( (int) $job['job_id'], $job['engine_data']['task_params'] );

		$job = $this->jobs()[0];
		$this->assertSame( 'completed', $job['status'] );
		$this->assertSame( array( 'phish' ), $job['engine_data']['selected']['artist'] );
		$this->assertSame( array( 'phish' ), $this->slugs( $topic, 'artist' ) );

		$undo = $task->undo( (int) $job['job_id'], array( 'effects' => $job['engine_data']['effects'] ) );
		$this->assertTrue( $undo['success'] );
		$this->assertSame( array(), $this->slugs( $topic, 'artist' ) );
	}

	public function test_wire_artists_come_only_from_main(): void {
		$this->create_source_term( 'wire', 'artist', 'noise-act', 'Noise Act' );
		$this->answer_ai_requests();
		$this->ai_response = '[{"taxonomy":"artist","slug":"phish","confidence":0.97},{"taxonomy":"artist","slug":"noise-act","confidence":1}]';
		switch_to_blog( (int) ec_get_blog_id( 'wire' ) );
		$story = self::factory()->post->create(
			array(
				'post_type'    => 'festival_wire',
				'post_title'   => 'Phish and Noise Act at Bonnaroo',
				'post_content' => 'The new Bonnaroo lineup announcement includes both Phish and Noise Act.',
			)
		);
		$this->enable_provider();

		$scheduled = extrachill_network_schedule_term_classification(
			array(
				'site'    => 'wire',
				'post_id' => $story,
			)
		);
		$this->assertNotWPError( $scheduled );
		$this->assertSame( self::TOPIC_TAXONOMIES, $scheduled['taxonomies'] );

		$jobs = new Jobs();
		( new TermClassificationTask() )->executeTask( $scheduled['job_id'], $jobs->get_job( $scheduled['job_id'] )['engine_data']['task_params'] );

		$this->assertSame( array( 'phish' ), $this->slugs( $story, 'artist' ) );
		$this->assertSame( 'main', $jobs->get_job( $scheduled['job_id'] )['engine_data']['projections']['artist'][0]['source'] );
		$this->assertSame( 'Jam band', get_term_by( 'slug', 'phish', 'artist' )->description );
	}

	public function test_abilities_publish_schemas_and_a_real_permission_check(): void {
		foreach ( array( 'extrachill/search-network-terms', 'extrachill/project-network-term', 'extrachill/classify-post-terms' ) as $name ) {
			$ability = wp_get_ability( $name );
			$this->assertNotNull( $ability, $name );
			$this->assertNotEmpty( $ability->get_input_schema(), $name );
			$this->assertNotEmpty( $ability->get_output_schema(), $name );
		}

		$input = array(
			'site'     => 'community',
			'post_id'  => $this->create_topic(),
			'taxonomy' => 'artist',
			'slug'     => 'phish',
		);
		$this->log_in_topic_editor();
		$this->assertFalse( current_user_can( 'manage_categories' ) );
		$this->assertTrue( wp_get_ability( 'extrachill/project-network-term' )->check_permissions( $input ), 'Topic editing authorizes projection without term creation caps.' );

		$this->log_in_reader();
		$this->assertFalse( wp_get_ability( 'extrachill/project-network-term' )->check_permissions( $input ) );
	}

	public function test_local_calls_check_permission_without_switching_to_the_same_blog(): void {
		$abilities = new \ExtraChillNetwork\Abilities\NetworkTermAbilities();
		$topic     = $this->create_topic();
		$this->log_in_reader();
		$same_blog = 0;
		add_action(
			'switch_blog',
			static function ( $new_blog_id, $old_blog_id, $context ) use ( &$same_blog ): void {
				$same_blog += 'switch' === $context && (int) $new_blog_id === (int) $old_blog_id ? 1 : 0;
			},
			10,
			3
		);

		$search         = $abilities->search(
			array(
				'site'      => 'community',
				'post_type' => 'topic',
				'taxonomy'  => 'artist',
				'query'     => 'Phish',
			)
		);
		$projection     = $abilities->project(
			array(
				'site'     => 'community',
				'post_id'  => $topic,
				'taxonomy' => 'artist',
				'slug'     => 'phish',
			)
		);
		$classification = $abilities->classify(
			array(
				'site'    => 'community',
				'post_id' => $topic,
			)
		);

		$this->assertSame( 'community', $search['site'] );
		$this->assertSame( 'term_projection_forbidden', $projection->get_error_code() );
		$this->assertSame( 'classification_forbidden', $classification->get_error_code() );
		$this->assertSame( 0, $same_blog );
	}

	public function test_calls_from_another_site_route_to_the_target_runtime(): void {
		$topic = $this->create_topic();
		$this->log_in_topic_editor();
		$requests = array();
		add_filter(
			'pre_http_request',
			static function ( $response, $args, $url ) use ( &$requests ) {
				$requests[] = array(
					'method' => $args['method'],
					'host'   => $args['headers']['Host'],
					'url'    => $url,
				);
				return array(
					'headers'  => array(),
					'body'     => '{"routed":true}',
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
				);
			},
			10,
			3
		);
		$abilities = new \ExtraChillNetwork\Abilities\NetworkTermAbilities();
		switch_to_blog( (int) ec_get_blog_id( 'studio' ) );

		$search     = $abilities->search(
			array(
				'site'      => 'community',
				'post_type' => 'topic',
				'taxonomy'  => 'artist',
				'query'     => 'Phish',
			)
		);
		$projection = $abilities->project(
			array(
				'site'     => 'community',
				'post_id'  => $topic,
				'taxonomy' => 'artist',
				'slug'     => 'phish',
			)
		);

		$this->assertSame( array( 'routed' => true ), $search );
		$this->assertSame( array( 'routed' => true ), $projection );
		$this->assertSame( array( 'GET', 'POST' ), array_column( $requests, 'method' ) );
		$this->assertSame( array_fill( 0, 2, wp_parse_url( ec_get_site_url( 'community' ), PHP_URL_HOST ) ), array_column( $requests, 'host' ) );
		$this->assertStringContainsString( 'extrachill/project-network-term/run', $requests[1]['url'] );
	}
}
