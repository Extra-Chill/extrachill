<?php
/**
 * Tests for `extrachill/ability-call`'s local-vs-remote routing.
 *
 * The local hop reuses the Agents API substrate's own `agents/ability-call`
 * (via `NetworkDispatch::run_local_ability()`). It refuses these signed-out
 * calls with its own permission error, which proves the local branch was
 * attempted. The remote branch runs extrachill-network's real ownership index
 * and dispatcher; `RemoteSites` answers for the other sites.
 *
 * @package ExtraChillMcp\Tests
 */

declare( strict_types = 1 );

use ExtraChillMcp\Abilities\NetworkAbilityCall;
use ExtraChillMcp\Tests\Support\RemoteSites;

if ( ! class_exists( 'WP_UnitTestCase' ) ) {
	return;
}

require_once __DIR__ . '/Support/siblings.php';

/**
 * @group extrachill-mcp
 * @group network
 */
class NetworkAbilityCallTest extends WP_UnitTestCase {

	private const LOCAL_SCHEMA_ABILITY = 'extrachill-mcp-test/wiki-create';

	private NetworkAbilityCall $call;

	public function set_up(): void {
		parent::set_up();

		RemoteSites::install();

		$this->call = new NetworkAbilityCall( new \ExtraChillMcp\Access() );
	}

	public function tear_down(): void {
		if ( function_exists( 'wp_has_ability' ) && wp_has_ability( self::LOCAL_SCHEMA_ABILITY ) ) {
			wp_unregister_ability( self::LOCAL_SCHEMA_ABILITY );
		}
		parent::tear_down();
	}

