<?php
/**
 * Abilities: extrachill/ai-adventure-create, -get, -update, -validate
 *
 * Deterministic authoring surface for AI Adventure games, so an agent or
 * operator can build, inspect, and change an adventure without the block
 * editor. Callers supply a fully authored structured tree; these abilities
 * validate it with the runtime's rules and serialize it into exactly the
 * block markup the editor saves (see inc/authoring/adventure-shape.php).
 *
 * Mirrors the extrachill/trivia-create precedent in extrachill-content-blocks.
 *
 * @package ExtraChillAIAdventure
 */

defined( 'ABSPATH' ) || exit;

add_action( 'wp_abilities_api_init', 'extrachill_ai_adventure_register_authoring_abilities' );

/**
 * JSON schema for the structured adventure fields shared by create/update/validate.
 *
 * Nested fields carry no `required` lists on purpose: the ability's own
 * validator reports every problem with a field path instead of failing on the
 * first schema mismatch.
 *
 * @return array<string, array> Schema properties.
 */
function extrachill_ai_adventure_shape_schema_properties(): array {
	$trigger = array(
		'type'       => 'object',
		'properties' => array(
			'action'      => array(
				'type'        => 'string',
				'description' => __( 'Player action or decision that activates this trigger.', 'extrachill-ai-adventure' ),
			),
			'destination' => array(
				'type'        => 'string',
				'description' => __( 'Step id to move to, or "end_game".', 'extrachill-ai-adventure' ),
			),
		),
	);

	$step = array(
		'type'       => 'object',
		'properties' => array(
			'id'       => array(
				'type'        => 'string',
				'description' => __( 'Unique step id (letters, numbers, underscores, hyphens; max 64).', 'extrachill-ai-adventure' ),
			),
			'label'    => array( 'type' => 'string' ),
			'prompt'   => array(
				'type'        => 'string',
				'description' => __( 'What is happening at this moment in the story.', 'extrachill-ai-adventure' ),
			),
			'triggers' => array(
				'type'  => 'array',
				'items' => $trigger,
			),
		),
	);

	return array(
		'title'            => array(
			'type'        => 'string',
			'description' => __( 'Adventure title.', 'extrachill-ai-adventure' ),
		),
		'adventure_prompt' => array(
			'type'        => 'string',
			'description' => __( 'Overall plot shown to the player before they start.', 'extrachill-ai-adventure' ),
		),
		'persona'          => array(
			'type'        => 'string',
			'description' => __( 'Game master persona. Defaults to the block default.', 'extrachill-ai-adventure' ),
		),
		'paths'            => array(
			'type'        => 'array',
			'description' => __( 'Ordered narrative paths, each with ordered steps.', 'extrachill-ai-adventure' ),
			'items'       => array(
				'type'       => 'object',
				'properties' => array(
					'label'  => array( 'type' => 'string' ),
					'prompt' => array( 'type' => 'string' ),
					'steps'  => array(
						'type'  => 'array',
						'items' => $step,
					),
				),
			),
		),
	);
}

/**
 * Output schema for create/update.
 *
 * @return array
 */
function extrachill_ai_adventure_write_output_schema(): array {
	return array(
		'type'       => 'object',
		'properties' => array(
			'post_id'     => array( 'type' => 'integer' ),
			'post_url'    => array( 'type' => 'string' ),
			'edit_url'    => array( 'type' => 'string' ),
			'block_index' => array(
				'type'        => 'integer',
				'description' => __( 'Zero-based index of the adventure among adventure blocks in the post.', 'extrachill-ai-adventure' ),
			),
			'path_count'  => array( 'type' => 'integer' ),
			'step_count'  => array( 'type' => 'integer' ),
			'created'     => array( 'type' => 'boolean' ),
		),
	);
}

/**
 * Register the authoring abilities.
 */
