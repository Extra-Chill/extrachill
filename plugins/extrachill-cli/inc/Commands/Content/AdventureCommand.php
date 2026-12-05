<?php
/**
 * AI Adventure CLI Commands
 *
 * Thin wrappers over the extrachill/ai-adventure-* authoring abilities
 * (registered by extrachill-ai-adventure). These commands carry NO business
 * logic: they read a JSON adventure file, map flags onto the ability input,
 * and print the result. Validation, serialization, and persistence belong to
 * the abilities.
 *
 * Adventure JSON shape (see extrachill-ai-adventure/examples/adventure.json):
 *
 *     {
 *       "title": "...", "adventure_prompt": "...", "persona": "...",
 *       "paths": [ { "label": "...", "prompt": "...", "steps": [
 *         { "id": "...", "label": "...", "prompt": "...",
 *           "triggers": [ { "action": "...", "destination": "<step id>|end_game" } ] }
 *       ] } ]
 *     }
 *
 * @package ExtraChill\CLI\Commands\Content
 */

namespace ExtraChill\CLI\Commands\Content;

use WP_CLI;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AdventureCommand {

	/**
	 * Structured adventure keys forwarded from the JSON file.
	 */
	const SHAPE_KEYS = array( 'title', 'adventure_prompt', 'persona', 'paths' );

	/**
	 * Create an AI Adventure from a JSON file, in a new or existing post.
	 *
	 * Validates the adventure first and refuses invalid trees.
	 *
	 * ## OPTIONS
	 *
	 * --file=<file>
	 * : Path to the adventure JSON file, or `-` to read from stdin.
	 *
	 * [--post_id=<post_id>]
	 * : Existing post to append the adventure to. Omit to create a new post.
	 *
	 * [--title=<title>]
	 * : Title for a new post. Defaults to the adventure title.
	 *
	 * [--status=<status>]
	 * : Status for a new post.
	 * ---
	 * default: draft
	 * options:
	 *   - draft
	 *   - pending
	 *   - publish
	 *   - private
	 * ---
	 *
	 * [--post_type=<post_type>]
	 * : Post type for a new post.
	 * ---
	 * default: post
	 * ---
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp extrachill content adventure create --file=adventure.json
	 *     wp extrachill content adventure create --file=adventure.json --post_id=123
	 *
	 * @when after_wp_load
	 */
	public function create( $args, $assoc_args ) {
		$input = $this->read_adventure( $assoc_args['file'] ?? '' );

		if ( isset( $assoc_args['post_id'] ) ) {
			$input['post_id'] = absint( $assoc_args['post_id'] );
		}
		if ( isset( $assoc_args['title'] ) ) {
			$input['post_title'] = $assoc_args['title'];
		}
		if ( isset( $assoc_args['status'] ) ) {
			$input['post_status'] = $assoc_args['status'];
		}
		if ( isset( $assoc_args['post_type'] ) ) {
			$input['post_type'] = $assoc_args['post_type'];
		}

		$result = $this->execute( 'extrachill/ai-adventure-create', $input );

		WP_CLI::success(
			sprintf(
				'Adventure %s: post %d (%d paths, %d steps). %s',
				! empty( $result['created'] ) ? 'created' : 'appended',
				$result['post_id'],
				$result['path_count'],
				$result['step_count'],
				$result['edit_url']
			)
		);
		$this->maybe_print_json( $result, $assoc_args );
	}

	/**
	 * Print an AI Adventure from a post as the structured JSON shape.
	 *
	 * The JSON output round-trips into `create` and `update`.
	 *
	 * ## OPTIONS
	 *
	 * <post_id>
	 * : Post containing the adventure.
	 *
	 * [--index=<index>]
	 * : Zero-based adventure index when the post has several.
	 * ---
	 * default: 0
	 * ---
	 *
	 * [--format=<format>]
	 * : Output format. `json` prints only the adventure shape.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp extrachill content adventure get 123
	 *     wp extrachill content adventure get 123 --format=json > adventure.json
	 *
	 * @when after_wp_load
	 */
	public function get( $args, $assoc_args ) {
		$post_id = absint( $args[0] ?? 0 );
		if ( $post_id <= 0 ) {
			WP_CLI::error( 'A valid post ID is required.' );
		}

		$result = $this->execute(
			'extrachill/ai-adventure-get',
			array(
				'post_id' => $post_id,
				'index'   => absint( $assoc_args['index'] ?? 0 ),
			)
		);

		if ( 'json' === ( $assoc_args['format'] ?? 'table' ) ) {
			WP_CLI::log( (string) wp_json_encode( $result['adventure'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
			return;
		}

		$adventure = $result['adventure'];
		WP_CLI::log( sprintf( '%s (adventure %d of %d in post %d)', $adventure['title'], $result['index'] + 1, $result['adventure_count'], $post_id ) );

		$rows = array();
		foreach ( $adventure['paths'] as $path_index => $path ) {
			foreach ( $path['steps'] as $step ) {
				$triggers = array_map(
					static fn( $trigger ) => $trigger['action'] . ' -> ' . $trigger['destination'],
					$step['triggers']
				);
				$rows[]   = array(
					'path'     => $path['label'] ? $path['label'] : 'Path ' . ( $path_index + 1 ),
					'step'     => $step['id'],
					'label'    => $step['label'],
					'triggers' => implode( ' | ', $triggers ),
				);
			}
		}

		WP_CLI\Utils\format_items( 'table', $rows, array( 'path', 'step', 'label', 'triggers' ) );
	}

	/**
	 * Replace an AI Adventure in a post from a JSON file.
	 *
	 * Validates the adventure first and refuses invalid trees.
	 *
	 * ## OPTIONS
	 *
	 * <post_id>
	 * : Post containing the adventure.
	 *
	 * --file=<file>
	 * : Path to the adventure JSON file, or `-` to read from stdin.
	 *
	 * [--index=<index>]
	 * : Zero-based adventure index to replace when the post has several.
	 * ---
	 * default: 0
	 * ---
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp extrachill content adventure update 123 --file=adventure.json
	 *
	 * @when after_wp_load
	 */
	public function update( $args, $assoc_args ) {
		$post_id = absint( $args[0] ?? 0 );
		if ( $post_id <= 0 ) {
			WP_CLI::error( 'A valid post ID is required.' );
		}

		$input            = $this->read_adventure( $assoc_args['file'] ?? '' );
		$input['post_id'] = $post_id;
		$input['index']   = absint( $assoc_args['index'] ?? 0 );

		$result = $this->execute( 'extrachill/ai-adventure-update', $input );

		WP_CLI::success(
			sprintf(
				'Adventure %d updated in post %d (%d paths, %d steps). %s',
				$result['block_index'],
				$result['post_id'],
				$result['path_count'],
				$result['step_count'],
				$result['edit_url']
			)
		);
		$this->maybe_print_json( $result, $assoc_args );
	}

	/**
	 * Validate an AI Adventure JSON file without writing anything.
	 *
	 * ## OPTIONS
	 *
	 * --file=<file>
	 * : Path to the adventure JSON file, or `-` to read from stdin.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp extrachill content adventure validate --file=adventure.json
	 *
	 * @when after_wp_load
	 */
	public function validate( $args, $assoc_args ) {
		$result = $this->execute( 'extrachill/ai-adventure-validate', $this->read_adventure( $assoc_args['file'] ?? '' ) );

		if ( 'json' === ( $assoc_args['format'] ?? 'table' ) ) {
			WP_CLI::log( (string) wp_json_encode( $result, JSON_PRETTY_PRINT ) );
		} elseif ( ! empty( $result['errors'] ) ) {
			WP_CLI\Utils\format_items( 'table', $result['errors'], array( 'field', 'code', 'message' ) );
		}

		if ( empty( $result['valid'] ) ) {
			WP_CLI::error( sprintf( 'Adventure is invalid (%d errors).', count( $result['errors'] ) ) );
		}

		WP_CLI::success( sprintf( 'Adventure is valid (%d paths, %d steps).', $result['path_count'], $result['step_count'] ) );
	}

	/**
	 * Run an authoring ability and halt on errors.
	 *
	 * @param string $name  Ability name.
	 * @param array  $input Ability input.
	 * @return array
	 */
	private function execute( $name, array $input ) {
		$ability = wp_get_ability( $name );
		if ( ! $ability ) {
			WP_CLI::error( sprintf( '%s ability not available — is extrachill-ai-adventure active?', $name ) );
		}

		$result = $ability->execute( $input );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}

		return $result;
	}

	/**
	 * Print a JSON result when --format=json.
	 *
	 * @param array $result     Ability result.
	 * @param array $assoc_args Command flags.
	 */
	private function maybe_print_json( array $result, array $assoc_args ) {
		if ( 'json' === ( $assoc_args['format'] ?? 'table' ) ) {
			WP_CLI::log( (string) wp_json_encode( $result, JSON_PRETTY_PRINT ) );
		}
	}

	/**
	 * Read and decode the adventure JSON file into the ability's shape fields.
	 *
	 * @param string $source File path, or '-' for stdin.
	 * @return array<string, mixed>
	 */
	private function read_adventure( $source ) {
		global $wp_filesystem;

		if ( '' === $source ) {
			WP_CLI::error( '--file is required (an adventure JSON file path, or `-` for stdin).' );
		}

		if ( '-' === $source ) {
			$raw = file_get_contents( 'php://stdin' );
		} else {
			if ( ! is_readable( $source ) ) {
				WP_CLI::error( sprintf( 'Cannot read adventure file: %s', $source ) );
			}
			if ( ! $wp_filesystem ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
				WP_Filesystem();
			}
			$raw = $wp_filesystem ? $wp_filesystem->get_contents( $source ) : false;
		}

		if ( false === $raw || '' === trim( (string) $raw ) ) {
			WP_CLI::error( 'No JSON content found in --file input.' );
		}

		$decoded = json_decode( (string) $raw, true );
		if ( null === $decoded && JSON_ERROR_NONE !== json_last_error() ) {
			WP_CLI::error( sprintf( 'Invalid JSON in --file: %s', json_last_error_msg() ) );
		}
		if ( ! is_array( $decoded ) || array_is_list( $decoded ) ) {
			WP_CLI::error( '--file must contain a JSON adventure object.' );
		}

		return array_intersect_key( $decoded, array_flip( self::SHAPE_KEYS ) );
	}
}
