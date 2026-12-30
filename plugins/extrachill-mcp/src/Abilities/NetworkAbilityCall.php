<?php
/**
 * Network-wide ability call meta-ability.
 *
 * @package ExtraChillMcp\Abilities
 */

declare( strict_types = 1 );

namespace ExtraChillMcp\Abilities;

use ExtraChillMcp\Access;
use ExtraChillMcp\Network\NetworkDispatch;
use ExtraChillMcp\Usage\InvocationContext;

defined( 'ABSPATH' ) || exit;

/**
 * Registers `extrachill/ability-call`.
 *
 * Resolves the target ability's owning site via
 * `NetworkDispatch::resolve_owner()` (`ec_get_ability_site_affinity()`
 * underneath), then dispatches: locally through the Agents API substrate's
 * own `agents/ability-call` (reusing its redaction and not-found handling)
 * when the owner is local or unknown, or on the owning site's own
 * `/wp-abilities/v1/abilities/{name}/run` route via
 * `NetworkDispatch::run_ability()` (`ec_cross_site_rest_request()`
 * underneath, which preserves the acting user on both its in-process and
 * HTTP-loopback transports).
 *
 * Abilities registered on MORE than one site resolve to no single owner by
 * design (`ec_get_network_abilities()` refuses to guess). The caller can
 * pass an explicit `site` — validated against the ability's recorded owners
 * — to pick one; without it, an ambiguous owner returns a clear error
 * listing the candidate sites instead of falling through to a local
 * "not registered" on a site that never had the ability
 * (Extra-Chill/extrachill-mcp#22).
 *
 * Authorization is unchanged by the network hop: `WP_Ability::execute()`
 * runs the TARGET ability's own `permission_callback` on the target site
 * with the acting user — the ownership index is built as a super admin (see
 * extrachill-network#196) purely to enumerate what exists, so presence in
 * `agents/ability-search` results is not itself authorization. This class
 * never substitutes its own judgment for that check.
 */
final class NetworkAbilityCall {

	private Access $access;

	public function __construct( Access $access ) {
		$this->access = $access;
	}

	public function register(): void {
		add_action( 'wp_abilities_api_init', array( $this, 'register_ability' ) );
	}

