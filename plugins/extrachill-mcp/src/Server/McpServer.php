<?php
/**
 * MCP server registration via wordpress/mcp-adapter.
 *
 * @package ExtraChillMcp
 */

declare( strict_types = 1 );

namespace ExtraChillMcp\Server;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the Extra Chill MCP server with mcp-adapter.
 *
 * Public endpoint: /wp-json/extrachill-mcp/v1/mcp
 *
 * The server advertises exactly two tools: `extrachill/ability-search` for
 * discovery and `extrachill/ability-call` for dispatch (see src/Abilities/).
 * Both are Extra Chill meta-abilities that wrap the Agents API substrate's
 * own `agents/ability-search` / `agents/ability-call` — which stay local-only
 * by design, since the substrate must not learn about Extra Chill's
 * multisite (Extra-Chill/extrachill-mcp#7) — with a fan-out across every
 * known network site, so a client connected to any one site sees the whole
 * network's ability registry. Every other capability on the network is
 * reached through those two, so the advertised tool count stays at two no
 * matter how large the ability registry grows or how many sites the network
 * has.
 *
 * This plugin deliberately owns no tool implementations. Domain behavior lives
 * in the feature plugin that registers the ability; this is transport.
 *
 * Usage is recorded through ExtraChillMcp\Usage\AnalyticsObservabilityHandler
 * rather than the adapter's null handler: Roadie shipped without
 * instrumentation and the one correction that mattered came from two
 * analytics events added late. Two advertised tools also means the adapter's
 * own tags cannot say which capability anyone reached, so the handler pairs
 * them with the resolved ability name recorded by the meta-ability.
 */
final class McpServer {

	/**
	 * Canonical Extra Chill network meta-abilities.
	 */
	private const TOOLS = array(
		'extrachill/ability-search',
		'extrachill/ability-call',
	);


	/**
	 * Transport-level auth gate that advertises where to authenticate.
	 *
	 * Preserves the adapter's default behaviour (a logged-in user) but adds the
	 * `WWW-Authenticate` challenge RFC 9728 requires on a 401, pointing at this
	 * resource's protected-resource metadata.
	 *
	 * Without it the endpoint returns a bare 401 and a client has to guess the
	 * discovery path. Claude happens to probe
	 * `/.well-known/oauth-protected-resource` first, so it connects anyway — but
	 * the MCP authorization spec states clients MUST be able to parse
	 * `WWW-Authenticate` on 401, so a bare one is a conformance gap and a
	 * stricter client would simply fail.
	 *
	 * @return bool Whether the caller may reach the transport.
	 */
	public function transport_permission(): bool {
		if ( is_user_logged_in() ) {
			return true;
		}

		if ( ! headers_sent() && function_exists( 'wp_native_auth_oauth_protected_resource_url' ) ) {
			header(
				sprintf(
					'WWW-Authenticate: Bearer resource_metadata="%s"',
					esc_url_raw( wp_native_auth_oauth_protected_resource_url() )
				)
			);
		}

		return false;
	}

	public function register(): void {
		add_action( 'mcp_adapter_init', array( $this, 'on_mcp_adapter_init' ) );
		( new ImageResultText() )->register();
	}

	/**
	 * @param \WP\MCP\Core\McpAdapter $adapter
	 */
	public function on_mcp_adapter_init( $adapter ): void {
		/**
		 * Filters the tools advertised on the Extra Chill MCP server.
		 *
		 * Adding entries here re-introduces flat tool growth, which the
		 * search/call indirection exists to avoid. Prefer registering a
		 * WordPress ability, on any network site — it becomes reachable
		 * through `extrachill/ability-call` with no change to this server.
		 *
		 * @param string[] $tools Ability names advertised as MCP tools.
		 */
		/** @var mixed $tools */
		$tools = apply_filters( 'extrachill_mcp_tools', self::TOOLS );
		$tools = is_array( $tools ) ? array_values( $tools ) : self::TOOLS;
		foreach ( $tools as $index => $tool ) {
			if ( AbilityCallTool::ABILITY === $tool ) {
				$ability = wp_has_ability( AbilityCallTool::ABILITY ) ? wp_get_ability( AbilityCallTool::ABILITY ) : null;
				if ( $ability && class_exists( \WP\MCP\Domain\Tools\McpToolCallContext::class ) ) {
					$direct_tool = AbilityCallTool::create( $ability, AbilityCallTool::name( $ability ) );
					if ( ! is_wp_error( $direct_tool ) ) {
						$tools[ $index ] = $direct_tool;
						continue;
					}
				}
				// Never fall back to an ability-backed call without the transport gate.
				unset( $tools[ $index ] );
			}
		}

		$adapter->create_server(
			'extrachill-mcp',
			'extrachill-mcp/v1',
			'mcp',
			__( 'Extra Chill', 'extrachill-mcp' ),
			__( 'Search and invoke abilities registered anywhere on the Extra Chill network — editorial, artists, events, venues and bookings, community, shop, and newsletter — regardless of which network site this endpoint is served from. Start with ability-search to discover what is available, then ability-call to run it. Every call is authorized against the connected account, on whichever site actually owns the ability.', 'extrachill-mcp' ),
			EXTRACHILL_MCP_VERSION,
			array( \WP\MCP\Transport\HttpTransport::class ),
			\WP\MCP\Infrastructure\ErrorHandling\ErrorLogMcpErrorHandler::class,
			\ExtraChillMcp\Usage\AnalyticsObservabilityHandler::class,
			array_values( $tools ),
			array(), // resources
			array(), // prompts
			array( $this, 'transport_permission' )
		);
	}
}
