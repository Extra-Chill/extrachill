<?php
/**
 * Events-site fixtures for managed WordPress tests.
 *
 * @package ExtraChillEvents\Tests\Support
 */

namespace ExtraChillEvents\Tests\Support;

use AgentsAPI\AI\WP_Agent_Execution_Principal;
use ArrayObject;
use DataMachine\Core\Database\Flows\Flows;
use DataMachine\Core\Database\Pipelines\Pipelines;
use DataMachineEvents\Core\EventDatesTable;
use ExtraChillEvents\Core\BookingSchema;
use ExtraChill\Users\Teams\TeamMembershipRepository;
use WP_Agent_Capability_Ceiling;

/** Runs a WP_UnitTestCase on the Events site with real events, terms and team rows. */
trait EventsSiteFixtures {

	/** @var string[] Taxonomies this test attached to events. */
	private array $attached_taxonomies = array();

	/** @var array<string,callable> Original Data Machine execute callbacks by ability name. */
	private array $workflow_callbacks = array();

	/** @var array<string,\WP_Ability|null> Abilities a test replaced, or null when there was none. */
	private array $replaced_abilities = array();

	/** Create the event dates table outside the per-test transaction. */
	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		switch_to_blog( (int) ec_get_blog_id( 'events' ) );
		EventDatesTable::create_table();
		restore_current_blog();
	}

	/** Drop the event dates table so other tests keep the default schema. */
	public static function tear_down_after_class(): void {
		global $wpdb;
		switch_to_blog( (int) ec_get_blog_id( 'events' ) );
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', EventDatesTable::table_name() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Disposable integration schema.
		restore_current_blog();
		parent::tear_down_after_class();
	}

	/** Install the booking tables: publishing an event at a venue checks them for conflicts and is refused when it cannot. */
	private static function install_booking_tables(): void {
		switch_to_blog( (int) ec_get_blog_id( 'events' ) );
		BookingSchema::install();
		restore_current_blog();
	}

	/** Drop the booking tables. */
	private static function drop_booking_tables(): void {
		global $wpdb;
		switch_to_blog( (int) ec_get_blog_id( 'events' ) );
		foreach ( $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( str_replace( 'bookings', '', BookingSchema::bookings_table() ) ) . '%' ) ) as $table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Disposable integration schema.
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Disposable integration schema.
		}
		delete_option( BookingSchema::VERSION_OPTION );
		restore_current_blog();
	}

	/**
	 * Enter the Events site with the Extra Chill taxonomies attached to events.
	 *
	 * The plugin attaches them only when Data Machine Events loads first, which the sandbox does not guarantee.
	 */
	public function set_up(): void {
		parent::set_up();
		switch_to_blog( (int) ec_get_blog_id( 'events' ) );
		$before = get_object_taxonomies( 'data_machine_events' );
		extrachill_events_register_taxonomies();
		// Other test classes re-register the venue taxonomy for posts only.
		register_taxonomy_for_object_type( 'venue', 'data_machine_events' );
		$this->attached_taxonomies = array_diff( get_object_taxonomies( 'data_machine_events' ), $before );
		add_filter( 'query', array( $this, 'nest_transaction' ) );
	}

	/**
	 * Run production transactions as a savepoint, so the per-test rollback still undoes them.
	 *
	 * @param string $query SQL about to run.
	 */
	public function nest_transaction( $query ) {
		$nested = array(
			'START TRANSACTION' => 'SAVEPOINT ec_events_nested',
			'COMMIT'            => 'RELEASE SAVEPOINT ec_events_nested',
			'ROLLBACK'          => 'ROLLBACK TO SAVEPOINT ec_events_nested',
		);
		return $nested[ $query ] ?? $query;
	}

	/**
	 * Answer Data Machine Events' open-transaction probe as a normal request would.
	 *
	 * It refuses to edit a venue inside a transaction, and every test runs in one.
	 *
	 * @param string $query SQL about to run.
	 */
	public function hide_test_transaction( $query ) {
		return str_starts_with( $query, 'RELEASE SAVEPOINT dme_venue_probe_' ) ? 'RELEASE SAVEPOINT ec_no_transaction' : $query;
	}

	/** Leave the Events site and undo the taxonomy attachments. */
	public function tear_down(): void {
		remove_filter( 'query', array( $this, 'nest_transaction' ) );
		$GLOBALS['wpdb']->suppress_errors( false );
		foreach ( $this->attached_taxonomies as $taxonomy ) {
			unregister_taxonomy_for_object_type( $taxonomy, 'data_machine_events' );
		}
		$this->attached_taxonomies = array();
		wp_set_current_user( 0 );
		foreach ( $this->workflow_callbacks as $name => $callback ) {
			( new \ReflectionProperty( \WP_Ability::class, 'execute_callback' ) )->setValue( wp_get_ability( $name ), $callback );
		}
		$this->workflow_callbacks = array();
		$this->restore_abilities();
		restore_current_blog();
		parent::tear_down();
	}

	/** Team notices queued on the main site, oldest first, keyed by job ID. */
	private function team_notices(): array {
		global $wpdb;
		$options = $wpdb->get_blog_prefix( (int) ec_get_blog_id( 'main' ) ) . 'options';
		$rows    = $wpdb->get_results( $wpdb->prepare( 'SELECT option_name, option_value FROM %i WHERE option_name LIKE %s ORDER BY option_id', $options, $wpdb->esc_like( EC_USERS_TEAM_DISPATCH_JOB_PREFIX ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Read queued jobs.
		$notices = array();
		foreach ( $rows as $row ) {
			$notices[ substr( $row->option_name, strlen( EC_USERS_TEAM_DISPATCH_JOB_PREFIX ) ) ] = json_decode( $row->option_value, true );
		}
		return $notices;
	}

	/** Run the queued deliveries. No channel is configured here, so each notice is emailed. */
	private function deliver_team_notices(): void {
		foreach ( array_keys( $this->team_notices() ) as $job_id ) {
			ec_with_blog( (int) ec_get_blog_id( 'main' ), fn() => $this->assertSame( 'delivered', ec_users_team_dispatch_deliver( $job_id ) ) );
		}
	}

	/**
	 * Assert a notice keeps private details out of the channel and starts no agent session.
	 *
	 * @param array $notice Queued notice.
	 */
	private function assert_notify_only_and_private( array $notice ): void {
		$this->assertSame( '', $notice['agent_message'] );
		$this->assertFalse( $notice['email_copy'] );
		$this->assertDoesNotMatchRegularExpression( '/[\w.+-]+@[\w-]+\.\w+/', $notice['notice_message'], 'No email address reaches the channel.' );
	}

	/**
	 * Point Data Machine's workflow abilities at the Events site until teardown.
	 *
	 * Their providers choose tables when constructed, which the sandbox does on the main site,
	 * and Data Machine registers each provider only once. Swap in providers built here.
	 *
	 * @param string[] $names Abilities to rebind.
	 */
	private function bind_workflow_abilities( array $names = array( 'datamachine/create-pipeline', 'datamachine/delete-pipeline', 'datamachine/create-flow' ) ): void {
		$property = new \ReflectionProperty( \WP_Ability::class, 'execute_callback' );
		foreach ( $names as $name ) {
			$ability  = wp_get_ability( $name );
			$callback = $property->getValue( $ability );
			$this->assertIsArray( $callback, "$name must run on a provider object." );
			$provider                          = get_class( $callback[0] );
			$this->workflow_callbacks[ $name ] = $callback;
			$property->setValue( $ability, array( new $provider(), $callback[1] ) );
		}
	}

	/**
	 * Create an event, optionally dated relative to now.
	 *
	 * @param array  $args  Post fields.
	 * @param string $start Relative start such as `+3 days`; empty leaves it undated.
	 * @param array  $terms Term IDs keyed by taxonomy.
	 */
	private function create_event( array $args = array(), string $start = '', array $terms = array() ): int {
		$event_id = self::factory()->post->create( array_merge( array( 'post_type' => 'data_machine_events' ), $args ) );
		foreach ( $terms as $taxonomy => $term_ids ) {
			wp_set_object_terms( $event_id, (array) $term_ids, $taxonomy );
		}
		if ( '' !== $start ) {
			$this->assertTrue( EventDatesTable::upsert( $event_id, $this->event_start( $start ) ) );
		}
		return $event_id;
	}

	/** Resolve a relative start to the datetime stored for the event. */
	private function event_start( string $start ): string {
		return current_datetime()->modify( $start )->format( 'Y-m-d' ) . ' 18:00:00';
	}

	/** Create a term on the Events site. */
	private function create_term( string $taxonomy, string $name, int $parent_id = 0 ): int {
		return self::factory()->term->create(
			array(
				'taxonomy' => $taxonomy,
				'name'     => $name,
				'parent'   => $parent_id,
			)
		);
	}

	/** Create a city under a shared country and state, the depth city features require. */
	private function create_city( string $name, string $state = 'South Carolina', string $country = 'United States' ): int {
		$parent_id = 0;
		foreach ( array( $country, $state ) as $region ) {
			$existing  = term_exists( $region, 'location', $parent_id );
			$parent_id = $existing ? (int) $existing['term_id'] : $this->create_term( 'location', $region, $parent_id );
		}
		return $this->create_term( 'location', $name, $parent_id );
	}

	/**
	 * Bind an Events artist term to a profile the way an approved claim does.
	 *
	 * A main-site term maps to the Events term, and that term and the artist-site profile point at each other.
	 */
	private function bind_artist_profile( int $events_term_id ): int {
		$main_term_id = ec_with_blog(
			(int) ec_get_blog_id( 'main' ),
			function () use ( $events_term_id ): int {
				$term_id = $this->create_term( 'artist', 'Canonical ' . $events_term_id );
				update_term_meta( $term_id, EC_ARTIST_CLAIM_EVENTS_MAPPING_META, $events_term_id );
				return $term_id;
			}
		);
		return $this->create_artist_profile( $main_term_id );
	}

	/** Create an artist-site profile reciprocally bound to a main-site artist term. */
	private function create_artist_profile( int $main_term_id, string $status = 'publish' ): int {
		$profile_id = ec_with_blog(
			(int) ec_get_blog_id( 'artist' ),
			static function () use ( $main_term_id, $status ): int {
				$post_id = self::factory()->post->create(
					array(
						'post_type'   => 'artist_profile',
						'post_status' => $status,
					)
				);
				update_post_meta( $post_id, '_artist_term_id', $main_term_id );
				return $post_id;
			}
		);
		ec_with_blog( (int) ec_get_blog_id( 'main' ), static fn() => update_term_meta( $main_term_id, '_artist_profile_id', $profile_id ) );
		return $profile_id;
	}

	/**
	 * Register an ability owned by a plugin this sandbox does not run, recording every input it receives.
	 *
	 * The test unregisters it in its own teardown. Without a callback it returns the call count.
	 */
	private function record_ability( string $name, ?callable $callback = null ): ArrayObject {
		global $wp_current_filter;
		$calls               = new ArrayObject();
		$wp_current_filter[] = 'wp_abilities_api_init'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Registration is only allowed during this action.
		wp_register_ability(
			$name,
			array(
				'label'               => $name,
				'description'         => 'Records calls for a test.',
				'category'            => 'extrachill-events',
				'input_schema'        => array( 'type' => 'object' ),
				'execute_callback'    => static function ( $input ) use ( $calls, $callback ) {
					$calls->append( $input );
					return $callback ? $callback( $input ) : count( $calls );
				},
				'permission_callback' => '__return_true',
			)
		);
		array_pop( $wp_current_filter );
		return $calls;
	}

	/**
	 * Register an ability in place of the installed one until teardown.
	 *
	 * @param string   $name     Ability name.
	 * @param callable $callback Runs with the ability's input.
	 * @param array    $args     Registration fields that differ from an open ability.
	 */
	private function replace_ability( string $name, callable $callback, array $args = array() ): void {
		global $wp_current_filter;
		$this->remove_ability( $name );
		$wp_current_filter[] = 'wp_abilities_api_init'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Registration is only allowed during this action.
		$ability             = wp_register_ability(
			$name,
			$args + array(
				'label'               => $name,
				'description'         => 'Answers for an installed ability in a test.',
				'category'            => 'extrachill-events',
				'input_schema'        => array( 'type' => 'object' ),
				'execute_callback'    => $callback,
				'permission_callback' => '__return_true',
			)
		);
		array_pop( $wp_current_filter );
		$this->assertInstanceOf( \WP_Ability::class, $ability );
	}

	/** Take an ability away until teardown, as if its plugin were older or absent. */
	private function remove_ability( string $name ): void {
		$original = wp_has_ability( $name ) ? wp_unregister_ability( $name ) : null;
		if ( ! array_key_exists( $name, $this->replaced_abilities ) ) {
			$this->replaced_abilities[ $name ] = $original;
		}
	}

	/** Register the real extrachill-users settings abilities; the sandbox builds its registry before that plugin loads. */
	private function install_user_settings(): void {
		global $wp_current_filter;
		foreach ( array( 'get-user-settings', 'update-user-settings', 'change-user-email', 'change-user-password' ) as $name ) {
			$this->remove_ability( 'extrachill/' . $name );
		}
		$wp_current_filter[] = 'wp_abilities_api_categories_init'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Registration is only allowed during this action.
		\extrachill_users_register_category();
		array_pop( $wp_current_filter );
		$wp_current_filter[] = 'wp_abilities_api_init'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Registration is only allowed during this action.
		\extrachill_users_register_settings_abilities();
		array_pop( $wp_current_filter );
	}

	/** Put the installed abilities back exactly as they were. */
	private function restore_abilities(): void {
		$registry  = \WP_Abilities_Registry::get_instance();
		$property  = new \ReflectionProperty( \WP_Abilities_Registry::class, 'registered_abilities' );
		$abilities = $property->getValue( $registry );
		foreach ( $this->replaced_abilities as $name => $original ) {
			unset( $abilities[ $name ] );
			if ( $original ) {
				$abilities[ $name ] = $original;
			}
		}
		$property->setValue( $registry, $abilities );
		$this->replaced_abilities = array();
	}

	/** Assert that every class in the markup is defined by the extrachill theme. */
	private function assert_theme_classes( string $html ): void {
		preg_match_all( '/\bclass="([^"]*)"/', $html, $matches );
		$used = preg_split( '/\s+/', implode( ' ', $matches[1] ), -1, PREG_SPLIT_NO_EMPTY );
		preg_match_all( '/\.([a-z][a-z0-9_-]*)/i', (string) file_get_contents( WP_PLUGIN_DIR . '/extrachill-theme/style.css' ), $defined ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local stylesheet.
		$this->assertNotEmpty( $used );
		$this->assertSame( array(), array_values( array_diff( $used, $defined[1] ) ), 'These classes are not defined by the extrachill theme and would render unstyled.' );
	}

	/** Create a user with a role on the Events site. */
	private function create_user( string $role = 'subscriber', string $email = '' ): int {
		$args = array( 'role' => $role );
		if ( '' !== $email ) {
			$args['user_email'] = $email;
		}
		return self::factory()->user->create( $args );
	}

	/** Create a user holding the Extra Chill team role, with the team rollout tier on. */
	private function create_staff_user( string $email = '' ): int {
		$user_id = $this->create_user( 'subscriber', $email );
		$this->set_staff( $user_id );
		return $user_id;
	}

	/** Give or take the Extra Chill team role, with the team rollout tier on. */
	private function set_staff( int $user_id, bool $is_staff = true ): void {
		$this->assertNotWPError( ec_feature_set_tier( 'venue_booking', 'team' ) );
		foreach ( array( 'events', 'main' ) as $site ) {
			$this->assertTrue( add_user_to_blog( (int) ec_get_blog_id( $site ), $user_id, $is_staff ? 'extra_chill_team' : 'subscriber' ) );
		}
	}

	/**
	 * Run as an agent acting for a user until the test ends.
	 *
	 * @param int           $user_id Represented user.
	 * @param string[]|null $ceiling Capabilities the agent is limited to, or null for no limit.
	 */
	private function as_principal( int $user_id, ?array $ceiling = null ): void {
		remove_all_filters( 'agents_api_execution_principal', 99 );
		$principal = WP_Agent_Execution_Principal::user_session(
			$user_id,
			'test-agent',
			WP_Agent_Execution_Principal::REQUEST_CONTEXT_REST,
			array(),
			null,
			null,
			null === $ceiling ? null : new WP_Agent_Capability_Ceiling( $user_id, $ceiling )
		);
		add_filter( 'agents_api_execution_principal', static fn() => $principal, 99 );
	}

	/** Stop acting as an agent. */
	private function as_web_request(): void {
		remove_all_filters( 'agents_api_execution_principal', 99 );
	}

	/**
	 * Run a callback once, just before the next matching query, as another request would interleave.
	 *
	 * @param string   $pattern  Regular expression for the SQL.
	 * @param callable $callback Change to make first.
	 */
	private function before_query( string $pattern, callable $callback ): void {
		// Removing the filter while it runs makes WordPress skip nest_transaction() for that query.
		$done = false;
		add_filter(
			'query',
			static function ( $query ) use ( &$done, $pattern, $callback ) {
				if ( ! $done && preg_match( $pattern, $query ) ) {
					$done = true;
					$callback();
				}
				return $query;
			},
			5
		);
	}

	/** Make the next matching query fail with a real database error. */
	private function fail_query( string $pattern ): void {
		$GLOBALS['wpdb']->suppress_errors( true );
		$done = false;
		add_filter(
			'query',
			static function ( $query ) use ( &$done, $pattern ) {
				if ( $done || ! preg_match( $pattern, $query ) ) {
					return $query;
				}
				$done = true;
				return 'SELECT ec_simulated_failure';
			},
			6
		);
	}

	/** Overwrite columns of one stored team relationship. */
	private function set_team_member( string $team, int $term_id, int $user_id, array $fields ): void {
		global $wpdb;
		$where = array(
			'team_type' => $team,
			'team_id'   => $term_id,
			'user_id'   => $user_id,
		);
		$this->assertSame( 1, $wpdb->update( TeamMembershipRepository::table(), $fields, $where ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Seeds stored state.
	}

	/**
	 * Store many active, non-owner team relationships at once, to reach a hard limit.
	 *
	 * @param string $team     Team type.
	 * @param int[]  $term_ids Team term IDs, paired by position with the users.
	 * @param int[]  $user_ids User IDs, which need no account.
	 */
	private function add_team_rows( string $team, array $term_ids, array $user_ids ): void {
		global $wpdb;
		$repository = new TeamMembershipRepository();
		foreach ( array_map( null, $term_ids, $user_ids ) as list( $term_id, $user_id ) ) {
			$this->assertSame( 1, $repository->insert( $team, $repository->new_row( $team, $term_id, $user_id, false, 1, 'active' ) ), $wpdb->last_error );
		}
	}

	/** Add one venue or promoter team relationship. */
	private function add_team_member( string $team, int $term_id, int $user_id, bool $is_owner, string $status = 'active' ): void {
		$repository = new TeamMembershipRepository();
		$this->assertSame( 1, $repository->insert( $team, $repository->new_row( $team, $term_id, $user_id, $is_owner, $user_id, $status ) ) );
	}

	/** Store a Data Machine pipeline on the Events site. */
	private function create_pipeline( string $name, array $config = array() ): int {
		return (int) ( new Pipelines() )->create_pipeline(
			array(
				'pipeline_name'   => $name,
				'pipeline_config' => $config,
			)
		);
	}

	/** Store a Data Machine flow on the Events site. */
	private function create_flow( int $pipeline_id, array $flow_config, array $scheduling = array( 'interval' => 'daily' ) ): int {
		return (int) ( new Flows() )->create_flow(
			array(
				'pipeline_id'       => $pipeline_id,
				'flow_name'         => 'Flow',
				'flow_config'       => $flow_config,
				'scheduling_config' => $scheduling,
			)
		);
	}

	/** Read a stored flow's steps keyed by step type. */
	private function flow_steps( int $flow_id ): array {
		return array_column( ( new Flows() )->get_flow( $flow_id )['flow_config'], null, 'step_type' );
	}

	/** Render a template file. */
	private function render_template( string $file ): string {
		ob_start();
		include EXTRACHILL_EVENTS_PLUGIN_DIR . $file;
		return (string) ob_get_clean();
	}

	/** Query a term archive through the main query. */
	private function visit_term( string $taxonomy, int $term_id ): void {
		$this->go_to( add_query_arg( $taxonomy, get_term( $term_id, $taxonomy )->slug, home_url( '/' ) ) );
	}
}
