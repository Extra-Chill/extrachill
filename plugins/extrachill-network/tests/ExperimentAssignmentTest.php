<?php
/**
 * Experiment assignment, exposure and lifecycle on real WordPress.
 *
 * @package ExtraChillNetwork\Tests
 */

declare( strict_types=1 );

/**
 * @group experiments
 */
class ExperimentAssignmentTest extends WP_UnitTestCase {

	private const KEY     = 'geo-bridge-holdout';
	private const OTHER   = 'unrelated-experiment';
	private const SURFACE = 'single-post-bridge';
	private const SCRIPT  = 'extrachill-experiment-assignment';
	private const SUBJECT = 'visitor-123';

	/** @var array<string, mixed> Definitions the registry filter returns. */
	private array $definitions = array();

	/** @var array<int, array{0: string, 1: array<int, mixed>}> Experiment actions fired. */
	private array $actions = array();

	/** @var string[] Advisory lock and durable read queries, in order. */
	private array $queries = array();

	private int $acquire_result = 1;
	private int $release_result = 1;

	/** @var callable|null Runs once while the lock is being acquired. */
	private $on_acquire = null;

	private bool $break_durable_read = false;

	/** @var WP_Object_Cache Cache to restore after a test swaps it. */
	private $original_cache;

	public function set_up() {
		parent::set_up();
		$this->original_cache = $GLOBALS['wp_object_cache'];
		$this->definitions    = array( self::KEY => $this->definition() );

		add_filter( 'extrachill_experiment_definitions', fn() => $this->definitions, PHP_INT_MAX );
		add_filter( 'query', array( $this, 'filter_query' ) );
		foreach ( array( 'extrachill_experiment_assignment', 'extrachill_experiment_exposure', 'extrachill_experiment_state_changed' ) as $hook ) {
			add_action(
				$hook,
				function ( ...$args ) use ( $hook ) {
					$this->actions[] = array( $hook, $args );
				},
				10,
				99
			);
		}

		extrachill_register_experiment_assignment_script();
		wp_dequeue_script( self::SCRIPT );
	}

	public function tear_down() {
		$GLOBALS['wp_object_cache'] = $this->original_cache; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the suite's cache.
		wp_using_ext_object_cache( false );
		wp_dequeue_script( self::SCRIPT );
		parent::tear_down();
	}

	/**
	 * Answer the MySQL advisory lock, which the SQLite sandbox does not implement.
	 *
	 * @param string $query SQL about to run.
	 */
	public function filter_query( $query ) {
		if ( str_contains( $query, 'GET_LOCK' ) ) {
			$this->queries[] = $query;
			$callback        = $this->on_acquire;
			if ( $callback ) {
				$this->on_acquire = null;
				$callback();
			}
			return 'SELECT ' . $this->acquire_result;
		}
		if ( str_contains( $query, 'RELEASE_LOCK' ) ) {
			$this->queries[] = $query;
			return 'SELECT ' . $this->release_result;
		}
		if ( preg_match( "/^SELECT meta_value FROM \S+ WHERE site_id = \d+ AND meta_key = '" . EXTRACHILL_EXPERIMENT_LIFECYCLE_OPTION . "'/", $query ) ) {
			$this->queries[] = $query;
			if ( $this->break_durable_read ) {
				return 'SELECT meta_value FROM extrachill_missing_table';
			}
		}
		return $query;
	}

	private function definition( array $overrides = array() ): array {
		return array_merge(
			array(
				'key'                  => self::KEY,
				'definition_version'   => 1,
				'assignment_policy'    => 'weighted_random',
				'default_state'        => 'active',
				'default_variant'      => 'control',
				'control_variant'      => 'control',
				'variants'             => array(
					'control'   => 2,
					'treatment' => 3,
				),
				'surfaces'             => array( self::SURFACE ),
				'eligibility_callback' => '__return_true',
			),
			$overrides
		);
	}

	private function definition_without( string ...$fields ): array {
		return array_diff_key( $this->definition(), array_flip( $fields ) );
	}