function extrachill_ai_adventure_register_authoring_abilities(): void {
	if ( ! function_exists( 'wp_register_ability' ) ) {
		return;
	}

	$shape = extrachill_ai_adventure_shape_schema_properties();

	wp_register_ability(
		'extrachill/ai-adventure-create',
		array(
			'label'               => __( 'Create AI Adventure', 'extrachill-ai-adventure' ),
			'description'         => __( 'Validate a structured adventure and serialize it into extrachill/ai-adventure blocks in a new or existing post.', 'extrachill-ai-adventure' ),
			'category'            => 'extrachill-ai-adventure',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array_merge(
					$shape,
					array(
						'post_id'     => array(
							'type'        => 'integer',
							'description' => __( 'Existing post to append the adventure to. Omit to create a new post.', 'extrachill-ai-adventure' ),
						),
						'post_title'  => array(
							'type'        => 'string',
							'description' => __( 'Title for a new post. Defaults to the adventure title.', 'extrachill-ai-adventure' ),
						),
						'post_status' => array(
							'type' => 'string',
							'enum' => array( 'draft', 'pending', 'publish', 'private' ),
						),
						'post_type'   => array(
							'type'        => 'string',
							'description' => __( 'Post type for a new post. Defaults to post.', 'extrachill-ai-adventure' ),
						),
					)
				),
				'required'   => array( 'title', 'paths' ),
			),
			'output_schema'       => extrachill_ai_adventure_write_output_schema(),
			'permission_callback' => 'extrachill_ai_adventure_authoring_write_permission',
			'execute_callback'    => 'extrachill_ai_adventure_create_ability_execute',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'   => false,
					'idempotent' => false,
				),
			),
		)
	);

	wp_register_ability(
		'extrachill/ai-adventure-get',
		array(
			'label'               => __( 'Get AI Adventure', 'extrachill-ai-adventure' ),
			'description'         => __( 'Read an extrachill/ai-adventure block from a post as the structured shape accepted by create/update.', 'extrachill-ai-adventure' ),
			'category'            => 'extrachill-ai-adventure',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'post_id' => array( 'type' => 'integer' ),
					'index'   => array(
						'type'        => 'integer',
						'description' => __( 'Zero-based adventure index when a post has several. Defaults to 0.', 'extrachill-ai-adventure' ),
						'minimum'     => 0,
					),
				),
				'required'   => array( 'post_id' ),
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'post_id'         => array( 'type' => 'integer' ),
					'index'           => array( 'type' => 'integer' ),
					'adventure_count' => array( 'type' => 'integer' ),
					'adventure'       => array(
						'type'       => 'object',
						'properties' => $shape,
					),
				),
			),
			'permission_callback' => 'extrachill_ai_adventure_authoring_post_permission',
			'execute_callback'    => 'extrachill_ai_adventure_get_ability_execute',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'   => true,
					'idempotent' => true,
				),
			),
		)
	);

	wp_register_ability(
		'extrachill/ai-adventure-update',
		array(
			'label'               => __( 'Update AI Adventure', 'extrachill-ai-adventure' ),
			'description'         => __( 'Validate a structured adventure and replace an existing extrachill/ai-adventure block in a post.', 'extrachill-ai-adventure' ),
			'category'            => 'extrachill-ai-adventure',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array_merge(
					$shape,
					array(
						'post_id' => array( 'type' => 'integer' ),
						'index'   => array(
							'type'        => 'integer',
							'description' => __( 'Zero-based adventure index to replace. Defaults to 0.', 'extrachill-ai-adventure' ),
							'minimum'     => 0,
						),
					)
				),
				'required'   => array( 'post_id', 'title', 'paths' ),
			),
			'output_schema'       => extrachill_ai_adventure_write_output_schema(),
			'permission_callback' => 'extrachill_ai_adventure_authoring_post_permission',
			'execute_callback'    => 'extrachill_ai_adventure_update_ability_execute',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'   => false,
					'idempotent' => true,
				),
			),
		)
	);

	wp_register_ability(
		'extrachill/ai-adventure-validate',
		array(
			'label'               => __( 'Validate AI Adventure', 'extrachill-ai-adventure' ),
			'description'         => __( 'Check a structured adventure against the runtime rules without writing anything.', 'extrachill-ai-adventure' ),
			'category'            => 'extrachill-ai-adventure',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => $shape,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'valid'      => array( 'type' => 'boolean' ),
					'errors'     => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'code'    => array( 'type' => 'string' ),
								'field'   => array( 'type' => 'string' ),
								'message' => array( 'type' => 'string' ),
							),
						),
					),
					'path_count' => array( 'type' => 'integer' ),
					'step_count' => array( 'type' => 'integer' ),
				),
			),
			'permission_callback' => 'extrachill_ai_adventure_authoring_validate_permission',
			'execute_callback'    => 'extrachill_ai_adventure_validate_ability_execute',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'   => true,
					'idempotent' => true,
				),
			),
		)
	);
}

/**
 * Permission for create: edit_post on a targeted post, otherwise edit_posts.
 *
 * @param array $input Ability input.
 * @return bool|WP_Error
 */
