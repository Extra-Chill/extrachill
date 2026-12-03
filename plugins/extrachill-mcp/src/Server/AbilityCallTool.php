<?php
/**
 * Direct network dispatch tool with resumable human confirmation.
 *
 * @package ExtraChillMcp
 */

declare( strict_types = 1 );

namespace ExtraChillMcp\Server;

use WP\MCP\Domain\Tools\McpInputRequired;
use WP\MCP\Domain\Tools\McpTool;
use WP\MCP\Domain\Tools\McpToolCallContext;
use WP\MCP\Domain\Utils\McpValidator;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/** Keep transport state and answers outside the dispatched ability input. */
final class AbilityCallTool {

	public const ABILITY   = 'extrachill/ability-call';
	private const QUESTION = 'confirm';
	private const CHANNEL  = 'mcp_elicitation';

	/** Build the direct tool from the same schemas and authorization as the ability. */
	public static function create( \WP_Ability $ability, string $name ): McpTool|WP_Error {
		return McpTool::fromArray(
			array(
				'name'         => $name,
				'title'        => $ability->get_label(),
				'description'  => $ability->get_description(),
				'inputSchema'  => $ability->get_input_schema(),
				'outputSchema' => $ability->get_output_schema() + array( 'properties' => new \stdClass() ),
				'annotations'  => array(
					'idempotentHint' => false,
					'title'          => $ability->get_label(),
				),
				'permission'   => static function ( array $input ) use ( $ability ) {
					$valid = $ability->validate_input( $input );
					return is_wp_error( $valid ) ? $valid : $ability->check_permissions( $input );
				},
				'handler'      => static fn ( array $input, McpToolCallContext $context ) => self::dispatch( $input, $context, array( $ability, 'execute' ), $name ),
			)
		);
	}

	/** Resolve the existing wire name (ability identifiers contain a slash). */
	public static function name( \WP_Ability $ability ): string {
		$default = str_replace( '/', '-', self::ABILITY );
		$name    = apply_filters( 'mcp_adapter_tool_name', $default, $ability );
		return is_string( $name ) && McpValidator::validate_name( $name ) ? $name : $default;
	}

