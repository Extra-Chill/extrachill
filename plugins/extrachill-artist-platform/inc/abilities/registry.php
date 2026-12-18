<?php
/**
 * Ability registration.
 *
 * @package ExtraChillArtistPlatform
 * @since 1.7.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Register all artist platform abilities.
 */
function extrachill_artist_platform_register_abilities() {

	// --- Read abilities ---

	wp_register_ability(
		'extrachill/resolve-artist-platforms',
		array(
			'label'               => __( 'Resolve Artist Platforms', 'extrachill-artist-platform' ),
			'description'         => __( 'Find public artist links, photo suggestions, genres, and stats from one artist URL.', 'extrachill-artist-platform' ),
			'category'            => 'extrachill-artist-platform',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'url' => array(
						'type'      => 'string',
						'maxLength' => 2048,
					),
				),
				'required'             => array( 'url' ),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'required'   => array( 'links', 'images', 'genres', 'stats' ),
				'properties' => array(
					'links'  => array( 'type' => 'object' ),
					'images' => array( 'type' => 'array' ),
					'genres' => array( 'type' => 'array' ),
					'stats'  => array( 'type' => 'array' ),
				),
			),
			'execute_callback'    => 'extrachill_artist_platform_ability_resolve_artist_platforms',
			'permission_callback' => 'extrachill_artist_platform_ability_resolve_platforms_permission',
			'meta'                => array(
				'show_in_rest' => false,
				'annotations'  => array(
					'readonly'    => true,
					'idempotent'  => true,
					'destructive' => false,
				),
			),
		)
	);

	wp_register_ability(
		'extrachill/get-artist-data',
		array(
			'label'               => __( 'Get Artist Data', 'extrachill-artist-platform' ),
			'description'         => __( 'Retrieve core artist profile data including name, bio, images, and link page ID.', 'extrachill-artist-platform' ),
			'category'            => 'extrachill-artist-platform',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'artist_id' => array(
						'type'        => 'integer',
						'description' => __( 'Artist profile post ID.', 'extrachill-artist-platform' ),
					),
				),
				'required'   => array( 'artist_id' ),
			),
			'output_schema'       => array(
				'type'        => 'object',
				'description' => __( 'Artist profile data.', 'extrachill-artist-platform' ),
			),
			'execute_callback'    => 'extrachill_artist_platform_ability_get_artist_data',
			'permission_callback' => 'extrachill_artist_platform_ability_artist_permission',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => true,
					'idempotent'  => true,
					'destructive' => false,
				),
			),
		)
	);

	wp_register_ability(
		'extrachill/get-link-page-data',
		array(
			'label'               => __( 'Get Link Page Data', 'extrachill-artist-platform' ),
			'description'         => __( 'Retrieve complete link page data including links, styles, settings, and socials.', 'extrachill-artist-platform' ),
			'category'            => 'extrachill-artist-platform',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'artist_id'    => array(
						'type'        => 'integer',
						'description' => __( 'Artist profile post ID.', 'extrachill-artist-platform' ),
					),
					'link_page_id' => array(
						'type'        => 'integer',
						'description' => __( 'Link page post ID. Resolved automatically if omitted.', 'extrachill-artist-platform' ),
					),
				),
				'required'   => array( 'artist_id' ),
			),
			'output_schema'       => array(
				'type'        => 'object',
				'description' => __( 'Complete link page data.', 'extrachill-artist-platform' ),
			),
			'execute_callback'    => 'extrachill_artist_platform_ability_get_link_page_data',
			'permission_callback' => 'extrachill_artist_platform_ability_artist_permission',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => true,
					'idempotent'  => true,
					'destructive' => false,
				),
			),
		)
	);

	wp_register_ability(
		'extrachill/artist-public-projections',
		array(
			'label'               => __( 'Resolve Public Artist Projections', 'extrachill-artist-platform' ),
			'description'         => __( 'Resolve canonical public artist names and profile URLs from subscription slugs.', 'extrachill-artist-platform' ),
			'category'            => 'extrachill-artist-platform',
			'input_schema'        => array(
				'type'                 => 'object',
				'required'             => array( 'schema_version', 'slugs' ),
				'properties'           => array(
					'schema_version' => array(
						'type' => 'string',
						'enum' => array( '1' ),
					),
					'slugs'          => array(
						'type'        => 'array',
						'minItems'    => 1,
						'maxItems'    => 100,
						'uniqueItems' => true,
						'items'       => array(
							'type'      => 'string',
							'minLength' => 1,
							'maxLength' => 200,
							'pattern'   => '^[a-z0-9]+(?:-[a-z0-9]+)*$',
						),
					),
				),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'                 => 'object',
				'required'             => array( 'schema_version', 'items' ),
				'properties'           => array(
					'schema_version' => array(
						'type' => 'string',
						'enum' => array( '1' ),
					),
					'items'          => array(
						'type'     => 'array',
						'minItems' => 1,
						'maxItems' => 100,
						'items'    => array(
							'type'                 => 'object',
							'required'             => array( 'slug', 'status', 'name', 'url' ),
							'properties'           => array(
								'slug'   => array( 'type' => 'string' ),
								'status' => array(
									'type' => 'string',
									'enum' => array( 'resolved', 'not_found' ),
								),
								'name'   => array( 'type' => 'string' ),
								'url'    => array( 'type' => 'string' ),
							),
							'additionalProperties' => false,
						),
					),
				),
				'additionalProperties' => false,
			),
			'execute_callback'    => 'extrachill_artist_platform_ability_artist_public_projections',
			'permission_callback' => '__return_true',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => true,
					'idempotent'  => true,
					'destructive' => false,
				),
			),
		)
	);

	wp_register_ability(
		'extrachill/preview-link-page',
		array(
			'label'               => __( 'Preview Link Page', 'extrachill-artist-platform' ),
			'description'         => __( 'Preview an artist Link Page: public URL, resolved CSS defaults and derived variables, and WCAG contrast checks (4.5 threshold). Also captures a full-page screenshot of the live public URL at the viewport (default 390x844) and returns its image URL; pass screenshot=false to skip it.', 'extrachill-artist-platform' ),
			'category'            => 'extrachill-artist-platform',
			'input_schema'        => array(
				'type'                 => 'object',
				'required'             => array( 'artist_id' ),
				'additionalProperties' => false,
				'properties'           => array(
					'artist_id'  => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'screenshot' => array(
						'type'        => 'boolean',
						'default'     => true,
						'description' => 'Capture a full-page screenshot of the live public URL (up to 30s).',
					),
					'viewport'   => array(
						'type'                 => 'object',
						'required'             => array( 'width', 'height' ),
						'additionalProperties' => false,
						'default'              => array(
							'width'  => 390,
							'height' => 844,
						),
						'properties'           => array(
							'width'  => array(
								'type'    => 'integer',
								'minimum' => 1,
								'maximum' => 10000,
							),
							'height' => array(
								'type'    => 'integer',
								'minimum' => 1,
								'maximum' => 10000,
							),
						),
					),
				),
			),
			'output_schema'       => array(
				'type'       => 'object',
				'required'   => array( 'public_url', 'viewport', 'resolved_styles', 'contrast_report', 'screenshot' ),
				'properties' => array(
					'public_url'      => array(
						'type'   => 'string',
						'format' => 'uri',
					),
					'viewport'        => array( 'type' => 'object' ),
					'resolved_styles' => array( 'type' => 'object' ),
					'contrast_report' => array( 'type' => 'object' ),
					'screenshot'      => array( 'type' => 'object' ),
				),
			),
			'execute_callback'    => 'extrachill_artist_platform_ability_preview_link_page',
			'permission_callback' => 'extrachill_artist_platform_ability_artist_permission',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => true,
					'idempotent'  => true,
					'destructive' => false,
				),
			),
		)
	);

	// --- Write abilities ---

	wp_register_ability(
		'extrachill/onboard-external-artist',
		array(
			'label'               => __( 'Onboard External Artist', 'extrachill-artist-platform' ),
			'description'         => __( 'Resolve or provision a consent-aware artist onboarding offer from a generic external source.', 'extrachill-artist-platform' ),
			'category'            => 'extrachill-artist-platform',
			'input_schema'        => array(
				'type'                 => 'object',
				'required'             => array( 'artist_name', 'source_type', 'source_id' ),
				'properties'           => array(
					'submitter_user_id' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'submitter_email'   => array(
						'type'   => 'string',
						'format' => 'email',
					),
					'artist_name'       => array(
						'type'      => 'string',
						'minLength' => 1,
					),
					'artist_term_id'    => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'artist_profile_id' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'source_type'       => array(
						'type'      => 'string',
						'minLength' => 1,
					),
					'source_id'         => array(
						'type'      => 'string',
						'minLength' => 1,
					),
					'return_url'        => array(
						'type'   => 'string',
						'format' => 'uri',
					),
					'consent'           => array(
						'type'                 => 'object',
						'properties'           => array(
							'profile_creation'   => array( 'type' => 'boolean' ),
							'link_page'          => array( 'type' => 'boolean' ),
							'disclosure_version' => array( 'type' => 'string' ),
						),
						'additionalProperties' => false,
					),
				),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'                 => 'object',
				'required'             => array( 'outcome', 'user', 'artist', 'membership', 'claim', 'link_page', 'source', 'return_url', 'next_action' ),
				'properties'           => array(
					'outcome'     => array(
						'type' => 'string',
						'enum' => array( 'account_claim_required', 'authentication_required', 'artist_consent_required', 'membership_request_required', 'managed_artist', 'artist_created' ),
					),
					'user'        => array(
						'type'                 => 'object',
						'required'             => array( 'id', 'state', 'created' ),
						'properties'           => array(
							'id'      => array(
								'type'    => 'integer',
								'minimum' => 1,
							),
							'state'   => array(
								'type' => 'string',
								'enum' => array( 'unclaimed', 'created', 'existing' ),
							),
							'created' => array( 'type' => 'boolean' ),
						),
						'additionalProperties' => false,
					),
					'artist'      => array(
						'type'                 => 'object',
						'required'             => array( 'name', 'profile_id', 'term_id', 'state' ),
						'properties'           => array(
							'name'               => array( 'type' => 'string' ),
							'profile_id'         => array( 'type' => array( 'integer', 'null' ) ),
							'term_id'            => array( 'type' => array( 'integer', 'null' ) ),
							'state'              => array(
								'type' => 'string',
								'enum' => array( 'existing_profile', 'existing_canonical_identity', 'new_eligible', 'eligible_after_claim_and_consent', 'eligible_after_authentication_and_consent', 'eligible_after_consent', 'created' ),
							),
							'disclosure_version' => array( 'type' => 'string' ),
						),
						'additionalProperties' => false,
					),
					'membership'  => array(
						'type'                 => 'object',
						'required'             => array( 'state' ),
						'properties'           => array(
							'state' => array(
								'type' => 'string',
								'enum' => array( 'managed', 'request_required', 'not_applicable' ),
							),
						),
						'additionalProperties' => false,
					),
					'claim'       => array(
						'type'                 => 'object',
						'required'             => array( 'required', 'delivery' ),
						'properties'           => array(
							'required' => array( 'type' => 'boolean' ),
							'delivery' => array(
								'type' => 'string',
								'enum' => array( 'not_required', 'previously_provisioned', 'sent', 'previously_sent', 'pending', 'busy', 'failed', 'sent_unconfirmed' ),
							),
						),
						'additionalProperties' => false,
					),
					'link_page'   => array(
						'type'                 => 'object',
						'required'             => array( 'state', 'id' ),
						'properties'           => array(
							'state' => array(
								'type' => 'string',
								'enum' => array( 'unavailable', 'offered', 'existing', 'created' ),
							),
							'id'    => array( 'type' => array( 'integer', 'null' ) ),
						),
						'additionalProperties' => false,
					),
					'source'      => array(
						'type'                 => 'object',
						'required'             => array( 'type', 'id' ),
						'properties'           => array(
							'type' => array( 'type' => 'string' ),
							'id'   => array( 'type' => 'string' ),
						),
						'additionalProperties' => false,
					),
					'return_url'  => array( 'type' => 'string' ),
					'next_action' => array(
						'type' => 'string',
						'enum' => array( 'none', 'claim_account', 'request_membership', 'authenticate', 'confirm_profile_creation', 'manage_artist' ),
					),
				),
				'additionalProperties' => false,
			),
			'execute_callback'    => 'extrachill_artist_platform_ability_onboard_external_artist',
			'permission_callback' => 'extrachill_artist_platform_ability_external_onboarding_permission',
			'meta'                => array(
				'show_in_rest' => false,
				'annotations'  => array(
					'readonly'    => false,
					'idempotent'  => true,
					'destructive' => false,
				),
			),
		)
	);

	wp_register_ability(
		'extrachill/create-artist',
		array(
			'label'               => __( 'Create Artist', 'extrachill-artist-platform' ),
			'description'         => __( 'Create a new artist profile and link the current user as a member.', 'extrachill-artist-platform' ),
			'category'            => 'extrachill-artist-platform',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'name'           => array(
						'type'        => 'string',
						'description' => __( 'Artist name.', 'extrachill-artist-platform' ),
					),
					'bio'            => array(
						'type'        => 'string',
						'description' => __( 'Artist bio (HTML allowed).', 'extrachill-artist-platform' ),
					),
					'local_scene'    => array( 'type' => 'string' ),
					'local_city'     => array(
						'type'        => 'string',
						'description' => __( 'Local city/scene.', 'extrachill-artist-platform' ),
					),
					'genres'         => array(
						'type'        => 'array',
						'items'       => array( 'type' => 'string' ),
						'maxItems'    => 3,
						'description' => __( 'Genre slugs or names, resolved against the network genre vocabulary (max 3). Unresolvable values are dropped.', 'extrachill-artist-platform' ),
					),
					'performer_kind' => array(
						'type'        => 'string',
						'description' => __( 'Performer kind: music (default) or comedy. Genre only applies to music.', 'extrachill-artist-platform' ),
					),
					'user_id'        => array(
						'type'        => 'integer',
						'description' => __( 'User ID to link as member. Defaults to current user.', 'extrachill-artist-platform' ),
					),
				),
				'required'   => array( 'name' ),
			),
			'output_schema'       => array(
				'type'        => 'object',
				'description' => __( 'Created artist profile data.', 'extrachill-artist-platform' ),
			),
			'execute_callback'    => 'extrachill_artist_platform_ability_create_artist',
			'permission_callback' => 'extrachill_artist_platform_ability_create_permission',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => false,
					'idempotent'  => false,
					'destructive' => false,
				),
			),
		)
	);

	wp_register_ability(
		'extrachill/update-artist',
		array(
			'label'               => __( 'Update Artist', 'extrachill-artist-platform' ),
			'description'         => __( 'Update an existing artist profile. Supports partial updates.', 'extrachill-artist-platform' ),
			'category'            => 'extrachill-artist-platform',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'artist_id'        => array(
						'type'        => 'integer',
						'description' => __( 'Artist profile post ID.', 'extrachill-artist-platform' ),
					),
					'name'             => array(
						'type'        => 'string',
						'description' => __( 'Artist name.', 'extrachill-artist-platform' ),
					),
					'bio'              => array(
						'type'        => 'string',
						'description' => __( 'Artist bio (HTML allowed).', 'extrachill-artist-platform' ),
					),
					'local_scene'      => array( 'type' => 'string' ),
					'local_city'       => array(
						'type'        => 'string',
						'description' => __( 'Local city/scene.', 'extrachill-artist-platform' ),
					),
					'genres'           => array(
						'type'        => 'array',
						'items'       => array( 'type' => 'string' ),
						'maxItems'    => 3,
						'description' => __( 'Genre slugs or names, resolved against the network genre vocabulary (max 3). Unresolvable values are dropped. Empty array clears genres.', 'extrachill-artist-platform' ),
					),
					'performer_kind'   => array(
						'type'        => 'string',
						'enum'        => array( 'music', 'comedy' ),
						'description' => __( 'Performer kind: music (bands and musicians) or comedy. Drives the schema.org entity type.', 'extrachill-artist-platform' ),
					),
					'profile_image_id' => array(
						'type'        => 'integer',
						'description' => __( 'Profile image attachment ID in the artist site media library. 0 to remove.', 'extrachill-artist-platform' ),
					),
					'header_image_id'  => array(
						'type'        => 'integer',
						'description' => __( 'Header image attachment ID. 0 to remove.', 'extrachill-artist-platform' ),
					),
				),
				'required'   => array( 'artist_id' ),
			),
			'output_schema'       => array(
				'type'        => 'object',
				'description' => __( 'Updated artist profile data.', 'extrachill-artist-platform' ),
			),
			'execute_callback'    => 'extrachill_artist_platform_ability_update_artist',
			'permission_callback' => 'extrachill_artist_platform_ability_artist_permission',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => false,
					'idempotent'  => true,
					'destructive' => false,
				),
			),
		)
	);

	wp_register_ability(
		'extrachill/save-link-page-links',
		array(
			'label'               => __( 'Save Link Page Links', 'extrachill-artist-platform' ),
			'description'         => __( 'Save link sections and buttons to a link page. Full replacement with ID assignment. Links support a featured boolean (first on the page wins) and optional thumbnail_url (absolute HTTP/HTTPS only).', 'extrachill-artist-platform' ),
			'category'            => 'extrachill-artist-platform',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'artist_id'   => array(
						'type'        => 'integer',
						'description' => __( 'Artist profile post ID.', 'extrachill-artist-platform' ),
					),
					'links'       => array(
						'type'        => 'array',
						'description' => __( 'Array of link sections with nested links.', 'extrachill-artist-platform' ),
					),
					'allow_empty' => array(
						'type'        => 'boolean',
						'description' => __( 'Explicit intent to replace a populated Link Page with zero links. Must be strictly true; any other value is treated as absent and a destructive empty save is refused.', 'extrachill-artist-platform' ),
					),
				),
				'required'   => array( 'artist_id', 'links' ),
			),
			'output_schema'       => array(
				'type'        => 'object',
				'description' => __( 'Updated link page data.', 'extrachill-artist-platform' ),
			),
			'execute_callback'    => 'extrachill_artist_platform_ability_save_link_page_links',
			'permission_callback' => 'extrachill_artist_platform_ability_artist_permission',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => false,
					'idempotent'  => true,
					'destructive' => false,
				),
			),
		)
	);

	wp_register_ability(
		'extrachill/save-link-page-styles',
		array(
			'label'               => __( 'Save Link Page Styles', 'extrachill-artist-platform' ),
			'description'         => __( 'Save CSS variables for a link page. Merges with existing styles. Set --link-page-button-finish to flat (default) or gloss for a translucent button sheen. Gradients support --link-page-background-gradient-direction (0 to 360deg, to right, or to bottom), start/end colors, and optional --link-page-background-gradient-middle (empty string disables the middle stop). Independent element colors: --link-page-link-text-color (button text), --link-page-button-hover-text-color (hover/tapped text), and --link-page-icon-color (icons, defaults to page text color). Supports --link-page-button-fill (solid|gradient, background to accent) and --link-page-button-shadow (none|soft|glow, using border/accent color). Supports --link-page-card-bg-color as hex, rgb(), or rgba() (alpha 0–1); none or transparent removes the card panel background. Background image treatment: --link-page-image-blur (0–20px), --link-page-image-brightness (50–150%), --link-page-image-position (x% y%, each 0–100, or position keywords). --link-page-overlay-color accepts hex or rgba with alpha for overlay color and opacity; overlay is 0 or 1. Filters affect the background only.', 'extrachill-artist-platform' ),
			'category'            => 'extrachill-artist-platform',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'artist_id' => array(
						'type'        => 'integer',
						'description' => __( 'Artist profile post ID.', 'extrachill-artist-platform' ),
					),
					'css_vars'  => array(
						'type'        => 'object',
						'description' => __( 'CSS variables to save. Merged with existing.', 'extrachill-artist-platform' ),
					),
				),
				'required'   => array( 'artist_id', 'css_vars' ),
			),
			'output_schema'       => array(
				'type'        => 'object',
				'description' => __( 'Updated link page data.', 'extrachill-artist-platform' ),
			),
			'execute_callback'    => 'extrachill_artist_platform_ability_save_link_page_styles',
			'permission_callback' => 'extrachill_artist_platform_ability_artist_permission',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => false,
					'idempotent'  => true,
					'destructive' => false,
				),
			),
		)
	);

	wp_register_ability(
		'extrachill/save-link-page-settings',
		array(
			'label'               => __( 'Save Link Page Settings', 'extrachill-artist-platform' ),
			'description'         => __( 'Save advanced settings for a link page. Merges with existing settings.', 'extrachill-artist-platform' ),
			'category'            => 'extrachill-artist-platform',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'default_tab_id'      => array(
						'type'        => 'string',
						'minLength'   => 1,
						'description' => __( 'Existing Link Page tab ID to show at the bare page URL.', 'extrachill-artist-platform' ),
					),
					'artist_id'           => array(
						'type'        => 'integer',
						'description' => __( 'Artist profile post ID.', 'extrachill-artist-platform' ),
					),
					'settings'            => array(
						'type'        => 'object',
						'description' => __( 'Settings to save.', 'extrachill-artist-platform' ),
					),
					'bio'                 => array(
						'type'        => 'string',
						'description' => __( 'Short bio displayed on the public link page.', 'extrachill-artist-platform' ),
					),
					'display_title'       => array(
						'type'        => 'string',
						'description' => __( 'Display title owned by the Link Page.', 'extrachill-artist-platform' ),
					),
					'background_image_id' => array(
						'type'        => 'integer',
						'description' => __( 'Background image attachment ID. 0 to remove.', 'extrachill-artist-platform' ),
					),
					'profile_image_id'    => array(
						'type'        => 'integer',
						'description' => __( 'Profile image attachment ID in the Link Page storage site media library. Copied to the artist site. 0 to remove.', 'extrachill-artist-platform' ),
					),
				),
				'required'   => array( 'artist_id' ),
			),
			'output_schema'       => array(
				'type'        => 'object',
				'description' => __( 'Updated link page data.', 'extrachill-artist-platform' ),
			),
			'execute_callback'    => 'extrachill_artist_platform_ability_save_link_page_settings',
			'permission_callback' => 'extrachill_artist_platform_ability_artist_permission',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => false,
					'idempotent'  => true,
					'destructive' => false,
				),
			),
		)
	);

	wp_register_ability(
		'extrachill/create-artist-link-page',
		array(
			'label'               => __( 'Create Artist Link Page', 'extrachill-artist-platform' ),
			'description'         => __( 'Create the Link Page for an artist that does not have one yet. Returns the existing page when one already exists.', 'extrachill-artist-platform' ),
			'category'            => 'extrachill-artist-platform',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'artist_id' => array(
						'type'        => 'integer',
						'description' => __( 'Artist profile post ID.', 'extrachill-artist-platform' ),
					),
				),
				'required'   => array( 'artist_id' ),
			),
			'output_schema'       => array(
				'type'        => 'object',
				'description' => __( 'Artist ID, Link Page ID, and editor URL.', 'extrachill-artist-platform' ),
			),
			'execute_callback'    => 'extrachill_artist_platform_ability_create_artist_link_page',
			'permission_callback' => 'extrachill_artist_platform_ability_artist_permission',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => false,
					'idempotent'  => true,
					'destructive' => false,
				),
			),
		)
	);

	wp_register_ability(
		'extrachill/save-social-links',
		array(
			'label'               => __( 'Save Social Links', 'extrachill-artist-platform' ),
			'description'         => __( 'Save social links for an artist profile. Full replacement.', 'extrachill-artist-platform' ),
			'category'            => 'extrachill-artist-platform',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'artist_id'    => array(
						'type'        => 'integer',
						'description' => __( 'Artist profile post ID.', 'extrachill-artist-platform' ),
					),
					'social_links' => array(
						'type'        => 'array',
						'description' => __( 'Array of social link objects with type and url.', 'extrachill-artist-platform' ),
					),
				),
				'required'   => array( 'artist_id', 'social_links' ),
			),
			'output_schema'       => array(
				'type'        => 'object',
				'description' => __( 'Updated social links data.', 'extrachill-artist-platform' ),
			),
			'execute_callback'    => 'extrachill_artist_platform_ability_save_social_links',
			'permission_callback' => 'extrachill_artist_platform_ability_artist_permission',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => false,
					'idempotent'  => true,
					'destructive' => false,
				),
			),
		)
	);

	// ──────────────────────────────────────────────────────────────────────
	// Artist-domain abilities (extrachill-artists category) — issue #27
	// ──────────────────────────────────────────────────────────────────────

	wp_register_ability(
		'extrachill/artists-list',
		array(
			'label'               => __( 'List artists', 'extrachill-artist-platform' ),
			'description'         => __( 'Returns paginated list of published artist profiles.', 'extrachill-artist-platform' ),
			'category'            => 'extrachill-artists',
			'input_schema'        => array(
				'type'                 => 'object',
				'required'             => array(),
				'properties'           => array(
					'page'        => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'Page number.', 'extrachill-artist-platform' ),
					),
					'per_page'    => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'maximum'     => 100,
						'description' => __( 'Results per page.', 'extrachill-artist-platform' ),
					),
					'search'      => array(
						'type'        => 'string',
						'description' => __( 'Search by artist name.', 'extrachill-artist-platform' ),
					),
					'local_scene' => array( 'type' => 'string' ),
				),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'artists'  => array( 'type' => 'array' ),
					'total'    => array( 'type' => 'integer' ),
					'page'     => array( 'type' => 'integer' ),
					'per_page' => array( 'type' => 'integer' ),
					'pages'    => array( 'type' => 'integer' ),
				),
			),
			'execute_callback'    => 'extrachill_artist_platform_ability_artists_list',
			'permission_callback' => '__return_true',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => true,
					'destructive' => false,
					'idempotent'  => true,
				),
			),
		)
	);

	wp_register_ability(
		'extrachill/get-artist-platform-stats',
		array(
			'label'               => __( 'Get artist platform stats', 'extrachill-artist-platform' ),
			'description'         => __( 'Point-in-time platform aggregates: total published artist profiles, total published link pages, profiles created in last N days, and link pages with at least one view/click in last N days. Funnel conversion-over-time is read separately via extrachill/get-analytics-summary.', 'extrachill-artist-platform' ),
			'category'            => 'extrachill-artists',
			'input_schema'        => array(
				'type'                 => 'object',
				'required'             => array(),
				'properties'           => array(
					'days' => array(
						'type'        => 'integer',
						'minimum'     => 0,
						'maximum'     => 90,
						'description' => __( 'Window in days for the recent aggregates. 0 disables the recent metrics window. Default 28.', 'extrachill-artist-platform' ),
					),
				),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'total_artist_profiles'      => array( 'type' => 'integer' ),
					'total_link_pages'           => array( 'type' => 'integer' ),
					'profiles_created_recent'    => array( 'type' => 'integer' ),
					'active_link_pages_recent'   => array( 'type' => array( 'integer', 'null' ) ),
					'link_page_analytics_status' => array(
						'type' => 'string',
						'enum' => array( 'available', 'no_data', 'disabled', 'unavailable', 'error', 'malformed_response' ),
					),
					'link_page_analytics_error'  => array( 'type' => array( 'string', 'null' ) ),
					'days'                       => array( 'type' => 'integer' ),
				),
			),
			'execute_callback'    => 'extrachill_artist_platform_ability_get_artist_platform_stats',
			'permission_callback' => function () {
				$actor = extrachill_artist_platform_ability_actor( 'manage_options' );

				return $actor['trusted_system'] || ( $actor['user_id'] && user_can( $actor['user_id'], 'manage_options' ) );
			},
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => true,
					'destructive' => false,
					'idempotent'  => true,
				),
			),
		)
	);

	wp_register_ability(
		'extrachill/artist-get',
		array(
			'label'               => __( 'Get artist by ID', 'extrachill-artist-platform' ),
			'description'         => __( 'Returns the canonical published artist profile payload, including imagery, profile details, and official links.', 'extrachill-artist-platform' ),
			'category'            => 'extrachill-artists',
			'input_schema'        => array(
				'type'                 => 'object',
				'required'             => array( 'id' ),
				'properties'           => array(
					'id' => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'Artist profile post ID.', 'extrachill-artist-platform' ),
					),
				),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'id'                => array( 'type' => 'integer' ),
					'name'              => array( 'type' => 'string' ),
					'slug'              => array( 'type' => 'string' ),
					'permalink'         => array(
						'type'   => 'string',
						'format' => 'uri',
					),
					'bio'               => array( 'type' => 'string' ),
					'local_scene'       => array( 'type' => array( 'string', 'null' ) ),
					'local_city'        => array( 'type' => array( 'string', 'null' ) ),
					'genres'            => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
					'genre_labels'      => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
					'profile_image_id'  => array( 'type' => array( 'integer', 'null' ) ),
					'profile_image_url' => array( 'type' => array( 'string', 'null' ) ),
					'header_image_id'   => array( 'type' => array( 'integer', 'null' ) ),
					'header_image_url'  => array( 'type' => array( 'string', 'null' ) ),
					'official_links'    => array( 'type' => 'array' ),
					'link_page_id'      => array( 'type' => array( 'integer', 'null' ) ),
				),
			),
			'execute_callback'    => 'extrachill_artist_platform_ability_artist_get',
			'permission_callback' => '__return_true',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => true,
					'destructive' => false,
					'idempotent'  => true,
				),
			),
		)
	);

	wp_register_ability(
		'extrachill/artist-get-links',
		array(
			'label'               => __( 'Get artist link page', 'extrachill-artist-platform' ),
			'description'         => __( 'Retrieves complete link page data for an artist.', 'extrachill-artist-platform' ),
			'category'            => 'extrachill-artists',
			'input_schema'        => array(
				'type'                 => 'object',
				'required'             => array( 'id' ),
				'properties'           => array(
					'id' => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'Artist profile post ID.', 'extrachill-artist-platform' ),
					),
				),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'        => 'object',
				'description' => __( 'Complete link page data.', 'extrachill-artist-platform' ),
			),
			'execute_callback'    => 'extrachill_artist_platform_ability_artist_get_links',
			'permission_callback' => 'extrachill_artist_platform_ability_artist_permission',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => true,
					'destructive' => false,
					'idempotent'  => true,
				),
			),
		)
	);

	wp_register_ability(
		'extrachill/artist-backfill-local-scenes',
		array(
			'label'               => __( 'Backfill artist Local Scenes', 'extrachill-artist-platform' ),
			'description'         => __( 'Maps legacy free-text artist locations to canonical Local Scenes. Dry run unless apply is true; existing scenes are never overwritten.', 'extrachill-artist-platform' ),
			'category'            => 'extrachill-artists',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'apply' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'  => 'array',
				'items' => array( 'type' => 'object' ),
			),
			'execute_callback'    => 'extrachill_artist_platform_ability_backfill_local_scenes',
			'permission_callback' => 'extrachill_artist_platform_ability_admin_permission',
			'meta'                => array(
				'show_in_rest' => false,
				'annotations'  => array(
					'readonly'    => false,
					'destructive' => false,
					'idempotent'  => true,
				),
			),
		)
	);

	wp_register_ability(
		'extrachill/artist-get-local-support-availability',
		array(
			'label'               => __( 'Get artist local support availability', 'extrachill-artist-platform' ),
			'description'         => __( 'Returns local support availability for an exactly managed artist.', 'extrachill-artist-platform' ),
			'category'            => 'extrachill-artists',
			'input_schema'        => array(
				'type'                 => 'object',
				'required'             => array( 'id' ),
				'properties'           => array(
					'id' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'                 => 'object',
				'required'             => array( 'artist_id', 'available', 'scene' ),
				'properties'           => array(
					'artist_id' => array( 'type' => 'integer' ),
					'available' => array( 'type' => 'boolean' ),
					'scene'     => array( 'type' => array( 'object', 'null' ) ),
				),
				'additionalProperties' => false,
			),
			'execute_callback'    => 'extrachill_artist_platform_ability_get_local_support_availability',
			'permission_callback' => 'extrachill_artist_platform_ability_artist_permission',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => true,
					'destructive' => false,
					'idempotent'  => true,
				),
			),
		)
	);

	wp_register_ability(
		'extrachill/artist-update-local-support-availability',
		array(
			'label'               => __( 'Update artist local support availability', 'extrachill-artist-platform' ),
			'description'         => __( 'Enables or disables local support matching for an exactly managed artist.', 'extrachill-artist-platform' ),
			'category'            => 'extrachill-artists',
			'input_schema'        => array(
				'type'                 => 'object',
				'required'             => array( 'id', 'available' ),
				'properties'           => array(
					'id'         => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'available'  => array( 'type' => 'boolean' ),
					'scene_slug' => array( 'type' => 'string' ),
				),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'                 => 'object',
				'required'             => array( 'artist_id', 'available', 'scene' ),
				'properties'           => array(
					'artist_id' => array( 'type' => 'integer' ),
					'available' => array( 'type' => 'boolean' ),
					'scene'     => array( 'type' => array( 'object', 'null' ) ),
				),
				'additionalProperties' => false,
			),
			'execute_callback'    => 'extrachill_artist_platform_ability_update_local_support_availability',
			'permission_callback' => 'extrachill_artist_platform_ability_artist_permission',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => false,
					'destructive' => false,
					'idempotent'  => true,
				),
			),
		)
	);

	wp_register_ability(
		'extrachill/artist-query-local-support-candidates',
		array(
			'label'               => __( 'Query local support candidates', 'extrachill-artist-platform' ),
			'description'         => __( 'Returns privacy-safe local support candidates for an authorized producer.', 'extrachill-artist-platform' ),
			'category'            => 'extrachill-artists',
			'input_schema'        => array(
				'type'                 => 'object',
				'required'             => array( 'producer', 'scene_slug' ),
				'properties'           => array(
					'producer'           => array( 'type' => 'string' ),
					'scene_slug'         => array( 'type' => 'string' ),
					'genres'             => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
					'exclude_artist_ids' => array(
						'type'  => 'array',
						'items' => array( 'type' => 'integer' ),
					),
				),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'                 => 'object',
				'required'             => array( 'location', 'candidates' ),
				'properties'           => array(
					'location'   => array( 'type' => 'object' ),
					'candidates' => array(
						'type'  => 'array',
						'items' => array(
							'type'                 => 'object',
							'required'             => array( 'artist_profile_id', 'artist_term_id', 'name', 'slug', 'permalink', 'genres', 'genre_labels', 'local_city', 'profile_image_url', 'header_image_url', 'manager_user_ids' ),
							'properties'           => array(
								'artist_profile_id' => array( 'type' => 'integer' ),
								'artist_term_id'    => array( 'type' => 'integer' ),
								'name'              => array( 'type' => 'string' ),
								'slug'              => array( 'type' => 'string' ),
								'permalink'         => array(
									'type'   => 'string',
									'format' => 'uri',
								),
								'genres'            => array(
									'type'  => 'array',
									'items' => array( 'type' => 'string' ),
								),
								'genre_labels'      => array(
									'type'  => 'array',
									'items' => array( 'type' => 'string' ),
								),
								'local_city'        => array( 'type' => array( 'string', 'null' ) ),
								'profile_image_url' => array( 'type' => array( 'string', 'null' ) ),
								'header_image_url'  => array( 'type' => array( 'string', 'null' ) ),
								'manager_user_ids'  => array(
									'type'  => 'array',
									'items' => array( 'type' => 'integer' ),
								),
							),
							'additionalProperties' => false,
						),
					),
				),
				'additionalProperties' => false,
			),
			'execute_callback'    => 'extrachill_artist_platform_ability_query_local_support_candidates',
			'permission_callback' => 'extrachill_artist_platform_ability_local_support_producer_permission',
			'meta'                => array(
				'show_in_rest' => false,
				'annotations'  => array(
					'readonly'    => true,
					'destructive' => false,
					'idempotent'  => true,
				),
			),
		)
	);

	wp_register_ability(
		'extrachill/artist-update-links',
		array(
			'label'               => __( 'Update artist link page', 'extrachill-artist-platform' ),
			'description'         => __( 'Updates link page data (links, styles, settings, socials).', 'extrachill-artist-platform' ),
			'category'            => 'extrachill-artists',
			'input_schema'        => array(
				'type'                 => 'object',
				'required'             => array( 'id' ),
				'properties'           => array(
					'id'                  => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'Artist profile post ID.', 'extrachill-artist-platform' ),
					),
					'links'               => array(
						'type'        => 'array',
						'description' => __( 'Link sections with nested links.', 'extrachill-artist-platform' ),
					),
					'css_vars'            => array(
						'type'        => 'object',
						'description' => __( 'CSS variables to save.', 'extrachill-artist-platform' ),
					),
					'settings'            => array(
						'type'        => 'object',
						'description' => __( 'Advanced settings.', 'extrachill-artist-platform' ),
					),
					'socials'             => array(
						'type'        => 'array',
						'description' => __( 'Social link objects.', 'extrachill-artist-platform' ),
					),
					'background_image_id' => array(
						'type'        => 'integer',
						'description' => __( 'Background image attachment ID.', 'extrachill-artist-platform' ),
					),
					'profile_image_id'    => array(
						'type'        => 'integer',
						'description' => __( 'Profile image attachment ID in the Link Page storage site media library. Copied to the artist site. 0 to remove.', 'extrachill-artist-platform' ),
					),
					'bio'                 => array(
						'type'        => 'string',
						'description' => __( 'Short bio for the link page.', 'extrachill-artist-platform' ),
					),
					'default_tab_id'      => array(
						'type'        => 'string',
						'minLength'   => 1,
						'description' => __( 'Existing Link Page tab ID to show at the bare page URL.', 'extrachill-artist-platform' ),
					),
				),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'        => 'object',
				'description' => __( 'Fresh link page data after update.', 'extrachill-artist-platform' ),
			),
			'execute_callback'    => 'extrachill_artist_platform_ability_artist_update_links',
			'permission_callback' => 'extrachill_artist_platform_ability_artist_permission',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => false,
					'destructive' => false,
					'idempotent'  => true,
				),
			),
		)
	);

	wp_register_ability(
		'extrachill/artist-get-permissions',
		array(
			'label'               => __( 'Get artist permissions', 'extrachill-artist-platform' ),
			'description'         => __( 'Checks current user permissions for an artist profile.', 'extrachill-artist-platform' ),
			'category'            => 'extrachill-artists',
			'input_schema'        => array(
				'type'                 => 'object',
				'required'             => array( 'id' ),
				'properties'           => array(
					'id' => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'Artist profile post ID.', 'extrachill-artist-platform' ),
					),
				),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'can_edit'   => array( 'type' => 'boolean' ),
					'manage_url' => array( 'type' => 'string' ),
					'user_id'    => array( 'type' => 'integer' ),
				),
			),
			'execute_callback'    => 'extrachill_artist_platform_ability_artist_get_permissions',
			'permission_callback' => '__return_true',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => true,
					'destructive' => false,
					'idempotent'  => true,
				),
			),
		)
	);

	wp_register_ability(
		'extrachill/artist-get-roster',
		array(
			'label'               => __( 'Get artist roster', 'extrachill-artist-platform' ),
			'description'         => __( 'Lists linked members and pending invites for an artist.', 'extrachill-artist-platform' ),
			'category'            => 'extrachill-artists',
			'input_schema'        => array(
				'type'                 => 'object',
				'required'             => array( 'id' ),
				'properties'           => array(
					'id' => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'Artist profile post ID.', 'extrachill-artist-platform' ),
					),
				),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'members'             => array( 'type' => 'array' ),
					'invites'             => array( 'type' => 'array' ),
					'can_manage_finances' => array( 'type' => 'boolean' ),
				),
			),
			'execute_callback'    => 'extrachill_artist_platform_ability_artist_get_roster',
			'permission_callback' => 'extrachill_artist_platform_ability_artist_permission',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => true,
					'destructive' => false,
					'idempotent'  => true,
				),
			),
		)
	);

	wp_register_ability(
		'extrachill/artist-set-member-finance-access',
		array(
			'label'               => __( 'Set artist member finance access', 'extrachill-artist-platform' ),
			'description'         => __( 'Gives or removes a profile manager\'s access to the artist\'s payouts, sales, Shop and ticket selling.', 'extrachill-artist-platform' ),
			'category'            => 'extrachill-artists',
			'input_schema'        => array(
				'type'                 => 'object',
				'required'             => array( 'id', 'user_id', 'finance_access' ),
				'properties'           => array(
					'id'             => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'Artist profile post ID.', 'extrachill-artist-platform' ),
					),
					'user_id'        => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'The profile manager whose access changes.', 'extrachill-artist-platform' ),
					),
					'finance_access' => array(
						'type'        => 'boolean',
						'description' => __( 'True to give finance access, false to remove it.', 'extrachill-artist-platform' ),
					),
				),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'required'   => array( 'id', 'user_id', 'finance_access' ),
				'properties' => array(
					'id'             => array( 'type' => 'integer' ),
					'user_id'        => array( 'type' => 'integer' ),
					'finance_access' => array( 'type' => 'boolean' ),
				),
			),
			'execute_callback'    => 'extrachill_artist_platform_ability_artist_set_member_finance_access',
			'permission_callback' => 'extrachill_artist_platform_ability_artist_finance_permission',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => false,
					'destructive' => false,
					'idempotent'  => true,
				),
			),
		)
	);

	wp_register_ability(
		'extrachill/artist-list-socials',
		array(
			'label'               => __( 'List artist socials', 'extrachill-artist-platform' ),
			'description'         => __( 'Lists social links for an artist profile.', 'extrachill-artist-platform' ),
			'category'            => 'extrachill-artists',
			'input_schema'        => array(
				'type'                 => 'object',
				'required'             => array( 'id' ),
				'properties'           => array(
					'id' => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'Artist profile post ID.', 'extrachill-artist-platform' ),
					),
				),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'social_links' => array( 'type' => 'array' ),
				),
			),
			'execute_callback'    => 'extrachill_artist_platform_ability_artist_list_socials',
			'permission_callback' => 'extrachill_artist_platform_ability_artist_permission',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => true,
					'destructive' => false,
					'idempotent'  => true,
				),
			),
		)
	);

	wp_register_ability(
		'extrachill/artist-create-social',
		array(
			'label'               => __( 'Create artist social', 'extrachill-artist-platform' ),
			'description'         => __( 'Adds a social link to an artist profile.', 'extrachill-artist-platform' ),
			'category'            => 'extrachill-artists',
			'input_schema'        => array(
				'type'                 => 'object',
				'required'             => array( 'id', 'type', 'url' ),
				'properties'           => array(
					'id'   => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'Artist profile post ID.', 'extrachill-artist-platform' ),
					),
					'type' => array(
						'type'        => 'string',
						'description' => __( 'Social platform type.', 'extrachill-artist-platform' ),
					),
					'url'  => array(
						'type'        => 'string',
						'format'      => 'uri',
						'description' => __( 'Social link URL.', 'extrachill-artist-platform' ),
					),
				),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'social_links' => array( 'type' => 'array' ),
				),
			),
			'execute_callback'    => 'extrachill_artist_platform_ability_artist_create_social',
			'permission_callback' => 'extrachill_artist_platform_ability_artist_permission',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => false,
					'destructive' => false,
					'idempotent'  => false,
				),
			),
		)
	);

	wp_register_ability(
		'extrachill/artist-update-social',
		array(
			'label'               => __( 'Update artist social', 'extrachill-artist-platform' ),
			'description'         => __( 'Updates a single social link on an artist profile.', 'extrachill-artist-platform' ),
			'category'            => 'extrachill-artists',
			'input_schema'        => array(
				'type'                 => 'object',
				'required'             => array( 'id', 'social_id' ),
				'properties'           => array(
					'id'        => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'Artist profile post ID.', 'extrachill-artist-platform' ),
					),
					'social_id' => array(
						'type'        => 'string',
						'description' => __( 'Social link ID to update.', 'extrachill-artist-platform' ),
					),
					'type'      => array(
						'type'        => 'string',
						'description' => __( 'Social platform type.', 'extrachill-artist-platform' ),
					),
					'url'       => array(
						'type'        => 'string',
						'format'      => 'uri',
						'description' => __( 'Social link URL.', 'extrachill-artist-platform' ),
					),
				),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'social_links' => array( 'type' => 'array' ),
				),
			),
			'execute_callback'    => 'extrachill_artist_platform_ability_artist_update_social',
			'permission_callback' => 'extrachill_artist_platform_ability_artist_permission',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => false,
					'destructive' => false,
					'idempotent'  => true,
				),
			),
		)
	);

	wp_register_ability(
		'extrachill/artist-delete-social',
		array(
			'label'               => __( 'Delete artist social', 'extrachill-artist-platform' ),
			'description'         => __( 'Removes a social link from an artist profile.', 'extrachill-artist-platform' ),
			'category'            => 'extrachill-artists',
			'input_schema'        => array(
				'type'                 => 'object',
				'required'             => array( 'id', 'social_id' ),
				'properties'           => array(
					'id'        => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'Artist profile post ID.', 'extrachill-artist-platform' ),
					),
					'social_id' => array(
						'type'        => 'string',
						'description' => __( 'Social link ID to delete.', 'extrachill-artist-platform' ),
					),
				),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'deleted'      => array( 'type' => 'boolean' ),
					'social_id'    => array( 'type' => 'string' ),
					'social_links' => array( 'type' => 'array' ),
				),
			),
			'execute_callback'    => 'extrachill_artist_platform_ability_artist_delete_social',
			'permission_callback' => 'extrachill_artist_platform_ability_artist_permission',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => false,
					'destructive' => true,
					'idempotent'  => true,
				),
			),
		)
	);

	wp_register_ability(
		'extrachill/artist-subscribe',
		array(
			'label'               => __( 'Subscribe to artist', 'extrachill-artist-platform' ),
			'description'         => __( 'Subscribes an email address to an artist for updates.', 'extrachill-artist-platform' ),
			'category'            => 'extrachill-artists',
			'input_schema'        => array(
				'type'                 => 'object',
				'required'             => array( 'id', 'email' ),
				'properties'           => array(
					'id'    => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'Artist profile post ID.', 'extrachill-artist-platform' ),
					),
					'email' => array(
						'type'        => 'string',
						'format'      => 'email',
						'description' => __( 'Subscriber email address.', 'extrachill-artist-platform' ),
					),
				),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'message' => array( 'type' => 'string' ),
				),
			),
			'execute_callback'    => 'extrachill_artist_platform_ability_artist_subscribe',
			'permission_callback' => '__return_true',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => false,
					'destructive' => false,
					'idempotent'  => false,
				),
			),
		)
	);

	wp_register_ability(
		'extrachill/artist-list-subscribers',
		array(
			'label'               => __( 'List artist subscribers', 'extrachill-artist-platform' ),
			'description'         => __( 'Returns paginated subscriber list for an artist.', 'extrachill-artist-platform' ),
			'category'            => 'extrachill-artists',
			'input_schema'        => array(
				'type'                 => 'object',
				'required'             => array( 'id' ),
				'properties'           => array(
					'id'       => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'Artist profile post ID.', 'extrachill-artist-platform' ),
					),
					'page'     => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'Page number.', 'extrachill-artist-platform' ),
					),
					'per_page' => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'maximum'     => 100,
						'description' => __( 'Results per page.', 'extrachill-artist-platform' ),
					),
				),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'subscribers' => array( 'type' => 'array' ),
					'total'       => array( 'type' => 'integer' ),
					'per_page'    => array( 'type' => 'integer' ),
					'page'        => array( 'type' => 'integer' ),
				),
			),
			'execute_callback'    => 'extrachill_artist_platform_ability_artist_list_subscribers',
			'permission_callback' => 'extrachill_artist_platform_ability_artist_permission',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => true,
					'destructive' => false,
					'idempotent'  => true,
				),
			),
		)
	);

	wp_register_ability(
		'extrachill/artist-export-subscribers',
		array(
			'label'               => __( 'Export artist subscribers', 'extrachill-artist-platform' ),
			'description'         => __( 'Returns all subscribers for client-side CSV generation.', 'extrachill-artist-platform' ),
			'category'            => 'extrachill-artists',
			'input_schema'        => array(
				'type'                 => 'object',
				'required'             => array( 'id' ),
				'properties'           => array(
					'id'               => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'Artist profile post ID.', 'extrachill-artist-platform' ),
					),
					'include_exported' => array(
						'type'        => 'boolean',
						'description' => __( 'Include already exported subscribers.', 'extrachill-artist-platform' ),
					),
				),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'subscribers'  => array( 'type' => 'array' ),
					'artist_name'  => array( 'type' => 'string' ),
					'export_date'  => array( 'type' => 'string' ),
					'total'        => array( 'type' => 'integer' ),
					'marked_count' => array( 'type' => 'integer' ),
				),
			),
			'execute_callback'    => 'extrachill_artist_platform_ability_artist_export_subscribers',
			'permission_callback' => 'extrachill_artist_platform_ability_artist_permission',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => false,
					'destructive' => false,
					'idempotent'  => false,
				),
			),
		)
	);

	wp_register_ability(
		'extrachill/artist-subscriber-unsubscribe',
		array(
			'label'               => __( 'Unsubscribe from an artist by link', 'extrachill-artist-platform' ),
			'description'         => __( 'Resolve a signed artist subscriber unsubscribe link. Without confirm it returns a scanner-safe confirmation page and changes nothing; with confirm it removes that email from the artist\'s list.', 'extrachill-artist-platform' ),
			'category'            => 'extrachill-artists',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'token'   => array(
						'type'        => 'string',
						'description' => __( 'Signed unsubscribe token.', 'extrachill-artist-platform' ),
					),
					'confirm' => array(
						'type'        => 'boolean',
						'description' => __( 'Perform the unsubscribe (POST) instead of rendering the confirmation (GET).', 'extrachill-artist-platform' ),
					),
				),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'status'  => array(
						'type' => 'string',
						'enum' => array( 'confirm', 'unsubscribed', 'invalid', 'unavailable' ),
					),
					'title'   => array( 'type' => 'string' ),
					'message' => array( 'type' => 'string' ),
					'html'    => array( 'type' => 'string' ),
				),
				'required'   => array( 'status', 'title', 'message', 'html' ),
			),
			'execute_callback'    => 'extrachill_artist_platform_ability_artist_subscriber_unsubscribe',
			// The signed link is the authorization; the public transport is the
			// extrachill-api artists/subscribers/unsubscribe route.
			'permission_callback' => '__return_true',
			'meta'                => array(
				'show_in_rest' => false,
				'annotations'  => array(
					'readonly'    => false,
					'destructive' => false,
					'idempotent'  => true,
				),
			),
		)
	);

	wp_register_ability(
		'extrachill/list-my-artist-subscriptions',
		array(
			'label'               => __( 'List my artist subscriptions', 'extrachill-artist-platform' ),
			'description'         => __( 'Lists the artist mailing lists the current member is on, matched by account or account email.', 'extrachill-artist-platform' ),
			'category'            => 'extrachill-artists',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'subscriptions' => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'subscriber_id' => array( 'type' => 'integer' ),
								'artist_id'     => array( 'type' => 'integer' ),
								'artist_name'   => array( 'type' => 'string' ),
								'artist_url'    => array( 'type' => 'string' ),
								'subscribed_at' => array( 'type' => 'string' ),
							),
						),
					),
				),
				'required'   => array( 'subscriptions' ),
			),
			'execute_callback'    => 'extrachill_artist_platform_ability_list_my_artist_subscriptions',
			'permission_callback' => 'is_user_logged_in',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => true,
					'destructive' => false,
					'idempotent'  => true,
				),
			),
		)
	);

	wp_register_ability(
		'extrachill/remove-my-artist-subscription',
		array(
			'label'               => __( 'Remove my artist subscription', 'extrachill-artist-platform' ),
			'description'         => __( 'Removes the current member from one artist mailing list they are on.', 'extrachill-artist-platform' ),
			'category'            => 'extrachill-artists',
			'input_schema'        => array(
				'type'                 => 'object',
				'required'             => array( 'subscriber_id' ),
				'properties'           => array(
					'subscriber_id' => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'Subscription ID from list-my-artist-subscriptions.', 'extrachill-artist-platform' ),
					),
				),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'removed'       => array( 'type' => 'boolean' ),
					'subscriber_id' => array( 'type' => 'integer' ),
				),
			),
			'execute_callback'    => 'extrachill_artist_platform_ability_remove_my_artist_subscription',
			'permission_callback' => 'is_user_logged_in',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => false,
					'destructive' => true,
					'idempotent'  => true,
				),
			),
		)
	);

	wp_register_ability(
		'extrachill/artist-get-analytics',
		array(
			'label'               => __( 'Get artist analytics', 'extrachill-artist-platform' ),
			'description'         => __( 'Returns link page analytics for an artist.', 'extrachill-artist-platform' ),
			'category'            => 'extrachill-artists',
			'input_schema'        => array(
				'type'                 => 'object',
				'required'             => array( 'id' ),
				'properties'           => array(
					'id'         => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'Artist profile post ID.', 'extrachill-artist-platform' ),
					),
					'date_range' => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'maximum'     => 90,
						'description' => __( 'Number of days to query.', 'extrachill-artist-platform' ),
					),
					'start_date' => array(
						'type'        => 'string',
						'pattern'     => '^\\d{4}-\\d{2}-\\d{2}$',
						'description' => __( 'Inclusive exact window start in Y-m-d format.', 'extrachill-artist-platform' ),
					),
					'end_date'   => array(
						'type'        => 'string',
						'pattern'     => '^\\d{4}-\\d{2}-\\d{2}$',
						'description' => __( 'Inclusive exact window end in Y-m-d format.', 'extrachill-artist-platform' ),
					),
				),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'summary'    => array( 'type' => 'object' ),
					'chart_data' => array( 'type' => 'object' ),
					'top_links'  => array( 'type' => 'array' ),
				),
			),
			'execute_callback'    => 'extrachill_artist_platform_ability_artist_get_analytics',
			'permission_callback' => 'extrachill_artist_platform_ability_artist_permission',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => true,
					'destructive' => false,
					'idempotent'  => true,
				),
			),
		)
	);

	// ──────────────────────────────────────────────────────────────────────
	// Admin artist-relationships abilities (network admin only)
	// ──────────────────────────────────────────────────────────────────────

	wp_register_ability(
		'extrachill/admin-list-artist-relationships',
		array(
			'label'               => __( 'List artist relationships', 'extrachill-artist-platform' ),
			'description'         => __( 'Lists artist-user relationships by artists or users view.', 'extrachill-artist-platform' ),
			'category'            => 'extrachill-admin-artist-relationships',
			'input_schema'        => array(
				'type'                 => 'object',
				'required'             => array(),
				'properties'           => array(
					'view'   => array(
						'type'        => 'string',
						'enum'        => array( 'artists', 'users' ),
						'description' => __( 'View mode.', 'extrachill-artist-platform' ),
					),
					'search' => array(
						'type'        => 'string',
						'description' => __( 'Search term.', 'extrachill-artist-platform' ),
					),
				),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'items' => array( 'type' => 'array' ),
				),
			),
			'execute_callback'    => 'extrachill_artist_platform_ability_admin_list_artist_relationships',
			'permission_callback' => 'extrachill_artist_platform_ability_admin_permission',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => true,
					'destructive' => false,
					'idempotent'  => true,
				),
			),
		)
	);

	wp_register_ability(
		'extrachill/admin-link-artist-relationship',
		array(
			'label'               => __( 'Link artist relationship', 'extrachill-artist-platform' ),
			'description'         => __( 'Links a user to an artist profile.', 'extrachill-artist-platform' ),
			'category'            => 'extrachill-admin-artist-relationships',
			'input_schema'        => array(
				'type'                 => 'object',
				'required'             => array( 'user_id', 'artist_id' ),
				'properties'           => array(
					'user_id'   => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'WordPress user ID.', 'extrachill-artist-platform' ),
					),
					'artist_id' => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'Artist profile post ID.', 'extrachill-artist-platform' ),
					),
				),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'success' => array( 'type' => 'boolean' ),
				),
			),
			'execute_callback'    => 'extrachill_artist_platform_ability_admin_link_artist_relationship',
			'permission_callback' => 'extrachill_artist_platform_ability_admin_permission',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => false,
					'destructive' => false,
					'idempotent'  => false,
				),
			),
		)
	);

	wp_register_ability(
		'extrachill/admin-unlink-artist-relationship',
		array(
			'label'               => __( 'Unlink artist relationship', 'extrachill-artist-platform' ),
			'description'         => __( 'Unlinks a user from an artist profile.', 'extrachill-artist-platform' ),
			'category'            => 'extrachill-admin-artist-relationships',
			'input_schema'        => array(
				'type'                 => 'object',
				'required'             => array( 'user_id', 'artist_id' ),
				'properties'           => array(
					'user_id'   => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'WordPress user ID.', 'extrachill-artist-platform' ),
					),
					'artist_id' => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'Artist profile post ID.', 'extrachill-artist-platform' ),
					),
				),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'success' => array( 'type' => 'boolean' ),
				),
			),
			'execute_callback'    => 'extrachill_artist_platform_ability_admin_unlink_artist_relationship',
			'permission_callback' => 'extrachill_artist_platform_ability_admin_permission',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => false,
					'destructive' => true,
					'idempotent'  => true,
				),
			),
		)
	);

	wp_register_ability(
		'extrachill/admin-list-orphan-artist-relationships',
		array(
			'label'               => __( 'List orphan artist relationships', 'extrachill-artist-platform' ),
			'description'         => __( 'Lists orphaned artist-user relationships where the artist post no longer exists.', 'extrachill-artist-platform' ),
			'category'            => 'extrachill-admin-artist-relationships',
			'input_schema'        => array(
				'type'                 => 'object',
				'required'             => array(),
				'properties'           => array(),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'orphans' => array( 'type' => 'array' ),
				),
			),
			'execute_callback'    => 'extrachill_artist_platform_ability_admin_list_orphan_artist_relationships',
			'permission_callback' => 'extrachill_artist_platform_ability_admin_permission',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => true,
					'destructive' => false,
					'idempotent'  => true,
				),
			),
		)
	);

	wp_register_ability(
		'extrachill/admin-cleanup-artist-relationships',
		array(
			'label'               => __( 'Cleanup artist relationships', 'extrachill-artist-platform' ),
			'description'         => __( 'Removes an orphaned artist-user relationship entry.', 'extrachill-artist-platform' ),
			'category'            => 'extrachill-admin-artist-relationships',
			'input_schema'        => array(
				'type'                 => 'object',
				'required'             => array( 'user_id', 'artist_id' ),
				'properties'           => array(
					'user_id'   => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'WordPress user ID.', 'extrachill-artist-platform' ),
					),
					'artist_id' => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'Artist profile post ID.', 'extrachill-artist-platform' ),
					),
				),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'success' => array( 'type' => 'boolean' ),
				),
			),
			'execute_callback'    => 'extrachill_artist_platform_ability_admin_cleanup_artist_relationships',
			'permission_callback' => 'extrachill_artist_platform_ability_admin_permission',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => false,
					'destructive' => true,
					'idempotent'  => true,
				),
			),
		)
	);
}