function extrachill_ai_adventure_authoring_write_permission( array $input = array() ) {
	if ( ! empty( $input['post_id'] ) ) {
		return extrachill_ai_adventure_authoring_post_permission( $input );
	}

	return extrachill_ai_adventure_authoring_validate_permission();
}

/**
 * Permission for get/update: edit_post on the target post.
 *
 * @param array $input Ability input.
 * @return bool|WP_Error
 */
function extrachill_ai_adventure_authoring_post_permission( array $input = array() ) {
	$post_id = absint( $input['post_id'] ?? 0 );
	if ( $post_id < 1 || ! current_user_can( 'edit_post', $post_id ) ) {
		return new WP_Error(
			'rest_forbidden',
			__( 'You are not allowed to edit this post.', 'extrachill-ai-adventure' ),
			array( 'status' => 403 )
		);
	}

	return true;
}

/**
 * Permission for validate (and new-post create): edit_posts.
 *
 * @return bool|WP_Error
 */
function extrachill_ai_adventure_authoring_validate_permission() {
	if ( ! current_user_can( 'edit_posts' ) ) {
		return new WP_Error(
			'rest_forbidden',
			__( 'You are not allowed to create posts.', 'extrachill-ai-adventure' ),
			array( 'status' => 403 )
		);
	}

	return true;
}

/**
 * Pick the structured adventure fields out of an ability input.
 *
 * @param array $input Ability input.
 * @return array Structured adventure.
 */
function extrachill_ai_adventure_shape_from_input( array $input ): array {
	return array_intersect_key( $input, array_flip( array( 'title', 'adventure_prompt', 'persona', 'paths' ) ) );
}

/**
 * Build the create/update result payload.
 *
 * @param int   $post_id     Post ID.
 * @param int   $block_index Adventure index in the post.
 * @param array $adventure   Structured adventure.
 * @param bool  $created     Whether a new post was created.
 * @return array
 */
function extrachill_ai_adventure_write_result( int $post_id, int $block_index, array $adventure, bool $created ): array {
	$counts = extrachill_ai_adventure_shape_counts( $adventure );

	return array(
		'post_id'     => $post_id,
		'post_url'    => (string) get_permalink( $post_id ),
		'edit_url'    => (string) get_edit_post_link( $post_id, 'raw' ),
		'block_index' => $block_index,
		'path_count'  => $counts['paths'],
		'step_count'  => $counts['steps'],
		'created'     => $created,
	);
}

/**
 * Execute extrachill/ai-adventure-validate.
 *
 * @param array $input Structured adventure.
 * @return array
 */
function extrachill_ai_adventure_validate_ability_execute( array $input = array() ): array {
	$adventure = extrachill_ai_adventure_shape_from_input( $input );
	$errors    = extrachill_ai_adventure_validate_shape( $adventure );
	$counts    = extrachill_ai_adventure_shape_counts( $adventure );

	return array(
		'valid'      => empty( $errors ),
		'errors'     => $errors,
		'path_count' => $counts['paths'],
		'step_count' => $counts['steps'],
	);
}

/**
 * Execute extrachill/ai-adventure-create.
 *
 * @param array $input Ability input.
 * @return array|WP_Error
 */
function extrachill_ai_adventure_create_ability_execute( array $input ) {
	$adventure = extrachill_ai_adventure_shape_from_input( $input );
	$errors    = extrachill_ai_adventure_validate_shape( $adventure );
	if ( ! empty( $errors ) ) {
		return extrachill_ai_adventure_validation_error( $errors );
	}

	$markup  = serialize_block( extrachill_ai_adventure_build_block( $adventure ) );
	$post_id = absint( $input['post_id'] ?? 0 );

	if ( $post_id > 0 ) {
		$existing = get_post( $post_id );
		if ( ! $existing ) {
			return new WP_Error(
				'post_not_found',
				/* translators: %d: post ID */
				sprintf( __( 'Post %d not found.', 'extrachill-ai-adventure' ), $post_id ),
				array( 'status' => 404 )
			);
		}

		$block_index = count( extrachill_ai_adventure_collect_blocks( parse_blocks( (string) $existing->post_content ) ) );
		$separator   = '' === trim( (string) $existing->post_content ) ? '' : "\n\n";
		$updated     = wp_update_post(
			array(
				'ID'           => $post_id,
				'post_content' => wp_slash( $existing->post_content . $separator . $markup ),
			),
			true
		);
		if ( is_wp_error( $updated ) ) {
			return $updated;
		}

		return extrachill_ai_adventure_write_result( $post_id, $block_index, $adventure, false );
	}

	$post_title = sanitize_text_field( (string) ( $input['post_title'] ?? '' ) );
	if ( '' === $post_title ) {
		$post_title = sanitize_text_field( extrachill_ai_adventure_shape_string( $adventure, 'title' ) );
	}

	$post_type = sanitize_key( (string) ( $input['post_type'] ?? 'post' ) );
	if ( ! post_type_exists( $post_type ) ) {
		return new WP_Error(
			'invalid_post_type',
			/* translators: %s: post type */
			sprintf( __( 'Post type "%s" does not exist.', 'extrachill-ai-adventure' ), $post_type ),
			array( 'status' => 400 )
		);
	}

	$post_status = sanitize_key( (string) ( $input['post_status'] ?? 'draft' ) );
	if ( ! in_array( $post_status, array( 'draft', 'pending', 'publish', 'private' ), true ) ) {
		$post_status = 'draft';
	}

	$new_id = wp_insert_post(
		array(
			'post_title'   => wp_slash( $post_title ),
			'post_content' => wp_slash( $markup ),
			'post_status'  => $post_status,
			'post_type'    => $post_type,
		),
		true
	);
	if ( is_wp_error( $new_id ) ) {
		return $new_id;
	}

	return extrachill_ai_adventure_write_result( (int) $new_id, 0, $adventure, true );
}