	/**
	 * Dispatch an initial request, or consume valid pending state before retrying.
	 *
	 * @param array              $input           Tool arguments.
	 * @param McpToolCallContext $context         Protocol request context.
	 * @param callable           $execute         Ability executor.
	 * @param string             $tool            Advertised tool name.
	 * @param callable|null      $client_identity Verified client resolver (defaults to OAuth).
	 * @return mixed Ability result, confirmation request, or error.
	 */
	public static function dispatch( array $input, McpToolCallContext $context, callable $execute, string $tool, ?callable $client_identity = null ) {
		if ( ! function_exists( 'ec_human_confirmation_with_context' )
			|| ! function_exists( 'ec_human_confirmation_digest' )
			|| ! function_exists( 'ec_human_confirmation_read' )
			|| ! function_exists( 'ec_human_confirmation_delete' )
			|| ! function_exists( 'ec_human_confirmation_store' )
			|| ! function_exists( 'ec_human_confirmation_rehydrate' ) ) {
			return new WP_Error( 'confirmation_runtime_unavailable', __( 'Network dispatch is temporarily unavailable.', 'extrachill-mcp' ) );
		}

		$client      = $context->client_supports_elicitation( 'form' ) ? ( $client_identity ?? array( self::class, 'oauth_client' ) )() : '';
		$can_confirm = is_string( $client ) && '' !== $client && get_current_user_id() > 0;
		$transport   = array(
			'can_confirm' => $can_confirm,
			'channel'     => self::CHANNEL,
		);
		$binding     = array(
			'blog'   => get_current_blog_id(),
			'client' => $client,
			'tool'   => $tool,
			'input'  => ec_human_confirmation_digest( $input ),
		);

		if ( $context->is_continuation() ) {
			$state   = $context->request_state() ?? '';
			$pending = $can_confirm ? ec_human_confirmation_read( $state, 'pending' ) : null;
			if ( ! $pending || $binding !== $pending['binding'] || ! ec_human_confirmation_delete( $state ) ) {
				return new WP_Error( 'invalid_confirmation_state', __( 'This confirmation is invalid, expired or already used. Restart the request.', 'extrachill-mcp' ) );
			}

			$answers = get_object_vars( $context->input_responses() );
			$answer  = $answers[ self::QUESTION ] ?? null;
			$action  = $answer->action ?? null;
			$accept  = $answer->content->accept ?? null;
			if ( 1 !== count( $answers ) || ( ! in_array( $action, array( 'decline', 'cancel' ), true ) && ( 'accept' !== $action || ! is_bool( $accept ) ) ) ) {
				return new WP_Error( 'invalid_confirmation_answer', __( 'Expected an answer to the confirmation form. Restart the request.', 'extrachill-mcp' ) );
			}
			if ( 'cancel' === $action ) {
				return new WP_Error( 'human_confirmation_cancelled', __( 'Confirmation was cancelled. Nothing was accepted.', 'extrachill-mcp' ) );
			}
			if ( 'accept' !== $action || true !== $accept ) {
				return new WP_Error( 'human_confirmation_declined', __( 'Confirmation was declined. Nothing was accepted.', 'extrachill-mcp' ) );
			}

			$grant = ec_human_confirmation_store(
				'grant',
				array(
					'key'     => $pending['key'],
					'channel' => self::CHANNEL,
					'binding' => array(
						'ability' => trim( $input['name'] ),
						'input'   => ec_human_confirmation_digest( $input['parameters'] ?? array() ),
						'version' => $pending['version'],
						'blog'    => $pending['target_blog'],
					),
				)
			);
			if ( null === $grant ) {
				return self::storage_error();
			}
			try {
				return ec_human_confirmation_with_context( ec_human_confirmation_rehydrate( $grant ), static fn () => $execute( $input ) );
			} finally {
				ec_human_confirmation_delete( $grant );
			}
		}

		$result = ec_human_confirmation_with_context( $transport, static fn () => $execute( $input ) );
		if ( ! $can_confirm || ! is_wp_error( $result ) || 'human_confirmation_required' !== $result->get_error_code() ) {
			return $result;
		}

		$form = $result->get_error_data()['confirmation'] ?? null;
		foreach ( array( 'key', 'title', 'message', 'url', 'version' ) as $field ) {
			if ( ! is_string( $form[ $field ] ?? null ) || '' === $form[ $field ] ) {
				return $result;
			}
		}
		if ( ! is_array( $form['subject'] ?? null ) || ! is_int( $form['blog'] ?? null ) ) {
			return $result;
		}

		$state = ec_human_confirmation_store(
			'pending',
			array(
				'binding'     => $binding,
				'key'         => $form['key'],
				'version'     => $form['version'],
				'target_blog' => $form['blog'],
			)
		);
		if ( null === $state ) {
			return self::storage_error();
		}

		return new McpInputRequired(
			array(
				self::QUESTION => array(
					'method' => 'elicitation/create',
					'params' => array(
						'message'         => sprintf(
							/* translators: 1: confirmation question, 2: title, 3: version, 4: URL, 5: subject details. */
							__( "%1\$s\n\n%2\$s (version %3\$s): %4\$s\nSubject: %5\$s", 'extrachill-mcp' ),
							$form['message'],
							$form['title'],
							$form['version'],
							$form['url'],
							wp_json_encode( $form['subject'], JSON_UNESCAPED_SLASHES )
						),
						'requestedSchema' => array(
							'type'       => 'object',
							'properties' => array(
								'accept' => array(
									'type'  => 'boolean',
									'title' => __( 'Accept', 'extrachill-mcp' ),
								),
							),
							'required'   => array( 'accept' ),
						),
					),
				),
			),
			$state
		);
	}

	/** Read the client from the verified bearer credential, not client metadata. */
	private static function oauth_client(): string {
		if ( ! function_exists( 'wp_native_auth_get_bearer_token' ) || ! function_exists( 'wp_native_auth_get_access_token_payload' ) ) {
			return '';
		}
		$token   = wp_native_auth_get_bearer_token();
		$payload = null === $token ? null : wp_native_auth_get_access_token_payload( $token );
		$client  = $payload['meta']['client_id'] ?? null;
		return (int) ( $payload['user_id'] ?? 0 ) === get_current_user_id() && is_string( $client ) ? $client : '';
	}

	/** Report a storage failure without exposing internal state. */
	private static function storage_error(): WP_Error {
		return new WP_Error( 'confirmation_storage_failed', __( 'The confirmation could not be saved. Restart the request.', 'extrachill-mcp' ) );
	}
}
