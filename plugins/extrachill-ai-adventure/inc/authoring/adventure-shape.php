<?php
/**
 * Structured adventure shape <-> block markup.
 *
 * Authoring abilities (create/get/update/validate) describe an adventure as a
 * plain structured tree:
 *
 *     {
 *       "title": "...", "adventure_prompt": "...", "persona": "...",
 *       "paths": [ {
 *         "label": "...", "prompt": "...",
 *         "steps": [ {
 *           "id": "...", "label": "...", "prompt": "...",
 *           "triggers": [ { "action": "...", "destination": "<step id>|end_game" } ]
 *         } ]
 *       } ]
 *     }
 *
 * This file validates that tree with the runtime's rules, serializes it into
 * the exact block tree the editor saves (adventure > path > step, plus the
 * parent's `innerBlocksJSON` attribute in the editor's getCleanedInnerBlocks()
 * shape), and reads a saved adventure block back into the same tree. No AI and
 * no persistence happen here.
 *
 * @package ExtraChillAIAdventure
 */

defined( 'ABSPATH' ) || exit;

const EXTRACHILL_AI_ADVENTURE_DEFAULT_PERSONA = 'You are a helpful and creative text-based adventure game master.';

/**
 * Escape plain text the way RichText serializes editable content.
 *
 * Mirrors `escapeEditableHTML()` from @wordpress/escape-html: only `&` and `<`
 * are escaped, so the stored value equals what the editor would hold.
 *
 * @param string $text Plain text.
 * @return string Rich-text HTML value.
 */
function extrachill_ai_adventure_rich_text_value( string $text ): string {
	return str_replace( array( '&', '<' ), array( '&amp;', '&lt;' ), $text );
}

/**
 * Convert a stored rich-text value back to plain text.
 *
 * @param string $value Stored rich-text HTML value.
 * @return string Plain text.
 */
