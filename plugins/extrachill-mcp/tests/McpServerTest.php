<?php
/**
 * Tests for the Extra Chill MCP server registration.
 *
 * McpServer::on_mcp_adapter_init() advertises the tool list to mcp-adapter.
 * The regression tests below exist because a prior PHPStan pass deleted the
 * `is_array()` guard on the `extrachill_mcp_tools` filter's return value, on
 * the theory that the filter's own docblock (`@param string[] $tools`) makes
 * the type check redundant. A docblock documents the contract a well-behaved
 * filter should honor; it does not enforce it. Any third-party plugin can
 * hook `extrachill_mcp_tools` and return anything, and `array_values()`
 * throws a TypeError on a non-array. Without the guard, a misbehaving
 * filter fatals server registration instead of falling back to the
 * canonical tool list.
 *
 * @package ExtraChillMcp\Tests
 */

declare( strict_types = 1 );

if ( ! class_exists( 'WP_UnitTestCase' ) ) {
	return;
}

/**
 * Minimal stand-in for \WP\MCP\Core\McpAdapter.
 *
 * McpServer::on_mcp_adapter_init() takes an untyped `$adapter` parameter and
 * calls `create_server()` on it, so a duck-typed stub is sufficient to
 * capture the arguments without booting the real mcp-adapter server.
 */
class ExtraChillMcp_Fake_Mcp_Adapter {

	/** @var array<int, mixed>|null */
	public $captured_args = null;

	/**
	 * @param mixed ...$args
	 */
	public function create_server( ...$args ): void {
		$this->captured_args = $args;
	}
}

/**
 * @group extrachill-mcp
 * @group mcp-server
 */
class McpServerTest extends WP_UnitTestCase {

	/**
	 * Positional index of the `$tools` argument in create_server()'s
	 * signature: id, namespace, route, name, description, version,
	 * transports, error handler, observability handler, tools, resources, prompts.
	 */
	private const TOOLS_ARG_INDEX = 9;

	private \ExtraChillMcp\Server\McpServer $server;
	private bool $registered_category = false;
	private array $registered_abilities = array();

	public function set_up(): void {
		parent::set_up();
		$this->server = new \ExtraChillMcp\Server\McpServer();

		// The isolated fixture can initialize its registries before MCP boots.
		if ( ! wp_has_ability_category( 'extrachill-mcp' ) ) {
			$category = new \ExtraChillMcp\Abilities\CategoryRegistration();
			$category->register();
			do_action( 'wp_abilities_api_categories_init' );
			remove_action( 'wp_abilities_api_categories_init', array( $category, 'register_category' ) );
			$this->registered_category = true;
		}

		$access = new \ExtraChillMcp\Access();
		foreach ( array(
			'extrachill/ability-search' => new \ExtraChillMcp\Abilities\NetworkAbilitySearch( $access ),
			'extrachill/ability-call'   => new \ExtraChillMcp\Abilities\NetworkAbilityCall( $access ),
		) as $name => $ability ) {
			if ( ! wp_has_ability( $name ) ) {
				$ability->register();
				do_action( 'wp_abilities_api_init' );
				remove_action( 'wp_abilities_api_init', array( $ability, 'register_ability' ) );
				$this->registered_abilities[] = $name;
			}
		}
	}