	private function fixture( string $name ): array {
		return json_decode( (string) file_get_contents( __DIR__ . '/' . $name . '.fixture.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local contract fixture.
	}

	/** Approve one stable subject, as the identity and privacy providers do. */
	private function approve_subject(): void {
		add_filter( 'extrachill_experiment_subject_key', static fn() => self::SUBJECT );
		add_filter( 'extrachill_experiment_measurement_eligible', '__return_true' );
	}

	private function resolve( string $key = self::KEY ): array {
		return extrachill_resolve_experiment_assignment( $key, self::SURFACE );
	}

	private function metadata( string $variant ): array {
		return array(
			'experiment_key'     => self::KEY,
			'definition_version' => 1,
			'assignment_policy'  => 'weighted_random',
			'variant'            => $variant,
			'surface'            => self::SURFACE,
		);
	}

	private function token( string $variant, ?int $issued = null ): string {
		return extrachill_experiment_exposure_token( $this->metadata( $variant ), self::SUBJECT, array(), $issued );
	}

	/** Validate a token against assignment metadata, optionally tampered. */
	private function validate( string $token, string $variant, array $tamper = array(), ?int $now = null ) {
		$args = array_merge( $this->metadata( $variant ), array( 'context' => array() ), $tamper );
		return extrachill_validate_experiment_exposure( self::KEY, $args['definition_version'], $args['assignment_policy'], $args['variant'], self::SURFACE, $args['context'], $token, $now );
	}

	private function record( string $token, string $variant, int $version = 1 ) {
		return wp_get_ability( 'extrachill/record-experiment-exposure' )->execute(
			array_merge(
				$this->metadata( $variant ),
				array(
					'definition_version' => $version,
					'exposure_token'     => $token,
				)
			)
		);
	}

	private function transition( string $state, int $version = 1, string $key = self::KEY ) {
		return extrachill_transition_experiment_state( $key, $version, $state );
	}

	private function record_state( string $state, int $version = 1 ): array {
		return array(
			'definition_version' => $version,
			'state'              => $state,
		);
	}

	private function store( $value ): void {
		update_site_option( EXTRACHILL_EXPERIMENT_LIFECYCLE_OPTION, $value );
	}

	private function stored() {
		return get_site_option( EXTRACHILL_EXPERIMENT_LIFECYCLE_OPTION );
	}

	/** Write the lifecycle row behind WordPress's cache, as another request would. */
	private function write_row( $value ): void {
		global $wpdb;
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Simulates a concurrent request's committed write.
			$wpdb->sitemeta,
			array( 'meta_value' => maybe_serialize( $value ) ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Exact row fixture.
			array(
				'site_id'  => get_current_network_id(),
				'meta_key' => EXTRACHILL_EXPERIMENT_LIFECYCLE_OPTION, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Exact row fixture.
			)
		);
	}

	/** Register two experiments, with the first at version two. */
	private function register_pair( string $first = 'inactive', string $second = 'inactive' ): void {
		$this->definitions = array(
			self::KEY   => $this->definition(
				array(
					'definition_version' => 2,
					'default_state'      => 'inactive',
				)
			),
			self::OTHER => $this->definition(
				array(
					'key'           => self::OTHER,
					'default_state' => 'inactive',
				)
			),
		);
		$this->store(
			array(
				self::KEY   => $this->record_state( $first, 2 ),
				self::OTHER => $this->record_state( $second ),
			)
		);
	}

	/** Swap in core's object cache with recorded adds and switchable site-option faults. */
	private function use_instrumented_cache() {
		$cache = new class() extends WP_Object_Cache {
			public array $added        = array();
			public bool $fail_set      = false;
			public bool $fail_delete   = false;
			public bool $corrupt_write = false;

			public function add( $key, $data, $group = 'default', $expire = 0 ) {
				$this->added[] = compact( 'key', 'group', 'expire' );
				return parent::add( $key, $data, $group, $expire );
			}

			public function set( $key, $data, $group = 'default', $expire = 0 ) {
				if ( 'site-options' === $group && $this->fail_set ) {
					return false;
				}
				if ( 'site-options' === $group && $this->corrupt_write && str_ends_with( (string) $key, ':' . EXTRACHILL_EXPERIMENT_LIFECYCLE_OPTION ) ) {
					$data = array( 'mismatch' => true );
				}
				return parent::set( $key, $data, $group, $expire );
			}

			public function delete( $key, $group = 'default', $deprecated = false ) {
				return 'site-options' === $group && $this->fail_delete ? false : parent::delete( $key, $group, $deprecated );
			}
		};
		$cache->add_global_groups( array_keys( $this->original_cache->global_groups ) );
		$GLOBALS['wp_object_cache'] = $cache; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored in tear_down().
		return $cache;
	}

	/** Grant super admin; the sandbox installs site_admins as "" and core needs an array. */
	private function grant_network_admin( int $user_id ): void {
		if ( ! is_array( get_site_option( 'site_admins' ) ) ) {
			update_site_option( 'site_admins', array( 'admin' ) );
		}
		$this->assertTrue( grant_super_admin( $user_id ) );
	}

	private function assert_error( string $code, $actual ): void {
		$this->assertWPError( $actual );
		$this->assertSame( $code, $actual->get_error_code() );
	}

	private function assert_lock_released(): void {
		$this->assertStringContainsString( 'RELEASE_LOCK', (string) end( $this->queries ) );
	}

	public function test_definition_normalizes_and_maps_every_bucket(): void {
		$normalized = extrachill_normalize_experiment_definition( $this->definition() );

		$this->assertIsArray( $normalized );
		foreach ( array( 'control', 'control', 'treatment', 'treatment', 'treatment', 'control' ) as $bucket => $variant ) {
			$this->assertSame( $variant, extrachill_experiment_variant_for_bucket( $normalized, $bucket ), "Bucket {$bucket}" );
		}
	}

	public function test_blog_contract_definition_normalizes_exactly(): void {
		$fixture  = $this->fixture( 'blog-experiment-contract' );
		$expected = $fixture['definition'];
		$this->assertSame( 'extrachill_blog_geographic_bridge_experiment_eligible', $expected['eligibility_callback'] );
		$this->assertTrue( $fixture['non_active_contract']['normal_geography'] );
		unset( $expected['eligibility_callback'] );
		$normalized = extrachill_normalize_experiment_definition( array_merge( $expected, array( 'eligibility_callback' => '__return_true' ) ), self::KEY );

		$this->assertIsArray( $normalized );
		$this->assertSame( $expected, array_intersect_key( $normalized, $expected ) );
	}

	public function test_analytics_contract_matches_network(): void {
		$network   = $this->fixture( 'experiment-contract' );
		$analytics = $this->fixture( 'analytics-experiment-contract' );

		$this->assertSame( EXTRACHILL_EXPERIMENT_MAX_DEFINITION_VERSION, $analytics['definition_version']['maximum'] );
		$this->assertSame( EXTRACHILL_EXPERIMENT_ASSIGNMENT_POLICY, $analytics['assignment_policy'] );
		$this->assertSame( $network['metadata_keys'], $analytics['metadata_keys'] );
		$this->assertSame( $network['server_actions'], $analytics['server_actions'] );
	}

	/** @dataProvider invalid_definitions */
	public function test_invalid_definition_is_rejected( array $overrides, array $missing = array() ): void {
		$definition = array_merge( $this->definition_without( ...$missing ), $overrides );

		$this->assertNull( extrachill_normalize_experiment_definition( $definition, self::KEY ) );
	}

	public static function invalid_definitions(): array {
		$weights       = static fn( $treatment ): array => array(
			'variants' => array(
				'control'   => 2,
				'treatment' => $treatment,
			),
		);
		$many_variants = array();
		for ( $index = 0; $index <= EXTRACHILL_EXPERIMENT_MAX_VARIANTS; ++$index ) {
			$many_variants[ 'variant-' . $index ] = 1;
		}

		return array(
			'zero weight'               => array( $weights( 0 ) ),
			'non-integer weight'        => array( $weights( '3' ) ),
			'weight above maximum'      => array( $weights( EXTRACHILL_EXPERIMENT_MAX_VARIANT_WEIGHT + 1 ) ),
			'total above maximum'       => array(
				array(
					'variants' => array(
						'control'   => 400000,
						'treatment' => 400000,
						'holdout'   => 200001,
					),
				),
			),
			'default is not control'    => array( array( 'control_variant' => 'treatment' ) ),
			'too many variants'         => array(
				array(
					'variants'        => $many_variants,
					'default_variant' => 'variant-0',
					'control_variant' => 'variant-0',
				),
			),
			'too many surfaces'         => array( array( 'surfaces' => array_map( static fn( $index ) => 'surface-' . $index, range( 0, EXTRACHILL_EXPERIMENT_MAX_SURFACES ) ) ) ),
			'missing key'               => array( array(), array( 'key' ) ),
			'mismatched key'            => array( array( 'key' => 'other-experiment' ) ),
			'zero version'              => array( array( 'definition_version' => 0 ) ),
			'version above maximum'     => array( array( 'definition_version' => EXTRACHILL_EXPERIMENT_MAX_DEFINITION_VERSION + 1 ) ),
			'unknown assignment policy' => array( array( 'assignment_policy' => 'deterministic' ) ),
			'missing default state'     => array( array(), array( 'default_state' ) ),
		);
	}

	public function test_maximum_weights_are_accepted(): void {
		$normalized = extrachill_normalize_experiment_definition(
			$this->definition(
				array(
					'variants' => array(
						'control'   => EXTRACHILL_EXPERIMENT_MAX_VARIANT_WEIGHT,
						'treatment' => EXTRACHILL_EXPERIMENT_MAX_VARIANT_WEIGHT,
					),
				)
			)
		);

		$this->assertIsArray( $normalized );
		$this->assertSame( EXTRACHILL_EXPERIMENT_MAX_TOTAL_WEIGHT, $normalized['total_weight'] );
	}

	public function test_legacy_definition_migrates_to_active_version_one(): void {
		$legacy = extrachill_normalize_experiment_definition( $this->definition_without( 'key', 'definition_version', 'assignment_policy', 'default_state' ), self::KEY );

		$this->assertSame( 1, $legacy['definition_version'] );
		$this->assertSame( 'active', $legacy['default_state'] );
		$this->assertSame( 'weighted_random', $legacy['assignment_policy'] );
	}

	public function test_draws_are_bounded_and_unbiased(): void {
		$max = EXTRACHILL_EXPERIMENT_MAX_TOTAL_WEIGHT;

		$this->assertLessThanOrEqual( 2147483647, EXTRACHILL_EXPERIMENT_DRAW_RANGE - 1 );
		$this->assertNull( extrachill_experiment_unbiased_bucket( 'seed', 0 ) );
		$this->assertNull( extrachill_experiment_unbiased_bucket( 'seed', $max + 1 ) );
		$this->assertSame( 999999, extrachill_experiment_reduce_draw( 267999999, $max ) );
		$this->assertNull( extrachill_experiment_reduce_draw( 268000000, $max ) );
		$this->assertNull( extrachill_experiment_reduce_draw( EXTRACHILL_EXPERIMENT_DRAW_RANGE - 1, $max ) );
		$this->assertSame( 429057, extrachill_experiment_unbiased_bucket( 'rejection-355', $max ) );
	}

	/** @dataProvider golden_vectors */
	public function test_allocation_matches_golden_vector( string $subject, int $bucket, string $variant ): void {
		$normalized = extrachill_normalize_experiment_definition( $this->definition() );

		$this->assertSame( $bucket, extrachill_experiment_unbiased_bucket( self::KEY . "\0" . $subject, 5 ) );
		$this->assertSame( $variant, extrachill_allocate_experiment_variant( self::KEY, $normalized, $subject ) );
		$this->assertSame( $variant, extrachill_allocate_experiment_variant( self::KEY, $normalized, $subject ), 'Allocation repeats.' );
	}

	public static function golden_vectors(): array {
		return array(
			array( 'vector-0', 3, 'treatment' ),
			array( 'vector-1', 1, 'control' ),
			array( 'vector-3', 2, 'treatment' ),
			array( 'vector-5', 4, 'treatment' ),
			array( 'vector-9', 0, 'control' ),
		);
	}

	public function test_registry_over_its_cap_fails_closed(): void {
		$this->definitions = array();
		for ( $index = 0; $index < EXTRACHILL_EXPERIMENT_MAX_DEFINITIONS; ++$index ) {
			$this->definitions[ 'bounded-' . $index ] = $this->definition( array( 'key' => 'bounded-' . $index ) );
		}
		$this->assertCount( EXTRACHILL_EXPERIMENT_MAX_DEFINITIONS, extrachill_get_normalized_experiment_definitions() );

		$this->definitions['one-more'] = $this->definition( array( 'key' => 'one-more' ) );
		$this->assertSame( array(), extrachill_get_normalized_experiment_definitions() );
	}

	public function test_missing_or_privacy_excluded_subject_gets_unmeasured_control(): void {
		$missing = $this->resolve();
		$this->assertSame( 'control', $missing['variant'] );
		$this->assertFalse( $missing['measurement_eligible'] );

		wp_set_current_user( self::factory()->user->create() );
		$excluded = $this->resolve();
		$this->assertSame( 'control', $excluded['variant'] );
		$this->assertFalse( $excluded['measurement_eligible'] );
	}

	public function test_assignment_is_measured_with_an_opaque_proof_and_one_hook(): void {
		$this->approve_subject();
		$contract = $this->fixture( 'experiment-contract' );
		$assigned = $this->resolve();

		$this->assertTrue( $assigned['measurement_eligible'] );
		$this->assertContains( $assigned['variant'], array( 'control', 'treatment' ) );

		$claims = extrachill_verify( 'network.experiment_exposure', $assigned['exposure_token'] );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{32}$/D', $claims['n'] );
		$this->assertSame( wp_hash( 'experiment-subject|' . self::SUBJECT, 'auth' ), $claims['subject_hash'] );
		$this->assertSame( wp_hash( 'experiment-context|' . extrachill_experiment_context_json( array() ), 'auth' ), $claims['context_hash'] );
		$this->assertNotSame( hash( 'sha256', self::SUBJECT ), $claims['subject_hash'] );
		$this->assertStringNotContainsString( self::SUBJECT, (string) wp_json_encode( $claims ) );

		$this->assertCount( 1, $this->actions );
		list( $hook, $args ) = $this->actions[0];
		$this->assertSame( $contract['server_actions']['assignment'], $hook );
		$this->assertCount( $contract['server_actions']['accepted_args'], $args );
		$this->assertSame( $contract['metadata_keys'], array_keys( $args[0] ) );
	}

	public function test_exposure_proof_only_validates_for_its_own_assignment(): void {
		$this->approve_subject();
		$assigned = $this->resolve();
		$token    = $assigned['exposure_token'];
		$variant  = $assigned['variant'];

		$this->assertSame( $this->metadata( $variant ), $this->validate( $token, $variant ) );
		$this->assertNull( $this->validate( $token . '0', $variant ), 'Tampered signature.' );
		$wrong_purpose = extrachill_sign( 'events.my_shows_scope', extrachill_verify( 'network.experiment_exposure', $token ), 3600 );
		$this->assertNull( $this->validate( $wrong_purpose, $variant ), 'Wrong purpose.' );
		foreach (
			array(
				'definition_version' => 2,
				'assignment_policy'  => 'other_policy',
				'variant'            => 'control' === $variant ? 'treatment' : 'control',
				'context'            => array( 'post_id' => '99' ),
			) as $field => $value
		) {
			$this->assertNull( $this->validate( $token, $variant, array( $field => $value ) ), "Tampered {$field}." );
		}
	}

	public function test_expired_and_tampered_proofs_cannot_be_used(): void {
		$this->approve_subject();
		wp_using_ext_object_cache( true );
		$variant = $this->resolve()['variant'];
		$now     = time();
		$token   = $this->token( $variant, $now );
		$expired = $now + EXTRACHILL_EXPERIMENT_EXPOSURE_TOKEN_TTL + 1;

		$this->assertNull( $this->validate( $token, $variant, array(), $expired ) );
		$this->assertFalse( extrachill_consume_experiment_exposure_token( $token, $expired ) );
		$this->assertFalse( extrachill_consume_experiment_exposure_token( $token . '0', $now ) );
	}

	public function test_same_second_assignments_get_independent_proofs(): void {
		$this->approve_subject();
		$variant = $this->resolve()['variant'];
		$now     = time();
		$first   = $this->token( $variant, $now );
		$second  = $this->token( $variant, $now );

		$this->assertNotSame( $first, $second );
		$this->assertIsArray( $this->validate( $first, $variant, array(), $now ) );
		$this->assertIsArray( $this->validate( $second, $variant, array(), $now ) );
	}

	public function test_future_skew_proof_marker_spans_its_remaining_validity(): void {
		$this->approve_subject();
		wp_using_ext_object_cache( true );
		$cache   = $this->use_instrumented_cache();
		$variant = $this->resolve()['variant'];
		$now     = time();
		$token   = $this->token( $variant, $now + EXTRACHILL_EXPERIMENT_EXPOSURE_FUTURE_SKEW );
		$this->assertIsArray( $this->validate( $token, $variant, array(), $now ) );

		$cache->added = array();
		$this->assertTrue( extrachill_consume_experiment_exposure_token( $token, $now ) );
		$this->assertSame( EXTRACHILL_EXPERIMENT_EXPOSURE_TOKEN_TTL + EXTRACHILL_EXPERIMENT_EXPOSURE_FUTURE_SKEW, $cache->added[0]['expire'] );
	}

	public function test_concurrent_requests_consume_a_proof_once(): void {
		$this->approve_subject();
		wp_using_ext_object_cache( true );
		$cache   = $this->use_instrumented_cache();
		$variant = $this->resolve()['variant'];
		$now     = time();
		$token   = $this->token( $variant, $now - 1 );
		$this->assertIsArray( $this->validate( $token, $variant, array(), $now ) );
		$this->assertIsArray( $this->validate( $token, $variant, array(), $now ) );

		$cache->added = array();
		$this->assertTrue( extrachill_consume_experiment_exposure_token( $token, $now ) );
		// The marker group is network-global, so the replay loses from another site too.
		switch_to_blog( 9 );
		try {
			$this->assertFalse( extrachill_consume_experiment_exposure_token( $token, $now ) );
		} finally {
			restore_current_blog();
		}
		$this->assertSame( EXTRACHILL_EXPERIMENT_EXPOSURE_CACHE_GROUP, $cache->added[0]['group'] );
		$this->assertStringStartsWith( 'exposure_', $cache->added[0]['key'] );
		$this->assertGreaterThan( 0, $cache->added[0]['expire'] );
		$this->assertLessThanOrEqual( EXTRACHILL_EXPERIMENT_EXPOSURE_TOKEN_TTL, $cache->added[0]['expire'] );
	}

	public function test_assignment_is_stable_across_sites(): void {
		$this->approve_subject();
		$variant = $this->resolve()['variant'];

		switch_to_blog( 9 );
		try {
			$this->assertSame( $variant, $this->resolve()['variant'] );
		} finally {
			restore_current_blog();
		}
	}

	public function test_consumer_denial_overrides_an_approved_subject(): void {
		$this->approve_subject();
		$this->definitions[ self::KEY ]['eligibility_callback'] = '__return_false';
		$denied = $this->resolve();

		$this->assertSame( 'control', $denied['variant'] );
		$this->assertFalse( $denied['measurement_eligible'] );
		$this->assertSame( '', extrachill_experiment_attributes( self::KEY, self::SURFACE ) );
		$this->assertFalse( wp_script_is( self::SCRIPT, 'enqueued' ) );
	}

	public function test_attributes_are_cache_neutral_and_enqueue_the_script(): void {
		$this->approve_subject();
		$markup = extrachill_experiment_attributes( self::KEY, self::SURFACE, array( 'post_id' => 42 ) );

		$this->assertStringContainsString( 'data-ec-experiment-key="geo-bridge-holdout"', $markup );
		$this->assertStringContainsString( 'data-ec-experiment-variant="control"', $markup );
		$this->assertStringNotContainsString( self::SUBJECT, $markup );
		$this->assertTrue( wp_script_is( self::SCRIPT, 'enqueued' ) );
	}

	public function test_invalid_registration_produces_no_assignment(): void {
		$this->approve_subject();
		$this->definitions = array( 'broken' => $this->definition( array( 'control_variant' => 'treatment' ) ) );
		$broken            = $this->resolve( 'broken' );

		$this->assertSame( '', $broken['variant'] );
		$this->assertFalse( $broken['measurement_eligible'] );
	}

	public function test_public_abilities_are_registered_with_bounded_schemas(): void {
		$resolve  = wp_get_ability( 'extrachill/resolve-experiment-assignment' );
		$exposure = wp_get_ability( 'extrachill/record-experiment-exposure' );

		$this->assertTrue( $resolve->get_meta_item( 'show_in_rest' ) );
		$this->assertTrue( $resolve->get_meta_item( 'annotations' )['readonly'] );
		$this->assertSame( 10, $resolve->get_input_schema()['properties']['context']['maxProperties'] );
		$this->assertTrue( $exposure->get_meta_item( 'show_in_rest' ) );
		$this->assertContains( 'exposure_token', $exposure->get_input_schema()['required'] );
	}

	/** Runs the registered schemas, which rejected every real token before #1352. */
	public function test_resolve_and_exposure_abilities_round_trip_a_token(): void {
		wp_using_ext_object_cache( true );
		$resolve = wp_get_ability( 'extrachill/resolve-experiment-assignment' );
		$input   = array(
			'experiment_key' => self::KEY,
			'surface'        => self::SURFACE,
		);
		$this->assertSame( '', $resolve->execute( $input )['exposure_token'], 'The ineligible empty token passes the output schema.' );

		$this->approve_subject();
		$assigned      = $resolve->execute( $input );
		$this->actions = array();
		$token         = $assigned['exposure_token'];
		$variant       = $assigned['variant'];
		$contract      = $this->fixture( 'experiment-contract' );

		$this->assertTrue( $this->record( $token, $variant )['accepted'] );
		$this->assertCount( 1, $this->actions );
		$this->assertSame( $contract['server_actions']['exposure'], $this->actions[0][0] );
		$this->assertCount( 1, $this->actions[0][1] );
		$this->assertSame( $contract['metadata_keys'], array_keys( $this->actions[0][1][0] ) );

		$this->assert_error( 'experiment_exposure_already_consumed', $this->record( $token, $variant ) );
		$forged = substr( $token, 0, -4 ) . strrev( substr( $token, -4 ) ) . 'A';
		$this->assertWPError( $this->record( $forged, $variant ) );
		$this->assertWPError( $this->record( '1700000000.' . str_repeat( '0', 32 ) . '.' . str_repeat( '0', 64 ), $variant ) );
		$this->assert_error( 'ability_invalid_input', $this->record( '', $variant ) );
		$this->assert_error( 'ability_invalid_input', $this->record( 'not-a-token', $variant ) );
		$this->assertCount( 1, $this->actions, 'Rejected exposures emit nothing.' );
	}

	public function test_exposure_fails_closed_without_a_shared_cache(): void {
		$this->approve_subject();
		$assigned      = $this->resolve();
		$this->actions = array();

		$this->assertWPError( $this->record( $assigned['exposure_token'], $assigned['variant'] ) );
		$this->assertSame( array(), $this->actions );
	}

	public function test_inactive_default_abstains_until_an_operator_activates(): void {
		$this->approve_subject();
		$this->definitions[ self::KEY ]['default_state'] = 'inactive';
		$this->assert_abstains();
		$this->assertFalse( $this->stored() );

		$result = $this->transition( 'active' );
		$this->assertSame( array( 'inactive', 'active' ), array( $result['previous_state'], $result['state'] ) );
		$this->assertCount( 1, $this->actions );
		$this->assertSame( 'extrachill_experiment_state_changed', $this->actions[0][0] );
		$this->assertSame( array( 'experiment_key', 'definition_version', 'previous_state', 'state' ), array_keys( $this->actions[0][1][0] ) );
		$this->assertSame( array( self::KEY => $this->record_state( 'active' ) ), $this->stored() );
		$this->assertTrue( extrachill_experiment_is_active( self::KEY, self::SURFACE ) );

		$assigned = $this->resolve();
		$this->assertTrue( $assigned['measurement_eligible'] );
		$this->assertSame( 1, $assigned['definition_version'] );
		$this->assertSame( 'weighted_random', $assigned['assignment_policy'] );
	}

	/** Assert the experiment assigns, renders, enqueues and reports nothing. */
	private function assert_abstains(): void {
		$contract      = $this->fixture( 'blog-experiment-contract' )['non_active_contract'];
		$this->actions = array();
		wp_dequeue_script( self::SCRIPT );
		$assignment = $this->resolve();

		$this->assertSame( $contract['assigned_variant'], $assignment['variant'] );
		$this->assertFalse( $assignment['measurement_eligible'] );
		$this->assertFalse( extrachill_experiment_is_active( self::KEY, self::SURFACE ) );
		$this->assertSame( '', extrachill_experiment_attributes( self::KEY, self::SURFACE ) );
		$this->assertFalse( wp_script_is( self::SCRIPT, 'enqueued' ) );
		$this->assertSame( array(), $this->actions );
	}

	public function test_paused_and_completed_states_abstain(): void {
		$this->approve_subject();
		$this->assertSame( array( 'inactive', 'paused', 'completed' ), $this->fixture( 'blog-experiment-contract' )['non_active_contract']['states'] );
		$assigned = $this->resolve();

		$this->assertSame( 'paused', $this->transition( 'paused' )['state'] );
		$this->assertNull( $this->validate( $assigned['exposure_token'], $assigned['variant'] ), 'Pausing revokes issued proofs.' );
		$this->assert_abstains();

		$this->assertSame( 'active', $this->transition( 'active' )['state'] );
		$this->assertSame( 'completed', $this->transition( 'completed' )['state'] );
		$this->assert_abstains();
		$this->assert_error( 'invalid_experiment_state_transition', $this->transition( 'active' ) );
	}

	public function test_new_definition_version_restarts_a_completed_experiment(): void {
		$this->store( array( self::KEY => $this->record_state( 'completed' ) ) );
		$this->definitions[ self::KEY ] = $this->definition(
			array(
				'definition_version' => 2,
				'default_state'      => 'inactive',
			)
		);

		$this->assertFalse( extrachill_experiment_is_active( self::KEY ) );
		$this->assertSame( 2, $this->transition( 'active', 2 )['definition_version'] );
		$this->assertIsArray( $this->transition( 'paused', 2 ) );
		$this->assertSame( 'completed', $this->transition( 'completed', 2 )['state'] );
		$this->assert_error( 'experiment_definition_version_mismatch', $this->transition( 'active', 1 ) );
		$this->assert_error( 'experiment_not_registered', $this->transition( 'active', 1, 'unknown-option-key' ) );
	}

	public function test_corrupt_option_fails_closed_and_is_not_overwritten(): void {
		$this->store( 'corrupt' );

		$this->assertFalse( extrachill_experiment_is_active( self::KEY ) );
		$this->assert_error( 'invalid_experiment_lifecycle_option', $this->transition( 'active' ) );
		$this->assertSame( 'corrupt', $this->stored() );
	}

	public function test_orphaned_records_are_reported_then_pruned(): void {
		$this->register_pair();
		$this->store(
			array(
				self::KEY            => $this->record_state( 'completed', 1 ),
				self::OTHER          => $this->record_state( 'active' ),
				'removed-experiment' => $this->record_state( 'paused', 4 ),
				'unknown-broken'     => 'corrupt',
			)
		);

		$lifecycle = extrachill_get_experiment_lifecycle_option();
		$this->assertTrue( $lifecycle['valid'] );
		$this->assertSame( array( 'removed-experiment', 'unknown-broken' ), array_column( $lifecycle['orphaned'], 'key' ) );
		$this->assertSame( 0, $lifecycle['orphaned'][1]['definition_version'] );
		$this->assertTrue( extrachill_experiment_is_active( self::OTHER ) );

		$list = extrachill_list_experiments();
		$this->assertSame( 2, $list['orphan_count'] );
		$this->assertFalse( $list['orphan_samples_truncated'] );
		$this->assertCount( 4, $list['items'] );
		$this->assertTrue( $list['items'][2]['orphaned'] );
		$this->assertFalse( $list['items'][2]['registered'] );
		$this->assertSame( array( 4, 'paused' ), array( $list['items'][2]['definition_version'], $list['items'][2]['state'] ) );
		$this->assertSame( array( 0, 'inactive' ), array( $list['items'][3]['definition_version'], $list['items'][3]['state'] ) );

		$this->assertIsArray( $this->transition( 'inactive', 2 ) );
		$this->assertSame(
			array(
				self::KEY   => $this->record_state( 'inactive', 2 ),
				self::OTHER => $this->record_state( 'active' ),
			),
			$this->stored()
		);
	}

	public function test_invalid_registered_state_is_isolated_and_repairable(): void {
		$this->register_pair( 'unknown', 'active' );

		$this->assertTrue( extrachill_get_experiment_lifecycle_option()['valid'] );
		$this->assertFalse( extrachill_experiment_is_active( self::KEY ) );
		$this->assertTrue( extrachill_experiment_is_active( self::OTHER ) );

		$this->assertIsArray( $this->transition( 'active', 2 ) );
		$this->assertTrue( extrachill_experiment_is_active( self::KEY ) );
		$this->assertTrue( extrachill_experiment_is_active( self::OTHER ) );
	}

	public function test_over_bound_option_is_capped_and_recoverable(): void {
		$this->register_pair( 'inactive', 'active' );
		$option = $this->stored();
		for ( $index = 0; $index <= EXTRACHILL_EXPERIMENT_MAX_LIFECYCLE_RECORDS; ++$index ) {
			$option[ 'removed-' . $index ] = $this->record_state( 'completed' );
		}
		$this->store( $option );

		$lifecycle = extrachill_get_experiment_lifecycle_option();
		$list      = extrachill_list_experiments();
		$this->assertTrue( $lifecycle['over_bound'] );
		$this->assertTrue( extrachill_experiment_is_active( self::OTHER ) );
		$this->assertCount( EXTRACHILL_EXPERIMENT_MAX_ORPHAN_SAMPLES, $lifecycle['orphaned'] );
		$this->assertTrue( $lifecycle['orphan_samples_truncated'] );
		$this->assertSame( EXTRACHILL_EXPERIMENT_MAX_REPORTED_ORPHANS, $list['orphan_count'] );
		$this->assertLessThanOrEqual( EXTRACHILL_EXPERIMENT_MAX_LIST_ITEMS, count( $list['items'] ) );
		$this->assertTrue( $list['lifecycle_over_bound'] );

		$this->assertIsArray( $this->transition( 'inactive', 2 ) );
		$this->assertCount( 2, $this->stored() );
		$this->assertTrue( extrachill_experiment_is_active( self::OTHER ) );
	}

	public function test_locked_write_reads_the_durable_row_and_repairs_the_cache(): void {
		$this->register_pair();
		$this->assertSame( 'inactive', $this->stored()[ self::OTHER ]['state'] );
		$keys = extrachill_experiment_lifecycle_cache_keys();
		wp_cache_set( $keys['notoptions'], array( EXTRACHILL_EXPERIMENT_LIFECYCLE_OPTION => true ), 'site-options' );
		$this->queries    = array();
		$this->on_acquire = fn() => $this->write_row(
			array(
				self::KEY   => $this->record_state( 'inactive', 2 ),
				self::OTHER => $this->record_state( 'active' ),
			)
		);

		$this->assertIsArray( $this->transition( 'active', 2 ) );
		$expected = array(
			self::KEY   => $this->record_state( 'active', 2 ),
			self::OTHER => $this->record_state( 'active' ),
		);
		$this->assertSame( $expected, extrachill_read_experiment_lifecycle_option_durable()['value'], 'The concurrent write survives.' );
		$this->assertStringContainsString( 'GET_LOCK', $this->queries[0] );
		$this->assertStringContainsString( 'SELECT meta_value', $this->queries[1] );
		$this->assertSame( $expected, wp_cache_get( $keys['option'], 'site-options' ) );
		$this->assertArrayNotHasKey( EXTRACHILL_EXPERIMENT_LIFECYCLE_OPTION, wp_cache_get( $keys['notoptions'], 'site-options' ) );
	}

	/** @dataProvider cache_faults */
	public function test_cache_fault_returns_an_error_without_an_audit_action( string $fault ): void {
		$cache = $this->use_instrumented_cache();
		$this->register_pair( 'active', 'active' );
		$this->stored();
		if ( 'corrupt_write' === $fault ) {
			add_action(
				'update_site_option_' . EXTRACHILL_EXPERIMENT_LIFECYCLE_OPTION,
				static function () use ( $cache ) {
					$cache->corrupt_write = true;
				}
			);
		} else {
			$cache->$fault = true;
		}

		$this->assert_error( 'experiment_lifecycle_cache_sync_failed', $this->transition( 'paused', 1, self::OTHER ) );
		$this->assertSame( array(), $this->actions );
	}

	public static function cache_faults(): array {
		return array(
			'delete fails'             => array( 'fail_delete' ),
			'set fails'                => array( 'fail_set' ),
			'cache differs from write' => array( 'corrupt_write' ),
		);
	}

	public function test_durable_read_failure_returns_an_error_and_releases_the_lock(): void {
		global $wpdb;
		$this->register_pair( 'active', 'active' );
		$this->queries            = array();
		$this->break_durable_read = true;
		$suppressed               = $wpdb->suppress_errors( true );
		$result                   = $this->transition( 'paused', 1, self::OTHER );
		$wpdb->suppress_errors( $suppressed );

		$this->assert_error( 'experiment_lifecycle_durable_read_failed', $result );
		$this->assertSame( array(), $this->actions );
		$this->assertCount( 3, $this->queries );
		$this->assert_lock_released();
	}

	public function test_durable_write_mismatch_returns_an_error(): void {
		$this->register_pair( 'active', 'active' );
		add_action( 'update_site_option_' . EXTRACHILL_EXPERIMENT_LIFECYCLE_OPTION, fn() => $this->write_row( array( 'mismatch' => true ) ) );

		$this->assert_error( 'experiment_lifecycle_durable_write_mismatch', $this->transition( 'paused', 1, self::OTHER ) );
		$this->assertSame( array(), $this->actions );
	}

	public function test_serialized_transitions_preserve_both_experiments(): void {
		$this->register_pair();
		$this->assertIsArray( $this->transition( 'active', 2 ) );
		$this->assertIsArray( $this->transition( 'active', 1, self::OTHER ) );
		$this->assertTrue( extrachill_experiment_is_active( self::KEY ) );
		$this->assertTrue( extrachill_experiment_is_active( self::OTHER ) );

		$this->queries = array();
		$this->assertWPError( $this->transition( 'inactive', 2 ) );
		$this->assertCount( 3, $this->queries );
		$this->assert_lock_released();
	}

	public function test_lock_contention_writes_nothing_and_can_be_retried(): void {
		$this->register_pair( 'active', 'active' );
		$before               = $this->stored();
		$this->queries        = array();
		$this->acquire_result = 0;

		$this->assert_error( 'experiment_lifecycle_lock_failed', $this->transition( 'paused', 1, self::OTHER ) );
		$this->assertSame( $before, extrachill_read_experiment_lifecycle_option_durable()['value'] );
		$this->assertCount( 1, preg_grep( '/_LOCK/', $this->queries ), 'An unheld lock is not released.' );
		$this->assertStringContainsString( "'extrachill_exp_lifecycle_" . get_current_network_id() . "'", $this->queries[0] );
		$this->assertMatchesRegularExpression( '/, ' . EXTRACHILL_EXPERIMENT_LOCK_WAIT_SECONDS . ' \)$/', $this->queries[0] );

		$this->acquire_result = 1;
		$this->assertSame( 'paused', $this->transition( 'paused', 1, self::OTHER )['state'] );
		$this->assertSame( 'active', $this->stored()[ self::KEY ]['state'] );
		$this->assertSame( array( 'extrachill_experiment_state_changed' ), array_column( $this->actions, 0 ) );
	}

	public function test_lock_release_failure_suppresses_the_audit_action(): void {
		$this->register_pair( 'active', 'paused' );
		$this->release_result = 0;

		$this->assert_error( 'experiment_lifecycle_lock_release_failed', $this->transition( 'active', 1, self::OTHER ) );
		$this->assertSame( array(), $this->actions );
	}

	public function test_only_network_admins_administer_experiments(): void {
		$list       = wp_get_ability( 'extrachill/list-experiments' );
		$transition = wp_get_ability( 'extrachill/transition-experiment-state' );
		$input      = array(
			'experiment_key'     => self::KEY,
			'definition_version' => 1,
			'state'              => 'paused',
		);

		wp_set_current_user( 0 );
		$this->assertNotTrue( $list->check_permissions() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertNotTrue( $transition->check_permissions( $input ) );

		$this->grant_network_admin( get_current_user_id() );
		$this->assertTrue( $transition->check_permissions( $input ) );
		$this->assertSame( 'paused', $transition->execute( $input )['state'] );
		$this->assertFalse( $transition->get_input_schema()['additionalProperties'] );
	}

	public function test_admin_list_matches_its_strict_schema(): void {
		$this->definitions[ self::KEY ]['default_state'] = 'inactive';
		$ability = wp_get_ability( 'extrachill/list-experiments' );
		$user_id = self::factory()->user->create();
		$this->grant_network_admin( $user_id );
		wp_set_current_user( $user_id );
		$list   = $ability->execute();
		$schema = $ability->get_output_schema();
		$item   = $schema['properties']['items']['items'];

		$this->assertCount( 1, $list['items'] );
		$this->assertSame( 'inactive', $list['items'][0]['state'] );
		$this->assertArrayNotHasKey( 'eligibility_callback', $list['items'][0] );
		$this->assertFalse( extrachill_experiment_is_active( 'unregistered' ) );

		$this->assertSame( $schema['required'], array_keys( $list ) );
		$this->assertSame( $schema['required'], array_keys( $schema['properties'] ) );
		$this->assertFalse( $schema['additionalProperties'] );
		$this->assertFalse( $item['additionalProperties'] );
		$this->assertSame( $item['required'], array_keys( $item['properties'] ) );
		$this->assertSame( $item['required'], array_keys( $list['items'][0] ) );
		$this->assertSame( EXTRACHILL_EXPERIMENT_MAX_DEFINITION_VERSION, $item['properties']['definition_version']['maximum'] );
		$this->assertSame( EXTRACHILL_EXPERIMENT_MAX_LIST_ITEMS, $schema['properties']['items']['maxItems'] );
		$this->assertSame( EXTRACHILL_EXPERIMENT_MAX_VARIANTS, $item['properties']['variants']['maxProperties'] );
		$this->assertSame( EXTRACHILL_EXPERIMENT_MAX_SURFACES, $item['properties']['surfaces']['maxItems'] );
		$this->assertSame( EXTRACHILL_EXPERIMENT_MAX_DEFINITIONS, $schema['properties']['registered_count']['maximum'] );
		$this->assertSame( EXTRACHILL_EXPERIMENT_MAX_REPORTED_ORPHANS, $schema['properties']['orphan_count']['maximum'] );
		$this->assertSame( EXTRACHILL_EXPERIMENT_MAX_LIST_ITEMS, EXTRACHILL_EXPERIMENT_MAX_DEFINITIONS + EXTRACHILL_EXPERIMENT_MAX_ORPHAN_SAMPLES );
	}
}