/**
 * Execute extrachill/ai-adventure-get.
 *
 * @param array $input Ability input.
 * @return array|WP_Error
 */
function extrachill_ai_adventure_get_ability_execute( array $input ) {
	$post_id = absint( $input['post_id'] ?? 0 );
	$index   = max( 0, (int) ( $input['index'] ?? 0 ) );
	$post    = $post_id > 0 ? get_post( $post_id ) : null;
	if ( ! $post ) {
		return new WP_Error(
			'post_not_found',
			/* translators: %d: post ID */
			sprintf( __( 'Post %d not found.', 'extrachill-ai-adventure' ), $post_id ),
			array( 'status' => 404 )
		);
	}

	$blocks = extrachill_ai_adventure_collect_blocks( parse_blocks( (string) $post->post_content ) );
	if ( ! isset( $blocks[ $index ] ) ) {
		return new WP_Error(
			'adventure_not_found',
			/* translators: 1: adventure index, 2: post ID, 3: adventure count */
			sprintf( __( 'No adventure at index %1$d in post %2$d (%3$d found).', 'extrachill-ai-adventure' ), $index, $post_id, count( $blocks ) ),
			array( 'status' => 404 )
		);
	}

	return array(
		'post_id'         => $post_id,
		'index'           => $index,
		'adventure_count' => count( $blocks ),
		'adventure'       => extrachill_ai_adventure_block_to_shape( $blocks[ $index ] ),
	);
}

/**
 * Execute extrachill/ai-adventure-update.
 *
 * @param array $input Ability input.
 * @return array|WP_Error
 */
function extrachill_ai_adventure_update_ability_execute( array $input ) {
	$adventure = extrachill_ai_adventure_shape_from_input( $input );
	$errors    = extrachill_ai_adventure_validate_shape( $adventure );
	if ( ! empty( $errors ) ) {
		return extrachill_ai_adventure_validation_error( $errors );
	}

	$post_id = absint( $input['post_id'] ?? 0 );
	$index   = max( 0, (int) ( $input['index'] ?? 0 ) );
	$post    = $post_id > 0 ? get_post( $post_id ) : null;
	if ( ! $post ) {
		return new WP_Error(
			'post_not_found',
			/* translators: %d: post ID */
			sprintf( __( 'Post %d not found.', 'extrachill-ai-adventure' ), $post_id ),
			array( 'status' => 404 )
		);
	}

	$blocks = parse_blocks( (string) $post->post_content );
	if ( ! extrachill_ai_adventure_replace_block( $blocks, $index, extrachill_ai_adventure_build_block( $adventure ) ) ) {
		return new WP_Error(
			'adventure_not_found',
			/* translators: 1: adventure index, 2: post ID */
			sprintf( __( 'No adventure at index %1$d in post %2$d.', 'extrachill-ai-adventure' ), $index, $post_id ),
			array( 'status' => 404 )
		);
	}

	$updated = wp_update_post(
		array(
			'ID'           => $post_id,
			'post_content' => wp_slash( serialize_blocks( $blocks ) ),
		),
		true
	);
	if ( is_wp_error( $updated ) ) {
		return $updated;
	}

	return extrachill_ai_adventure_write_result( $post_id, $index, $adventure, false );
}