function extrachill_ai_adventure_rich_text_plain( string $value ): string {
	return html_entity_decode( wp_strip_all_tags( $value ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
}

/**
 * Escape an HTML attribute value the way the block serializer does.
 *
 * Mirrors `escapeAttribute()` from @wordpress/escape-html (ampersands that do
 * not start an entity, double quotes, and greater-than signs).
 *
 * @param string $value Raw attribute value.
 * @return string Escaped attribute value.
 */
function extrachill_ai_adventure_escape_attribute( string $value ): string {
	$value = (string) preg_replace( '/&(?!([a-z0-9]+|#[0-9]+|#x[a-f0-9]+);)/i', '&amp;', $value );
	return str_replace( array( '"', '>' ), array( '&quot;', '&gt;' ), $value );
}

/**
 * JSON-encode a value the way the editor's JSON.stringify() does.
 *
 * @param mixed $value Value to encode.
 * @return string JSON.
 */
function extrachill_ai_adventure_json( $value ): string {
	return (string) wp_json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
}

/**
 * Read a trimmed string field from an input array.
 *
 * @param array  $source Input array.
 * @param string $key    Field name.
 * @return string
 */
function extrachill_ai_adventure_shape_string( array $source, string $key ): string {
	$value = $source[ $key ] ?? '';
	return is_scalar( $value ) ? trim( (string) $value ) : '';
}

/**
 * Measure a stored value the way extrachill_ai_adventure_normalize_config() does.
 *
 * @param string $stored Stored attribute value.
 * @return int Byte length.
 */
function extrachill_ai_adventure_shape_length( string $stored ): int {
	return strlen( trim( wp_strip_all_tags( $stored ) ) );
}

/**
 * Validate a structured adventure without writing anything.
 *
 * Applies the same limits as extrachill_ai_adventure_normalize_config() and
 * reports every problem found, each with a field path, so authors can fix a
 * tree in one pass. The built attributes are then run through the runtime
 * normalizer itself as the final authority.
 *
 * @param mixed $adventure Structured adventure.
 * @return array<int, array{code: string, field: string, message: string}> Errors (empty when valid).
 */
function extrachill_ai_adventure_validate_shape( $adventure ): array {
	$errors = array();
	$add    = static function ( string $code, string $field, string $message ) use ( &$errors ) {
		$errors[] = array(
			'code'    => $code,
			'field'   => $field,
			'message' => $message,
		);
	};

	if ( ! is_array( $adventure ) ) {
		$add( 'invalid_adventure', '', 'The adventure must be a JSON object.' );
		return $errors;
	}

	$title = extrachill_ai_adventure_shape_string( $adventure, 'title' );
	if ( '' === $title ) {
		$add( 'missing_field', 'title', 'title is required.' );
	}

	$top_limits = array(
		'title'            => 200,
		'adventure_prompt' => 4000,
		'persona'          => 2000,
	);
	foreach ( $top_limits as $key => $maximum ) {
		$value  = extrachill_ai_adventure_shape_string( $adventure, $key );
		$stored = 'persona' === $key ? $value : extrachill_ai_adventure_rich_text_value( $value );
		if ( extrachill_ai_adventure_shape_length( $stored ) > $maximum ) {
			$add( 'oversize_field', $key, sprintf( '%s exceeds %d characters.', $key, $maximum ) );
		}
	}

	$paths = $adventure['paths'] ?? null;
	if ( ! is_array( $paths ) || ! array_is_list( $paths ) || count( $paths ) < 1 ) {
		$add( 'invalid_paths', 'paths', 'paths must be a non-empty array.' );
		return $errors;
	}
	if ( count( $paths ) > 12 ) {
		$add( 'too_many_paths', 'paths', 'An adventure may have at most 12 paths.' );
	}

	$step_ids     = array();
	$destinations = array();
	foreach ( $paths as $path_index => $path ) {
		$path_field = 'paths[' . $path_index . ']';
		if ( ! is_array( $path ) ) {
			$add( 'invalid_path', $path_field, 'Each path must be an object.' );
			continue;
		}

		if ( extrachill_ai_adventure_shape_length( extrachill_ai_adventure_rich_text_value( extrachill_ai_adventure_shape_string( $path, 'label' ) ) ) > 200 ) {
			$add( 'oversize_field', $path_field . '.label', 'Path labels may not exceed 200 characters.' );
		}
		if ( extrachill_ai_adventure_shape_length( extrachill_ai_adventure_rich_text_value( extrachill_ai_adventure_shape_string( $path, 'prompt' ) ) ) > 2000 ) {
			$add( 'oversize_field', $path_field . '.prompt', 'Path prompts may not exceed 2000 characters.' );
		}

		$steps = $path['steps'] ?? array();
		if ( ! is_array( $steps ) || ! array_is_list( $steps ) ) {
			$add( 'invalid_steps', $path_field . '.steps', 'steps must be an array.' );
			continue;
		}
		if ( count( $steps ) > 32 ) {
			$add( 'too_many_steps', $path_field . '.steps', 'A path may have at most 32 steps.' );
		}

		foreach ( $steps as $step_index => $step ) {
			$step_field = $path_field . '.steps[' . $step_index . ']';
			if ( ! is_array( $step ) ) {
				$add( 'invalid_step', $step_field, 'Each step must be an object.' );
				continue;
			}

			$step_id = extrachill_ai_adventure_shape_string( $step, 'id' );
			if ( 1 !== preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $step_id ) ) {
				$add( 'invalid_step_id', $step_field . '.id', 'Step ids must be 1-64 letters, numbers, underscores, or hyphens.' );
			} elseif ( 'end_game' === $step_id ) {
				$add( 'reserved_step_id', $step_field . '.id', '"end_game" is reserved for triggers that end the game.' );
			} elseif ( isset( $step_ids[ $step_id ] ) ) {
				$add( 'duplicate_step_id', $step_field . '.id', sprintf( 'Step id "%s" is already used by %s.', $step_id, $step_ids[ $step_id ] ) );
			} else {
				$step_ids[ $step_id ] = $step_field;
			}

			if ( extrachill_ai_adventure_shape_length( extrachill_ai_adventure_rich_text_value( extrachill_ai_adventure_shape_string( $step, 'label' ) ) ) > 200 ) {
				$add( 'oversize_field', $step_field . '.label', 'Step labels may not exceed 200 characters.' );
			}
			if ( extrachill_ai_adventure_shape_length( extrachill_ai_adventure_rich_text_value( extrachill_ai_adventure_shape_string( $step, 'prompt' ) ) ) > 3000 ) {
				$add( 'oversize_field', $step_field . '.prompt', 'Step prompts may not exceed 3000 characters.' );
			}

			$triggers = $step['triggers'] ?? array();
			if ( ! is_array( $triggers ) || ! array_is_list( $triggers ) ) {
				$add( 'invalid_triggers', $step_field . '.triggers', 'triggers must be an array.' );
				continue;
			}
			if ( count( $triggers ) > 12 ) {
				$add( 'too_many_triggers', $step_field . '.triggers', 'A step may have at most 12 triggers.' );
			}

			foreach ( $triggers as $trigger_index => $trigger ) {
				$trigger_field = $step_field . '.triggers[' . $trigger_index . ']';
				if ( ! is_array( $trigger ) ) {
					$add( 'invalid_trigger', $trigger_field, 'Each trigger must be an object.' );
					continue;
				}
				$action = extrachill_ai_adventure_shape_string( $trigger, 'action' );
				if ( '' === $action ) {
					$add( 'missing_field', $trigger_field . '.action', 'Trigger action is required.' );
				} elseif ( extrachill_ai_adventure_shape_length( $action ) > 300 ) {
					$add( 'oversize_field', $trigger_field . '.action', 'Trigger actions may not exceed 300 characters.' );
				}
				$destination = extrachill_ai_adventure_shape_string( $trigger, 'destination' );
				if ( 1 !== preg_match( '/^(?:[A-Za-z0-9_-]{1,64}|end_game)$/', $destination ) ) {
					$add( 'invalid_destination', $trigger_field . '.destination', 'Trigger destination must be a step id or "end_game".' );
				} elseif ( 'end_game' !== $destination ) {
					$destinations[] = array( $destination, $trigger_field . '.destination' );
				}
			}
		}
	}

	if ( empty( $step_ids ) ) {
		$add( 'no_steps', 'paths', 'The adventure needs at least one step.' );
	} elseif ( count( $step_ids ) > 64 ) {
		$add( 'too_many_steps', 'paths', 'An adventure may have at most 64 steps.' );
	}

	foreach ( $destinations as list( $destination, $field ) ) {
		if ( ! isset( $step_ids[ $destination ] ) ) {
			$add( 'unknown_destination', $field, sprintf( 'Trigger destination "%s" is not a step in this adventure.', $destination ) );
		}
	}

	if ( empty( $errors ) ) {
		$attributes = extrachill_ai_adventure_build_block( $adventure )['attrs'];
		$normalized = extrachill_ai_adventure_normalize_config( $attributes );
		if ( is_wp_error( $normalized ) ) {
			$add( (string) $normalized->get_error_code(), '', $normalized->get_error_message() );
		}
	}

	return $errors;
}

/**
 * Turn a validation error list into a WP_Error.
 *
 * @param array $errors Errors from extrachill_ai_adventure_validate_shape().
 * @return WP_Error
 */
function extrachill_ai_adventure_validation_error( array $errors ): WP_Error {
	$messages = array_map(
		static fn( $error ) => ( '' !== $error['field'] ? $error['field'] . ': ' : '' ) . $error['message'],
		$errors
	);

	return new WP_Error(
		'invalid_adventure',
		sprintf( 'The adventure is invalid: %s', implode( ' ', $messages ) ),
		array(
			'status' => 422,
			'errors' => $errors,
		)
	);
}

/**
 * Build an extrachill/ai-adventure-step block array identical to the step's save().
 *
 * @param array $step Structured step (already validated).
 * @return array{block: array, json: array} Parsed-block array and its innerBlocksJSON entry.
 */
function extrachill_ai_adventure_build_step_block( array $step ): array {
	$step_id  = extrachill_ai_adventure_shape_string( $step, 'id' );
	$label    = extrachill_ai_adventure_rich_text_value( extrachill_ai_adventure_shape_string( $step, 'label' ) );
	$prompt   = extrachill_ai_adventure_rich_text_value( extrachill_ai_adventure_shape_string( $step, 'prompt' ) );
	$triggers = array();
	foreach ( (array) ( $step['triggers'] ?? array() ) as $trigger ) {
		$triggers[] = array(
			'triggerPhrase'   => extrachill_ai_adventure_shape_string( (array) $trigger, 'action' ),
			'destinationStep' => extrachill_ai_adventure_shape_string( (array) $trigger, 'destination' ),
		);
	}

	// Comment attributes: only non-sourced, non-default values (block.json order).
	$comment_attrs = array( 'stepId' => $step_id );
	if ( ! empty( $triggers ) ) {
		$comment_attrs['triggers'] = $triggers;
	}

	// useBlockProps.save() puts the generated class after the passed props.
	$html = sprintf(
		'<div data-step-id="%s" data-triggers="%s" class="wp-block-extrachill-ai-adventure-step">',
		extrachill_ai_adventure_escape_attribute( $step_id ),
		extrachill_ai_adventure_escape_attribute( extrachill_ai_adventure_json( $triggers ) )
	);
	if ( '' !== $label ) {
		$html .= '<h4>' . $label . '</h4>';
	}
	if ( '' !== $prompt ) {
		$html .= '<p class="ai-adventure-step-prompt">' . $prompt . '</p>';
	}
	$html .= '</div>';

	// Editor block.attributes, in block.json order; undefined values are dropped by JSON.stringify().
	$json_attrs = array();
	if ( '' !== $label ) {
		$json_attrs['label'] = $label;
	}
	if ( '' !== $prompt ) {
		$json_attrs['stepPrompt'] = $prompt;
	}
	$json_attrs['stepId']   = $step_id;
	$json_attrs['triggers'] = $triggers;

	$inner_html = "\n" . $html . "\n";

	return array(
		'block' => array(
			'blockName'    => 'extrachill/ai-adventure-step',
			'attrs'        => $comment_attrs,
			'innerBlocks'  => array(),
			'innerHTML'    => $inner_html,
			'innerContent' => array( $inner_html ),
		),
		'json'  => array(
			'name'        => 'extrachill/ai-adventure-step',
			'attributes'  => $json_attrs,
			'innerBlocks' => array(),
		),
	);
}

/**
 * Build an extrachill/ai-adventure-path block array identical to the path's save().
 *
 * @param array $path Structured path (already validated).
 * @return array{block: array, json: array} Parsed-block array and its innerBlocksJSON entry.
 */
function extrachill_ai_adventure_build_path_block( array $path ): array {
	$label  = extrachill_ai_adventure_rich_text_value( extrachill_ai_adventure_shape_string( $path, 'label' ) );
	$prompt = extrachill_ai_adventure_rich_text_value( extrachill_ai_adventure_shape_string( $path, 'prompt' ) );
	$open   = '<div class="wp-block-extrachill-ai-adventure-path"><h3>' . $label . '</h3><p class="ai-adventure-path-prompt">' . $prompt . '</p>';

	$inner_blocks = array();
	$inner_json   = array();
	foreach ( (array) ( $path['steps'] ?? array() ) as $step ) {
		$built          = extrachill_ai_adventure_build_step_block( (array) $step );
		$inner_blocks[] = $built['block'];
		$inner_json[]   = $built['json'];
	}

	// InnerBlocks.Content joins serialized children with a blank line.
	$inner_content = array( "\n" . $open );
	foreach ( $inner_blocks as $index => $unused ) {
		if ( $index > 0 ) {
			$inner_content[] = "\n\n";
		}
		$inner_content[] = null;
	}
	$inner_content[] = "</div>\n";

	if ( empty( $inner_blocks ) ) {
		$inner_content = array( "\n" . $open . "</div>\n" );
	}

	return array(
		'block' => array(
			'blockName'    => 'extrachill/ai-adventure-path',
			'attrs'        => array(),
			'innerBlocks'  => $inner_blocks,
			'innerHTML'    => implode( '', array_filter( $inner_content, 'is_string' ) ),
			'innerContent' => $inner_content,
		),
		'json'  => array(
			'name'        => 'extrachill/ai-adventure-path',
			'attributes'  => array(
				'label'      => $label,
				'pathPrompt' => $prompt,
			),
			'innerBlocks' => $inner_json,
		),
	);
}

/**
 * Build the full extrachill/ai-adventure block array for serialize_block().
 *
 * @param array $adventure Structured adventure (already validated).
 * @return array Parsed-block array.
 */
function extrachill_ai_adventure_build_block( array $adventure ): array {
	$persona = extrachill_ai_adventure_shape_string( $adventure, 'persona' );

	$inner_blocks = array();
	$inner_json   = array();
	foreach ( (array) ( $adventure['paths'] ?? array() ) as $path ) {
		$built          = extrachill_ai_adventure_build_path_block( (array) $path );
		$inner_blocks[] = $built['block'];
		$inner_json[]   = $built['json'];
	}

	// The parent save() is only <InnerBlocks.Content />.
	$inner_content = array( "\n" );
	foreach ( $inner_blocks as $index => $unused ) {
		if ( $index > 0 ) {
			$inner_content[] = "\n\n";
		}
		$inner_content[] = null;
	}
	$inner_content[] = "\n";

	return array(
		'blockName'    => 'extrachill/ai-adventure',
		'attrs'        => array(
			'title'             => extrachill_ai_adventure_rich_text_value( extrachill_ai_adventure_shape_string( $adventure, 'title' ) ),
			'adventurePrompt'   => extrachill_ai_adventure_rich_text_value( extrachill_ai_adventure_shape_string( $adventure, 'adventure_prompt' ) ),
			'gameMasterPersona' => '' !== $persona ? $persona : EXTRACHILL_AI_ADVENTURE_DEFAULT_PERSONA,
			'innerBlocksJSON'   => extrachill_ai_adventure_json( $inner_json ),
		),
		'innerBlocks'  => $inner_blocks,
		'innerHTML'    => implode( '', array_filter( $inner_content, 'is_string' ) ),
		'innerContent' => $inner_content,
	);
}

/**
 * Count paths and steps in a structured adventure.
 *
 * @param array $adventure Structured adventure.
 * @return array{paths: int, steps: int}
 */
function extrachill_ai_adventure_shape_counts( array $adventure ): array {
	$paths = (array) ( $adventure['paths'] ?? array() );
	$steps = 0;
	foreach ( $paths as $path ) {
		$steps += count( (array) ( ( (array) $path )['steps'] ?? array() ) );
	}
	return array(
		'paths' => count( $paths ),
		'steps' => $steps,
	);
}

/**
 * Collect every extrachill/ai-adventure block in document order.
 *
 * @param array $blocks Parsed blocks.
 * @return array<int, array> Adventure blocks.
 */
function extrachill_ai_adventure_collect_blocks( array $blocks ): array {
	$found = array();
	foreach ( $blocks as $block ) {
		if ( 'extrachill/ai-adventure' === ( $block['blockName'] ?? '' ) ) {
			$found[] = $block;
			continue;
		}
		$found = array_merge( $found, extrachill_ai_adventure_collect_blocks( $block['innerBlocks'] ?? array() ) );
	}
	return $found;
}

/**
 * Replace the Nth extrachill/ai-adventure block in a parsed block tree.
 *
 * @param array $blocks      Parsed blocks (modified in place).
 * @param int   $target      Zero-based adventure index to replace.
 * @param array $replacement Replacement block array.
 * @param int   $seen        Running adventure counter.
 * @return bool True once the target was replaced.
 */
function extrachill_ai_adventure_replace_block( array &$blocks, int $target, array $replacement, int &$seen = 0 ): bool {
	foreach ( $blocks as $index => $block ) {
		if ( 'extrachill/ai-adventure' === ( $block['blockName'] ?? '' ) ) {
			if ( $seen === $target ) {
				$blocks[ $index ] = $replacement;
				return true;
			}
			++$seen;
			continue;
		}
		if ( ! empty( $block['innerBlocks'] ) ) {
			$inner = $block['innerBlocks'];
			if ( extrachill_ai_adventure_replace_block( $inner, $target, $replacement, $seen ) ) {
				$blocks[ $index ]['innerBlocks'] = $inner;
				return true;
			}
		}
	}
	return false;
}

/**
 * Read a saved adventure block back into the structured shape.
 *
 * Reads the parent's innerBlocksJSON (the data the runtime plays from), so the
 * result round-trips into create/update.
 *
 * @param array $block Parsed extrachill/ai-adventure block.
 * @return array Structured adventure.
 */
function extrachill_ai_adventure_block_to_shape( array $block ): array {
	$attrs = $block['attrs'] ?? array();
	$inner = json_decode( (string) ( $attrs['innerBlocksJSON'] ?? '[]' ), true );

	$paths = array();
	foreach ( is_array( $inner ) ? $inner : array() as $path ) {
		if ( ! is_array( $path ) || 'extrachill/ai-adventure-path' !== ( $path['name'] ?? '' ) ) {
			continue;
		}
		$steps = array();
		foreach ( (array) ( $path['innerBlocks'] ?? array() ) as $step ) {
			if ( ! is_array( $step ) || 'extrachill/ai-adventure-step' !== ( $step['name'] ?? '' ) ) {
				continue;
			}
			$step_attrs = (array) ( $step['attributes'] ?? array() );
			$triggers   = array();
			foreach ( (array) ( $step_attrs['triggers'] ?? array() ) as $trigger ) {
				$triggers[] = array(
					'action'      => (string) ( $trigger['triggerPhrase'] ?? '' ),
					'destination' => (string) ( $trigger['destinationStep'] ?? '' ),
				);
			}
			$steps[] = array(
				'id'       => (string) ( $step_attrs['stepId'] ?? '' ),
				'label'    => extrachill_ai_adventure_rich_text_plain( (string) ( $step_attrs['label'] ?? '' ) ),
				'prompt'   => extrachill_ai_adventure_rich_text_plain( (string) ( $step_attrs['stepPrompt'] ?? '' ) ),
				'triggers' => $triggers,
			);
		}
		$path_attrs = (array) ( $path['attributes'] ?? array() );
		$paths[]    = array(
			'label'  => extrachill_ai_adventure_rich_text_plain( (string) ( $path_attrs['label'] ?? '' ) ),
			'prompt' => extrachill_ai_adventure_rich_text_plain( (string) ( $path_attrs['pathPrompt'] ?? '' ) ),
			'steps'  => $steps,
		);
	}

	return array(
		'title'            => extrachill_ai_adventure_rich_text_plain( (string) ( $attrs['title'] ?? '' ) ),
		'adventure_prompt' => extrachill_ai_adventure_rich_text_plain( (string) ( $attrs['adventurePrompt'] ?? '' ) ),
		'persona'          => (string) ( $attrs['gameMasterPersona'] ?? EXTRACHILL_AI_ADVENTURE_DEFAULT_PERSONA ),
		'paths'            => $paths,
	);
}