	public function test_http_discovery_and_legacy_initialize(): void {
		wp_set_current_user( self::factory()->user->create() );
		$adapter = new ExtraChillMcp_Fake_Mcp_Adapter();
		$this->server->on_mcp_adapter_init( $adapter );
		$args    = $adapter->captured_args;
		$args[8] = null; // No analytics plugin in the isolated fixture.
		$server  = new \WP\MCP\Core\McpServer( ...$args );
		$factory = new \WP\MCP\Core\McpTransportFactory( $server );
		$http    = new \WP\MCP\Transport\HttpTransport( $factory->create_transport_context() );
		$this->assertNotNull( $server->get_mcp_tool( 'extrachill-ability-call' ) );

		foreach ( array(
			'server/discover' => '2026-07-28',
			'initialize'      => '2025-11-25',
		) as $method => $version ) {
			$request = new WP_REST_Request( 'POST', '/extrachill-mcp/v1/mcp' );
			$request->set_header( 'Content-Type', 'application/json' );
			$client = array(
				'name'    => 'fixture',
				'version' => '1.0',
			);
			if ( 'server/discover' === $method ) {
				$request->set_header( 'MCP-Protocol-Version', $version );
				$request->set_header( 'Mcp-Method', $method );
				$params = array(
					'_meta' => array(
						'io.modelcontextprotocol/protocolVersion' => $version,
						'io.modelcontextprotocol/clientCapabilities' => new stdClass(),
						'io.modelcontextprotocol/clientInfo' => $client,
					),
				);
			} else {
				$params = array(
					'protocolVersion' => $version,
					'capabilities'    => new stdClass(),
					'clientInfo'      => $client,
				);
			}
			$request->set_body(
				wp_json_encode(
					array(
						'jsonrpc' => '2.0',
						'id'      => 1,
						'method'  => $method,
						'params'  => $params,
					)
				)
			);
			$response = $http->handle_request( $request );
			$payload  = json_decode( wp_json_encode( $response->get_data() ), true );
			$this->assertSame( 200, $response->get_status(), wp_json_encode( $payload ) );
			if ( 'initialize' === $method ) {
				$this->assertSame( 'Extra Chill', $payload['result']['serverInfo']['name'] );
				$this->assertSame( $version, $payload['result']['protocolVersion'] );
			} else {
				$this->assertSame( 'complete', $payload['result']['resultType'] );
				$this->assertContains( $version, $payload['result']['supportedVersions'] );
				$this->assertSame( 'Extra Chill', $payload['result']['_meta']['io.modelcontextprotocol/serverInfo']['name'] );
			}
		}
	}

	public function tear_down(): void {
		foreach ( $this->registered_abilities as $name ) {
			wp_unregister_ability( $name );
		}
		if ( $this->registered_category ) {
			wp_unregister_ability_category( 'extrachill-mcp' );
		}
		remove_all_filters( 'extrachill_mcp_tools' );
		parent::tear_down();
	}

	public function test_advertises_exactly_the_two_network_meta_abilities_by_default(): void {
		$adapter = new ExtraChillMcp_Fake_Mcp_Adapter();

		$this->server->on_mcp_adapter_init( $adapter );

		$this->assertIsArray( $adapter->captured_args );
		$this->assert_default_tools( $adapter->captured_args[ self::TOOLS_ARG_INDEX ] );
	}

	public function test_extrachill_mcp_tools_filter_is_honoured(): void {
		add_filter(
			'extrachill_mcp_tools',
			static function () {
				return array( 'custom/tool-one', 'custom/tool-two' );
			}
		);

		$adapter = new ExtraChillMcp_Fake_Mcp_Adapter();
		$this->server->on_mcp_adapter_init( $adapter );

		$this->assertSame(
			array( 'custom/tool-one', 'custom/tool-two' ),
			$adapter->captured_args[ self::TOOLS_ARG_INDEX ]
		);
	}

	/**
	 * @dataProvider malformed_tools_filter_provider
	 *
	 * @param mixed $malformed_tools Value a misbehaving filter might return.
	 */
	public function test_malformed_tools_filter_falls_back_to_canonical_list_without_throwing( $malformed_tools ): void {
		add_filter(
			'extrachill_mcp_tools',
			static function () use ( $malformed_tools ) {
				return $malformed_tools;
			}
		);

		$adapter = new ExtraChillMcp_Fake_Mcp_Adapter();
		$this->server->on_mcp_adapter_init( $adapter );

		$this->assert_default_tools( $adapter->captured_args[ self::TOOLS_ARG_INDEX ] );
	}

	private function assert_default_tools( array $tools ): void {
		$this->assertCount( 2, $tools );
		$this->assertSame( 'extrachill/ability-search', $tools[0] );
		$this->assertInstanceOf( \WP\MCP\Domain\Tools\McpTool::class, $tools[1] );
		$this->assertSame( 'extrachill-ability-call', $tools[1]->get_name() );
	}

	/**
	 * @return array<string, array{0: mixed}>
	 */
	public function malformed_tools_filter_provider(): array {
		return array(
			'null'   => array( null ),
			'string' => array( 'not-an-array' ),
			'false'  => array( false ),
		);
	}
}