	public function test_execute_requires_a_name(): void {
		$result = $this->call->execute( array() );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'extrachill_mcp_ability_call_missing_name', $result->get_error_code() );
	}

	public function test_execute_rejects_recursive_self_call(): void {
		$result = $this->call->execute( array( 'name' => 'extrachill/ability-call' ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'extrachill_mcp_ability_call_recursion', $result->get_error_code() );
	}

	public function test_execute_attempts_the_local_hop_when_the_owner_is_unresolved(): void {
		$result = $this->call->execute( array( 'name' => 'extrachill/get-venue' ) );

		// agents/ability-call refuses the signed-out caller, proving the local
		// branch, not the remote one, was attempted.
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'ability_invalid_permissions', $result->get_error_code() );
	}

	public function test_execute_routes_to_the_remote_hop_when_the_owner_resolves(): void {
		RemoteSites::publish( 'extrachill/get-venue', 'events' );

		$captured = array();

		RemoteSites::$handler = static function ( string $site_key, string $method, string $path, array $args ) use ( &$captured ) {
			$captured[] = array( $site_key, $method, $path, $args );

			return array( 'venue_id' => 4, 'name' => 'The Royal American' );
		};

		$result = $this->call->execute(
			array(
				'name'       => 'extrachill/get-venue',
				'parameters' => array( 'venue_id' => 4 ),
			)
		);

		$this->assertSame(
			array(
				'name'   => 'extrachill/get-venue',
				'site'   => 'events',
				'result' => array( 'venue_id' => 4, 'name' => 'The Royal American' ),
			),
			$result
		);
		$runs = array_values(
			array_filter(
				$captured,
				static fn( array $request ): bool => str_ends_with( $request[2], '/run' )
			)
		);
		$this->assertCount( 1, $runs, 'The remote hop must reach the run route exactly once.' );
		$this->assertSame( 'events', $runs[0][0] );
	}

	/**
	 * A cross-site hop forwards only the user ID, so an agent token's limits
	 * must stop the call before it leaves this site.
	 */
	public function test_agent_token_reaches_only_the_remote_abilities_it_names(): void {
		RemoteSites::publish( 'extrachill/get-venue', 'events' );
		RemoteSites::publish( 'extrachill/update-venue', 'events' );

		$runs                 = array();
		RemoteSites::$handler = static function ( string $site_key, string $method, string $path ) use ( &$runs ) {
			if ( str_ends_with( $path, '/run' ) ) {
				$runs[] = $path;
			}

			return array( 'venue_id' => 4 );
		};

		$call = new NetworkAbilityCall( new \ExtraChillMcp\Access( null, static fn( string $name ): bool => 'extrachill/get-venue' === $name ) );

		foreach ( array( array(), array( 'site' => 'events' ) ) as $site ) {
			$result = $call->execute( array( 'name' => 'extrachill/update-venue' ) + $site );
			$this->assertInstanceOf( WP_Error::class, $result );
			$this->assertSame( 'extrachill_mcp_agent_token_ability_not_allowed', $result->get_error_code() );
		}
		$this->assertSame( array(), $runs, 'A refused ability must never be dispatched.' );

		$this->assertIsArray( $call->execute( array( 'name' => 'extrachill/get-venue' ) ) );
		$this->assertCount( 1, $runs );
	}

	public function test_remote_base64_image_is_returned_as_adapter_content(): void {
		RemoteSites::publish( 'datamachine/web-screenshot', 'events' );
		RemoteSites::$handler = static fn(): array => array(
			'type'         => 'image',
			'mimeType'     => 'image/png',
			'image_base64' => 'iVBORw0KGgo=',
			'url'          => 'https://example.test',
			'final_url'    => 'https://example.test/home',
			'width'        => 1280,
			'height'       => 800,
		);

		$this->assertSame(
			array(
				'type'     => 'image',
				'mimeType' => 'image/png',
				'results'  => "\x89PNG\r\n\x1a\n",
				'_meta'    => array(
					'name'      => 'datamachine/web-screenshot',
					'site'      => 'events',
					'url'       => 'https://example.test',
					'final_url' => 'https://example.test/home',
					'width'     => 1280,
					'height'    => 800,
				),
			),
			$this->call->execute( array( 'name' => 'datamachine/web-screenshot' ) )
		);
	}

	public function test_remote_image_carries_every_non_binary_target_field_in_meta(): void {
		RemoteSites::publish( 'vendor/some-image', 'main' );
		RemoteSites::$handler = static fn(): array => array(
			'type'         => 'image',
			'mimeType'     => 'image/jpeg',
			'image_base64' => 'iVBORw0KGgo=',
			'url'          => 'https://cdn.example.test/flyer.jpg',
			'final_url'    => 'https://cdn.example.test/flyer.jpg?x=1',
			'width'        => 1080,
			'height'       => 1350,
			'slide'        => 0,
			'slide_count'  => 3,
			'permalink'    => 'https://www.example.test/p/abc/',
			'caption'      => 'Tonight at the venue',
			'username'     => 'somevenue',
			'name'         => 'target-name-is-shadowed',
		);

		$result = $this->call->execute( array( 'name' => 'vendor/some-image' ) );

		$this->assertSame( 'image', $result['type'] );
		$this->assertSame( 'image/jpeg', $result['mimeType'] );
		$this->assertSame(
			array(
				'name'        => 'vendor/some-image',
				'site'        => 'main',
				'url'         => 'https://cdn.example.test/flyer.jpg',
				'final_url'   => 'https://cdn.example.test/flyer.jpg?x=1',
				'width'       => 1080,
				'height'      => 1350,
				'slide'       => 0,
				'slide_count' => 3,
				'permalink'   => 'https://www.example.test/p/abc/',
				'caption'     => 'Tonight at the venue',
				'username'    => 'somevenue',
			),
			$result['_meta']
		);
		$this->assertArrayNotHasKey( 'image_base64', $result['_meta'] );
	}

	public function test_execute_surfaces_a_remote_transport_error(): void {
		RemoteSites::publish( 'extrachill/get-venue', 'events' );

		RemoteSites::$handler = static function () {
			return new WP_Error( 'http_request_failed', 'timeout' );
		};

		$result = $this->call->execute( array( 'name' => 'extrachill/get-venue' ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'cross_site_timeout', $result->get_error_code() );
	}

	public function test_execute_keeps_the_upstream_error_code_visible_in_a_generic_transport_message(): void {
		RemoteSites::publish( 'extrachill/get-venue', 'events' );

		// The target's message does not name the code.
		RemoteSites::$handler = static function () {
			return new WP_Error( 'ability_invalid_input', 'Cross-site request failed', array( 'status' => 400 ) );
		};

		$result = $this->call->execute( array( 'name' => 'extrachill/get-venue' ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'ability_invalid_input', $result->get_error_code() );
		$this->assertStringContainsString( 'ability_invalid_input', $result->get_error_message() );

		$data = $result->get_error_data();
		$this->assertSame( 'events', $data['site'] );
		$this->assertSame( 400, $data['status'] );
	}

	public function test_execute_calls_a_remote_readonly_ability_with_empty_parameters(): void {
		RemoteSites::publish( 'extrachill/community-list-forums', 'events' );

		$captured = array();

		RemoteSites::$handler = static function ( string $site_key, string $method, string $path, array $args ) use ( &$captured ) {
			$captured[] = array( $method, $args );

			if ( 'POST' === $method ) {
				return new WP_Error( 'rest_ability_invalid_method', 'Read-only abilities require GET method.', array( 'status' => 405 ) );
			}

			return array( 'forums' => array() );
		};

		$result = $this->call->execute(
			array(
				'name'       => 'extrachill/community-list-forums',
				'parameters' => array(),
			)
		);

		$this->assertIsArray( $result );
		$this->assertSame( array( 'forums' => array() ), $result['result'] );

		// The GET retry must carry an input encoding that survives
		// http_build_query() — an empty array would vanish from the query
		// string and the target would reject the absent input.
		$this->assertSame( 'GET', $captured[1][0] );
		$this->assertSame( array( 'query' => array( 'input' => '' ) ), $captured[1][1] );
	}

	public function test_execute_without_a_site_returns_the_candidate_list_for_an_ambiguous_owner(): void {
		RemoteSites::publish( 'datamachine/instagram-read', 'events', 'wire' );

		$result = $this->call->execute( array( 'name' => 'datamachine/instagram-read' ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'extrachill_mcp_ability_call_ambiguous_owner', $result->get_error_code() );
		$this->assertStringContainsString( 'events, wire', $result->get_error_message() );
		$this->assertStringContainsString( 'site', $result->get_error_message() );

		$data = $result->get_error_data();
		$this->assertSame( array( 'events', 'wire' ), $data['candidate_sites'] );
	}

	public function test_execute_with_an_explicit_site_reaches_a_multi_owner_ability(): void {
		RemoteSites::publish( 'datamachine/instagram-read', 'events', 'wire' );

		$captured = array();
		$forced   = null;

		RemoteSites::$handler = static function ( string $site_key, string $method, string $path, array $args ) use ( &$captured, &$forced ) {
			$captured[] = array( $site_key, $method, $path );
			$forced     = apply_filters( 'ec_cross_site_use_http_loopback', false, $site_key, $method, $path, $args );

			return array( 'posts' => array() );
		};

		$result = $this->call->execute(
			array(
				'name'       => 'datamachine/instagram-read',
				'site'       => 'wire',
				'parameters' => array( 'limit' => 3 ),
			)
		);

		$this->assertIsArray( $result );
		$this->assertSame( 'datamachine/instagram-read', $result['name'] );
		$this->assertSame( 'wire', $result['site'] );
		$this->assertSame( array( 'posts' => array() ), $result['result'] );
		$this->assertSame( 'wire', $captured[0][0] );
		$this->assertTrue( $forced, 'An explicitly-sited call must force the target site\'s own bootstrap over HTTP loopback.' );
	}

	public function test_execute_with_an_explicit_site_validates_against_recorded_owners_and_the_local_key(): void {
		RemoteSites::publish( 'datamachine/instagram-read', 'events', 'wire' );

		$reached_transport = false;

		RemoteSites::$handler = static function () use ( &$reached_transport ) {
			$reached_transport = true;

			return array();
		};

		$result = $this->call->execute(
			array(
				'name' => 'datamachine/instagram-read',
				'site' => 'events',
			)
		);

		$this->assertIsArray( $result, 'A site among the recorded owners must dispatch.' );

		$result = $this->call->execute(
			array(
				'name' => 'extrachill/community-list-forums',
				'site' => 'events',
			)
		);

		$this->assertIsArray( $result, 'An ability unknown to the index must still dispatch to the chosen site.' );

		$reached_transport = false;
		$result            = $this->call->execute(
			array(
				'name' => 'datamachine/instagram-read',
				'site' => 'main',
			)
		);

		// 'main' is the local site, so the local hop is
		// attempted (and agents/ability-call refuses the signed-out caller)
		// rather than a remote dispatch.
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'ability_invalid_permissions', $result->get_error_code() );
		$this->assertFalse( $reached_transport );
	}

	public function test_execute_rejects_an_explicit_remote_site_outside_the_recorded_owners(): void {
		RemoteSites::publish( 'datamachine/instagram-read', 'wire' );

		$result = $this->call->execute(
			array(
				'name' => 'datamachine/instagram-read',
				'site' => 'events',
			)
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'extrachill_mcp_ability_call_site_mismatch', $result->get_error_code() );
		$this->assertStringContainsString( 'wire', $result->get_error_message() );

		$data = $result->get_error_data();
		$this->assertSame( array( 'wire' ), $data['candidate_sites'] );
	}

	public function test_execute_rejects_an_unknown_explicit_site_key(): void {
		$result = $this->call->execute(
			array(
				'name' => 'extrachill/get-venue',
				'site' => 'nope',
			)
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'extrachill_mcp_ability_call_unknown_site', $result->get_error_code() );
		$this->assertStringContainsString( 'events', $result->get_error_message() );
		$this->assertStringContainsString( 'main', $result->get_error_message() );
	}

	/**
	 * Register a local, REST-exposed test ability with the given input schema.
	 *
	 * @param array<string,mixed> $input_schema
	 */
	private function register_local_ability( array $input_schema ): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			$this->markTestSkipped( 'Abilities API unavailable.' );
		}

		if ( ! wp_has_ability_category( 'extrachill-mcp-test' ) ) {
			remove_all_actions( 'wp_abilities_api_categories_init' );
			add_action(
				'wp_abilities_api_categories_init',
				static function (): void {
					wp_register_ability_category(
						'extrachill-mcp-test',
						array(
							'label'       => 'Test',
							'description' => 'Test category.',
						)
					);
				}
			);
			do_action( 'wp_abilities_api_categories_init' );
		}

		// Touch the registry first so its own one-time init does not run
		// our callback a second time.
		wp_has_ability( self::LOCAL_SCHEMA_ABILITY );

		remove_all_actions( 'wp_abilities_api_init' );
		add_action(
			'wp_abilities_api_init',
			static function () use ( $input_schema ): void {
				if ( wp_has_ability( self::LOCAL_SCHEMA_ABILITY ) ) {
					return;
				}

				wp_register_ability(
					self::LOCAL_SCHEMA_ABILITY,
					array(
						'label'               => 'Test wiki create',
						'description'         => 'Test ability.',
						'category'            => 'extrachill-mcp-test',
						'input_schema'        => $input_schema,
						'output_schema'       => array( 'type' => 'object' ),
						'permission_callback' => '__return_true',
						'execute_callback'    => static fn(): array => array( 'ran' => true ),
						'meta'                => array( 'show_in_rest' => true ),
					)
				);
			}
		);
		do_action( 'wp_abilities_api_init' );

		$this->assertTrue( wp_has_ability( self::LOCAL_SCHEMA_ABILITY ) );
	}

	/**
	 * @return array<string,mixed>
	 */
	private function wiki_schema(): array {
		return array(
			'type'       => 'object',
			'required'   => array( 'title' ),
			'properties' => array(
				'title'   => array( 'type' => 'string' ),
				'content' => array( 'type' => 'string' ),
				'parent'  => array( 'type' => 'integer' ),
			),
		);
	}

	public function test_local_ability_rejects_an_unknown_parameter_with_a_suggestion(): void {
		$this->register_local_ability( $this->wiki_schema() );

		$result = $this->call->execute(
			array(
				'name'       => self::LOCAL_SCHEMA_ABILITY,
				'parameters' => array(
					'title'     => 'Test',
					'parent_id' => 199,
				),
			)
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'extrachill_mcp_ability_call_unknown_parameters', $result->get_error_code() );
		$this->assertStringContainsString( '"parent_id"', $result->get_error_message() );
		$this->assertStringContainsString( 'did you mean "parent"', $result->get_error_message() );
		$this->assertStringContainsString( 'title, content, parent', $result->get_error_message() );

		$data = $result->get_error_data();
		$this->assertSame( array( 'parent_id' ), $data['unknown_parameters'] );
		$this->assertSame( array( 'parent_id' => 'parent' ), $data['suggestions'] );
		$this->assertSame( array( 'title', 'content', 'parent' ), $data['valid_parameters'] );
	}

	public function test_local_ability_with_only_valid_parameters_passes_the_gate(): void {
		$this->register_local_ability( $this->wiki_schema() );

		$result = $this->call->execute(
			array(
				'name'       => self::LOCAL_SCHEMA_ABILITY,
				'parameters' => array(
					'title'  => 'Test',
					'parent' => 199,
				),
			)
		);

		// Past the gate, the local hop reaches agents/ability-call, which
		// refuses the signed-out caller.
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'ability_invalid_permissions', $result->get_error_code() );
	}

	public function test_local_schema_allowing_additional_properties_passes_unknown_keys(): void {
		$this->register_local_ability( $this->wiki_schema() + array( 'additionalProperties' => true ) );

		$result = $this->call->execute(
			array(
				'name'       => self::LOCAL_SCHEMA_ABILITY,
				'parameters' => array(
					'title'     => 'Test',
					'parent_id' => 199,
				),
			)
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'ability_invalid_permissions', $result->get_error_code() );
	}

	public function test_local_schema_without_properties_passes_unknown_keys(): void {
		$this->register_local_ability( array( 'type' => 'object' ) );

		$result = $this->call->execute(
			array(
				'name'       => self::LOCAL_SCHEMA_ABILITY,
				'parameters' => array( 'anything' => 1 ),
			)
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'ability_invalid_permissions', $result->get_error_code() );
	}

	/**
	 * Publish `intelligence/wiki-create` on `studio` and record whether the run route was reached.
	 *
	 * @param array<string,mixed> $input_schema
	 */
	private function stub_remote_wiki_create( array $input_schema, bool &$ran ): void {
		RemoteSites::publish( 'intelligence/wiki-create', 'studio' );

		RemoteSites::publish_catalog(
			'studio',
			array(
				array(
					'name'         => 'intelligence/wiki-create',
					'label'        => 'Create wiki article',
					'input_schema' => $input_schema,
				),
			)
		);
		RemoteSites::$handler = static function () use ( &$ran ) {
			$ran = true;

			return array( 'post_id' => 5 );
		};
	}

	public function test_remote_ability_rejects_an_unknown_parameter_before_dispatch(): void {
		$ran = false;
		$this->stub_remote_wiki_create( $this->wiki_schema(), $ran );

		$result = $this->call->execute(
			array(
				'name'       => 'intelligence/wiki-create',
				'parameters' => array(
					'title'     => 'Test',
					'parent_id' => 199,
				),
			)
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'extrachill_mcp_ability_call_unknown_parameters', $result->get_error_code() );
		$this->assertStringContainsString( 'did you mean "parent"', $result->get_error_message() );
		$this->assertFalse( $ran, 'An unknown key must be rejected before the run route is reached.' );
	}

	public function test_explicitly_sited_remote_ability_rejects_an_unknown_parameter(): void {
		$ran = false;
		$this->stub_remote_wiki_create( $this->wiki_schema(), $ran );

		$result = $this->call->execute(
			array(
				'name'       => 'intelligence/wiki-create',
				'site'       => 'studio',
				'parameters' => array( 'parent_id' => 199 ),
			)
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'extrachill_mcp_ability_call_unknown_parameters', $result->get_error_code() );
		$this->assertFalse( $ran );
	}

	public function test_remote_ability_with_only_valid_parameters_dispatches(): void {
		$ran = false;
		$this->stub_remote_wiki_create( $this->wiki_schema(), $ran );

		$result = $this->call->execute(
			array(
				'name'       => 'intelligence/wiki-create',
				'parameters' => array(
					'title'  => 'Test',
					'parent' => 199,
				),
			)
		);

		$this->assertIsArray( $result );
		$this->assertSame( array( 'post_id' => 5 ), $result['result'] );
		$this->assertTrue( $ran );
	}

	public function test_remote_schema_allowing_additional_properties_dispatches(): void {
		$ran = false;
		$this->stub_remote_wiki_create( $this->wiki_schema() + array( 'additionalProperties' => array( 'type' => 'string' ) ), $ran );

		$result = $this->call->execute(
			array(
				'name'       => 'intelligence/wiki-create',
				'parameters' => array( 'parent_id' => '199' ),
			)
		);

		$this->assertIsArray( $result );
		$this->assertTrue( $ran );
	}

	public function test_remote_schema_without_properties_dispatches(): void {
		$ran = false;
		$this->stub_remote_wiki_create( array( 'required' => array( 'title' ) ), $ran );

		$result = $this->call->execute(
			array(
				'name'       => 'intelligence/wiki-create',
				'parameters' => array(
					'title'     => 'Test',
					'parent_id' => 199,
				),
			)
		);

		$this->assertIsArray( $result );
		$this->assertTrue( $ran );
	}
}