	public function register_ability(): void {
		if ( wp_has_ability( 'extrachill/ability-call' ) ) {
			return;
		}

		wp_register_ability(
			'extrachill/ability-call',
			array(
				'label'               => __( 'Call Network Ability', 'extrachill-mcp' ),
				'description'         => __( 'Invoke a registered ability by name, on whichever Extra Chill network site owns it, with JSON parameters.', 'extrachill-mcp' ),
				'category'            => 'extrachill-mcp',
				'input_schema'        => $this->input_schema(),
				'output_schema'       => $this->output_schema(),
				'execute_callback'    => array( $this, 'execute' ),
				'permission_callback' => array( $this->access, 'permission_callback' ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'idempotent' => false,
					),
				),
			)
		);
	}

	/**
	 * @param array<string,mixed> $input Call input.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function execute( array $input ) {
		$name       = is_string( $input['name'] ?? null ) ? trim( $input['name'] ) : '';
		$parameters = is_array( $input['parameters'] ?? null ) ? $input['parameters'] : array();
		$site       = is_string( $input['site'] ?? null ) ? trim( $input['site'] ) : '';

		if ( '' === $name ) {
			return new \WP_Error( 'extrachill_mcp_ability_call_missing_name', __( 'Ability name is required.', 'extrachill-mcp' ) );
		}

		if ( 'extrachill/ability-call' === $name ) {
			return new \WP_Error( 'extrachill_mcp_ability_call_recursion', __( 'extrachill/ability-call cannot call itself.', 'extrachill-mcp' ) );
		}

		if ( ! $this->access->agent_token_allows( $name ) ) {
			return new \WP_Error(
				'extrachill_mcp_agent_token_ability_not_allowed',
				sprintf(
					/* translators: %s: ability name. */
					__( 'This agent token is not allowed to call "%s".', 'extrachill-mcp' ),
					$name
				),
				array( 'status' => 403 )
			);
		}

		if ( '' !== $site ) {
			return $this->call_explicit_site( $site, $name, $parameters );
		}

		$site_key = NetworkDispatch::resolve_owner( $name );

		// The MCP server advertises two tools, so the transport's own
		// observability sees every call in the network as
		// `extrachill/ability-call`. Record the name the caller actually
		// asked for so `mcp_tool_invoked` can carry it; see
		// ExtraChillMcp\Usage\InvocationContext. Best-effort and never
		// consulted by dispatch.
		InvocationContext::record( $name, $site_key ?? NetworkDispatch::local_site_key() );

		if ( null !== $site_key ) {
			$unknown = $this->reject_unknown_parameters( $name, $parameters, static fn() => NetworkDispatch::remote_input_schema( $site_key, $name ) );
			if ( null !== $unknown ) {
				return $unknown;
			}

			return $this->call_remote( $site_key, $name, $parameters );
		}

		// A null owner is three distinct cases (local / unknown anywhere /
		// ambiguous — see NetworkDispatch::resolve_owner()). Local and
		// unknown degrade correctly through the local hop, but "registered on
		// several sites with no override" would surface as a misleading
		// "not registered" from a site that never owned the ability. Name the
		// candidates instead so the caller can retry with an explicit `site`.
		if ( ( ! function_exists( 'wp_has_ability' ) || ! wp_has_ability( $name ) ) ) {
			$candidates = NetworkDispatch::owner_candidates( $name );

			if ( count( $candidates ) > 1 ) {
				return new \WP_Error(
					'extrachill_mcp_ability_call_ambiguous_owner',
					sprintf(
						/* translators: 1: ability name, 2: comma-separated site keys. */
						__( 'Ability "%1$s" is registered on more than one site (%2$s). Pass "site" to choose which one to run it on.', 'extrachill-mcp' ),
						$name,
						implode( ', ', $candidates )
					),
					array(
						'ability_name'    => $name,
						'candidate_sites' => $candidates,
					)
				);
			}
		}

		return $this->call_local( $name, $parameters );
	}

	/**
	 * Dispatch to a caller-chosen site, validated against the ability's
	 * recorded owners.
	 *
	 * @param array<string,mixed> $parameters
	 * @return array<string,mixed>|\WP_Error
	 */
	private function call_explicit_site( string $site_key, string $name, array $parameters ) {
		$local_site_key = NetworkDispatch::local_site_key();

		if ( $site_key === $local_site_key ) {
			InvocationContext::record( $name, $site_key );

			return $this->call_local( $name, $parameters );
		}

		$known_sites = NetworkDispatch::remote_sites();
		if ( null !== $local_site_key ) {
			$known_sites[] = $local_site_key;
		}

		if ( ! in_array( $site_key, $known_sites, true ) ) {
			return new \WP_Error(
				'extrachill_mcp_ability_call_unknown_site',
				sprintf(
					/* translators: 1: requested site key, 2: comma-separated known site keys. */
					__( 'Unknown site "%1$s". Known sites: %2$s.', 'extrachill-mcp' ),
					$site_key,
					implode( ', ', $known_sites )
				),
				array( 'known_sites' => $known_sites )
			);
		}

		// Validate the choice against the ownership index when it knows the
		// ability at all; an empty candidate list (cold index) falls
		// through to dispatch, where the target's own run route 404s honestly
		// if the ability genuinely is not there.
		$candidates = NetworkDispatch::owner_candidates( $name );

		if ( array() !== $candidates && ! in_array( $site_key, $candidates, true ) ) {
			return new \WP_Error(
				'extrachill_mcp_ability_call_site_mismatch',
				sprintf(
					/* translators: 1: ability name, 2: requested site key, 3: comma-separated site keys. */
					__( 'Ability "%1$s" is not registered on site "%2$s". Sites that register it: %3$s.', 'extrachill-mcp' ),
					$name,
					$site_key,
					implode( ', ', $candidates )
				),
				array(
					'ability_name'    => $name,
					'candidate_sites' => $candidates,
				)
			);
		}

		InvocationContext::record( $name, $site_key );

		$unknown = $this->reject_unknown_parameters( $name, $parameters, static fn() => NetworkDispatch::remote_input_schema( $site_key, $name ) );
		if ( null !== $unknown ) {
			return $unknown;
		}

		// An explicitly-sited call asks for THAT site's real behavior, so
		// force the HTTP-loopback transport: the ability may also exist in
		// this process's registry (that is exactly the multi-owner case this
		// path exists for), and the default in-process transport would run
		// this site's bootstrap against the target's data instead of letting
		// the target answer for itself.
		return $this->call_remote( $site_key, $name, $parameters, true );
	}

	/**
	 * @param array<string,mixed> $parameters
	 * @return array<string,mixed>|\WP_Error
	 */
	private function call_local( string $name, array $parameters ) {
		if ( ! Exposure::is_locally_exposed( $name ) ) {
			return new \WP_Error(
				'extrachill_mcp_ability_not_exposed',
				sprintf(
					/* translators: %s: ability name. */
					__( 'Ability "%s" is not exposed to external callers.', 'extrachill-mcp' ),
					$name
				),
				array( 'status' => 403 )
			);
		}

		$unknown = $this->reject_unknown_parameters( $name, $parameters, static fn() => NetworkDispatch::local_input_schema( $name ) );
		if ( null !== $unknown ) {
			return $unknown;
		}

		$result = NetworkDispatch::run_local_ability(
			'agents/ability-call',
			array(
				'name'       => $name,
				'parameters' => $parameters,
			)
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( ! is_array( $result ) ) {
			return new \WP_Error( 'extrachill_mcp_ability_call_invalid_response', __( 'Local ability dispatch returned an unexpected response.', 'extrachill-mcp' ) );
		}

		$result['site'] = NetworkDispatch::local_site_key();

		return $this->format_result( $result, $name );
	}

	/**
	 * @param array<string,mixed> $parameters
	 * @return array<string,mixed>|\WP_Error
	 */
	private function call_remote( string $site_key, string $name, array $parameters, bool $force_http = false ) {
		$result = NetworkDispatch::run_ability( $site_key, $name, $parameters, $force_http );

		if ( is_wp_error( $result ) ) {
			// extrachill-network's HTTP transport keeps the upstream error
			// code but flattens the message to a generic "Cross-site request
			// failed"; re-describe so the code (the surviving diagnostic)
			// reaches MCP callers, which typically only render the message.
			$data = $result->get_error_data();
			$data = is_array( $data ) ? $data : array();

			$data['site'] = $site_key;

			return new \WP_Error( (string) $result->get_error_code(), NetworkDispatch::describe_error( $result ), $data );
		}

		// Unlike the local hop (which reuses agents/ability-call's own
		// redaction, computed from the target ability's schema/meta), this
		// plugin has no local copy of a remote-only ability's schema to
		// redact sensitive input against. Echoing raw parameters back here
		// could leak them; omitting the field entirely is the safe default.
		return $this->format_result(
			array(
				'name'   => $name,
				'site'   => $site_key,
				'result' => $result,
			),
			$name
		);
	}

	/**
	 * Reject parameter keys the target ability's input schema does not declare.
	 *
	 * WordPress core's schema validation ignores undeclared properties unless
	 * `additionalProperties: false` is set, so a misspelled key (e.g.
	 * `parent_id` for `parent`) is silently dropped and the call "succeeds"
	 * with the wrong effect (Extra-Chill/extrachill#2202). This gate only
	 * acts when the schema declares `properties` and does not opt into
	 * `additionalProperties` (true or a sub-schema); an absent schema, or one
	 * without `properties`, passes through unchanged.
	 *
	 * The schema is resolved lazily so a call without parameters never
	 * loads a remote site's catalog.
	 *
	 * @param array<string,mixed>                  $parameters      Caller parameters.
	 * @param callable():(array<string,mixed>|null) $schema_resolver Returns the target input schema, if known.
	 */
	private function reject_unknown_parameters( string $name, array $parameters, callable $schema_resolver ): ?\WP_Error {
		if ( array() === $parameters ) {
			return null;
		}

		$schema = $schema_resolver();
		if ( ! is_array( $schema ) ) {
			return null;
		}

		$properties = $schema['properties'] ?? null;
		if ( ! is_array( $properties ) || array() === $properties ) {
			return null;
		}

		$additional = $schema['additionalProperties'] ?? null;
		if ( true === $additional || is_array( $additional ) ) {
			return null;
		}

		$valid   = array_map( 'strval', array_keys( $properties ) );
		$unknown = array();

		foreach ( array_keys( $parameters ) as $key ) {
			$key = (string) $key;
			if ( ! in_array( $key, $valid, true ) ) {
				$unknown[ $key ] = self::suggest_property( $key, $valid );
			}
		}

		if ( array() === $unknown ) {
			return null;
		}

		$descriptions = array();
		foreach ( $unknown as $key => $suggestion ) {
			if ( null === $suggestion ) {
				$descriptions[] = sprintf( '"%s"', $key );
				continue;
			}

			$descriptions[] = sprintf(
				/* translators: 1: unknown parameter key, 2: suggested property name. */
				__( '"%1$s" (did you mean "%2$s"?)', 'extrachill-mcp' ),
				$key,
				$suggestion
			);
		}

		return new \WP_Error(
			'extrachill_mcp_ability_call_unknown_parameters',
			sprintf(
				/* translators: 1: ability name, 2: unknown parameter descriptions, 3: comma-separated valid parameter names. */
				__( 'Ability "%1$s" does not accept parameter(s) %2$s. Valid parameters: %3$s.', 'extrachill-mcp' ),
				$name,
				implode( ', ', $descriptions ),
				implode( ', ', $valid )
			),
			array(
				'status'             => 400,
				'ability_name'       => $name,
				'unknown_parameters' => array_keys( $unknown ),
				'suggestions'        => array_filter( $unknown ),
				'valid_parameters'   => $valid,
			)
		);
	}

	/**
	 * Closest valid property name to an unknown key, or null when none is
	 * close enough to be a plausible typo.
	 *
	 * Compares a normalized form (lowercased, `-` as `_`, `_id`/`_ids`/`id_`
	 * affixes stripped) first, then falls back to edit distance.
	 *
	 * @param string[] $valid Valid property names.
	 */
	private static function suggest_property( string $key, array $valid ): ?string {
		$normalize = static function ( string $value ): string {
			$value = str_replace( '-', '_', strtolower( $value ) );
			$value = (string) preg_replace( '/(_ids?|ids?)$/', '', $value );
			$value = (string) preg_replace( '/^ids?_/', '', $value );

			return trim( $value, '_' );
		};

		$needle = $normalize( $key );

		foreach ( $valid as $candidate ) {
			if ( '' !== $needle && $normalize( $candidate ) === $needle ) {
				return $candidate;
			}
		}

		$best          = null;
		$best_distance = PHP_INT_MAX;

		foreach ( $valid as $candidate ) {
			$distance = levenshtein( strtolower( $key ), strtolower( $candidate ) );
			$length   = max( strlen( $key ), strlen( $candidate ) );
			$limit    = max( $length >= 5 ? 2 : 1, (int) floor( $length / 3 ) );

			if ( $distance <= $limit && $distance < $best_distance ) {
				$best          = $candidate;
				$best_distance = $distance;
			}
		}

		return $best;
	}

	/**
	 * Decode images only after dispatch, where the MCP adapter can consume bytes.
	 *
	 * Every field of the target result except the binary payload and the
	 * `type` marker is carried into `_meta`, so a caller still gets the
	 * target's data (URLs, dimensions, caption, permalink, ...) alongside the
	 * image. The transport mirrors `_meta` into a text block the model can
	 * read (see ImageResultText). `name` and `site` identify the dispatch
	 * and take precedence over same-named target fields.
	 *
	 * @param array<string,mixed> $response Wrapped target response.
	 * @param string              $name     Dispatched ability name.
	 * @return array<string,mixed>
	 */
	private function format_result( array $response, string $name ): array {
		$result = $response['result'] ?? null;
		if ( ! is_array( $result ) || 'image' !== ( $result['type'] ?? null ) || ! is_string( $result['image_base64'] ?? null ) ) {
			return $response;
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Convert the JSON-safe image into bytes for the MCP adapter.
		$bytes = base64_decode( $result['image_base64'], true );
		if ( false === $bytes || '' === $bytes ) {
			return $response;
		}

		$mime_type = is_string( $result['mimeType'] ?? null ) ? $result['mimeType'] : 'image/png';
		$fields    = array_diff_key( $result, array_flip( array( 'type', 'image_base64', 'mimeType' ) ) );

		return array(
			'type'     => 'image',
			'mimeType' => $mime_type,
			'results'  => $bytes,
			'_meta'    => array(
				'name' => $name,
				'site' => $response['site'],
			) + $fields,
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	private function input_schema(): array {
		return array(
			'type'       => 'object',
			'required'   => array( 'name' ),
			'properties' => array(
				'name'       => array(
					'type'        => 'string',
					'description' => __( 'Registered ability name to invoke, e.g. extrachill/add-venue.', 'extrachill-mcp' ),
				),
				'site'       => array(
					'type'        => 'string',
					'description' => __( 'Optional network site key to run the ability on (e.g. "main"). Required when an ability is registered on more than one site and no owner override is configured.', 'extrachill-mcp' ),
				),
				'parameters' => array(
					'type'        => 'object',
					'description' => __( 'JSON parameters passed to the target ability.', 'extrachill-mcp' ),
					'default'     => array(),
				),
			),
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	private function output_schema(): array {
		return array(
			'type'  => 'object',
			'anyOf' => array(
				$this->wrapped_output_schema(),
				array(
					'type'       => 'object',
					'required'   => array( 'type', 'mimeType', 'results', '_meta' ),
					'properties' => array(
						'type'     => array(
							'type' => 'string',
							'enum' => array( 'image' ),
						),
						'mimeType' => array( 'type' => 'string' ),
						'results'  => array( 'type' => 'string' ),
						'_meta'    => array( 'type' => 'object' ),
					),
				),
			),
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	private function wrapped_output_schema(): array {
		return array(
			'type'       => 'object',
			'required'   => array( 'name', 'site', 'result' ),
			'properties' => array(
				'name'                => array( 'type' => 'string' ),
				'site'                => array(
					'type'        => array( 'string', 'null' ),
					'description' => __( 'Network site key that owns the invoked ability, or null when it ran locally with an unresolved site key.', 'extrachill-mcp' ),
				),
				'parameters'          => array(
					'type'        => 'object',
					'description' => __( 'Target ability parameters with sensitive values redacted. Present only for a locally-dispatched ability.', 'extrachill-mcp' ),
				),
				'parameters_redacted' => array( 'type' => 'boolean' ),
				'result'              => array( 'type' => array( 'object', 'array', 'string', 'number', 'boolean', 'null' ) ),
			),
		);
	}
}
